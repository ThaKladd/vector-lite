# Upgrading

## From 0.5

Nothing in your own code has to change. To get what this release is about - fast and accurate cluster searches - do these three things once.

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

### 3. Look at the status

```bash
php artisan vector-lite:status
```

It tells whether similarity is computed in C or in PHP (and why), what shape the clusters of your models are in, and what would make searches faster.

## What changed

### Clusters

-   **`filterByClosestClusters()` works.** It used to filter on a column that does not exist, so every search with it returned nothing.
-   **Its default changed.** Without an argument it searched 1 cluster; it now searches the square root of the number of clusters, which finds most of the best matches where one cluster found few. Set `vector-lite.clusters_to_search` (`VECTOR_LITE_CLUSTERS_TO_SEARCH`) or pass a number to choose yourself. Rows that are in no cluster are always searched.
-   **A cluster's vector is its centroid** - the average of its members - where it used to be the vector of the row that started it. (With reduced clustering vectors, which is the default, the centroid is the cluster's `vector_small`; its `vector` is that of its most typical member.) A new row joins the cluster with the closest centroid; a cluster that grows past `clusters_size` is cut in two; a cluster that loses its last row is deleted. `{model}_cluster_match` is the similarity of a row to that centroid.
-   **`rebuildClusters()` is k-means over the whole table** instead of adding the rows one by one, and takes seconds where it took minutes.
-   A model you search with is left out of the results only when it is a saved row of the table and the connection that is searched. A model searching for clusters (`getBestClustersByVector($model)`, `$model->getBestClusters()`) no longer leaves out the cluster that happens to have the model's own id, and neither does a model from another connection or one that was never saved.
-   A soft-deleted row stays in its cluster (and in its count) until it is force-deleted.
-   New clusters are still saved through your cluster model, so its events and observers fire. Everything else about clusters - reading them, counting, moving their centroid - is plain SQL on the cluster table: a global scope or an `updating` listener on a cluster model plays no part in it.
-   Deleting a clustered model (not a soft delete) runs in a transaction, with one more small query: which cluster the row is in is asked of the database, because the model may have been loaded before the row was moved, and the row, its cluster and that cluster's count change together. Deleting a row that another copy of the model deleted already lowers no count.
-   A rebuild that can't delete an old cluster - because another table or column of yours still points at it - keeps it, without a vector or rows so that nothing goes to it, and logs a warning. It used to leave it as it was, counted and searchable.
-   With `use_clustering_dimensions` turned on for tables that were made while it was off, a rebuild stops and names the three columns to add (see [Clustering](README.md#clustering) in the README), where it used to fail on a missing column.
-   Migrations made by `vector-lite:cluster` drop the foreign key before the cluster table in `down()`; the other way around fails on MySQL. In a migration made by an earlier version, swap the two.
-   On databases other than SQLite, `$model->findBestVectorMatch()` searches the clusters closest to the model (its own among them), where it only looked inside the model's own cluster. `$model->getBestVectorMatches($limit)` does the same whenever the model has clusters (with `use_clustering_dimensions` off it used to read the whole table). Neither loads every candidate row as a model anymore: they read keys and vectors, and load only the matches.

### Search

-   `$model->findBestVectorMatch()` threw away the result of its SQL search on SQLite and compared the rows of the model's own cluster in PHP instead. It now returns the best match in the table.
-   `withoutModels()` ignores models that were never saved instead of matching no row. `includeModels()` given only models that were never saved still matches no row.
-   `havingSimilarity()` works in a query without a `groupBy()`. SQLite refused a HAVING there; the condition now goes in the WHERE instead (in a grouped query it stays a HAVING).
-   The `as` alias of `selectVectorDistance()`, and the `similarity_alias` config, have to be a plain name (letters, digits and underscores, not starting with a digit); anything else throws an `InvalidArgumentException`. They used to be put into the SQL as they were.
-   If you extend `VectorLiteQueryBuilder`: its methods no longer call `getCosimMethod()`, `selectWithSimilarity()` or `preparedBinaryVector()`, so overriding them changes nothing (they are deprecated). Overriding `useCachedCosim()` still chooses between `COSIM` and `COSIM_CACHE`.

### FFI

-   **On by default.** `vector-lite.ffi.enabled` (`VECTOR_LITE_FFI_ENABLED`) was `false`; it is `true`, and used whenever the `ffi` extension and `ffi.enable` allow it. Set it to `false` to keep computing in PHP. Results are the same either way, up to the last digits of a float: C adds the numbers up in another order, so a similarity right at a threshold - a vector compared with itself is 1.0 in C and can be 1.00000004 in PHP - can land on either side of it.
-   `VectorLiteFfi::dotProduct()` throws an `InvalidArgumentException` for two vectors of different lengths, instead of reading past the end of the shorter one.
-   The library was rebuilt and now also does the clustering work. A library of your own (`VECTOR_LITE_FFI_LIBRARY_PATH`) that was built from the old `dot_product.c` keeps working for similarity; clusters are then built in PHP until you rebuild it from the new file.
-   For web requests with `ffi.enable=preload` (the PHP default), preload the library: see "FFI" in the README.
-   With the FFI library, `COSIM_CACHE` and the similarity cache are not used.

### Similarity cache

-   **`vector-lite.cache_driver` reads `VECTOR_LITE_CACHE_DRIVER`**, no longer the application's `CACHE_DRIVER`. If you relied on `CACHE_DRIVER` to turn this on, set the new variable. (With it set, every cached similarity used to write the whole cache to the store - once per row of a search. It is written once per request now.)
-   The in-process cache is bounded: `vector-lite.cache_memory_limit` (MB of unpacked vectors, default 32) and `vector-lite.cache_max_similarities` (default 200,000). It used to grow until the process ran out of memory. What is read back from the cache store is bounded the same way, and it is read on the first search that needs it, not by every request.

### Connections and config

-   The `COSIM`/`COSIM_CACHE` SQL functions are registered on every SQLite connection when it connects, not only on the default connection at boot - also for code that takes the PDO with `getPdo()` and queries it directly - and the package no longer opens a database connection at boot.
-   A model is handled by the driver of its own connection, not by that of the default connection.
-   The config is read when it is used. `VectorLiteConfig::reset()` after changing it at runtime is no longer needed (and still works); `VectorLiteConfig::refresh()` re-reads it explicitly.

### Deprecated, removed

-   `Support\ClusterCache`, `VectorLite::$clusterCache`, `VectorLite::$clusterListCache` and `VectorLite::cacheClusterOperation()` are deprecated: nothing in the package uses them anymore.
-   `VectorLiteQueryBuilder::getCosimMethod()`, `selectWithSimilarity()` and `preparedBinaryVector()` are deprecated (see "Search" above).
-   The protected methods `VectorLite::createNewCluster()`, `handleFullCluster()` and `updateModelWithCluster()` went with the old clustering algorithm.

### Files

-   Next to each `storage/app/random_project_{in}_{out}.json` there is now a `.bin` file: a packed copy that is faster to read, and a `.json.lock` file, so that two processes that need a new matrix at the same moment make one, not two. Both are rebuilt when missing. The `.json` file is still the one that matters - keep it with your database. A new matrix that can't be saved (a storage folder that can't be written to) is now an error: every process used to make one of its own, and their reduced vectors could not be compared.
