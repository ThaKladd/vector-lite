<?php

namespace ThaKladd\VectorLite\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<array<int, float>|null, array<int, float|int>|null>
 */
class VectorStringCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes)
    {
        return is_string($value) ? array_map('floatval', explode(',', $value)) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes)
    {
        return $value === null ? null : implode(',', $value);
    }
}
