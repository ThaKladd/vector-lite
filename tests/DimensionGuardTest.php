<?php

use Illuminate\Support\Facades\DB;
use ThaKladd\VectorLite\Support\ClusterCache;
use ThaKladd\VectorLite\Support\ClusterIndex;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Note;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\Tests\Models\VectorCluster;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

beforeEach(function () {
    VectorLiteConfig::reset();
    ClusterCache::reset();
    VectorLiteFfi::reset();
});

afterEach(fn () => VectorLiteFfi::reset());

/**
 * Inserts rows straight into "vectors" - $dimensions per row, in order -
 * the way a table looks halfway through re-embedding with another model.
 *
 * @param  array<int, int>  $dimensions
 * @return array<int, int> the inserted ids, keyed like $dimensions
 */
function insertVectorsOfLengths(object $test, array $dimensions): array
{
    DB::table('others')->insert(['description' => 'test', 'created_at' => now(), 'updated_at' => now()]);

    return array_map(function (int $size) use ($test) {
        $record = (fn () => $this->createVectorRecord($size, true))->call($test);

        return DB::table('vectors')->insertGetId($record);
    }, $dimensions);
}

it('scores two vectors of different lengths as non-matching in every PHP cosine variant', function () {
    [$long] = VectorLite::normalizeToBinary($this->createVectorArray(36));
    [$short] = VectorLite::normalizeToBinary($this->createVectorArray(24));
    $longArray = VectorLite::binaryVectorToArray($long);
    $shortArray = VectorLite::binaryVectorToArray($short);

    expect(VectorLite::cosineSimilarityBinary($long, $short))->toBe(VectorLite::NON_MATCHING_SIMILARITY);
    expect(VectorLite::cosineSimilarityBinary($short, $long))->toBe(-1.0);
    expect(VectorLite::cosineSimilarityBinaryCache('long-hash', $long, 'short-hash', $short))->toBe(-1.0);
    expect(VectorLite::cosineSimilarity($longArray, $shortArray))->toBe(-1.0);
    expect(VectorLite::cosineSimilarityCache('long-array', $longArray, 'short-array', $shortArray))->toBe(-1.0);

    // Nothing was memoized for the mismatched pair.
    expect(VectorLite::$dot['long-hash']['short-hash'] ?? null)->toBeNull();

    // A missing vector is non-matching too, rather than a TypeError.
    expect(VectorLite::cosineSimilarityBinary(null, $long))->toBe(-1.0);
    expect(VectorLite::cosineSimilarityBinaryCache(null, null, 'long-hash', $long))->toBe(-1.0);

    // Equal lengths still compute normally.
    expect(round(VectorLite::cosineSimilarityBinary($long, $long), 4))->toBe(1.0);
});

it('scores vectors of different lengths as non-matching on the FFI path instead of reading past the shorter one', function () {
    if (! extension_loaded('ffi')) {
        $this->markTestSkipped('The "ffi" extension is not loaded.');
    }
    config()->set('vector-lite.ffi.enabled', true);
    config()->set('vector-lite.ffi.library_path', null);
    if (! VectorLiteFfi::isAvailable()) {
        $this->markTestSkipped('FFI is not usable in this environment.');
    }

    [$long] = VectorLite::normalizeToBinary($this->createVectorArray(36));
    [$short] = VectorLite::normalizeToBinary($this->createVectorArray(24));

    expect(VectorLite::cosineSimilarityBinary($long, $short))->toBe(-1.0);
    expect(VectorLite::cosineSimilarityBinaryCache('ffi-long', $long, 'ffi-short', $short))->toBe(-1.0);
    expect(round(VectorLite::cosineSimilarityBinary($long, $long), 4))->toBe(1.0);
});

it('scores vectors of different lengths as non-matching in SQLite COSIM and COSIM_CACHE', function () {
    [$long] = VectorLite::normalizeToBinary($this->createVectorArray(36));
    [$short] = VectorLite::normalizeToBinary($this->createVectorArray(24));

    $row = DB::selectOne(
        'SELECT COSIM(?, ?) AS plain, COSIM_CACHE(?, ?, ?, ?) AS cached, COSIM(NULL, ?) AS missing',
        [$long, $short, 'sql-long', $long, 'sql-short', $short, $long]
    );

    expect((float) $row->plain)->toBe(-1.0);
    expect((float) $row->cached)->toBe(-1.0);
    expect((float) $row->missing)->toBe(-1.0);
});

