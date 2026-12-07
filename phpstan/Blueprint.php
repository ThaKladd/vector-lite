<?php

namespace Illuminate\Database\Schema;

class Blueprint
{
    // Externally called macros in your migrations
    public function vectorLite(string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null): void {}

    public function vectorLiteCluster(string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null): void {}

    public function dropVectorLite(string $column, ?bool $reduced = null): void {}

    public function dropVectorLiteColumns(string $column, ?bool $reduced = null): void {}

    // Internal helper macro you call from other macros
    public function vectorLiteColumns(string $column, ?int $dimensions = null, bool $fixed = false, ?bool $reduced = null): void {}
}
