<?php

use Illuminate\Support\Facades\DB;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Document;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\Tests\Models\VectorCluster;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

// Saving a Vector embeds its text: every row gets a random vector from the faked endpoint.
beforeEach(fn () => $this->fakeEmbeddingApi());

/**
 * The ids of the clusters closest to a query vector, worked out apart from
 * the query builder.
 *
 * @param  array<int, float>  $query
 * @return list<int>
 */
function closestVectorClusters(array $query, ?int $amount = null): array
{
    return VectorLite::clustering(new Vector)->closestClusterIds(
        VectorLite::toClusteringBinary(VectorLite::normalizeToBinary($query)[0]),
        $amount
    );
}

it('narrows a search to the rows of the closest clusters with filterByClosestClusters(), instead of to no rows', function () {
    $this->fillVectorClusterTable(120, 36);
    $query = $this->createVectorArray(36);

    $closest = closestVectorClusters($query, 3);
    expect($closest)->toHaveCount(3);

    $results = Vector::query()->filterByClosestClusters(3)->searchBestByVector($query);

    // Every row of those clusters, no row of another, best first.
    $expected = Vector::query()->whereIn('vector_cluster_id', $closest)->searchBestByVector($query);
    expect($results)->not->toBeEmpty();
    expect($results->pluck('id')->all())->toBe($expected->pluck('id')->all());
    expect($results->pluck('vector_cluster_id')->unique()->sort()->values()->all())->toBe(collect($closest)->sort()->values()->all());
    expect($results->count())->toBeLessThan(Vector::count());
    expect($results->first()->similarity)->toBeGreaterThanOrEqual($results->last()->similarity);
});

it('works as a static call and together with a limit', function () {
    $this->fillVectorClusterTable(60, 36);
    $query = $this->createVectorArray(36);

    $results = Vector::filterByClosestClusters(2)->searchBestByVector($query, 4);

    expect($results)->toHaveCount(4);
    expect(array_diff($results->pluck('vector_cluster_id')->all(), closestVectorClusters($query, 2)))->toBe([]);
});

it('finds the same rows as a search of the whole table when every cluster is searched', function () {
    $this->fillVectorClusterTable(80, 36);
    $query = $this->createVectorArray(36);

    $everything = Vector::query()->searchBestByVector($query, 10);
    $filtered = Vector::query()->filterByClosestClusters(VectorCluster::count())->searchBestByVector($query, 10);

    expect($filtered->pluck('id')->all())->toBe($everything->pluck('id')->all());
});

it('picks the number of clusters to search from how many there are, or from the config', function () {
    $this->fillVectorClusterTable(150, 36);
    $query = $this->createVectorArray(36);
    $clusters = VectorCluster::count();
    expect($clusters)->toBeGreaterThan(9);

    $searched = fn (?int $amount = null) => Vector::query()
        ->filterByClosestClusters($amount)
        ->searchBestByVector($query)
        ->pluck('vector_cluster_id')
        ->unique()
        ->count();

    // Not set: the square root of the number of clusters.
    expect($searched())->toBe((int) ceil(sqrt($clusters)));

    // The config is read when the query is built - no reset needed.
    config()->set('vector-lite.clusters_to_search', 2);
    expect($searched())->toBe(2);

    // An amount on the call wins.
    expect($searched(5))->toBe(5);
});

it('always searches the rows that are in no cluster', function () {
    $this->fillVectorClusterTable(60, 36);
    $query = $this->createVectorArray(36);

    // A row that never went through the model: it is in no cluster.
    [$binaryVector, $norm] = VectorLite::normalizeToBinary($query);
    $id = DB::table('vectors')->insertGetId([
        'title' => 'unclustered',
        'vector' => $binaryVector,
        'vector_norm' => $norm,
        'vector_hash' => VectorLite::hashVectorBlob($binaryVector),
    ]);

    $best = Vector::query()->filterByClosestClusters(1)->findBestByVector($query);

    expect($best->id)->toBe($id);
    expect($best->similarity)->toEqualWithDelta(1.0, 0.00001);
});

it('searches every row when there are no clusters to pick from', function () {
    // Straight into the table: rows, but not one cluster.
    $this->fillVectorTable(30, 36);
    expect(VectorCluster::count())->toBe(0);

    $results = Vector::query()->filterByClosestClusters(3)->searchBestByVector($this->createVectorArray(36));

    expect($results)->toHaveCount(30);
});

