<?php

namespace ThaKladd\VectorLite\Tests;

use Dotenv\Dotenv;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as Orchestra;
use ThaKladd\VectorLite\Support\ClusterCache;
use ThaKladd\VectorLite\Support\VectorLiteConfig;
use ThaKladd\VectorLite\VectorLite;
use ThaKladd\VectorLite\VectorLiteServiceProvider;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();
        // No test may reach a real embedding server - fake it (see VectorTestHelpers).
        Http::preventStrayRequests();
        // Static state must not leak between (randomly ordered) tests.
        VectorLiteConfig::reset();
        ClusterCache::reset();
        VectorLite::reset();
        $this->setUpDatabase();
        Factory::guessFactoryNamesUsing(
            fn (string $model) => 'ThaKladd\\VectorLite\\Database\\Factories\\'.class_basename($model).'Factory'
        );
    }

    /**
     * Register the package's service provider.
     */
    protected function getPackageProviders($app)
    {
        return [
            VectorLiteServiceProvider::class,
        ];
    }

    /**
     * Configure the sqlite connection to point at testing.sqlite.
     */
    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => database_path('testing.sqlite'),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('database.migrations', []);
        $app['config']->set('database.connections.sqlite.database', ':memory:');

        // Vector lite settings
        $app['config']->set('vector-lite.default_dimensions', 36);
        $app['config']->set('vector-lite.clustering_dimensions', 6);
        $app['config']->set('vector-lite.clusters_size', 10);
        $app['config']->set('vector-lite.openai.api_key', 1234);

        if (file_exists(__DIR__.'/../.env')) {
            Dotenv::createImmutable(__DIR__.'/../')->load();
        }
    }

    /**
     * Drop & recreate "vectors", then run the two VectorLite commands.
     */
    protected function setUpDatabase(): void
    {
        $tableName = 'vectors';
        $clusterTableName = 'vector_clusters';

        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('others');
        Schema::dropIfExists('documents');
        Schema::dropIfExists($tableName);
        Schema::dropIfExists($clusterTableName);
        Schema::dropIfExists(VectorLite::CLUSTER_VERSIONS_TABLE);
        Schema::enableForeignKeyConstraints();

        // As made by vector-lite:cluster. VECTOR_LITE_CLUSTER_VERSIONS=false
        // runs the tests without it, as a database set up by an earlier
        // version is until it is migrated.
        if (filter_var(getenv('VECTOR_LITE_CLUSTER_VERSIONS') ?: 'true', FILTER_VALIDATE_BOOLEAN)) {
            createClusterVersionsTable();
        }

        Schema::create('others', function (Blueprint $table) {
            $table->id();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        // Used by the AI-SDK-compatibility tests: a per-model, non-default
        // vector column name ("embedding"), with no cluster table sibling.
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->vectorLite('embedding', dimensions: 6);
            $table->timestamps();
        });

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->foreignId('other_id')->nullable();
            $table->vectorLite('vector');
            $table->timestamps();
        });

        $foreignColumn = Str::singular($clusterTableName);

        Schema::create($clusterTableName, function (Blueprint $table) use ($tableName) {
            $tableNameSingular = Str::singular($tableName);
            $table->id();
            $table->vectorLiteCluster('vector');
            $table->integer("{$tableNameSingular}_count")->default(0);
            $table->timestamps();
        });

        Schema::table($tableName, function (Blueprint $table) use ($clusterTableName, $foreignColumn) {
            $table->foreignId($foreignColumn.'_id')
                ->nullable()
                ->constrained($clusterTableName)
                ->after('id');

            $table->double($foreignColumn.'_match')
                ->nullable()
                ->after($foreignColumn.'_id');
        });
    }
}
