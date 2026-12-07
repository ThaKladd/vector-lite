<?php

namespace ThaKladd\VectorLite\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use ThaKladd\VectorLite\VectorLite;

/**
 * @implements CastsAttributes<array<int, float>|null, array<int, float|int>|null>
 */
class VectorNormalizedCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes)
    {
        return is_string($value) ? array_map('floatval', explode(',', $value)) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes)
    {
        if ($value === null) {
            $model->setAttribute($key.'_norm', null);

            return null;
        }

        // Normalize and then implode
        [$vector, $norm] = VectorLite::normalize($value);
        $model->setAttribute($key.'_norm', $norm);

        return $vector;
    }
}
