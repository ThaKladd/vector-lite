<?php

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ThaKladd\VectorLite\Models\VectorModel;
use ThaKladd\VectorLite\Support\ClusterIndex;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Code;
use ThaKladd\VectorLite\Tests\Models\CodeCluster;
use ThaKladd\VectorLite\Tests\Models\Document;
use ThaKladd\VectorLite\Tests\Models\Memo;
use ThaKladd\VectorLite\Tests\Models\MemoCluster;
use ThaKladd\VectorLite\Tests\Models\Note;
use ThaKladd\VectorLite\Tests\Models\NoteCluster;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\Tests\Models\VectorCluster;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

// Saving a Vector embeds its text: every row gets a random vector from the faked endpoint.
beforeEach(fn () => $this->fakeEmbeddingApi());

dataset('drivers', ['sqlite', 'mysql', 'pgsql']);

/**
 * Makes a model name another cluster than the one its row is in - as a
 * model does that was loaded before a split moved its row.
 */
function pretendToBeIn(VectorModel $model, string $foreignKey, int|string $clusterId): void
{
    $model->setAttribute($foreignKey, $clusterId);
    $model->syncOriginalAttribute($foreignKey);
}

/**
 * Every cluster's count against the rows in it - also for clusters that
 * have no rows, which expectConsistentClusters() does not allow.
 */
function expectCountsOfRows(string $table): void
{
    $clusterTable = Str::singular($table).'_clusters';
    $foreignKey = Str::singular($clusterTable).'_id';
    $members = DB::table($table)->whereNotNull($foreignKey)->groupBy($foreignKey)
        ->selectRaw("{$foreignKey} as cluster, count(*) as members")->pluck('members', 'cluster');

    foreach (DB::table($clusterTable)->pluck(Str::singular($table).'_count', 'id') as $id => $count) {
        expect((int) $count)->toBe((int) ($members[$id] ?? 0));
    }
}

/**
 * Rows straight into "vectors", past the model: no cluster, and no reduced
 * ("vector_small") vector either.
 */
function insertUnclusteredVectors(object $test, int $amount, int $dimensions): void
{
    foreach (range(1, $amount) as $ignored) {
        $record = (fn () => $this->createVectorRecord($dimensions, true))->call($test);
        DB::table('vectors')->insert($record);
    }
}

it('keeps every cluster within clusters_size, with counts that match the rows', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    $this->fillVectorClusterTable(150, 36);

    expectConsistentClusters(10);
    expect(VectorCluster::count())->toBeGreaterThan(14);
})->with('drivers');

it('puts a new row in the cluster whose centroid is closest to it', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    $this->fillVectorClusterTable(100, 36);

    // Read on the next save, without a reset: no cluster is cut from here on.
    config()->set('vector-lite.clusters_size', 1000);
    $clusters = VectorCluster::count();

    $row = Vector::create(['title' => 'the new row', 'other_id' => 1])->refresh();

    $best = null;
    foreach (DB::table('vector_clusters')->get(['id', 'vector_small']) as $cluster) {
        $similarity = VectorLite::cosineSimilarityBinary(VectorLite::bytes($cluster->vector_small), $row->getAttributes()['vector_small']);
        if ($best === null || $similarity > $best[1]) {
            $best = [$cluster->id, $similarity];
        }
    }

    expect(VectorCluster::count())->toBe($clusters);
    expect((int) $row->vector_cluster_id)->toBe((int) $best[0]);
    expect((float) $row->vector_cluster_match)->toEqualWithDelta($best[1], 0.0001);
    expectConsistentClusters(1000);
})->with('drivers');

it('cuts a cluster in two once it holds more rows than clusters_size', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    config()->set('vector-lite.clusters_size', 1000);
    $this->fillVectorClusterTable(12, 36);

    expect(VectorCluster::count())->toBe(1);
    expect((int) VectorCluster::query()->value('vector_count'))->toBe(12);

    config()->set('vector-lite.clusters_size', 10);
    $row = Vector::create(['title' => 'one too many', 'other_id' => 1]);

    $counts = DB::table('vector_clusters')->pluck('vector_count')->map(fn ($count) => (int) $count)->sort()->values()->all();
    expect($counts)->toHaveCount(2);
    expect(array_sum($counts))->toBe(13);
    // Never a sliver: each half gets at least a quarter.
    expect($counts[0])->toBeGreaterThanOrEqual(3);
    expectConsistentClusters(10);

    // The model that was just saved knows where it ended up.
    expect((int) $row->vector_cluster_id)->toBe((int) DB::table('vectors')->where('id', $row->id)->value('vector_cluster_id'));
    expect($row->isDirty())->toBeFalse();

    foreach (DB::table('vector_clusters')->get() as $cluster) {
        // Postgres hands a bytea column over as a stream.
        $small = VectorLite::bytes($cluster->vector_small);
        // The centroid, in the dimensions rows are clustered by...
        expect(strlen($small))->toBe(6 * 4);
        expect(VectorLite::cosineSimilarityBinary($small, $small))->toEqualWithDelta(1.0, 0.0001);
        // ...and the full vector of one of its own members.
        expect(strlen(VectorLite::bytes($cluster->vector)))->toBe(36 * 4);
        expect(DB::table('vectors')->where('vector_cluster_id', $cluster->id)->where('vector_hash', $cluster->vector_hash)->exists())->toBeTrue();
    }
})->with('drivers');

it('scores every member of a cut cluster against its new centroid', function () {
    config()->set('vector-lite.clusters_size', 1000);
    $this->fillVectorClusterTable(12, 36);
    config()->set('vector-lite.clusters_size', 10);
    Vector::create(['title' => 'one too many', 'other_id' => 1]);

    $centroids = DB::table('vector_clusters')->pluck('vector_small', 'id');
    foreach (DB::table('vectors')->get(['vector_small', 'vector_cluster_id', 'vector_cluster_match']) as $row) {
        $similarity = VectorLite::cosineSimilarityBinary($centroids[$row->vector_cluster_id], $row->vector_small);
        expect((float) $row->vector_cluster_match)->toEqualWithDelta($similarity, 0.0001);
    }
});

it('takes a deleted row out of its cluster and removes a cluster that is left empty', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    $this->fillVectorClusterTable(40, 36);
    $cluster = VectorCluster::query()->orderBy('vector_count')->firstOrFail();
    $members = Vector::query()->where('vector_cluster_id', $cluster->id)->get();

    $members->first()->delete();
    expectConsistentClusters(10);

    $members->skip(1)->each->delete();

    expect(VectorCluster::find($cluster->id))->toBeNull();
    expect((int) VectorCluster::sum('vector_count'))->toBe(40 - $members->count());
    expectConsistentClusters(10);

    // The clusters that are left are the ones a search picks from.
    expect(VectorLite::clustering(new Vector)->clusterCount())->toBe(VectorCluster::count());
})->with('drivers');

it('keeps a soft-deleted row in its cluster, and takes it out when it is deleted for good', function () {
    createNoteTables();

    $notes = collect(range(1, 12))->map(fn (int $i) => Note::create(['title' => "note {$i}", 'vector' => $this->createVectorArray(36)]));
    expectConsistentClusters(10, 'notes');

    $note = $notes->first()->refresh();
    $clusterId = $note->note_cluster_id;
    $members = (int) NoteCluster::findOrFail($clusterId)->note_count;

    $note->delete();
    expect($note->trashed())->toBeTrue();
    expect((int) NoteCluster::findOrFail($clusterId)->note_count)->toBe($members);
    expect(Note::withTrashed()->findOrFail($note->id)->note_cluster_id)->toBe($clusterId);
    expectConsistentClusters(10, 'notes');

    $note->restore();
    expect((int) NoteCluster::findOrFail($clusterId)->note_count)->toBe($members);
    expectConsistentClusters(10, 'notes');

    $note->forceDelete();
    expect((int) NoteCluster::sum('note_count'))->toBe(11);
    expectConsistentClusters(10, 'notes');
});

