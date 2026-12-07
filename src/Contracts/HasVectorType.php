<?php

namespace ThaKladd\VectorLite\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use ThaKladd\VectorLite\Collections\VectorModelCollection;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\QueryBuilders\VectorLiteQueryBuilder;

/**
 * What a VectorModel offers - implemented by VectorModel (with the HasVector trait).
 */
interface HasVectorType
{
    public static function similarityAlias(): string;

    public static function vectorColumn(): string;

    public static function embedHashColumn(): string;

    /**
     * @return VectorLiteQueryBuilder<covariant VectorModel>
     */
    public function vectorQuery(): VectorLiteQueryBuilder;

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return VectorLiteQueryBuilder<covariant VectorModel>|Builder<covariant VectorModel>
     */
    public function newEloquentBuilder($query): VectorLiteQueryBuilder|Builder;

    public function initializeHasVector(): void;

    public function getClusterForeignKey(): string;

    public function getClusterTableName(): string;

    public function getClusterClass(): string;

    public function getModelClass(): string;

    public function getClusterModel(): VectorModel;

    public function isCluster(): bool;

    public function getModelName(): string;

    public function getUniqueRowIdAttribute(): string;

    public function getSimilarityAttribute(): ?float;

    /**
     * @param  array<int, float|int>  $vector
     */
    public function setVectorAttribute(array $vector): void;

    /**
     * @return BelongsTo<VectorModel, covariant VectorModel>
     */
    public function cluster(): BelongsTo;

    /**
     * @return HasMany<VectorModel, covariant VectorModel>
     */
    public function models(): HasMany;

    /**
     * @return array<int, float>|null
     */
    public function createEmbedding(?string $text = null): ?array;

    public function createAndFillEmbedding(): static;

    /**
     * @return VectorModelCollection<covariant VectorModel>
     */
    public function getBestVectorMatches(?int $limit = null): Collection;

    public function findBestVectorMatch(): ?VectorModel;

    /**
     * @return VectorModelCollection<VectorModel>
     */
    public function getBestClusters(int $amount = 1): Collection;

    public function findBestCluster(): ?VectorModel;
}
