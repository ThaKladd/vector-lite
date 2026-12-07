<?php

namespace ThaKladd\VectorLite\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Collections\VectorModelCollection;
use ThaKladd\VectorLite\Exceptions\EmbeddingException;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\QueryBuilders\VectorLiteQueryBuilder;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\VectorLite;

/**
 * @mixin Model
 */
trait HasVector
{
    public bool $useCache = false;

    /**
     * Overrides the app-wide `vector-lite.vector_column` config for this model,
     * so a model can use its own vector column name (e.g. "embedding" to match
     * Laravel's AI SDK naming). When set to anything other than the default
     * mutator name "vector", pair it with the AsVector cast in casts() rather
     * than the legacy $model->vector = [...] mutator, since setVectorAttribute()
     * only fires for the literal attribute name "vector".
     */
    protected static ?string $vectorColumnName = null;

    public static function bootHasVector(): void
    {

        static::creating(function ($model) {
            /** @var VectorModel $model */
            // Make sure the computed attribute is not saved
            if (array_key_exists(self::similarityAlias(), $model->attributes)) {
                unset($model->attributes[self::similarityAlias()]);
            }
        });

        static::created(function ($model) {
            /** @var VectorModel $model */
            // A new row with a vector joins a cluster - if the model has clusters.
            // So does one created in a cluster (replicate() copies it): it is counted in.
            // On SQLite it may have joined one as it was inserted already.
            if (VectorLite::placedOnInsert($model)) {
                return;
            }
            $attributes = $model->getAttributes();
            if (! empty($attributes[$model::vectorColumn()]) || ($attributes[$model->getClusterForeignKey()] ?? null) !== null) {
                VectorLite::handle($model, 'processCreated');
            }
        });

        static::saving(function ($model) {
            /** @var VectorModel $model */
            if (array_key_exists(self::similarityAlias(), $model->attributes)) {
                unset($model->attributes[self::similarityAlias()]);
            }
            // The app moves the row to another cluster (associate(), say).
            if ($model->exists && $model->isDirty($model->getClusterForeignKey())) {
                VectorLite::handle($model, 'processMoving');
            }
            if (! empty($model->embedFields)) {
                // Update embedding hash column and create new embedding if changed.
                try {
                    $model->createAndFillEmbedding();
                } catch (EmbeddingException $exception) {
                    // on_error = "skip": save without the new vector. Nothing was
                    // written to embed_hash, so the row stays stale and is retried.
                    if (config('vector-lite.embeddings.on_error', 'throw') !== 'skip') {
                        throw $exception;
                    }
                    report($exception);
                }
            }
        });

        static::saved(function ($model) {
            /** @var VectorModel $model */
            // The save that created the row: "created" has placed it already.
            if ($model->wasRecentlyCreated && $model->getRawOriginal($model->getKeyName()) === null) {
                return;
            }

            // The vector changed (or was removed): the row may belong elsewhere now.
            if ($model->isDirty($model::vectorColumn())) {
                VectorLite::handle($model, 'processUpdated');
            } elseif ($model->isDirty($model->getClusterForeignKey())) {
                VectorLite::handle($model, 'processMoved');
            }
        });

        static::deleting(function ($model) {
            /** @var VectorModel $model */
            // A soft-deleted row stays where it is.
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            // Which cluster loses a member is asked while the row is still there.
            VectorLite::handle($model, 'processDeleting');
        });

        static::deleted(function ($model) {
            /** @var VectorModel $model */
            // A soft-deleted row is still there, and still in its cluster.
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            if (($model->getAttributes()[$model->getClusterForeignKey()] ?? null) !== null) {
                VectorLite::handle($model, 'processDelete');
            }
        });
    }

    public static function similarityAlias(): string
    {
        return config('vector-lite.similarity_alias', 'similarity');
    }

    public static function vectorColumn(): string
    {
        return static::$vectorColumnName ?? config('vector-lite.vector_column', 'vector');
    }

    public static function embedHashColumn(): string
    {
        return config('vector-lite.embed_hash_column', 'embed_hash');
    }

    public function newEloquentBuilder($query): VectorLiteQueryBuilder|Builder
    {
        // The model's own connection decides, not the default one.
        if ($this->getConnection()->getDriverName() === 'sqlite') {
            return new VectorLiteQueryBuilder($query);
        }

        return new Builder($query);
    }

    /**
     * Gets you the vector query, for better autocompletion
     * as well as exception if not SqlLite
     *
     * @return VectorLiteQueryBuilder<static>
     */
    public function vectorQuery(): VectorLiteQueryBuilder
    {
        if ($this->getConnection()->getDriverName() !== 'sqlite') {
            throw new \RuntimeException('Vector queries only supported on SQLite');
        }

        return $this->newQuery();
    }

    /**
     * This initializer is automatically called when the model is instantiated.
     */
    public function initializeHasVector(): void
    {
        $this->useCache = config('vector-lite.use_cached_cosim', false);
        // Ensure 'similarity' is in the appended attributes.
        if (! in_array(self::similarityAlias(), $this->appends)) {
            $this->appends[] = self::similarityAlias();
        }
    }