it('clusters a model whose vectors are set by hand, and moves a row when its vector changes', function () {
    createNoteTables();
    config()->set('vector-lite.clusters_size', 4);

    foreach (range(1, 30) as $i) {
        Note::create(['title' => "note {$i}", 'vector' => $this->createVectorArray(36)]);
    }
    expectConsistentClusters(4, 'notes');

    // Give a row the vector of a row in another cluster: it belongs there now.
    $note = Note::query()->firstOrFail();
    $other = Note::query()->where('note_cluster_id', '!=', $note->note_cluster_id)->firstOrFail();
    $note->vector = VectorLite::denormalizeFromBinary($other->getAttributes()['vector'], 1.0);
    $note->save();

    expect($note->note_cluster_id)->not->toBeNull();
    expect((int) $note->note_cluster_id)->toBe((int) DB::table('notes')->where('id', $note->id)->value('note_cluster_id'));
    expectConsistentClusters(4, 'notes');

    // Saving something else leaves the clusters alone.
    $before = DB::table('notes')->pluck('note_cluster_id', 'id')->all();
    $note->update(['title' => 'renamed']);
    expect(DB::table('notes')->pluck('note_cluster_id', 'id')->all())->toBe($before);
});

it('clusters a model whose cluster model makes its own keys', function (string $driver) {
    useDriverConnection($driver);
    createMemoTables();

    foreach (range(1, 45) as $ignored) {
        Memo::create(['vector' => $this->createVectorArray(36)]);
    }

    expectConsistentClusters(10, 'memos');
    expect(MemoCluster::count())->toBeGreaterThan(3);
    expect(MemoCluster::query()->firstOrFail()->id)->toBeString()->toHaveLength(36);
    expect(MemoCluster::query()->whereNull('created_at')->count())->toBe(0);

    // Searching, deleting and rebuilding work with such keys as well - in
    // SQL on SQLite, in PHP elsewhere.
    $results = $driver === 'sqlite'
        ? Memo::query()->filterByClosestClusters(2)->searchBestByVector($this->createVectorArray(36), 3)
        : Memo::query()->firstOrFail()->getBestVectorMatches(3);
    expect($results)->toHaveCount(3);
    expect($results->first()->cluster)->toBeInstanceOf(MemoCluster::class);

    Memo::query()->firstOrFail()->delete();
    expectConsistentClusters(10, 'memos');

    expect(VectorLite::clustering(new Memo)->rebuildClusters())->toBe(44);
    expectConsistentClusters(10, 'memos');
})->with('drivers');

it('rebuilds every cluster from all rows at once with rebuildClusters()', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    $this->fillVectorClusterTable(200, 36);
    $old = VectorCluster::pluck('id')->all();

    $advanced = 0;
    $clustered = VectorLite::clustering(new Vector)->rebuildClusters(function () use (&$advanced) {
        $advanced++;
    }, 60);

    expect($clustered)->toBe(200);
    expect($advanced)->toBe(200);
    expect(VectorCluster::query()->whereIn('id', $old)->count())->toBe(0);
    expectConsistentClusters(10);

    // About seven rows a cluster: room to grow before the first one is cut.
    expect(VectorCluster::count())->toBeGreaterThan(19)->toBeLessThan(60);

    foreach (DB::table('vector_clusters')->get() as $cluster) {
        expect(strlen(VectorLite::bytes($cluster->vector_small)))->toBe(6 * 4);
        expect(strlen(VectorLite::bytes($cluster->vector)))->toBe(36 * 4);
    }

    // A search works on the new clusters right away.
    $query = $this->createVectorArray(36);
    $closest = VectorLite::clustering(new Vector)->closestClusterIds(
        VectorLite::toClusteringBinary(VectorLite::normalizeToBinary($query)[0]),
        3
    );
    expect(VectorCluster::query()->whereIn('id', $closest)->count())->toBe(3);

    if ($driver === 'sqlite') {
        // Foreign keys are enforced again, and none was left dangling.
        expect((int) DB::selectOne('pragma foreign_keys')->foreign_keys)->toBe(1);
        expect(DB::select('pragma foreign_key_check'))->toBe([]);
    }
})->with('drivers');

it('gives every row its closest centroid when the clusters are rebuilt', function (bool $ffi) {
    useVectorLiteFfi($ffi);

    $this->fillVectorClusterTable(120, 36);
    config()->set('vector-lite.clusters_size', 1000);
    VectorLite::clustering(new Vector)->rebuildClusters();

    $centroids = DB::table('vector_clusters')->pluck('vector_small', 'id');
    $misplaced = 0;
    foreach (DB::table('vectors')->get(['vector_small', 'vector_cluster_id', 'vector_cluster_match']) as $row) {
        $best = null;
        $bestSimilarity = -INF;
        foreach ($centroids as $id => $centroid) {
            $similarity = VectorLite::cosineSimilarityBinary($centroid, $row->vector_small);
            if ($similarity > $bestSimilarity) {
                $bestSimilarity = $similarity;
                $best = $id;
            }
        }

        expect((float) $row->vector_cluster_match)->toEqualWithDelta(
            VectorLite::cosineSimilarityBinary($centroids[$row->vector_cluster_id], $row->vector_small),
            0.0001
        );
        if ((int) $best !== (int) $row->vector_cluster_id) {
            $misplaced++;
        }
    }

    // In C every row is with its closest centroid. In PHP a row is compared
    // with the centroids near the one a tree of cuts leads it to.
    expect($misplaced)->toBeLessThanOrEqual($ffi ? 0 : 12);
})->with(['with FFI' => true, 'in PHP' => false]);

it('rebuilds clusters for rows that were inserted without the model, filling in their reduced vectors', function () {
    insertUnclusteredVectors($this, 90, 36);
    expect(DB::table('vectors')->whereNotNull('vector_small')->count())->toBe(0);
    expect(VectorCluster::count())->toBe(0);

    expect(VectorLite::clustering(new Vector)->rebuildClusters())->toBe(90);

    expect(DB::table('vectors')->whereNull('vector_small')->count())->toBe(0);
    expect(DB::table('vectors')->pluck('vector_small')->map(fn ($vector) => strlen($vector))->unique()->all())->toBe([6 * 4]);
    expectConsistentClusters(10);
});

it('reduces every vector again when clustering_dimensions changed since the rows were stored', function () {
    $this->fillVectorClusterTable(40, 36);

    config()->set('vector-lite.clustering_dimensions', 4);
    VectorLite::clustering(new Vector)->rebuildClusters();

    expect(DB::table('vectors')->pluck('vector_small')->map(fn ($vector) => strlen($vector))->unique()->all())->toBe([4 * 4]);
    expect(DB::table('vector_clusters')->pluck('vector_small')->map(fn ($vector) => strlen($vector))->unique()->all())->toBe([4 * 4]);
    expectConsistentClusters(10);
});

it('keeps vectors of another length in clusters of their own when rebuilding', function () {
    config()->set('vector-lite.use_clustering_dimensions', false);

    insertUnclusteredVectors($this, 40, 36);
    insertUnclusteredVectors($this, 6, 24);

    expect(VectorLite::clustering(new Vector)->rebuildClusters())->toBe(46);
    expectConsistentClusters(10);

    foreach (DB::table('vector_clusters')->get(['id', 'vector']) as $cluster) {
        $lengths = DB::table('vectors')
            ->where('vector_cluster_id', $cluster->id)
            ->pluck('vector')
            ->map(fn ($vector) => strlen($vector))
            ->unique()
            ->values()
            ->all();

        expect($lengths)->toBe([strlen($cluster->vector)]);
    }
});

it('leaves no clusters behind when the last rows are gone', function () {
    $this->fillVectorClusterTable(15, 36);
    DB::table('vectors')->update(['vector' => null, 'vector_small' => null]);

    expect(VectorLite::clustering(new Vector)->rebuildClusters())->toBe(0);

    expect(VectorCluster::count())->toBe(0);
    expect(DB::table('vectors')->whereNotNull('vector_cluster_id')->count())->toBe(0);
});

