<?php

use Illuminate\Support\Facades\DB;
use ThaKladd\VectorLite\Enums\ReduceBy;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Support\ClusterCache;
use ThaKladd\VectorLite\Support\SqliteFunctions;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Other;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\VectorLite;

use function PHPUnit\Framework\assertTrue;

ini_set('memory_limit', '20000M');

uses(VectorTestHelpers::class);

it('can connect to database', function () {
    $result = DB::select('SELECT 1 AS test');
    expect($result[0]->test)->toBe(1);
});

it('can create vector table and use vector methods - sqlite', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
    $vectorAmount = 100;

    $this->fakeEmbeddingApi();

    // Check if the table exists
    $this->assertTrue(DB::getSchemaBuilder()->hasTable('vectors'));

    // Fill the table with random vectors
    $this->fillVectorTable($vectorAmount, 36);

    // Check if the vectors are inserted
    $vectors = DB::table('vectors')->count();

    $this->assertSame($vectors, $vectorAmount);

    $vectorModel = Vector::query()->inRandomOrder()->first();

    $this->assertNotNull($vectorModel);
    $this->assertNotEmpty($vectorModel->vector);

    $similarVector = Vector::findBestByVector($vectorModel->vector);
    $this->assertNotNull($similarVector);
    $this->assertEquals($vectorModel->id, $similarVector->id);

    $similarVectorOther = Vector::bestByVector($vectorModel->vector, 1)->withoutModels($vectorModel)->first();

    $this->assertNotNull($similarVectorOther);
    $this->assertNotEquals($vectorModel->id, $similarVectorOther->id);

    // Make one random vector
    $vectorArray = $this->createVectorArray(36);
    $bestVectors = Vector::searchBestByVector($vectorArray, 3);

    $this->assertNotNull($bestVectors);
    $this->assertCount(3, $bestVectors);
    $this->assertTrue($bestVectors->first()->similarity > $bestVectors->last()->similarity);
});

it('can create vector table and use vector methods - mysql', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
    useMySqlConnection();
    $this->setUpDatabase();

    $this->fakeEmbeddingApi();

    $vectorAmount = 10;

    // Check if the table exists
    $this->assertTrue(DB::getSchemaBuilder()->hasTable('vectors'));

    // Fill the table with random vectors
    $this->fillVectorTable($vectorAmount, 36);

    // Check if the vectors are inserted
    $vectors = DB::table('vectors')->count();

    $this->assertSame($vectors, $vectorAmount);

    $vectorModel = Vector::query()->inRandomOrder()->first();

    $this->assertNotNull($vectorModel);
    $this->assertNotEmpty($vectorModel->vector);

    $similarVector = $vectorModel->findBestVectorMatch();
    $this->assertNotNull($similarVector);
    $this->assertNotEquals($vectorModel->id, $similarVector->id);

    $similarVectors = $vectorModel->getBestVectorMatches(5);
    $this->assertNotNull($similarVectors);
    $this->assertEquals($similarVector->id, $similarVectors->first()->id);
    $this->assertTrue($similarVectors->last()->similarity < $similarVectors->first()->similarity);
});

