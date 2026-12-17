# Adding vector capabilities to your existing SQLite database.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/thakladd/vector-lite.svg?style=flat-square)](https://packagist.org/packages/thakladd/vector-lite)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/thakladd/vector-lite/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/thakladd/vector-lite/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/thakladd/vector-lite/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/thakladd/vector-lite/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/thakladd/vector-lite.svg?style=flat-square)](https://packagist.org/packages/thakladd/vector-lite)

Sometimes you don't need a specialized vector database, but just want something fast and simple even though it may be a bit slower that works together with your existing SQLite database.

This package adds the possibility to store vectors into your existing SQLite database together with the SQLite method to figure out the most similar vector by cosine similarity dot product calculations.

It has also added support for clustering the vectors, so that you can group similar vectors together to make it faster. All automagically.

The idea was heavily inspired by an article by [Andreas Gohr](https://www.splitbrain.org/blog/2023-08/15-using_sqlite_as_vector_store_in_php)

The package has tried to improve the speeds drastically from what the article suggested by a few methods of normalizing, binary packing, caching, optional clustering, smaller cluster vectors, and by doing the math in a small C library instead of in PHP whenever your PHP allows it.

From version 1.0 the package follows [semantic versioning](https://semver.org): a change that needs something from you only comes with a new major version, and [UPGRADING](UPGRADING.md) tells you what to do about it.

### What can it do?

In case you are not that familiar with vectors, cosine similarity, and clustering, I will give you a simple use case.

What the vector search does is cosine similarity matching, matching one vector with the ones in your database, giving you the ability to finding similar data to the one you are searching for. So, usable for: RAG (Retrieval Augmented Generation) system for chatbots, simple search, similar products etc.

What you need to do, is to create a vector from your data, and then store it in the database. Then you can search for similar vectors in the database with any other vectorized string you have.

Normally you would need to connect to a vector database in order to store the vectors, but with this package you can store the vectors in your existing SQLite database and combine with other queries.

To be fair, there is libSQL that can do this, but it is a bit more complex to use as you need to replace your current database with it. For postgres you need to install pgvector, MariaDB has it built in from version 11.8, and for MySQL you get a vector type but need to wait for the search itself to come.

Using a dedicated vector database like Pinecone and Milvus adds the extra latency of the network, and you need to connect to them via their api's giving distance between your database and your vectors.

With VectorLite you can get the power of vectors within your existing SQLite database and use it within your SQL queries. How it does next to the others, I have measured - see [How fast is it?](#how-fast-is-it)

## Requirements

-   PHP 8.3 or newer (tested up to 8.6)
-   Laravel 10, 11, 12 or 13
-   SQLite. It also runs on other databases like MySQL, but slower - see [Other databases than SQLite](#other-databases-than-sqlite)
-   Not required, but they make everything a lot faster: PHP 8.4 or newer, where SQLite does the math of a search in C, and PHP's `ffi` extension - see [The math in C](#the-math-in-c)

## Usage

When everything is set up as shown below, then this is how it can be used:

```php
$movie = Movie::find(123);
$similarMovies = $movie->getBestVectorMatches(3);
```

## How to start

### 1. Install the package via composer

Run the following command in your terminal:

```bash
composer require thakladd/vector-lite
```

Laravel finds the service provider by itself, so there is nothing to add to your `config/app.php`.

### 2. Publish the config file

```bash
php artisan vendor:publish --tag="vector-lite-config"
```

### 3. Optional: Configure an embedding provider

To have vectors created for you, either add an OpenAI API key to your .env file:

```env
OPENAI_API_KEY=your-openai-api-key
```

or point vector-lite at a local model, such as one served by Ollama - see [Embedding providers](#embedding-providers).

## Config file

This is the contents of the published config file:

```php
return [
    'similarity_alias' => 'similarity',
    'vector_column' => 'vector',
    'embed_hash_column' => 'embed_hash',
    'embeddings' => [
        'url' => env('VECTOR_LITE_EMBEDDINGS_URL', 'https://api.openai.com/v1/'),
        'api_key' => env('VECTOR_LITE_EMBEDDINGS_API_KEY'),
        'model' => env('VECTOR_LITE_EMBEDDINGS_MODEL', 'text-embedding-3-small'),
        'timeout' => (int) env('VECTOR_LITE_EMBEDDINGS_TIMEOUT', 60),
        'send_dimensions' => env('VECTOR_LITE_EMBEDDINGS_SEND_DIMENSIONS', true),
        'query_prefix' => env('VECTOR_LITE_EMBEDDINGS_QUERY_PREFIX', ''),
        'document_prefix' => env('VECTOR_LITE_EMBEDDINGS_DOCUMENT_PREFIX', ''),
        'on_error' => env('VECTOR_LITE_EMBEDDINGS_ON_ERROR', 'throw'),
        'providers' => [],
    ],
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
    ],
    'default_dimensions' => (int) env('VECTOR_LITE_DEFAULT_DIMENSIONS', 1536),
    'use_clustering_dimensions' => true,
    'reduction_method' => \ThaKladd\VectorLite\Enums\ReduceBy::RPM,
    'clustering_dimensions' => 64,
    'clusters_size' => 500,
    'clusters_to_search' => env('VECTOR_LITE_CLUSTERS_TO_SEARCH'),
    'use_cached_cosim' => true,
    'cache_memory_limit' => (int) env('VECTOR_LITE_CACHE_MEMORY_LIMIT', 32),
    'cache_max_similarities' => (int) env('VECTOR_LITE_CACHE_MAX_SIMILARITIES', 200000),
    'cache_driver' => env('VECTOR_LITE_CACHE_DRIVER', false),
    'cache_time' => 60 * 60 * 24,
    'ffi' => [
        'enabled' => env('VECTOR_LITE_FFI_ENABLED', true),
        'library_path' => env('VECTOR_LITE_FFI_LIBRARY_PATH'),
    ],
    'sqlite_extension' => env('VECTOR_LITE_SQLITE_EXTENSION', true),
    'caching' => [
        'embeddings' => [
            'cache' => env('VECTOR_LITE_CACHE_EMBEDDINGS', false),
            'store' => env('CACHE_STORE', 'database'),
            'ttl' => 60 * 60 * 24 * 30,
        ],
    ],
];
```

Take a look at the config file for further comments. You can also change the config while your application runs (`config(['vector-lite.clusters_to_search' => 30])`), and the next query or save will use it.

Not sure how it all runs on your machine? Ask it:

```bash
php artisan vector-lite:status
```

It tells you if the math is done in C or in PHP (and why), how the cache is set up, what shape the clusters of your models are in, and what you can do to make your searches faster.

## Usage

There are two things you need to do in order to set up the use of Vectors in your project.

### 1. Extend your model with the VectorModel instead of Model. Everything from model is still there.

```php
class MyModel extends VectorModel {}
```

### 2. Run the artisan command

In order to add the vector column to your model, you need to run the following command:

```bash
php artisan vector-lite:make
```

This will prompt you for the model, create the migration, and run the migration if you choose to.

It will also ask you if you want to use clustering, and it will run the clustering command for you as well as prompt for running migration again.

In practice, it will add `'vector'`, `'vector_hash'`, `'vector_norm'` columns to your model, together with the `'_small'` variants. With added clustering it will make a new table `'model_clusters'` as well as append your model table with `'model_cluster_id'` (with an index) and `'model_cluster_match'` columns. For embeddings there will be a `'embed_hash'` as well to keep track of changes in the data.

### And, then, how to use?

Nothing will happen until you actually add a vector to the model. You can do this on creation, or later. The choice of how is up to you, but the simplest is to configure an [embedding provider](#embedding-providers) (OpenAI, or a local model through Ollama and other OpenAI-compatible servers) and use the provided `EmbeddingService` class. If you set the `$embedFields` (see below) you can use the `$vectorModel->getEmbeddingText()` method that builds a pseudo-xml of the text you want to make a vector for. Then, you use it with the EmbeddingService to get the vector to set: `$vectorModel->vector = app(EmbeddingService::class)->createEmbedding($vectorModel->getEmbeddingText())` and then save the model to cluster it if you use clustering. There is a shortcut for this with `$vectorModel->vector = $vectorModel->createEmbedding()` or even simpler `$vectorModel->createAndFillEmbedding()->save()`.

## Methods

There is a new attribute you can add to your model `protected $embedFields = ['title', 'other.description', 'methodName'];` that is used to define what fields the data of the vector consists of.

### Provided by trait

The HasVector trait adds both methods and some other functionality to your model regarding the vector and clustering.

Note: The model may be slower to save, as it needs to get the embedding and calculate the cluster for the vector. But don't worry, it will only recalculate cluster when the vector is changed, and finding the cluster takes a millisecond or two - it is the call to the embedding provider that takes time.

The most important is the setting of the vector attribute. Whatever your columns are named, use the `$model->vector` to set a vector created by an embedding ai model. If you have set up `$embedFields` and an embedding provider, this should work automatically and there is no need to set the vector. If a similarity is calculated, you can access it with `$model->similarity`.

There is also a method called `$model->createEmbedding($text)` for creating the embedding (of `$text`, or of the model's embedding text when omitted). It returns `null` when there is no text or no embedding provider is configured, and `$model->hasStaleEmbedding()` tells whether the stored vector is out of date.

In addition, if you have made a cluster then you get it with the `$model->cluster` relationship, unless you make your own. Also, in order to find the best clusters `$model->getBestClusters(3)`.

On the model you also have two methods to get matching vectors `$model->findBestVectorMatch()` and `$model->getBestVectorMatches(3)`.

#### Scopes

The scopes, and the custom querybuilder, is only with SQLite - on whichever connection your model uses, not only the default one. What you can use with other databases is listed under [Other databases than SQLite](#other-databases-than-sqlite).

For `$vector`, pass an array of floats, a packed vector, or another model that has a vector. Searches normalize packed float32 queries just as they do arrays. For example, `pack('f*', 3, 4)` and `[3, 4]` give the same ranking. A packed query with an incomplete float scores as a non-match.

```php
$modelQuery = YourModel::query();
$modelQuery->filterByClosestClusters();     // or ->filterByClosestClusters(10) - see "Clustering" below
$modelQuery->getBestClustersByVector($vector, 3);
$modelQuery->findBestClustersByVector($vector);
$modelQuery->selectSimilarity($vector);
$modelQuery->bestByVector($vector, 3);
$modelQuery->findBestByVector($vector);
$modelQuery->searchBestByVector($vector, 3);
$modelQuery->whereVector($vector, '>=', 0.8);
$modelQuery->whereVectorBetween($vector, 0.5, 0.9);
$modelQuery->havingSimilarity($vector, '>=', 0.8);
$modelQuery->orderBySimilarity($vector, 'desc');
$modelQuery->withoutModels([$vector, $vector2]);
$modelQuery->includeModels([$vector, $vector2]);
$modelQuery->orIncludeModels([$vector, $vector2]);
$modelQuery->withoutSelf();
$modelQuery->includeSelf();
```

And since it is just a query, you can combine it with everything else you already do in a query:

```php
$results = Link::query()
    ->where('user_id', $user->id)
    ->where('created_at', '>', now()->subYear())
    ->searchBestByVector($vector, 10);
```

There are a few methods directly on your model as well, and these work with any database of your choice - like mysql.

```php
$model = YourModel::find(1);
$model->getBestVectorMatches(3);
$model->findBestVectorMatch();
$model->getBestClusters(3);
$model->findBestCluster();
```

Similarly, the Vector models when fetched, go into a collection, and to it there are added a few methods as well. These also work regardless of database choice.

```php
$all = YourModel::all();
$all->searchBestByVector($vector, 3);
$all->sortBySimilarityToVector($vector, 'asc');
$all->filterAboveSimilarityThreshold($vector, 0.5);
$all->pluckSimilarities($vector);
$all->withSimilarities($vector);
$all->findBestByVector($vector);
$all->withoutModels([$model, $model2]);
```

The `VectorModel` comes built in with relationship to the cluster, and vice versa.

```php
$model = YourModel::find(1);
$cluster = $model->cluster;
$models = $cluster->models;
```

### Provided by class

The VectorLite class provides useful methods for calculating dot products and normalizing vectors etc.
All of them are used within VectorLite but is also available to use.

```php
use ThaKladd\VectorLite\VectorLite;

[$normalized, $norm] = VectorLite::normalize($vector);          // length 1, and what the length was
[$binary, $norm] = VectorLite::normalizeToBinary($vector);      // the same, packed the way it is stored
$vector = VectorLite::binaryVectorToArray($binary);             // and back to an array of floats
$similarity = VectorLite::cosineSimilarity($vectorA, $vectorB); // two normalized arrays
$similarity = VectorLite::cosineSimilarityBinary($binaryA, $binaryB);
$similarity = VectorLite::cosineSimilarityModels($modelA, $modelB);
```

## Clustering

Comparing a vector with every row in the table is fine for some thousands of rows. With more than that, you group the rows into clusters of similar vectors, and let a search only look in the clusters closest to what it is searching for. You get the clusters by answering yes when `vector-lite:make` asks, or later with `php artisan vector-lite:cluster your_table`.

```php
$matches = Link::query()
    ->filterByClosestClusters()
    ->searchBestByVector($vector, 10);
```

`filterByClosestClusters()` works together with all the vector scopes (`searchBestByVector`, `whereVector`, `orderBySimilarity`, `whereVectorSimilarTo`, ...). The methods on the model, `$model->getBestVectorMatches(10)` and `$model->findBestVectorMatch()`, use the clusters by themselves when the database is not SQLite.

### How it works

-   Each cluster has a representative vector called its centroid. A new row joins the cluster with the closest centroid, without moving it. When a cluster grows past `clusters_size` rows it splits in two, and when it loses its last row it disappears. A rebuild trains centroids with k-means on a sample of the table, then assigns all rows to clusters.
-   A search picks the closest centroids and compares the query with the rows in those clusters. It also searches rows that have yet to join a cluster. With FFI the library scores the centroids in one call. Without FFI, SQLite can score them directly with its native `COSIM` extension on UTF-8 databases with a single connection for reads and writes. Otherwise PHP compares them in memory.
-   The price you pay: a good match that sits in a cluster further away is missed. If you search more clusters you find more of them, but it takes longer.

### How many clusters to search

Without a number, `filterByClosestClusters()` searches the square root of the number of clusters - 19 out of 343 for instance, which is about 6% of a table with 100,000 rows. You can change it for all searches with `clusters_to_search` in the config (`VECTOR_LITE_CLUSTERS_TO_SEARCH`), or for one query with `->filterByClosestClusters(30)`.

There are two things that decide how many of the true best matches a cluster search finds (the numbers are from 100,000 real embeddings with 768 dimensions, more of them under [How fast is it?](#how-fast-is-it)):

-   **How many clusters you search.** 3 clusters find 48% of the 10 best matches in about 2 ms, 10 find 70% in 5 ms, 19 (the default) find 81% in 8.6 ms and 30 find 86% in 14 ms.
-   **What the clusters are made from.** By default the rows are clustered by a reduced copy of their vector (`clustering_dimensions`, 64 floats). That is small, and fast in plain PHP, but it is only an approximation of the real vector. With `'use_clustering_dimensions' => false` the clusters are made from the vectors themselves, and the same search finds 95% instead of 81% in about the same time. With FFI this costs very little (making the clusters for 100,000 rows takes 6 seconds instead of 4), so if finding the very best matches matters to you, turn it off. Rebuild the clusters after you change it (see below).

Turning it **on** for tables that were made while it was off needs three more columns, on the model's table and on its cluster table, before you rebuild (vector-lite tells you so if they are missing):

```php
Schema::table('links', function (Blueprint $table) {
    $table->binary('vector_small')->nullable();
    $table->double('vector_small_norm')->nullable();
    $table->string('vector_small_hash')->nullable()->index();
});
```

Your numbers will be different with your data and your machine, so measure with your own.

### Keeping clusters in shape

Clusters that have grown row by row are good, but clusters that are made from all the rows at once are better, since every centroid is placed with the whole table in view. So rebuild them after loading many rows, now and then on a table that changes a lot, and after changing `clusters_size`, `use_clustering_dimensions`, `clustering_dimensions` or `reduction_method`:

```bash
php artisan vector-lite:recluster "App\Models\Link"
```

It runs k-means over the table (100,000 rows: about 4 seconds with FFI, 7 in plain PHP). You can keep using the table while it runs - rows that are saved or deleted in the meantime end up in the right place. Add `--reproject` to compute the reduced vector of every row again first - needed after changing `reduction_method`; it happens by itself when `clustering_dimensions` no longer matches what is stored. From code it is `VectorLite::clustering(new Link)->rebuildClusters()`.

**Loading many rows at once?** Then insert them in bulk, past the model events, with the three vector columns filled in, and run `vector-lite:recluster` afterwards. That is much faster than saving them one by one, and it gives better clusters:

```php
use ThaKladd\VectorLite\VectorLite;

$rows = [];
foreach ($items as $item) {
    [$vector, $norm] = VectorLite::normalizeToBinary($item['embedding']);

    $rows[] = [
        'title' => $item['title'],
        'vector' => $vector,
        'vector_norm' => $norm,
        'vector_hash' => VectorLite::hashVectorBlob($vector),
    ];
}

Link::insert($rows);   // in chunks of a few hundred

// then: php artisan vector-lite:recluster "App\Models\Link"
```

The reduced (`_small`) vectors are filled in by the rebuild. If the model has `$embedFields`, a row inserted this way has no `embed_hash`: it counts as stale and is embedded again the next time it is saved.

### The index on the cluster column

A cluster search reads the rows of the clusters it picked through the `{model}_cluster_id` column, so that column needs an index. MySQL makes one for every foreign key, but **SQLite does not**. The migrations made by `vector-lite:cluster` have it. If your table was set up by an earlier version, add it yourself:

```php
Schema::table('links', function (Blueprint $table) {
    $table->index('link_cluster_id');
});
```

Without it, every cluster search reads the whole table (with 100,000 rows: around 60 ms instead of 8). `php artisan vector-lite:status` tells you when it is missing.

### The table of cluster versions

When a PHP process uses the in-memory centroid index, it first checks whether another process has changed the clusters. With the table `vector_lite_cluster_versions`, that check reads one row. Without it, the check counts the clusters, which is more work the more clusters there are (26 µs instead of 1 µs with 368 clusters), and a change made by another process can go unnoticed for up to 30 seconds - the counts stay right, but a new row may join a cluster that is not quite the closest one.

The migrations made by `vector-lite:cluster` add the table. If your clusters were set up by an earlier version, publish the migration and run it:

```bash
php artisan vendor:publish --tag=vector-lite-migrations
php artisan migrate
```

The table is shared by all the clustered models in the database. If they are on another connection than the default one, set `$connection` in the migration before you run it. `php artisan vector-lite:status` tells you when the table is missing.

## Artisan commands

| Command | What it does |
| --- | --- |
| `vector-lite:make` | Asks for a model and makes the migration that adds the vector columns to its table. Offers to add clustering as well. |
| `vector-lite:cluster {table}` | Makes the cluster table and the cluster model for a table that has vectors. |
| `vector-lite:recluster {model}` | Rebuilds the clusters of a model from all of its rows at once. `--chunk=2000` for how many rows it moves at a time, `--reproject` to compute the reduced vectors again first. |
| `vector-lite:reembed {model}` | Embeds the rows again, for instance after switching embedding model, and then rebuilds the clusters. `--chunk=100`, `--with=relation` (repeatable), `--only-stale`, `--keep-clusters` - see [Switching models](#switching-models). |
| `vector-lite:status {model?*}` | Shows how vector-lite runs here: C or PHP (FFI, and COSIM in SQLite searches), the cache, the clusters of your models (all in `app/Models` if you name none), and what would make it faster. |

The model can be given as `"App\Models\Link"` or just `Link`.

## Embedding providers

vector-lite embeds text through any server with an OpenAI-style `POST /v1/embeddings` endpoint: OpenAI itself (the default), [Ollama](https://ollama.com), LM Studio, llama.cpp, vLLM or Text Embeddings Inference. Everything that embeds goes through that one configured endpoint: models with `$embedFields`, `Embeddings::for()`, `Str::toEmbeddings()`, reranking, and text searches like `whereVectorSimilarTo('embedding', 'some text')`.

With nothing configured it behaves as before: OpenAI `text-embedding-3-small` at 1536 dimensions, with `OPENAI_API_KEY`.

| Env variable | Default | |
| --- | --- | --- |
| `VECTOR_LITE_EMBEDDINGS_URL` | `https://api.openai.com/v1/` | Base URL, or the full `.../v1/embeddings` endpoint. |
| `VECTOR_LITE_EMBEDDINGS_API_KEY` | none | Sent as a Bearer token. Local servers need none. For OpenAI it falls back to `OPENAI_API_KEY` - that key is never sent to any other host. |
| `VECTOR_LITE_EMBEDDINGS_MODEL` | `text-embedding-3-small` | |
| `VECTOR_LITE_DEFAULT_DIMENSIONS` | `1536` | Must match what the model returns; a vector of any other length throws an `EmbeddingException` instead of being stored. |
| `VECTOR_LITE_EMBEDDINGS_SEND_DIMENSIONS` | `true` | Sends the dimensions with each request. Turn it off for models that reject the field. |
| `VECTOR_LITE_EMBEDDINGS_QUERY_PREFIX` | empty | Prepended to search queries. |
| `VECTOR_LITE_EMBEDDINGS_DOCUMENT_PREFIX` | empty | Prepended to stored documents. |
| `VECTOR_LITE_EMBEDDINGS_TIMEOUT` | `60` | Seconds per request. |
| `VECTOR_LITE_EMBEDDINGS_ON_ERROR` | `throw` | What saving a model does when the provider fails: `throw` or `skip` (see [below](#when-the-embedding-server-is-down)). |

### Local models (Ollama)

[`qwen3-embedding:0.6b`](https://huggingface.co/Qwen/Qwen3-Embedding-0.6B) is a small multilingual retrieval model with 1024 dimensions, which can be shortened to anything from 32 to 1024.

```bash
ollama pull qwen3-embedding:0.6b
```

```env
VECTOR_LITE_EMBEDDINGS_URL=http://<ollama-host>:11434/v1/
VECTOR_LITE_EMBEDDINGS_MODEL=qwen3-embedding:0.6b
VECTOR_LITE_DEFAULT_DIMENSIONS=1024
VECTOR_LITE_EMBEDDINGS_QUERY_PREFIX="Instruct: Given a web search query, retrieve relevant passages that answer the query\nQuery:"
```

No API key is needed. Keep the double quotes around the prefix: they turn `\n` into a real newline.

If you published the config file before 0.5.0, it has its own hard-coded `'default_dimensions' => 1536`, which wins over `VECTOR_LITE_DEFAULT_DIMENSIONS`. Change it there, or replace it with the `env()` call shown in [Config file](#config-file). The `embeddings` block itself comes from the package defaults, so it doesn't need publishing.

- **Query and document prefixes.** Retrieval models are asymmetric. Qwen3-Embedding wants a one-sentence instruction on queries and nothing on documents, in exactly the form `Instruct: {task}\nQuery:{query}`, with no space after `Query:` (see its [model card](https://huggingface.co/Qwen/Qwen3-Embedding-0.6B)). [EmbeddingGemma 2](https://ai.google.dev/gemma/docs/embeddinggemma/model_card_2) prompts both sides:

  ```env
  VECTOR_LITE_EMBEDDINGS_QUERY_PREFIX="task: search result | query: "
  VECTOR_LITE_EMBEDDINGS_DOCUMENT_PREFIX="title: none | text: "
  ```

  Model embeddings are documents. Text passed to the query builder (`whereVectorSimilarTo()` and friends) is a query. Reranking embeds the query as a query and the candidates as documents, in one request. `Embeddings::for()` embeds documents unless you call `->asQuery()`.
- **Dimensions.** 1024 is the model's full size; a smaller value (say 512) halves storage, since Ollama honours the requested dimensions. If a server can't shorten its output, set `VECTOR_LITE_EMBEDDINGS_SEND_DIMENSIONS=false` and `VECTOR_LITE_DEFAULT_DIMENSIONS` to the model's native size.
- **Keep Ollama's context small.** Its memory use grows with the context length times `OLLAMA_NUM_PARALLEL`, and OpenAI-style requests can't set `num_ctx`. Set it on the server instead, either `OLLAMA_CONTEXT_LENGTH=2048 ollama serve` or a Modelfile with `PARAMETER num_ctx 2048`. Size it to your longest embedding text: by default, Ollama truncates input that doesn't fit.

### One embedding model per vector column

Vectors from different models live in different spaces, and comparing them gives meaningless scores. The same goes for different dimensions or document prefixes. So a vector column holds vectors from exactly one model, and vector-lite deliberately has no automatic fallback from one model to another.

To enforce that, each row's `embed_hash` covers the embedding text *and* the settings that shape the vector: model, dimensions and document prefix. The endpoint URL isn't part of it, so moving a server doesn't invalidate anything. Change one of those settings and every row reads as stale (`$model->hasStaleEmbedding()`).

### Switching models

1. Change the config: model, `VECTOR_LITE_DEFAULT_DIMENSIONS`, prefixes. If you sized the vector columns with `vectorLite('vector', dimensions: ...)`, make sure the new size fits.
2. Re-embed every row and rebuild the clusters:

   ```bash
   php artisan vector-lite:reembed "App\Models\Link" --chunk=100
   ```

The command sends one request per chunk and shows a progress bar. When it's done it rebuilds the model's clusters from scratch, because the old cluster vectors are in the old model's space. Use `--only-stale` to skip rows that are already up to date, for example to resume after a failure. Without the command, rows re-embed one by one as they are saved.

If your embedding text uses relations, you can eager load them for each batch. For `$embedFields = ['title', 'author.name', 'tags.name']`, add `--with=author --with=tags`. The command reads these relations again after the embedding request so it can skip rows whose text changed in the meantime.

Until it finishes, old and new vectors are mixed. A pair of vectors with different lengths is never scored: it gets a similarity of `-1`, both in SQL (`COSIM`/`COSIM_CACHE`) and in PHP, so such rows sort last and fail any threshold. A new model with the *same* dimensions can't be detected that way, so re-embed before trusting search results.

### When the embedding server is down

By default (`on_error = throw`) a failed embedding aborts the save, as before. With `VECTOR_LITE_EMBEDDINGS_ON_ERROR=skip` the error is reported and the model is saved anyway. A new model gets no vector; an edited one keeps its previous vector. Either way `embed_hash` is left stale, so the next save tries again, or you can catch up in bulk without rebuilding every cluster:

```bash
php artisan vector-lite:reembed "App\Models\Link" --only-stale --keep-clusters
```

Note that rows saved only once also count as stale: the embedding text includes the row's id, which doesn't exist yet when a new model is first embedded. The next save (or the command) embeds them once more.

## Laravel 13 / AI SDK compatibility

Laravel 13 introduced native vector support via a separate opt-in package, [`laravel/ai`](https://laravel.com/docs/13.x/ai-sdk) - a `$table->vector()` migration column, an `'embedding' => 'array'` cast, query methods like `whereVectorSimilarTo()`, and `Embeddings`/`Reranking`/`SimilaritySearch` helpers. It only works on **PostgreSQL with the `pgvector` extension**.

vector-lite is a standalone package (no dependency on `laravel/ai`) that mirrors that same API surface on SQLite, under its own namespace, so code written the "official" way shifts over seamlessly whether or not `laravel/ai` is installed and whether the connection is SQLite or Postgres.

### Migration column

Core's `$table->vector('embedding', dimensions: 1536)` throws on SQLite (`Grammar::typeVector()` has no SQLite implementation), and can't be overridden by a macro since `vector()` is a real method on `Blueprint`. Use vector-lite's own macro instead, reshaped to accept the same `dimensions` argument:

```php
$table->vectorLite('embedding', dimensions: 1536);
```

This creates the same `embedding` / `embedding_norm` / `embedding_hash` (and, when clustering-dimension reduction is enabled, `embedding_small*`) columns vector-lite has always used - `dimensions` just sizes the binary column. `->index()` isn't chainable off of it (SQLite has no vector-index concept; the `_hash` column is already indexed for lookups).

### Casting

```php
use ThaKladd\VectorLite\Casts\AsVector;

protected $casts = [
    'embedding' => AsVector::class, // Laravel 11+: casts(): array { return ['embedding' => AsVector::class]; }
];
```

The SQLite equivalent of the AI SDK's `'embedding' => 'array'` cast: get unpacks the stored binary vector back to a float array, set normalizes and packs it (plus writes the `_norm`/`_hash` companions, and the clustering `_small` trio when applicable).

### One nameable vector column per model

```php
protected static ?string $vectorColumnName = 'embedding';
```

Overrides the app-wide `vector-lite.vector_column` config for that model only. Pair a non-default name with the `AsVector` cast above rather than the legacy `$model->vector = [...]` mutator, which is always keyed to the literal attribute name `vector`.

### Query methods

On SQLite, `VectorLiteQueryBuilder` adds the same method names as the AI SDK:

```php
Document::query()->whereVectorSimilarTo('embedding', $queryEmbedding, minSimilarity: 0.4);
Document::query()->whereVectorSimilarTo('embedding', 'best wineries in Napa Valley'); // auto-embeds the string

Document::query()
    ->select('*') // selectVectorDistance() is additive, like the AI SDK's - select('*') first to keep other columns
    ->selectVectorDistance('embedding', $queryEmbedding, as: 'distance')
    ->whereVectorDistanceLessThan('embedding', $queryEmbedding, maxDistance: 0.3)
    ->orderByVectorDistance('embedding', $queryEmbedding);
```

Two differences from the official semantics to be aware of:

-   vector-lite only computes **cosine distance** (`1 - cosine similarity`). pgvector can also do L2/Euclidean or inner-product distance depending on the index type - there's no equivalent here.
-   A **string** argument to these four methods is treated as natural-language text to embed (matching the AI SDK). This differs from the rest of vector-lite's own API (`whereVector()`, `bestByVector()`, etc.), where a string means an already-packed binary vector.

The `as:` alias of `selectVectorDistance()` becomes a column name, so it takes letters, digits and underscores only - anything else is an `InvalidArgumentException`.

These four methods exist on every `VectorModel` query regardless of database driver, but only actually **work** on SQLite - `COSIM`/`COSIM_CACHE` are only registered as SQLite functions, so calling `->get()` (or any other execution) on MySQL or Postgres-without-`laravel/ai` raises a query error rather than a "method not found" error. On those drivers, use the [collection methods](#provided-by-trait) instead.

### Embeddings & caching

```php
use ThaKladd\VectorLite\Embeddings;
use Illuminate\Support\Str;

$response = Embeddings::for(['Napa Valley has great wine.'])->cache(seconds: 3600)->generate();
$response->embeddings; // [[0.123, 0.456, ...]]

$embedding = Str::of('Napa Valley has great wine.')->toEmbeddings(cache: true);

// Search text: embedded with the query prefix instead of the document prefix
$query = Embeddings::for(['wineries in Napa'])->asQuery()->generate()->embeddings[0];

// Another endpoint or model for one call ("openai" is built in; others go in
// vector-lite.embeddings.providers)
Embeddings::for(['Napa Valley has great wine.'])->generate('ollama', 'qwen3-embedding:0.6b');
```

Backed by vector-lite's own `EmbeddingService` (the configured [embedding provider](#embedding-providers)), not `laravel/ai`'s multi-provider client. `generate($provider, $model)` takes the same arguments as the AI SDK's. A provider names an entry in `vector-lite.embeddings.providers`, and an unknown one throws rather than silently using a different model. Lists of providers for failover aren't supported. Caching is configured under `vector-lite.caching.embeddings` in the config file (`cache`, `store`, `ttl`), mirroring the shape of `config('ai.caching.embeddings')`. Entries are keyed on the model, dimensions, input type and text.

### Reranking

```php
use ThaKladd\VectorLite\Reranking;

$response = Reranking::of([$textA, $textB])->rerank('PHP frameworks');
$response->first()->document;
$response->first()->score;
$response->first()->index;

// Or on any collection:
$posts->rerank('body', 'Laravel tutorials');
```

vector-lite has no dedicated reranker model (the AI SDK uses Cohere/Jina/VoyageAI). This scores documents by cosine similarity between embeddings of the query and each document - a reasonable standalone approximation, but not a cross-encoder reranker, so scores won't match a real reranker numerically. The query and the documents get their own prefixes and go out in one request. The `provider` argument is accepted for AI SDK compatibility but ignored, since it names a reranking service rather than an embedding endpoint.

### SimilaritySearch

```php
use ThaKladd\VectorLite\Tools\SimilaritySearch;

$tool = SimilaritySearch::usingModel(Document::class, 'embedding', minSimilarity: 0.7, limit: 10);
$tool('best wineries in Napa Valley');
```

A plain, directly-callable class under vector-lite's own namespace - not a drop-in for `laravel/ai`'s agent `tools()` contract, since that's only meaningful if that package is installed.

## How fast is it?

Using a solution like this is in theory much slower than a real vector database, especially on big sets of vectors, but if done correctly, it can be fast enough for your needs. To see how fast, I made a benchmark that runs vector-lite next to pgvector, Turso/libSQL, Milvus and Pinecone, on the same 100,000 embedded news articles and from the same PHP code: [vector-lite-benchmark](https://github.com/ThaKladd/vector-lite-benchmark). How everything is measured is described there.

The short version:

-   With the math in C you don't need clustering before you are well past 10,000 vectors. Comparing with every row takes 6.5 ms at 10,000 vectors, and it finds exactly the best matches. The other databases are in the same range when they have to look at every row.
-   With clustering the search stays under 10 ms at 100,000 vectors. The price is that it does not find all of the best matches: 81% of them by default, and 95% if you let it cluster by the full vectors (see [Clustering](#clustering)).
-   A real vector index, like HNSW in pgvector and Milvus, is still faster when the set is big: 2-4 ms at 100,000 vectors. If you are heading for millions of vectors, that is where you should go.
-   Without C it is PHP that does the math, and that is about 25 times slower. Then clustering pays off already at a thousand vectors or so.
-   There is no network involved. Pinecone used 110 ms per search no matter the size, and almost all of that is the trip over the internet.
-   The vectors live in the same database as the rest of your data, so a vector search can be combined with your normal `where`s and relations in one query.

The numbers below are for finding the 10 best matches among vectors with 768 dimensions. The time is the median for one search, and the number in brackets is how many of the true 10 best matches it found (1.00 is all of them).

### vector-lite by itself

| Vectors | Every row, PHP | Every row, C | Clusters, PHP  | Clusters, C    | Clusters on full vectors, C |
| ------- | -------------- | ------------ | -------------- | -------------- | --------------------------- |
| 1,000   | 16.6 ms        | **0.75 ms**  | 11.4 ms (0.92) | 0.86 ms (0.90) | 0.97 ms (0.97)              |
| 10,000  | 161 ms         | 6.5 ms       | 34 ms (0.82)   | 2.4 ms (0.86)  | **2.2 ms (0.96)**           |
| 100,000 | 1.6 s          | 63 ms        | 104 ms (0.72)  | 8.6 ms (0.81)  | **8.5 ms (0.95)**           |

-   "Every row" is a plain `searchBestByVector()`, and always finds the true best matches.
-   "Clusters" is the same with `filterByClosestClusters()` in front and everything on its defaults: clusters of up to 500 rows made with `vector-lite:recluster`, the index on the cluster column, and the default number of clusters searched.
-   "On full vectors" is with `use_clustering_dimensions` turned off.
-   "C" is with the math in C: `COSIM` as a function of SQLite (PHP 8.4 and newer) and FFI for the clusters - see [The math in C](#the-math-in-c). Where SQLite can't do it, FFI does the math of a search too, and that takes longer: 101 ms over every row at 100,000 vectors, and 11 ms with clusters.
-   "PHP" is with both turned off and nothing cached, like a web request that starts from scratch.

### Next to the others

|                                                 |          1,000 |         10,000 |        100,000 |
| ----------------------------------------------- | -------------: | -------------: | -------------: |
| **vector-lite**, every row (C)                  | 0.75 ms (1.00) |  6.5 ms (1.00) |   63 ms (1.00) |
| **vector-lite**, clusters on full vectors (C)   | 0.97 ms (0.97) |  2.2 ms (0.96) |  8.5 ms (0.95) |
| pgvector, every row                             |  4.2 ms (1.00) | 37.6 ms (1.00) |  160 ms (1.00) |
| pgvector, HNSW index                            |  1.1 ms (1.00) |  1.8 ms (0.99) |  2.1 ms (0.97) |
| Turso / libSQL, every row                       |  3.1 ms (1.00) | 16.8 ms (1.00) |  147 ms (1.00) |
| Turso / libSQL, DiskANN index                   |  4.2 ms (1.00) |  4.7 ms (1.00) |  7.0 ms (1.00) |
| Milvus, HNSW index                              |  3.1 ms (1.00) |  2.6 ms (0.98) |  4.0 ms (0.97) |
| Pinecone, serverless                            |  110 ms (1.00) |  110 ms (0.99) |  110 ms (0.99) |

A word on where these come from, so you know how much to read into them. The numbers for the other databases are from the benchmark repository, where the servers ran in containers on the same machine as PHP (and Pinecone in its own cloud). The numbers for vector-lite are from this version, on the same data and the same machine, but timed with a separate script and not by the benchmark's own runner - that one has so far only been run with version 0.5.1. So take them as what to expect, not as who wins by a millisecond. And as always, your data and your machine will give other numbers.

### Building the clusters

Making the clusters for a table (`vector-lite:recluster`) takes under a second for 10,000 rows, and about 4 seconds for 100,000 rows with FFI (7 seconds in plain PHP, and 6 seconds with FFI when the clusters are made from the full vectors). To compare: in the same benchmark, building the HNSW index in pgvector for 100,000 rows took 26 seconds, and the DiskANN index in libSQL 10 minutes.

### Insert speed

Saving a model into a table with clusters takes about 1.2 ms (in WAL mode - see below for how to make it faster still), and it stays there when the table grows - it was the same at 10,000 and at 100,000 rows, where 99 of 100 saves took under 7 ms. A save that fills a cluster takes a bit longer, since the cluster is then cut in two. On SQLite a new row is written and counted into its cluster in one transaction, so a save waits for the disk once. Without clusters a save is under a millisecond (0.65 ms in the benchmark).

That is with the vector already made. Getting the embedding from your provider takes much longer than anything vector-lite does with it.

If you are loading a lot of rows, don't save them one by one: insert them in bulk and run `php artisan vector-lite:recluster` once at the end - see [Clustering](#clustering).

### Two SQLite settings that help

Neither of these has anything to do with vector-lite itself, but both make a clear difference. The numbers are from the benchmark machine, and disks differ a lot here, so measure on yours.

-   **WAL, with `synchronous` at `normal`.** In SQLite's default journal mode, every save waits for the disk several times. A save into a table with clusters took 4.2 ms in that mode, 1.2 ms in WAL mode, and 0.24 ms in WAL mode with `synchronous = normal` (deleting: 4.1 ms, 1.1 ms and 0.23 ms). The price of `normal`: after a power cut, the last saves before it can be gone - the database itself stays intact. In Laravel 11 and newer it is two keys in the connection's config:

    ```php
    'sqlite' => [
        // ...
        'journal_mode' => 'wal',
        'synchronous' => 'normal',
    ],
    ```

-   **Memory-mapped I/O.** With `mmap_size` set, SQLite reads the database file through memory instead of copying every page it needs. Searches over 100,000 rows got about a quarter to a third faster: 6.5 ms instead of 8.6 ms with clusters, and 43 ms instead of 63 ms over every row. It is set per connection, for instance in a service provider:

    ```php
    use Illuminate\Database\Events\ConnectionEstablished;
    use Illuminate\Support\Facades\Event;

    Event::listen(function (ConnectionEstablished $event) {
        if ($event->connection->getDriverName() === 'sqlite') {
            $event->connection->statement('pragma mmap_size = 1073741824'); // 1 GB
        }
    });
    ```

## The math in C

Cosine similarity is a loop over two arrays of floats, and that is exactly the kind of thing PHP is slow at. So vector-lite comes with a small C library (`resources/c/dot_product.c`, already built for **Linux x86_64 and aarch64** and **Windows x86_64**), and uses it in two ways: inside SQLite, and through PHP's [FFI extension](https://www.php.net/manual/en/book.ffi.php). The vectors are handed over as they are stored, so nothing has to be unpacked into PHP arrays.

Both are **on by default**, and you don't have to change any code. When they can't be used, everything runs in PHP instead. The similarities are the same, up to the last digits of a float, since C adds the numbers up in another order - so a similarity that lies exactly on a threshold can end up on either side of it. The clusters are not the same: k-means over the whole table would take minutes in PHP, so there they are made another way, and a search finds a few of the best matches less with them (see the table under [How fast is it?](#how-fast-is-it)). To see what you have, and why:

```bash
php artisan vector-lite:status
```

### Inside SQLite

The library is also an SQLite extension. Loaded into SQLite, it makes `COSIM` - the similarity in every search - a function in C, so SQLite doesn't have to call PHP for every row it compares. A search over 100,000 vectors with 768 dimensions then takes 63 ms over every row and 8.6 ms with clusters, against 101 ms and 11 ms with FFI alone and 1.6 seconds and 104 ms in plain PHP. It doesn't need the `ffi` extension or anything in `php.ini`, so it also works in web requests where FFI is not allowed.

What it needs:

-   PHP 8.4 or newer, with Laravel 11 or newer. From PHP 8.4, Laravel opens SQLite with `PDO::connect()`, and that gives a connection that can load an extension.
-   An SQLite that allows extensions to be loaded. Most do, and when yours doesn't, `vector-lite:status` tells you.
-   A library for your platform, the same one as for FFI below.
-   `VECTOR_LITE_SQLITE_EXTENSION=false` turns it off.

### Through FFI

Through FFI, the library does the math of a search where SQLite can't (101 ms instead of 1.6 seconds over 100,000 vectors), and the math of building the clusters: k-means, eight floats at a time on CPUs that have AVX. That is what makes a rebuild take seconds.

What it needs:

-   The `ffi` PHP extension has to be loaded.
-   `php.ini` has to allow it. `ffi.enable` is `preload` by default, which means: allowed on the command line (artisan commands, queue workers), but in web requests only for libraries that an `opcache.preload` script has loaded. So for web requests you either set `ffi.enable=true`, or keep the default and preload the library:

    ```php
    // preload.php - set as opcache.preload in php.ini
    require __DIR__.'/vendor/autoload.php';

    \ThaKladd\VectorLite\Support\VectorLiteFfi::preload();
    ```

-   There has to be a library for your platform. **For macOS there is no prebuilt one**, so there you compile `resources/c/dot_product.c` yourself (the command is at the top of the file) and point `VECTOR_LITE_FFI_LIBRARY_PATH` at the result. The same setting lets you use a build of your own anywhere else. The prebuilt ones depend on nothing, not even libc, so the Linux ones work on Alpine too.
-   `VECTOR_LITE_FFI_ENABLED=false` turns it off.

### The similarity cache (PHP only)

When PHP computes similarities, `COSIM_CACHE` remembers the scores and the vectors it had to unpack more than once. This helps when a request or job compares the same vectors repeatedly. `cache_memory_limit` budgets the unpacked vectors in MiB (32 by default), including an estimate for the keys and cache entries. PHP's array allocation varies with the number of dimensions. The filter that tracks which vectors have already been seen uses another 128 KiB. `cache_max_similarities` separately limits the number of scores (200,000 by default).

If you set `VECTOR_LITE_CACHE_DRIVER` to one of your cache stores (`redis` for instance), the similarities are also kept between requests: they are written once when the request or job ends, and read back when they are first needed. A long-running worker can call `VectorLite::persistCache()` between its jobs.

With FFI none of this is used - there the calculation is as fast as looking it up would be. With `COSIM` inside SQLite, searches don't use it either; the methods on collections still do.

## Other databases than SQLite

vector-lite is made for SQLite, where the similarity is calculated inside the query itself. Other databases don't have that function, so there the scopes on the query builder (`whereVector()`, `searchBestByVector()` and the rest) fail when the query runs. If you would rather be told right away, start the query with `$model->vectorQuery()`, which throws when the model is not on SQLite.

What does work on any database (MySQL and PostgreSQL are in the test suite):

-   Storing vectors, creating embeddings and clustering - all the same as on SQLite.
-   The methods on the model: `getBestVectorMatches()`, `findBestVectorMatch()`, `getBestClusters()` and `findBestCluster()`. To find matches they read only the key and the vector of the rows, compare them in PHP (in C with FFI), and then load just the matches as models. With clusters, only the rows in the closest clusters are read.
-   The methods on a collection of models that you have already loaded.

It is the connection of the model that decides, not the default connection. So a model on a SQLite connection searches in SQL even when the rest of your application runs on MySQL, and the other way around. The `COSIM` functions are added to every SQLite connection when it connects, also after a reconnect, as under Octane - and the C one is loaded there when it can be.

## Testing & Fixing

For running the PHPUnit tests:

```bash
ddev composer test
```

Everything that is done in C also exists in PHP, so run them without C too:

```bash
ddev exec "VECTOR_LITE_FFI_ENABLED=false VECTOR_LITE_SQLITE_EXTENSION=false vendor/bin/pest"
```

For fixing the code style with Pint:

```bash
ddev exec vendor/bin/pint
```

For using PHPStan:

```bash
ddev exec vendor/bin/phpstan
```

## Support us

The package was made by using the package-skeleton-laravel by [Spatie](https://spatie.be/github-ad-click/vector-lite) - So go and support them.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently, and [UPGRADING](UPGRADING.md) for what to do when you update.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

-   [John Larsen](https://github.com/ThaKladd)
-   [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
