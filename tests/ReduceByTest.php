<?php

use Illuminate\Support\Facades\Http;
use ThaKladd\VectorLite\Enums\ReduceBy;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

it('reuses the cached random projection matrix for identical dimension pairs', function () {
    $vectorA = $this->createVectorArray(24);
    $vectorB = $this->createVectorArray(24);

    $reducedA1 = ReduceBy::RPM->reduceVector($vectorA, 8);
    $reducedA2 = ReduceBy::RPM->reduceVector($vectorA, 8);
    $reducedB = ReduceBy::RPM->reduceVector($vectorB, 8);

    expect($reducedA1)->toHaveCount(8);
    // Same input through the same cached projection matrix -> identical output.
    expect($reducedA1)->toBe($reducedA2);
    // Different input through the same matrix -> different output.
    expect($reducedA1)->not->toBe($reducedB);
});

it('aggregates chunks with CHUNKED_AGGREGATION, dropping any remainder when dimensions do not divide evenly', function () {
    $vector = range(1, 10); // 10 values into 3 chunks of 3 (floor(10/3)=3); the 10th value is dropped.
    $reduced = ReduceBy::CHUNKED_AGGREGATION->reduceVector($vector, 3);

    expect($reduced)->toBe([2, 5, 8]);
});

it('delegates NEW_EMBEDDING reduction to the EmbeddingService as a document embedding', function () {
    config()->set('vector-lite.embeddings.document_prefix', 'doc: ');
    config()->set('vector-lite.embeddings.query_prefix', 'query: ');
    $this->fakeEmbeddingVectors(['doc: some text' => [0.1, 0.2, 0.3, 0.4]]);

    $reduced = ReduceBy::NEW_EMBEDDING->reduceVector('some text', 4);

    expect($reduced)->toBe([0.1, 0.2, 0.3, 0.4]);
    Http::assertSent(fn ($request) => $request['dimensions'] === 4);
});

it('gives every input/output dimension pair its own projection matrix, never a stale one', function () {
    $reducedFrom19 = ReduceBy::RPM->reduceVector($this->createVectorArray(19), 5);
    $reducedFrom23 = ReduceBy::RPM->reduceVector($this->createVectorArray(23), 5);

    expect($reducedFrom19)->toHaveCount(5);
    expect($reducedFrom23)->toHaveCount(5);
    expect(file_exists(storage_path('app/random_project_19_5.json')))->toBeTrue();
    expect(file_exists(storage_path('app/random_project_23_5.json')))->toBeTrue();
});

it('regenerates a cached projection matrix whose shape does not match its dimension pair', function () {
    $path = storage_path('app/random_project_17_3.json');
    file_put_contents($path, json_encode([[1, 0], [0, 1]])); // 2x2, not 3x17

    $reduced = ReduceBy::RPM->reduceVector($this->createVectorArray(17), 3);

    $matrix = json_decode(file_get_contents($path), true);
    expect($reduced)->toHaveCount(3);
    expect($matrix)->toHaveCount(3);
    expect($matrix[0])->toHaveCount(17);

    unlink($path);
    @unlink(storage_path('app/random_project_17_3.bin'));
    @unlink(storage_path('app/random_project_17_3.json.lock'));
});

it('keeps a packed copy of the projection matrix next to the JSON file', function () {
    $json = storage_path('app/random_project_21_4.json');
    $packed = storage_path('app/random_project_21_4.bin');
    @unlink($json);
    @unlink($packed);

    $vector = $this->createVectorArray(21);
    $reduced = ReduceBy::RPM->reduceVector($vector, 4);

    expect(is_file($json))->toBeTrue();
    expect(is_file($packed))->toBeTrue();
    expect(filesize($packed))->toBeGreaterThan(4 * 21 * 4);

    // The JSON file is the matrix: every output is one of its rows times the vector.
    $matrix = json_decode(file_get_contents($json), true);
    foreach ($matrix as $row => $weights) {
        $expected = 0.0;
        foreach ($weights as $column => $weight) {
            $expected += $weight * $vector[$column];
        }
        expect($reduced[$row])->toEqualWithDelta($expected, 0.0001);
    }

    // A packed vector goes through the same matrix.
    $fromBinary = ReduceBy::RPM->reduceBinaryVector(pack('f*', ...$vector), 4);
    foreach ($reduced as $row => $value) {
        expect($fromBinary[$row])->toEqualWithDelta($value, 0.0001);
    }

    unlink($json);
    unlink($packed);
    @unlink($json.'.lock');
});

