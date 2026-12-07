<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Switches the default connection to MySQL (the CI service / DDEV db), to
 * exercise vector-lite's non-SQLite path. Call $this->setUpDatabase() after.
 */
function useMySqlConnection(): void
{
    config()->set('database.default', 'mysql');

    DB::purge();
    DB::reconnect();
}

/**
 * Enables the shipped FFI library (auto-detected for the running OS/arch -
 * see VectorLiteFfi::defaultLibraryPath()) and skips (rather than fails)
 * when this environment genuinely can't exercise it: no "ffi" extension,
 * an unsupported platform (e.g. macOS has no shipped binary yet), or
 * ffi.enable not set to "true" in php.ini.
 */
function enableVectorLiteFfiOrSkip(): void
{
    if (! extension_loaded('ffi')) {
        test()->markTestSkipped('The "ffi" extension is not loaded.');
    }

    config()->set('vector-lite.ffi.enabled', true);
    config()->set('vector-lite.ffi.library_path', null);
    VectorLiteFfi::reset();

    if (! VectorLiteFfi::isAvailable()) {
        test()->markTestSkipped(
            'FFI is not usable here - no shipped library for '.PHP_OS_FAMILY.'/'.php_uname('m').
            ', or ffi.enable is not "true" in php.ini.'
        );
    }
}

/**
 * Turns the FFI library off, for what only happens when similarity is
 * computed in PHP (the similarity cache, clustering in PHP).
 */
function disableVectorLiteFfi(): void
{
    config()->set('vector-lite.ffi.enabled', false);
    VectorLiteFfi::reset();
}

/**
 * For a test that runs once with the FFI library and once without it.
 */
function useVectorLiteFfi(bool $ffi): void
{
    $ffi ? enableVectorLiteFfiOrSkip() : disableVectorLiteFfi();
}

/**
 * Every cluster's count is the number of rows that point at it, no cluster
 * is empty or larger than $limit, and every row with a vector is in one.
 */
function expectConsistentClusters(int $limit, string $table = 'vectors', ?string $connection = null): void
{
    $clusterTable = Str::singular($table).'_clusters';
    $foreignKey = Str::singular($clusterTable).'_id';
    $countColumn = Str::singular($table).'_count';
    $database = DB::connection($connection);

    $members = $database->table($table)
        ->whereNotNull($foreignKey)
        ->selectRaw("{$foreignKey} as cluster, count(*) as members")
        ->groupBy($foreignKey)
        ->pluck('members', 'cluster')
        ->map(fn ($count) => (int) $count)
        ->all();
    $counts = $database->table($clusterTable)
        ->pluck($countColumn, 'id')
        ->map(fn ($count) => (int) $count)
        ->all();

    ksort($members);
    ksort($counts);

    expect($counts)->toBe($members);
    expect($counts === [] ? 0 : max($counts))->toBeLessThanOrEqual($limit);
    expect($database->table($table)->whereNotNull('vector')->whereNull($foreignKey)->count())->toBe(0);
}