    /**
     * Get the foreign key for the cluster table id of the vector on the model
     */
    public function getClusterForeignKey(): string
    {
        // Asked on every save: worked out once per table.
        static $keys = [];
        $table = $this->getClusterTableName();

        return $keys[$table] ??= Str::singular($table).'_id';
    }

    /**
     * Get the table name for the clustering of the vector on the model.
     * For a cluster model that is its own table.
     */
    public function getClusterTableName(): string
    {
        if ($this->isCluster()) {
            return $this->getTable();
        }

        return Str::singular($this->getTable()).'_clusters';
    }

    /**
     * Gets a new instance of the cluster model for the given model
     */
    public function getClusterModel(): VectorModel
    {
        /** @var class-string<VectorModel> $clusterClass */
        $clusterClass = $this->getClusterClass();

        return new $clusterClass;
    }

    /**
     * Check if the model is a cluster
     */
    public function isCluster(): bool
    {
        return str_ends_with(class_basename(static::class), 'Cluster');
    }

    /**
     * Get the model name
     */
    public function getModelName(): string
    {
        return static::class;
    }

    /**
     * Gets the name of the cluster for the given model - a class name by
     * convention, which need not exist (the model then has no clusters).
     */
    public function getClusterClass(): string
    {
        if ($this->isCluster()) {
            return static::class;
        }

        return static::class.'Cluster';
    }

    /**
     * Gets the name of the model for the given cluster - by convention,
     * the class need not exist.
     */
    public function getModelClass(): string
    {
        if ($this->isCluster()) {
            // Only the suffix: App\Clusters\PostCluster is the cluster of App\Clusters\Post.
            return substr(static::class, 0, -strlen('Cluster'));
        }

        return static::class;
    }

    public function getUniqueRowIdAttribute(): string
    {
        return $this->getTable().'_'.$this->getKey();
    }

    /**
     * Accessor for the similarity attribute.
     *
     * This allows you to cast the similarity attribute to a float, for example.
     */
    public function getSimilarityAttribute(): ?float
    {
        // Use the dynamic column name stored in $this->similarityAlias, defaulting to 'similarity'
        return isset($this->attributes[self::similarityAlias()]) ? (float) $this->attributes[self::similarityAlias()] : null;
    }

    /**
     * Accessor for the vector column attribute.
     *
     * When you retrieve $model->vector, it will be unpacked into an array of floats.
     *
     * @param  mixed  $value
     * @return array|null
     */
    /*
    public function getVectorAttribute($value) {
        $column = $this->vectorColumn ?? 'vector';
        $floats = isset($this->attributes[$column]) ? (float) $this->attributes[$column] : null;

        if (!is_null($floats)) {
            // Unpack binary string back into an array of floats
            $floats = unpack("f*", $value);
            // unpack returns a 1-based indexed array,
            // convert it to a 0-based indexed array:
            return array_values($floats);
        }

        return null;
    }*/

    /**
     * Mutator for setting the vector attribute.
     *
     * When you do $model->vector = [0.123, 0.456, ...], it will be stored as binary floats.
     *
     * @param  array<int, float|int>  $vector
     */
    public function setVectorAttribute(array $vector): void
    {
        $vectorColumn = self::vectorColumn();
        // Pack array of floats into binary format
        [$binaryVector, $norm] = VectorLite::normalizeToBinary($vector);

        $this->attributes[$vectorColumn] = $binaryVector;
        $this->attributes[$vectorColumn.'_norm'] = $norm;
        $this->attributes[$vectorColumn.'_hash'] = VectorLite::hashVectorBlob($binaryVector);

        // The smaller vector the row is clustered by, if those are in use.
        foreach (VectorLite::reducedColumns($vectorColumn, $binaryVector, $norm, $this->attributes, $this) as $column => $value) {
            $this->attributes[$column] = $value;
        }
    }

    // Relationship to the cluster
    /**
     * @return BelongsTo<VectorModel, $this>
     */
    public function cluster(): BelongsTo
    {
        /** @var class-string<VectorModel> $clusterClass only called on a model that has clusters */
        $clusterClass = $this->getClusterClass();

        return $this->belongsTo($clusterClass, $this->getClusterForeignKey());
    }

    // Relationship to the models
    /**
     * @return HasMany<VectorModel, $this>
     */
    public function models(): HasMany
    {
        /** @var class-string<VectorModel> $modelClass only called on a cluster model */
        $modelClass = $this->getModelClass();

        return $this->hasMany($modelClass, $this->getClusterForeignKey());
    }

    /**
     * Search for the best matches for the vector on the current object
     *
     * @return VectorModelCollection<static>
     */
    public function getBestVectorMatches(?int $limit = null): Collection
    {
        if (VectorLite::usesSqlite($this)) {
            return $this->newInstance()->newQuery()->bestByVector($this, $limit)->get();
        }

        return $this->scanForBestVectorMatches($limit, false);
    }