it('reports numbers about the clusters', function () {
    $this->fillVectorClusterTable(60, 36);

    $statistics = VectorLite::clustering(new Vector)->statistics();

    expect($statistics['table'])->toBe('vector_clusters');
    expect($statistics['foreign_key'])->toBe('vector_cluster_id');
    expect($statistics['rows'])->toBe(60);
    expect($statistics['unclustered'])->toBe(0);
    expect($statistics['clusters'])->toBe(VectorCluster::count());
    expect($statistics['largest'])->toBeLessThanOrEqual(10);
    expect($statistics['smallest'])->toBeGreaterThan(0);
    expect($statistics['average'])->toEqualWithDelta(60 / VectorCluster::count(), 0.0001);
    expect($statistics['limit'])->toBe(10);
    expect($statistics['searched'])->toBe((int) ceil(sqrt(VectorCluster::count())));
});

it('has no clusters for a cluster model, or for a model without a cluster table', function () {
    expect(VectorLite::clustering(new VectorCluster))->toBeNull();
    expect(VectorLite::clustering(new Document))->toBeNull();
    expect(VectorLite::clustering(new Vector))->toBeInstanceOf(VectorLite::class);

    // The Note model has a cluster class, but its tables were not created here.
    expect(VectorLite::clustering(new Note))->toBeNull();
    createNoteTables();
    expect(VectorLite::clustering(new Note))->toBeInstanceOf(VectorLite::class);
});

it('rebuilds the clusters with vector-lite:recluster', function () {
    $this->fillVectorClusterTable(60, 36);
    $old = VectorCluster::pluck('id')->all();

    $this->artisan('vector-lite:recluster', ['model' => Vector::class, '--chunk' => 25])
        ->expectsOutputToContain('Rebuilding the clusters in [vector_clusters] from 60 rows')
        ->expectsOutputToContain('Clustered 60 rows into')
        ->assertSuccessful();

    expect(VectorCluster::query()->whereIn('id', $old)->count())->toBe(0);
    expectConsistentClusters(10);
});

it('refuses to recluster what has no clusters', function () {
    $this->artisan('vector-lite:recluster', ['model' => Document::class])
        ->expectsOutputToContain('has no clusters')
        ->assertFailed();

    $this->artisan('vector-lite:recluster', ['model' => 'NoSuchModel'])
        ->expectsOutputToContain('is not a VectorModel class')
        ->assertFailed();
});

it('says how vector-lite runs and what would make it faster with vector-lite:status', function () {
    $this->fillVectorClusterTable(40, 36);
    $canReadIndexes = method_exists(DB::getSchemaBuilder(), 'getIndexes');

    $status = $this->artisan('vector-lite:status', ['model' => [Vector::class]])
        ->expectsOutputToContain('Similarity')
        ->expectsOutputToContain('40 rows with a vector');
    if ($canReadIndexes) {
        // The test table has the foreign key, but no index on it.
        $status->expectsOutputToContain('has no index');
    }
    // A pending command runs when it goes out of scope: run it now, before the index is added.
    $status->assertSuccessful()->run();

    if ($canReadIndexes) {
        Schema::table('vectors', fn (Blueprint $table) => $table->index('vector_cluster_id'));

        $this->artisan('vector-lite:status', ['model' => [Vector::class]])
            ->doesntExpectOutputToContain('has no index')
            ->assertSuccessful();
    }

    $this->artisan('vector-lite:status', ['model' => ['NoSuchModel']])
        ->expectsOutputToContain('is not a VectorModel class')
        ->assertFailed();
});

it('advises the table of cluster versions with vector-lite:status when it is missing', function () {
    $this->fillVectorClusterTable(20, 36);
    createClusterVersionsTable();
    VectorLite::reset();

    $this->artisan('vector-lite:status', ['model' => [Vector::class]])
        ->doesntExpectOutputToContain('counts the clusters')
        ->assertSuccessful()
        ->run();

    Schema::drop(VectorLite::CLUSTER_VERSIONS_TABLE);
    VectorLite::reset();

    $this->artisan('vector-lite:status', ['model' => [Vector::class]])
        ->expectsOutputToContain('Every search and save counts the clusters')
        ->expectsOutputToContain('vendor:publish --tag=vector-lite-migrations')
        ->assertSuccessful();
});

it('reports a model without clusters in vector-lite:status', function () {
    Document::create(['title' => 'doc', 'embedding' => $this->createVectorArray(6)]);

    $this->artisan('vector-lite:status', ['model' => [Document::class]])
        ->expectsOutputToContain('1 rows with a vector, no clusters')
        ->assertSuccessful();
});

it('goes by the row when a model was loaded before a split moved its row', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    createNoteTables();

    foreach (range(1, 60) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $loaded = Note::query()->orderBy('id')->get();

    // More rows: clusters fill up and are cut, and rows of the loaded models move.
    foreach (range(1, 90) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $now = DB::table('notes')->pluck('note_cluster_id', 'id');
    $outdated = $loaded->filter(fn (Note $note) => (int) $note->note_cluster_id !== (int) $now[$note->id]);
    expect($outdated->count())->toBeGreaterThan(0);

    // A new vector for every other one of them, the end for the rest.
    foreach ($loaded as $position => $note) {
        if ($position % 2 === 0) {
            $note->vector = $this->createVectorArray(36);
            $note->save();
            expect((int) $note->note_cluster_id)->toBe((int) DB::table('notes')->where('id', $note->id)->value('note_cluster_id'));
        } else {
            $note->forceDelete();
        }
    }

    expectConsistentClusters(10, 'notes');
})->with(['with FFI' => true, 'in PHP' => false]);

it('keeps the counts right for models that are out of date about their cluster', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }

    $this->fillVectorClusterTable(50, 36);
    $loaded = Vector::query()->orderBy('id')->get();
    $this->fillVectorClusterTable(70, 36);

    foreach ($loaded as $position => $vector) {
        if ($position % 2 === 0) {
            $vector->vector = $this->createVectorArray(36);
            $vector->save();
        } else {
            $vector->delete();
        }
    }
    expectConsistentClusters(10);

    // Placing a row again where it already is changes nothing - also not
    // when the database reports an update that changed nothing as no update.
    $vector = Vector::query()->firstOrFail();
    $clustering = VectorLite::clustering($vector);
    $clustering->processUpdated($vector);
    $clustering->processUpdated($vector);
    expectConsistentClusters(10);
})->with('drivers');

