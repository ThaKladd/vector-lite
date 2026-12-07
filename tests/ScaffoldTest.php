<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ThaKladd\VectorLite\Commands\VectorLiteClusterCommand;
use ThaKladd\VectorLite\Commands\VectorLiteMakeCommand;
use ThaKladd\VectorLite\VectorLite;

/**
 * Runs a generated migration's up() or down().
 */
function runGeneratedMigration(string $code, string $direction): void
{
    $file = tempnam(sys_get_temp_dir(), 'vector-lite-migration');
    file_put_contents($file, $code);

    try {
        (require $file)->{$direction}();
    } finally {
        unlink($file);
    }
}

it('generates migrations for the connection of the model that undo what they did, whatever the config is by then', function () {
    config()->set('database.connections.search', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $table = 'notes';
    Schema::connection('search')->create($table, fn (Blueprint $blueprint) => $blueprint->id());

    $columns = VectorLiteMakeCommand::migration($table, 'vector', 'search', false);
    $clusters = VectorLiteClusterCommand::migration($table, 'it_clusters', 'search', 'vector', false);

    runGeneratedMigration($columns, 'up');
    runGeneratedMigration($clusters, 'up');

    $search = Schema::connection('search');
    expect($search->hasColumns($table, ['embed_hash', 'vector', 'vector_norm', 'vector_hash', 'it_cluster_id', 'it_cluster_match']))->toBeTrue();
    expect($search->hasColumn($table, 'vector_small'))->toBeFalse();
    expect($search->hasTable('it_clusters'))->toBeTrue();
    expect(Schema::hasTable('it_clusters'))->toBeFalse();
    expect($search->hasColumns(VectorLite::CLUSTER_VERSIONS_TABLE, ['cluster_table', 'version']))->toBeTrue();

    // Reduced vectors turned on since: the migrations still drop only what they added.
    config()->set('vector-lite.use_clustering_dimensions', true);
    runGeneratedMigration($clusters, 'down');
    runGeneratedMigration($columns, 'down');

    expect($search->hasTable('it_clusters'))->toBeFalse();
    expect($search->getColumnListing($table))->toBe(['id']);
    // Other clustered models of the database may count on it.
    expect($search->hasTable(VectorLite::CLUSTER_VERSIONS_TABLE))->toBeTrue();

    // A second model's migration finds it there.
    runGeneratedMigration(VectorLiteClusterCommand::migration($table, 'it_clusters', 'search', 'vector', false), 'up');
    expect($search->hasTable('it_clusters'))->toBeTrue();
});

it('publishes a migration that adds the table of cluster versions, once', function () {
    $migration = file_get_contents(__DIR__.'/../database/migrations/create_vector_lite_cluster_versions_table.php.stub');
    Schema::dropIfExists(VectorLite::CLUSTER_VERSIONS_TABLE);

    runGeneratedMigration($migration, 'up');
    runGeneratedMigration($migration, 'up');
    expect(Schema::getColumnListing(VectorLite::CLUSTER_VERSIONS_TABLE))->toBe(['cluster_table', 'version']);

    runGeneratedMigration($migration, 'down');
    expect(Schema::hasTable(VectorLite::CLUSTER_VERSIONS_TABLE))->toBeFalse();
});

it('generates migrations with the reduced vector columns when those are on', function () {
    Schema::create('memos', fn (Blueprint $blueprint) => $blueprint->id());
    $columns = VectorLiteMakeCommand::migration('memos', 'vector', null, true);
    $clusters = VectorLiteClusterCommand::migration('memos', 'memo_clusters', null, 'vector', true);

    runGeneratedMigration($columns, 'up');
    runGeneratedMigration($clusters, 'up');
    expect(Schema::hasColumns('memos', ['vector_small', 'vector_small_norm', 'vector_small_hash']))->toBeTrue();
    expect(Schema::hasColumns('memo_clusters', ['vector_small', 'memo_count']))->toBeTrue();

    config()->set('vector-lite.use_clustering_dimensions', false);
    runGeneratedMigration($clusters, 'down');
    runGeneratedMigration($columns, 'down');
    expect(Schema::getColumnListing('memos'))->toBe(['id']);
});

it('writes names into the generated PHP as string literals', function () {
    $code = VectorLiteMakeCommand::migration("it's", 'vector', "o'clock", true);

    expect($code)->toContain("Schema::connection('o\\'clock')->table('it\\'s'");
    expect(fn () => token_get_all($code, TOKEN_PARSE))->not->toThrow(ParseError::class);
});

it('generates migrations that keep the norms and the cluster match at full precision', function (string $driver) {
    useDriverConnection($driver);
    // Laravel 10 makes a float() a double(8, 2) on MySQL: two decimals.
    $drop = function () {
        Schema::dropIfExists('precise_notes');
        Schema::dropIfExists('precise_note_clusters');
    };
    $drop();
    Schema::create('precise_notes', fn (Blueprint $blueprint) => $blueprint->id());

    runGeneratedMigration(VectorLiteMakeCommand::migration('precise_notes', 'vector', null, true), 'up');
    runGeneratedMigration(VectorLiteClusterCommand::migration('precise_notes', 'precise_note_clusters', null, 'vector', true), 'up');

    $cluster = DB::table('precise_note_clusters')->insertGetId(['vector_norm' => 0.123456789, 'vector_small_norm' => 0.987654321]);
    DB::table('precise_notes')->insert([
        'vector_norm' => 0.123456789,
        'vector_small_norm' => 0.987654321,
        'precise_note_cluster_id' => $cluster,
        'precise_note_cluster_match' => 0.809505045,
    ]);

    $note = DB::table('precise_notes')->first();
    $clusterRow = DB::table('precise_note_clusters')->first();
    $drop();

    expect((float) $note->vector_norm)->toEqualWithDelta(0.123456789, 1e-9)
        ->and((float) $note->vector_small_norm)->toEqualWithDelta(0.987654321, 1e-9)
        ->and((float) $note->precise_note_cluster_match)->toEqualWithDelta(0.809505045, 1e-9)
        ->and((float) $clusterRow->vector_norm)->toEqualWithDelta(0.123456789, 1e-9)
        ->and((float) $clusterRow->vector_small_norm)->toEqualWithDelta(0.987654321, 1e-9);
})->with(['sqlite', 'mysql', 'pgsql']);
