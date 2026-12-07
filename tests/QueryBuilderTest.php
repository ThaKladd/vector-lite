<?php

use Illuminate\Support\Facades\DB;
use ThaKladd\VectorLite\QueryBuilders\VectorLiteQueryBuilder;
use ThaKladd\VectorLite\Support\ClusterCache;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Vector;

uses(VectorTestHelpers::class);

beforeEach(function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
});

it('includes only the given models with includeModels()', function () {
    $this->fillVectorTable(10, 36);
    $subset = Vector::query()->orderBy('id')->limit(3)->get();

    $result = Vector::query()->includeModels($subset)->get();

    expect($result)->toHaveCount(3);
    expect($result->pluck('id')->sort()->values()->all())
        ->toBe($subset->pluck('id')->sort()->values()->all());
});

it('leaves the query untouched when includeModels() is given an empty list', function () {
    $this->fillVectorTable(5, 36);

    $result = Vector::query()->includeModels(null)->get();

    expect($result)->toHaveCount(5);
});

it('force-includes a model via orIncludeModels() even if the base query excludes it', function () {
    $this->fillVectorTable(10, 36);
    $included = Vector::query()->orderBy('id')->first();

    $result = Vector::query()->whereRaw('1 = 0')->orIncludeModels($included)->get();

    expect($result->pluck('id')->all())->toBe([$included->id]);
});

it('excludes the current model instance with withoutSelf()', function () {
    $this->fillVectorTable(5, 36);
    $vectorModel = Vector::query()->first();

    $result = $vectorModel->newQuery()->withoutSelf()->get();

    expect($result->pluck('id')->all())->not->toContain($vectorModel->id);
});

it('re-includes the current model with includeSelf() even when otherwise excluded', function () {
    $this->fillVectorTable(5, 36);
    $vectorModel = Vector::query()->first();

    $result = $vectorModel->newQuery()->whereRaw('1 = 0')->includeSelf()->get();

    expect($result->pluck('id')->all())->toBe([$vectorModel->id]);
});

it('filters with whereVectorBetween() min/max bounds', function () {
    $this->fillVectorTable(20, 36);
    $vectorModel = Vector::query()->first();

    $withinFullRange = Vector::query()->whereVectorBetween($vectorModel, -1.0, 1.0)->get();
    $outsidePossibleRange = Vector::query()->whereVectorBetween($vectorModel, 2.0, 3.0)->get();

    expect($withinFullRange)->not->toBeEmpty();
    expect($outsidePossibleRange)->toBeEmpty();
});

it('rejects an invalid operator passed to whereVector()', function () {
    $this->fillVectorTable(5, 36);
    $vectorModel = Vector::query()->first();

    expect(fn () => Vector::query()->whereVector($vectorModel, 'DROP TABLE', 0.5))
        ->toThrow(InvalidArgumentException::class);
});

it('filters using havingSimilarity() with an explicit vector when no similarity column is selected', function () {
    $this->fillVectorTable(10, 36);
    $vectorModel = Vector::query()->first();

    // SQLite rejects a HAVING clause on a non-aggregate query without a
    // GROUP BY - grouping by the primary key keeps one row per group.
    $result = Vector::query()->groupBy('vectors.id')->havingSimilarity($vectorModel, '>=', -1.0)->get();
    expect($result)->not->toBeEmpty();

    $none = Vector::query()->groupBy('vectors.id')->havingSimilarity($vectorModel, '>=', 2.0)->get();
    expect($none)->toBeEmpty();
});

it('filters using the havingSimilarity() alias branch once a similarity column is selected', function () {
    $this->fillVectorTable(10, 36);
    $vectorModel = Vector::query()->first();

    $result = Vector::query()
        ->groupBy('vectors.id')
        ->selectSimilarity($vectorModel)
        ->havingSimilarity(threshold: -1.0)
        ->get();

    expect($result)->not->toBeEmpty();
    expect($result->first()->similarity)->not->toBeNull();
});

it('orders ascending via orderBySimilarity() and validates the direction', function () {
    $this->fillVectorTable(10, 36);
    $vectorModel = Vector::query()->first();

    $ascending = Vector::query()->selectSimilarity($vectorModel)->orderBySimilarity(direction: 'asc')->get();

    expect($ascending->first()->similarity)->toBeLessThanOrEqual($ascending->last()->similarity);

    expect(fn () => Vector::query()->orderBySimilarity($vectorModel, 'sideways'))
        ->toThrow(InvalidArgumentException::class);
});

it('gets the closest clusters for a vector via getBestClustersByVector()', function () {
    $this->fakeEmbeddingApi();

    $this->fillVectorClusterTable(200, 36);
    $vectorModel = Vector::query()->first();

    $clusters = Vector::query()->getBestClustersByVector($vectorModel->vector, 3);

    expect($clusters)->toHaveCount(3);
    expect($clusters->first()->similarity)->toBeGreaterThanOrEqual($clusters->last()->similarity);
});

it('vectorQuery() returns a working builder on SQLite but throws off of it', function () {
    $this->fillVectorTable(3, 36);
    $vectorModel = Vector::query()->first();

    expect($vectorModel->vectorQuery())->toBeInstanceOf(VectorLiteQueryBuilder::class);

    config()->set('database.default', 'mysql');
    DB::purge();
    DB::reconnect();
    VectorLiteConfig::reset();

    $mysqlVectorModel = new Vector;

    expect(fn () => $mysqlVectorModel->vectorQuery())->toThrow(RuntimeException::class);
});

