<?php

namespace ThaKladd\VectorLite\Tests\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Models\VectorModel;

class MemoCluster extends VectorModel
{
    use HasUuids {
        newUniqueId as private timeOrderedId;
    }

    /**
     * Keys in no particular order, as a model that makes them with
     * Str::uuid() has - HasUuids itself makes keys that count up with time.
     */
    public static bool $randomKeys = false;

    protected $guarded = [];

    public function newUniqueId()
    {
        return self::$randomKeys ? (string) Str::uuid() : $this->timeOrderedId();
    }
}
