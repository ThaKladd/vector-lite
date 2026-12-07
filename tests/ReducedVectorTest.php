<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ThaKladd\VectorLite\Enums\ReduceBy;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\Tests\Helpers\VectorTestHelpers;
use ThaKladd\VectorLite\Tests\Models\Document;
use ThaKladd\VectorLite\Tests\Models\Note;
use ThaKladd\VectorLite\Tests\Models\NoteCluster;
use ThaKladd\VectorLite\Tests\Models\Vector;
use ThaKladd\VectorLite\VectorLite;

uses(VectorTestHelpers::class);

// Test config: vectors of 36 floats, clustered by vectors of 6.

it('stores the reduced vector a row is clustered by next to its vector', function () {
    $model = new Vector;
    $model->vector = $this->createVectorArray(36);
    $attributes = $model->getAttributes();

    expect(strlen($attributes['vector']))->toBe(36 * 4);
    expect(strlen($attributes['vector_small']))->toBe(6 * 4);
    expect($attributes['vector_small_hash'])->toBe(VectorLite::hashVectorBlob($attributes['vector_small']));
    expect($attributes['vector_small_norm'])->toBeGreaterThan(0.0);

    // It is what the model is clustered by, and what a query for it is reduced to.
    expect(VectorLite::clusteringBinaryOf($model))->toBe($attributes['vector_small']);
    expect(VectorLite::toClusteringBinary($attributes['vector']))->toBe($attributes['vector_small']);
    expect(VectorLite::cosineSimilarityBinary($attributes['vector_small'], $attributes['vector_small']))->toEqualWithDelta(1.0, 0.0001);
});

it('stores no reduced vector for a vector that is not longer than clustering_dimensions', function () {
    $model = new Vector;
    $model->vector = $this->createVectorArray(6);

    // Nothing is written: a table without the "_small" columns keeps working.
    expect($model->getAttributes())->not->toHaveKey('vector_small');
    expect(VectorLite::clusteringBinaryOf($model))->toBe($model->getAttributes()['vector']);

    // A reduced vector left from a longer one would be what the row is clustered by: it goes.
    $model->vector = $this->createVectorArray(36);
    expect($model->getAttributes()['vector_small'])->not->toBeNull();

    $model->vector = $this->createVectorArray(6);
    expect($model->getAttributes()['vector_small'])->toBeNull();
    expect($model->getAttributes()['vector_small_norm'])->toBeNull();
    expect($model->getAttributes()['vector_small_hash'])->toBeNull();
});

it('writes no reduced vector when use_clustering_dimensions is off', function () {
    config()->set('vector-lite.use_clustering_dimensions', false);

    $model = new Vector;
    $model->vector = $this->createVectorArray(36);

    expect($model->getAttributes())->not->toHaveKey('vector_small');
    expect(VectorLite::clusteringBinaryOf($model))->toBe($model->getAttributes()['vector']);
    expect(VectorLite::smallVectorColumn($model))->toBe('');
});

it('clears an outdated reduced vector also when the model was read without it', function () {
    createNoteTables();
    $note = Note::create(['vector' => $this->createVectorArray(36)]);
    expect(DB::table('notes')->where('id', $note->id)->value('vector_small'))->not->toBeNull();

    // Read with some columns only: the model does not know the row has a reduced vector.
    $partial = Note::query()->select(['id', 'vector'])->findOrFail($note->id);
    $partial->vector = $this->createVectorArray(6);
    $partial->save();

    $row = DB::table('notes')->where('id', $note->id)->first();
    expect($row->vector_small)->toBeNull();
    expect($row->vector_small_hash)->toBeNull();

    // Through the cast too - for a new vector and for none.
    $document = Document::create(['embedding' => $this->createVectorArray(36)]);
    foreach ([$this->createVectorArray(6), null] as $vector) {
        DB::table('documents')->where('id', $document->id)->update(['embedding_small' => 'left over']);
        $partial = Document::query()->select(['id', 'embedding'])->findOrFail($document->id);
        $partial->embedding = $vector;
        $partial->save();
        expect(DB::table('documents')->where('id', $document->id)->value('embedding_small'))->toBeNull();
    }
});

it('reduces through the cast the same way as through the vector attribute', function () {
    $vector = $this->createVectorArray(36);

    $document = new Document;
    $document->embedding = $vector;
    $model = new Vector;
    $model->vector = $vector;

    expect($document->getAttributes()['embedding'])->toBe($model->getAttributes()['vector']);
    expect($document->getAttributes()['embedding_small'])->toBe($model->getAttributes()['vector_small']);
    expect($document->getAttributes()['embedding_small_hash'])->toBe($model->getAttributes()['vector_small_hash']);

    // No vector, no reduced vector either.
    $document->embedding = null;
    expect($document->getAttributes()['embedding'])->toBeNull();
    expect($document->getAttributes()['embedding_small'])->toBeNull();
    expect($document->getAttributes()['embedding_small_hash'])->toBeNull();
});

it('clusters vectors that are too short to be reduced by the vectors themselves', function () {
    // Cluster and model tables without any "_small" column, as a hand-written migration may have them.
    config()->set('vector-lite.use_clustering_dimensions', false);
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
    expect(Schema::hasColumn('notes', 'vector_small'))->toBeFalse();

    foreach (range(1, 25) as $i) {
        Note::create(['title' => "note {$i}", 'vector' => $this->createVectorArray(6)]);
    }

    expectConsistentClusters(10, 'notes');
    expect(NoteCluster::count())->toBeGreaterThan(1);
    expect(strlen(DB::table('note_clusters')->value('vector')))->toBe(6 * 4);

    $note = Note::query()->firstOrFail();
    expect($note->getBestVectorMatches(3))->toHaveCount(3);
    expect(Note::query()->filterByClosestClusters(1)->searchBestByVector($this->createVectorArray(6), 2))->toHaveCount(2);
});

it('says what to use instead when "new_embedding" is asked to reduce a vector', function () {
    config()->set('vector-lite.reduction_method', ReduceBy::NEW_EMBEDDING);
    $model = new Vector;

    expect(fn () => $model->vector = $this->createVectorArray(36))
        ->toThrow(LogicException::class, 'Set "reduction_method" to ReduceBy::RPM');
});

it('projects a vector in one call to the C library, with the same numbers as one call per dimension', function () {
    enableVectorLiteFfiOrSkip();
    if (! VectorLiteFfi::supportsBatch()) {
        $this->markTestSkipped('The FFI library has no batch functions.');
    }

    $binary = VectorLite::normalizeToBinary($this->createVectorArray(36))[0];
    $projected = ReduceBy::RPM->reduceBinaryVector($binary, 6);

    $matrix = (new ReflectionMethod(ReduceBy::class, 'projectionMatrix'))->invoke(null, 6, 36);
    $expected = array_map(fn (string $row) => VectorLiteFfi::dotProduct($row, $binary), $matrix['rows']);

    expect($projected)->toHaveCount(6)->toBe($expected);
});