it('counts the cluster a row is really in when its model names another', function () {
    createNoteTables();
    foreach (range(1, 40) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // A model that believes it already is in the cluster closest to its new vector.
    $vector = $this->createVectorArray(36);
    $closest = VectorLite::clustering(new Note)->closestClusterIds(
        VectorLite::toClusteringBinary(VectorLite::normalizeToBinary($vector)[0]),
        1
    )[0];
    $note = Note::query()->where('note_cluster_id', '!=', $closest)->firstOrFail();
    pretendToBeIn($note, 'note_cluster_id', $closest);
    $note->vector = $vector;
    $note->save();

    expect($note->note_cluster_id)->not->toBeNull();
    expect((int) $note->note_cluster_id)->toBe((int) DB::table('notes')->where('id', $note->id)->value('note_cluster_id'));
    expectConsistentClusters(10, 'notes');

    // One that names the wrong cluster when it is deleted...
    $note = Note::query()->firstOrFail();
    pretendToBeIn($note, 'note_cluster_id', NoteCluster::query()->where('id', '!=', $note->note_cluster_id)->firstOrFail()->id);
    $note->forceDelete();
    expectConsistentClusters(10, 'notes');

    // ...and one that does when its vector is taken away.
    $note = Note::query()->firstOrFail();
    pretendToBeIn($note, 'note_cluster_id', NoteCluster::query()->where('id', '!=', $note->note_cluster_id)->firstOrFail()->id);
    $note->setRawAttributes(['vector' => null, 'vector_small' => null] + $note->getAttributes());
    $note->save();

    expect($note->note_cluster_id)->toBeNull();
    expect(DB::table('notes')->where('id', $note->id)->value('note_cluster_id'))->toBeNull();
    expectConsistentClusters(10, 'notes');
});

it('removes a cluster when its last row moves to another one, or loses its vector', function () {
    // Clustered by the vectors themselves: one of another length gets a cluster of its own.
    config()->set('vector-lite.use_clustering_dimensions', false);
    createNoteTables();

    $first = Note::create(['vector' => $this->createVectorArray(36)]);
    $second = Note::create(['vector' => $this->createVectorArray(20)]);
    expect(NoteCluster::count())->toBe(2);

    $first->vector = $this->createVectorArray(20);
    $first->save();

    expect(NoteCluster::count())->toBe(1);
    expect((int) $first->note_cluster_id)->toBe((int) $second->note_cluster_id);
    expectConsistentClusters(10, 'notes');

    // And a search for what the first one was no longer lands in a cluster without rows.
    expect(Note::query()->filterByClosestClusters(1)->searchBestByVector($this->createVectorArray(20), 2))->toHaveCount(2);

    foreach ([$first, $second] as $note) {
        $note->setRawAttributes(['vector' => null] + $note->getAttributes());
        $note->save();
    }

    expect(NoteCluster::count())->toBe(0);
    expect(DB::table('notes')->whereNotNull('note_cluster_id')->count())->toBe(0);
});

it('keeps the counts right when rows are saved and deleted while the clusters are rebuilt', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    createNoteTables();
    foreach (range(1, 80) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // What another process can do between two statements of a rebuild, done
    // from a query listener: right after a chunk of rows was read, before
    // their new clusters are written.
    $chunks = 0;
    $busy = false;
    // A save that fills an old cluster cuts it in two: a cluster the rebuild
    // didn't make, which keeps the rows it was meant to lose to the cluster
    // that goes away below - at most a cluster's worth each.
    $cutMeanwhile = 0;
    NoteCluster::created(function () use (&$busy, &$cutMeanwhile) {
        if ($busy) {
            $cutMeanwhile++;
        }
    });
    DB::listen(function ($query) use (&$chunks, &$busy) {
        if ($busy || ! isRebuildChunkRead($query->sql, 'notes')) {
            return;
        }

        $busy = true;
        $chunks++;

        if ($chunks === 1) {
            // Of the rows just read, one is deleted and one gets another vector...
            Note::query()->findOrFail(3)->forceDelete();
            $note = Note::query()->findOrFail(7);
            $note->vector = $this->createVectorArray(36);
            $note->save();
        } elseif ($chunks === 2) {
            // ...a row is added, and a new cluster that has no rows yet goes away...
            Note::create(['vector' => $this->createVectorArray(36)]);
            $empty = DB::table('note_clusters')->where('note_count', 0)->max('id');
            if ($empty !== null) {
                DB::table('note_clusters')->where('id', $empty)->delete();
            }
        } elseif ($chunks === 5) {
            // ...and later on another row is added and one that was moved already is deleted.
            Note::create(['vector' => $this->createVectorArray(36)]);
            Note::query()->findOrFail(12)->forceDelete();
        }

        $busy = false;
    });

    $clustered = VectorLite::clustering(new Note)->rebuildClusters(null, 10);

    expect($chunks)->toBeGreaterThan(5);
    expect(Note::count())->toBe(80);
    // The rebuild counts the rows it placed: never the deleted one, and not
    // the one whose save placed it unless that save put it in an old cluster.
    // The two added rows were placed by their own saves too, where they stay
    // if the cluster that went away was the one they belong in.
    expect($clustered)->toBeGreaterThanOrEqual(76 - 10 * $cutMeanwhile)->toBeLessThanOrEqual(81);
    expectConsistentClusters(10, 'notes');
    expect(DB::select('pragma foreign_key_check'))->toBe([]);
})->with(['with FFI' => true, 'in PHP' => false]);

it('rebuilds clusters whose keys are in no particular order', function (string $driver) {
    useDriverConnection($driver);
    createMemoTables();
    MemoCluster::$randomKeys = true;

    try {
        foreach (range(1, 60) as $ignored) {
            Memo::create(['vector' => $this->createVectorArray(36)]);
        }
        expectConsistentClusters(10, 'memos');
        $old = MemoCluster::query()->pluck('id')->all();

        // Every row is moved once, to a cluster that did not exist before.
        expect(VectorLite::clustering(new Memo)->rebuildClusters())->toBe(60);
        expectConsistentClusters(10, 'memos');
        expect(MemoCluster::query()->whereIn('id', $old)->count())->toBe(0);
        expect(MemoCluster::count())->toBeGreaterThan(5);
    } finally {
        MemoCluster::$randomKeys = false;
    }
})->with('drivers');

it('clusters a model whose keys are strings of digits', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    createCodeTables();

    // '0007' is not 7: such keys must not be written into a statement as numbers.
    foreach (range(1, 45) as $number) {
        Code::create(['id' => sprintf('%04d', $number), 'vector' => $this->createVectorArray(36)]);
    }

    expectConsistentClusters(10, 'codes');
    expect(CodeCluster::count())->toBeGreaterThan(3);

    expect(VectorLite::clustering(new Code)->rebuildClusters())->toBe(45);
    expectConsistentClusters(10, 'codes');
    expect(DB::table('codes')->pluck('id')->sort()->values()->all())
        ->toBe(array_map(fn (int $number) => sprintf('%04d', $number), range(1, 45)));

    Code::query()->findOrFail('0007')->delete();
    expectConsistentClusters(10, 'codes');
})->with(['with FFI' => true, 'in PHP' => false]);

it('places the rows of keys that are no numbers in batches, each in the cluster closest to it', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }
    config()->set('vector-lite.use_clustering_dimensions', false);
    createCodeTables();
    mt_srand(17);
    // '0042' and '42' are two rows.
    foreach (['0042', '42', ...array_map(fn (int $number) => "k{$number}", range(1, 70))] as $key) {
        Code::create(['id' => $key, 'vector' => $this->createVectorArray(36)]);
    }
    mt_srand();

    $updates = 0;
    DB::listen(function ($query) use (&$updates) {
        if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'code_cluster_match')) {
            $updates++;
        }
    });
    $clustering = VectorLite::clustering(new Code);
    expect($clustering->rebuildClusters())->toBe(72);
    expectConsistentClusters(10, 'codes');

    // Every row is in the cluster whose centroid is closest to it.
    $centroids = DB::table('code_clusters')->pluck('vector', 'id')->map(VectorLite::bytes(...));
    foreach (DB::table('codes')->get(['id', 'vector', 'code_cluster_id', 'code_cluster_match']) as $row) {
        $scores = $centroids->map(fn ($centroid) => VectorLite::cosineSimilarityBinary(VectorLite::bytes($row->vector), $centroid));
        expect((float) $row->code_cluster_match)->toEqualWithDelta($scores[$row->code_cluster_id], 0.0001);
    }

    // In batches where the database allows it: not a statement per row.
    $driver === 'pgsql'
        ? expect($updates)->toBeGreaterThanOrEqual(72)
        : expect($updates)->toBeLessThan(20);
})->with('drivers');

it('creates clusters through the cluster model, so that its events fire', function () {
    $created = 0;
    VectorCluster::created(function () use (&$created) {
        $created++;
    });

    // No cluster is deleted while rows are only added: every one there is was announced.
    $this->fillVectorClusterTable(40, 36);
    expect($created)->toBeGreaterThan(3);
    expect($created)->toBe(VectorCluster::count());

    // Nor is any of a rebuild made behind the model's back.
    $before = $created;
    VectorLite::clustering(new Vector)->rebuildClusters();
    expect(VectorCluster::count())->toBeGreaterThan(3);
    expect($created - $before)->toBeGreaterThanOrEqual(VectorCluster::count());
    expect(VectorCluster::query()->whereNull('created_at')->count())->toBe(0);
});

