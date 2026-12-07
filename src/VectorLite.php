<?php

namespace ThaKladd\VectorLite;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDO;
use ThaKladd\VectorLite\Enums\ReduceBy;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Support\ClusterCache;
use ThaKladd\VectorLite\Support\ClusterIndex;
use ThaKladd\VectorLite\Support\KMeans;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use Throwable;
use WeakMap;

/**
 * Two things in one class:
 *
 *  - the vector maths every other class uses (normalizing, packing, hashing
 *    and the cosine similarity variants), as static methods;
 *  - the clusters of one model, as an instance (new VectorLite($model)).
 *
 * How the clusters work: every cluster row holds a centroid - the normalized
 * mean of its members' vectors (their reduced "_small" vectors when
 * "use_clustering_dimensions" is on). A row joins the cluster with the
 * closest centroid. A cluster that grows past "clusters_size" is cut in two
 * with 2-means, each half getting its exact centroid. rebuildClusters()
 * replaces all of them at once with a k-means over the whole table. A search
 * that uses the clusters only looks at the rows of the clusters closest to
 * the query (QueryBuilders\VectorLiteQueryBuilder::filterByClosestClusters()).
 */
class VectorLite
{
    /**
     * The similarity given to a pair of vectors that can't be compared -
     * different lengths (e.g. halfway through re-embedding with another
     * model) or a missing vector. It's the lowest possible cosine
     * similarity, the same score VectorModelCollection gives a model with
     * no vector, so such rows sort last and fail any similarity threshold.
     */
    public const NON_MATCHING_SIMILARITY = -1.0;

    /**
     * The key the similarity cache is kept under in the "cache_driver" store.
     */
    private const CACHE_KEY = 'vector-lite:similarities';

    /**
     * How many rows one UPDATE statement moves to their clusters. Kept
     * small on purpose: each row is a branch of a CASE expression that the
     * database walks through for every row of the statement.
     */
    private const ASSIGNMENTS_PER_STATEMENT = 64;

    /**
     * How full rebuildClusters() plans its clusters, as a share of
     * "clusters_size": room to grow before the first one has to be cut.
     */
    private const REBUILD_FILL = 0.7;

    /**
     * The name the vector a row is clustered by is selected under.
     */
    private const CLUSTERING_VECTOR = 'vl_clustering_vector';

    /**
     * The size of the "seen once" filter of the unpacked-vector cache, in
     * bytes. A power of two.
     */
    private const SEEN_SLOTS = 1048576;

    /**
     * How often a transaction that changes clusters is tried when another
     * one got in its way (a deadlock on MySQL, a busy SQLite database). It
     * reads what it changes again each time, so trying again is safe.
     */
    private const TRANSACTION_ATTEMPTS = 3;

    /**
     * Above this many bytes of member vectors, a cluster is cut in two
     * without reading all of its members at once - see splitLargeCluster().
     */
    private const SPLIT_MEMORY = 33554432;

    /**
     * Two similarities closer than this are a tie when a large cluster's
     * members are divided between its two halves.
     */
    private const TIE = 1e-6;

    /**
     * SPLIT_MEMORY, unless a test lowered it; reset() puts it back.
     *
     * @internal
     */
    private static int $splitMemory = self::SPLIT_MEMORY;

    protected string $clusterTable = '';

    protected string $clusterModelName = '';

    protected string $clusterForeignKey = '';

    protected string $matchColumn = '';

    protected int $maxClusterSize = 500;

    protected string $countColumn = '';

    protected string $modelClass = '';

    protected string $clusterClass = '';

    protected string $modelTable = '';

    protected string $smallVector = '';

    protected string $keyName = 'id';

    protected string $clusterKeyName = 'id';

    /**
     * Whether the keys of the model, and of its cluster model, are integers.
     */
    private bool $numericKeys = true;

    private bool $numericClusterKeys = true;

    /**
     * The vector column of the model, and of its cluster model.
     */
    protected string $vectorColumn = 'vector';

    protected string $clusterVectorColumn = 'vector';

    protected ?Connection $connection = null;

    protected ?VectorModel $clusterPrototype = null;

    private bool $sqlite = false;

    /**
     * @deprecated Cluster counts are updated in the database right away; nothing is collected here anymore.
     */
    public static array $clusterCache = [];

    /**
     * Unpacked vectors by their hash, so a vector that is compared again
     * (PHP path only) is not unpacked again. Bounded by "cache_memory_limit".
     */
    public static $cache = [];

    /**
     * Similarities already computed, as [query hash][target hash]. Bounded
     * by "cache_max_similarities".
     */
    public static $dot = [];

    /**
     * @deprecated The clusters of other databases than SQLite are read through Support\ClusterIndex now.
     */
    public static ?ClusterCache $clusterListCache = null;

    // The config snapshot the per-row code works from - see init().
    private static bool $initialized = false;

    private static ?string $driver = null;

    private static int $cacheTime = 3600;

    private static bool $useClusteringDimensions = false;

    private static int $dimensions = 0;

    private static ?ReduceBy $reduceByMethod = null;

    private static int $cacheLimit = 0;

    private static int $cacheBytes = 0;

    // Which vectors came by once already - see unpackAndRemember().
    private static ?string $seen = null;

    private static int $seenCount = 0;

    private static int $cacheHits = 0;

    private static bool $cacheVectors = true;

    private static int $dotLimit = 0;

    private static int $dotCount = 0;

    private static bool $dotDirty = false;

    private static bool $dotLoaded = false;

    // PHP path: the query vector of the last comparison, unpacked. A search
    // compares one query with many rows, so this saves an unpack() per row.
    private static ?string $queryBinary = null;

    private static array $queryVector = [];

    // The last vector that was reduced to the clustering dimensions.
    private static ?string $reducedSource = null;

    private static string $reducedBinary = '';

    /**
     * Table and column names, per model class.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $names = [];

    /**
     * The cluster tables known to exist, per PDO (per actual database).
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    private static ?WeakMap $tables = null;

    /**
     * Whether a model class has a cluster class next to it.
     *
     * @var array<string, bool>
     */
    private static array $clusterClasses = [];

    /**
     * Whether a column exists, as "table.column" => bool, per PDO.
     *
     * @var WeakMap<object, array<string, bool>>|null
     */
    private static ?WeakMap $columns = null;

    /**
     * Reads the settings the per-row code needs into static properties, once.
     * VectorLiteConfig calls forgetConfig() when the config changes.
     */
    private static function init(): void
    {
        $config = VectorLiteConfig::getInstance();
        if (self::$driver !== $config->cacheDriver) {
            // Another store (or none): it is read when a cached similarity is first looked up.
            self::$dotLoaded = false;
        }
        self::$driver = $config->cacheDriver;
        self::$cacheTime = $config->cacheTime;
        self::$cacheLimit = $config->cacheMemoryLimit;
        self::$dotLimit = $config->cacheMaxSimilarities;
        self::$useClusteringDimensions = $config->useClusteringDimensions;
        self::$dimensions = $config->clusteringDimensions;
        self::$reduceByMethod = self::reductionMethod($config->reductionMethod);
        self::$initialized = true;

        // A limit that was lowered holds from now on, not only for what is added.
        if (self::$dotCount > self::$dotLimit) {
            self::$dot = [];
            self::$dotCount = 0;
        }
        if (self::$cacheBytes > self::$cacheLimit) {
            self::$cache = [];
            self::$cacheBytes = 0;
        }
    }

    /**
     * A configured cache_driver keeps the similarities between requests:
     * they are read back once, on the first lookup of a cached similarity -
     * not by a request that only saves models, or computes in C. No more
     * than "cache_max_similarities" of them, whatever the store holds.
     */
    private static function loadSimilarities(): void
    {
        self::$dotLoaded = true;
        if (! self::$driver || self::$dotLimit <= 0 || self::$dot !== []) {
            return;
        }

        try {
            $stored = Cache::store(self::$driver)->get(self::CACHE_KEY);
        } catch (Throwable) {
            return;
        }
        if (! is_array($stored)) {
            return;
        }

        $count = 0;
        foreach ($stored as $queryId => $similarities) {
            if (! is_array($similarities)) {
                continue;
            }
            if ($count + count($similarities) > self::$dotLimit) {
                break;
            }
            self::$dot[$queryId] = $similarities;
            $count += count($similarities);
        }
        self::$dotCount = $count;
    }

    /**
     * Makes sure the snapshot is that of the current config. Called per
     * operation (a model saved, a query built) - never per row: the SQL
     * functions work from whatever snapshot there is.
     */
    private static function config(): void
    {
        // Notices a changed config, and calls forgetConfig() if so.
        VectorLiteConfig::getInstance();

        if (! self::$initialized) {
            self::init();
        }
    }

    /**
     * Forget the config snapshot: the next use reads the config again. The
     * caches stay - they are keyed by the vectors themselves.
     *
     * @internal
     */
    public static function forgetConfig(): void
    {
        self::$initialized = false;
        self::$reducedSource = null;
        self::$reducedBinary = '';
        // Column names come from the config ("vector_column") too.
        self::$names = [];
    }

    /**
     * Forget the lazily-initialized config snapshot and every in-process
     * cache, e.g. between tests that change vector-lite config.
     */
    public static function reset(): void
    {
        self::forgetConfig();
        self::$names = [];
        self::$tables = null;
        self::$columns = null;
        self::$dotLoaded = false;
        self::$clusterClasses = [];
        self::$splitMemory = self::SPLIT_MEMORY;
        ClusterIndex::reset();
        VectorLiteFfi::reset();
        self::flushMemoryCache();
    }

    /**
     * Forget the in-process unpacked-vector and similarity caches. They only
     * memoize, so this is always safe. Both are bounded, so there is rarely
     * a reason to call it.
     */
    public static function flushMemoryCache(): void
    {
        self::$cache = [];
        self::$cacheBytes = 0;
        self::$seen = null;
        self::$seenCount = 0;
        self::$cacheHits = 0;
        self::$cacheVectors = true;
        self::$dot = [];
        self::$dotCount = 0;
        self::$dotDirty = false;
        self::$queryBinary = null;
        self::$queryVector = [];
    }

    /**
     * Writes the similarity cache to the "cache_driver" store, if there is
     * one and anything new was computed. Runs once when the application
     * terminates; a long-running worker can call it between jobs.
     */
    public static function persistCache(): void
    {
        if (! self::$dotDirty || ! self::$driver || self::$dot === []) {
            return;
        }

        self::$dotDirty = false;
        try {
            Cache::store(self::$driver)->put(self::CACHE_KEY, self::$dot, self::$cacheTime);
        } catch (Throwable $exception) {
            // Only a cache: never let it fail the request that is ending.
            report($exception);
        }
    }

    /**
     * Whether the model's own connection is SQLite - where similarity is
     * computed in SQL. The default connection being SQLite says nothing
     * about a model on another one.
     */
    public static function usesSqlite(VectorModel $model): bool
    {
        return $model->getConnection()->getDriverName() === 'sqlite';
    }

    /**
     * The clusters of a model, or null when it has none: a cluster model
     * itself, no {Model}Cluster class, or no cluster table (yet).
     */
    public static function clustering(VectorModel $model): ?self
    {
        if (! (self::$clusterClasses[$model::class] ??= ! $model->isCluster() && class_exists($model->getClusterClass()))) {
            return null;
        }

        $connection = $model->getConnection();
        $table = $model->getClusterTableName();

        self::$tables ??= new WeakMap;
        $owner = self::database($connection);
        if (! isset(self::$tables[$owner][$table])) {
            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                return null;
            }

            $known = self::$tables[$owner] ?? [];
            $known[$table] = true;
            self::$tables[$owner] = $known;
        }

