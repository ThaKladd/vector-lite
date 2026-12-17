<?php

use ThaKladd\VectorLite\Enums\ReduceBy;

// config for ThaKladd/VectorLite
return [
    /*
    |--------------------------------------------------------------------------
    | Column names
    |--------------------------------------------------------------------------
    |
    | To give a little bit of customizability, you can change the column names
    | of a few columns with their base name. The variations of
    | _small, _hash, and _norm are added automatically
    |
    */
    'similarity_alias' => 'similarity', // The calculated match
    'vector_column' => 'vector', // Column storing the vector
    'embed_hash_column' => 'embed_hash', // Hash that check the changes in the vector data

    /*
    |--------------------------------------------------------------------------
    | Embeddings
    |--------------------------------------------------------------------------
    |
    | Where vectors come from. Any server with an OpenAI-compatible
    | POST /v1/embeddings endpoint works: OpenAI itself (the default),
    | Ollama, LM Studio, llama.cpp, vLLM or Text Embeddings Inference.
    |
    | One embedding model per vector column: vectors from different models
    | (or dimensions, or document prefixes) live in different spaces and
    | cannot be compared. Changing any of these marks every row as stale
    | (see embed_hash); re-embed them with `php artisan vector-lite:reembed`.
    |
    | - url: base URL (".../v1/") or the full ".../v1/embeddings" endpoint.
    | - api_key: sent as a Bearer token when set. Local servers don't need one.
    |   For OpenAI it falls back to 'openai.api_key' (OPENAI_API_KEY) below.
    | - send_dimensions: send 'default_dimensions' as "dimensions". Turn off
    |   for models that reject it; the returned length is validated either way.
    | - query_prefix / document_prefix: prepended to search queries and to
    |   stored documents. Asymmetric retrieval models need them, e.g.
    |   Qwen3-Embedding: query_prefix =
    |     "Instruct: Given a web search query, retrieve relevant passages that answer the query\nQuery:"
    |   EmbeddingGemma 2: query_prefix = "task: search result | query: ",
    |     document_prefix = "title: none | text: "
    |   (In .env, use double quotes so "\n" becomes a newline.)
    | - on_error: what the model saving hook does when the provider fails.
    |   'throw' (default) aborts the save. 'skip' reports the error and saves
    |   the model without a new vector; its embed_hash stays stale, so the
    |   next save or `vector-lite:reembed --only-stale` retries it.
    | - providers: optional named endpoints for Embeddings::...->generate('name').
    |   Each inherits the settings above except api_key. "openai" is built in.
    |
    */
    'embeddings' => [
        'url' => env('VECTOR_LITE_EMBEDDINGS_URL', 'https://api.openai.com/v1/'),
        'api_key' => env('VECTOR_LITE_EMBEDDINGS_API_KEY'),
        'model' => env('VECTOR_LITE_EMBEDDINGS_MODEL', 'text-embedding-3-small'),
        'timeout' => (int) env('VECTOR_LITE_EMBEDDINGS_TIMEOUT', 60),
        'send_dimensions' => env('VECTOR_LITE_EMBEDDINGS_SEND_DIMENSIONS', true),
        'query_prefix' => env('VECTOR_LITE_EMBEDDINGS_QUERY_PREFIX', ''),
        'document_prefix' => env('VECTOR_LITE_EMBEDDINGS_DOCUMENT_PREFIX', ''),
        'on_error' => env('VECTOR_LITE_EMBEDDINGS_ON_ERROR', 'throw'), // 'throw' or 'skip'
        'providers' => [
            // 'ollama' => [
            //     'url' => 'http://localhost:11434/v1/',
            //     'model' => 'qwen3-embedding:0.6b',
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenAi API Key
    |--------------------------------------------------------------------------
    |
    | Legacy location of the OpenAI key, still used as the fallback key when
    | the embeddings endpoint above is OpenAI and has no api_key of its own.
    |
    */
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Dimensions
    |--------------------------------------------------------------------------
    |
    | The default dimensions for the vectors. This is used when creating
    | vectors, if not specified otherwise. The default is 1536, which is
    | the size of the OpenAI text-embedding-3-small model. It must match
    | what the embedding model returns (e.g. at most 1024 for
    | qwen3-embedding:0.6b) - a mismatch throws instead of storing it.
    |
    | For clustering, there is no need to have such big vectors, so a
    | smaller dimension vector is created for clustering use. This will make for
    | faster clustering, but slower insertion as two vectors are created.

    | The speed increase in retrieval should be worth it. But in case you
    | want to use the same dimensions for both, this can be disabled.
    |
    | Example: 1536 for OpenAI, 512 for clustering.
    |
    | Since reducing dimensions is an extra step at insert time, there are
    | these following options available:
    | - 'rpm' (default): Random Projection Method, which reduces by random projection.
    | - 'new': Creates a new embedding with the specified dimensions. This requires an OpenAI API key. TODO: WORK OUT WHEN LONG VECTOR IS PRESENT BUT NO SHORT
    | - 'truncate': The first dimensions of the vector, as they are. Better than
    |   'rpm' for models trained to be shortened (Matryoshka), such as OpenAI's
    |   text-embedding-3 and nomic-embed-text-v1.5. Not for any other model.
    | - 'chunked_aggregation': Aggregating mean chunks of the vector into a new one.
    | - 'pca': Principal Component Analysis, RPM, but PCA when total vectors are more than 10,000. TODO: NOT YET IMPLEMENTED. NEED PYTHON.
    |
    | What it costs: a reduced vector only approximates the real one, so the
    | clusters picked for a search are sometimes not the ones the best matches
    | are in. Measured on 100,000 vectors of 768 dimensions, a default cluster
    | search found 83% of the true 10 best matches with clusters made from 64
    | dimensions, and 96% with clusters made from the vectors themselves
    | (use_clustering_dimensions = false) - at the same search speed. With the
    | FFI library (below) the full vectors are cheap to cluster by; in plain
    | PHP, building clusters from them takes several times longer.
    |
    | After changing any of these on a table that has clusters, rebuild them:
    | php artisan vector-lite:recluster "App\Models\YourModel" --reproject
    */
    'default_dimensions' => (int) env('VECTOR_LITE_DEFAULT_DIMENSIONS', 1536), // Default dimensions for vectors
    'use_clustering_dimensions' => true, // Use clustering dimensions for clustering
    'reduction_method' => ReduceBy::RPM, // Method to reduce dimensions for clustering
    'clustering_dimensions' => 64, // Default dimensions for clustering vectors

    /*
    |--------------------------------------------------------------------------
    | Clusters
    |--------------------------------------------------------------------------
    |
    | A model with a cluster table (php artisan vector-lite:cluster) has its
    | rows grouped into clusters of similar vectors. A search that calls
    | ->filterByClosestClusters() then only compares the rows of the clusters
    | closest to what is searched for, instead of every row in the table.
    |
    | - clusters_size: the most rows a cluster may hold. One that grows past
    |   it is cut in two. Smaller clusters mean more of them: each search
    |   compares fewer rows, but looks through more clusters first. Between
    |   100 and 1000 works well; a table of 1 million rows gets about 3000
    |   clusters at the default of 500.
    | - clusters_to_search: how many clusters filterByClosestClusters()
    |   searches when it is not given a number. null picks the square root of
    |   the number of clusters (17 out of 285) - about 6% of the rows of a
    |   100,000 row table. A match in a cluster further away than that is
    |   missed, so more clusters find more of the true best matches, and take
    |   longer. Measure with your own data.
    |
    | Clusters built row by row (as rows are inserted) are not as good as
    | clusters built from all rows at once. After loading many rows, and now
    | and then on a table that changes a lot, run:
    |
    |     php artisan vector-lite:recluster "App\Models\YourModel"
    |
    | `php artisan vector-lite:status` shows the clusters of your models.
    */
    'clusters_size' => 500,
    'clusters_to_search' => env('VECTOR_LITE_CLUSTERS_TO_SEARCH'), // null: the square root of the number of clusters

    /*
     * --------------------------------------------------------------------------
     * Cosine Similarity Function Cache
     * --------------------------------------------------------------------------
     *
     * Only matters when similarity is computed in PHP - with the FFI library
     * (below) a similarity is computed as fast as it could be looked up, and
     * none of this is used.
     *
     * The cached cosine similarity function (COSIM_CACHE) remembers, for the
     * length of the request or job, the similarities it computed and the
     * vectors it had to unpack more than once, so comparing the same vectors
     * again is cheaper. Both are bounded:
     *
     * - cache_memory_limit: MiB for unpacked vectors, including an allowance
     *   for the cache entries. PHP's array allocation depends on the number
     *   of dimensions. The seen filter uses another 128 KiB. A vector is
     *   kept from the second time it is compared. When they stop fitting and
     *   were hardly used again, keeping them is given up for the rest of the
     *   process - it would cost more than it saves. Worth raising for a
     *   long-running process that searches the same few thousand rows over
     *   and over. 0 turns it off.
     * - cache_max_similarities: how many computed similarities to hold, at
     *   about 100 bytes each. When full, it is emptied and starts over.
     *   0 turns it off.
     *
     * If you add a cache driver (a store from config/cache.php), the computed
     * similarities are also written there once, when the request or job ends,
     * and read back by the next one. Call VectorLite::persistCache() between
     * the jobs of a long-running worker.
     */
    'use_cached_cosim' => true, // Cached cosim function on by default
    'cache_memory_limit' => (int) env('VECTOR_LITE_CACHE_MEMORY_LIMIT', 32), // MB of unpacked vectors
    'cache_max_similarities' => (int) env('VECTOR_LITE_CACHE_MAX_SIMILARITIES', 200000),
    'cache_driver' => env('VECTOR_LITE_CACHE_DRIVER', false), // e.g. 'redis' - false: this process only
    'cache_time' => 60 * 60 * 24, // Cache time in seconds

    /*
    |--------------------------------------------------------------------------
    | FFI (native similarity and clustering)
    |--------------------------------------------------------------------------
    |
    | Cosine similarity (COSIM/COSIM_CACHE) is computed in C through PHP's
    | FFI extension when that is possible - several times faster than the PHP
    | loop it replaces, with no unpacking of vectors - and so is the work of
    | building clusters. When it is not possible, everything runs in PHP,
    | with the same results. `php artisan vector-lite:status` tells which of
    | the two you have, and why.
    |
    | It is possible when:
    | - the "ffi" PHP extension is loaded;
    | - php.ini allows it. "ffi.enable" defaults to "preload", which means:
    |   yes on the command line (artisan, queue workers), but in web requests
    |   (PHP-FPM) only for a library loaded by an opcache.preload script. So
    |   for web requests either set ffi.enable=true, or preload the library:
    |
    |       // preload.php, set as opcache.preload in php.ini
    |       require __DIR__.'/vendor/autoload.php';
    |       \ThaKladd\VectorLite\Support\VectorLiteFfi::preload();
    |
    | - there is a library for the platform. Prebuilt ones (compiled from
    |   resources/c/dot_product.c) ship for Linux (x86_64/aarch64) and
    |   Windows (x86_64) under resources/c/lib/ and are picked automatically.
    |   Anywhere else (e.g. macOS), compile that file - the command is at the
    |   top of it - and set "library_path" below.
    */
    'ffi' => [
        'enabled' => env('VECTOR_LITE_FFI_ENABLED', true),
        'library_path' => env('VECTOR_LITE_FFI_LIBRARY_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | COSIM in C on SQLite
    |--------------------------------------------------------------------------
    |
    | The same library is also an SQLite extension that makes COSIM - the
    | similarity in every SQLite search - a C function, so SQLite no longer
    | calls into PHP for every row. It needs neither the "ffi" extension nor
    | php.ini settings, only a PDO that can load extensions: PHP 8.4 or later
    | with Laravel 11 or later (it opens SQLite with PDO::connect() there),
    | and an SQLite that allows it (most do). Anywhere else, or when it
    | doesn't load, COSIM stays the PHP function, with the same results.
    */
    'sqlite_extension' => env('VECTOR_LITE_SQLITE_EXTENSION', true),

    /*
    |--------------------------------------------------------------------------
    | Embeddings caching
    |--------------------------------------------------------------------------
    |
    | Mirrors Laravel AI SDK's config('ai.caching.embeddings') shape, for the
    | Embeddings::for(...)->cache()->generate() / Str::toEmbeddings(cache: ...)
    | helpers. When 'cache' is enabled, every generated embedding is cached
    | (keyed on the endpoint, model, dimensions, input type and text) for 'ttl' seconds,
    | unless a call overrides the duration with ->cache(seconds: ...).
    */
    'caching' => [
        'embeddings' => [
            'cache' => env('VECTOR_LITE_CACHE_EMBEDDINGS', false),
            'store' => env('CACHE_STORE', 'database'),
            'ttl' => 60 * 60 * 24 * 30, // 30 days
        ],
    ],
];