/**
 * Whether a query is a rebuild reading a chunk of rows to place in the new
 * clusters (with the chunk size these tests use, 10).
 */
function isRebuildChunkRead(string $sql, string $table): bool
{
    return str_contains($sql, "from \"{$table}\"")
        && str_contains($sql, 'vl_clustering_vector')
        && str_contains($sql, 'vl_version')
        && str_contains($sql, 'limit 10');
}

/**
 * The vector columns a model of $class gets for $vector, as its mutator
 * writes them - for rows written past the model.
 *
 * @return array<string, mixed>
 */
function vectorColumnsFor(string $class, array $vector): array
{
    $model = new $class;
    $model->vector = $vector;

    return $model->getAttributes();
}

it('deletes a clustered model in a transaction, and lowers no count for a row another copy deleted already', function () {
    createNoteTables();
    foreach (range(1, 25) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    $levels = [];
    Note::deleting(function () use (&$levels) {
        $levels[] = DB::transactionLevel();
    });

    $first = Note::query()->findOrFail(5);
    $second = Note::query()->findOrFail(5);
    $first->forceDelete();
    $second->forceDelete();

    // A soft delete only saves the row: no transaction for it.
    Note::query()->findOrFail(6)->delete();

    expect($levels)->toBe([1, 1, 0]);
    expect(Note::withTrashed()->count())->toBe(24);
    expectConsistentClusters(10, 'notes');
});

it('counts a new row once when a rebuild placed it before its created event', function (string $driver, int $rank) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }
    createNoteTables();
    foreach (range(1, 15) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // Right after the insert, before the created event: a rebuild puts the
    // row in a cluster - the closest one, or another. It can only come in
    // between an insert that was committed on its own. The rebuild is another
    // process, so it has a connection of its own (a query on this one would
    // also reset MySQL's LAST_INSERT_ID(), which Laravel 11.0 reads after it).
    $vector = $this->createVectorArray(36);
    $clusters = VectorLite::clustering(new Note)->closestClusterIds(VectorLite::clusteringBinaryOf(new Note(['vector' => $vector])), 2, 2);
    $default = DB::getDefaultConnection();
    config()->set('database.connections.rebuild', config("database.connections.{$default}"));
    $busy = false;
    $cameInBetween = false;
    DB::listen(function ($query) use (&$busy, &$cameInBetween, $clusters, $rank, $default) {
        if ($busy || $query->connectionName !== $default || ! preg_match('/^insert into [`"]notes[`"]/', $query->sql) || DB::transactionLevel() > 0) {
            return;
        }

        $busy = $cameInBetween = true;
        $rebuild = DB::connection('rebuild');
        $id = $rebuild->table('notes')->max('id');
        $rebuild->table('notes')->where('id', $id)->update(['note_cluster_id' => $clusters[$rank], 'note_cluster_match' => 0.5]);
        $rebuild->table('note_clusters')->where('id', $clusters[$rank])->increment('note_count');
        $busy = false;
    });

    $note = Note::create(['vector' => $vector]);

    // SQLite inserts the row in the transaction that places it: nothing comes in between.
    expect($cameInBetween)->toBe($driver !== 'sqlite');
    expect($note->note_cluster_id)->toEqual(DB::table('notes')->where('id', $note->id)->value('note_cluster_id'));
    expectConsistentClusters(10, 'notes');
})->with('drivers')->with(['the closest cluster' => 0, 'another cluster' => 1]);

it('leaves a row in no cluster when its vector was taken away while the clusters were rebuilt', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    createNoteTables();
    foreach (range(1, 40) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // Right after the first chunk was read: the vector of one of its rows is
    // removed past the model, so nothing moves the row out of its cluster.
    $chunks = 0;
    DB::listen(function ($query) use (&$chunks) {
        if (! isRebuildChunkRead($query->sql, 'notes')) {
            return;
        }
        if (++$chunks === 1) {
            $columns = array_fill_keys(array_keys(vectorColumnsFor(Note::class, $this->createVectorArray(36))), null);
            DB::table('notes')->where('id', 5)->update($columns);
        }
    });

    VectorLite::clustering(new Note)->rebuildClusters(null, 10);

    $row = DB::table('notes')->where('id', 5)->first();
    expect($row->vector)->toBeNull();
    expect($row->note_cluster_id)->toBeNull();
    expect($row->note_cluster_match)->toBeNull();
    expectConsistentClusters(10, 'notes');
})->with(['with FFI' => true, 'in PHP' => false]);

it('takes a row out of a cluster whose key is 0', function () {
    createNoteTables();
    $vector = $this->createVectorArray(36);
    DB::table('note_clusters')->insert(['id' => 0, 'note_count' => 0] + vectorColumnsFor(NoteCluster::class, $vector));

    $note = Note::create(['vector' => $vector]);
    expect(DB::table('notes')->where('id', $note->id)->value('note_cluster_id'))->toBe(0);
    expect(DB::table('note_clusters')->where('id', 0)->value('note_count'))->toBe(1);

    $note->forceDelete();

    expect(DB::table('note_clusters')->count())->toBe(0);
});

