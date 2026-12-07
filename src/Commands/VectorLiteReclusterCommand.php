<?php

namespace ThaKladd\VectorLite\Commands;

use Illuminate\Console\Command;
use ThaKladd\VectorLite\Commands\Concerns\ReadsArguments;
use ThaKladd\VectorLite\Commands\Concerns\ResolvesVectorModels;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;

/**
 * Replaces a model's clusters with new ones computed from all its rows at
 * once. Clusters that grew row by row are never as good as that: run this
 * after loading many rows, and now and then on a table that changes a lot.
 *
 * The table stays usable while it runs.
 */
class VectorLiteReclusterCommand extends Command
{
    use ReadsArguments;
    use ResolvesVectorModels;

    public $signature = 'vector-lite:recluster
        {model : The VectorModel class, e.g. "App\\Models\\Link" or just "Link"}
        {--chunk=2000 : Rows read, and moved in one transaction, at a time}
        {--reproject : Compute the reduced vector every row is clustered by again first - after changing clustering_dimensions or reduction_method}';

    public $description = 'Rebuild a model\'s clusters from all of its rows at once, for faster and better cluster searches';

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
        $clustering = VectorLite::clustering($prototype);
        if ($clustering === null) {
            $this->error("VectorLite: [{$modelClass}] has no clusters - create them with `php artisan vector-lite:cluster {$prototype->getTable()}`.");

            return self::FAILURE;
        }

        $rows = $prototype->newQueryWithoutScopes()->toBase()->whereNotNull($modelClass::vectorColumn())->count();
        $this->info("Rebuilding the clusters in [{$prototype->getClusterTableName()}] from {$rows} rows...");
        if (! VectorLiteFfi::supportsBatch()) {
            $this->line('Running in PHP - with the FFI library this is many times faster. See `php artisan vector-lite:status`.');
        }

        $started = microtime(true);
        $bar = $this->output->createProgressBar($rows);
        $bar->start();
        $clustered = $clustering->rebuildClusters(
            fn () => $bar->advance(),
            max(1, (int) $this->option('chunk')),
            (bool) $this->option('reproject')
        );
        $bar->finish();
        $this->newLine(2);

        $seconds = number_format(microtime(true) - $started, 1);
        $this->info("Clustered {$clustered} rows into {$clustering->clusterCount()} clusters in {$seconds} seconds.");

        return self::SUCCESS;
    }
}
