<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ThaKladd\VectorLite\Enums\ReduceBy;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Code;
use ThaKladd\VectorLite\Tests\Models\Document;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

// Saving a Vector embeds its text: every row gets a random vector from the faked endpoint.
beforeEach(function () {
    mt_srand(11);
    config()->set('vector-lite.reduction_method', ReduceBy::TRUNCATE);
    $this->fakeEmbeddingApi();
});
afterEach(fn () => mt_srand());

/**
 * The ids of the rows whose first 6 dimensions are closest to the query's,
 * worked out apart from the query builder.
 *
 * @param  array<int, float>  $query
 * @return list<int>
 */
function closestByFirstDimensions(array $query, int $amount): array
{
    $first = array_slice($query, 0, 6);

    return Vector::query()->get()
        ->sortByDesc(fn (Vector $row) => VectorLite::cosineSimilarity(
            VectorLite::normalize(array_slice(VectorLite::binaryVectorToArray($row->getAttributes()['vector']), 0, 6))[0],
            VectorLite::normalize($first)[0]
        ))
        ->take($amount)->pluck('id')->values()->all();
}

/**
 * @return list<string> the SQL of the searches that ran
 */
function searchesOf(Closure $search): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $search();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'vl_best') || str_contains($sql, 'vl_closeness')));
}

it('compares whole vectors of only the rows whose reduced vectors are closest', function (bool $ffi, bool $extension) {
    useVectorLiteFfi($ffi);
    useSqliteExtension($extension);
    $this->setUpDatabase();
    $this->fillVectorClusterTable(80, 36);
    $query = $this->createVectorArray(36);

    $shortlist = closestByFirstDimensions($query, 12);
    $expected = Vector::query()->includeModels($shortlist)->searchBestByVector($query, 5);
    $exact = Vector::query()->searchBestByVector($query, 5);

    $results = Vector::query()->shortlist(12)->searchBestByVector($query, 5);

    expect($results->pluck('id')->all())->toBe($expected->pluck('id')->all());
    // The shortlist decides: these vectors are random, so it misses some.
    expect($results->pluck('id')->all())->not->toBe($exact->pluck('id')->all());
    // Scored, and hydrated, as by any other search.
    expect($results->pluck('similarity')->all())->toEqualWithDelta($expected->pluck('similarity')->all(), 1e-6);
    expect($results->first()->getAttributes()['vector'])->toBe(Vector::find($results->first()->id)->getAttributes()['vector']);
})->with([
    'C' => [true, true],
    'FFI only' => [true, false],
    'PHP' => [false, false],
]);

it('gives the exact result when the shortlist holds every row', function () {
    $this->fillVectorClusterTable(60, 36);
    $query = $this->createVectorArray(36);

    $exact = Vector::query()->searchBestByVector($query, 10);

    // Fewer than 300 rows: the default keeps them all.
    expect(Vector::query()->shortlist()->searchBestByVector($query, 10)->pluck('similarity', 'id')->all())
        ->toBe($exact->pluck('similarity', 'id')->all());
    expect(Vector::query()->shortlist()->findBestByVector($query)->id)->toBe($exact->first()->id);
});

it('works within the closest clusters and with other conditions, also an "or"', function () {
    $this->fillVectorClusterTable(80, 36);
    $query = $this->createVectorArray(36);

    $clustered = fn () => Vector::query()->filterByClosestClusters(3);
    expect($clustered()->shortlist()->searchBestByVector($query, 8)->pluck('id')->all())
        ->toBe($clustered()->searchBestByVector($query, 8)->pluck('id')->all());

    // A row without a reduced vector that the conditions leave out stays out.
    DB::table('vectors')->where('id', 70)->update(['vector_small' => null]);
    $narrowed = fn () => Vector::query()->where('id', '<', 10)->orWhere('id', 20);
    $results = $narrowed()->shortlist()->searchBestByVector($query, 20);
    expect($results)->toHaveCount(10);
    expect($results->pluck('id')->all())->toBe($narrowed()->searchBestByVector($query, 20)->pluck('id')->all());
});

it('never loses a row that has no reduced vector of the current size', function () {
    $this->fillVectorClusterTable(40, 36);
    $query = $this->createVectorArray(36);
    [$binaryVector, $norm] = VectorLite::normalizeToBinary($query);
    $row = ['vector' => $binaryVector, 'vector_norm' => $norm, 'vector_hash' => VectorLite::hashVectorBlob($binaryVector)];

    // Inserted past the model, and reduced to another size than the config's now.
    $bulk = DB::table('vectors')->insertGetId(['title' => 'bulk'] + $row);
    $outdated = DB::table('vectors')->insertGetId(['title' => 'outdated', 'vector_small' => substr($binaryVector, 0, 16)] + $row);

    $results = Vector::query()->shortlist(2)->searchBestByVector($query, 2);

    expect($results->pluck('id')->sort()->values()->all())->toBe([$bulk, $outdated]);
});