it('ignores a packed copy that does not belong to the JSON file, and writes a new one', function () {
    $json = storage_path('app/random_project_22_3.json');
    $packed = storage_path('app/random_project_22_3.bin');

    // A matrix that simply picks the first three values of a vector.
    $matrix = [];
    foreach (range(0, 2) as $row) {
        $matrix[] = array_map(fn (int $column) => $column === $row ? 1 : 0, range(0, 21));
    }
    file_put_contents($json, json_encode($matrix));
    file_put_contents($packed, 'left over from another matrix');

    $vector = $this->createVectorArray(22);
    $reduced = ReduceBy::RPM->reduceVector($vector, 3);

    expect($reduced[0])->toEqualWithDelta($vector[0], 0.0001);
    expect($reduced[1])->toEqualWithDelta($vector[1], 0.0001);
    expect($reduced[2])->toEqualWithDelta($vector[2], 0.0001);
    expect(json_decode(file_get_contents($json), true))->toBe($matrix);
    expect(file_get_contents($packed))->not->toBe('left over from another matrix');

    unlink($json);
    unlink($packed);
    @unlink($json.'.lock');
});

it('says which method reduces text when a vector method is given a string', function (ReduceBy $method) {
    expect(fn () => $method->reduceVector('some text', 6))
        ->toThrow(InvalidArgumentException::class, 'only ReduceBy::NEW_EMBEDDING reduces text');
})->with([ReduceBy::RPM, ReduceBy::CHUNKED_AGGREGATION, ReduceBy::TRUNCATE]);

it('makes the same projection matrix for the same sizes on every machine, and leaves mt_rand() alone', function () {
    $make = new ReflectionMethod(ReduceBy::class, 'loadOrCreateMatrix');
    $dir = sys_get_temp_dir().'/vector-lite-matrix-'.uniqid();
    mkdir($dir);

    try {
        // The app's own sequence goes on as if no matrix was made in between.
        mt_srand(42);
        $expected = [mt_rand(), mt_rand(), mt_rand()];
        mt_srand(42);
        $make->invoke(null, "{$dir}/a.json", "{$dir}/a.bin", 7, 29);
        expect([mt_rand(), mt_rand(), mt_rand()])->toBe($expected);
        mt_srand();

        // Another machine, with a storage folder of its own; and other sizes.
        $make->invoke(null, "{$dir}/b.json", "{$dir}/b.bin", 7, 29);
        $make->invoke(null, "{$dir}/c.json", "{$dir}/c.bin", 8, 29);

        $a = json_decode((string) file_get_contents("{$dir}/a.json"), true);
        $c = json_decode((string) file_get_contents("{$dir}/c.json"), true);
        expect(file_get_contents("{$dir}/b.json"))->toBe(file_get_contents("{$dir}/a.json"))
            ->and(file_get_contents("{$dir}/b.bin"))->toBe(file_get_contents("{$dir}/a.bin"))
            ->and($a)->toHaveCount(7)
            ->and($c)->toHaveCount(8)
            ->and(array_slice($c, 0, 7))->not->toBe($a);

        // The values of these sizes, as PHP 8.3 to 8.6 make them, with glibc and musl.
        expect($a[0][0])->toBe(0.4651534271934704)
            ->and($a[6][28])->toBe(-0.5045656186057815);

        $values = array_merge(...$a);
        expect($values)->toHaveCount(7 * 29)
            ->and(min($values))->toBeGreaterThanOrEqual(-1.0)
            ->and(max($values))->toBeLessThanOrEqual(1.0)
            ->and(count(array_unique($values)))->toBe(7 * 29);
    } finally {
        array_map('unlink', glob("{$dir}/*") ?: []);
        rmdir($dir);
    }
});

it('keeps the first dimensions with TRUNCATE, the same from a list and from a packed vector', function () {
    $vector = [0.5, -0.25, 0.125, 1.0, 2.0];

    expect(ReduceBy::TRUNCATE->reduceVector($vector, 3))->toBe([0.5, -0.25, 0.125]);
    expect(ReduceBy::TRUNCATE->reduceBinaryVector(pack('f*', ...$vector), 3))->toBe([0.5, -0.25, 0.125]);
});

it('takes the reduction method from the config by its value too', function () {
    config()->set('vector-lite.reduction_method', 'truncate');
    $binary = VectorLite::normalizeToBinary($this->createVectorArray(36))[0];

    $expected = VectorLite::normalizeToBinary(array_slice(VectorLite::binaryVectorToArray($binary), 0, 6))[0];

    expect(VectorLite::toClusteringBinary($binary))->toBe($expected);
    expect(VectorLite::reducedVector($binary)[0])->toBe($expected);
});
