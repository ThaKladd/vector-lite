<?php

namespace ThaKladd\VectorLite\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use ThaKladd\VectorLite\VectorLite;

/**
 * @implements CastsAttributes<array<int, float>|null, array<int, float|int>|null>
 */
class VectorBinaryCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes)
    {
        if (! is_string($value)) {
            return null;
        }

        /** @var array<int, float> $floats unpack() gives an array for any string, 1-based as it always was here */
        $floats = unpack('f*', $value);

        return $floats;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes)
    {
        if ($value === null) {
            $model->setAttribute($key.'_norm', null);

            return null;
        }

        [$binaryVector, $norm] = VectorLite::normalizeToBinary($value);

        $model->setAttribute($key.'_norm', $norm);

        return $binaryVector;
    }
}
