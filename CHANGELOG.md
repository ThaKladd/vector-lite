# Changelog

All notable changes to `vector-lite` will be documented in this file.

## v1.2.0 - Shortlist search and truncated vectors - 2026-12-17

This release adds two opt-in features that make a clustered search faster and let it find more of the best matches. Nothing changes until you turn them on.

### Added

- `->shortlist()` on a search compares the short vectors first, and then the full vectors of only the rows that came out closest. Scores and order still come from the full vectors. It works for `bestByVector()`, `searchBestByVector()` and `findBestByVector()` with a limit, on SQLite, and needs an index to be fast. See [A shortlist first](https://github.com/ThaKladd/vector-lite/blob/v1.2.0/README.md#a-shortlist-first).
- `ReduceBy::TRUNCATE` uses the first dimensions of each vector for the clusters, instead of a random projection of all of them. It is for embedding models trained to be shortened, such as `nomic-embed-text-v1.5` and OpenAI's `text-embedding-3` models. See [Shorter vectors from your model](https://github.com/ThaKladd/vector-lite/blob/v1.2.0/README.md#shorter-vectors-from-your-model).

### Performance

On 100,000 AG News documents with 768-dimensional `nomic-embed-text-v1.5` vectors and 1,000 queries, with the automatic number of clusters:

| Short vectors | Shortlist | Median | Recall@10 |
| --- | :---: | ---: | ---: |
| 64, random projection (default) | no | 7.12 ms | 84.3% |
| 64, truncated | no | 6.51 ms | 92.9% |
| 128, truncated | yes | 3.12 ms | 93.9% |

Other embedding models can give other numbers, so measure with your own data.

### Upgrading

No migrations, configuration changes or cluster rebuilds are required. To use the new features, follow the steps in the README, and run `vector-lite:recluster` with `--reproject` after changing `reduction_method`. If you have a `match` on `ReduceBy` in your own code, it has one more case to handle.

## v1.1.0 - Faster clustered search and eager loading for re-embedding - 2026-12-17

### Fixed

- Packed float32 search queries longer than unit length now rank matches the same way as array queries. Incomplete floats score as non-matches.
- The PHP vector cache accounts for the memory PHP allocates when unpacking a vector. Its filter for previously seen vectors now uses 128 KiB.

### Changed

- Loading the cluster index joins each group of centroids once, avoiding repeated copies of the growing matrix.
- Without FFI, SQLite can use native `COSIM` to select clusters on UTF-8 databases that use the same connection for reads and writes.
- `vector-lite:reembed` accepts a repeatable `--with=relation` option to eager load relationships before embedding and when checking for changes.

## v1.0.1 - Publish the cluster versions migration - 2026-12-07

Step 3 of the upgrade to 1.0 works now: `php artisan vendor:publish --tag=vector-lite-migrations` publishes the migration of the `vector_lite_cluster_versions` table. In 1.0.0 it published nothing.

### Fixed

- `vendor:publish --tag=vector-lite-migrations` publishes the cluster versions migration, as UPGRADING.md, the README and `vector-lite:status` say. The service provider replaced the `register()` and `boot()` of spatie/laravel-package-tools without calling them, so the package was never configured. Its own work now runs in the hooks those methods call.

### Upgrading

Nothing to do. If you upgraded to 1.0.0 and published nothing in step 3, run it again now, then `php artisan migrate`. If you copied the migration by hand instead, you have the table and nothing more to do (publishing it again does no harm: the migration skips a table that is already there).

## v1.0.0 - Clustering rewrite and the math in C - 2026-12-07

The first stable release: from here on vector-lite follows semantic versioning. Clusters are made with k-means, the math runs in C wherever PHP allows it, and PostgreSQL, PHP 8.5 and PHP 8.6 are supported.

Nothing in your own code has to change, but four steps once give you the speed. [UPGRADING.md](https://github.com/ThaKladd/vector-lite/blob/v1.0.0/UPGRADING.md) has them, and every change in detail.

### Upgrading

1. On SQLite, add an index on each `{model}_cluster_id` column.
2. Rebuild the clusters once per clustered model: `php artisan vector-lite:recluster "App\Models\Link"`. The table stays usable while it runs.
3. Add the new `vector_lite_cluster_versions` table: `php artisan vendor:publish --tag=vector-lite-migrations`, then `php artisan migrate`.
4. Run `php artisan vector-lite:status`. It says whether the math runs in C or in PHP, and what would make searches faster.

### Breaking changes

- FFI is on by default (`VECTOR_LITE_FFI_ENABLED`). Similarities are the same as in PHP up to the last digits of a float.
- On PHP 8.4+ with Laravel 11+, `COSIM` is a C function inside SQLite wherever the connection can load an extension (`VECTOR_LITE_SQLITE_EXTENSION=false` turns it off). SQLite searches then use neither `COSIM_CACHE` nor the similarity cache.
- `filterByClosestClusters()` without an argument searches the square root of the number of clusters, not 1 (`clusters_to_search`).
- A cluster's vector is its centroid, and `rebuildClusters()` is k-means over the whole table.
- `vector-lite.cache_driver` reads `VECTOR_LITE_CACHE_DRIVER`, no longer `CACHE_DRIVER`.
- The Laravel AI SDK methods have Laravel's defaults: `whereVectorSimilarTo()` has a minimum similarity of 0.6 and orders by similarity, `whereVectorDistanceLessThan()` keeps a row at exactly the maximum, `selectVectorDistance()` names its column `{column}_distance`, and `SimilaritySearch::usingModel()` has 0.6 and a limit of 15.
- Aliases (`selectVectorDistance(as:)`, `similarity_alias`) must be plain names. Similarities stay within -1 and 1. A limit of 0 returns no rows.
- The `exclude_self_by_default` config key is gone. It never had an effect.
- Generated migrations make the `_norm` and `_match` columns `double()`. On Laravel 10 with MySQL, widen the existing ones (see UPGRADING.md).

### Added

- Clusters made by k-means: 100,000 vectors of 768 floats in about 4 seconds with FFI, where 0.5.1 took 360 seconds. A cluster search over them takes under 10 ms.
- A small C library, prebuilt for Linux x86-64, Linux ARM64 and Windows x86-64, used through FFI and as an SQLite extension. It uses AVX where the CPU has it, with results that are the same to the bit.
- The `vector-lite:recluster` and `vector-lite:status` commands, and `filterByClosestClusters()` on the query builder.
- The `vector_lite_cluster_versions` table, so a process sees with one lookup that another one changed the clusters.
- PostgreSQL support, next to MySQL and MariaDB.
- PHP 8.5 and 8.6.

### Fixed

- `filterByClosestClusters()` returned nothing.
- Cluster counts drifted with concurrent saves and deletes, during rebuilds, and with models loaded before their row was moved.
- `findBestVectorMatch()` threw away its SQL search on SQLite.
- `COSIM` was only registered on the default connection at boot. It is now on every SQLite connection, also after a reconnect, and nothing connects at boot.
- Vectors were stored as text on SQLite, which a UTF-16 database changed, and were cut off on PostgreSQL.
- The similarity cache grew without bound, and wrote the whole cache to the store once per row.
- `saveOrIgnore()`, `null` in the older casts, and rolling back the cluster migration on Laravel 10 and 11.0 with SQLite.

## v0.5.1 - SQLite compatibility fix - 2026-11-29

Registers `COSIM` and `COSIM_CACHE` via `Pdo\Sqlite::createFunction()` when available and falls back to `sqliteCreateFunction()` for legacy PDO connections.

## v0.5.0 - Configurable embedding providers (Ollama and other local models), Laravel 13.42 fixes - 2026-11-13

### Breaking changes

- `VectorModel::createEmbedding()` and `Contracts\HasVectorType::createEmbedding()` now return `?array`. They return `null` when there is no embedding text or no provider is configured. Before, that path threw a `TypeError` on every save.
- `EmbeddingService::createEmbedding()`/`createEmbeddings()` now throw `Exceptions\EmbeddingException` on any failure: no provider configured, server unreachable, HTTP error, a malformed response, or vectors of the wrong length. Before, they returned `[]` or let Guzzle exceptions through. They take an optional `EmbeddingInputType` as a third argument, and they now use Laravel's HTTP client, so fake them with `Http::fake()`.
- `Embeddings::for()->generate($provider, $model)` now uses both arguments. An unknown provider name, or a list of providers, throws instead of being ignored.
- `embed_hash` now covers the embedding model, dimensions and document prefix as well as the text. On the old default (OpenAI `text-embedding-3-small`, 1536 dimensions, no prefix) the hash is unchanged, so nothing re-embeds after upgrading. Any other setup, e.g. OpenAI with a custom `default_dimensions`, re-embeds each row once: on its next save, or all at once with `vector-lite:reembed`.
- Cosine similarity (`COSIM`, `COSIM_CACHE` and every PHP `cosineSimilarity*` variant) returns `-1.0` for two vectors of different lengths or a missing vector. Before, it returned a meaningless number or threw. With FFI on, it read past the end of the shorter vector.
- `Support\VectorLiteConfig::$cacheDriver` is now `?string`. An empty `cache_driver` is `null`.

### Upgrading

- If you published `config/vector-lite.php` before 0.5.0, its `'default_dimensions' => 1536` is hard-coded and wins over the new `VECTOR_LITE_DEFAULT_DIMENSIONS`. The `embeddings` block comes from the package defaults unless you publish again.
- `guzzlehttp/guzzle` (`^7.5||^8.0`, whatever your Laravel version allows) is now a declared dependency. It was always needed, but was never listed.

### Added

- A `vector-lite.embeddings` config block (`url`, `api_key`, `model`, `timeout`, `send_dimensions`, `query_prefix`, `document_prefix`, `on_error`, `providers`) with `VECTOR_LITE_EMBEDDINGS_*` env variables, plus `VECTOR_LITE_DEFAULT_DIMENSIONS`. Works with any OpenAI-compatible `/v1/embeddings` endpoint: Ollama, LM Studio, llama.cpp, vLLM, TEI. Local endpoints need no API key. `OPENAI_API_KEY` / `vector-lite.openai.api_key` still work as the fallback key, for OpenAI only.
- Separate query and document embeddings (`Enums\EmbeddingInputType`) with configurable prefixes, for asymmetric retrieval models such as Qwen3-Embedding and EmbeddingGemma 2. Model embeddings and the `new_embedding` reduction are documents, query-builder text searches are queries, and reranking sends both in one request. `Embeddings::for()->asQuery()` marks search text.
- The returned vector length is validated against the expected dimensions, with a clear exception on mismatch.
- `vector-lite.embeddings.on_error`: `throw` (default, as before) or `skip`, which saves the model without a new vector and leaves its `embed_hash` stale so it is retried.
- `php artisan vector-lite:reembed {model} --chunk= --only-stale --keep-clusters`: re-embeds rows in batched requests with a progress bar, then rebuilds the model's clusters.
- `VectorLite::rebuildClusters()`, `VectorModel::hasStaleEmbedding()`, `embeddingHash()`, `fillEmbedding()` and `getEmbedFields()`.
- Docs: "Embedding providers" in the README, covering local models with Ollama, the one-model-per-column rule, switching models and outages.

### Fixed

- Fatal error on Laravel 13.42+: `VectorModelCollection::wrap()` now matches the new `Collection::wrap($value, ...$args)` signature.
- `Cache store [] is not defined` on Laravel 13.42+, from every cached cosine similarity call when `cache_driver` is unset.
- `embed_hash` was written before the embedding was made, so a failed or empty embedding marked the row as up to date and it was never retried. The hash and the vector are now written together, only after a valid embedding.
- A row whose vector changed on update lost its cluster: the old cluster was cleared in the database but not on the model, so re-clustering was skipped.
- A cached RPM projection matrix whose shape doesn't match its dimensions is regenerated instead of used. Matrices are now also kept in memory instead of being re-read from disk for every vector.
- `VectorLiteConfig::reset()` didn't re-read the config.
- PHPStan errors with the latest Larastan.
- CI also runs on pull requests, weekly and on demand, so new upstream releases get tested even without a push. It no longer cancels the other jobs when one fails, adds PHP 8.5 against the newest Laravel 13.x, and can install the end-of-life Laravel 10 releases that Composer now blocks for security advisories.

## Laravel 13 support, FFI option, tests - 2026-07-27

With the help of Claude:

- Added features from the Laravel 13 Postgres Vector approach, including reranking and similarity search.
- Added an option to use FFI calculation of the dot product
- Added more tests
