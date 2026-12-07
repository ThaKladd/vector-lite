<?php

namespace ThaKladd\VectorLite\Collections;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Support\SqlValidator;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;

/**
 * @template TModel of \ThaKladd\VectorLite\Models\VectorModel
 *
 * @extends Collection<int|string, TModel>
 *
 * @phpstan-consistent-constructor
 */
class VectorModelCollection extends Collection
{
    /**
     * The vector the items are compared with, resolved once per call
     * instead of once per item - see query().
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     * @return array{vector: string, hash: ?string, clustering: ?string, clusteringHash: ?string, cache: bool}
     */
    private function query(array|string|VectorModel $vector): array
    {
        if ($vector instanceof VectorModel) {
            $binaryVector = (string) ($vector->getAttributes()[$vector::vectorColumn()] ?? '');
            // Null for a model without a vector: worked out (as empty) when needed.
            $clusteringVector = VectorLite::clusteringBinaryOf($vector);
        } else {
            $binaryVector = is_array($vector)
                ? VectorLite::normalizeToBinary($vector)[0]
                : VectorLite::normalizedBinary($vector);
            $clusteringVector = null;
        }

        return [
            'vector' => $binaryVector,
            'hash' => null,
            'clustering' => $clusteringVector,
            'clusteringHash' => null,
            'cache' => VectorLiteConfig::getInstance()->useCachedCosim && ! VectorLiteFfi::isAvailable(),
        ];
    }

    /**
     * Calculates similarity between a model and the vector resolved by query().
     * A cluster model is compared in the dimensions clusters are made of.
     *
     * @param  array{vector: string, hash: ?string, clustering: ?string, clusteringHash: ?string, cache: bool}  $query
     */
    private function similarity(VectorModel $model, array &$query): float
    {
        $attributes = $model->getAttributes();

        if ($model->isCluster()) {
            $column = $model::vectorColumn().VectorLite::smallVectorColumn($model);
            $queryVector = $query['clustering'] ??= VectorLite::toClusteringBinary($query['vector']);
            $hashKey = 'clusteringHash';
        } else {
            $column = $model::vectorColumn();
            $queryVector = $query['vector'];
            $hashKey = 'hash';
        }

        $binaryVector = $attributes[$column] ?? null;
        if ($binaryVector === null) {
            return VectorLite::NON_MATCHING_SIMILARITY;
        }

        if ($query['cache'] && isset($attributes[$column.'_hash'])) {
            return VectorLite::cosineSimilarityBinaryCache(
                $attributes[$column.'_hash'],
                $binaryVector,
                $query[$hashKey] ??= VectorLite::hashVectorBlob($queryVector),
                $queryVector
            );
        }

        return VectorLite::cosineSimilarityBinary($binaryVector, $queryVector);
    }

    /**
     * Sets the similarity to the vector on every item, and returns the
     * similarities by position in the collection.
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     * @return array<int|string, float>
     */
    private function computeSimilarities(array|string|VectorModel $vector): array
    {
        $query = $this->query($vector);
        $similarities = [];

        foreach ($this->items as $key => $item) {
            $similarity = $this->similarity($item, $query);
            $item->setAttribute($item::similarityAlias(), $similarity);
            $similarities[$key] = $similarity;
        }

        return $similarities;
    }

    /**
     * Search for the best matches with vector
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     * @return static<TModel>
     */
    public function searchBestByVector(array|string|VectorModel $vector, ?int $limit = 1): Collection
    {
        // Sorting the scores and picking the items is much cheaper than
        // sorting the items themselves. Equal scores keep their order.
        $similarities = $this->computeSimilarities($vector);
        arsort($similarities);

        if ($limit !== null) {
            $similarities = array_slice($similarities, 0, $limit, true);
        }

        $items = [];
        foreach ($similarities as $key => $similarity) {
            $items[] = $this->items[$key];
        }

        return new static($items);
    }

    /**
     * Sort the collection according to the similarity to vector
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     */
    public function sortBySimilarityToVector(array|string|VectorModel $vector, string $sortOrder = 'desc'): static
    {
        $sortOrder = strtoupper($sortOrder);
        SqlValidator::validateDirection($sortOrder);

        $similarities = $this->computeSimilarities($vector);
        $sortOrder === 'ASC' ? asort($similarities) : arsort($similarities);

        $items = [];
        foreach ($similarities as $key => $similarity) {
            $items[] = $this->items[$key];
        }

        return new static($items);
    }

    /**
     * Filter the collection according to a similarity threshold
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     */
    public function filterAboveSimilarityThreshold(array|string|VectorModel $vector, float $threshold = 0.7): static
    {
        $query = $this->query($vector);

        $items = [];
        foreach ($this->items as $item) {
            if ($this->similarity($item, $query) >= $threshold) {
                $items[] = $item;
            }
        }

        return new static($items);
    }

    /**
     * Pluck only the similarities to the given vector
     *
     * @param  array<int, float|int>|string|VectorModel|null  $vector
     * @return array<int|string, float|null>
     */
    public function pluckSimilarities(null|array|string|VectorModel $vector = null): array
    {
        $query = $vector ? $this->query($vector) : null;

        $similarities = [];
        foreach ($this->items as $item) {
            $similarities[$item->getKey()] = $query !== null
                ? $this->similarity($item, $query)
                : $item->{$item::similarityAlias()};
        }

        return $similarities;
    }

    /**
     * Add similarities to a vector for every item into the collection
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     */
    public function withSimilarities(array|string|VectorModel $vector): static
    {
        $this->computeSimilarities($vector);

        return new static($this->items);
    }

    /**
     * Return the best matched model from the collection
     *
     * @param  array<int, float|int>|string|VectorModel  $vector
     */
    public function findBestByVector(array|string|VectorModel $vector): ?Model
    {
        return $this->searchBestByVector($vector, 1)->first();
    }

    /**
     * Removes models from the collection if present.
     *
     * @param  array<int, VectorModel>|VectorModel  $models
     * @return static<VectorModel>
     */
    public function withoutModels(array|VectorModel $models): self
    {
        $excludeIds = [];
        foreach (is_array($models) ? $models : [$models] as $model) {
            $excludeIds[] = $model->getKey();
        }

        $filtered = $this
            ->filter(fn (VectorModel $item) => ! in_array($item->getKey(), $excludeIds, true))
            ->values();

        /** @var static<VectorModel> $filtered */
        return $filtered;
    }

    /**
     * Wraps the given value in a VectorModelCollection.
     *
     * Laravel 13.42 changed the parent signature to wrap($value, ...$args);
     * older releases take only $value. Declaring the variadic keeps this
     * override compatible with both (PHP ignores extra arguments passed to
     * a userland parent that doesn't declare them).
     *
     * @param  TModel|iterable<TModel>|null  $value
     * @param  mixed  ...$args
     * @return self<TModel>
     */
    public static function wrap($value, ...$args): self
    {
        return new self(parent::wrap($value ?? [], ...$args)->all());
    }
}
