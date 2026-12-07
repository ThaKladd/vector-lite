<?php

namespace ThaKladd\VectorLite\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\VectorLite;

/**
 * Casts a vector-lite binary vector column to/from a plain float array -
 * the SQLite equivalent of Laravel's AI SDK `'embedding' => 'array'` cast
 * for a native pgvector column:
 *
 *     protected function casts(): array
 *     {
 *         return ['embedding' => AsVector::class];
 *     }
 *
 * Unlike the legacy `$model->vector = [...]` mutator (HasVector::setVectorAttribute,
 * always keyed to the literal attribute name "vector"), this cast is keyed to
 * whatever column name it's declared against, so it also works for arbitrary
 * per-model vector column names. It writes the companion `_norm`/`_hash`
 * columns alongside the packed binary value, and - when applied to a
 * VectorModel's configured vector column with clustering-dimension reduction
 * enabled - the `_small` trio too, matching what setVectorAttribute() maintains.
 *
 * @implements CastsAttributes<array<int, float>|null, array<int, float|int>|null>
 */
class AsVector implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<int, float>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        // Postgres hands a bytea column to PHP as a stream.
        $value = VectorLite::bytes($value);
        if (! is_string($value)) {
            return null;
        }

        $norm = (float) ($attributes[$key.'_norm'] ?? 1.0);

        return VectorLite::denormalizeFromBinary($value, $norm);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $clustered = $model instanceof VectorModel && $key === $model::vectorColumn();

        if ($value === null) {
            $columns = [$key => null, $key.'_norm' => null, $key.'_hash' => null];

            // The reduced vector goes with the vector it was made from - also
            // when the model was read without it.
            if ($clustered && (isset($attributes[$key.'_small']) || VectorLite::mayHaveUnreadColumn($model, $attributes, $key.'_small'))) {
                $columns += [$key.'_small' => null, $key.'_small_norm' => null, $key.'_small_hash' => null];
            }

            return $columns;
        }

        [$binaryVector, $norm] = VectorLite::normalizeToBinary($value);

        $columns = [
            $key => $binaryVector,
            $key.'_norm' => $norm,
            $key.'_hash' => VectorLite::hashVectorBlob($binaryVector),
        ];

        // Mirrors the "_small" reduction HasVector::setVectorAttribute() performs,
        // but only when this cast is applied to a VectorModel's own configured
        // vector column - an arbitrary secondary vector column on the same model
        // (or a cast on a plain, non-VectorModel Eloquent model) has no clustering
        // concept to reduce for.
        if ($clustered) {
            $columns += VectorLite::reducedColumns($key, $binaryVector, $norm, $attributes, $model);
        }

        return $columns;
    }
}