it('leaves a model without clusters alone', function () {
    foreach (range(1, 8) as $i) {
        Document::create(['title' => "doc {$i}", 'embedding' => $this->createVectorArray(6)]);
    }

    $results = Document::query()->filterByClosestClusters()->whereVectorSimilarTo('embedding', $this->createVectorArray(6), -1.0)->get();

    expect($results)->toHaveCount(8);
});

it('applies the cluster filter to the other vector methods too', function () {
    $this->fillVectorClusterTable(80, 36);
    $query = $this->createVectorArray(36);
    $closest = closestVectorClusters($query, 2);
    $inClusters = Vector::query()->whereIn('vector_cluster_id', $closest)->count();

    expect(Vector::query()->filterByClosestClusters(2)->whereVector($query, '>', -1.0)->count())->toBe($inClusters);
    expect(Vector::query()->filterByClosestClusters(2)->selectSimilarity($query)->get())->toHaveCount($inClusters);
    expect(Vector::query()->filterByClosestClusters(2)->orderBySimilarity($query)->get())->toHaveCount($inClusters);
    expect(Vector::query()->filterByClosestClusters(2)->whereVectorSimilarTo('vector', $query, -1.0)->get())->toHaveCount($inClusters);
});

it('does not leave out the cluster that happens to have the id of the model that searches for clusters', function () {
    $this->fillVectorClusterTable(60, 36);
    $clusterIds = VectorCluster::query()->orderBy('id')->pluck('id');

    // A row whose id is also the id of a cluster.
    $model = Vector::query()->whereIn('id', $clusterIds)->firstOrFail();

    $clusters = Vector::query()->getBestClustersByVector($model, 1000);
    expect($clusters->pluck('id')->sort()->values()->all())->toBe($clusterIds->all());

    expect($model->getBestClusters(1000)->pluck('id')->all())->toContain($model->id);
    expect(Vector::query()->findBestClustersByVector($model))->not->toBeNull();

    // Searching its own table still leaves the model itself out.
    expect(Vector::query()->searchBestByVector($model, 1000)->pluck('id')->all())->not->toContain($model->id);
});

it('returns the best other row from findBestVectorMatch() on SQLite', function () {
    $this->fillVectorClusterTable(30, 36);
    $model = Vector::query()->firstOrFail();

    $expected = Vector::query()->bestByVector($model, 1)->first();
    $match = $model->findBestVectorMatch();

    expect($match)->not->toBeNull();
    expect($match->id)->toBe($expected->id);
    expect($match->id)->not->toBe($model->id);
    expect($match->similarity)->toBeLessThan(1.0);

    // Asked to include itself, nothing is more similar than the model.
    expect($model->findBestVectorMatch(true)->id)->toBe($model->id);
});

it('returns the best matches of a model, best first and without the model', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    $this->fillVectorClusterTable(60, 36);
    $model = Vector::query()->firstOrFail();

    $matches = $model->getBestVectorMatches(5);

    expect($matches)->toHaveCount(5);
    expect($matches->pluck('id')->all())->not->toContain($model->id);
    $similarities = $matches->pluck('similarity')->all();
    $sorted = $similarities;
    rsort($sorted);
    expect($similarities)->toBe($sorted);

    expect($model->findBestVectorMatch()->id)->toBe($matches->first()->id);
})->with(['sqlite', 'mysql', 'pgsql']);

it('relates a model to its cluster and a cluster to its models', function () {
    $this->fillVectorClusterTable(40, 36);

    $model = Vector::query()->firstOrFail();
    expect($model->cluster)->toBeInstanceOf(VectorCluster::class);
    expect($model->cluster->id)->toBe($model->vector_cluster_id);

    $cluster = VectorCluster::query()->firstOrFail();
    expect($cluster->models)->toHaveCount((int) $cluster->vector_count);
    expect($cluster->models->first())->toBeInstanceOf(Vector::class);
    expect($cluster->models->pluck('vector_cluster_id')->unique()->all())->toBe([$cluster->id]);
});

it('ignores models that were never saved in withoutModels() instead of matching no row', function () {
    $this->fillVectorTable(5, 36);

    expect(Vector::query()->withoutModels(new Vector)->count())->toBe(5);
    expect(Vector::query()->withoutModels([new Vector, Vector::query()->first()])->count())->toBe(4);
});