    /**
     * Find the best match for the vector on the current object
     */
    public function findBestVectorMatch(bool $includeCurrent = false): ?VectorModel
    {
        if (VectorLite::usesSqlite($this)) {
            /** @var VectorModel|null $vectorModel */
            $vectorModel = $this->newInstance()->newQuery()->bestByVector($this, 1, ! $includeCurrent)->first();

            return $vectorModel;
        }

        /** @var VectorModel|null $vectorModel */
        $vectorModel = $this->scanForBestVectorMatches(1, $includeCurrent)->first();

        return $vectorModel;
    }

    /**
     * The best matches on a database that can't compute similarity itself:
     * reads only the key and the vector of each candidate row, keeps the
     * best, and loads those as models. When the model has clusters, only the
     * rows of the clusters closest to this model are candidates.
     *
     * @return VectorModelCollection<static>
     */
    private function scanForBestVectorMatches(?int $limit, bool $includeCurrent): VectorModelCollection
    {
        $vectorColumn = static::vectorColumn();
        $similarityAlias = static::similarityAlias();
        $keyName = $this->getKeyName();
        $binaryVector = $this->getAttributes()[$vectorColumn] ?? null;
        $limit = $limit === null ? null : max(0, $limit);

        if (! is_string($binaryVector) || $binaryVector === '') {
            return new VectorModelCollection;
        }

        $query = $this->newInstance()->newQuery()->whereNotNull($this->qualifyColumn($vectorColumn));
        if (! $includeCurrent && $this->getKey() !== null) {
            $query->whereKeyNot($this->getKey());
        }

        // Every row is needed to sort all of them; the best few are found in the closest clusters.
        $clustering = $limit === null ? null : VectorLite::clustering($this);
        if ($clustering !== null) {
            $clusterIds = $clustering->closestClusterIds(
                (string) VectorLite::clusteringBinaryOf($this),
                null,
                (int) ceil($limit / VectorLiteConfig::getInstance()->maxClusterSize) + 2
            );

            if ($clusterIds !== []) {
                // Its own cluster is where its neighbours were when it was placed.
                $ownCluster = $this->getAttributes()[$this->getClusterForeignKey()] ?? null;
                // Compared as strings: a key "0042" is not the key 42.
                if ($ownCluster !== null && ! in_array((string) $ownCluster, array_map('strval', $clusterIds), true)) {
                    $clusterIds[] = $ownCluster;
                }

                $foreignKey = $this->qualifyColumn($this->getClusterForeignKey());
                // Rows that are in no cluster (yet) are always candidates.
                $query->where(fn ($query) => $query->whereIn($foreignKey, $clusterIds)->orWhereNull($foreignKey));
            }
        }

        $similarities = [];
        $query->toBase()
            ->select([$this->qualifyColumn($keyName), $this->qualifyColumn($vectorColumn)])
            ->chunkById(1000, function ($rows) use (&$similarities, $binaryVector, $keyName, $vectorColumn, $limit) {
                foreach ($rows as $row) {
                    $similarities[$row->{$keyName}] = VectorLite::cosineSimilarityBinary(VectorLite::bytes($row->{$vectorColumn}), $binaryVector);
                }

                if ($limit !== null && count($similarities) > $limit + 4000) {
                    arsort($similarities);
                    $similarities = array_slice($similarities, 0, $limit, true);
                }
            }, $this->qualifyColumn($keyName), $keyName);

        arsort($similarities);
        if ($limit !== null) {
            $similarities = array_slice($similarities, 0, $limit, true);
        }

        if ($similarities === []) {
            return new VectorModelCollection;
        }

        $models = $this->newInstance()->newQuery()->whereKey(array_keys($similarities))->get()->keyBy($keyName);

        $matches = [];
        foreach ($similarities as $key => $similarity) {
            if (isset($models[$key])) {
                $models[$key]->setAttribute($similarityAlias, $similarity);
                $matches[] = $models[$key];
            }
        }

        return new VectorModelCollection($matches);
    }

    /**
     * Search for the best clusters based on current model
     *
     * @return VectorModelCollection<VectorModel>
     */
    public function getBestClusters(int $amount = 1): Collection
    {
        $clusteringVector = VectorLite::clusteringBinaryOf($this);
        if ($clusteringVector === null) {
            return new VectorModelCollection;
        }

        // The clusters live next to the model: same connection.
        $clusterModel = $this->getClusterModel();
        $clusterModel->setConnection($this->getConnectionName());

        if (VectorLite::usesSqlite($this)) {
            return $clusterModel->newQuery()->bestByVector($clusteringVector, $amount)->get();
        }

        return $clusterModel->newQuery()->get()->searchBestByVector($clusteringVector, $amount);
    }

    /**
     * Find for the best cluster based on current model
     */
    public function findBestCluster(): ?VectorModel
    {
        return $this->getBestClusters(1)->first();
    }
}
