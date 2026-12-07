<?php

use ThaKladd\VectorLite\Support\KMeans;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;

dataset('ffi', ['with FFI' => true, 'in PHP' => false]);

/**
 * Packed unit vectors close to one axis of the space - a tight group. No
 * randomness: the same call always gives the same vectors.
 *
 * @return list<string>
 */
function vectorsAround(int $axis, int $amount, int $dimension = 8, float $spread = 0.05): array
{
    $vectors = [];
    for ($i = 0; $i < $amount; $i++) {
        $vector = [];
        for ($d = 0; $d < $dimension; $d++) {
            $vector[] = ($d === $axis ? 1.0 : 0.0) + $spread * sin(($i + 1) * ($d + 1) * 12.9898 + $axis);
        }
        $vectors[] = VectorLite::normalizeToBinary($vector)[0];
    }

    return $vectors;
}

function dotOfPacked(string $vectorA, string $vectorB): float
{
    return VectorLite::dotProduct(VectorLite::binaryVectorToArray($vectorA), VectorLite::binaryVectorToArray($vectorB));
}

it('cuts two groups of vectors apart', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $vectors = [...vectorsAround(0, 20), ...vectorsAround(3, 30)];

    [$left, $right, $centroidLeft, $centroidRight, $similarities] = KMeans::split($vectors);

    $halves = [$left, $right];
    usort($halves, fn (array $a, array $b) => $a[0] <=> $b[0]);
    expect($halves[0])->toBe(range(0, 19));
    expect($halves[1])->toBe(range(20, 49));

    // Each half has its centroid: the normalized mean of its vectors.
    expect(strlen($centroidLeft))->toBe(8 * 4);
    expect(dotOfPacked($centroidLeft, $centroidLeft))->toEqualWithDelta(1.0, 0.0001);
    expect(dotOfPacked($centroidRight, $centroidRight))->toEqualWithDelta(1.0, 0.0001);

    // And every vector its similarity to the centroid of its own half.
    expect($similarities)->toHaveCount(50);
    foreach ($left as $position) {
        expect($similarities[$position])->toEqualWithDelta(dotOfPacked($vectors[$position], $centroidLeft), 0.0001);
        expect($similarities[$position])->toBeGreaterThan(0.9);
    }
    foreach ($right as $position) {
        expect($similarities[$position])->toEqualWithDelta(dotOfPacked($vectors[$position], $centroidRight), 0.0001);
    }
})->with('ffi');

it('never cuts off a sliver: each half gets at least a quarter', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    // One vector far from all the others.
    $vectors = [...vectorsAround(0, 39), ...vectorsAround(3, 1)];

    [$left, $right] = KMeans::split($vectors);

    expect(min(count($left), count($right)))->toBeGreaterThanOrEqual(10);
    $all = [...$left, ...$right];
    sort($all);
    expect($all)->toBe(range(0, 39));
})->with('ffi');

it('cuts vectors that are all the same in two as well', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $vectors = array_fill(0, 10, vectorsAround(2, 1)[0]);

    [$left, $right, $centroidLeft, $centroidRight, $similarities] = KMeans::split($vectors);

    expect(count($left) + count($right))->toBe(10);
    expect(min(count($left), count($right)))->toBeGreaterThanOrEqual(2);
    expect(dotOfPacked($centroidLeft, $vectors[0]))->toEqualWithDelta(1.0, 0.0001);
    expect(dotOfPacked($centroidRight, $vectors[0]))->toEqualWithDelta(1.0, 0.0001);
    expect(array_sum($similarities) / 10)->toEqualWithDelta(1.0, 0.0001);
})->with('ffi');

it('cuts the smallest sets there are', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $pair = [vectorsAround(0, 1)[0], vectorsAround(3, 1)[0]];

    [$left, $right] = KMeans::split($pair);
    expect([count($left), count($right)])->toBe([1, 1]);

    [$left, $right, $centroid] = KMeans::split([$pair[0]]);
    expect($left)->toBe([0]);
    expect($right)->toBe([]);
    expect($centroid)->toBe($pair[0]);
})->with('ffi');

it('finds the groups a set of vectors falls into', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $vectors = [...vectorsAround(0, 30), ...vectorsAround(3, 30), ...vectorsAround(6, 30)];

    $kmeans = KMeans::train($vectors, 3);
    expect($kmeans->count())->toBe(3);

    [$indexes, $similarities] = $kmeans->assign($vectors);
    expect($indexes)->toHaveCount(90);

    // One centroid per group, a different one for each.
    $groups = array_map(fn (array $group) => array_values(array_unique($group)), array_chunk($indexes, 30));
    expect($groups[0])->toHaveCount(1);
    expect($groups[1])->toHaveCount(1);
    expect($groups[2])->toHaveCount(1);
    expect(array_unique([$groups[0][0], $groups[1][0], $groups[2][0]]))->toHaveCount(3);

    foreach ($indexes as $position => $index) {
        expect($similarities[$position])->toEqualWithDelta(dotOfPacked($vectors[$position], $kmeans->centroid($index)), 0.0001);
        expect($similarities[$position])->toBeGreaterThan(0.9);
    }

    // A vector it has not seen goes with its group.
    [$index] = $kmeans->assign([vectorsAround(3, 1, 8, 0.2)[0]]);
    expect($index[0])->toBe($groups[1][0]);
})->with('ffi');

