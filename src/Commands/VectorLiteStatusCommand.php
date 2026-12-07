<?php

namespace ThaKladd\VectorLite\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use ThaKladd\VectorLite\Commands\Concerns\ResolvesVectorModels;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Support\SqliteFunctions;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;
use Throwable;

/**
 * Says how vector-lite runs here: where similarity is computed (SQL or PHP,
 * C or PHP), how the similarity cache is set up, and what shape the
 * clusters of each model are in - with what to do about anything that
 * makes searches slower than they need to be.
 */
class VectorLiteStatusCommand extends Command
{
    use ResolvesVectorModels;

    public $signature = 'vector-lite:status
        {model?* : VectorModel classes to report on, e.g. "App\\Models\\Link" or just "Link" - default: every one in app/Models}';

    public $description = 'Show how vector-lite runs here (FFI, cache, clusters) and what would make it faster';

    /**
     * @var list<string>
     */
    private array $advice = [];

    private bool $sqliteInC = false;

    public function handle(): int
    {
        $this->advice = [];
        $this->sqliteInC = false;

        $this->reportFfi();
        $this->reportSqlite();
        $this->reportCache();

        $failed = false;
        foreach ($this->modelClasses($failed) as $modelClass) {
            $this->reportModel($modelClass);
        }

        if ($this->advice !== []) {
            $this->newLine();
            $this->warn('What would make it faster:');
            foreach ($this->advice as $advice) {
                $this->line(' - '.$advice);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function reportFfi(): void
    {
        $ffi = VectorLiteFfi::status();

        $this->info('Similarity');
        $this->line(sprintf(' Computed in: %s', $ffi['available'] ? 'C, through FFI' : 'PHP'));

        if ($ffi['available']) {
            $this->line(' Library: '.$ffi['library']);
            $this->line(' Clustering in C: '.($ffi['batch'] ? 'yes' : 'no - this library only has the dot product'));

            if (! $ffi['batch']) {
                $this->advice[] = 'The FFI library in use is from an older version: clusters are built in PHP. Use the library shipped with this version (unset "vector-lite.ffi.library_path"), or rebuild yours from resources/c/dot_product.c.';
            }

            if (PHP_SAPI === 'cli' && ! in_array(strtolower($ffi['ini']), ['1', 'true', 'on'], true) && ! str_starts_with((string) $ffi['library'], 'preloaded')) {
                $this->line(' Note: this is the command line. php.ini has "ffi.enable='.$ffi['ini'].'", so web requests');
                $this->line('       compute similarity in PHP unless the library is preloaded - see the README.');
            }

            return;
        }

        $this->line(' FFI is not used: '.$ffi['reason'].'.');
        $this->advice[] = 'Similarity is computed in PHP, which is several times slower than the FFI library: '.$ffi['reason'].'.';
    }

    /**
     * COSIM in an SQLite search: the C function of the library, loaded as an
     * SQLite extension, or the PHP one. Told for the default connection.
     */
    private function reportSqlite(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return;
        }

        try {
            $status = SqliteFunctions::status($connection);
        } catch (Throwable $exception) {
            $this->line(' COSIM in SQLite searches: unknown - the database did not open: '.$exception->getMessage());

            return;
        }

        $this->sqliteInC = $status['c'];
        if ($status['c']) {
            $this->line(' COSIM in SQLite searches: C, the library loaded as an SQLite extension');

            return;
        }

        $this->line(' COSIM in SQLite searches: PHP - '.$status['reason']);
        if (! str_contains((string) $status['reason'], '"vector-lite.sqlite_extension" is off')) {
            $this->advice[] = 'SQLite calls PHP for COSIM on every row a search compares: '.$status['reason'].'.';
        }
    }

    private function reportCache(): void
    {
        $config = VectorLiteConfig::getInstance();

        $this->newLine();
        $this->info('Similarity cache');

        if (VectorLiteFfi::isAvailable()) {
            $this->line(' Not used: with FFI a similarity is computed as fast as it could be looked up.');

            return;
        }

        if ($this->sqliteInC) {
            $this->line(' Not used by SQLite searches: COSIM is in C there, faster than a lookup.');
        }

        if (! $config->useCachedCosim) {
            $this->line(' Off ("vector-lite.use_cached_cosim").');

            return;
        }

        $this->line(sprintf(
            ' In this process: up to %d MB of unpacked vectors and %s similarities.',
            (int) round($config->cacheMemoryLimit / 1048576),
            number_format($config->cacheMaxSimilarities)
        ));
        $this->line($config->cacheDriver
            ? " Between requests: in the [{$config->cacheDriver}] cache store, written once per request."
            : ' Between requests: not kept ("vector-lite.cache_driver" is not set).');
    }

    /**
     * @param  class-string<VectorModel>  $modelClass
     */
    private function reportModel(string $modelClass): void
    {
        /** @var VectorModel $prototype */
        $prototype = new $modelClass;

        $this->newLine();
        $this->info($modelClass);

        try {
            $connection = $prototype->getConnection();
            $driver = $connection->getDriverName();
            $this->line(sprintf(
                ' Table [%s] on connection [%s] (%s): similarity is computed %s.',
                $prototype->getTable(),
                $connection->getName(),
                $driver,
                $driver === 'sqlite' ? 'in SQL' : 'in PHP, on the rows read from the database'
            ));

            $clustering = VectorLite::clustering($prototype);
            if ($clustering === null) {
                $rows = $connection->table($prototype->getTable())->whereNotNull($modelClass::vectorColumn())->count();
                $this->line(" {$rows} rows with a vector, no clusters: every search compares every row.");
                if ($rows > 10000) {
                    $this->advice[] = "[{$modelClass}] has {$rows} rows and no clusters. `php artisan vector-lite:cluster {$prototype->getTable()}` adds them; ->filterByClosestClusters() then searches a fraction of the table.";
                }

                return;
            }

            $statistics = $clustering->statistics();
        } catch (Throwable $exception) {
            $this->line(' Could not be read: '.$exception->getMessage());

            return;
        }

        $this->line(" {$statistics['rows']} rows with a vector, in {$statistics['clusters']} clusters in [{$statistics['table']}].");

        if ($statistics['clusters'] > 0) {
            $this->line(sprintf(
                ' Cluster size: %d on average, %d to %d (a cluster is cut in two above %d).',
                (int) round($statistics['average']),
                $statistics['smallest'],
                $statistics['largest'],
                $statistics['limit']
            ));
            $this->line(sprintf(
                ' ->filterByClosestClusters() searches %d of the %d clusters: about %d rows.',
                $statistics['searched'],
                $statistics['clusters'],
                (int) round($statistics['searched'] * $statistics['average'])
            ));
        }

        if ($statistics['unclustered'] > 0) {
            $this->line(" {$statistics['unclustered']} rows with a vector are in no cluster: every cluster search compares them too.");
        }

        $recluster = 'php artisan vector-lite:recluster "'.$modelClass.'"';
        if ($statistics['rows'] > 0 && $statistics['unclustered'] > max(100, $statistics['rows'] / 10)) {
            $this->advice[] = "[{$modelClass}] has {$statistics['unclustered']} rows that are in no cluster. `{$recluster}` puts them in one.";
        } elseif ($statistics['clusters'] > 20 && $statistics['average'] < $statistics['limit'] * 0.35) {
            $this->advice[] = "The clusters of [{$modelClass}] hold ".((int) round($statistics['average']))." rows on average, where {$statistics['limit']} fit: there are more clusters to look through than needed. `{$recluster}` rebuilds them from all rows at once.";
        }

        if ($statistics['indexed'] === false) {
            $this->line(" The column [{$statistics['foreign_key']}] has no index: a cluster search reads the whole table.");
            $this->advice[] = "[{$prototype->getTable()}.{$statistics['foreign_key']}] has no index. Add one in a migration: \$table->index('{$statistics['foreign_key']}');";
        }

        if (! VectorLite::hasClusterVersions($connection)) {
            $this->line(' Every search and save counts the clusters, to know that its copy of them is current.');
            $advice = 'The database of connection ['.$connection->getName().'] has no ['.VectorLite::CLUSTER_VERSIONS_TABLE.'] table, so every search and save counts the clusters - the more there are, the longer that takes. `php artisan vendor:publish --tag=vector-lite-migrations` and `php artisan migrate` add it (set the migration\'s $connection if that is not the default one).';
            if (! in_array($advice, $this->advice, true)) {
                $this->advice[] = $advice;
            }
        }
    }

    /**
     * The model classes to report on: the ones asked for, or every
     * VectorModel found in app/Models.
     *
     * @return list<class-string<VectorModel>>
     */
    private function modelClasses(bool &$failed): array
    {
        $names = (array) $this->argument('model');

        if ($names !== []) {
            $classes = [];
            foreach ($names as $name) {
                $modelClass = $this->resolveModelClass((string) $name);
                if ($modelClass === null) {
                    $this->error("VectorLite: [{$name}] is not a VectorModel class.");
                    $failed = true;

                    continue;
                }
                $classes[] = $modelClass;
            }

            return $classes;
        }

        $classes = [];
        try {
            $directory = $this->laravel->path('Models');
            if (! is_dir($directory)) {
                return [];
            }

            $namespace = $this->laravel->getNamespace().'Models\\';
            foreach (Finder::create()->files()->in($directory)->name('*.php')->sortByName() as $file) {
                $class = $namespace.str_replace('/', '\\', Str::beforeLast($file->getRelativePathname(), '.php'));

                if (class_exists($class) && is_subclass_of($class, VectorModel::class)
                    && ! (new \ReflectionClass($class))->isAbstract() && ! (new $class)->isCluster()) {
                    $classes[] = $class;
                }
            }
        } catch (Throwable) {
            // No application models to look through.
        }

        return $classes;
    }
}
