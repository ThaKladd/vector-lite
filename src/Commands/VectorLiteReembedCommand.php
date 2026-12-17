<?php

namespace ThaKladd\VectorLite\Commands;

use Illuminate\Console\Command;
use ThaKladd\VectorLite\Commands\Concerns\ReadsArguments;
use ThaKladd\VectorLite\Commands\Concerns\ResolvesVectorModels;
use ThaKladd\VectorLite\Enums\EmbeddingInputType;
use ThaKladd\VectorLite\Exceptions\EmbeddingException;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Services\EmbeddingService;
use ThaKladd\VectorLite\VectorLite;
use Throwable;

/**
 * Re-embeds a model's rows with the currently configured embedding endpoint,
 * one batched request per chunk, then rebuilds the model's clusters - their
 * vectors were computed in the old model's space and can't be compared with
 * the new ones.
 *
 * Rows are written with model events and timestamps off: the embedding is
 * already computed here, and clusters are rebuilt once at the end instead
 * of row by row.
 */
class VectorLiteReembedCommand extends Command
{
    use ReadsArguments;
    use ResolvesVectorModels;

    public $signature = 'vector-lite:reembed
        {model : The VectorModel class, e.g. "App\\Models\\Link" or just "Link"}
        {--chunk=100 : Rows per batch - one embedding request per batch}
        {--with=* : Eager load this relation when building and checking embedding text. May be repeated}
        {--only-stale : Only re-embed rows whose embed_hash does not match the current text and embedding settings}
        {--keep-clusters : Keep the existing clusters and only re-assign the re-embedded rows. For catching up rows that failed to embed earlier - not after switching model, dimensions or prefix}';

    public $description = 'Re-embed a model\'s rows with the configured embedding model, then rebuild its clusters';

    public function handle(): int
    {
        $model = $this->stringArgument('model');
        $modelClass = $this->resolveModelClass($model);
        if ($modelClass === null) {
            $this->error("VectorLite: [{$model}] is not a VectorModel class.");

            return self::FAILURE;
        }

        /** @var VectorModel $prototype */
        $prototype = new $modelClass;
        if ($prototype->isCluster() || empty($prototype->getEmbedFields())) {
            $this->error("VectorLite: [{$modelClass}] has no \$embedFields to build embedding text from.");

            return self::FAILURE;
        }

        $service = app(EmbeddingService::class);
        $config = $service->config();
        if (! $config->isConfigured()) {
            $this->error(EmbeddingException::notConfigured($config)->getMessage());

            return self::FAILURE;
        }

        $chunkSize = max(1, (int) $this->option('chunk'));
        /** @var list<string> $relations */
        $relations = $this->option('with');
        $onlyStale = (bool) $this->option('only-stale');
        $keepClusters = (bool) $this->option('keep-clusters');
        $clustering = VectorLite::clustering($prototype);
        $hashColumn = $modelClass::embedHashColumn();

        $this->info("Embedding {$modelClass} with [{$config->model}], {$config->dimensions} dimensions, via {$config->endpoint()}");

        $stats = ['re-embedded' => 0, 'up to date' => 0, 'no embedding text' => 0, 'changed meanwhile' => 0];
        $bar = $this->output->createProgressBar($modelClass::query()->count());
        $bar->start();

        try {
            $modelClass::query()->with($relations)->chunkById($chunkSize, function ($models) use (
                $modelClass, $service, $config, $relations, $onlyStale, $keepClusters, $clustering, $hashColumn, $bar, &$stats
            ) {
                $pending = [];
                foreach ($models as $model) {
                    /** @var VectorModel $model */
                    $text = $model->getEmbeddingText();
                    if ($text === '') {
                        $stats['no embedding text']++;

                        continue;
                    }

                    $hash = $config->embedHash($text);
                    if ($onlyStale && $model->{$hashColumn} === $hash) {
                        $stats['up to date']++;

                        continue;
                    }

                    $pending[] = ['model' => $model, 'text' => $text, 'hash' => $hash];
                }

                if ($pending !== []) {
                    $rows = $service->createEmbeddings(
                        array_column($pending, 'text'),
                        $config->dimensions,
                        EmbeddingInputType::Document
                    );

                    // The rows as they are now: one that was saved while its
                    // embedding was made may have another text - that save
                    // embedded it - and one may have been deleted.
                    $current = $modelClass::query()
                        ->with($relations)
                        ->whereKey(array_map(fn (array $item) => $item['model']->getKey(), $pending))
                        ->get()
                        ->keyBy(fn (VectorModel $model) => (string) $model->getKey());

                    foreach ($pending as $position => $item) {
                        /** @var VectorModel|null $model */
                        $model = $current[(string) $item['model']->getKey()] ?? null;
                        if ($model === null || $model->getEmbeddingText() !== $item['text']) {
                            $stats['changed meanwhile']++;

                            continue;
                        }

                        $model->fillEmbedding($rows[$position]['embedding'], $item['hash']);
                        $model->timestamps = false;
                        $model->saveQuietly();

                        if ($keepClusters && $clustering !== null) {
                            $clustering->processUpdated($model);
                        }

                        $stats['re-embedded']++;
                    }
                }

                $bar->advance(count($models));
                VectorLite::flushMemoryCache();
            });
        } catch (EmbeddingException $exception) {
            $bar->clear();
            $this->newLine();
            $this->error($exception->getMessage());
            $this->line("Re-embedded {$stats['re-embedded']} rows before the failure; they are saved. Run again with --only-stale to resume.");

            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine(2);
        $this->table(['Rows', 'Count'], collect($stats)->map(fn ($count, $label) => [$label, $count])->values()->all());

        if ($clustering === null || $keepClusters) {
            return self::SUCCESS;
        }

        if ($stats['re-embedded'] === 0) {
            $this->line('Nothing was re-embedded, so the clusters were left as they are. If an earlier run stopped before its clusters were rebuilt: php artisan vector-lite:recluster "'.$modelClass.'"');

            return self::SUCCESS;
        }

        try {
            $this->rebuildClusters($prototype, $clustering);
        } catch (Throwable $exception) {
            $this->newLine();
            $this->error($exception->getMessage());
            $this->line('The rows are re-embedded, but their clusters were not rebuilt - they still hold vectors of the old embeddings. Once that is fixed: php artisan vector-lite:recluster "'.$modelClass.'"');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function rebuildClusters(VectorModel $prototype, VectorLite $clustering): void
    {
        $modelClass = get_class($prototype);
        $this->info("Rebuilding the clusters in [{$prototype->getClusterTableName()}]...");

        $bar = $this->output->createProgressBar($modelClass::query()->whereNotNull($modelClass::vectorColumn())->count());
        $bar->start();
        $clustered = $clustering->rebuildClusters(fn () => $bar->advance());
        $bar->finish();
        $this->newLine(2);

        $this->info("Clustered {$clustered} rows into {$clustering->clusterCount()} clusters.");
    }
}