it('matches nothing with includeModels() given only models that were never saved', function () {
    $this->fillVectorTable(5, 36);

    expect(Vector::query()->includeModels([new Vector])->get())->toHaveCount(0);
    expect(Vector::query()->includeModels(collect([new Vector]))->get())->toHaveCount(0);
    expect(Vector::query()->includeModels([])->get())->toHaveCount(5);
});

it('filters on the similarity with havingSimilarity() in a query that does not group', function () {
    $this->fillVectorTable(10, 36);
    $vector = $this->createVectorArray(36);

    // Halfway between two similarities: a bound float has 14 digits, so a
    // threshold taken from a row can come out a hair below that row's own.
    $similarities = Vector::query()->selectSimilarity($vector)->get()->pluck('similarity')->sort()->values();
    $threshold = ($similarities[4] + $similarities[5]) / 2;

    $alias = Vector::query()->selectSimilarity($vector)->havingSimilarity(null, '>', $threshold)->get();
    $computed = Vector::query()->havingSimilarity($vector, '>', $threshold)->get();

    expect($alias)->toHaveCount(5);
    expect($alias->every(fn ($row) => $row->similarity > $threshold))->toBeTrue();
    expect($computed->pluck('id')->sort()->values()->all())->toBe($alias->pluck('id')->sort()->values()->all());
});

it('does not leave out a row because a model that is not that row has its key', function () {
    $this->fillVectorTable(5, 36);
    $row = Vector::query()->orderBy('id')->firstOrFail();

    // Never saved, but with the key and the vector of a row.
    $probe = new Vector;
    $probe->setRawAttributes($row->getAttributes());

    expect(Vector::query()->searchBestByVector($probe, 1)->first()->id)->toBe($row->id);
    expect(Vector::query()->searchBestByVector($row, 1)->first()->id)->not->toBe($row->id);
});

it('orders and filters by the vector it is given, also when the similarity to another one is selected', function () {
    $this->fillVectorTable(10, 36);
    $selected = $this->createVectorArray(36);
    $other = $this->createVectorArray(36);

    $expected = Vector::query()->selectSimilarity($other)->orderBySimilarity()->pluck('id')->all();
    $ordered = Vector::query()->selectSimilarity($selected)->orderBySimilarity($other)->pluck('id')->all();
    expect($ordered)->toBe($expected);

    // Above the median similarity to the other vector.
    $similarities = Vector::query()->selectSimilarity($other)->get()->pluck('similarity')->sort()->values();
    $threshold = ($similarities[4] + $similarities[5]) / 2;
    $filtered = Vector::query()->selectSimilarity($selected)->havingSimilarity($other, '>', $threshold)->pluck('id')->sort()->values()->all();
    $expectedFiltered = Vector::query()->havingSimilarity($other, '>', $threshold)->pluck('id')->sort()->values()->all();
    expect($filtered)->toBe($expectedFiltered)->toHaveCount(5);

    // The vector that was selected still uses the column.
    $sql = Vector::query()->selectSimilarity($selected)->orderBySimilarity($selected)->toSql();
    expect(substr_count($sql, 'COSIM'))->toBe(1);
});

it('gives no rows for a limit of 0, like the collection does', function () {
    $this->fillVectorTable(5, 36);
    $vector = $this->createVectorArray(36);

    expect(Vector::query()->searchBestByVector($vector, 0))->toHaveCount(0);
    expect(Vector::all()->searchBestByVector($vector, 0))->toHaveCount(0);
    expect(Vector::query()->searchBestByVector($vector))->toHaveCount(5);
});

it('finds the same rows in the same order when it sorts only keys and scores first', function () {
    mt_srand(31);
    $this->fillVectorTable(60, 36);
    mt_srand();
    $vector = $this->createVectorArray(36);

    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });

    $best = Vector::query()->searchBestByVector($vector, 7);
    expect(end($sql))->toContain('vl_best');

    // The scores of every row, sorted in PHP.
    $all = Vector::query()->selectSimilarity($vector)->get()->sortByDesc('similarity')->values();
    expect($best->pluck('id')->all())->toBe($all->take(7)->pluck('id')->all());
    expect($best->pluck('similarity')->all())->toBe($all->take(7)->pluck('similarity')->all());
    expect($best->first()->getAttributes())->toHaveKeys(['id', 'title', 'vector', 'vector_norm', 'similarity']);

    // Ascending, and with a filter, a scope and a model left out.
    $worst = Vector::query()->where('id', '>', 10)->withoutModels(Vector::query()->findOrFail(20))
        ->selectSimilarity($vector)->orderBySimilarity(direction: 'asc')->limit(5)->get();
    expect(end($sql))->toContain('vl_best');
    $expected = $all->filter(fn ($row) => $row->id > 10 && $row->id !== 20)->sortBy('similarity')->take(5);
    expect($worst->pluck('id')->all())->toBe($expected->pluck('id')->values()->all());

    // A query that selects more, or has no limit, is left as it is.
    Vector::query()->selectSimilarity($vector)->addSelect('title')->orderBySimilarity()->limit(3)->get();
    expect(end($sql))->not->toContain('vl_best');
    Vector::query()->bestByVector($vector)->get();
    expect(end($sql))->not->toContain('vl_best');
});
