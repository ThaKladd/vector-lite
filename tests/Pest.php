<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Support\SqliteFunctions;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\Tests\TestCase;
use ThaKladd\VectorLite\VectorLite;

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
 * Switches the default connection to PostgreSQL, configured by PGSQL_HOST,
 * PGSQL_PORT, PGSQL_DATABASE, PGSQL_USER and PGSQL_PASSWORD - and skips the
 * test when PGSQL_HOST is not set. Call $this->setUpDatabase() after.
 */
function usePostgresConnection(): void
{
    $host = getenv('PGSQL_HOST') ?: ($_ENV['PGSQL_HOST'] ?? null);
    if (! $host) {
        test()->markTestSkipped('No PostgreSQL to test against: set PGSQL_HOST.');
    }

    config()->set('database.connections.pgsql', [
        'driver' => 'pgsql',
        'host' => $host,
        'port' => getenv('PGSQL_PORT') ?: 5432,
        'database' => getenv('PGSQL_DATABASE') ?: 'postgres',
        'username' => getenv('PGSQL_USER') ?: 'postgres',
        'password' => getenv('PGSQL_PASSWORD') ?: '',
        'charset' => 'utf8',
        'prefix' => '',
        'search_path' => 'public',
        'sslmode' => 'prefer',
    ]);
    config()->set('database.default', 'pgsql');

    DB::purge();
    DB::reconnect();
}

/**
 * Switches the default connection to the driver of a "drivers" dataset
 * entry; SQLite (the default) needs nothing. Call $this->setUpDatabase() after.
 */
function useDriverConnection(string $driver): void
{
    match ($driver) {
        'mysql' => useMySqlConnection(),
        'pgsql' => usePostgresConnection(),
        default => null,
    };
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
 * COSIM in C (the library loaded as an SQLite extension) or in PHP, for
 * every connection opened from now on: the open ones are closed, so call
 * $this->setUpDatabase() after it for the tables of an in-memory database.
 */
function useSqliteExtension(bool $on): void
{
    config()->set('vector-lite.sqlite_extension', $on);
    SqliteFunctions::reset();
    foreach (array_keys(DB::getConnections()) as $name) {
        DB::purge($name);
    }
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

/**
 * The tables of the Note model (soft deletes, vectors set by hand), with
 * the index on the cluster foreign key that `vector-lite:cluster` adds.
 */
/**
 * The table of cluster versions, as the migrations make it.
 */
/**
 * The warnings vector-lite logs from here on, through the real logger, which
 * writes to the null channel. Not a Log::spy(): Testbench logs every PHP
 * deprecation through Log too, and the spy's channel() returns null - on an
 * older Laravel under a newer PHP, a deprecation while it was in place broke
 * the test at random (it depended on which classes were loaded already).
 *
 * @return ArrayObject<int, string>
 */
function vectorLiteWarnings(): ArrayObject
{
    config()->set('logging.default', 'null');
    /** @var ArrayObject<int, string> $warnings */
    $warnings = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $log) use ($warnings) {
        if ($log->level === 'warning' && str_starts_with($log->message, 'vector-lite:')) {
            $warnings[] = $log->message;
        }
    });

    return $warnings;
}

function createClusterVersionsTable(?string $connection = null): void
{
    $schema = Schema::connection($connection);
    if (! $schema->hasTable(VectorLite::CLUSTER_VERSIONS_TABLE)) {
        $schema->create(VectorLite::CLUSTER_VERSIONS_TABLE, function (Blueprint $table) {
            $table->string('cluster_table')->primary();
            $table->unsignedBigInteger('version')->default(0);
        });
    }
}

/**
 * Counts the version of a cluster table up, as the change of a cluster by
 * another process does - for a test that changes one past the package.
 */
function countClusterVersionUp(string $clusterTable): void
{
    if (Schema::hasTable(VectorLite::CLUSTER_VERSIONS_TABLE)) {
        DB::table(VectorLite::CLUSTER_VERSIONS_TABLE)->upsert(
            [['cluster_table' => $clusterTable, 'version' => 1]],
            ['cluster_table'],
            ['version' => DB::raw(DB::getQueryGrammar()->wrap('version').' + 1')]
        );
    }
}

/**
 * The version of a cluster table, as the table of cluster versions has it.
 */
function clusterVersion(string $clusterTable, ?string $connection = null): int
{
    return (int) DB::connection($connection)->table(VectorLite::CLUSTER_VERSIONS_TABLE)->where('cluster_table', $clusterTable)->value('version');
}

function createNoteTables(): void
{
    // Left from an earlier test on a database that outlives it (MySQL, Postgres).
    Schema::dropIfExists('notes');
    Schema::dropIfExists('note_clusters');
    Schema::create('note_clusters', function (Blueprint $table) {
        $table->id();
        $table->vectorLiteCluster('vector');
        $table->integer('note_count')->default(0);
        $table->timestamps();
    });

    Schema::create('notes', function (Blueprint $table) {
        $table->id();
        $table->foreignId('note_cluster_id')->nullable()->index()->constrained();
        $table->double('note_cluster_match')->nullable();
        $table->string('title')->nullable();
        $table->vectorLite('vector');
        $table->softDeletes();
        $table->timestamps();
    });
}

/**
 * The tables of the Memo model, whose clusters have UUID keys.
 */
function createMemoTables(): void
{
    // Left from an earlier test on a database that outlives it (MySQL, Postgres).
    Schema::dropIfExists('memos');
    Schema::dropIfExists('memo_clusters');

    Schema::create('memo_clusters', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->vectorLiteCluster('vector');
        $table->integer('memo_count')->default(0);
        $table->timestamps();
    });
    Schema::create('memos', function (Blueprint $table) {
        $table->id();
        $table->foreignUuid('memo_cluster_id')->nullable()->index()->constrained();
        $table->double('memo_cluster_match')->nullable();
        $table->vectorLite('vector');
        $table->timestamps();
    });
}

/**
 * The tables of the Code model, whose keys are strings of digits.
 */
function createCodeTables(): void
{
    // Left from an earlier test on a database that outlives it (MySQL, Postgres).
    Schema::dropIfExists('codes');
    Schema::dropIfExists('code_clusters');
    Schema::create('code_clusters', function (Blueprint $table) {
        $table->id();
        $table->vectorLiteCluster('vector');
        $table->integer('code_count')->default(0);
        $table->timestamps();
    });
    Schema::create('codes', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->foreignId('code_cluster_id')->nullable()->index()->constrained();
        $table->double('code_cluster_match')->nullable();
        $table->vectorLite('vector');
        $table->timestamps();
    });
}
