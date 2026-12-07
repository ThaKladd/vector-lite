<?php

namespace ThaKladd\VectorLite\Commands\Concerns;

use Illuminate\Console\Command;

/**
 * @mixin Command
 */
trait ReadsArguments
{
    /**
     * A required argument of the command, as the string it always is.
     * (Console argument values are typed as anything at all.)
     */
    protected function stringArgument(string $key): string
    {
        $value = $this->argument($key);

        return is_string($value) ? $value : '';
    }
}
