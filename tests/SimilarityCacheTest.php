<?php

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

// The similarity cache is only used when similarity is computed in PHP:
// no FFI, and COSIM_CACHE in SQL, not the C COSIM of the library.
beforeEach(function () {
    disableVectorLiteFfi();
    useSqliteExtension(false);
    $this->setUpDatabase();
    config()->set('vector-lite.use_cached_cosim', true);
});

/**
 * How many similarities the in-process cache holds.
 */
function cachedSimilarities(): int
{
    return count(VectorLite::$dot, COUNT_RECURSIVE) - count(VectorLite::$dot);
}

/**
 * Counts the writes of the similarity cache to a cache store.
 */
function countSimilarityCacheWrites(int &$writes): void
{
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$writes) {
        if ($event->key === 'vector-lite:similarities') {
            $writes++;
        }
    });
}

it('writes the similarity cache to the cache store once, not once for every row', function () {
    config()->set('vector-lite.cache_driver', 'array');
    $writes = 0;
    countSimilarityCacheWrites($writes);

    $this->fillVectorTable(40, 36);

    expect(Vector::query()->searchBestByVector($this->createVectorArray(36), 5))->toHaveCount(5);
    expect(cachedSimilarities())->toBe(40);
    expect($writes)->toBe(0);

    VectorLite::persistCache();
    expect($writes)->toBe(1);

    $stored = Cache::store('array')->get('vector-lite:similarities');
    expect(count($stored, COUNT_RECURSIVE) - count($stored))->toBe(40);

    // Nothing new since: nothing to write.
    VectorLite::persistCache();
    expect($writes)->toBe(1);

    // The application writes it when it terminates.
    Vector::query()->searchBestByVector($this->createVectorArray(36), 5);
    $this->app->terminate();
    expect($writes)->toBe(2);
});

it('reads the stored similarities back when they are first needed', function () {
    config()->set('vector-lite.cache_driver', 'array');
    $this->fillVectorTable(10, 36);
    $query = $this->createVectorArray(36);

    Vector::query()->searchBestByVector($query, 10);
    VectorLite::persistCache();

    // Make what is stored recognizable, then start over as a new request would.
    $stored = Cache::store('array')->get('vector-lite:similarities');
    foreach ($stored as $queryHash => $similarities) {
        foreach ($similarities as $vectorHash => $similarity) {
            $stored[$queryHash][$vectorHash] = 0.25;
        }
    }
    Cache::store('array')->put('vector-lite:similarities', $stored, 60);
    VectorLite::reset();
    disableVectorLiteFfi();

    $similarities = Vector::query()->searchBestByVector($query, 10)->pluck('similarity')->unique()->values()->all();

    expect($similarities)->toBe([0.25]);
});

it('writes nothing anywhere when no cache store is configured', function () {
    expect(config('vector-lite.cache_driver'))->toBeFalse();
    $writes = 0;
    countSimilarityCacheWrites($writes);

    $this->fillVectorTable(10, 36);
    Vector::query()->searchBestByVector($this->createVectorArray(36), 5);
    VectorLite::persistCache();
    $this->app->terminate();

    expect(cachedSimilarities())->toBe(10);
    expect($writes)->toBe(0);
});

it('takes its cache store from VECTOR_LITE_CACHE_DRIVER, not from the CACHE_DRIVER of the application', function () {
    $set = function (string $name, ?string $value): void {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    };

    try {
        $set('CACHE_DRIVER', 'redis');
        expect((require __DIR__.'/../config/vector-lite.php')['cache_driver'])->toBeFalse();

        $set('VECTOR_LITE_CACHE_DRIVER', 'array');
        expect((require __DIR__.'/../config/vector-lite.php')['cache_driver'])->toBe('array');
    } finally {
        $set('CACHE_DRIVER', null);
        $set('VECTOR_LITE_CACHE_DRIVER', null);
    }
});

