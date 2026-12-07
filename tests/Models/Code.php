<?php

namespace ThaKladd\VectorLite\Tests\Models;

use ThaKladd\VectorLite\Models\VectorModel;

/**
 * A clustered model with a string key that it is given, such as '0042'.
 * Its tables only exist in the tests that create them.
 */
class Code extends VectorModel
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
