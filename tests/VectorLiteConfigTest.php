<?php

use ThaKladd\VectorLite\Support\VectorLiteConfig;

it('resolves the test environment config values as singleton readonly properties', function () {
    VectorLiteConfig::reset();
    $config = VectorLiteConfig::getInstance();

    expect($config->isSqlLite)->toBeTrue();
    expect($config->defaultDimensions)->toBe(36);
    expect($config->clusteringDimensions)->toBe(6);
    expect($config->maxClusterSize)->toBe(10);
    expect($config->vectorColumn)->toBe('vector');
    expect($config->similarityAlias)->toBe('similarity');
    expect($config->embedHashColumn)->toBe('embed_hash');

    expect(VectorLiteConfig::getInstance())->toBe($config);
});

it('creates a new instance after reset()', function () {
    VectorLiteConfig::reset();
    $first = VectorLiteConfig::getInstance();

    VectorLiteConfig::reset();
    $second = VectorLiteConfig::getInstance();

    expect($second)->not->toBe($first);
});

it('notices a changed config on the next use, without a reset', function () {
    $first = VectorLiteConfig::getInstance();
    expect(VectorLiteConfig::getInstance())->toBe($first);

    config()->set('vector-lite.clusters_size', 77);
    config()->set('vector-lite.clusters_to_search', '4');

    $second = VectorLiteConfig::getInstance();
    expect($second)->not->toBe($first);
    expect($second->maxClusterSize)->toBe(77);
    expect($second->clustersToSearch)->toBe(4);
    expect(VectorLiteConfig::getInstance())->toBe($second);
    expect(VectorLiteConfig::refresh()->maxClusterSize)->toBe(77);
});

it('follows the default connection when it changes', function () {
    expect(VectorLiteConfig::getInstance()->isSqlLite)->toBeTrue();

    useMySqlConnection();

    expect(VectorLiteConfig::getInstance()->isSqlLite)->toBeFalse();
});

it('reads the cluster search and cache limits', function () {
    $config = VectorLiteConfig::getInstance();

    // Not set: the number of clusters decides how many are searched.
    expect($config->clustersToSearch)->toBeNull();
    expect($config->cacheMemoryLimit)->toBe(32 * 1024 * 1024);
    expect($config->cacheMaxSimilarities)->toBe(200000);
    expect($config->cacheDriver)->toBeNull();

    config()->set('vector-lite.clusters_to_search', 0);
    config()->set('vector-lite.cache_memory_limit', 0.5);
    config()->set('vector-lite.cache_max_similarities', -5);
    config()->set('vector-lite.cache_driver', 'array');
    $config = VectorLiteConfig::getInstance();

    expect($config->clustersToSearch)->toBeNull();
    expect($config->cacheMemoryLimit)->toBe(524288);
    expect($config->cacheMaxSimilarities)->toBe(0);
    expect($config->cacheDriver)->toBe('array');
});