it('ranks rows of another length last, with the same score, in SQL and in the collection API - sqlite', function () {
    $ids = insertVectorsOfLengths($this, [36, 24, 36, 24, 36]);
    $mismatched = [$ids[1], $ids[3]];
    $query = $this->createVectorArray(36);

    $sql = Vector::searchBestByVector($query, 10);
    $collection = Vector::all()->searchBestByVector($query, null);

    foreach ([$sql, $collection] as $results) {
        expect($results)->toHaveCount(5);
        expect($results->take(-2)->pluck('id')->sort()->values()->all())->toBe($mismatched);
        expect($results->take(-2)->pluck('similarity')->all())->toBe([-1.0, -1.0]);
        expect($results->take(3)->every(fn ($row) => $row->similarity > -1.0))->toBeTrue();
    }

    expect(Vector::query()->whereVector($query, '>', -0.5)->pluck('id')->sort()->values()->all())
        ->toBe([$ids[0], $ids[2], $ids[4]]);
});

it('ranks rows of another length last in the PHP path - mysql', function () {
    useMySqlConnection();
    $this->setUpDatabase();
    VectorLiteConfig::reset();

    $ids = insertVectorsOfLengths($this, [36, 24, 36, 24, 36]);
    $query = $this->createVectorArray(36);

    $results = Vector::all()->searchBestByVector($query, null);
    expect($results->take(-2)->pluck('id')->sort()->values()->all())->toBe([$ids[1], $ids[3]]);
    expect($results->take(-2)->pluck('similarity')->all())->toBe([-1.0, -1.0]);

    $matches = Vector::find($ids[0])->getBestVectorMatches(10);
    expect($matches->take(-2)->pluck('similarity')->all())->toBe([-1.0, -1.0]);
});

it('starts a new cluster instead of joining one of another vector length', function () {
    config()->set('vector-lite.use_clustering_dimensions', false);
    VectorLiteConfig::reset();
    $this->fakeEmbeddingApi();

    foreach (range(1, 5) as $i) {
        Vector::create(['title' => "old model {$i}"]);
    }
    $oldClusters = VectorCluster::pluck('id')->all();

    config()->set('vector-lite.default_dimensions', 24);
    $new = Vector::create(['title' => 'new model']);
    $new->refresh();

    expect($oldClusters)->not->toContain($new->vector_cluster_id);
    expect(strlen(VectorCluster::find($new->vector_cluster_id)->vector))->toBe(24 * 4);
    expect((float) $new->vector_cluster_match)->toBe(1.0);
});

it('re-clusters a row whose vector changed on update instead of leaving it without a cluster', function () {
    $this->fakeEmbeddingApi();
    foreach (range(1, 25) as $i) {
        Vector::create(['title' => "row {$i}"]);
    }

    $row = Vector::query()->whereNotNull('vector_cluster_id')->first();
    $row->title = 'a completely different title';
    $row->save();

    expect($row->refresh()->vector_cluster_id)->not->toBeNull();
    expect(Vector::query()->whereNull('vector_cluster_id')->count())->toBe(0);
    expect((int) VectorCluster::sum('vector_count'))->toBe(Vector::count());
});

it('keeps every score within -1 and 1, so a row is as like itself as can be', function (bool $ffi) {
    useVectorLiteFfi($ffi);

    // Packed as 32-bit floats, [1, 3] normalized is a hair longer than 1 -
    // its score with itself a hair more than 1 in PHP.
    [$packed] = VectorLite::normalizeToBinary([1, 3]);
    [$opposite] = VectorLite::normalizeToBinary([-1, -3]);

    expect(VectorLite::cosineSimilarityBinary($packed, $packed))->toBe(1.0);
    expect(VectorLite::cosineSimilarityBinaryCache('a', $packed, 'b', $packed))->toBe(1.0);
    expect(VectorLite::cosineSimilarity(VectorLite::binaryVectorToArray($packed), VectorLite::binaryVectorToArray($packed)))->toBe(1.0);
    expect(VectorLite::cosineSimilarityBinary($opposite, $packed))->toBe(-1.0);

    // So whereVectorBetween() with its default range finds the row itself.
    createNoteTables();
    Note::create(['vector' => [1, 3]]);
    expect(Note::query()->whereVectorBetween([1, 3])->count())->toBe(1);
})->with(['with FFI' => true, 'in PHP' => false]);

