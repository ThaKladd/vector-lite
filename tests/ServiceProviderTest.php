<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use ThaKladd\VectorLite\VectorLiteServiceProvider;

/**
 * @return list<string>
 */
function publishedClusterVersionMigrations(): array
{
    return File::glob(database_path('migrations/*_create_vector_lite_cluster_versions_table.php'));
}

afterEach(function () {
    File::delete(publishedClusterVersionMigrations());
    File::delete(config_path('vector-lite.php'));
});

it('publishes the cluster versions migration under vector-lite-migrations', function () {
    expect(ServiceProvider::pathsToPublish(VectorLiteServiceProvider::class, 'vector-lite-migrations'))->not->toBeEmpty();

    $this->artisan('vendor:publish', ['--tag' => 'vector-lite-migrations'])->assertSuccessful();

    $published = publishedClusterVersionMigrations();
    expect($published)->toHaveCount(1)
        ->and(File::get($published[0]))->toBe(File::get(__DIR__.'/../database/migrations/create_vector_lite_cluster_versions_table.php.stub'));
});

it('publishes the config under vector-lite-config', function () {
    $this->artisan('vendor:publish', ['--tag' => 'vector-lite-config'])->assertSuccessful();

    expect(File::get(config_path('vector-lite.php')))->toBe(File::get(__DIR__.'/../config/vector-lite.php'));
});

it('merges the package config', function () {
    // Not set by the tests' environment, so it comes from config/vector-lite.php.
    expect(config('vector-lite.cache_memory_limit'))->toBe(32);
});