        return new self($model);
    }

    /**
     * Whether a table has a column - asked once per database.
     *
     * @internal
     */
    public static function hasColumn(Connection $connection, string $table, string $column): bool
    {
        self::$columns ??= new WeakMap;
        $owner = self::database($connection);
        $known = self::$columns[$owner] ?? [];
        $key = $table.'.'.$column;

        if (! isset($known[$key])) {
            $known[$key] = $connection->getSchemaBuilder()->hasColumn($table, $column);
            self::$columns[$owner] = $known;
        }

        return $known[$key];
    }

    /**
     * The object that stands for the database a connection talks to: its PDO.
     * What is remembered per database goes with it when the connection is
     * pointed somewhere else.
     *
     * A connection that has no PDO yet - not used so far, or disconnected -
     * is connected to get at the one its next query runs on; with $connect
     * off the answer is null instead.
     *
     * @internal
     */
    public static function database(Connection $connection, bool $connect = true): ?object
    {
        $pdo = $connection->getRawPdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }

        if (! $connect) {
            return null;
        }

        try {
            if ($pdo === null) {
                $connection->reconnect();
            }
            $connection->getPdo();
        } catch (Throwable) {
            // The query that follows says what is wrong with the connection.
            return $connection;
        }

        $pdo = $connection->getRawPdo();

        return $pdo instanceof PDO ? $pdo : $connection;
    }

    /**
     * Runs one of the process*() methods for a model event, if the model is
     * clustered at all.
     *
     * @internal
     */
    public static function handle(VectorModel $model, string $method): void
    {
        $clustering = self::clustering($model);
        if ($clustering === null) {
            return;
        }

        try {
            $clustering->{$method}($model);
        } catch (QueryException $exception) {
            // The cluster table was known to exist; if it was dropped since,
            // the model simply isn't clustered anymore.
            self::$tables = null;
            if (self::clustering($model) !== null) {
                throw $exception;
            }
        }
    }

    public function __construct(?VectorModel $model = null)
    {
        if (! $model) {
            return;
        }

        if ($model->isCluster() && class_exists($model->getModelClass())) {
            // Asked through the cluster model: it is about its model's clusters.
            $connectionName = $model->getConnectionName();
            $modelClass = $model->getModelClass();
            $model = new $modelClass;
            $model->setConnection($connectionName);
        }

        $config = VectorLiteConfig::getInstance();
        $names = self::names($model);

        $this->modelClass = $names['modelClass'];
        $this->modelTable = $names['modelTable'];
        $this->keyName = $names['keyName'];
        $this->vectorColumn = $names['vectorColumn'];
        $this->clusterTable = $names['clusterTable'];
        $this->clusterForeignKey = $names['clusterForeignKey'];
        $this->matchColumn = $names['matchColumn'];
        $this->countColumn = $names['countColumn'];
        $this->clusterModelName = $this->clusterClass = $names['clusterClass'];
        $this->clusterKeyName = $names['clusterKeyName'];
        $this->numericKeys = $names['numericKeys'];
        $this->numericClusterKeys = $names['numericClusterKeys'];
        $this->clusterVectorColumn = $names['clusterVectorColumn'];
        $this->clusterPrototype = $names['clusterPrototype'];

        $this->maxClusterSize = $config->maxClusterSize;
        $this->smallVector = $config->useClusteringDimensions ? '_small' : '';
        $this->connection = $model->getConnection();
        $this->sqlite = $this->connection->getDriverName() === 'sqlite';
    }

    /**
     * @return array<string, mixed>
     */
    private static function names(VectorModel $model): array
    {
        $modelClass = get_class($model);
        $modelTable = $model->getTable();
        $key = $modelClass.'|'.$modelTable;

        if (isset(self::$names[$key])) {
            return self::$names[$key];
        }

        $clusterTable = $model->getClusterTableName();
        $clusterSingular = Str::singular($clusterTable);
        $clusterClass = $model->getClusterClass();
        /** @var VectorModel|null $clusterPrototype */
        $clusterPrototype = class_exists($clusterClass) ? new $clusterClass : null;

        return self::$names[$key] = [
            'modelClass' => $modelClass,
            'modelTable' => $modelTable,
            'keyName' => $model->getKeyName(),
            'vectorColumn' => $model::vectorColumn(),
            'clusterTable' => $clusterTable,
            'clusterForeignKey' => $clusterSingular.'_id',
            'matchColumn' => $clusterSingular.'_match',
            // e.g., if your model table is "vectors", this is "vector_count"
            'countColumn' => Str::singular($modelTable).'_count',
            'clusterClass' => $clusterClass,
            'clusterKeyName' => $clusterPrototype?->getKeyName() ?? 'id',
            'numericKeys' => in_array($model->getKeyType(), ['int', 'integer'], true),
            'numericClusterKeys' => $clusterPrototype === null || in_array($clusterPrototype->getKeyType(), ['int', 'integer'], true),
            'clusterVectorColumn' => $clusterPrototype ? $clusterPrototype::vectorColumn() : $model::vectorColumn(),
            'clusterPrototype' => $clusterPrototype,
        ];
    }

    /**
     * A model is about to be deleted: note which cluster its row is in. The
     * model may say otherwise - it can have been loaded before a split,
     * caused by another save, moved its row to another cluster - and the row
     * may be gone already, deleted through another copy of the model; then
     * it is in no cluster, and no count is lowered for it.
     *
     * VectorModel::delete() deletes a clustered model in a transaction. In
     * one, the row is locked from here on: it stays in that cluster until it
     * is deleted, and the cluster's count is lowered (processDelete()) in
     * the same transaction.
     */
    public function processDeleting(VectorModel $model): void
    {
        $locked = $this->connection->transactionLevel() > 0;
        if ($locked) {
            $this->lockClusters([self::rawAttribute($model, $this->clusterForeignKey)], true);
        }

        $clusterId = $this->clusterOfRow($model, $locked);
        $model->setAttribute($this->clusterForeignKey, $clusterId === false ? null : $clusterId);
        $model->syncOriginalAttribute($this->clusterForeignKey);
    }

    /**
     * A model was deleted: its cluster has one member less.
     */
    public function processDelete(VectorModel $model)
    {
        $clusterId = self::rawAttribute($model, $this->clusterForeignKey);
        if ($clusterId !== null) {
            $this->adjustCount($clusterId, -1);
        }
    }

    /**
     * A model's vector changed: move it to the cluster it now belongs to.
     */
    public function processUpdated(VectorModel $model): void
    {
        $vector = self::clusteringBinaryOf($model);

        if ($vector === null) {
            // It has no vector anymore, so it is in no cluster either.
            $this->connection->transaction(function () use ($model) {
                $this->lockClusters([self::rawAttribute($model, $this->clusterForeignKey)]);

                // A write first: the transaction has the write lock from here on.
                $this->models()->where($this->keyName, $model->getKey())->update([$this->matchColumn => null]);

                $clusterId = $this->clusterOfRow($model);
                if ($clusterId === false) {
                    return;
                }

                // The row leaves first, so that a cluster it emptied is seen to be empty.
                $this->writeAssignment($model, null, null);
                if ($clusterId !== null) {
                    $this->adjustCount($clusterId, -1);
                }
            }, self::TRANSACTION_ATTEMPTS);

            return;
        }

        $this->assign($model, $vector, self::rawAttribute($model, $this->clusterForeignKey));
    }

    /**
     * A model with a vector was created: put it in the closest cluster, or
     * in a new one when there is none it can be compared with.
     */
    public function processCreated(VectorModel $model): void
    {
        if (self::rawAttribute($model, $this->clusterForeignKey) !== null) {
            return;
        }

        $vector = self::clusteringBinaryOf($model);
        if ($vector !== null) {
            // Its row was inserted a moment ago: it is in no cluster, most likely.
            $this->assign($model, $vector, null, true);
        }
    }

    /**
     * The ids of the clusters closest to a packed vector (in the clustering
     * dimensions), closest first.
     *
     * @param  int|null  $amount  how many; null for "clusters_to_search", which
     *                            by default is the square root of the number of clusters
     * @param  int  $atLeast  the fewest to return when $amount is null
     * @return list<int|string> empty when there is no cluster the vector can be compared with
     */
    public function closestClusterIds(string $clusteringVector, ?int $amount = null, int $atLeast = 1): array
    {
        $similarities = $this->index()->similarities($this->connection, $clusteringVector);
        if ($similarities === []) {
            return [];
        }

        $amount ??= max($atLeast, VectorLiteConfig::getInstance()->clustersToSearch ?? (int) ceil(sqrt(count($similarities))));

        return array_slice(array_keys($similarities), 0, max(1, $amount));
    }

    /**
     * How many clusters the model has.
     */
    public function clusterCount(): int
    {
        return $this->index()->count($this->connection);
    }

    /**
     * Numbers about the clusters of the model, for `vector-lite:status`.
     *
     * @return array{table: string, foreign_key: string, rows: int, unclustered: int, clusters: int, smallest: int, largest: int, average: float, limit: int, searched: int, indexed: ?bool}
     *                                                                                                                                                                                       "rows" are the rows with a vector; "searched" is how many clusters a search looks
     *                                                                                                                                                                                       in by default; "indexed" is whether the foreign key has an index (null: unknown)
     */
    public function statistics(): array
    {
        $grammar = $this->connection->getQueryGrammar();
        $count = $grammar->wrap($this->countColumn);
        $clusters = $this->clusters()
            ->selectRaw("count(*) as vl_clusters, min({$count}) as vl_smallest, max({$count}) as vl_largest, sum({$count}) as vl_members")
            ->first();

        $total = (int) ($clusters->vl_clusters ?? 0);

        return [
            'table' => $this->clusterTable,
            'foreign_key' => $this->clusterForeignKey,
            'rows' => $this->models()->whereNotNull($this->vectorColumn)->count(),
            'unclustered' => $this->models()->whereNotNull($this->vectorColumn)->whereNull($this->clusterForeignKey)->count(),
            'clusters' => $total,
            'smallest' => (int) ($clusters->vl_smallest ?? 0),
            'largest' => (int) ($clusters->vl_largest ?? 0),
            'average' => $total > 0 ? (int) ($clusters->vl_members ?? 0) / $total : 0.0,
            'limit' => $this->maxClusterSize,
            'searched' => $total > 0 ? min($total, VectorLiteConfig::getInstance()->clustersToSearch ?? (int) ceil(sqrt($total))) : 0,
            'indexed' => $this->foreignKeyIsIndexed(),
        ];
    }

    /**
     * Whether an index starts with the cluster foreign key - what lets a
     * search read only the rows of the clusters it picked. Null when the
     * database can't be asked.
     */
    private function foreignKeyIsIndexed(): ?bool
    {
        $schema = $this->connection->getSchemaBuilder();
        // @phpstan-ignore function.alreadyNarrowedType (not in the oldest Laravel 10 releases)
        if (! method_exists($schema, 'getIndexes')) {
            return null;
        }

        try {
            foreach ($schema->getIndexes($this->modelTable) as $index) {
                if (($index['columns'][0] ?? null) === $this->clusterForeignKey) {
                    return true;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return false;
    }

    /**
     * Replaces every cluster of this model with new ones, computed from all
     * rows at once (k-means). Run it after loading many rows, from time to
     * time on a table that changes a lot, and after re-embedding with
     * another model or dimensions (the old cluster vectors are in the old
     * space) - `php artisan vector-lite:recluster` does.
     *
     * The table stays usable meanwhile: the new clusters are created first,
     * the rows move to them chunk by chunk, and the old clusters go last.
     *
     * @param  (callable(): void)|null  $advance  called once per clustered row, e.g. for a progress bar
     * @param  int  $chunkSize  rows read, and moved in one transaction, at a time
     * @param  bool  $reproject  compute the reduced ("_small") vector of every row again first - needed
     *                           after changing "clustering_dimensions" or "reduction_method", and done
     *                           automatically when the stored ones have another length than the config asks for
     * @return int the number of rows clustered
     */
    public function rebuildClusters(?callable $advance = null, int $chunkSize = 500, bool $reproject = false): int
    {
        $connection = $this->connection;
        $chunkSize = max(1, $chunkSize);
        $column = self::CLUSTERING_VECTOR;

        $this->ensureReducedColumns();
        $this->index()->forget();

        // Every cluster there is now is replaced by what is built below. Keys
        // that count up tell old from new by themselves; of any other kind
        // (UUIDs, which need not be in order) the old ones are listed.
        $countingKeys = $this->clusterPrototype?->getIncrementing() ?? true;
        $lastOldCluster = $countingKeys ? $this->clusters()->max($this->clusterKeyName) : null;
        $oldClusters = $countingKeys ? null : $this->clusters()->pluck($this->clusterKeyName)->all();
        $old = ['last' => $lastOldCluster, 'ids' => $oldClusters === null ? null : array_fill_keys(array_map('strval', $oldClusters), true)];

        if ($this->smallVector !== '') {
            $reproject = $reproject || $this->reducedVectorsAreOutdated();
            if ($reproject || $this->reducedVectorsAreMissing()) {
                $this->reduceVectors($chunkSize, $reproject);
            }
        }

        $total = $this->models()->whereNotNull($this->vectorColumn)->count();
        $clustered = 0;
        $bytes = 0;

        if ($total > 0) {
            $wanted = (int) ceil($total / max(1, (int) floor($this->maxClusterSize * self::REBUILD_FILL)));
            [$sample, $bytes] = $this->sampleVectors($total, $wanted);

            if ($sample !== []) {
                $kmeans = KMeans::train($sample, $wanted);
                unset($sample);

                $clusterIds = $connection->transaction(function () use ($kmeans) {
                    $ids = [];
                    for ($index = 0; $index < $kmeans->count(); $index++) {
                        $ids[] = $this->insertCluster($this->centroidAttributes($kmeans->centroid($index)) + [$this->countColumn => 0]);
                    }

                    return $ids;
                });

                // Per new cluster, the member most like its centroid.
                $closest = [];
                $version = $this->versionColumn();

                $this->models()
                    ->whereNotNull($this->vectorColumn)
                    ->select([...$this->clusteringColumns(), $connection->raw($version.' as vl_version')])
                    ->chunkById($chunkSize, function ($rows) use ($connection, $kmeans, $clusterIds, $old, $column, $bytes, $advance, &$closest, &$clustered) {
                        $keys = [];
                        $vectors = [];
                        $versions = [];
                        foreach ($rows as $row) {
                            $vector = $row->{$column};
                            if (is_string($vector) && strlen($vector) === $bytes) {
                                $keys[] = $row->{$this->keyName};
                                $vectors[] = $vector;
                                $versions[] = $row->vl_version;
                            }
                        }

                        if ($keys === []) {
                            return;
                        }

                        [$indexes, $similarities] = $kmeans->assign($vectors);

                        $assignments = [];
                        $added = [];
                        foreach ($keys as $position => $key) {
                            $index = $indexes[$position];
                            $similarity = $similarities[$position];
                            $clusterId = $clusterIds[$index];

                            $assignments[] = [$key, $clusterId, $similarity, $versions[$position]];
                            $added[$clusterId] = ($added[$clusterId] ?? 0) + 1;
                            if (! isset($closest[$index]) || $similarity > $closest[$index][0]) {
                                $closest[$index] = [$similarity, $key];
                            }
                        }

                        $moved = $connection->transaction(fn () => $this->moveToNewClusters($assignments, $added, $old), self::TRANSACTION_ATTEMPTS);

                        $clustered += $moved;
                        if ($advance) {
                            for ($row = 0; $row < $moved; $row++) {
                                $advance();
                            }
                        }
                    }, $this->keyName);

                if ($this->smallVector !== '') {
                    // The cluster's full vector: that of its most typical member.
                    $connection->transaction(function () use ($closest, $clusterIds) {
                        foreach ($closest as $index => [$similarity, $key]) {
                            $representative = $this->representativeAttributes($key);
                            if ($representative !== []) {
                                $this->clusters()->where($this->clusterKeyName, $clusterIds[$index])->update($representative);
                            }
                        }
                    });
                }
            }
        }

        $clustered += $this->replaceOldClusters($lastOldCluster, $oldClusters, $chunkSize, $advance);
        $this->splitOversizedClusters($bytes);

        $this->index()->forget();
        self::flushMemoryCache();

        return $clustered;
    }

    /**
     * @deprecated Counts are updated in the database right away - this does that too now.
     */
    public function cacheClusterOperation($cluster, $add = 1): void
    {
        if ($this->connection !== null && is_object($cluster) && isset($cluster->id)) {
            $this->adjustCount($cluster->id, (int) $add);
        }
    }

    /**
     * Puts a model in the cluster closest to its vector.
     *
     * @param  string  $vector  the model's vector in the clustering dimensions, packed
     * @param  int|string|null  $current  the cluster the model says it is in. Only a hint: the model
     *                                    may have been loaded before a split moved its row, so where
     *                                    the row is gets read from the database before anything is counted
     * @param  bool  $fresh  the row was only just inserted, by this process: it is most likely in no
     *                       cluster, which is checked by the write that puts it in one - unless a rebuild
     *                       placed it in the moment between, nothing is read for it
     */
    private function assign(VectorModel $model, string $vector, int|string|null $current, bool $fresh = false): void
    {
        $connection = $this->connection;
        $index = $this->index();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $nearest = $index->nearest($connection, $vector);
            if ($nearest === null || $nearest[1] <= self::NON_MATCHING_SIMILARITY) {
                break;
            }

            [$clusterId, $similarity] = $nearest;

            if ($current !== null && (string) $current === (string) $clusterId) {
                // Still closest to the cluster it is in: only the score
                // changes - provided the row is in that cluster. If it is
                // not (or nothing changed, which some databases report the
                // same way), the long way below sorts it out.
                $updated = $this->models()
                    ->where($this->keyName, $model->getKey())
                    ->where($this->clusterForeignKey, $clusterId)
                    ->update([$this->matchColumn => $similarity]);

                if ($updated > 0) {
                    $this->remember($model, $clusterId, $similarity);

                    return;
                }
            }

            // On SQLite the first statement is a write, so the transaction
            // has the write lock up front instead of failing to upgrade a read.
            $joined = $connection->transaction(function () use ($model, $clusterId, $similarity, $current, $fresh) {
                $this->lockClusters([$current, $clusterId]);

                if ($this->clusters()->where($this->clusterKeyName, $clusterId)->increment($this->countColumn) === 0) {
                    return false;
                }

                if (! $fresh || ! $this->claim($model, $clusterId, $similarity)) {
                    $from = $this->clusterOfRow($model);

                    if ($from === false || ($from !== null && (string) $from === (string) $clusterId)) {
                        // The row is gone, or it is in this cluster already: it was counted for nothing.
                        $this->clusters()->where($this->clusterKeyName, $clusterId)->decrement($this->countColumn);
                        if ($from !== false) {
                            $this->writeAssignment($model, $clusterId, $similarity);
                        }

                        return true;
                    }

                    // The row moves first, so that a cluster it emptied is seen to be empty.
                    $this->writeAssignment($model, $clusterId, $similarity);
                    if ($from !== null) {
                        $this->adjustCount($from, -1);
                    }
                }

                $members = (int) $this->clusters()->where($this->clusterKeyName, $clusterId)->value($this->countColumn);
                if ($members > $this->maxClusterSize) {
                    $moved = $this->splitCluster($clusterId);
                    $key = $model->getKey();
                    if (isset($moved[$key])) {
                        $this->remember($model, $moved[$key][0], $moved[$key][1]);
                    }
                }

                return true;
            }, self::TRANSACTION_ATTEMPTS);

            if ($joined) {
                return;
            }

            // The cluster no longer exists: the copy of the clusters was out of date.
            $index->forget();
        }

        // There is no cluster it can be compared with: it starts one, as
        // its centroid - which it is as similar to as it is to itself.
        $similarity = self::cosineSimilarityBinary($vector, $vector);
        if (abs($similarity - 1.0) < 1e-4) {
            $similarity = 1.0;
        }

        $connection->transaction(function () use ($model, $current, $fresh, $similarity) {
            $this->lockClusters([$current], true);

            $clusterId = $this->insertCluster($this->modelAttributes($model) + [$this->countColumn => 1]);
            if ($fresh && $this->claim($model, $clusterId, $similarity)) {
                return;
            }

            $from = $this->clusterOfRow($model);
            if ($from === false) {
                // The row is gone, so the cluster that was started for it goes too.
                $this->clusters()->where($this->clusterKeyName, $clusterId)->delete();

                return;
            }

            $this->writeAssignment($model, $clusterId, $similarity);
            if ($from !== null) {
                $this->adjustCount($from, -1);
            }
        }, self::TRANSACTION_ATTEMPTS);
        $index->forget();
    }

    /**
     * Puts a just-inserted row in a cluster, if it is in none - which it is,
     * unless a rebuild has placed it since it was inserted.
     *
     * @return bool false when the row was not in "no cluster" (or is gone)
     */
    private function claim(VectorModel $model, int|string $clusterId, float $similarity): bool
    {
        $updated = $this->models()
            ->where($this->keyName, $model->getKey())
            ->whereNull($this->clusterForeignKey)
            ->update([$this->clusterForeignKey => $clusterId, $this->matchColumn => $similarity]);

        if ($updated === 0) {
            return false;
        }

        $this->remember($model, $clusterId, $similarity);

        return true;
    }

    /**
     * Takes the locks a change of clusters needs, before any row of the model
     * is read or written.
     *
     * SQLite has one write lock for the whole database, taken by the first
     * write of a transaction; with $writeFirst a write that changes nothing
     * takes it here (when the next statement is a read). Other databases
     * lock rows: the clusters are locked first, in the order of their keys -
     * the way every change of clusters here begins - so that two of them
     * never wait for each other in a circle.
     *
     * @param  list<int|string|null>  $clusterIds
     */
    private function lockClusters(array $clusterIds, bool $writeFirst = false): void
    {
        if ($this->sqlite) {
            if ($writeFirst) {
                $this->clusters()
                    ->whereNull($this->clusterKeyName)
                    ->update([$this->countColumn => $this->connection->raw($this->connection->getQueryGrammar()->wrap($this->countColumn))]);
            }

            return;
        }

        $ids = [];
        foreach ($clusterIds as $clusterId) {
            if ($clusterId !== null) {
                $ids[(string) $clusterId] = $this->clusterKey($clusterId);
            }
        }

        if ($ids !== []) {
            $this->clusters()
                ->whereIn($this->clusterKeyName, array_values($ids))
                ->orderBy($this->clusterKeyName)
                ->lockForUpdate()
                ->pluck($this->clusterKeyName);
        }
    }

    /**
     * The cluster a model's row is in, as the database has it.
     *
     * @param  bool  $lock  inside a transaction: keep the row as it is until the transaction ends
     * @return int|string|false|null null: in no cluster; false: there is no such row (anymore)
     */
    private function clusterOfRow(VectorModel $model, bool $lock = true): int|string|false|null
    {
        $query = $this->models()->where($this->keyName, $model->getKey());

        // The answer decides what is written next: not from a read replica.
        $row = ($lock ? $query->lockForUpdate() : $query->useWritePdo())->first([$this->clusterForeignKey]);

        if ($row === null) {
            return false;
        }

        return $row->{$this->clusterForeignKey};
    }

    /**
     * Cuts a cluster that grew past "clusters_size" in two: the members stay
     * in it or move to a new cluster, and both get their exact centroid.
     *
     * @param  array<int, object>|null  $members  the rows of the cluster (key and clustering vector), if already read
     * @return array<int|string, array{0: int|string, 1: float}> the cluster and score of every member, by model key
     */
    private function splitCluster(int|string $clusterId, ?array $members = null): array
    {
        $column = self::CLUSTERING_VECTOR;
        // Locked: the rows are what they are read to be until the transaction ends.
        $members ??= $this->models()
            ->where($this->clusterForeignKey, $clusterId)
            ->orderBy($this->keyName)
            ->lockForUpdate()
            ->get($this->clusteringColumns())
            ->all();

        $total = count($members);

        // Only vectors of the same length can be told apart: the most common
        // length is what gets cut, anything else stays where it is.
        $byLength = [];
        foreach ($members as $member) {
            $vector = $member->{$column};
            if (is_string($vector) && $vector !== '' && strlen($vector) % 4 === 0) {
                $byLength[strlen($vector)][] = $member;
            }
        }
        usort($byLength, static fn (array $a, array $b): int => count($b) <=> count($a));
        $group = $byLength[0] ?? [];

        if ($total <= $this->maxClusterSize || count($group) < 2) {
            // The count ran ahead of the rows (rows deleted without model
            // events, say), or there is nothing to cut: set it right.
            $this->clusters()->where($this->clusterKeyName, $clusterId)->update([$this->countColumn => $total]);

            return [];
        }

        $keys = [];
        $vectors = [];
        foreach ($group as $member) {
            $keys[] = $member->{$this->keyName};
            $vectors[] = $member->{$column};
        }

        [$staying, $moving, $centroidStaying, $centroidMoving, $similarities] = KMeans::split($vectors);
        if ($staying === [] || $moving === []) {
            $this->clusters()->where($this->clusterKeyName, $clusterId)->update([$this->countColumn => $total]);

            return [];
        }

        $closest = static function (array $positions) use ($similarities, $keys) {
            $best = $positions[0];
            foreach ($positions as $position) {
                if ($similarities[$position] > $similarities[$best]) {
                    $best = $position;
                }
            }

            return $keys[$best];
        };

        $this->clusters()->where($this->clusterKeyName, $clusterId)->update(
            $this->centroidAttributes($centroidStaying, $closest($staying))
            + [$this->countColumn => $total - count($moving)]
            + $this->clusterTimestamps(false)
        );

        $newClusterId = $this->insertCluster(
            $this->centroidAttributes($centroidMoving, $closest($moving)) + [$this->countColumn => count($moving)]
        );

        $assignments = [];
        $result = [];
        foreach ($staying as $position) {
            $assignments[] = [$keys[$position], $clusterId, $similarities[$position]];
            $result[$keys[$position]] = [$clusterId, $similarities[$position]];
        }
        foreach ($moving as $position) {
            $assignments[] = [$keys[$position], $newClusterId, $similarities[$position]];
            $result[$keys[$position]] = [$newClusterId, $similarities[$position]];
        }

        $this->writeAssignments($assignments);
        $this->index()->forget();

        return $result;
    }

    /**
     * After a rebuild: cuts every cluster that came out larger than
     * "clusters_size", until none is. Each cut is a transaction of its own,
     * that locks the cluster before it reads the members.
     *
     * @param  int  $bytes  the length of the vectors rows are clustered by
     */
    private function splitOversizedClusters(int $bytes): void
    {
        // The size each cluster had when it was last cut: one that has it
        // still could not be cut (too few members of one vector length).
        $tried = [];

        for ($round = 0; $round < 64; $round++) {
            $oversized = $this->clusters()
                ->where($this->countColumn, '>', $this->maxClusterSize)
                ->get([$this->clusterKeyName, $this->countColumn]);

            $progress = false;
            foreach ($oversized as $cluster) {
                $clusterId = $cluster->{$this->clusterKeyName};
                $members = (int) $cluster->{$this->countColumn};

                if (($tried[(string) $clusterId] ?? null) === $members) {
                    continue;
                }
                $tried[(string) $clusterId] = $members;
                $progress = true;

                if ($members * max(4, $bytes) > self::$splitMemory) {
                    $this->splitLargeCluster($clusterId, $members);

                    continue;
                }

                $this->connection->transaction(function () use ($clusterId) {
                    $this->lockClusters([$clusterId], true);
                    $this->splitCluster($clusterId);
                }, self::TRANSACTION_ATTEMPTS);
            }

            if (! $progress) {
                return;
            }
        }
    }

    /**
     * Cuts a cluster in two that is too large to read at once - a rebuild of
     * a table with many identical vectors can make one. The two halves are
     * found on an evenly spread sample of the members, and then every member
     * goes to the closer one, a chunk at a time: memory stays bounded, at
     * the price of centroids that are those of the sample, not the exact
     * means. A half that is still too large is cut again.
     */
    private function splitLargeCluster(int|string $clusterId, int $members): void
    {
        $column = self::CLUSTERING_VECTOR;

        $this->connection->transaction(function () use ($clusterId, $members, $column) {
            $this->lockClusters([$clusterId], true);

            $rows = fn () => $this->models()
                ->where($this->clusterForeignKey, $clusterId)
                ->select($this->clusteringColumns())
                ->lockForUpdate();

            $sample = [];
            $sampleKeys = [];
            $length = null;
            $seen = 0;
            $wanted = max(2, (int) floor(self::$splitMemory / 4 / max(4, (int) ($this->vectorBytes($clusterId) ?? 4))));
            $every = max(1, (int) ceil($members / $wanted));

            $rows()->chunkById(2000, function ($chunk) use ($column, $every, $wanted, &$sample, &$sampleKeys, &$length, &$seen) {
                foreach ($chunk as $row) {
                    $vector = $row->{$column};
                    if (! is_string($vector) || $vector === '' || $seen++ % $every !== 0 || count($sample) >= $wanted) {
                        continue;
                    }

                    $length ??= strlen($vector) % 4 === 0 ? strlen($vector) : null;
                    if (strlen($vector) === $length) {
                        $sample[] = $vector;
                        $sampleKeys[] = $row->{$this->keyName};
                    }
                }
            }, $this->keyName);

            if (count($sample) < 2) {
                $this->recount($clusterId);

                return;
            }

            [$staying, $moving, $first, $second, $similarities] = KMeans::split($sample);
            unset($sample);
            if ($staying === [] || $moving === []) {
                $this->recount($clusterId);

                return;
            }

            $closest = static function (array $positions) use ($similarities, $sampleKeys) {
                $best = $positions[0];
                foreach ($positions as $position) {
                    if ($similarities[$position] > $similarities[$best]) {
                        $best = $position;
                    }
                }

                return $sampleKeys[$best];
            };

            $newClusterId = $this->insertCluster(
                $this->centroidAttributes($second, $closest($moving)) + [$this->countColumn => 0]
            );

            $sizes = [0, 0];
            $rows()->chunkById(500, function ($chunk) use ($column, $length, $first, $second, $clusterId, $newClusterId, &$sizes) {
                $keys = [];
                $vectors = [];
                foreach ($chunk as $row) {
                    $vector = $row->{$column};
                    if (is_string($vector) && strlen($vector) === $length) {
                        $keys[] = $row->{$this->keyName};
                        $vectors[] = $vector;
                    }
                }

                $toFirst = self::similaritiesTo($vectors, $first);
                $toSecond = self::similaritiesTo($vectors, $second);

                $assignments = [];
                foreach ($keys as $position => $key) {
                    // A tie goes to the smaller half. Identical vectors are a
                    // tie, though the two centroids made of them can differ
                    // in the last bits: closer than TIE counts as equal.
                    $difference = $toFirst[$position] - $toSecond[$position];
                    $stays = $difference > self::TIE || (abs($difference) <= self::TIE && $sizes[0] <= $sizes[1]);

                    $assignments[] = $stays
                        ? [$key, $clusterId, $toFirst[$position]]
                        : [$key, $newClusterId, $toSecond[$position]];
                    $sizes[$stays ? 0 : 1]++;
                }

                $this->writeAssignments($assignments);
            }, $this->keyName);

            $this->clusters()->where($this->clusterKeyName, $clusterId)->update(
                $this->centroidAttributes($first, $closest($staying)) + $this->clusterTimestamps(false)
            );
            $this->recount($clusterId);
            $this->clusters()->where($this->clusterKeyName, $newClusterId)->update([$this->countColumn => $sizes[1]]);

            // A half that got nothing is no cluster.
            if ($sizes[1] === 0) {
                $this->deleteCluster($newClusterId);
            }
        }, self::TRANSACTION_ATTEMPTS);

        $this->index()->forget();
    }

    /**
     * The similarity of every packed vector to one other, in their order.
     *
     * @param  list<string>  $vectors
     * @return list<float>
     */
    private static function similaritiesTo(array $vectors, string $to): array
    {
        if ($vectors === []) {
            return [];
        }

        if (VectorLiteFfi::supportsBatch()) {
            return VectorLiteFfi::nearest(implode('', $vectors), $to, strlen($to) >> 2)[1];
        }

        return array_map(static fn (string $vector): float => self::cosineSimilarityBinary($vector, $to), $vectors);
    }

    /**
     * The length in bytes of the vector the members of a cluster are clustered by - that of its centroid.
     */
    private function vectorBytes(int|string $clusterId): ?int
    {
        $grammar = $this->connection->getQueryGrammar();
        $vector = $grammar->wrap($this->clusterVectorColumn.$this->smallVector);
        if ($this->smallVector !== '') {
            $vector = 'coalesce('.$vector.', '.$grammar->wrap($this->clusterVectorColumn).')';
        }

        $centroid = $this->clusters()
            ->where($this->clusterKeyName, $clusterId)
            ->first([$this->connection->raw($vector.' as vl_vector')])?->vl_vector;

        return is_string($centroid) && $centroid !== '' ? strlen($centroid) : null;
    }

    /**
     * Sets a cluster's count to the rows that are in it.
     */
    private function recount(int|string $clusterId): void
    {
        $this->clusters()->where($this->clusterKeyName, $clusterId)->update([
            $this->countColumn => $this->models()->where($this->clusterForeignKey, $clusterId)->count(),
        ]);
    }

    /**
     * One chunk of a rebuild: writes the new cluster and score of its rows
     * and counts them in. The rows were read a moment ago and saves keep
     * coming in during a rebuild, so it goes by what the rows are now:
     *
     *  - a row that was deleted since is left out;
     *  - a row whose vector changed (or was removed) since is left out too:
     *    the save that changed it has placed it, and a row it left in an old
     *    cluster is placed at the end;
     *  - a row that is in a cluster that stays - one of this rebuild's, or
     *    one made while it runs - is taken out of that one's count.
     *
     * @param  list<array{0: int|string, 1: int|string, 2: float, 3: mixed}>  $assignments  model key, cluster id, score, version of the row's vector
     * @param  array<int|string, int>  $added  how many of those rows per cluster
     * @param  array{last: int|string|null, ids: array<string, true>|null}  $old  what tells an old cluster from the others
     * @return int the rows moved
     */
    private function moveToNewClusters(array $assignments, array $added, array $old): int
    {
        // The counts first: a write, so the transaction has the write lock
        // (on SQLite), and the clusters before the rows (elsewhere).
        if ($this->addCounts($added) < count($added)) {
            // One of the new clusters is gone: a save joined it during the
            // rebuild and left it again as its only row. The rows meant for
            // it stay where they are, and are placed one by one at the end.
            $existing = [];
            foreach (array_chunk(array_keys($added), 500) as $ids) {
                $existing += array_fill_keys(
                    $this->clusters()->whereIn($this->clusterKeyName, array_map($this->clusterKey(...), $ids))->pluck($this->clusterKeyName)->all(),
                    true
                );
            }

            $assignments = array_values(array_filter(
                $assignments,
                static fn (array $assignment): bool => isset($existing[$assignment[1]])
            ));
        }

        $version = $this->versionColumn();
        $current = [];
        foreach (array_chunk(array_column($assignments, 0), 500) as $keys) {
            $rows = $this->models()
                ->whereIn($this->keyName, $keys)
                ->lockForUpdate()
                ->get([$this->keyName, $this->clusterForeignKey, $this->connection->raw($version.' as vl_version')]);

            foreach ($rows as $row) {
                $current[$row->{$this->keyName}] = [$row->{$this->clusterForeignKey}, $row->vl_version];
            }
        }

        $corrections = [];
        foreach ($assignments as $position => [$key, $clusterId, , $readVersion]) {
            [$was, $nowVersion] = $current[$key] ?? [false, null];

            if ($was === false || $nowVersion !== $readVersion) {
                $corrections[$clusterId] = ($corrections[$clusterId] ?? 0) - 1;
                unset($assignments[$position]);

                continue;
            }

            if ($was !== null && ! self::isOldCluster($was, $old)) {
                $corrections[$was] = ($corrections[$was] ?? 0) - 1;
            }
        }

        $this->writeAssignments(array_values($assignments));
        $this->addCounts($corrections);

        return count($assignments);
    }

    /**
     * Whether a cluster is one of those a rebuild replaces.
     *
     * @param  array{last: int|string|null, ids: array<string, true>|null}  $old
     */
    private static function isOldCluster(int|string $clusterId, array $old): bool
    {
        if ($old['ids'] !== null) {
            return isset($old['ids'][(string) $clusterId]);
        }

        return $old['last'] !== null && $clusterId <= $old['last'];
    }

    /**
     * What tells whether a row's vector changed, as SQL: its "_hash" column,
     * or the vector itself in a table without one.
     */
    private function versionColumn(): string
    {
        $hash = $this->vectorColumn.'_hash';

        return $this->connection->getQueryGrammar()->wrap(
            self::hasColumn($this->connection, $this->modelTable, $hash) ? $hash : $this->vectorColumn
        );
    }

    /**
     * Narrows a query to the row only while its vector is still the one
     * whose version (see versionColumn()) was read.
     */
    private function whereVersion(QueryBuilder $query, mixed $version): QueryBuilder
    {
        $column = $this->versionColumn();

        if ($version === null) {
            return $query->whereRaw($column.' is null');
        }

        // SQLite compares a blob and a text by their kind first, never as
        // equal: the bytes are compared instead.
        return $this->sqlite
            ? $query->whereRaw("hex({$column}) = hex(?)", [$version])
            : $query->whereRaw("{$column} = ?", [$version]);
    }

    /**
     * The last steps of a rebuild: the rows the k-means pass did not move
     * (vectors of another length, rows that lost their vector) leave the old
     * clusters, the old clusters and any new one that stayed empty are
     * deleted, and those rows are placed one by one.
     *
     * @param  int|string|null  $lastOldCluster  with keys that count up: every cluster up to this one is old
     * @param  list<int|string>|null  $oldClusters  with any other kind of key: the old clusters
     * @return int how many rows were placed here
     */
    private function replaceOldClusters(int|string|null $lastOldCluster, ?array $oldClusters, int $chunkSize, ?callable $advance): int
    {
        $connection = $this->connection;

        $this->deleteReplacedClusters($lastOldCluster, $oldClusters);
        $this->index()->forget();

        /** @var class-string<VectorModel> $modelClass */
        $modelClass = $this->modelClass;
        $prototype = new $modelClass;
        $prototype->setConnection($connection->getName());

        $placed = 0;
        $prototype->newQueryWithoutScopes()
            ->useWritePdo()
            ->whereNotNull($this->vectorColumn)
            ->whereNull($this->clusterForeignKey)
            ->chunkById($chunkSize, function ($models) use ($advance, &$placed) {
                foreach ($models as $model) {
                    // Not as a new row: a save may have placed it since it was read.
                    $vector = self::clusteringBinaryOf($model);
                    if ($vector !== null) {
                        $this->assign($model, $vector, null);
                    }

                    $placed++;
                    if ($advance) {
                        $advance();
                    }
                }
            }, $this->keyName);

        return $placed;
    }

    /**
     * Takes the rows that are still in an old cluster out of it, and deletes
     * the old clusters and the new ones that stayed empty.
     *
     * @param  list<int|string>|null  $oldClusters
     */
    private function deleteReplacedClusters(int|string|null $lastOldCluster, ?array $oldClusters = null): void
    {
        $connection = $this->connection;

        // What makes a cluster (or the cluster of a row) an old one.
        /** @var list<callable(QueryBuilder, string): QueryBuilder> $old */
        $old = [];
        if ($oldClusters !== null) {
            foreach (array_chunk($oldClusters, 200) as $ids) {
                $old[] = static fn (QueryBuilder $query, string $column): QueryBuilder => $query->whereIn($column, $ids);
            }
        } elseif ($lastOldCluster !== null) {
            $old[] = static fn (QueryBuilder $query, string $column): QueryBuilder => $query->where($column, '<=', $lastOldCluster);
        }

        $leaveOldClusters = function () use ($old) {
            foreach ($old as $isOld) {
                $isOld($this->models()->whereNotNull($this->clusterForeignKey), $this->clusterForeignKey)
                    ->update([$this->clusterForeignKey => null, $this->matchColumn => null]);
            }
        };

        // The clusters that are still used by a row.
        $used = fn () => $this->models()->select($this->clusterForeignKey)->whereNotNull($this->clusterForeignKey);

        $delete = function () use ($old, $leaveOldClusters, $used) {
            // The first statement writes, so the rest of the transaction has
            // the write lock: nothing joins an old cluster meanwhile.
            $leaveOldClusters();
            foreach ($old as $isOld) {
                $isOld($this->clusters(), $this->clusterKeyName)->delete();
            }

            // What is left without a row: new clusters nothing was closest
            // to. Never one a row points at, whatever its count says.
            $this->clusters()
                ->where($this->countColumn, '<=', 0)
                ->whereNotIn($this->clusterKeyName, $used())
                ->delete();
        };

        // For every cluster it deletes, SQLite checks that no row still
        // points at it - by reading the whole table if the foreign key column
        // has no index, which made this one statement take longer than
        // everything else together. No row does (see above), and nothing
        // else can write to the database meanwhile, so the check is turned
        // off for these statements - unless some other table points at the
        // clusters too. It can only be turned off outside a transaction;
        // inside one of the caller's, the slow way it is.
        $unchecked = false;
        if (
            $connection->getDriverName() === 'sqlite'
            && $connection->transactionLevel() === 0
            && $this->foreignKeyIsIndexed() !== true
            && $this->onlyTheModelReferencesTheClusters()
        ) {
            $enforced = $connection->selectFromWriteConnection('pragma foreign_keys');
            if ((int) (array_values((array) ($enforced[0] ?? []))[0] ?? 0) === 1) {
                $connection->statement('pragma foreign_keys = off');
                $unchecked = true;
            }
        }

        try {
            $connection->transaction($delete);
        } catch (QueryException) {
            // Something still points at an old cluster: a row that joined it
            // in between (another database than SQLite), or a row of some
            // other table. One by one then: what can go goes, and what can't
            // is retired.
            $leaveOldClusters();

            $retired = 0;
            foreach ($old as $isOld) {
                $ids = $isOld($this->clusters(), $this->clusterKeyName)->pluck($this->clusterKeyName)->all();
                foreach ($ids as $clusterId) {
                    if (! $this->deleteCluster($clusterId)) {
                        $retired += $this->retireCluster($clusterId) ? 1 : 0;
                    }
                }
            }

            foreach ($this->clusters()->where($this->countColumn, '<=', 0)->whereNotIn($this->clusterKeyName, $used())->pluck($this->clusterKeyName) as $clusterId) {
                $this->deleteCluster($clusterId);
            }

            if ($retired > 0) {
                Log::warning(sprintf(
                    'vector-lite: %d replaced clusters in "%s" could not be deleted - another table refers to them. '
                    .'They no longer have a vector, so no search or save uses them; the next rebuild tries to delete them again.',
                    $retired,
                    $this->clusterTable
                ));
            }
        } finally {
            if ($unchecked) {
                $connection->statement('pragma foreign_keys = on');
            }
        }
    }

    /**
     * Deletes one cluster that no row of the model is in.
     *
     * @return bool false when something else still refers to it
     */
    private function deleteCluster(int|string $clusterId): bool
    {
        try {
            $this->clusters()
                ->where($this->clusterKeyName, $clusterId)
                ->whereNotExists(fn ($query) => $query
                    ->selectRaw('1')
                    ->from($this->modelTable)
                    ->whereColumn($this->modelTable.'.'.$this->clusterForeignKey, $this->clusterTable.'.'.$this->clusterKeyName))
                ->delete();

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * Takes a cluster that can't be deleted out of use: without a vector no
     * search looks in it and no row joins it, and its count is that of the
     * rows still in it. One that has rows again is left as it is.
     *
     * @return bool whether it was retired
     */
    private function retireCluster(int|string $clusterId): bool
    {
        if ($this->models()->where($this->clusterForeignKey, $clusterId)->exists()) {
            return false;
        }

        $column = $this->clusterVectorColumn;
        $vectors = [$column => null, $column.'_norm' => null, $column.'_hash' => null];
        if ($this->smallVector !== '') {
            $vectors += [$column.'_small' => null, $column.'_small_norm' => null, $column.'_small_hash' => null];
        }

        $this->clusters()->where($this->clusterKeyName, $clusterId)->update($vectors + [$this->countColumn => 0]);

        return true;
    }

    /**
     * SQLite: whether the cluster foreign key of the model's table is the
     * only foreign key, of any table, to the cluster table. False when that
     * can't be found out.
     */
    private function onlyTheModelReferencesTheClusters(): bool
    {
        $prefix = $this->connection->getTablePrefix();

        try {
            $references = $this->connection->selectFromWriteConnection(
                'select count(*) as vl_references from sqlite_master as m, pragma_foreign_key_list(m.name) as f '
                ."where m.type = 'table' and lower(f.\"table\") = lower(?) "
                .'and not (lower(m.name) = lower(?) and lower(f."from") = lower(?))',
                [$prefix.$this->clusterTable, $prefix.$this->modelTable, $this->clusterForeignKey]
            );
        } catch (Throwable) {
            return false;
        }

        return (int) (array_values((array) ($references[0] ?? []))[0] ?? 1) === 0;
    }

    /**
     * Whether any stored reduced vector was made with another
     * "clustering_dimensions" than the current one.
     */
    private function reducedVectorsAreOutdated(): bool
    {
        self::config();
        $small = $this->vectorColumn.'_small';

        return $this->models()
            ->whereNotNull($this->vectorColumn)
            ->whereNotNull($small)
            ->whereRaw($this->byteLength($small).' <> ?', [self::$dimensions * 4])
            ->exists();
    }

    /**
     * Whether there are rows with a vector long enough to be reduced, but no
     * reduced vector - rows from before "use_clustering_dimensions" was
     * turned on, or inserted in bulk.
     */
    private function reducedVectorsAreMissing(): bool
    {
        self::config();

        return $this->models()
            ->whereNotNull($this->vectorColumn)
            ->whereNull($this->vectorColumn.'_small')
            ->whereRaw($this->byteLength($this->vectorColumn).' > ?', [self::$dimensions * 4])
            ->exists();
    }

    /**
     * The length of a column in bytes, as SQL. PDO hands a packed vector to
     * SQLite as text, and SQLite's length() of a text counts characters up to
     * the first zero byte - a blob's length is its size in bytes.
     */
    private function byteLength(string $column): string
    {
        $column = $this->connection->getQueryGrammar()->wrap($column);

        return match ($this->connection->getDriverName()) {
            'sqlite' => "length(cast({$column} as blob))",
            'pgsql' => "octet_length({$column})",
            'sqlsrv' => "datalength({$column})",
            default => "length({$column})",
        };
    }

    /**
     * With "use_clustering_dimensions" on, rows are clustered by their
     * "_small" vector: the tables need those columns. They are only made by
     * the migration macros when the setting was on at the time.
     */
    private function ensureReducedColumns(): void
    {
        if ($this->smallVector === '') {
            return;
        }

        foreach ([[$this->modelTable, $this->vectorColumn], [$this->clusterTable, $this->clusterVectorColumn]] as [$table, $column]) {
            if (! self::hasColumn($this->connection, $table, $column.'_small')) {
                throw new \RuntimeException(sprintf(
                    'VectorLite: "use_clustering_dimensions" is on, but the "%1$s" table has no "%2$s_small" columns. '
                    .'Add them in a migration, to the model\'s table and to its cluster table: '
                    .'$table->binary(\'%2$s_small\')->nullable(); $table->float(\'%2$s_small_norm\')->nullable(); '
                    .'$table->string(\'%2$s_small_hash\')->nullable()->index(); - or turn the setting off.',
                    $table,
                    $column
                ));
            }
        }
    }

    /**
     * Fills in the reduced ("_small") vector of the rows that have a vector
     * to reduce but no reduced one - or of every such row.
     */
    private function reduceVectors(int $chunkSize, bool $all): void
    {
        $small = $this->vectorColumn.'_small';

        $this->models()
            ->whereNotNull($this->vectorColumn)
            ->when(! $all, fn ($query) => $query->whereNull($small))
            ->select([$this->keyName, $this->vectorColumn, $this->vectorColumn.'_norm', $this->connection->raw($this->versionColumn().' as vl_version')])
            ->chunkById($chunkSize, function ($rows) use ($small) {
                $this->connection->transaction(function () use ($rows, $small) {
                    foreach ($rows as $row) {
                        $vector = $row->{$this->vectorColumn};
                        if (! is_string($vector) || $vector === '') {
                            continue;
                        }

                        // Null for a vector that is too short to be reduced.
                        [$reduced, $norm, $hash] = self::reducedVector($vector, (float) ($row->{$this->vectorColumn.'_norm'} ?? 1.0)) ?? [null, null, null];

                        // Only if the vector is still the one that was reduced:
                        // a save since has written the reduced vector of its own.
                        $this->whereVersion($this->models()->where($this->keyName, $row->{$this->keyName}), $row->vl_version)
                            ->update([
                                $small => $reduced,
                                $small.'_norm' => $norm,
                                $small.'_hash' => $hash,
                            ]);
                    }
                });
            }, $this->keyName);
    }

    /**
     * Rows spread evenly over the table, for the k-means of a rebuild to work on.
     *
     * @return array{0: list<string>, 1: int} the vectors, and their length in bytes
     */
    private function sampleVectors(int $total, int $clusters): array
    {
        $column = self::CLUSTERING_VECTOR;

        // The length is needed to size the sample; the first row has it.
        $first = $this->models()
            ->whereNotNull($this->vectorColumn)
            ->orderBy($this->keyName)
            ->first($this->clusteringColumns())?->{$column};
        $length = is_string($first) && $first !== '' ? strlen($first) : 4;
        $size = KMeans::sampleSize($clusters, $length);
        $every = max(1, (int) ceil($total / $size));

        // At most $size vectors of the first row's length, in bytes - rows
        // of other lengths count against that too.
        $budget = $size * $length;
        $byLength = [];
        $seen = 0;
        $this->models()
            ->whereNotNull($this->vectorColumn)
            ->select($this->clusteringColumns())
            ->chunkById(2000, function ($rows) use ($column, $every, &$budget, &$byLength, &$seen) {
                foreach ($rows as $row) {
                    if ($budget <= 0) {
                        return false;
                    }
                    if ($seen++ % $every !== 0) {
                        continue;
                    }

                    $vector = $row->{$column};
                    // Whole 4-byte floats only: anything else can't be compared.
                    if (is_string($vector) && $vector !== '' && strlen($vector) % 4 === 0) {
                        $byLength[strlen($vector)][] = $vector;
                        $budget -= strlen($vector);
                    }
                }
            }, $this->keyName);

        // Vectors of one length only: the most common one. Rows of another
        // length are placed one by one afterwards.
        $bytes = 0;
        foreach ($byLength as $length => $vectors) {
            if ($bytes === 0 || count($vectors) > count($byLength[$bytes])) {
                $bytes = $length;
            }
        }

        return [$byLength[$bytes] ?? [], $bytes];
    }

    /**
     * Sets a model's cluster and score, in the database and on the model.
     */
    private function writeAssignment(VectorModel $model, int|string|null $clusterId, ?float $similarity): void
    {
        $this->models()->where($this->keyName, $model->getKey())->update([
            $this->clusterForeignKey => $clusterId,
            $this->matchColumn => $similarity,
        ]);

        $this->remember($model, $clusterId, $similarity);
    }

    /**
     * Sets a model's cluster and score on the model only - the row already has them.
     */
    private function remember(VectorModel $model, int|string|null $clusterId, ?float $similarity): void
    {
        $model->setAttribute($this->clusterForeignKey, $clusterId);
        $model->setAttribute($this->matchColumn, $similarity);
        $model->syncOriginalAttributes([$this->clusterForeignKey, $this->matchColumn]);
    }

    /**
     * Sets the cluster and score of many rows, a batch per statement.
     *
     * @param  list<array{0: int|string, 1: int|string, 2: float}>  $assignments  model key, cluster id, score
     */
    private function writeAssignments(array $assignments): void
    {
        if ($assignments === []) {
            return;
        }

        // Whole numbers go into the statement as they are - nothing to
        // escape, and it works the same on every database. Any other kind
        // of key gets a statement per row: so do keys that only look like
        // numbers ('0042' in a string column is not 42).
        $inline = $this->numericKeys && $this->numericClusterKeys;
        foreach ($assignments as [$key, $clusterId]) {
            $inline = $inline && self::isWholeNumber($key) && self::isWholeNumber($clusterId);
        }

        if (! $inline) {
            foreach ($assignments as [$key, $clusterId, $similarity]) {
                $this->models()->where($this->keyName, $this->modelKey($key))->update([
                    $this->clusterForeignKey => $this->clusterKey($clusterId),
                    $this->matchColumn => $similarity,
                ]);
            }

            return;
        }

        $grammar = $this->connection->getQueryGrammar();
        $table = $grammar->wrapTable($this->modelTable);
        $keyColumn = $grammar->wrap($this->keyName);
        $clusterColumn = $grammar->wrap($this->clusterForeignKey);
        $matchColumn = $grammar->wrap($this->matchColumn);

        foreach (array_chunk($assignments, self::ASSIGNMENTS_PER_STATEMENT) as $chunk) {
            $clusters = '';
            $scores = '';
            $keys = [];
            foreach ($chunk as [$key, $clusterId, $similarity]) {
                $key = (int) $key;
                $keys[] = $key;
                $clusters .= " when {$key} then ".(int) $clusterId;
                $scores .= " when {$key} then ".(is_finite($similarity) ? sprintf('%.8F', $similarity) : '0');
            }

            $this->connection->update(
                "update {$table} set {$clusterColumn} = case {$keyColumn}{$clusters} end, "
                ."{$matchColumn} = case {$keyColumn}{$scores} end where {$keyColumn} in (".implode(', ', $keys).')'
            );
        }
    }

    /**
     * Adds to the member counts of several clusters (takes away, for a
     * negative number), in one statement where the keys allow it.
     *
     * @param  array<int|string, int>  $added  by cluster id
     * @return int how many of those clusters exist
     */
    private function addCounts(array $added): int
    {
        if ($added === []) {
            return 0;
        }

        $inline = $this->numericClusterKeys;
        foreach ($added as $clusterId => $count) {
            $inline = $inline && self::isWholeNumber($clusterId);
        }

        if (! $inline) {
            $updated = 0;
            foreach ($added as $clusterId => $count) {
                $updated += (int) $this->clusters()->where($this->clusterKeyName, $this->clusterKey($clusterId))->increment($this->countColumn, $count);
            }

            return $updated;
        }

        $grammar = $this->connection->getQueryGrammar();
        $keyColumn = $grammar->wrap($this->clusterKeyName);
        $countColumn = $grammar->wrap($this->countColumn);

        $cases = '';
        foreach ($added as $clusterId => $count) {
            $cases .= ' when '.(int) $clusterId.' then '.(int) $count;
        }

        return $this->connection->update(
            "update {$grammar->wrapTable($this->clusterTable)} set {$countColumn} = {$countColumn} + case {$keyColumn}{$cases} end "
            ."where {$keyColumn} in (".implode(', ', array_map('intval', array_keys($added))).')'
        );
    }

    private function adjustCount(int|string $clusterId, int $by): void
    {
        $query = $this->clusters()->where($this->clusterKeyName, $clusterId);

        if ($by >= 0) {
            $query->increment($this->countColumn, $by);

            return;
        }

        $query->where($this->countColumn, '>', 0)->decrement($this->countColumn, -$by);

        $remaining = $this->clusters()->where($this->clusterKeyName, $clusterId)->value($this->countColumn);
        if ($remaining === null || (int) $remaining > 0) {
            return;
        }

        // A cluster nothing belongs to anymore only costs every search a
        // look at it. Only when no row points at it, whatever the count says.
        $removed = $this->clusters()
            ->where($this->clusterKeyName, $clusterId)
            ->where($this->countColumn, '<=', 0)
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from($this->modelTable)
                ->whereColumn($this->modelTable.'.'.$this->clusterForeignKey, $this->clusterTable.'.'.$this->clusterKeyName))
            ->delete();

        if ($removed > 0) {
            $this->index()->forget();
        }
    }

    /**
     * Inserts a cluster row and returns its id.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function insertCluster(array $attributes): int|string
    {
        $prototype = $this->clusterPrototype;

        if ($prototype !== null) {
            // Through the cluster model: its events and observers see the
            // new cluster, and a key it makes up itself (a UUID, say) is
            // made. The attributes are stored as they are.
            $cluster = $prototype->newInstance();
            $cluster->setConnection($this->connection->getName());
            $cluster->setRawAttributes($attributes + $cluster->getAttributes());

            if ($cluster->save() && $cluster->getKey() !== null) {
                return $cluster->getKey();
            }

            // A listener said no. Without the cluster its rows have nowhere to go.
        }

        return $this->clusters()->insertGetId($attributes + $this->clusterTimestamps(true), $this->clusterKeyName);
    }

    /**
     * @return array<string, string>
     */
    private function clusterTimestamps(bool $creating): array
    {
        $prototype = $this->clusterPrototype;
        if ($prototype === null || ! $prototype->usesTimestamps()) {
            return [];
        }

        $now = $prototype->freshTimestampString();
        $timestamps = [];
        if ($creating && $prototype->getCreatedAtColumn() !== null) {
            $timestamps[$prototype->getCreatedAtColumn()] = $now;
        }
        if ($prototype->getUpdatedAtColumn() !== null) {
            $timestamps[$prototype->getUpdatedAtColumn()] = $now;
        }

        return $timestamps;
    }

    /**
     * The vector columns of a cluster with this centroid. With reduced
     * vectors the centroid goes in the "_small" columns, and the full vector
     * is that of a member ($representative): the mean of the full vectors
     * would have to be read from every member, and nothing searches by it.
     *
     * @return array<string, mixed>
     */
    private function centroidAttributes(string $centroid, int|string|null $representative = null): array
    {
        $column = $this->clusterVectorColumn;
        $centroidColumns = [
            $column.$this->smallVector => $centroid,
            $column.$this->smallVector.'_norm' => 1.0,
            $column.$this->smallVector.'_hash' => self::hashVectorBlob($centroid),
        ];

        if ($this->smallVector === '' || $representative === null) {
            return $centroidColumns;
        }

        return $centroidColumns + $this->representativeAttributes($representative);
    }

    /**
     * The full vector columns of a cluster, copied from one of its members -
     * none when that member is no longer there.
     *
     * @return array<string, mixed>
     */
    private function representativeAttributes(int|string $key): array
    {
        $row = $this->models()
            ->where($this->keyName, $key)
            ->first([$this->vectorColumn, $this->vectorColumn.'_norm', $this->vectorColumn.'_hash']);

        if ($row === null) {
            // Deleted in the meantime: the cluster keeps the vector it has.
            return [];
        }

        return [
            $this->clusterVectorColumn => $row->{$this->vectorColumn},
            $this->clusterVectorColumn.'_norm' => $row->{$this->vectorColumn.'_norm'},
            $this->clusterVectorColumn.'_hash' => $row->{$this->vectorColumn.'_hash'},
        ];
    }

    /**
     * The vector columns of a cluster that starts with this one model: its
     * own vectors.
     *
     * @return array<string, mixed>
     */
    private function modelAttributes(VectorModel $model): array
    {
        $attributes = $model->getAttributes();
        $from = $this->vectorColumn;
        $to = $this->clusterVectorColumn;

        $columns = [
            $to => $attributes[$from] ?? null,
            $to.'_norm' => $attributes[$from.'_norm'] ?? null,
            $to.'_hash' => $attributes[$from.'_hash'] ?? null,
        ];

        if ($this->smallVector !== '') {
            $reduced = self::clusteringBinaryOf($model);
            $columns[$to.'_small'] = $reduced;
            $columns[$to.'_small_norm'] = 1.0;
            $columns[$to.'_small_hash'] = $reduced === null ? null : self::hashVectorBlob($reduced);
        }

        return $columns;
    }

    /**
     * What to select from the model's table to get the key of a row and the
     * vector it is clustered by (as CLUSTERING_VECTOR): its reduced vector
     * when reduced vectors are in use - or its vector, when that one is too
     * short to have been reduced.
     *
     * @return array<int, mixed>
     */
    private function clusteringColumns(): array
    {
        $grammar = $this->connection->getQueryGrammar();
        $vector = $grammar->wrap($this->vectorColumn);

        $expression = $this->smallVector === ''
            ? $vector
            : 'coalesce('.$grammar->wrap($this->vectorColumn.'_small').', '.$vector.')';

        return [$this->keyName, $this->connection->raw($expression.' as '.self::CLUSTERING_VECTOR)];
    }

    private function index(): ClusterIndex
    {
        return ClusterIndex::for(
            $this->connection,
            $this->clusterTable,
            $this->clusterKeyName,
            $this->clusterVectorColumn.$this->smallVector,
            $this->smallVector === '' ? null : $this->clusterVectorColumn
        );
    }

    /**
     * The model's table. Read from the write connection: what is read here
     * decides what is written next, so not from a replica that may lag.
     */
    private function models(): QueryBuilder
    {
        return $this->connection->table($this->modelTable)->useWritePdo();
    }

    private function clusters(): QueryBuilder
    {
        return $this->connection->table($this->clusterTable)->useWritePdo();
    }

    /**
     * A cluster id as it is bound to a query: an id that went through an
     * array key may have become an integer ('42' does), which a database
     * compares as a number with a string column - and 42 = '0042' there.
     */
    private function clusterKey(int|string $clusterId): int|string
    {
        return $this->numericClusterKeys ? $clusterId : (string) $clusterId;
    }

    private function modelKey(int|string $key): int|string
    {
        return $this->numericKeys ? $key : (string) $key;
    }

    private static function isWholeNumber(mixed $value): bool
    {
        // '0001' or a number too large for an integer is a string key, not a number.
        return is_int($value) || (is_string($value) && (string) (int) $value === $value);
    }

    /**
     * An attribute as stored - not through casts or accessors.
     */
    private static function rawAttribute(VectorModel $model, string $name): mixed
    {
        return $model->getAttributes()[$name] ?? null;
    }

    private static function reductionMethod(mixed $method): ReduceBy
    {
        if ($method instanceof ReduceBy) {
            return $method;
        }

        return (is_string($method) ? ReduceBy::tryFrom($method) : null) ?? ReduceBy::RPM;
    }

    /**
     * Whether two packed vectors can be compared at all: both present and of
     * the same byte length (the same number of 4-byte floats).
     */
    public static function binaryVectorsComparable(?string $vectorA, ?string $vectorB): bool
    {
        return $vectorA !== null && $vectorB !== null && $vectorA !== '' && strlen($vectorA) === strlen($vectorB);
    }

    /**
     * Normalize a vector.
     */
    public static function normalize(array $vector): array
    {
        $sum = 0.0;

        // Compute the sum of squares.
        foreach ($vector as $val) {
            $sum += $val * $val;
        }

        // Compute the norm.
        $norm = sqrt($sum);

        // Avoid division by zero.
        if ($norm == 0.0) {
            $norm = 1.0;
        }

        // Pre-calculate reciprocal to avoid repeated division.
        $inv = 1.0 / $norm;

        // Normalize each element.
        foreach ($vector as $i => $val) {
            $vector[$i] = $val * $inv;
        }

        return [$vector, $norm];
    }

    /**
     * Denormalize a vector using the original norm.
     */
    public static function denormalize(array $normalizedVector, float $originalNorm): array
    {
        foreach ($normalizedVector as $i => $val) {
            $normalizedVector[$i] = $val * $originalNorm;
        }

        return $normalizedVector;
    }

    /**
     * Denormalize a vector using the original norm from the binary.
     */
    public static function denormalizeFromBinary(string $binaryVector, float $originalNorm): array
    {
        return self::denormalize(self::binaryVectorToArray($binaryVector), $originalNorm);
    }

    /**
     * Normalize a vector to binary.
     */
    public static function normalizeToBinary(array $vector): array
    {
        [$normalVector, $norm] = self::normalize($vector);

        return [self::normalToBinary($normalVector), $norm];
    }

    /**
     * Normalized vector to binary.
     */
    public static function normalToBinary(array $normalVector): string
    {
        return pack('f*', ...$normalVector);
    }

    /**
     * Binary vector to array
     */
    public static function binaryVectorToArray(string $vector): array
    {
        return array_values(unpack('f*', $vector));
    }

    /**
     * Hashes the vector blob
     */
    public static function hashVectorBlob(array|string $vector): string
    {
        if (is_array($vector)) {
            [$vector, $norm] = VectorLite::normalizeToBinary($vector);
        }

        return self::hashText($vector);
    }

    /**
     * Hashes text
     */
    public static function hashText(string $text): string
    {
        return hash('xxh3', $text);
    }

    /**
     * Vector to array. A model gives its stored (normalized) vector.
     */
    public static function vectorToArray(array|string|VectorModel $vector): array
    {
        if (is_array($vector)) {
            return $vector;
        } elseif (is_string($vector)) {
            return self::binaryVectorToArray($vector);
        }

        $binaryVector = self::rawAttribute($vector, $vector::vectorColumn());

        return is_string($binaryVector) ? self::binaryVectorToArray($binaryVector) : [];
    }

    /**
     * Get the binary version of the vector. A model gives its stored vector -
     * for a cluster model with reduced vectors, the reduced one.
     */
    public static function vectorToBinary(array|string|VectorModel $vector): string
    {
        if (is_string($vector)) {
            return $vector;
        } elseif (is_object($vector)) {
            return (string) self::rawAttribute($vector, $vector::vectorColumn().self::smallVectorColumn($vector));
        }

        [$vector, $norm] = self::normalizeToBinary($vector);

        return $vector;
    }

    /**
     * If a different clustering dimension is used,
     * the column column needs to be amended
     */
    public static function smallVectorColumn(?VectorModel $model): string
    {
        if ($model?->isCluster()) {
            return VectorLiteConfig::getInstance()->useClusteringDimensions ? '_small' : '';
        }

        return '';
    }

    /**
     * A model's vector in the dimensions its clusters are made of, packed:
     * its reduced ("_small") vector when reduced vectors are in use (worked
     * out from the full one if the row has none), else its vector. Null for
     * a model without a vector.
     */
    public static function clusteringBinaryOf(VectorModel $model): ?string
    {
        self::config();

        $attributes = $model->getAttributes();
        $column = $model::vectorColumn();

        $vector = $attributes[$column] ?? null;
        if (! is_string($vector) || $vector === '') {
            return null;
        }

        if (self::$useClusteringDimensions) {
            $reduced = $attributes[$column.'_small'] ?? null;
            if (is_string($reduced) && $reduced !== '') {
                return $reduced;
            }
        }

        return self::toClusteringBinary($vector);
    }

    /**
     * A packed, normalized vector in the dimensions clusters are made of:
     * reduced when reduced vectors are in use and it is longer than
     * "clustering_dimensions", else as it is.
     */
    public static function toClusteringBinary(string $binaryVector): string
    {
        self::config();

        if (! self::$useClusteringDimensions || strlen($binaryVector) <= self::$dimensions * 4) {
            return $binaryVector;
        }

        // A search reduces the same query for the cluster lookup and for
        // every cluster model it is compared with.
        if ($binaryVector !== self::$reducedSource) {
            [$normalized] = self::normalize(self::$reduceByMethod->reduceBinaryVector($binaryVector, self::$dimensions));
            self::$reducedBinary = self::normalToBinary($normalized);
            self::$reducedSource = $binaryVector;
        }

        return self::$reducedBinary;
    }

    /**
     * The reduced ("_small") columns for a packed, normalized vector, or
     * null when it has no more than "clustering_dimensions" dimensions:
     * such a vector is clustered by as it is.
     *
     * @param  float  $norm  the norm the full vector had before it was normalized
     * @return array{0: string, 1: float, 2: string}|null the packed reduced vector, its norm, its hash
     */
    public static function reducedVector(string $binaryVector, float $norm = 1.0): ?array
    {
        self::config();

        if (strlen($binaryVector) <= self::$dimensions * 4) {
            return null;
        }

        [$normalized, $reducedNorm] = self::normalize(self::$reduceByMethod->reduceBinaryVector($binaryVector, self::$dimensions));
        $reduced = self::normalToBinary($normalized);

        return [$reduced, $reducedNorm * $norm, self::hashVectorBlob($reduced)];
    }

    /**
     * What to write to the reduced ("_small") columns next to a vector
     * column that was just given a packed, normalized vector - as
     * [column => value]. Empty when reduced vectors are not in use, or when
     * the vector is too short to reduce and there is no older reduced vector
     * to clear (in $current, the model's attributes).
     *
     * @internal
     *
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    public static function reducedColumns(string $column, string $binaryVector, float $norm, array $current = []): array
    {
        self::config();

        if (! self::$useClusteringDimensions) {
            return [];
        }

        $small = $column.'_small';
        $reduced = self::reducedVector($binaryVector, $norm);

        if ($reduced === null) {
            // Left from a longer vector: it would be what the row is clustered by.
            return isset($current[$small])
                ? [$small => null, $small.'_norm' => null, $small.'_hash' => null]
                : [];
        }

        return [$small => $reduced[0], $small.'_norm' => $reduced[1], $small.'_hash' => $reduced[2]];
    }

    /**
     * The model's vector reduced to the clustering dimensions, as plain
     * floats. Works it out, and saves it on the model, if the model has none.
     */
    public static function reduceModelVector(VectorModel $model): array
    {
        self::config();

        $vectorColumn = $model::vectorColumn();
        $attributes = $model->getAttributes();
        $binaryVector = $attributes[$vectorColumn] ?? null;
        if (! is_string($binaryVector) || $binaryVector === '') {
            return [];
        }

        $norm = (float) ($attributes[$vectorColumn.'_norm'] ?? 1.0);
        if (! self::$useClusteringDimensions) {
            return self::denormalizeFromBinary($binaryVector, $norm);
        }

        $vectorColumnSmall = $vectorColumn.'_small';
        if (! empty($attributes[$vectorColumnSmall])) {
            return self::denormalizeFromBinary($attributes[$vectorColumnSmall], (float) ($attributes[$vectorColumnSmall.'_norm'] ?? 1.0));
        }

        $reducedColumns = self::reducedVector($binaryVector, $norm);
        if ($reducedColumns === null) {
            return self::denormalizeFromBinary($binaryVector, $norm);
        }

        [$reduced, $reducedNorm, $reducedHash] = $reducedColumns;
        $model->setAttribute($vectorColumnSmall, $reduced);
        $model->setAttribute($vectorColumnSmall.'_norm', $reducedNorm);
        $model->setAttribute($vectorColumnSmall.'_hash', $reducedHash);
        if ($model->exists) {
            $model->saveQuietly();
        }

        return self::denormalizeFromBinary($reduced, $reducedNorm);
    }

    /**
     * Reduce the vector down to the clusters smaller vector size
     */
    public static function reduceVector(array|string $vector): array
    {
        self::config();

        $vectorToReduce = self::vectorToArray($vector);
        if (self::$useClusteringDimensions) {
            // Reduce the vector if it is bigger than the smaller dimension size
            if (self::$dimensions < count($vectorToReduce)) {
                return self::$reduceByMethod->reduceVector($vectorToReduce, self::$dimensions);
            }
        }

        return $vectorToReduce;
    }

    /**
     * A packed vector that is certain to be normalized: as it is when its
     * length is 1 (anything this package stored), normalized otherwise.
     */
    public static function normalizedBinary(string $binaryVector): string
    {
        if ($binaryVector === '') {
            return $binaryVector;
        }

        $squaredLength = self::cosineSimilarityBinary($binaryVector, $binaryVector);
        if (abs($squaredLength - 1.0) < 1.0e-4) {
            return $binaryVector;
        }

        return self::normalizeToBinary(self::binaryVectorToArray($binaryVector))[0];
    }

    /**
     * Cosine similarity on binary vector with caching logic: the SQL
     * function COSIM_CACHE. The ids are the hashes of the vectors.
     *
     * With FFI the similarity is computed straight away - that takes about
     * as long as looking it up would. Without it, the unpacked vectors and
     * the result are remembered (both bounded - see "cache_memory_limit"
     * and "cache_max_similarities").
     */
    public static function cosineSimilarityBinaryCache(int|string|null $targetId, ?string $binaryTargetVector, int|string|null $queryId, ?string $binaryQueryVector): float
    {
        if ($binaryTargetVector === null || $binaryQueryVector === null || $binaryTargetVector === '' || strlen($binaryTargetVector) !== strlen($binaryQueryVector)) {
            return self::NON_MATCHING_SIMILARITY;
        }

        $library = VectorLiteFfi::$resolved ? VectorLiteFfi::$library : VectorLiteFfi::handle();
        if ($library !== null) {
            // @phpstan-ignore-next-line method.notFound
            return $library->dot_product($binaryTargetVector, $binaryQueryVector, strlen($binaryTargetVector) >> 2);
        }

        // Without both ids there's no safe cache key (every id-less row would share one).
        if ($targetId === null || $queryId === null) {
            return self::cosineSimilarityBinary($binaryTargetVector, $binaryQueryVector);
        }

        if (! self::$initialized) {
            self::init();
        }
        if (! self::$dotLoaded) {
            self::loadSimilarities();
        }

        if (isset(self::$dot[$queryId][$targetId])) {
            return self::$dot[$queryId][$targetId];
        }

        // One query is compared with many rows: unpack it once, not per row.
        if ($binaryQueryVector !== self::$queryBinary) {
            self::$queryVector = array_values(unpack('f*', $binaryQueryVector));
            self::$queryBinary = $binaryQueryVector;
        }

        if (isset(self::$cache[$targetId])) {
            $targetVector = self::$cache[$targetId];
            self::$cacheHits++;
        } else {
            $targetVector = self::unpackAndRemember($targetId, $binaryTargetVector);
        }

        $count = count($targetVector);
        if ($count !== strlen($binaryTargetVector) >> 2) {
            // Not the vector this id was first seen with: don't trust the cache.
            return self::cosineSimilarityBinary($binaryTargetVector, $binaryQueryVector);
        }

        $similarity = self::dotProductOfLists(self::$queryVector, $targetVector, $count);
        self::rememberSimilarity($queryId, $targetId, $similarity);

        return $similarity;
    }

    /**
     * Cosine similarity with caching logic.
     */
    public static function cosineSimilarityCache(int|string $targetId, array $targetVector, int|string $queryId, array $queryVector): float
    {
        if ($targetVector === [] || count($targetVector) !== count($queryVector)) {
            return self::NON_MATCHING_SIMILARITY;
        }

        if (! self::$initialized) {
            self::init();
        }
        if (! self::$dotLoaded) {
            self::loadSimilarities();
        }

        if (isset(self::$dot[$queryId][$targetId])) {
            return self::$dot[$queryId][$targetId];
        }

        $similarity = self::dotProduct($targetVector, $queryVector);
        self::rememberSimilarity($queryId, $targetId, $similarity);

        return $similarity;
    }

    /**
     * Cosine similarity on two models vectors.
     */
    public static function cosineSimilarityModelsCache(VectorModel $vectorModelA, VectorModel $vectorModelB): float
    {
        $vectorColumn = $vectorModelA::vectorColumn().self::smallVectorColumn($vectorModelA);
        $vectorHashColumn = $vectorColumn.'_hash';
        $attributesA = $vectorModelA->getAttributes();
        $attributesB = $vectorModelB->getAttributes();

        return self::cosineSimilarityBinaryCache(
            $attributesA[$vectorHashColumn] ?? null,
            $attributesA[$vectorColumn] ?? null,
            $attributesB[$vectorHashColumn] ?? null,
            $attributesB[$vectorColumn] ?? null
        );
    }

    /**
     * Cosine similarity on model vector and vector.
     */
    public static function cosineSimilarityModelAndVectorCache(VectorModel $vectorModel, string|array $queryVector): float
    {
        $vectorColumn = $vectorModel::vectorColumn().self::smallVectorColumn($vectorModel);
        $queryVector = self::vectorToBinary($queryVector);
        if ($vectorModel->isCluster()) {
            $queryVector = self::toClusteringBinary($queryVector);
        }

        $attributes = $vectorModel->getAttributes();

        return self::cosineSimilarityBinaryCache(
            $attributes[$vectorColumn.'_hash'] ?? null,
            $attributes[$vectorColumn] ?? null,
            self::hashVectorBlob($queryVector),
            $queryVector
        );
    }

    /**
     * Cosine similarity on binary vectors: the SQL function COSIM.
     */
    public static function cosineSimilarityBinary(?string $binaryTargetVector, ?string $binaryQueryVector): float
    {
        // Never compute a number for vectors of different lengths - the FFI
        // path would read past the shorter one, the PHP path would quietly
        // ignore the tail. Both paths (and COSIM in SQL) treat it as non-matching.
        if ($binaryTargetVector === null || $binaryQueryVector === null || $binaryTargetVector === '' || strlen($binaryTargetVector) !== strlen($binaryQueryVector)) {
            return self::NON_MATCHING_SIMILARITY;
        }

        $library = VectorLiteFfi::$resolved ? VectorLiteFfi::$library : VectorLiteFfi::handle();
        if ($library !== null) {
            // The C function reads the packed floats as they are.
            // @phpstan-ignore-next-line method.notFound
            return $library->dot_product($binaryTargetVector, $binaryQueryVector, strlen($binaryTargetVector) >> 2);
        }

        // One query is compared with many rows: unpack it once, not per row.
        if ($binaryQueryVector !== self::$queryBinary) {
            self::$queryVector = array_values(unpack('f*', $binaryQueryVector));
            self::$queryBinary = $binaryQueryVector;
        }

        $targetVector = array_values(unpack('f*', $binaryTargetVector));

        return self::dotProductOfLists(self::$queryVector, $targetVector, count($targetVector));
    }

    /**
     * Cosine similarity on model vector and vector.
     */
    public static function cosineSimilarityModels(VectorModel $vectorModelA, VectorModel $vectorModelB): float
    {
        $vectorColumn = $vectorModelA::vectorColumn();

        return self::cosineSimilarityBinary(
            self::rawAttribute($vectorModelA, $vectorColumn),
            self::rawAttribute($vectorModelB, $vectorColumn)
        );
    }

    /**
     * Cosine similarity on model vector and vector.
     */
    public static function cosineSimilarityModelAndVector(VectorModel $vectorModel, string|array $queryVector): float
    {
        $vectorColumn = $vectorModel::vectorColumn().self::smallVectorColumn($vectorModel);
        $queryVector = self::vectorToBinary($queryVector);
        if ($vectorModel->isCluster()) {
            $queryVector = self::toClusteringBinary($queryVector);
        }

        return self::cosineSimilarityBinary(self::rawAttribute($vectorModel, $vectorColumn), $queryVector);
    }

    /**
     * Cosine similarity on array vectors.
     */
    public static function cosineSimilarity(array $targetVector, array $queryVector): float
    {
        if ($targetVector === [] || count($targetVector) !== count($queryVector)) {
            return self::NON_MATCHING_SIMILARITY;
        }

        return self::dotProduct($targetVector, $queryVector);
    }

    /**
     * Calculate the dot product of two vectors
     */
    public static function dotProduct(array $vectorA, array $vectorB): float
    {
        if (array_is_list($vectorA) && array_is_list($vectorB) && count($vectorA) <= count($vectorB)) {
            return self::dotProductOfLists($vectorA, $vectorB, count($vectorA));
        }

        $dotProduct = 0.0;
        foreach ($vectorA as $i => $value) {
            $dotProduct += $value * $vectorB[$i];
        }

        return $dotProduct;
    }

    /**
     * The dot product of the first $count values of two lists (arrays with
     * the keys 0, 1, 2...). Four products a step: a third faster than one
     * at a time, in a loop that runs for every row a search looks at.
     *
     * @internal
     *
     * @param  array<int, float|int>  $listA
     * @param  array<int, float|int>  $listB
     */
    public static function dotProductOfLists(array $listA, array $listB, int $count): float
    {
        $dotProduct = 0.0;
        $i = 0;

        for ($last = $count - 3; $i < $last; $i += 4) {
            $dotProduct += $listA[$i] * $listB[$i]
                + $listA[$i + 1] * $listB[$i + 1]
                + $listA[$i + 2] * $listB[$i + 2]
                + $listA[$i + 3] * $listB[$i + 3];
        }

        for (; $i < $count; $i++) {
            $dotProduct += $listA[$i] * $listB[$i];
        }

        return $dotProduct;
    }

    /**
     * Unpacks a vector, and keeps it for the next comparison with it - from
     * the second time it comes by. Most vectors of a search are looked at
     * once in the life of a request; keeping those would only cost memory,
     * and time (measured: a search got slower, not faster). A vector that
     * comes back - a long-running process comparing the same rows with one
     * query after another - is worth keeping.
     *
     * Once the kept vectors take more than "cache_memory_limit", they are
     * all dropped and the cache starts over - unless they were hardly asked
     * for again: then more vectors come back than fit, keeping them does
     * not pay, and it stops for the rest of the process.
     *
     * @return list<float>
     */
    private static function unpackAndRemember(int|string $id, string $binaryVector): array
    {
        $vector = array_values(unpack('f*', $binaryVector));

        if (self::$cacheLimit <= 0 || ! self::$cacheVectors) {
            return $vector;
        }

        // Seen before? A byte per slot the id falls in. Two ids in one slot
        // only means the second is kept a comparison early.
        if (self::$seen === null || self::$seenCount > self::SEEN_SLOTS >> 2) {
            self::$seen = str_repeat("\0", self::SEEN_SLOTS);
            self::$seenCount = 0;
        }

        $slot = crc32((string) $id) & (self::SEEN_SLOTS - 1);
        if (self::$seen[$slot] === "\0") {
            self::$seen[$slot] = "\1";
            self::$seenCount++;

            return $vector;
        }

        // What a PHP list costs: 16 bytes a value, in a table that is a power of two long.
        $slots = 8;
        for ($count = count($vector); $slots < $count; $slots <<= 1);
        $bytes = $slots * 16 + 120;

        if ($bytes > self::$cacheLimit) {
            return $vector;
        }

        if (self::$cacheBytes + $bytes > self::$cacheLimit) {
            // Full. Not even one use per kept vector: this is not working.
            $worthIt = self::$cacheHits >= count(self::$cache);

            self::$cache = [];
            self::$cacheBytes = 0;
            self::$cacheHits = 0;

            if (! $worthIt) {
                self::$cacheVectors = false;
                self::$seen = null;

                return $vector;
            }
        }

        self::$cache[$id] = $vector;
        self::$cacheBytes += $bytes;

        return $vector;
    }

    /**
     * Keeps a computed similarity. Once there are "cache_max_similarities"
     * of them, they are all dropped and the cache starts over.
     */
    private static function rememberSimilarity(int|string $queryId, int|string $targetId, float $similarity): void
    {
        if (self::$dotLimit <= 0) {
            return;
        }

        if (self::$dotCount >= self::$dotLimit) {
            self::$dot = [];
            self::$dotCount = 0;
        }

        self::$dot[$queryId][$targetId] = $similarity;
        self::$dotCount++;
        self::$dotDirty = true;
    }
}