it('keeps at least the rows the limit and the offset ask for', function () {
    $this->fillVectorClusterTable(40, 36);
    $query = $this->createVectorArray(36);

    expect(Vector::query()->shortlist(1)->searchBestByVector($query, 7))->toHaveCount(7);
    expect(Vector::query()->shortlist(1)->bestByVector($query, 7)->offset(5)->get())->toHaveCount(7);
    expect(Vector::query()->shortlist()->bestByVector($query, 7)->offset(5)->get()->pluck('id')->all())
        ->toBe(Vector::query()->bestByVector($query, 12)->get()->pluck('id')->slice(5)->values()->all());
});

it('leaves out the model that searches', function () {
    $this->fillVectorClusterTable(40, 36);
    $model = Vector::query()->findOrFail(7);

    $results = Vector::query()->shortlist()->searchBestByVector($model, 5);

    expect($results)->toHaveCount(5);
    expect($results->pluck('id')->all())->not->toContain(7);
});

it('compares whole vectors when there is nothing to make a shortlist from', function () {
    $this->fillVectorClusterTable(40, 36);
    $query = $this->createVectorArray(36);
    $shortlisted = fn (Closure $search) => str_contains(implode(searchesOf($search)), 'vl_closeness');

    expect($shortlisted(fn () => Vector::query()->shortlist()->searchBestByVector($query, 5)))->toBeTrue();
    // Not asked for.
    expect($shortlisted(fn () => Vector::query()->searchBestByVector($query, 5)))->toBeFalse();
    // A query no longer than a reduced vector: there are no rows to find with it.
    expect($shortlisted(fn () => Vector::query()->shortlist()->searchBestByVector($this->createVectorArray(6), 5)))->toBeFalse();
    // No limit: every row is asked for.
    expect(Vector::query()->shortlist(3)->searchBestByVector($query))->toHaveCount(40);

    // Reduced vectors turned off.
    config()->set('vector-lite.use_clustering_dimensions', false);
    expect($shortlisted(fn () => Vector::query()->shortlist()->searchBestByVector($query, 5)))->toBeFalse();
});

it('leaves a table without the reduced columns alone', function () {
    Schema::table('documents', function ($table) {
        $table->dropIndex(['embedding_small_hash']);
        $table->dropColumn(['embedding_small', 'embedding_small_norm', 'embedding_small_hash']);
    });
    DB::table('documents')->insert(['title' => 'one', 'embedding' => VectorLite::normalizeToBinary($this->createVectorArray(36))[0]]);

    expect(Document::query()->shortlist()->searchBestByVector($this->createVectorArray(36), 3))->toHaveCount(1);
});

it('reads the shortlist from the index alone', function () {
    $this->fillVectorClusterTable(60, 36);
    Schema::table('vectors', fn ($table) => $table->index(['vector_cluster_id', 'vector_small'], 'vectors_shortlist'));

    $plan = function (Closure $search): string {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $search();
        $query = collect(DB::getQueryLog())->first(fn ($query) => str_contains($query['query'], 'vl_closeness'));
        DB::disableQueryLog();

        return implode("\n", array_column(DB::select('explain query plan '.$query['query'], $query['bindings']), 'detail'));
    };

    $query = $this->createVectorArray(36);
    expect($plan(fn () => Vector::query()->shortlist()->searchBestByVector($query, 5)))->toContain('USING COVERING INDEX vectors_shortlist');
    expect($plan(fn () => Vector::query()->filterByClosestClusters(2)->shortlist()->searchBestByVector($query, 5)))->toContain('USING COVERING INDEX vectors_shortlist (vector_cluster_id=?');
});

it('works in a database that keeps its text in UTF-16', function () {
    useSqliteExtension(true);
    DB::statement('pragma encoding = "UTF-16"');
    $this->setUpDatabase();
    expect(VectorLite::storesTextAsUtf16(DB::connection()))->toBeTrue();
    $this->fillVectorClusterTable(40, 36);
    $query = $this->createVectorArray(36);

    $shortlist = closestByFirstDimensions($query, 10);
    expect(Vector::query()->shortlist(10)->searchBestByVector($query, 4)->pluck('id')->all())
        ->toBe(Vector::query()->includeModels($shortlist)->searchBestByVector($query, 4)->pluck('id')->all());
});

it('makes a shortlist of rows with string keys', function () {
    createCodeTables();
    foreach (range(1, 30) as $i) {
        Code::create(['id' => sprintf('%04d', $i), 'vector' => $this->createVectorArray(36)]);
    }
    $query = $this->createVectorArray(36);

    expect(Code::query()->shortlist()->searchBestByVector($query, 5)->modelKeys())
        ->toBe(Code::query()->searchBestByVector($query, 5)->modelKeys());
    expect(Code::query()->shortlist(6)->searchBestByVector($query, 5))->toHaveCount(5);
});

it('finds nothing in an empty table', function () {
    expect(Vector::query()->shortlist()->searchBestByVector($this->createVectorArray(36), 5))->toHaveCount(0);
});
