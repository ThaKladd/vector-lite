<?php

namespace ThaKladd\VectorLite\Tests\Models;

use ThaKladd\VectorLite\Models\VectorModel;

/**
 * A clustered model whose cluster model has UUID keys. Its tables only
 * exist in the tests that create them.
 */
class Memo extends VectorModel
{
    protected $guarded = [];
}
