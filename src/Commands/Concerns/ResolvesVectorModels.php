<?php

namespace ThaKladd\VectorLite\Commands\Concerns;

use Illuminate\Console\Command;
use ThaKladd\VectorLite\Models\VectorModel;
use Throwable;

/**
 * @mixin Command
 */
trait ResolvesVectorModels
{
    /**
     * The VectorModel class a command argument names: a fully-qualified
     * class, or a class name in the application's (Models) namespace.
     *
     * @return class-string<VectorModel>|null
     */
    protected function resolveModelClass(string $name): ?string
    {
        $name = ltrim($name, '\\');
        $candidates = [$name];

        try {
            $namespace = $this->laravel->getNamespace();
            $candidates[] = $namespace.'Models\\'.$name;
            $candidates[] = $namespace.$name;
        } catch (Throwable) {
            // No detectable application namespace - only a fully-qualified name works.
        }

        foreach ($candidates as $candidate) {
            if (class_exists($candidate) && is_subclass_of($candidate, VectorModel::class)) {
                return $candidate;
            }
        }

        return null;
    }
}