it('never keeps more similarities than cache_max_similarities', function () {
    config()->set('vector-lite.cache_max_similarities', 25);
    $this->fillVectorTable(60, 36);
    $query = $this->createVectorArray(36);

    $cached = Vector::query()->searchBestByVector($query, 60)->pluck('similarity', 'id')->all();
    expect(cachedSimilarities())->toBeGreaterThan(0)->toBeLessThanOrEqual(25);

    Vector::query()->searchBestByVector($this->createVectorArray(36), 60);
    expect(cachedSimilarities())->toBeLessThanOrEqual(25);

    // Whatever was dropped on the way, the scores are those of the uncached function.
    config()->set('vector-lite.use_cached_cosim', false);
    $plain = Vector::query()->searchBestByVector($query, 60)->pluck('similarity', 'id')->all();

    expect(array_keys($cached))->toEqualCanonicalizing(array_keys($plain));
    foreach ($plain as $id => $similarity) {
        expect($cached[$id])->toEqualWithDelta($similarity, 0.000001);
    }
});

it('caches no similarities with cache_max_similarities at zero, and still scores right', function () {
    config()->set('vector-lite.cache_max_similarities', 0);
    $this->fillVectorTable(20, 36);
    $model = Vector::query()->firstOrFail();

    $best = Vector::query()->findBestByVector($model->vector);

    expect($best->id)->toBe($model->id);
    expect($best->similarity)->toEqualWithDelta(1.0, 0.00001);
    expect(VectorLite::$dot)->toBe([]);
});

it('keeps the unpacked vectors within cache_memory_limit', function () {
    // A megabyte: room for 31 unpacked vectors of 1536 floats.
    config()->set('vector-lite.cache_memory_limit', 1);
    // No similarity is remembered, so every comparison gets to the vectors.
    config()->set('vector-lite.cache_max_similarities', 0);
    VectorLiteConfig::refresh();

    $vectors = [];
    foreach (range(1, 80) as $ignored) {
        $binaryVector = VectorLite::normalizeToBinary($this->createVectorArray(1536))[0];
        $vectors[VectorLite::hashVectorBlob($binaryVector)] = $binaryVector;
    }

    $mostKept = 0;
    foreach (range(1, 3) as $ignored) {
        $query = VectorLite::normalizeToBinary($this->createVectorArray(1536))[0];
        $queryHash = VectorLite::hashVectorBlob($query);

        foreach ($vectors as $hash => $binaryVector) {
            $similarity = VectorLite::cosineSimilarityBinaryCache($hash, $binaryVector, $queryHash, $query);

            expect($similarity)->toEqualWithDelta(VectorLite::cosineSimilarityBinary($binaryVector, $query), 0.000001);
            $mostKept = max($mostKept, count(VectorLite::$cache));
        }
    }

    // Vectors were kept (from the second time they came by), but never more than fit.
    expect($mostKept)->toBeGreaterThan(0)->toBeLessThanOrEqual(31);
});

it('keeps the vectors that come back, from the second time they are compared', function () {
    config()->set('vector-lite.cache_memory_limit', 1);
    config()->set('vector-lite.cache_max_similarities', 0);
    VectorLiteConfig::refresh();

    $vectors = [];
    foreach (range(1, 10) as $ignored) {
        $binaryVector = VectorLite::normalizeToBinary($this->createVectorArray(1536))[0];
        $vectors[VectorLite::hashVectorBlob($binaryVector)] = $binaryVector;
    }

    $compare = function () use ($vectors) {
        $query = VectorLite::normalizeToBinary($this->createVectorArray(1536))[0];
        foreach ($vectors as $hash => $binaryVector) {
            VectorLite::cosineSimilarityBinaryCache($hash, $binaryVector, VectorLite::hashVectorBlob($query), $query);
        }
    };

    // Seen once: most vectors of a search never come back, so nothing is kept yet.
    $compare();
    expect(VectorLite::$cache)->toBe([]);

    $compare();
    $compare();
    expect(VectorLite::$cache)->toHaveCount(10);

    VectorLite::flushMemoryCache();
    expect(VectorLite::$cache)->toBe([]);
});

