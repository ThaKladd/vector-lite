<?php

namespace ThaKladd\VectorLite\Tests\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use ThaKladd\VectorLite\Models\VectorModel;

/**
 * A clustered model with soft deletes and no $embedFields: its vectors are
 * set by hand. Its tables only exist in the tests that create them.
 */
class Note extends VectorModel
{
    use SoftDeletes;

    protected $guarded = [];
}