it('can do clustering of vectors - sqlite', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();

    $this->fakeEmbeddingApi();

    $vectorAmount = 5000; // 5000 should make the clustering have an effect on speed
    $clusterSize = config('vector-lite.clusters_size');
    $clusteringThreshold = $vectorAmount / $clusterSize * 3;

    $this->assertTrue(DB::getSchemaBuilder()->hasTable('vector_clusters'));
    $this->fillVectorClusterTable($vectorAmount, 36);

    $vectors = DB::table('vectors')->count();
    $this->assertSame($vectors, $vectorAmount);

    $vectorClusters = DB::table('vector_clusters')->count();
    $this->assertTrue($vectorClusters > 2);
    $this->assertTrue($vectorClusters <= $clusteringThreshold);

    $vectorModel = Vector::query()->inRandomOrder()->first();
    $this->assertNotNull($vectorModel);
    $this->assertNotEmpty($vectorModel->vector);

    $bestCluster = Vector::findBestClustersByVector($vectorModel->vector);
    $this->assertNotNull($bestCluster);
    // The closest centroid: at least as close as that of the model's own
    // cluster, which need not be the closest one (a split gives a row the
    // closer of two halves, and centroids move as rows join).
    $allClusters = $vectorModel->getBestClusters(DB::table('vector_clusters')->count());
    $this->assertSame($allClusters->first()->id, $bestCluster->id);
    $ownCluster = $allClusters->firstWhere('id', $vectorModel->vector_cluster_id);
    $this->assertNotNull($ownCluster);
    $this->assertGreaterThanOrEqual(round($ownCluster->similarity, 5), round($bestCluster->similarity, 5));

    $similarVector = Vector::findBestByVector($vectorModel->vector);
    $this->assertNotNull($similarVector);
    $this->assertEquals($vectorModel->id, $similarVector->id);

    $similarVectorOther = Vector::bestByVector($vectorModel->vector, 1)->withoutModels($vectorModel)->first();

    $this->assertNotNull($similarVectorOther);
    $this->assertNotEquals($vectorModel->id, $similarVectorOther->id);
    $vectorArray = $this->createVectorArray(36);
    $bestVectors = Vector::searchBestByVector($vectorArray, 3);

    $this->assertNotNull($bestVectors);
    $this->assertCount(3, $bestVectors);
    $this->assertTrue($bestVectors->first()->similarity > $bestVectors->last()->similarity);

    $bestVectors = Vector::filterByClosestClusters()->searchBestByVector($vectorModel->vector, 10);
    $this->assertCount(10, $bestVectors);

    // A search of the closest clusters compares a fraction of the rows.
    $closest = VectorLite::clustering(new Vector)->closestClusterIds(VectorLite::clusteringBinaryOf($vectorModel));
    $compared = Vector::query()->whereIn('vector_cluster_id', $closest)->orWhereNull('vector_cluster_id')->count();
    $this->assertLessThan($vectorAmount / 4, $compared);

    // With COSIM in C, 5000 rows are compared in less time than it takes to
    // pick the clusters: the time saved shows in PHP, or with far more rows.
    if (SqliteFunctions::computesInC(DB::connection())) {
        return;
    }

    // The best of several runs each, taken in turns: the table is small and
    // both searches take about a millisecond, so one-off work (reading the
    // centroids the first time) or a busy machine would otherwise decide the
    // outcome.
    $normalSearchTime = $limitedSearchTime = INF;
    for ($round = 0; $round < 15; $round++) {
        $startTime = microtime(true);
        Vector::searchBestByVector($vectorModel->vector, 10);
        $normalSearchTime = min($normalSearchTime, microtime(true) - $startTime);

        $startTime = microtime(true);
        Vector::filterByClosestClusters()->searchBestByVector($vectorModel->vector, 10);
        $limitedSearchTime = min($limitedSearchTime, microtime(true) - $startTime);
    }

    $this->assertTrue($normalSearchTime > $limitedSearchTime, "A search of the closest clusters ({$limitedSearchTime}s) was not faster than a search of every row ({$normalSearchTime}s)");
});

it('can do clustering of vectors - mysql', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
    useMySqlConnection();
    $this->setUpDatabase();

    $this->fakeEmbeddingApi();

    $vectorClusters = DB::table('vector_clusters')->count();

    $vectorAmount = 500;
    $clusterSize = config('vector-lite.clusters_size');
    $clusteringThreshold = $vectorAmount / $clusterSize * 3;

    $this->assertTrue(DB::getSchemaBuilder()->hasTable('vector_clusters'));
    $this->fillVectorClusterTable($vectorAmount, 36);

    $vectors = DB::table('vectors')->count();
    $this->assertSame($vectors, $vectorAmount);

    $vectorClusters = DB::table('vector_clusters');
    $vectorClustersCount = $vectorClusters->count();
    $this->assertTrue($vectorClustersCount > 2);
    $this->assertTrue($vectorClustersCount <= $clusteringThreshold);

    $vectorModel = Vector::query()->inRandomOrder()->first();
    $this->assertNotNull($vectorModel);
    $this->assertNotEmpty($vectorModel->vector);

    $bestCluster = $vectorModel->findBestCluster();
    $this->assertNotNull($bestCluster);
    // The closest centroid: at least as close as that of the model's own
    // cluster, which need not be the closest one (a split gives a row the
    // closer of two halves, and centroids move as rows join).
    $allClusters = $vectorModel->getBestClusters(DB::table('vector_clusters')->count());
    $this->assertSame($allClusters->first()->id, $bestCluster->id);
    $ownCluster = $allClusters->firstWhere('id', $vectorModel->vector_cluster_id);
    $this->assertNotNull($ownCluster);
    $this->assertGreaterThanOrEqual(round($ownCluster->similarity, 5), round($bestCluster->similarity, 5));

    $similarVector = $vectorModel->findBestVectorMatch();
    $this->assertNotNull($similarVector);
    $this->assertNotEquals($vectorModel->id, $similarVector->id);

    // The best match is looked for in the closest clusters - the model's own
    // among them - so it is at least as good as the best one in its own cluster.
    $ownCluster = Vector::query()
        ->where('vector_cluster_id', $vectorModel->vector_cluster_id)
        ->whereKeyNot($vectorModel->id)
        ->get();
    if ($ownCluster->isNotEmpty()) {
        $bestInOwnCluster = $ownCluster->findBestByVector($vectorModel);
        $this->assertGreaterThanOrEqual(round($bestInOwnCluster->similarity, 5), round($similarVector->similarity, 5));
    }

    $bestClusters = $vectorModel->getBestClusters(5);
    $this->assertTrue($bestClusters->last()->similarity < $bestClusters->first()->similarity);
});

