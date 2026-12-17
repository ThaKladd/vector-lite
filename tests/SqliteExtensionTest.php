<?php

use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;
use ThaKladd\VectorLite\Support\SqliteFunctions;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

// On, whatever VECTOR_LITE_SQLITE_EXTENSION says: what these tests are about.
beforeEach(function () {
    $this->fakeEmbeddingApi();
    useSqliteExtension(true);
    $this->setUpDatabase();
});

/**
 * A Pdo\Sqlite of its own, with the COSIM of the library and none of PHP.
 */
function pdoWithLibraryOnly(): PDO
{
    if (! method_exists('Pdo\Sqlite', 'loadExtension')) {
        test()->markTestSkipped('This PHP can not load SQLite extensions through PDO (PHP 8.4 can).');
    }

    $path = VectorLiteFfi::libraryPath();
    if ($path === null) {
        test()->markTestSkipped('No library is shipped for this platform.');
    }

    $pdo = new Sqlite('sqlite::memory:');
    $pdo->loadExtension($path);

    return $pdo;
}

/**
 * The library loads on the connections of the tests (PHP 8.4 or later, Laravel 11 or later).
 */
function skipUnlessConnectionLoadsLibrary(): void
{
    if (! method_exists(DB::connection()->getPdo(), 'loadExtension') || VectorLiteFfi::libraryPath() === null) {
        test()->markTestSkipped('The PDO of this connection can not load SQLite extensions.');
    }
}

function cosimInSql(PDO $pdo, ?string $a, ?string $b, string $sql = 'select COSIM(?, ?)'): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->bindValue(1, $a, $a === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
    $statement->bindValue(2, $b, $b === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
    $statement->execute();

    return $statement->fetchColumn();
}

/**
 * @return list<int> the arities COSIM is registered with on the connection
 */
function cosimArities(): array
{
    return DB::table(DB::raw('pragma_function_list'))->where('name', 'cosim')->orderBy('narg')->pluck('narg')->map(fn ($narg) => (int) $narg)->all();
}

it('gives every pair of vectors the similarity PHP gives them', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    $pdo = pdoWithLibraryOnly();
    mt_srand(5);

    foreach ([1, 2, 3, 4, 5, 15, 16, 17, 31, 36, 37, 64, 65, 768] as $dimension) {
        $a = VectorLite::normalizeToBinary($this->createVectorArray($dimension))[0];
        $b = VectorLite::normalizeToBinary($this->createVectorArray($dimension))[0];

        foreach ([[$a, $b], [$a, $a], [$b, $a]] as [$x, $y]) {
            $inC = cosimInSql($pdo, $x, $y);
            $inPhp = VectorLite::cosineSimilarityBinary($x, $y);
            // Through FFI PHP calls the same C; on its own it adds in doubles.
            $ffi ? expect($inC)->toBe($inPhp) : expect($inC)->toEqualWithDelta($inPhp, 1e-6);
        }

        // Text, as older versions stored vectors, is read as its bytes too.
        expect(cosimInSql($pdo, $a, $b, 'select COSIM(cast(? as text), ?)'))->toBe(cosimInSql($pdo, $a, $b));
    }
    mt_srand();

    // What can't be compared, and scores a hair past 1 or -1.
    $one = pack('f*', 0.6, 0.8);
    $cases = [
        'missing' => [$one, null],
        'empty' => ['', ''],
        'another length' => [$one, pack('f*', 1.0)],
        'no whole floats' => ['abc', 'abc'],
        'five bytes each' => ['abcde', 'abcde'],
        'above 1' => [pack('f*', 1.0000001), pack('f*', 1.0000001)],
        'below -1' => [pack('f*', 1.0000001), pack('f*', -1.0000001)],
    ];
    foreach ($cases as $case => [$x, $y]) {
        expect(cosimInSql($pdo, $x, $y))->toBe(VectorLite::cosineSimilarityBinary($x, $y), $case);
    }
    expect(cosimInSql($pdo, $cases['above 1'][0], $cases['above 1'][1]))->toBe(1.0)
        ->and(cosimInSql($pdo, $cases['below -1'][0], $cases['below -1'][1]))->toBe(-1.0);
})->with(['with FFI' => true, 'without FFI' => false]);

