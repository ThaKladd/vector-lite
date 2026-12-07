<?php

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use ThaKladd\VectorLite\QueryBuilders\VectorLiteQueryBuilder;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Document;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

function addSecondSqliteConnection(): void
{
    config()->set('database.connections.second', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
}

/**
 * COSIM of a vector with itself, in plain SQL - no vector query that could
 * have registered the function first.
 */
function similarityInSql(?string $connection = null, string $function = 'COSIM(?, ?)'): float
{
    $vector = VectorLite::normalizeToBinary([1.0, 2.0, 3.0])[0];

    return (float) DB::connection($connection)->selectOne("select {$function} as similarity", [$vector, $vector])->similarity;
}

/**
 * Laravel tells when a connection is made since 10.x; before that, only a
 * vector query or a clustered model brings the functions to a connection
 * other than the default one.
 */
function skipWithoutConnectionEvent(): void
{
    if (! class_exists(ConnectionEstablished::class)) {
        test()->markTestSkipped('This Laravel version has no ConnectionEstablished event.');
    }
}

it('has the SQL functions on the default connection', function () {
    expect(similarityInSql())->toEqualWithDelta(1.0, 0.00001);
    expect(similarityInSql(null, "COSIM_CACHE('a', ?, 'b', ?)"))->toEqualWithDelta(1.0, 0.00001);
});

it('has the SQL functions on every SQLite connection, not just the default one', function () {
    skipWithoutConnectionEvent();
    addSecondSqliteConnection();

    expect(similarityInSql('second'))->toEqualWithDelta(1.0, 0.00001);
    expect(similarityInSql('second', "COSIM_CACHE('a', ?, 'b', ?)"))->toEqualWithDelta(1.0, 0.00001);
});

it('still has the SQL functions after the connection reconnects', function () {
    DB::connection()->reconnect();
    expect(similarityInSql())->toEqualWithDelta(1.0, 0.00001);

    // Disconnected (as between two Octane requests): the next query connects again.
    DB::connection()->disconnect();
    expect(similarityInSql())->toEqualWithDelta(1.0, 0.00001);
});

it('has the SQL functions on a connection that was purged and made again', function () {
    skipWithoutConnectionEvent();

    DB::purge();

    expect(similarityInSql())->toEqualWithDelta(1.0, 0.00001);
});

it('brings the SQL functions to the connection a vector query runs on', function () {
    addSecondSqliteConnection();
    config()->set('database.default', 'second');
    $this->setUpDatabase();
    config()->set('database.default', 'sqlite');

    DB::connection('second')->table('vectors')->insert($this->createVectorRecord(36, true));

    $best = Vector::on('second')->findBestByVector($this->createVectorArray(36));

    expect($best)->not->toBeNull();
    expect($best->getConnectionName())->toBe('second');
});

it('clusters and searches a model on a second SQLite connection in that database', function () {
    addSecondSqliteConnection();
    config()->set('database.default', 'second');
    $this->setUpDatabase();
    config()->set('database.default', 'sqlite');

    $this->fakeEmbeddingApi();
    foreach (range(1, 30) as $i) {
        Vector::on('second')->create(['title' => "row {$i}"]);
    }

    expect(DB::connection('second')->table('vectors')->count())->toBe(30);
    expect(DB::table('vectors')->count())->toBe(0);
    expect(DB::table('vector_clusters')->count())->toBe(0);
    expectConsistentClusters(10, 'vectors', 'second');

    // 4: two clusters hold at least 2 rows each (a split leaves a quarter on either side).
    $results = Vector::on('second')->filterByClosestClusters(2)->searchBestByVector($this->createVectorArray(36), 4);
    expect($results)->toHaveCount(4);
    expect($results->first()->getConnectionName())->toBe('second');

    $model = Vector::on('second')->firstOrFail();
    expect($model->getBestVectorMatches(3))->toHaveCount(3);
    expect($model->findBestVectorMatch())->not->toBeNull();
    expect($model->getBestClusters(2))->toHaveCount(2);
    expect($model->cluster->getConnectionName())->toBe('second');
    expect(VectorLite::clustering($model)->clusterCount())->toBe(DB::connection('second')->table('vector_clusters')->count());

    $model->delete();
    expectConsistentClusters(10, 'vectors', 'second');
});

it('judges a model by its own connection, not by the default one', function () {
    $this->fakeEmbeddingApi();
    foreach (range(1, 20) as $i) {
        Vector::create(['title' => "row {$i}"]);
    }

    // From here on the default connection is MySQL; the rows are in SQLite.
    useMySqlConnection();
    expect(VectorLiteConfig::getInstance()->isSqlLite)->toBeFalse();

    $model = Vector::on('sqlite')->firstOrFail();
    expect(VectorLite::usesSqlite($model))->toBeTrue();
    expect($model->vectorQuery())->toBeInstanceOf(VectorLiteQueryBuilder::class);

    DB::connection('sqlite')->enableQueryLog();
    $matches = $model->getBestVectorMatches(3);
    $queries = collect(DB::connection('sqlite')->getQueryLog())->pluck('query')->implode("\n");

    // Similarity was computed in SQL, in the database the model lives in.
    expect($matches)->toHaveCount(3);
    expect($queries)->toContain('COSIM');
});

it('opens no database connection when the application boots', function () {
    $application = $this->createApplication();

    try {
        expect($application['db']->getConnections())->toBe([]);
    } finally {
        // Hand everything global back to the application of this test.
        $application->flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        Container::setInstance($this->app);
        Model::setConnectionResolver($this->app['db']);
        Model::setEventDispatcher($this->app['events']);
    }
});

it('has the SQL functions on a PDO that is used directly, before any query of Laravel', function () {
    skipWithoutConnectionEvent();
    addSecondSqliteConnection();

    $vector = VectorLite::normalizeToBinary([1.0, 2.0, 3.0])[0];
    $statement = DB::connection('second')->getPdo()->prepare('select COSIM(?, ?)');
    $statement->execute([$vector, $vector]);

    expect((float) $statement->fetchColumn())->toEqualWithDelta(1.0, 0.0001);
});

it('stores every vector exactly as it was packed, and reads it back', function (string $driver) {
    if ($driver === 'sqlite in UTF-16') {
        // SQLite keeps text in the database's encoding: packed bytes stored
        // as text would be converted.
        config()->set('database.connections.utf16', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        config()->set('database.default', 'utf16');
        DB::connection('utf16')->statement("pragma encoding = 'UTF-16le'");
        expect(DB::connection('utf16')->selectOne('pragma encoding')->encoding)->toBe('UTF-16le');
        $this->setUpDatabase();
    } elseif ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    // Packed, these start with a zero byte, are no UTF-8 text, and have a
    // backslash in them: none of it may change on the way in or out (on
    // Postgres a bytea value bound as text did).
    $packed = [];
    foreach (['unit' => [1, 0], 'not text' => [0.9, 0.1], 'backslash' => [1, 0.008]] as $title => $start) {
        // Quietly: the model would embed its title otherwise.
        $model = new Vector(['title' => $title]);
        $model->vector = array_pad($start, 36, 0.0);
        $model->saveQuietly();
        $packed[$title] = $model->getAttributes()['vector'];
    }
    expect(implode('', $packed))->toStartWith("\0")->toContain('\\');
    expect(mb_check_encoding(implode('', $packed), 'UTF-8'))->toBeFalse();

    foreach (Vector::query()->get() as $model) {
        expect($model->getAttributes()['vector'])->toBe($packed[$model->title]);
    }

    $best = Vector::query()->where('title', 'unit')->firstOrFail()->getBestVectorMatches(2);
    expect($best->pluck('title')->all())->toBe(['backslash', 'not text']);

    // The AsVector cast, on a column of another name.
    $document = Document::create(['title' => 'document', 'embedding' => array_pad([0.9, 0.1], 6, 0.0)]);
    $loaded = Document::query()->findOrFail($document->id);
    expect($loaded->getAttributes()['embedding'])->toBe($document->getAttributes()['embedding']);
    expect($loaded->embedding)->toEqualWithDelta(array_pad([0.9, 0.1], 6, 0.0), 1e-6);
})->with(['sqlite', 'sqlite in UTF-16', 'mysql', 'pgsql']);

it('stores the vector of a model inserted with saveOrIgnore() as it was packed', function (string $driver) {
    if (! method_exists(Model::class, 'saveOrIgnore')) {
        $this->markTestSkipped('saveOrIgnore() came with Laravel 13.');
    }
    if ($driver === 'sqlite in UTF-16') {
        config()->set('database.connections.utf16', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        config()->set('database.default', 'utf16');
        DB::connection('utf16')->statement("pragma encoding = 'UTF-16le'");
        $this->setUpDatabase();
    } elseif ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    // Starts with a zero byte, is no UTF-8 text, and has a backslash in it.
    $document = new Document(['title' => 'document', 'embedding' => array_pad([1, 0.008], 6, 0.0)]);
    expect($document->saveOrIgnore())->toBeTrue();

    $loaded = Document::query()->findOrFail($document->id);
    expect($loaded->getAttributes()['embedding'])->toBe($document->getAttributes()['embedding']);
    if ($driver !== 'pgsql') {
        expect(DB::table('documents')->where('id', $document->id)->selectRaw('typeof(embedding) as vl_type')->value('vl_type'))->toBe('blob');
    }
})->with(['sqlite', 'sqlite in UTF-16', 'pgsql']);
