<?php

use ThaKladd\VectorLite\Casts\VectorBinaryCast;
use ThaKladd\VectorLite\Casts\VectorNormalizedCast;
use ThaKladd\VectorLite\Casts\VectorStringCast;
use ThaKladd\VectorLite\Tests\Models\Vector;

it('lets the older vector casts store and read null', function (string $cast) {
    $model = new Vector;

    expect((new $cast)->set($model, 'other_vector', null, []))->toBeNull()
        ->and((new $cast)->get($model, 'other_vector', null, []))->toBeNull();
})->with([VectorBinaryCast::class, VectorNormalizedCast::class, VectorStringCast::class]);

it('reads a vector through VectorBinaryCast as before: normalized floats, keyed from 1', function () {
    $model = new Vector;
    $cast = new VectorBinaryCast;

    $binary = $cast->set($model, 'other_vector', [3.0, 4.0], []);
    $vector = $cast->get($model, 'other_vector', $binary, []);

    expect($model->getAttribute('other_vector_norm'))->toBe(5.0)
        ->and(array_keys($vector))->toBe([1, 2])
        ->and($vector[1])->toEqualWithDelta(0.6, 1e-6)
        ->and($vector[2])->toEqualWithDelta(0.8, 1e-6);
});