it('keeps no unpacked vectors with cache_memory_limit at zero', function () {
    config()->set('vector-lite.cache_memory_limit', 0);
    $this->fillVectorTable(20, 36);

    foreach (range(1, 3) as $ignored) {
        Vector::query()->searchBestByVector($this->createVectorArray(36), 5);
    }

    expect(VectorLite::$cache)->toBe([]);
    expect(cachedSimilarities())->toBe(60);
});

it('does not use the similarity cache when similarity is computed in C', function () {
    enableVectorLiteFfiOrSkip();
    $this->fillVectorTable(20, 36);

    $sql = Vector::query()->bestByVector($this->createVectorArray(36), 5)->toSql();
    Vector::query()->searchBestByVector($this->createVectorArray(36), 5);

    expect($sql)->toContain('COSIM(')->not->toContain('COSIM_CACHE');
    expect(VectorLite::$dot)->toBe([]);
    expect(VectorLite::$cache)->toBe([]);
});

it('reads no more stored similarities than cache_max_similarities', function () {
    config()->set('vector-lite.cache_driver', 'array');
    $this->fillVectorTable(10, 36);
    $query = $this->createVectorArray(36);

    Vector::query()->searchBestByVector($query, 10);
    VectorLite::persistCache();

    // What this search needs first, then what other searches left behind.
    $stored = Cache::store('array')->get('vector-lite:similarities');
    foreach (['other-a', 'other-b'] as $other) {
        $stored[$other] = array_fill_keys(array_map(fn ($i) => "row-$i", range(1, 20)), 0.5);
    }
    Cache::store('array')->put('vector-lite:similarities', $stored, 60);
    VectorLite::reset();
    disableVectorLiteFfi();
    config()->set('vector-lite.cache_max_similarities', 15);

    Vector::query()->searchBestByVector($query, 10);

    expect(cachedSimilarities())->toBe(10);
});

it('does not read the stored similarities for a request that only saves models', function () {
    config()->set('vector-lite.cache_driver', 'array');
    Cache::store('array')->put('vector-lite:similarities', ['query' => ['row' => 0.5]], 60);

    $vector = new Vector;
    $vector->vector = $this->createVectorArray(36);

    expect(VectorLite::$dot)->toBe([]);
});

it('drops what it holds when cache_max_similarities is lowered below it', function () {
    $this->fillVectorTable(40, 36);
    Vector::query()->searchBestByVector($this->createVectorArray(36), 5);
    expect(cachedSimilarities())->toBe(40);

    config()->set('vector-lite.cache_max_similarities', 5);
    $vector = new Vector;
    $vector->vector = $this->createVectorArray(36);

    expect(cachedSimilarities())->toBe(0);
});

it('accounts for the extra array slot of a power-of-two vector in the cache', function () {
    config()->set('vector-lite.cache_memory_limit', 1);
    config()->set('vector-lite.cache_max_similarities', 0);
    VectorLiteConfig::refresh();

    $query = VectorLite::normalizeToBinary($this->createVectorArray(128))[0];
    $targets = [];
    foreach (range(1, 500) as $i) {
        $targets[] = VectorLite::normalizeToBinary($this->createVectorArray(128))[0];
    }

    // Warm the seen filter and the unpacked query before measuring what
    // keeping the targets costs. Use the same keys on the second pass.
    foreach ($targets as $id => $target) {
        VectorLite::cosineSimilarityBinaryCache($id, $target, 'q', $query);
    }

    $before = memory_get_usage();
    $peak = 0;
    foreach ($targets as $id => $target) {
        VectorLite::cosineSimilarityBinaryCache($id, $target, 'q', $query);
        $peak = max($peak, memory_get_usage() - $before);
    }

    // Allow a little room for the cache's own hash table.
    expect($peak)->toBeLessThanOrEqual(1024 * 1024 + 64 * 1024);
});