it('reads a vector wherever in the row it is stored', function () {
    $pdo = pdoWithLibraryOnly();
    $pdo->exec('create table rows_of_vectors (pad text, vector blob)');
    mt_srand(9);
    $query = VectorLite::normalizeToBinary($this->createVectorArray(37))[0];
    $insert = $pdo->prepare('insert into rows_of_vectors (pad, vector) values (?, ?)');
    $vectors = [];
    foreach (range(0, 7) as $pad) {
        // A text of 0 to 7 bytes in front moves the vector by as many bytes.
        $vectors[$pad] = VectorLite::normalizeToBinary($this->createVectorArray(37))[0];
        $insert->bindValue(1, str_repeat('x', $pad));
        $insert->bindValue(2, $vectors[$pad], PDO::PARAM_LOB);
        $insert->execute();
    }
    mt_srand();

    $statement = $pdo->prepare('select length(pad) as pad, COSIM(vector, ?) as similarity from rows_of_vectors');
    $statement->bindValue(1, $query, PDO::PARAM_LOB);
    $statement->execute();
    foreach ($statement->fetchAll(PDO::FETCH_OBJ) as $row) {
        expect($row->similarity)->toEqualWithDelta(VectorLite::cosineSimilarityBinary($vectors[$row->pad], $query), 1e-6);
    }
});

it('searches with the COSIM of the library where the connection can load it', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    skipUnlessConnectionLoadsLibrary();
    $this->fillVectorClusterTable(30, 36);

    expect(SqliteFunctions::computesInC(DB::connection()))->toBeTrue()
        // PHP's for any number of arguments, the library's for two.
        ->and(cosimArities())->toBe([-1, 2]);

    $vector = Vector::query()->first()->vector;
    $found = Vector::searchBestByVector($vector, 5);
    $inPhp = Vector::all()->searchBestByVector($vector, 5);
    expect($found->modelKeys())->toBe($inPhp->modelKeys());
    foreach ($found as $index => $model) {
        expect($model->similarity)->toEqualWithDelta($inPhp[$index]->similarity, 1e-6);
    }
})->with(['with FFI' => true, 'without FFI' => false]);

it('leaves the similarity cache out of a search when COSIM is in C', function () {
    skipUnlessConnectionLoadsLibrary();
    disableVectorLiteFfi();
    config()->set('vector-lite.use_cached_cosim', true);
    $vector = $this->createVectorArray(36);

    expect(Vector::query()->bestByVector($vector, 3)->toSql())->toContain('COSIM(')->not->toContain('COSIM_CACHE');

    useSqliteExtension(false);
    $this->setUpDatabase();
    expect(Vector::query()->bestByVector($vector, 3)->toSql())->toContain('COSIM_CACHE(');
});

