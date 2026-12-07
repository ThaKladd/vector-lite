<?php

namespace ThaKladd\VectorLite\QueryBuilders;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ThaKladd\VectorLite\Collections\VectorModelCollection;
use ThaKladd\VectorLite\Enums\EmbeddingInputType;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Services\EmbeddingService;
use ThaKladd\VectorLite\Support\SqliteFunctions;
use ThaKladd\VectorLite\Support\SqlValidator;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;

/**
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class VectorLiteQueryBuilder extends Builder
{
    /**
     * @deprecated The "use_cached_cosim" setting is read from VectorLiteConfig, which follows the config.
     */
    protected static ?bool $useClusterCache = null;

    /**
     * @deprecated Whether a column exists is remembered per database - see VectorLite::hasColumn().
     */
    protected static array $hashColumnExistsCache = [];

    protected bool $similarityColumnSelected = false;

    protected bool $deferClusterFilter = false;

    /**
     * How many clusters filterByClosestClusters() narrows the query to:
     * null picks it from the number of clusters.
     */
    protected ?int $clusterLimit = null;

    /**
     * Set the cluster amount limit to work with
     */
    private function clusterAmount(?int $limit): static
    {
        $this->clusterLimit = $limit;

        return $this;
    }

    /**
     * Resolves the model, if there is an instance or not
     */
    public function resolveModel(?VectorModel $model = null): VectorModel
    {
        $candidate = $model ?? $this->getModel();

        if (! $candidate instanceof VectorModel) {
            throw new \UnexpectedValueException(
                sprintf('Expected a %s, got %s', VectorModel::class, get_class($candidate))
            );
        }

        return $candidate;
    }

    /**
     * The vector a query compares its rows with, packed and normalized, from
     * any of the inputs the vector methods take: an array of floats, an
     * already packed vector, or a model (its stored vector).
     *
     * A query on a cluster model compares with the vectors rows are
     * clustered by - the reduced ones when "use_clustering_dimensions" is on -
     * so the input is brought to those dimensions.
     *
     * A model that is given as the input is left out of the result when
     * $excludeInputModel is set - if it is a row of the table that is
     * queried. A model searching the clusters of its own table never
     * excludes a cluster that happens to have the same id.
     */
    private function binaryVector(array|string|VectorModel $vector, bool $excludeInputModel = true): string
    {
        $model = $this->resolveModel();

        if ($vector instanceof VectorModel) {
            // Only a row of the table and database that is searched is left out:
            // the same id elsewhere is another row.
            if (
                $excludeInputModel
                && $vector->exists
                && $vector->getKey() !== null
                && $vector->getTable() === $model->getTable()
                && $vector->getConnection() === $this->getQuery()->getConnection()
            ) {
                $this->withoutModels($vector);
            }

            $binaryVector = $model->isCluster()
                ? VectorLite::clusteringBinaryOf($vector)
                : ($vector->getAttributes()[$vector::vectorColumn()] ?? null);

            if (! is_string($binaryVector) || $binaryVector === '') {
                throw new InvalidArgumentException(sprintf(
                    'The %s model has no vector to compare with.',
                    get_class($vector)
                ));
            }

            return $binaryVector;
        }

        $binaryVector = is_array($vector)
            ? VectorLite::normalizeToBinary($vector)[0]
            : VectorLite::normalizedBinary($vector);

        return $model->isCluster() ? VectorLite::toClusteringBinary($binaryVector) : $binaryVector;
    }

    /**
     * Resolves the vector as array and excludes if object and setting set
     */
    protected function resolveVector(array|string|VectorModel $vector, bool $excludeInputModel = true): array
    {
        return VectorLite::binaryVectorToArray($this->binaryVector($vector, $excludeInputModel));
    }

    /**
     * Whether COSIM_CACHE is used (when similarity is computed in PHP and
     * the vector column has a "_hash" column). A subclass can override it.
     */
    protected function useCachedCosim()
    {
        return VectorLiteConfig::getInstance()->useCachedCosim;
    }

    /**
     * Get the binary version of the vector from multiple inputs
     *
     * @deprecated No method of this builder calls it anymore: every vector goes through binaryVector().
     */
    protected function preparedBinaryVector(array $vectorArray): string
    {
        $binaryVector = VectorLite::normalizeToBinary($vectorArray)[0];

        return $this->resolveModel()->isCluster() ? VectorLite::toClusteringBinary($binaryVector) : $binaryVector;
    }

    /**
     * Gets the qualified key name, table.id
     */
    protected function qualifiedKeyName(?VectorModel $model = null): string
    {
        $resolvedModel = $this->resolveModel($model);

        return $resolvedModel->getTable().'.'.$resolvedModel->getKeyName();
    }

    /**
     * Gets the qualified vector column name, table.vector
     * An explicit $column bypasses the model's configured vector column
     * (and its clustering "_small" suffix), used by the AI-SDK-style
     * per-call-column methods (whereVectorSimilarTo, etc.).
     */
    protected function qualifiedVectorColumnName(?VectorModel $model = null, ?string $column = null): string
    {
        $resolvedModel = $this->resolveModel($model);

        return $resolvedModel->getTable().'.'.$this->vectorColumnNameWithSmall($resolvedModel, $column);
    }

    /**
     * Resolves the model, returns the class name of the VectorModel type
     *
     * @return class-string<VectorModel>
     */
    public function resolveModelName(?VectorModel $model = null): string
    {
        return get_class($this->resolveModel($model));
    }

    /**
     * Filters the input to an array of keys. A model that was never saved
     * has no key, and stands for no row.
     *
     * @param  null|iterable<VectorModel|int|string>|VectorModel  $models  models, or their keys
     * @return array<int|string>
     */
    protected function filterToKeys(null|iterable|VectorModel $models): array
    {
        if ($models === null) {
            return [];
        }

        $keys = [];
        foreach ($models instanceof VectorModel ? [$models] : $models as $model) {
            $key = $model instanceof Model ? $model->getKey() : $model;
            if ($key !== null) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Get the column name including the _small version if applicable.
     * An explicit $column is used as-is (no clustering "_small" suffix),
     * since it names a specific physical column rather than "the" model's
     * configured vector column.
     */
    private function vectorColumnNameWithSmall(?VectorModel $model = null, ?string $column = null): string
    {
        if ($column !== null) {
            return $column;
        }

        $resolvedModel = $this->resolveModel($model);
        $suffix = $resolvedModel->isCluster() ? VectorLite::smallVectorColumn($resolvedModel) : '';

        return $resolvedModel::vectorColumn().$suffix;
    }

    /**
     * Whether the table of the model has the "_hash" column that goes with
     * a vector column - asked once per database.
     */
    private function hasVectorHashColumn(VectorModel $model, string $hashColumn): bool
    {
        $connection = $this->getQuery()->getConnection();

        return $connection instanceof Connection
            && VectorLite::hasColumn($connection, $model->getTable(), $hashColumn);
    }

    /**
     * Gets the hash column for the vector, including if the small vector is used
     * If there is no hash column, then use a table:id as the unique identifier
     */
    public function getVectorHashColumn(?VectorModel $model = null, ?string $column = null): string
    {
        $resolvedModel = $this->resolveModel($model);
        $hashColumn = $this->vectorColumnNameWithSmall($resolvedModel, $column).'_hash';

        return $this->hasVectorHashColumn($resolvedModel, $hashColumn)
            ? $hashColumn
            : "'{$resolvedModel->getTable()}:{$resolvedModel->getKey()}'";
    }

    /**
     * Select vector with similarity alias
     *
     * @deprecated No method of this builder calls it anymore: see selectSimilarity().
     */
    protected function selectWithSimilarity(array $resolvedVector): void
    {
        $this->selectSimilarityTo($this->preparedBinaryVector($resolvedVector));
    }

    /**
     * Selects every column of the model plus its similarity to a packed vector.
     */
    private function selectSimilarityTo(string $binaryVector): void
    {
        $model = $this->resolveModel();
        $columns = $this->getGrammar()->wrap($model->getTable().'.*');

        $this->selectRaw("{$columns}, {$this->cosim($binaryVector)} as {$this->alias($model::similarityAlias())}", [$binaryVector]);
        $this->similarityColumnSelected = true;
    }

    /**
     * Get the the Cosine Similarity method to use in the query
     * The method needs one argument for the binding,
     * that is the same vector that is passed here
     *
     * @deprecated No method of this builder calls it anymore, so overriding it changes nothing; useCachedCosim() still decides between COSIM and COSIM_CACHE.
     */
    protected function getCosimMethod(array $resolvedVector, ?string $column = null): string
    {
        return $this->cosim($this->preparedBinaryVector($resolvedVector), $column);
    }

    /**
     * The SQL that computes the similarity of a row to a packed vector, with
     * one "?" to bind that vector to.
     *
     * COSIM_CACHE - which remembers what it computed, by the hashes of the
     * two vectors - is only worth it when similarity is computed in PHP, and
     * only possible when the table has the "_hash" column. With the FFI
     * library a similarity is computed as fast as it could be looked up.
     */
    private function cosim(string $binaryVector, ?string $column = null): string
    {
        $model = $this->resolveModel();
        $grammar = $this->getGrammar();
        $columnName = $this->vectorColumnNameWithSmall($model, $column);
        $vectorColumn = $grammar->wrap($model->getTable().'.'.$columnName);

        // The functions belong to a connection: this one may not have been asked for them yet.
        SqliteFunctions::hook($this->getQuery()->getConnection());

        if (
            $this->useCachedCosim()
            && ! VectorLiteFfi::isAvailable()
            && $this->hasVectorHashColumn($model, $columnName.'_hash')
        ) {
            $hashColumn = $grammar->wrap($model->getTable().'.'.$columnName.'_hash');
            $vectorHash = VectorLite::hashVectorBlob($binaryVector);

            return "COSIM_CACHE({$hashColumn}, {$vectorColumn}, '{$vectorHash}', ?)";
        }

        return "COSIM({$vectorColumn}, ?)";
    }

    /**
     * A column alias, checked and quoted for the SQL it goes into.
     */
    private function alias(string $alias): string
    {
        SqlValidator::validateIdentifier($alias);

        return $this->getGrammar()->wrap($alias);
    }

    /**
     * Resolves array|string embedding input for the AI-SDK-style methods
     * below. Unlike the rest of this query builder (whereVector(),
     * bestByVector(), etc.), where a string means an already-packed binary
     * vector, a string here is treated as natural-language text to embed —
     * matching Laravel's AI SDK whereVectorSimilarTo() semantics. It's
     * embedded as a search query (vector-lite.embeddings.query_prefix).
     */
    protected function resolveEmbeddingInput(array|string $embedding): array
    {
        if (is_array($embedding)) {
            return $embedding;
        }

        return app(EmbeddingService::class)->createEmbedding($embedding, null, EmbeddingInputType::Query);
    }

    /**
     * The packed, normalized vector the AI-SDK-style methods compare the
     * given column with. The column is compared as it is: only when it is
     * the column a cluster model's rows are matched by is the input brought
     * to the clustering dimensions.
     */
    private function embeddingBinaryVector(string $column, array|string $embedding): string
    {
        $model = $this->resolveModel();
        $binaryVector = VectorLite::normalizeToBinary($this->resolveEmbeddingInput($embedding))[0];

        if ($model->isCluster() && $column === $this->vectorColumnNameWithSmall($model)) {
            return VectorLite::toClusteringBinary($binaryVector);
        }

        // The clusters are made of the model's own vector column.
        if ($column === $model::vectorColumn()) {
            $this->applyClusterFilter($binaryVector);
        }

        return $binaryVector;
    }

    /**
     * Narrows the next vector search on this query to the rows of the
     * clusters closest to the vector searched for - a fraction of the
     * table, which is what makes a search on a large table fast. The price
     * is that a match in a cluster further away is missed; searching more
     * clusters finds more of them, and takes longer.
     *
     * Without an amount, "vector-lite.clusters_to_search" decides, which by
     * default is the square root of the number of clusters. Rows that are in
     * no cluster are always searched. Has no effect on a model without
     * clusters.
     */
    public function filterByClosestClusters(?int $amount = null): static
    {
        $this->deferClusterFilter = true;
        $this->clusterAmount($amount);

        return $this;
    }

    /**
     * The actual work of the filterByClosestClusters() that is deferred
     * until there is a vector to find the closest clusters of.
     */
    private function applyClusterFilter(string $binaryVector): void
    {
        if (! $this->deferClusterFilter) {
            return;
        }
        $this->deferClusterFilter = false;

        $model = $this->resolveModel();
        $clustering = VectorLite::clustering($model);
        if ($clustering === null) {
            return;
        }

        $clusterIds = $clustering->closestClusterIds(VectorLite::toClusteringBinary($binaryVector), $this->clusterLimit);
        if ($clusterIds === []) {
            // No cluster this vector can be compared with: every row is a candidate.
            return;
        }

        $foreignKey = $model->qualifyColumn($model->getClusterForeignKey());
        $integers = $clusterIds === array_filter($clusterIds, 'is_int');

        $this->where(function ($query) use ($foreignKey, $clusterIds, $integers) {
            // Integers go into the statement as they are: nothing to bind.
            $integers
                ? $query->whereIntegerInRaw($foreignKey, $clusterIds)
                : $query->whereIn($foreignKey, $clusterIds);

            // A row that is in no cluster (yet) can only be found here.
            $query->orWhereNull($foreignKey);
        });
    }

    /**
     * A query on the cluster model of this query's model, on its connection.
     *
     * @return VectorLiteQueryBuilder<VectorModel>
     */
    private function clusterQuery(): VectorLiteQueryBuilder
    {
        $model = $this->resolveModel();
        $clusterModel = $model->getClusterModel();
        $clusterModel->setConnection($model->getConnectionName());

        /** @var VectorLiteQueryBuilder<VectorModel> */
        return $clusterModel->newQuery();
    }

    /**
     * Search for the best clusters based on a vector.
     * TODO: This could be done via clusters relationship?
     * But, There is need for
     * 1. Get best cluster for the vector
     * 2. Get the best cluster for the vector on the model -> but the not static
     */
    public function getBestClustersByVector(array|string|VectorModel $vector, int $amount = 1, bool $excludeInputModel = true): VectorModelCollection
    {
        return $this->clusterQuery()->searchBestByVector($vector, $amount, $excludeInputModel);
    }

    /**
     * Find the  best clusters based on a vector.
     */
    public function findBestClustersByVector(array|string|VectorModel $vector): ?VectorModel
    {
        /** @var VectorModel|null $model */
        $model = $this->clusterQuery()->bestByVector($vector, 1, false)->first();

        return $model;
    }

    /**
     * Add a select clause that computes cosine similarity.
     */
    public function selectSimilarity(array|string|VectorModel $vector, bool $excludeInputModel = true): static
    {
        $binaryVector = $this->binaryVector($vector, $excludeInputModel);
        $this->applyClusterFilter($binaryVector);
        $this->selectSimilarityTo($binaryVector);

        return $this;
    }

    /**
     * Scope the query to order by cosine similarity to the given vector,
     * optionally limiting to the top N best matches.
     */
    public function bestByVector(array|string|VectorModel $vector, ?int $limit = null, bool $excludeInputModel = true): static
    {
        $model = $this->resolveModel();
        $binaryVector = $this->binaryVector($vector, $excludeInputModel);

        $this->applyClusterFilter($binaryVector);
        $this->selectSimilarityTo($binaryVector);
        $this->orderBy($model::similarityAlias(), 'desc');

        if ($model->getKey()) {
            $this->withoutModels($model);
        }

        if ($limit) {
            $this->limit($limit);
        }

        return $this;
    }

    /**
     * Find the best match based on cosine similarity.
     */
    public function findBestByVector(array|string|VectorModel $vector, bool $excludeInputModel = true): ?VectorModel
    {
        /** @var VectorModel|null $result */
        $result = $this->bestByVector($vector, 1, $excludeInputModel)->first();

        return $result;
    }

    /**
     * Search for the best matches based on cosine similarity.
     *
     * @return VectorModelCollection<VectorModel>
     */
    public function searchBestByVector(array|string|VectorModel $vector, ?int $limit = null, bool $excludeInputModel = true): VectorModelCollection
    {
        return $this->bestByVector($vector, $limit, $excludeInputModel)->get();
    }

    /**
     * Add a where clause based on cosine similarity.
     */
    public function whereVector(array|string|VectorModel $vector, string $operator = '>', float $threshold = 0.0): static
    {
        SqlValidator::validateOperator($operator);
        $binaryVector = $this->binaryVector($vector);
        $this->applyClusterFilter($binaryVector);
        $this->whereRaw("{$this->cosim($binaryVector)} $operator CAST(? AS REAL)", [$binaryVector, $threshold]);

        return $this;
    }

    /**
     * Add a where clause based on cosine similarity where the vector is between two values.
     */
    public function whereVectorBetween(array|string|VectorModel $vector, float $min = 0.0, float $max = 1.0): static
    {
        $binaryVector = $this->binaryVector($vector);
        $this->applyClusterFilter($binaryVector);
        $this->whereRaw("{$this->cosim($binaryVector)} BETWEEN CAST(? AS REAL) AND CAST(? AS REAL)", [$binaryVector, $min, $max]);

        return $this;
    }

    /**
     * Filter to rows whose cosine similarity to the given embedding is at
     * least $minSimilarity. Mirrors Laravel's AI SDK whereVectorSimilarTo().
     * Unlike whereVector(), a string $embedding is text to embed, not a
     * packed binary vector - see resolveEmbeddingInput().
     */
    public function whereVectorSimilarTo(string $column, array|string $embedding, float $minSimilarity = 0.0): static
    {
        $binaryVector = $this->embeddingBinaryVector($column, $embedding);
        $this->whereRaw("{$this->cosim($binaryVector, $column)} >= CAST(? AS REAL)", [$binaryVector, $minSimilarity]);

        return $this;
    }

    /**
     * Select the cosine distance (1 - cosine similarity) to the given
     * embedding as $as. Mirrors Laravel's AI SDK selectVectorDistance().
     * vector-lite only supports cosine distance, not L2/inner-product.
     */
    public function selectVectorDistance(string $column, array|string $embedding, string $as = 'distance'): static
    {
        $binaryVector = $this->embeddingBinaryVector($column, $embedding);
        $this->selectRaw("(1 - {$this->cosim($binaryVector, $column)}) as {$this->alias($as)}", [$binaryVector]);

        return $this;
    }

    /**
     * Filter to rows whose cosine distance (1 - cosine similarity) to the
     * given embedding is less than $maxDistance. Mirrors Laravel's AI SDK
     * whereVectorDistanceLessThan().
     */
    public function whereVectorDistanceLessThan(string $column, array|string $embedding, float $maxDistance): static
    {
        $binaryVector = $this->embeddingBinaryVector($column, $embedding);
        $this->whereRaw("(1 - {$this->cosim($binaryVector, $column)}) < CAST(? AS REAL)", [$binaryVector, $maxDistance]);

        return $this;
    }

    /**
     * Order by cosine distance (1 - cosine similarity) to the given
     * embedding, closest first. Mirrors Laravel's AI SDK orderByVectorDistance().
     */
    public function orderByVectorDistance(string $column, array|string $embedding): static
    {
        $binaryVector = $this->embeddingBinaryVector($column, $embedding);
        $this->orderByRaw("(1 - {$this->cosim($binaryVector, $column)}) ASC", [$binaryVector]);

        return $this;
    }

    protected function shouldUseSimilarityAlias(array|string|null|VectorModel $vector): bool
    {
        return is_null($vector) || $this->similarityColumnSelected;
    }

    /**
     * Add a having clause based on cosine similarity.
     */
    public function havingSimilarity(array|string|null|VectorModel $vector = null, string $operator = '>', float $threshold = 0.0): static
    {
        SqlValidator::validateOperator($operator);

        $model = $this->resolveModel();

        // SQLite only takes HAVING in a query that groups (or aggregates).
        // Without a GROUP BY every row is its own group, so the condition
        // goes in WHERE - where SQLite also knows the select's aliases.
        $clause = empty($this->getQuery()->groups) ? 'whereRaw' : 'havingRaw';

        if ($this->shouldUseSimilarityAlias($vector)) {
            // If the similarity column is already selected, use it.
            // CAST is required: SQLite compares a bound float (bound as TEXT storage
            // class by PDO) against the alias's numeric value using storage-class
            // ordering (numeric always < text) unless explicitly cast to REAL - the
            // fluent having() can't express that, so this is raw SQL.
            $this->{$clause}("{$this->alias($model::similarityAlias())} {$operator} CAST(? AS REAL)", [$threshold]);

            return $this;
        }

        $binaryVector = $this->binaryVector($vector);
        $this->applyClusterFilter($binaryVector);

        // Otherwise, compute the similarity on the fly.
        $this->{$clause}("{$this->cosim($binaryVector)} $operator CAST(? AS REAL)", [$binaryVector, $threshold]);

        return $this;
    }

    /**
     * Order the query by cosine similarity.
     */
    public function orderBySimilarity(array|string|null|VectorModel $vector = null, string $direction = 'DESC'): static
    {
        $direction = strtoupper($direction);
        SqlValidator::validateDirection($direction);

        $model = $this->resolveModel();
        if ($this->shouldUseSimilarityAlias($vector)) {
            // If the similarity column is already selected, use it in the ORDER BY clause.
            $this->orderBy($model::similarityAlias(), $direction === 'ASC' ? 'asc' : 'desc');

            return $this;
        }

        $binaryVector = $this->binaryVector($vector);
        $this->applyClusterFilter($binaryVector);

        // Otherwise, compute the similarity on the fly.
        // (Note: Using ORDER BY RAW here because operators and bindings must be inline.)
        $this->orderByRaw("{$this->cosim($binaryVector)} $direction", [$binaryVector]);

        return $this;
    }

    /**
     * Exclude given models from the query results.
     */
    public function withoutModels(null|iterable|VectorModel $models): static
    {

        $keys = $this->filterToKeys($models);

        if (count($keys) > 0) {
            $this->whereNotIn($this->qualifiedKeyName(), $keys);
        }

        return $this;
    }

    /**
     * Force includes models in addition to the rest of the query,
     * so that they are always part of the result
     */
    public function orIncludeModels(null|iterable|VectorModel $models): static
    {
        $keys = $this->filterToKeys($models);

        if (count($keys) > 0) {
            $this->orWhereIn($this->qualifiedKeyName(), $keys);
        }

        return $this;
    }

    /**
     * Includes only the models in the arguments. Models that were never
     * saved stand for no row: a list of only such models matches nothing.
     * No list (null, or an empty one) leaves the query as it is.
     */
    public function includeModels(null|iterable|VectorModel $models): static
    {
        if ($models === null || (is_array($models) && $models === [])) {
            return $this;
        }

        $keys = $this->filterToKeys($models);
        if ($keys === [] && ! $this->isEmptyIterable($models)) {
            // Laravel writes an empty whereIn() as a condition that is never true.
            $this->whereIn($this->qualifiedKeyName(), []);

            return $this;
        }

        if (count($keys) > 0) {
            $this->whereIn($this->qualifiedKeyName(), $keys);
        }

        return $this;
    }

    /**
     * Whether a list of models (or keys) has nothing in it at all.
     *
     * @param  iterable<mixed>|VectorModel  $models
     */
    private function isEmptyIterable(iterable|VectorModel $models): bool
    {
        if ($models instanceof VectorModel) {
            return false;
        }

        foreach ($models as $model) {
            return false;
        }

        return true;
    }

    /**
     * Exclude the current model from the query.
     */
    public function withoutSelf(): static
    {
        $this->withoutModels($this->resolveModel());

        return $this;
    }

    /**
     * Include the current model from the query.
     */
    public function includeSelf(): static
    {
        $this->orWhere($this->qualifiedKeyName(), '=', $this->resolveModel()->getKey());

        return $this;
    }
}
