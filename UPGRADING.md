# Upgrading

## From 1.1 to 1.2

No migrations, configuration changes or cluster rebuilds are required. Both new features are off until you choose them:

-   `'reduction_method' => ReduceBy::TRUNCATE` clusters by the first dimensions of each vector, for embedding models that are trained to be shortened. Run `vector-lite:recluster` with `--reproject` after you change it. See [Shorter vectors from your model](README.md#shorter-vectors-from-your-model).
-   `->shortlist()` on a search compares short vectors first. It needs an index to be fast. See [A shortlist first](README.md#a-shortlist-first).

If you have a `match` on `ReduceBy` in your own code, it has one more case to handle.

## From 1.0 to 1.1

No migrations, configuration changes or cluster rebuilds are required. If your embedding text reads relations, you can now pass `--with=author` to `vector-lite:reembed` to load the author once per batch and again when checking for changes. Repeat `--with` for each relation.

## From 0.5 to 1.0

Nothing in your own code has to change. To get what this release is about - fast and accurate cluster searches - do these four things once.

### 1. Add an index on the cluster column (SQLite)

A cluster search reads the rows of the clusters it picked through the `{model}_cluster_id` column. MySQL creates an index for every foreign key; SQLite does not, and migrations made by earlier versions of `vector-lite:cluster` did not add one, so every cluster search read the whole table. Add it in a migration, for every clustered model:

```php
Schema::table('links', function (Blueprint $table) {
    $table->index('link_cluster_id');
});
```

Migrations made by `vector-lite:cluster` from now on include it.

### 2. Rebuild your clusters

Clusters are made differently now (see below), and the ones in your database were made the old way: many more of them than needed, most of them far from full. Rebuild them once per clustered model:

```bash
php artisan vector-lite:recluster "App\Models\Link"
```

The table stays usable while it runs. On 100,000 rows it takes a few seconds with the FFI library. Until you do, everything keeps working on the old clusters, but a cluster search finds fewer of the best matches than it could (in one test on 100,000 rows: about half of them, against more than 8 of 10 after the rebuild).

### 3. Add the table of cluster versions

Every process keeps the centroids in memory and checks them before it uses them. The new table `vector_lite_cluster_versions` makes that check a lookup of one row, and lets a process see at once that another one changed the clusters. Publish its migration and run it:

```bash
php artisan vendor:publish --tag=vector-lite-migrations
php artisan migrate
```

In 1.0.0 this tag published nothing; it works from 1.0.1 on. On 1.0.0, copy `vendor/thakladd/vector-lite/database/migrations/create_vector_lite_cluster_versions_table.php.stub` to `database/migrations/` under a dated name (`2026_12_07_000000_create_vector_lite_cluster_versions_table.php`, say) instead.

If your clustered models are on another connection than the default one, set `$connection` in the migration first. Without the table everything works as before: the check counts the clusters instead, and a change made by another process can take up to 30 seconds to be seen. Migrations made by `vector-lite:cluster` from now on add the table.

### 4. Look at the status

```bash
php artisan vector-lite:status
```

It tells whether similarity is computed in C or in PHP (and why), what shape the clusters of your models are in, and what would make searches faster.

## What changed

### Clusters

-   **`filterByClosestClusters()` works.** It used to filter on a column that does not exist, so every search with it returned nothing.
-   **Its default changed.** Without an argument it searched 1 cluster; it now searches the square root of the number of clusters, which finds most of the best matches where one cluster found few. Set `vector-lite.clusters_to_search` (`VECTOR_LITE_CLUSTERS_TO_SEARCH`) or pass a number to choose yourself. Rows that are in no cluster are always searched.
-   **A cluster's vector is its centroid** - the average of its members when it was made or last cut in two (a row that joins later doesn't move it; a rebuild makes it exact again) - where it used to be the vector of the row that started it. (With reduced clustering vectors, which is the default, the centroid is the cluster's `vector_small`; its `vector` is that of its most typical member.) A new row joins the cluster with the closest centroid; a cluster that grows past `clusters_size` is cut in two; a cluster that loses its last row is deleted. `{model}_cluster_match` is the similarity of a row to that centroid.
-   **`rebuildClusters()` is k-means over the whole table** instead of adding the rows one by one, and takes seconds where it took minutes.
-   A model you search with is left out of the results only when it is a saved row of the table and the connection that is searched. A model searching for clusters (`getBestClustersByVector($model)`, `$model->getBestClusters()`) no longer leaves out the cluster that happens to have the model's own id, and neither does a model from another connection or one that was never saved.
-   A soft-deleted row stays in its cluster (and in its count) until it is force-deleted.
-   New clusters are still saved through your cluster model, so its events and observers fire. Everything else about clusters - reading them, counting, moving their centroid - is plain SQL on the cluster table: a global scope or an `updating` listener on a cluster model plays no part in it.
-   Deleting a clustered model (not a soft delete) runs in a transaction, with one more small query: which cluster the row is in is asked of the database, because the model may have been loaded before the row was moved, and the row, its cluster and that cluster's count change together. Deleting a row that another copy of the model deleted already lowers no count.
-   A rebuild that can't delete an old cluster - because another table or column of yours still points at it - keeps it, without a vector or rows so that nothing goes to it, and logs a warning. It used to leave it as it was, counted and searchable.
-   With `use_clustering_dimensions` turned on for tables that were made while it was off, a rebuild stops and names the three columns to add (see [Clustering](README.md#clustering) in the README), where it used to fail on a missing column.
-   Migrations made by `vector-lite:cluster` drop the foreign key before the cluster table in `down()`; the other way around fails on MySQL. In a migration made by an earlier version, swap the two.
-   A search that picks clusters skips the ones with no rows: while a rebuild runs its new clusters start empty and the old ones end empty, and a search that spent its picks on those found nothing.
-   On SQLite, a new row is inserted in the same transaction that counts it into its cluster: one commit per save instead of two. Your `creating` listeners still run before it and your `created` listeners after it.
-   A row you put in a cluster yourself is counted there: one created with the cluster column set (`replicate()` copies it) and one moved with `$model->cluster()->associate($cluster)`. A cluster that grows past `clusters_size` that way is cut in two, as after any other save. When the vector changes in the same save, the vector decides where the row goes.
-   A rebuild keeps every cluster's count right after each chunk of rows, also when it stops halfway (an exception, a killed worker). It used to leave the old clusters at their full count until the end. It moves 2,000 rows a chunk now instead of 500 (`rebuildClusters()`'s `$chunkSize`, `vector-lite:recluster --chunk`): each chunk writes the count of every cluster its rows leave or join, so fewer, larger chunks are faster - 100,000 rows took 4.4 seconds instead of 6.2. A deadlock or lock timeout while it deletes old clusters now stops it with that error, instead of being taken for a foreign key of yours that refuses the delete.
-   On SQLite, a rebuild only turns off the foreign key checks to delete old clusters quickly when nothing else can be affected: no other foreign key to the cluster table, and now also no trigger on it.
-   Two saves of the same row at the same time can no longer leave it in the cluster of the older vector: a row's cluster is only written while the row still has the vector it was chosen for.
-   With very small clusters on a big table (`clusters_size` of 1, say) a rebuild without FFI could need gigabytes for its sample. The sample now stays within its memory budget; the clusters that come out too big are cut afterwards.
-   `vector-lite:reembed` leaves a row alone that was saved while its new embedding was being made (that save embedded it already). When the rebuild of the clusters at the end fails, or when nothing needed re-embedding, it says to run `vector-lite:recluster` - before, a second run with `--only-stale` found nothing to do and never rebuilt them.
-   `'reduction_method' => ReduceBy::NEW_EMBEDDING` stops a save with a `LogicException` that says what to use instead. It never worked for clustering: a vector is reduced where only the vector is known, not its text, and it failed with a `TypeError`.
-   The other way around, `ReduceBy::RPM` and `ReduceBy::CHUNKED_AGGREGATION` given text (a string) to `reduceVector()` throw an `InvalidArgumentException` that says so, where it was a `TypeError`.
-   On databases other than SQLite, `$model->findBestVectorMatch()` searches the clusters closest to the model (its own among them), where it only looked inside the model's own cluster. `$model->getBestVectorMatches($limit)` does the same whenever the model has clusters (with `use_clustering_dimensions` off it used to read the whole table). Neither loads every candidate row as a model anymore: they read keys and vectors, and load only the matches.

### Search

-   `$model->findBestVectorMatch()` threw away the result of its SQL search on SQLite and compared the rows of the model's own cluster in PHP instead. It now returns the best match in the table.
-   `withoutModels()` ignores models that were never saved instead of matching no row. `includeModels()` given only models that were never saved still matches no row.
-   `havingSimilarity()` works in a query without a `groupBy()`. SQLite refused a HAVING there; the condition now goes in the WHERE instead (in a grouped query it stays a HAVING).
-   The `as` alias of `selectVectorDistance()`, and the `similarity_alias` config, have to be a plain name (letters, digits and underscores, not starting with a digit); anything else throws an `InvalidArgumentException`. They used to be put into the SQL as they were.
-   **Similarities stay between -1 and 1.** The floats of a stored vector are rounded, and the score of two of them could come out a hair above 1 - a row was then less like itself than a threshold of 1 asked for - or below -1, under the score of a vector of another length. Scores are now kept within -1 and 1, in PHP and in C.
-   Normalizing a vector with values so large that their squares overflow works (it used to give a vector of zeros), and a vector with `INF` or `NAN` in it throws an `InvalidArgumentException`. Two stored values that are not whole 4-byte floats score as not comparable (-1), like vectors of different lengths.
-   `orderBySimilarity($vector)` and `havingSimilarity($vector, ...)` after `selectSimilarity()` of another vector sort and filter by the vector you pass them. They used the selected similarity, to the other vector.
-   `bestByVector($vector, 0)` and `searchBestByVector($vector, 0)` return no rows, like the same call on a collection. A limit of 0 used to mean no limit.
-   A search with a limit on SQLite (`searchBestByVector($vector, 10)`, `findBestByVector()`, `bestByVector()` with a limit) first finds the best rows by their key and score, and then reads only those rows. Same rows, same order, and faster, since sorting whole rows with their vectors was more work for SQLite than the search itself. If you extend `VectorLiteQueryBuilder`: it overrides `getModels()` for that.
-   If you extend `VectorLiteQueryBuilder`: its methods no longer call `getCosimMethod()`, `selectWithSimilarity()` or `preparedBinaryVector()`, so overriding them changes nothing (they are deprecated). Overriding `useCachedCosim()` still chooses between `COSIM` and `COSIM_CACHE`.

### Laravel AI SDK methods

These now do what the same methods do in Laravel, so code written for the AI SDK gives the same results here:

-   `whereVectorSimilarTo()` has a minimum similarity of 0.6 by default (it was 0.0), and orders the rows by similarity, most similar first. Pass `order: false` to leave the order alone.
-   `whereVectorDistanceLessThan()` keeps a row whose distance is exactly the maximum. It takes a `$boolean`, and there is an `orWhereVectorDistanceLessThan()`.
-   `selectVectorDistance()` names the column `{column}_distance` by default (it was `distance`).
-   `SimilaritySearch::usingModel()` has a minimum similarity of 0.6 and a limit of 15 by default (they were 0.0 and none), and its default description is "Search for documents similar to a given query." A blank model or column throws an `InvalidArgumentException`.
-   The embedding methods take anything `Arrayable` as a vector.
-   A `new SimilaritySearch()` without a `using` closure throws a `LogicException` that says how to make one when it is called. It failed with an `Error`.

### Embeddings

-   An embedding server's answer is checked more closely: when its `index` values don't name every input once, or an embedding is not a list of numbers, it throws an `EmbeddingException` - it could store a vector with the wrong text before.
-   The cache of `Embeddings::for()->cache()` and `Str::toEmbeddings()` is keyed on the endpoint too, so two servers that serve a model of the same name don't share cached embeddings. What was cached before is fetched once more.

### COSIM in C on SQLite

-   **On PHP 8.4 and newer, with Laravel 11 and newer, `COSIM` is a C function inside SQLite**: the library of FFI is loaded into every SQLite connection as an extension, where the connection can load one. It needs neither the `ffi` extension nor `ffi.enable`. A search over 100,000 rows took 63 ms instead of 101 ms with FFI and 1.6 seconds without (with clusters: 8.6 ms instead of 11 ms and 104 ms). Where it can't be loaded, `COSIM` is the PHP function as before; `vector-lite:status` says which, and why.
-   Its similarities are those of C, so without FFI an SQLite search no longer gives exactly the numbers that PHP gives: they are the same up to the last digits of a float, like those of FFI.
-   With it, SQLite searches use `COSIM` and not `COSIM_CACHE`, so the similarity cache is not used by them (the methods on collections still use it).
-   `VECTOR_LITE_SQLITE_EXTENSION=false` (`vector-lite.sqlite_extension`) turns it off. A library of your own (`VECTOR_LITE_FFI_LIBRARY_PATH`) built from an older `dot_product.c` doesn't have it: `COSIM` then stays in PHP.

### FFI

-   **On by default.** `vector-lite.ffi.enabled` (`VECTOR_LITE_FFI_ENABLED`) was `false`; it is `true`, and used whenever the `ffi` extension and `ffi.enable` allow it. Set it to `false` to keep computing in PHP. Similarities are the same either way, up to the last digits of a float: C adds the numbers up in another order, so a similarity right at a threshold can land on either side of it. The clusters a rebuild makes are not the same: in plain PHP they are made another way (k-means over the whole table would take minutes there), and a search finds a few of the best matches less with them.
-   `VectorLiteFfi::dotProduct()` throws an `InvalidArgumentException` for two vectors of different lengths, instead of reading past the end of the shorter one.
-   The library was rebuilt and now also does the clustering work - eight floats at a time on x86-64 CPUs that have AVX, which it checks when it runs. With or without AVX the results are the same, to the bit, so the same table gives the same clusters on any machine. A library of your own (`VECTOR_LITE_FFI_LIBRARY_PATH`) that was built from the old `dot_product.c` keeps working for similarity; clusters are then built in PHP until you rebuild it from the new file.
-   For web requests with `ffi.enable=preload` (the PHP default), preload the library: see "The math in C" in the README.
-   With the FFI library, `COSIM_CACHE` and the similarity cache are not used.

### Similarity cache

-   **`vector-lite.cache_driver` reads `VECTOR_LITE_CACHE_DRIVER`**, no longer the application's `CACHE_DRIVER`. If you relied on `CACHE_DRIVER` to turn this on, set the new variable. A config file you published before still reads `CACHE_DRIVER`, and wins: change its line to `'cache_driver' => env('VECTOR_LITE_CACHE_DRIVER', false)`. (With it set, every cached similarity used to write the whole cache to the store - once per row of a search. It is written once per request now.)
-   The in-process cache is bounded: `vector-lite.cache_memory_limit` (MB of unpacked vectors, default 32) and `vector-lite.cache_max_similarities` (default 200,000). It used to grow until the process ran out of memory. What is read back from the cache store is bounded the same way, and it is read on the first search that needs it, not by every request.

### Storage

-   **PostgreSQL works.** Vectors are `bytea` there, and were cut off when written and not read back right. They are now written and read as bytes.
-   `saveOrIgnore()` (Laravel 13) writes the vector the way every other save does. It went past vector-lite and bound the packed vector as text, which PostgreSQL refuses and a UTF-16 SQLite database changes.
-   On SQLite, vectors are written as BLOBs. They used to be stored as text, which a database that keeps its text in UTF-16 converted - and so changed. Rows stored as text before are read as they are; saving such a row stores it as a BLOB. A search in a UTF-16 database works on the vectors' hex digits, since PHP is handed text there.

### Connections and config

-   The `COSIM`/`COSIM_CACHE` SQL functions are registered on every SQLite connection when it connects, not only on the default connection at boot - also for code that takes the PDO with `getPdo()` and queries it directly - and the package no longer opens a database connection at boot.
-   A model is handled by the driver of its own connection, not by that of the default connection.
-   The config is read when it is used. `VectorLiteConfig::reset()` after changing it at runtime is no longer needed (and still works); `VectorLiteConfig::refresh()` re-reads it explicitly.
-   `exclude_self_by_default` is gone from the config: it never changed anything. A search by a saved model leaves that model out; pass `excludeInputModel: false` to keep it in.

### Migrations

-   The schema macros take `reduced:` - `$table->vectorLite('vector', reduced: true)` - to add the `_small` columns of the reduced vectors or not, whatever `use_clustering_dimensions` says. Without it they follow the config as before, also on the way down: a migration that was run with the setting off and rolled back with it on tried to drop columns it never made. Migrations made by `vector-lite:make` and `vector-lite:cluster` now say it.
-   Those migrations are made for the connection of the model (`Schema::connection(...)`) - they used the default connection, which may hold a table of the same name - and a table name with a quote in it no longer breaks them.
-   The `_norm`, `_small_norm` and `_match` columns are made with `double()` instead of `float()`. On MySQL, Laravel 10 makes a `float()` a `double(8,2)`, so those columns kept two decimals: a vector read back from a model came out slightly scaled (searches use the normalized vectors and were not affected). Laravel 11 and newer, and the other databases, made full-precision columns already. On Laravel 10 with MySQL, widen the existing columns, for example `ALTER TABLE links MODIFY vector_norm DOUBLE NULL, MODIFY link_cluster_match DOUBLE NULL;` (and `vector_small_norm`, and the norms of the cluster table), then run `vector-lite:recluster` to write the matches again. The norms that were rounded stay rounded until the row gets its vector again (`vector-lite:reembed`, or a save).
-   Rolling back the cluster migration works on Laravel 10 with SQLite. It dropped the foreign key first, which Laravel 10 can't do on SQLite (it adds none there either).

### PHP

-   PHP 8.5 and 8.6 are tested. On 8.6, Laravel 11 and 12 print deprecation notices of their own (`spl_object_hash()`); Laravel 13 doesn't.
-   The older casts `VectorBinaryCast`, `VectorNormalizedCast` and `VectorStringCast` store and read `null`. They failed on it.
-   If you extend `VectorLite`: its `$connection` property is no longer nullable.

### Deprecated, removed

-   `Support\ClusterCache`, `VectorLite::$clusterCache`, `VectorLite::$clusterListCache` and `VectorLite::cacheClusterOperation()` are deprecated: nothing in the package uses them anymore.
-   `VectorLiteQueryBuilder::getCosimMethod()`, `selectWithSimilarity()` and `preparedBinaryVector()` are deprecated (see "Search" above).
-   The protected methods `VectorLite::createNewCluster()`, `handleFullCluster()` and `updateModelWithCluster()` went with the old clustering algorithm.

### Files

-   The migration the package publishes was the package skeleton's `create_vector_lite_table`, which made an empty table `vector_lite_table` that nothing used. It is replaced by `create_vector_lite_cluster_versions_table` (see step 3 above). If you published and ran the old one, that table can go.

-   Next to each `storage/app/random_project_{in}_{out}.json` there is now a `.bin` file: a packed copy that is faster to read, and a `.json.lock` file, so that two processes that need a new matrix at the same moment make one, not two. Both are rebuilt when missing. The `.json` file is still the one that matters - keep it with your database. A new matrix is now the same on every machine for the same sizes (it was random), so servers that each have a storage folder of their own project alike, and making one no longer moves your app's `mt_rand()` sequence. A matrix you already have is kept. A new matrix that can't be saved (a storage folder that can't be written to) is now an error: every process used to make one of its own, and their reduced vectors could not be compared.
