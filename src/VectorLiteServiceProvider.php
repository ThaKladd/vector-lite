<?php

namespace ThaKladd\VectorLite;

use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use ThaKladd\VectorLite\Commands\MakeVectorLiteClusterCommand;
use ThaKladd\VectorLite\Commands\VectorLiteClusterCommand;
use ThaKladd\VectorLite\Commands\VectorLiteMakeCommand;
use ThaKladd\VectorLite\Commands\VectorLiteReclusterCommand;
use ThaKladd\VectorLite\Commands\VectorLiteReembedCommand;
use ThaKladd\VectorLite\Commands\VectorLiteStatusCommand;
use ThaKladd\VectorLite\Services\EmbeddingService;
use ThaKladd\VectorLite\Support\ClusterIndex;
use ThaKladd\VectorLite\Support\SqliteFunctions;

class VectorLiteServiceProvider extends PackageServiceProvider
{
    /**
     * Runs at the end of PackageServiceProvider::boot(), which publishes what
     * configurePackage() declares. Don't override boot() or register()
     * themselves: without the parent's, the package is never configured and
     * vendor:publish has nothing under the vector-lite tags.
     *
     * @return void
     */
    public function packageBooted()
    {
        // Implementing the idea from here: https://www.splitbrain.org/blog/2023-08/15-using_sqlite_as_vector_store_in_php
        // The COSIM/COSIM_CACHE SQL functions, on every SQLite connection - as
        // each one connects, so this opens no database connection by itself.
        SqliteFunctions::boot($this->app);

        // What was read about the clusters inside a transaction that is
        // rolled back may no longer be true.
        $this->app->make('events')->listen(TransactionRolledBack::class, static function (TransactionRolledBack $event): void {
            ClusterIndex::reset($event->connection);
        });

        // With a "cache_driver": the similarities computed in this request or
        // job are written to it once, here, instead of one write per comparison.
        $this->app->terminating(static function (): void {
            VectorLite::persistCache();
        });

        /**
         * $reduced: whether to add the "_small" columns of the reduced
         * vectors; null for "use_clustering_dimensions" as it is now. A
         * migration that says it (the generated ones do) does the same on
         * its way down, whatever the config is by then.
         *
         * @method Blueprint vectorLiteColumns(string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null)
         */
        Blueprint::macro('vectorLiteColumns', function (string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null) {
            /** @var Blueprint $this */
            // Each dimension is packed as a 4-byte float (see VectorLite::normalToBinary).
            $length = $dimensions ? $dimensions * 4 : null;
            $this->binary($column, $length, $fixed)->nullable();
            // double(), not float(): Laravel 10 makes a float() double(8, 2) on
            // MySQL, which keeps two decimals of the norm.
            $this->double($column.'_norm')->nullable();
            $this->string($column.'_hash')->nullable()->index();
            if ($reduced ?? config('vector-lite.use_clustering_dimensions', false)) {
                $this->binary($column.'_small', $length, $fixed)->nullable();
                $this->double($column.'_small_norm')->nullable();
                $this->string($column.'_small_hash')->nullable()->index();
            }
        });

        /**
         * Mirrors the signature of Laravel's own Schema::vector() column type
         * (`$table->vector('embedding', dimensions: 1536)`), since core's vector()
         * throws on SQLite and can't be overridden by a macro of the same name.
         *
         * @method Blueprint vectorLite(string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null)
         */
        Blueprint::macro('vectorLite', function (string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null) {
            /** @var Blueprint $this */
            $this->string('embed_hash')->nullable();
            $this->vectorLiteColumns($column, $dimensions, $fixed, $reduced);
        });

        /**
         * @method Blueprint vectorLiteCluster(string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null)
         */
        Blueprint::macro('vectorLiteCluster', function (string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null) {
            /** @var Blueprint $this */
            $this->vectorLiteColumns($column, $dimensions, $fixed, $reduced);
        });

        /**
         * @method Blueprint dropVectorLiteColumns(string $column, ?bool $reduced = null)
         */
        Blueprint::macro('dropVectorLiteColumns', function (string $column, ?bool $reduced = null) {
            /** @var Blueprint $this */
            // The "_hash" columns are created with ->index() (see vectorLiteColumns()
            // above) - on SQLite 3.35+, dropping an indexed column via a plain
            // ALTER TABLE ... DROP COLUMN leaves a dangling index definition and
            // throws, so the index must be dropped first.
            $this->dropIndex([$column.'_hash']);
            $this->dropColumn($column);
            $this->dropColumn($column.'_norm');
            $this->dropColumn($column.'_hash');

            if ($reduced ?? config('vector-lite.use_clustering_dimensions', false)) {
                $this->dropIndex([$column.'_small_hash']);
                $this->dropColumn($column.'_small');
                $this->dropColumn($column.'_small_norm');
                $this->dropColumn($column.'_small_hash');
            }
        });

        /**
         * @method Blueprint dropVectorLite(string $column, ?bool $reduced = null)
         */
        Blueprint::macro('dropVectorLite', function (string $column, ?bool $reduced = null) {
            /** @var Blueprint $this */
            $this->dropColumn('embed_hash');
            $this->dropVectorLiteColumns($column, $reduced);
        });

        $this->registerStrToEmbeddingsMacro();
        $this->registerCollectionRerankMacro();
    }