it('scores bytes that are no whole number of floats as non-matching', function (bool $ffi) {
    useVectorLiteFfi($ffi);

    expect(VectorLite::cosineSimilarityBinary('abcde', 'abcde'))->toBe(VectorLite::NON_MATCHING_SIMILARITY);
    expect(VectorLite::cosineSimilarityBinaryCache('a', 'abcde', 'b', 'abcde'))->toBe(VectorLite::NON_MATCHING_SIMILARITY);
})->with(['with FFI' => true, 'in PHP' => false]);

it('normalizes vectors whose squares would overflow, and refuses values that are no number', function () {
    [$vector, $norm] = VectorLite::normalize([1e200, 1e200]);

    expect($vector[0])->toEqualWithDelta(M_SQRT1_2, 1e-12);
    expect($vector[1])->toEqualWithDelta(M_SQRT1_2, 1e-12);
    expect($norm)->toEqualWithDelta(M_SQRT2 * 1e200, 1e188);

    expect(fn () => VectorLite::normalize([1.0, NAN]))->toThrow(InvalidArgumentException::class);
    expect(fn () => VectorLite::normalize([1.0, INF]))->toThrow(InvalidArgumentException::class);
});

it('scores in plain PHP exactly as the sum of the products in their order, for every length', function () {
    disableVectorLiteFfi();

    // Enough pairs of every length that adding up in another order shows.
    mt_srand(11);
    foreach (range(1, 40) as $length) {
        foreach (range(1, 25) as $pair) {
            $a = VectorLite::normalizeToBinary($this->createVectorArray($length))[0];
            $b = VectorLite::normalizeToBinary($this->createVectorArray($length))[0];
            $expected = VectorLite::dotProductOfLists(array_values(unpack('f*', $a)), array_values(unpack('f*', $b)), $length);
            $expected = max(-1.0, min(1.0, $expected));

            expect(VectorLite::cosineSimilarityBinary($a, $b))->toBe($expected);
            // Through the similarity cache too, the first time and once kept.
            foreach (range(1, 3) as $ignored) {
                expect(VectorLite::cosineSimilarityBinaryCache("target{$length}-{$pair}", $b, "query{$length}-{$pair}", $a))->toBe($expected);
            }
        }
    }
    mt_srand();
});

it('preserves centroid keys and tie order when loading interleaved dimensions', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $short = pack('f*', 1);
    $long = pack('f*', 1, 0);
    foreach ([$short, $long, $long.'x', pack('f*', -1), pack('f*', 0, 1), $long] as $packed) {
        DB::table('vector_clusters')->insert(['vector' => $packed, 'vector_count' => 1]);
    }

    $db = DB::connection();
    $index = ClusterIndex::for($db, 'vector_clusters', 'id', 'vector');
    expect($index->similarities($db, $long))->toBe([2 => 1.0, 6 => 1.0, 5 => 0.0]);
    expect($index->similarities($db, $short))->toBe([1 => 1.0, 4 => -1.0]);
    expect($index->nearest($db, $long))->toBe([2, 1.0]);
    expect($index->nearest($db, $long.'x'))->toBeNull();
})->with(['with FFI' => true, 'without FFI' => false]);

it('ranks packed queries like their array equivalents on either side of unit length', function () {
    foreach ([[1, 0], [3, 4], [0, 1]] as $coordinates) {
        $vector = new Vector;
        $vector->vector = $coordinates;
        $vector->saveQuietly();
    }

    $rows = Vector::query()->orderBy('id')->get();
    $expected = Vector::query()->searchBestByVector([3, 4], 3)->pluck('similarity', 'id')->all();
    expect(array_keys($expected))->toBe([2, 3, 1]);

    foreach ([pack('f*', 3, 4), pack('f*', 0.375, 0.5)] as $packed) {
        expect(Vector::query()->searchBestByVector($packed, 3)->pluck('similarity', 'id')->all())->toBe($expected);
        expect($rows->searchBestByVector($packed, 3)->modelKeys())->toBe([2, 3, 1]);
    }
});

it('does not turn an incomplete packed float into a valid search', function () {
    $vector = new Vector;
    $vector->vector = [1, 0];
    $vector->saveQuietly();

    $malformed = pack('f*', 1, 0)."\x01";
    expect(VectorLite::binaryVectorsComparable($malformed, $malformed))->toBeFalse();
    expect(Vector::query()->whereVector($malformed, '>', 0)->count())->toBe(0);
});