it('asks for no more centroids than there are vectors', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $vectors = [...vectorsAround(0, 2), ...vectorsAround(3, 2)];

    $kmeans = KMeans::train($vectors, 50);

    expect($kmeans->count())->toBeGreaterThan(0)->toBeLessThanOrEqual(4);
    expect($kmeans->assign($vectors)[0])->toHaveCount(4);
    expect(KMeans::train([], 5)->count())->toBe(0);
    expect(KMeans::train([], 5)->assign($vectors))->toBe([[], []]);
})->with('ffi');

it('sizes its sample to the number of clusters, within what fits in memory', function (bool $ffi) {
    useVectorLiteFfi($ffi);

    // Enough vectors per cluster...
    expect(KMeans::sampleSize(10, 64 * 4))->toBeGreaterThanOrEqual(5000);
    expect(KMeans::sampleSize(1000, 64 * 4))->toBeGreaterThanOrEqual(20000);
    // ...but never more than fit in memory: not for long vectors, and not for
    // more clusters than that (clusters_size = 1 on 100,000 rows of 768).
    $memory = fn (int $bytes) => VectorLiteFfi::supportsBatch() ? $bytes * 2 : ($bytes >> 2) * 16 + 128;
    foreach ([[1000, 100000 * 4], [142858, 768 * 4]] as [$clusters, $bytes]) {
        expect(KMeans::sampleSize($clusters, $bytes))->toBeGreaterThan(0);
        expect(KMeans::sampleSize($clusters, $bytes) * $memory($bytes))->toBeLessThanOrEqual(64 * 1024 * 1024);
    }
})->with('ffi');

it('finds the closest centroid of every vector in one call to the C library', function () {
    enableVectorLiteFfiOrSkip();
    if (! VectorLiteFfi::supportsBatch()) {
        test()->markTestSkipped('The FFI library in use only has the dot product.');
    }

    foreach ([1, 5, 16, 33, 36] as $dimension) {
        $points = [];
        $centroids = [];
        foreach (range(1, 40) as $i) {
            $points[] = VectorLite::normalizeToBinary(array_map(fn ($d) => sin($i * ($d + 1) * 1.7) + 0.01, range(0, $dimension - 1)))[0];
        }
        foreach (range(1, 7) as $i) {
            $centroids[] = VectorLite::normalizeToBinary(array_map(fn ($d) => cos($i * ($d + 1) * 0.9) + 0.01, range(0, $dimension - 1)))[0];
        }

        [$indexes, $similarities] = VectorLiteFfi::nearest(implode('', $points), implode('', $centroids), $dimension);

        expect($indexes)->toHaveCount(40);
        foreach ($points as $position => $point) {
            $scores = array_map(fn (string $centroid) => dotOfPacked($point, $centroid), $centroids);

            expect($similarities[$position])->toEqualWithDelta(max($scores), 0.0001);
            expect($scores[$indexes[$position]])->toEqualWithDelta(max($scores), 0.0001);
        }
    }
});

it('runs k-means in the C library: normalized centroids, every vector with its closest one', function () {
    enableVectorLiteFfiOrSkip();
    if (! VectorLiteFfi::supportsBatch()) {
        test()->markTestSkipped('The FFI library in use only has the dot product.');
    }

    $vectors = [...vectorsAround(0, 25), ...vectorsAround(3, 35), ...vectorsAround(6, 15)];
    $seeds = $vectors[0].$vectors[30].$vectors[70];

    $result = VectorLiteFfi::kmeans(implode('', $vectors), $seeds, 8, 10);

    expect($result['counts'])->toBe([25, 35, 15]);
    expect(array_count_values($result['assignment']))->toBe([0 => 25, 1 => 35, 2 => 15]);

    $centroids = str_split($result['centroids'], 8 * 4);
    expect($centroids)->toHaveCount(3);
    foreach ($centroids as $centroid) {
        expect(dotOfPacked($centroid, $centroid))->toEqualWithDelta(1.0, 0.0001);
    }
    foreach ($vectors as $position => $vector) {
        expect($result['similarity'][$position])->toEqualWithDelta(dotOfPacked($vector, $centroids[$result['assignment'][$position]]), 0.0001);
    }

    // The seeds were not touched: the caller's string is not written to.
    expect($seeds)->toBe($vectors[0].$vectors[30].$vectors[70]);
});

it('says what it runs on', function () {
    disableVectorLiteFfi();
    $status = VectorLiteFfi::status();
    expect($status['available'])->toBeFalse();
    expect($status['batch'])->toBeFalse();
    expect($status['reason'])->toBeString()->not->toBe('');

    enableVectorLiteFfiOrSkip();
    $status = VectorLiteFfi::status();
    expect($status['available'])->toBeTrue();
    expect($status['library'])->toBeString()->not->toBe('');
});