it('keeps COSIM in PHP when the library is off or does not load, and says why', function (string $case) {
    $notALibrary = tempnam(sys_get_temp_dir(), 'vector-lite-not-a-library');
    file_put_contents($notALibrary, 'not a library');
    try {
        if ($case === 'turned off') {
            useSqliteExtension(false);
        } else {
            config()->set('vector-lite.ffi.library_path', $case === 'not a library' ? $notALibrary : $notALibrary.'-missing');
            useSqliteExtension(true);
        }
        $this->setUpDatabase();
        $this->fillVectorClusterTable(20, 36);

        expect(SqliteFunctions::computesInC(DB::connection()))->toBeFalse()
            ->and(cosimArities())->toBe([-1])
            ->and(Vector::searchBestByVector($this->createVectorArray(36), 3))->toHaveCount(3);

        // Before PHP 8.4, or with Laravel 10's new PDO, no library is tried:
        // the PDO itself is the reason then.
        $loads = method_exists(DB::connection()->getPdo(), 'loadExtension');
        $reason = SqliteFunctions::status(DB::connection())['reason'];
        expect($reason)->toContain(match (true) {
            $case === 'turned off' => '"vector-lite.sqlite_extension" is off',
            ! $loads => 'can not load SQLite extensions',
            $case === 'not a library' => 'does not load as an SQLite extension',
            default => 'does not exist',
        });

        if ($case === 'not a library') {
            // Tried once: a library there now is not tried on the next connection.
            $library = VectorLiteFfi::defaultLibraryPath();
            if ($library !== null && method_exists(DB::connection()->getPdo(), 'loadExtension')) {
                copy($library, $notALibrary);
                DB::purge();
                $this->setUpDatabase();
                expect(SqliteFunctions::computesInC(DB::connection()))->toBeFalse();
            }
        }
    } finally {
        @unlink($notALibrary);
    }
})->with(['turned off', 'not a library', 'missing']);

it('tells with vector-lite:status where COSIM runs in SQLite searches', function () {
    skipUnlessConnectionLoadsLibrary();

    $this->artisan('vector-lite:status')
        ->expectsOutputToContain('COSIM in SQLite searches: C, the library loaded as an SQLite extension')
        ->doesntExpectOutputToContain('SQLite calls PHP for COSIM')
        ->assertSuccessful()
        ->run();

    config()->set('vector-lite.ffi.library_path', __FILE__);
    useSqliteExtension(true);
    $this->setUpDatabase();

    $this->artisan('vector-lite:status')
        ->expectsOutputToContain('COSIM in SQLite searches: PHP - the library ['.__FILE__.'] does not load as an SQLite extension')
        ->expectsOutputToContain('SQLite calls PHP for COSIM on every row a search compares')
        ->assertSuccessful();
});

it('uses native COSIM to choose comparable, nonempty clusters without FFI', function () {
    skipUnlessConnectionLoadsLibrary();
    disableVectorLiteFfi();
    $query = pack('f*', 1, 0);
    $side = pack('f*', 0, 1);
    $opposite = pack('f*', -1, 0);
    $short = pack('f*', 1);
    foreach ([
        [$query, null, 0],
        [$query, $short, 1],
        [$side, $query, 2],
        [$query, null, 1],
        [$query, $side, 1],
        [$opposite, null, 1],
    ] as [$full, $reduced, $count]) {
        DB::table('vector_clusters')->insert([
            'vector' => $full, 'vector_small' => $reduced, 'vector_count' => $count,
        ]);
    }

    $clustering = VectorLite::clustering(new Vector);
    $queries = [];
    DB::listen(function ($event) use (&$queries) {
        if (str_contains($event->sql, 'from "vector_clusters"')) {
            $queries[] = $event->sql;
        }
    });

    // Five comparable clusters, one empty. The square root rounds up to
    // three, with a tie resolved by key, even when using the full fallback.
    expect($clustering->closestClusterIds($query))->toBe([3, 4, 5]);
    expect($queries)->toHaveCount(1);
    expect($queries[0])->toContain('COSIM(');
    expect($clustering->closestClusterIds($query, 1))->toBe([3]);
    expect($queries[1])->toContain('limit 1');
    expect($clustering->closestClusterIds($query, null, 4))->toBe([3, 4, 5, 6]);
    config()->set('vector-lite.clusters_to_search', 1);
    expect($clustering->closestClusterIds($query, null, 2))->toBe([3, 4]);
    expect($queries[3])->toContain('limit 2');
    expect($clustering->closestClusterIds($query, 1, 2))->toBe([3]);
    expect($clustering->closestClusterIds($query.'x'))->toBe([]);
    expect($clustering->closestClusterIds(pack('f*', 1, 2, 3)))->toBe([]);
});
