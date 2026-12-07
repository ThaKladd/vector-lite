<?php

namespace ThaKladd\VectorLite\Support;

use Illuminate\Support\Facades\DB;
use ThaKladd\VectorLite\VectorLite;
use Throwable;

/**
 * The resolved "vector-lite" config, as typed properties.
 *
 * getInstance() is live: it hands out the same instance for as long as the
 * "vector-lite" config and the default database connection stay the same,
 * and a new one as soon as either changes - there is nothing to reset after
 * a config()->set(), a tenant switch or DB::setDefaultConnection().
 * reset()/refresh() only force a re-read, e.g. after changing the driver of
 * the current default connection in place.
 */
class VectorLiteConfig
{
    private static ?self $instance = null;

    /**
     * The config the instance was built from, to notice a change.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $source = null;

    private static ?string $defaultConnection = null;

    public readonly ?string $cacheDriver;

    public readonly int $cacheTime;

    /**
     * How many bytes of unpacked vectors the in-process cache may hold.
     */
    public readonly int $cacheMemoryLimit;

    /**
     * How many similarities the in-process cache may hold.
     */
    public readonly int $cacheMaxSimilarities;

    public readonly bool $useClusteringDimensions;

    public readonly int $clusteringDimensions;

    public readonly int $maxClusterSize;

    /**
     * How many clusters filterByClosestClusters() searches by default -
     * null picks it from the number of clusters.
     */
    public readonly ?int $clustersToSearch;

    public readonly bool $useCachedCosim;

    public readonly string $vectorColumn;

    public readonly string $similarityAlias;

    public readonly string $embedHashColumn;

    public readonly mixed $reductionMethod;

    public readonly int $defaultDimensions;

    public readonly ?string $openaiApiKey;

    /**
     * "exclude_self_by_default": no longer in the config, since it has never
     * changed what a query does.
     */
    public readonly bool $excludeSelfByDefault;

    /**
     * Whether the *default* connection is SQLite. A model on another
     * connection is judged by its own - see VectorLite::usesSqlite().
     */
    public readonly bool $isSqlLite;

    /**
     * @param  array<string, mixed>  $config
     */
    private function __construct(array $config)
    {
        // false/'' (the shipped default) means "no persistent cache store" -
        // normalized to null so it's never passed on as Cache::store(''),
        // which Laravel 13.42+ rejects instead of falling back to the default store.
        $this->cacheDriver = ($config['cache_driver'] ?? null) ?: null;
        $this->cacheTime = (int) ($config['cache_time'] ?? 3600);
        $this->cacheMemoryLimit = (int) (max(0, (float) ($config['cache_memory_limit'] ?? 32)) * 1024 * 1024);
        $this->cacheMaxSimilarities = max(0, (int) ($config['cache_max_similarities'] ?? 200000));
        $this->useClusteringDimensions = (bool) ($config['use_clustering_dimensions'] ?? false);
        $this->clusteringDimensions = (int) ($config['clustering_dimensions'] ?? 384);
        $this->maxClusterSize = max(1, (int) ($config['clusters_size'] ?? 500));
        $clustersToSearch = $config['clusters_to_search'] ?? null;
        $this->clustersToSearch = is_numeric($clustersToSearch) && (int) $clustersToSearch > 0 ? (int) $clustersToSearch : null;
        $this->useCachedCosim = (bool) ($config['use_cached_cosim'] ?? false);
        $this->vectorColumn = $config['vector_column'] ?? 'vector';
        $this->similarityAlias = $config['similarity_alias'] ?? 'similarity';
        $this->embedHashColumn = $config['embed_hash_column'] ?? 'embed_hash';
        $this->reductionMethod = $config['reduction_method'] ?? null;
        $this->defaultDimensions = (int) ($config['default_dimensions'] ?? 1536);
        $this->openaiApiKey = $config['openai']['api_key'] ?? null;
        $this->excludeSelfByDefault = (bool) ($config['exclude_self_by_default'] ?? false);

        try {
            $this->isSqlLite = DB::connection()->getDriverName() === 'sqlite';
        } catch (Throwable) {
            // No usable default connection - nothing vector-lite can ask it.
            $this->isSqlLite = false;
        }
    }

    public static function getInstance(): self
    {
        $config = config('vector-lite');
        $defaultConnection = config('database.default');

        if (self::$instance !== null && $defaultConnection === self::$defaultConnection && $config === self::$source) {
            // Equal, but possibly another copy: hold on to the live one, so
            // the next comparison is by identity instead of by content.
            self::$source = $config;

            return self::$instance;
        }

        $config = is_array($config) ? $config : [];
        $previous = self::$source;

        self::$source = $config;
        self::$defaultConnection = is_string($defaultConnection) ? $defaultConnection : null;
        self::$instance = new self($config);

        // Everything that keeps its own copy of these settings.
        if (($previous['ffi'] ?? null) !== ($config['ffi'] ?? null)) {
            VectorLiteFfi::reset();
        }
        VectorLite::forgetConfig();

        return self::$instance;
    }

    /**
     * Re-reads the config and returns the new instance.
     */
    public static function refresh(): self
    {
        self::reset();

        return self::getInstance();
    }

    public static function reset(): void
    {
        self::$instance = null;
        self::$source = null;
        self::$defaultConnection = null;
    }
}
