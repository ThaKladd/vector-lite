<?php

namespace ThaKladd\VectorLite\Tools;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\QueryBuilders\VectorLiteQueryBuilder;

/**
 * Standalone equivalent of Laravel AI SDK's `Laravel\Ai\Tools\SimilaritySearch`.
 * Own namespace under vector-lite, not a drop-in for laravel/ai's agent
 * tools() contract unless that package is installed - this is a plain,
 * directly-callable class that runs vector-lite's own whereVectorSimilarTo()
 * query (SQLite only, see VectorLiteQueryBuilder) under the hood.
 */
final class SimilaritySearch
{
    protected string $description = 'Search for documents similar to a given query.';

    public function __construct(protected ?Closure $using = null) {}

    /**
     * The defaults are the AI SDK's: a similarity of at least 0.6, the 15
     * most similar rows (0 or null: all of them), most similar first. The
     * $query closure may change the query in place or return it.
     *
     * @param  class-string<VectorModel>  $model
     */
    public static function usingModel(
        string $model,
        string $column,
        float $minSimilarity = 0.6,
        ?int $limit = 15,
        ?Closure $query = null,
    ): static {
        if (trim($model) === '' || trim($column) === '') {
            throw new InvalidArgumentException('A model class name and a vector column name are required for similarity search.');
        }

        return new self(function (string $search) use ($model, $column, $minSimilarity, $limit, $query) {
            /** @var VectorLiteQueryBuilder<VectorModel> $builder */
            $builder = $model::query()->whereVectorSimilarTo($column, $search, $minSimilarity);

            if ($query) {
                $builder = $query($builder) ?? $builder;
            }

            if ($limit) {
                $builder->limit($limit);
            }

            return $builder->get();
        });
    }

    public function withDescription(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function description(): string
    {
        return $this->description;
    }

    /**
     * @return Collection<int, Model>
     */
    public function __invoke(string $query): Collection
    {
        if ($this->using === null) {
            throw new \LogicException('SimilaritySearch has nothing to search with: make it with SimilaritySearch::usingModel(), or pass new SimilaritySearch(using: fn (string $query) => ...).');
        }

        return ($this->using)($query);
    }
}