/**
 * The VectorModel, when querying with an object instance
 * $vectorModel = VectorModel::find(1);
 * $vectorModel->...
 */
it('works with object calls', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();

    $this->fakeEmbeddingApi();

    $this->fillVectorTable(100, 36);
    $vectorModel = Vector::query()->inRandomOrder()->first();

    $similar = $vectorModel->findBestVectorMatch();
    $this->assertNotEquals($vectorModel, $similar);

    $similarModels = $vectorModel->getBestVectorMatches();
    $this->assertTrue($similarModels->first()?->similarity >= $similarModels->last()?->similarity);
});

/**
 * The VectorModel, when querying without an object instance
 * VectorModel::...
 */
it('works with static calls', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();

    $this->fakeEmbeddingApi();

    $this->fillVectorTable(100, 36);
    $vectorModel = Vector::query()->inRandomOrder()->first();
    $similarQuery = Vector::query();
    $similar = $similarQuery->findBestByVector($vectorModel);
    $this->assertNotEquals($vectorModel, $similar);

    $similarQuery = Vector::query();
    $similarModels = $similarQuery->searchBestByVector($vectorModel);
    $this->assertTrue($similarModels->first()->similarity >= $similarModels->last()->similarity);
});

it('can transform a vector', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
    $vector = $this->createVectorArray(32);
    [$normalizedVector, $norm] = VectorLite::normalize($vector);
    [$binaryVector, $norm2] = VectorLite::normalizeToBinary($vector);
    $this->assertEquals($norm, $norm2);
    $this->assertTrue(is_array($normalizedVector));
    $this->assertTrue(is_string($binaryVector));
    $arrayVector = VectorLite::binaryVectorToArray($binaryVector);
    // Packed as 4-byte floats: the same numbers up to float precision (sums
    // measured at most 5e-7 apart), not to the 4th decimal - rounding both
    // sums failed when they fell either side of a rounding boundary.
    expect(array_sum($arrayVector))->toEqualWithDelta(array_sum($normalizedVector), 1e-5);
    $denormalizedVector = VectorLite::denormalize($arrayVector, $norm);
    expect(array_sum($denormalizedVector))->toEqualWithDelta(array_sum($vector), 1e-5);
    $reducedVectorRPM = ReduceBy::RPM->reduceVector($vector, 6);
    $this->assertEquals(count($reducedVectorRPM), 6);
    $reducedVectorCA = ReduceBy::CHUNKED_AGGREGATION->reduceVector($vector, 6);
    $this->assertEquals(count($reducedVectorCA), 6);
});

it('can use the methods on the collection', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
    $this->fakeEmbeddingApi();

    $vectorAmount = 1000;
    $this->assertTrue(DB::getSchemaBuilder()->hasTable('vector_clusters'));
    $this->fillVectorClusterTable($vectorAmount, 36);
    $vectors = DB::table('vectors')->count();
    $this->assertSame($vectors, $vectorAmount);
    $vectorModel = Vector::query()->inRandomOrder()->first();
    $allVectors = Vector::all();

    $similarModel = $allVectors->findBestByVector($vectorModel);
    $this->assertEquals($similarModel->id, $vectorModel->id);

    $similarModels = $allVectors->searchBestByVector($vectorModel, 5);
    $this->assertTrue($similarModels->first()->similarity >= $similarModels->last()->similarity);

    $similarModels = $allVectors->sortBySimilarityToVector($vectorModel, 'asc');
    $this->assertTrue($similarModels->first()->similarity <= $similarModels->last()->similarity);

    $similarModels = $allVectors->filterAboveSimilarityThreshold($vectorModel, 0.1);
    $this->assertTrue(min($similarModels->pluckSimilarities()) >= 0.01);
});

it('changes model embedding after text change', function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();

    $this->fakeEmbeddingApi();

    $vectorAmount = 50;
    $this->fillVectorTable($vectorAmount, 36);

    $vectorModel = Vector::first();
    $vectorModelEmbed = $vectorModel->embed_hash;

    $vectorModel->title = 'another';
    $vectorModel->save();

    $vectorModelEmbed2 = $vectorModel->refresh()->embed_hash;
    assertTrue($vectorModelEmbed != $vectorModelEmbed2);

    $other = Other::first();
    $other->description = 'another';
    $other->save();
    $vectorModel->refresh()->save();
    $vectorModelEmbed3 = $vectorModel->embed_hash;

    assertTrue($vectorModelEmbed3 != $vectorModelEmbed2);
});