    /**
     * Runs at the end of PackageServiceProvider::register(), after the config
     * was merged.
     *
     * @return void
     */
    public function packageRegistered()
    {
        $this->commands([
            VectorLiteMakeCommand::class,
            VectorLiteClusterCommand::class,
            MakeVectorLiteClusterCommand::class,
            VectorLiteReembedCommand::class,
            VectorLiteReclusterCommand::class,
            VectorLiteStatusCommand::class,
        ]);

        // A fresh service per resolve, built from the current vector-lite.embeddings config.
        $this->app->bind(EmbeddingService::class, fn () => new EmbeddingService);

        // Embeddings::for() is a static factory; this binding only exists so the
        // Facades\Embeddings root resolves to *some* instance to call it through.
        $this->app->bind(Embeddings::class, fn () => Embeddings::for([]));
    }

    /**
     * Mirrors Laravel AI SDK's Str::of($text)->toEmbeddings() / Str::toEmbeddings($text),
     * backed by vector-lite's own Embeddings class instead of laravel/ai.
     */
    private function registerStrToEmbeddingsMacro(): void
    {
        $generate = function (string $text, mixed $provider, ?string $model, ?int $timeout, bool|int $cache): array {
            $embeddings = Embeddings::for([$text]);

            if ($cache !== false) {
                $embeddings->cache($cache);
            }

            if ($timeout !== null) {
                $embeddings->timeout($timeout);
            }

            return $embeddings->generate($provider, $model)->embeddings[0] ?? [];
        };

        Str::macro('toEmbeddings', function (string $text, mixed $provider = null, ?string $model = null, ?int $timeout = null, bool|int $cache = false) use ($generate) {
            return $generate($text, $provider, $model, $timeout, $cache);
        });

        Stringable::macro('toEmbeddings', function (mixed $provider = null, ?string $model = null, ?int $timeout = null, bool|int $cache = false) use ($generate) {
            /** @var Stringable $this */
            return $generate((string) $this, $provider, $model, $timeout, $cache);
        });
    }

    /**
     * Mirrors Laravel AI SDK's collection ->rerank() macro (by field name,
     * array of field names, or closure), backed by vector-lite's own
     * Reranking class. Works on any Collection, e.g. Post::all()->rerank(...).
     */
    private function registerCollectionRerankMacro(): void
    {
        Collection::macro('rerank', function (string|array|\Closure $by, string $query, ?int $limit = null, mixed $provider = null) {
            /** @var Collection<int|string, mixed> $this */
            $items = $this->values();

            $extract = match (true) {
                $by instanceof \Closure => $by,
                is_array($by) => fn ($item) => implode(' ', array_map(fn ($field) => (string) data_get($item, $field), $by)),
                default => fn ($item) => (string) data_get($item, $by),
            };

            $documents = $items->map($extract)->all();

            return Reranking::of($documents)->limit($limit)->rerank($query, $provider)
                ->map(fn ($result) => $items[$result->index])
                ->values();
        });
    }

    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        // Merges config/vector-lite.php, and publishes it under the tag
        // vector-lite-config and the migration under vector-lite-migrations.
        // The commands are registered in packageRegistered().
        $package
            ->name('vector-lite')
            ->hasConfigFile()
            ->hasMigration('create_vector_lite_cluster_versions_table');
    }
}