it('keeps foreign keys on, and a cluster that another column still points at, when rebuilding', function () {
    // An unindexed cluster column - the case in which a rebuild turns foreign
    // keys off for its deletes - and a second column pointing at the clusters.
    Schema::create('note_clusters', function (Blueprint $table) {
        $table->id();
        $table->vectorLiteCluster('vector');
        $table->integer('note_count')->default(0);
        $table->timestamps();
    });
    Schema::create('notes', function (Blueprint $table) {
        $table->id();
        $table->foreignId('note_cluster_id')->nullable()->constrained();
        $table->double('note_cluster_match')->nullable();
        $table->foreignId('pinned_cluster_id')->nullable()->constrained('note_clusters');
        $table->string('title')->nullable();
        $table->vectorLite('vector');
        $table->softDeletes();
        $table->timestamps();
    });
    foreach (range(1, 30) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $pinned = DB::table('notes')->where('id', 1)->value('note_cluster_id');
    DB::table('notes')->where('id', 1)->update(['pinned_cluster_id' => $pinned]);
    $warnings = vectorLiteWarnings();

    VectorLite::clustering(new Note)->rebuildClusters(null, 10);

    expect(DB::select('pragma foreign_key_check'))->toBe([]);

    // The old cluster could not be deleted: it is kept, without a vector or
    // rows, so no search or new row goes to it - and the rebuild said so.
    $kept = DB::table('note_clusters')->where('id', $pinned)->first();
    expect($kept)->not->toBeNull();
    expect($kept->vector)->toBeNull();
    expect($kept->note_count)->toBe(0);
    expect(DB::table('notes')->where('note_cluster_id', $pinned)->count())->toBe(0);
    expect($warnings)->toHaveCount(1);

    DB::table('notes')->update(['pinned_cluster_id' => null]);
    DB::table('note_clusters')->where('id', $pinned)->delete();
    expectConsistentClusters(10, 'notes');
});

it('cuts a cluster too large to read at once in parts, a chunk of rows at a time', function (bool $ffi) {
    useVectorLiteFfi($ffi);
    createNoteTables();
    // Identical rows. With this vector the two halves' centroids come out a
    // float rounding apart in C, which once sent every row to the same half.
    mt_srand(20);
    $vector = $this->createVectorArray(36);
    mt_srand();
    foreach (range(1, 120) as $ignored) {
        Note::create(['vector' => $vector]);
    }
    // 120 rows of 6 floats are 2,880 bytes: more than this.
    (new ReflectionProperty(VectorLite::class, 'splitMemory'))->setValue(null, 1000);

    $streamed = 0;
    DB::listen(function ($query) use (&$streamed) {
        if (str_contains($query->sql, 'from "notes"') && str_contains($query->sql, 'limit 2000')) {
            $streamed++;
        }
    });

    VectorLite::clustering(new Note)->rebuildClusters(null, 50);

    expect($streamed)->toBeGreaterThan(0);
    expect(Note::query()->whereNull('note_cluster_id')->count())->toBe(0);
    expectConsistentClusters(10, 'notes');
})->with(['with FFI' => true, 'in PHP' => false]);

it('explains which columns are missing when use_clustering_dimensions is turned on for tables made without it', function () {
    config()->set('vector-lite.use_clustering_dimensions', false);
    createNoteTables();
    foreach (range(1, 12) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    config()->set('vector-lite.use_clustering_dimensions', true);

    expect(fn () => VectorLite::clustering(new Note)->rebuildClusters())
        ->toThrow(RuntimeException::class, '"vector_small" columns');
    expectConsistentClusters(10, 'notes');
});

it('reduces the vectors again when any row, not only the first, has a reduced vector of another length', function () {
    $this->fillVectorClusterTable(40, 36);
    DB::table('vectors')->where('id', 7)->update(['vector_small' => pack('f*', 0.5, 0.5, 0.5)]);

    VectorLite::clustering(new Vector)->rebuildClusters();

    expect(DB::table('vectors')->pluck('vector_small')->map(fn ($vector) => strlen($vector))->unique()->all())->toBe([6 * 4]);
    expectConsistentClusters(10);
});

it('leaves reduced vectors that are up to date alone when rebuilding', function () {
    $this->fillVectorClusterTable(40, 36);

    $rewritten = 0;
    DB::listen(function ($query) use (&$rewritten) {
        if (str_starts_with($query->sql, 'update "vectors" set "vector_small"')) {
            $rewritten++;
        }
    });

    VectorLite::clustering(new Vector)->rebuildClusters();

    expect($rewritten)->toBe(0);
    expectConsistentClusters(10);
});

it('notices a cluster that lost its vector, though no cluster was added or removed', function () {
    createNoteTables();
    $near = $this->createVectorArray(36);
    $far = array_map(fn ($value) => -$value, $near);
    // A count of 1: a search passes over clusters with no rows.
    DB::table('note_clusters')->insert(['note_count' => 1] + vectorColumnsFor(NoteCluster::class, $near));
    DB::table('note_clusters')->insert(['note_count' => 1] + vectorColumnsFor(NoteCluster::class, $far));
    $clustering = VectorLite::clustering(new Note);
    $probe = VectorLite::clusteringBinaryOf((new Note)->fill(['vector' => $near]));

    expect($clustering->closestClusterIds($probe, 1))->toBe([1]);

    // Retired by a rebuild in another process.
    $columns = array_fill_keys(array_keys(vectorColumnsFor(NoteCluster::class, $near)), null);
    DB::table('note_clusters')->where('id', 1)->update($columns);
    countClusterVersionUp('note_clusters');

    expect($clustering->closestClusterIds($probe, 1))->toBe([2]);
});

it('places a row by the vector it has now when the event of an older save comes late', function () {
    createNoteTables();
    foreach (range(1, 40) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // Save A writes its vector; before its "saved" event runs, save B writes
    // another one and is placed. A's event must not move the row by A's vector.
    $newer = $this->createVectorArray(36);
    $older = Note::query()->findOrFail(5);
    $older->vector = array_map(fn ($value) => -$value, $newer);
    $older->saveQuietly();
    $current = Note::query()->findOrFail(5);
    $current->vector = $newer;
    $current->save();
    $placed = DB::table('notes')->where('id', 5)->first(['note_cluster_id', 'note_cluster_match']);

    VectorLite::clustering($older)->processUpdated($older);

    expect(DB::table('notes')->where('id', 5)->first(['note_cluster_id', 'note_cluster_match']))->toEqual($placed);
    expectConsistentClusters(10, 'notes');

    // The same when save A took the vector away.
    $columns = array_fill_keys(array_keys(vectorColumnsFor(Note::class, $newer)), null);
    $older = Note::query()->findOrFail(5);
    DB::table('notes')->where('id', 5)->update($columns);
    $older->setRawAttributes($columns + $older->getAttributes());
    $current = Note::query()->findOrFail(5);
    $current->vector = $newer;
    $current->save();

    VectorLite::clustering($older)->processUpdated($older);

    expect(DB::table('notes')->where('id', 5)->value('note_cluster_id'))->not->toBeNull();
    expectConsistentClusters(10, 'notes');
});

it('keeps every count right when a rebuild stops halfway', function () {
    createNoteTables();
    foreach (range(1, 60) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $old = DB::table('note_clusters')->pluck('id')->all();

    $advanced = 0;
    expect(fn () => VectorLite::clustering(new Note)->rebuildClusters(function () use (&$advanced) {
        if (++$advanced === 20) {
            throw new RuntimeException('stopped');
        }
    }, 10))->toThrow(RuntimeException::class, 'stopped');

    // Two chunks were moved: the clusters they left count them out already.
    expect(DB::table('notes')->whereIn('note_cluster_id', $old)->count())->toBe(40);
    expectCountsOfRows('notes');

    // So an old cluster whose last rows are deleted now is removed, as at
    // any other time. (One the rebuild emptied stays until the next one.)
    $left = DB::table('notes')->whereIn('note_cluster_id', $old)->distinct()->pluck('note_cluster_id')->all();
    Note::query()->whereIn('note_cluster_id', $old)->get()->each->forceDelete();
    expect(DB::table('note_clusters')->whereIn('id', $left)->count())->toBe(0);
    expectCountsOfRows('notes');
});

it('keeps the foreign key checks on when the cluster table has a trigger', function () {
    // An unindexed cluster column, and no other foreign key to the clusters:
    // without the trigger, a rebuild turns the checks off for its deletes.
    Schema::create('note_clusters', function (Blueprint $table) {
        $table->id();
        $table->vectorLiteCluster('vector');
        $table->integer('note_count')->default(0);
        $table->timestamps();
    });
    Schema::create('notes', function (Blueprint $table) {
        $table->id();
        $table->foreignId('note_cluster_id')->nullable()->constrained();
        $table->double('note_cluster_match')->nullable();
        $table->string('title')->nullable();
        $table->vectorLite('vector');
        $table->softDeletes();
        $table->timestamps();
    });
    Schema::create('kinds', fn (Blueprint $table) => $table->id());
    Schema::create('removals', function (Blueprint $table) {
        $table->id();
        $table->foreignId('kind_id')->constrained();
    });
    // It writes a row that refers to a kind that does not exist.
    DB::statement('create trigger note_cluster_removed after delete on note_clusters begin insert into removals (kind_id) values (99); end');

    foreach (range(1, 30) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    vectorLiteWarnings();

    VectorLite::clustering(new Note)->rebuildClusters(null, 10);

    expect(DB::select('pragma foreign_key_check'))->toBe([]);
    expect(DB::table('removals')->count())->toBe(0);
});

it('stops a rebuild on a deadlock instead of retiring the clusters it could not delete', function () {
    createNoteTables();
    foreach (range(1, 30) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $warnings = vectorLiteWarnings();

    // Every delete of clusters runs into a lock of another process.
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) {
        if (str_starts_with($sql, 'delete from "note_clusters"')) {
            throw new QueryException('testing', $sql, $bindings, new PDOException('Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    expect(fn () => VectorLite::clustering(new Note)->rebuildClusters(null, 10))->toThrow(QueryException::class, 'Deadlock');
    expect($warnings)->toHaveCount(0);
    expect(DB::table('note_clusters')->whereNull('vector')->count())->toBe(0);
});

it('puts no row in a cluster that a rebuild retired after it was picked', function () {
    createNoteTables();
    $vector = $this->createVectorArray(36);
    // A cluster without rows, that something else still refers to.
    DB::table('note_clusters')->insert(['note_count' => 0] + vectorColumnsFor(NoteCluster::class, $vector));

    // Between picking it and joining it, a rebuild retires it.
    $retired = false;
    Event::listen(TransactionBeginning::class, function () use (&$retired, $vector) {
        if (! $retired) {
            $retired = true;
            DB::table('note_clusters')->where('id', 1)->update(array_fill_keys(array_keys(vectorColumnsFor(NoteCluster::class, $vector)), null));
        }
    });

    $note = Note::create(['vector' => $vector]);

    expect($retired)->toBeTrue();
    expect((int) $note->note_cluster_id)->not->toBe(1);
    expect(DB::table('note_clusters')->where('id', 1)->value('note_count'))->toBe(0);
    expect(DB::table('notes')->where('note_cluster_id', 1)->count())->toBe(0);
});

it('searches clusters that have rows, not the empty ones a rebuild has just made', function () {
    createNoteTables();
    foreach (range(1, 40) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // A rebuild has made its clusters - with no rows yet - and one is right where the search looks.
    $query = $this->createVectorArray(36);
    DB::table('note_clusters')->insert(['note_count' => 0] + vectorColumnsFor(NoteCluster::class, $query));

    // The empty cluster would give nothing. The closest one with rows can
    // hold fewer than 3: a split leaves at least a quarter on either side.
    $found = Note::query()->filterByClosestClusters(1)->searchBestByVector($query, 3);
    expect($found)->not->toBeEmpty()
        ->and($found->pluck('note_cluster_id')->unique())->toHaveCount(1);
});

it('counts a row created in a cluster, as replicate() does, and one the app moves to another', function () {
    createNoteTables();
    foreach (range(1, 40) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    // replicate() copies the cluster along with the rest.
    $copy = Note::query()->findOrFail(3)->replicate();
    expect($copy->note_cluster_id)->not->toBeNull();
    $copy->save();
    expectConsistentClusters(10, 'notes');

    // associate() moves the row where the app wants it.
    $note = Note::query()->findOrFail(4);
    $other = NoteCluster::query()->where('id', '!=', $note->note_cluster_id)->where('note_count', '<', 10)->firstOrFail();
    $note->cluster()->associate($other)->save();
    expect(DB::table('notes')->where('id', 4)->value('note_cluster_id'))->toBe($other->id);
    expectConsistentClusters(10, 'notes');

    // With a new vector as well, the vector decides.
    $note = Note::query()->findOrFail(6);
    $note->cluster()->associate(NoteCluster::query()->where('id', '!=', $note->note_cluster_id)->firstOrFail());
    $note->vector = $this->createVectorArray(36);
    $note->save();
    expectConsistentClusters(10, 'notes');
});

it('cuts a cluster that a copied row, or a row the app moved, filled past its size', function () {
    createNoteTables();
    // One cluster, full.
    foreach (range(1, 10) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    expect(DB::table('note_clusters')->pluck('note_count')->all())->toBe([10]);

    $copy = Note::query()->findOrFail(3)->replicate();
    $copy->save();

    expect(NoteCluster::count())->toBe(2);
    expectConsistentClusters(10, 'notes');
    expect($copy->note_cluster_id)->toBe(DB::table('notes')->where('id', $copy->id)->value('note_cluster_id'));

    // The app moves the rows of one cluster into the other, one by one:
    // the last one fills it past its size.
    [$into, $from] = NoteCluster::query()->orderByDesc('note_count')->pluck('id')->all();
    foreach (Note::query()->where('note_cluster_id', $from)->orderBy('id')->get() as $note) {
        $note->cluster()->associate(NoteCluster::query()->findOrFail($into))->save();
        expectConsistentClusters(10, 'notes');
    }

    expect(NoteCluster::query()->whereKey($from)->exists())->toBeFalse();
    expect(NoteCluster::count())->toBe(2);
});

it('takes a row out of the cluster it is in when its key was changed before it was deleted', function () {
    // Clustered by the vectors themselves: one of another length gets a cluster of its own.
    config()->set('vector-lite.use_clustering_dimensions', false);
    createCodeTables();
    Code::create(['id' => '0042', 'vector' => $this->createVectorArray(36)]);
    Code::create(['id' => '42', 'vector' => $this->createVectorArray(20)]);
    expect(CodeCluster::count())->toBe(2);

    // Eloquent deletes the row the model was read as.
    $code = Code::query()->findOrFail('0042');
    $code->id = '42';
    $code->delete();

    expect(DB::table('codes')->pluck('id')->all())->toBe(['42']);
    expectConsistentClusters(10, 'codes');
});

it('cuts the cluster a rebuild filled past its size with a row before the row\'s created event', function () {
    createNoteTables();
    // One cluster, full: there is no other for a row to join.
    foreach (range(1, 10) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    expect(DB::table('note_clusters')->pluck('note_count')->all())->toBe([10]);

    // Right after the insert, before the created event: a rebuild puts the row in it.
    $busy = false;
    DB::listen(function ($query) use (&$busy) {
        if ($busy || ! str_starts_with($query->sql, 'insert into "notes"')) {
            return;
        }

        $busy = true;
        $row = DB::table('notes')->orderByDesc('id')->first();
        DB::table('notes')->where('id', $row->id)->update(['note_cluster_id' => 1, 'note_cluster_match' => 0.5]);
        DB::table('note_clusters')->where('id', 1)->increment('note_count');
        $busy = false;
    });

    Note::create(['vector' => $this->createVectorArray(36)]);

    expect(NoteCluster::count())->toBe(2);
    expectConsistentClusters(10, 'notes');
});

it('inserts a row on SQLite in the transaction that counts it into its cluster', function (int $rows) {
    createNoteTables();
    // With clusters_size 10 the first ten rows fill the one cluster there is,
    // whatever their vectors: the eleventh cuts it in two in the same
    // transaction, and the row and the model get the score of the cut.
    foreach (range(1, $rows) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $clusters = DB::table('note_clusters')->count();

    $events = [];
    Event::listen(TransactionBeginning::class, function () use (&$events) {
        $events[] = 'begin';
    });
    Event::listen(TransactionCommitted::class, function () use (&$events) {
        $events[] = 'commit';
    });
    DB::listen(function ($query) use (&$events) {
        if (str_starts_with($query->sql, 'insert into "notes"')) {
            $events[] = 'insert';
        }
    });
    // The app's own listeners run outside of it.
    Note::creating(function () use (&$events) {
        $events[] = 'creating at level '.DB::transactionLevel();
    });
    Note::created(function () use (&$events) {
        $events[] = 'created at level '.DB::transactionLevel();
    });

    $note = Note::create(['vector' => $this->createVectorArray(36)]);

    expect($clusters)->toBe(1)
        ->and(DB::table('note_clusters')->count())->toBe($rows === 10 ? 2 : 1);
    expect($events)->toBe(['creating at level 0', 'begin', 'insert', 'commit', 'created at level 0']);
    expect($note->note_cluster_id)->not->toBeNull()->toBe(DB::table('notes')->where('id', $note->id)->value('note_cluster_id'));
    expect($note->note_cluster_match)->toEqualWithDelta((float) DB::table('notes')->where('id', $note->id)->value('note_cluster_match'), 1e-12);
    expect($note->isDirty())->toBeFalse();
    expectConsistentClusters(10, 'notes');
})->with(['into a cluster with room' => 5, 'into a full cluster' => 10]);

it('tells a new row which cluster it is in after a split it caused', function (string $keys) {
    $codes = $keys === 'string keys';
    $codes ? createCodeTables() : createNoteTables();
    $table = $codes ? 'codes' : 'notes';
    $foreignKey = $codes ? 'code_cluster_id' : 'note_cluster_id';

    mt_srand(7);
    $splits = 0;
    foreach (range(1, 80) as $number) {
        $clusters = DB::table($codes ? 'code_clusters' : 'note_clusters')->count();
        $vector = $this->createVectorArray(36);
        $model = $codes ? Code::create(['id' => sprintf('%04d', $number), 'vector' => $vector]) : Note::create(['vector' => $vector]);
        $splits += DB::table($codes ? 'code_clusters' : 'note_clusters')->count() > $clusters + ($clusters === 0 ? 1 : 0) ? 1 : 0;

        expect($model->{$foreignKey})->toEqual(DB::table($table)->where('id', $model->getKey())->value($foreignKey));
    }
    mt_srand();

    expect($splits)->toBeGreaterThan(5);
    expectConsistentClusters(10, $table);
})->with(['integer keys', 'string keys']);

it('leaves a row out of the clusters when it is saved without its events, as before', function () {
    createNoteTables();
    foreach (range(1, 15) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    $quiet = new Note(['vector' => $this->createVectorArray(36)]);
    $quiet->saveQuietly();

    Event::fake();
    $faked = Note::create(['vector' => $this->createVectorArray(36)]);

    expect(DB::table('notes')->whereIn('id', [$quiet->id, $faked->id])->whereNotNull('note_cluster_id')->count())->toBe(0);
    expect((int) DB::table('note_clusters')->sum('note_count'))->toBe(15);
});

it('leaves the counts as they were when a new row can not be inserted', function () {
    createNoteTables();
    foreach (range(1, 15) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    expect(fn () => Note::create(['id' => 3, 'vector' => $this->createVectorArray(36)]))->toThrow(QueryException::class);

    expect(DB::table('notes')->count())->toBe(15);
    expectConsistentClusters(10, 'notes');
});

it('counts the version of the clusters up whenever they change, and only then', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }
    createClusterVersionsTable();
    createNoteTables();

    // Every cluster, with its vector.
    $clusters = fn () => DB::table('note_clusters')->orderBy('id')->get()
        ->map(fn ($cluster) => $cluster->id.':'.md5((string) VectorLite::bytes($cluster->vector_small ?? $cluster->vector)))
        ->implode(',');
    $expectVersionToFollow = function (callable $change) use ($clusters) {
        [$before, $version] = [$clusters(), clusterVersion('note_clusters')];
        $change();
        expect(clusterVersion('note_clusters') !== $version)->toBe($clusters() !== $before);

        return $clusters() !== $before;
    };

    mt_srand(11);
    $changes = 0;
    foreach (range(1, 40) as $ignored) {
        $changes += $expectVersionToFollow(fn () => Note::create(['vector' => $this->createVectorArray(36)])) ? 1 : 0;
    }
    // Most saves only join a cluster: those leave the version alone.
    expect($changes)->toBeGreaterThan(3)->toBeLessThan(20);

    // The rows of a cluster leave it, the last one takes it along.
    $smallest = DB::table('note_clusters')->orderBy('note_count')->value('id');
    foreach (Note::query()->where('note_cluster_id', $smallest)->get() as $note) {
        $expectVersionToFollow(fn () => $note->forceDelete());
    }
    expect(DB::table('note_clusters')->where('id', $smallest)->exists())->toBeFalse();

    expect($expectVersionToFollow(fn () => VectorLite::clustering(new Note)->rebuildClusters()))->toBeTrue();
    mt_srand();
    expectConsistentClusters(10, 'notes');
})->with('drivers');

it('counts the version up with the change that is committed, not with one that is rolled back', function (string $driver) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }
    createClusterVersionsTable();
    createNoteTables();
    foreach (range(1, 9) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $version = clusterVersion('note_clusters');
    $untilTheClustersChange = function () {
        $clusters = DB::table('note_clusters')->count();
        while (DB::table('note_clusters')->count() === $clusters) {
            Note::create(['vector' => $this->createVectorArray(36)]);
        }
    };

    DB::beginTransaction();
    $untilTheClustersChange();
    // SQLite counts it up in the transaction; other databases once it is
    // committed, so that no transaction holds the version while it waits.
    expect(clusterVersion('note_clusters') > $version)->toBe($driver === 'sqlite');
    DB::rollBack();
    expect(clusterVersion('note_clusters'))->toBe($version);

    DB::transaction($untilTheClustersChange);
    expect(clusterVersion('note_clusters'))->toBeGreaterThan($version);
    expectConsistentClusters(10, 'notes');
})->with('drivers');

it('sees at once that another process changed the clusters, with the table of versions', function () {
    // Two connections to one database: two processes, each with its copy of the clusters.
    $file = tempnam(sys_get_temp_dir(), 'vector-lite-processes');
    foreach (['first', 'second'] as $connection) {
        config()->set("database.connections.{$connection}", ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]);
    }
    config()->set('database.default', 'first');
    $reduced = (bool) config('vector-lite.use_clustering_dimensions');
    $copyOfSecond = fn () => ClusterIndex::for(DB::connection('second'), 'note_clusters', 'id', $reduced ? 'vector_small' : 'vector', $reduced ? 'vector' : null);

    try {
        createNoteTables();
        mt_srand(5);
        foreach (range(1, 9) as $ignored) {
            Note::create(['vector' => $this->createVectorArray(36)]);
        }

        foreach ([false, true] as $versions) {
            if ($versions) {
                createClusterVersionsTable();
                VectorLite::reset();
            }
            $copyOfSecond()->similarities(DB::connection('second'), VectorLite::bytes(DB::table('note_clusters')->value($reduced ? 'vector_small' : 'vector')));

            // The first process cuts the cluster in two, and the rows of the
            // new half are deleted again: as many clusters as before, as many
            // with a vector, the same highest id - but another centroid.
            $stamp = fn () => json_encode(DB::table('note_clusters')->selectRaw('count(*) as c, max(id) as m')->first());
            $before = $stamp();
            while (DB::table('note_clusters')->count() === 1) {
                Note::create(['vector' => $this->createVectorArray(36)]);
            }
            $half = DB::table('note_clusters')->max('id');
            foreach (Note::query()->where('note_cluster_id', $half)->get() as $note) {
                $note->forceDelete();
            }
            expect($stamp())->toBe($before);

            $cluster = DB::table('note_clusters')->first();
            $centroid = VectorLite::bytes($reduced ? $cluster->vector_small : $cluster->vector);
            $seen = $copyOfSecond()->similarities(DB::connection('second'), $centroid)[$cluster->id];

            if ($versions) {
                expect($seen)->toEqualWithDelta(1.0, 1e-5);
            } else {
                // Counting the clusters can't tell: the copy is used until it is half a minute old.
                expect($seen)->toBeLessThan(0.9999);
            }
        }
        mt_srand();
        expectConsistentClusters(10, 'notes');
    } finally {
        DB::purge('first');
        DB::purge('second');
        unlink($file);
    }
});

it('counts the clusters again when the table of versions goes away', function (string $driver, string $first) {
    if ($driver !== 'sqlite') {
        useDriverConnection($driver);
        $this->setUpDatabase();
    }
    createClusterVersionsTable();
    createNoteTables();
    foreach (range(1, 15) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }

    Schema::drop(VectorLite::CLUSTER_VERSIONS_TABLE);

    // A rebuild counts the version up before it reads the clusters; a save reads them first.
    if ($first === 'a rebuild') {
        VectorLite::clustering(new Note)->rebuildClusters();
    }
    foreach (range(1, 25) as $ignored) {
        Note::create(['vector' => $this->createVectorArray(36)]);
    }
    $probe = VectorLite::clusteringBinaryOf((new Note)->fill(['vector' => $this->createVectorArray(36)]));
    expect(VectorLite::clustering(new Note)->closestClusterIds($probe, 3))->toHaveCount(3);
    expect(VectorLite::hasClusterVersions(DB::connection()))->toBeFalse();
    expectConsistentClusters(10, 'notes');
})->with('drivers')->with(['a rebuild', 'a save']);
