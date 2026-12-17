<?php

namespace ThaKladd\VectorLite\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use ThaKladd\VectorLite\VectorLite;
use WeakMap;

/**
 * The cluster vectors (centroids) of one cluster table, held in this
 * process, to find the clusters closest to a vector without a query per
 * comparison: one C call over all of them with FFI, a PHP loop without.
 * Works the same on every database.
 *
 * It is a copy, so it is checked on every use. With the table of cluster
 * versions (VectorLite::CLUSTER_VERSIONS_TABLE) that is one row, read by its
 * key: every change of the clusters counts its version up. Without it, a
 * cluster vector only ever changes together with a new cluster row (a
 * split, a rebuild) or by losing it (a cluster retired by a rebuild), so
 * the number of clusters, the number of them with a vector and the highest
 * id tell whether the copy is current - mostly: a split whose new cluster
 * is emptied and deleted again in between two uses leaves all three as they
 * were. Either way a copy is read again once it is MAX_AGE seconds old,
 * which also covers clusters the app changes itself.
 *
 * Copies are kept per PDO object - per actual database - not per connection
 * name, so reconnecting to another database never reuses one. A connection
 * with a read replica gets two: what a row is placed by is read from the
 * primary (a replica that lags could have it start a cluster that exists),
 * what a search picks clusters by from wherever the connection reads.
 *
 * @internal
 */
class ClusterIndex
{
    /**
     * Above this many bytes of unpacked cluster vectors, the PHP path
     * unpacks them per use instead of keeping them.
     */
    private const MAX_UNPACKED_BYTES = 33554432;

    /**
     * Seconds a copy is used for, at most, before it is read again.
     */
    private const MAX_AGE = 30.0;

    /**
     * @var WeakMap<object, array<string, self>>|null
     */
    private static ?WeakMap $instances = null;

    /**
     * The cluster vectors, grouped by their length in bytes - only vectors
     * of the same length can be compared.
     *
     * @var array<int, array{ids: list<int|string>, matrix: string, vectors: list<list<float>>|null}>
     */
    private array $groups = [];

    private ?string $stamp = null;

    private float $readAt = 0.0;

    private int $clusters = 0;

    /**
     * The query for the version of the clusters, made once.
     */
    private ?string $versionQuery = null;

    private function __construct(
        private readonly string $table,
        private readonly string $keyName,
        private readonly string $vectorColumn,
        private readonly ?string $fallbackColumn,
        private readonly bool $numericKeys,
        private readonly bool $write,
    ) {}

    /**
     * @param  string  $vectorColumn  the column of the cluster table with the vector rows are matched to
     * @param  string|null  $fallbackColumn  the column to take a cluster's vector from when it has none in $vectorColumn
     * @param  bool  $numericKeys  whether the cluster keys are integers
     * @param  bool  $write  for placing rows: read from the primary, never from a read replica
     */
    public static function for(Connection $connection, string $table, string $keyName, string $vectorColumn, ?string $fallbackColumn = null, bool $numericKeys = true, bool $write = false): self
    {
        self::$instances ??= new WeakMap;

        // Without a read replica both read from the same place: one copy.
        $write = $write && $connection->getRawReadPdo() !== null;

        $owner = self::owner($connection);
        $key = $table.'|'.$keyName.'|'.$vectorColumn.'|'.$fallbackColumn.'|'.($numericKeys ? 'i' : 's').($write ? 'w' : 'r');
        $indexes = self::$instances[$owner] ?? [];

        if (! isset($indexes[$key])) {
            $indexes[$key] = new self($table, $keyName, $vectorColumn, $fallbackColumn, $numericKeys, $write);
            self::$instances[$owner] = $indexes;
        }

        return $indexes[$key];
    }

    /**
     * Forget every copy, or those of one connection (e.g. after it rolled
     * back a transaction: what was read inside it may no longer exist).
     */
    public static function reset(?Connection $connection = null): void
    {
        if ($connection === null) {
            self::$instances = null;

            return;
        }

        if (self::$instances !== null) {
            $owner = self::owner($connection, false);
            if ($owner !== null) {
                unset(self::$instances[$owner]);
            }
        }
    }

    /**
     * Forget this copy: the next use reads the clusters again.
     */
    public function forget(): void
    {
        $this->stamp = null;
        $this->groups = [];
        $this->clusters = 0;
    }

    /**
     * How many clusters the table has.
     */
    public function count(Connection $connection): int
    {
        $this->refresh($connection);

        return $this->clusters;
    }

    /**
     * The cluster closest to a packed vector, and how similar it is: null
     * when there is no cluster with vectors of that length.
     *
     * @return array{0: int|string, 1: float}|null
     */
    public function nearest(Connection $connection, string $binaryVector): ?array
    {
        $this->refresh($connection);

        $bytes = strlen($binaryVector);
        if (! isset($this->groups[$bytes])) {
            return null;
        }

        if (VectorLiteFfi::supportsBatch()) {
            [$indexes, $similarities] = VectorLiteFfi::nearest($binaryVector, $this->groups[$bytes]['matrix'], $bytes >> 2);

            return [$this->groups[$bytes]['ids'][$indexes[0]], $similarities[0]];
        }

        $best = null;
        $bestSimilarity = -INF;
        foreach ($this->scores($bytes, $binaryVector) as $position => $similarity) {
            if ($similarity > $bestSimilarity) {
                $bestSimilarity = $similarity;
                $best = $position;
            }
        }

        return $best === null ? null : [$this->groups[$bytes]['ids'][$best], $bestSimilarity];
    }

    /**
     * The similarity of every comparable cluster to a packed vector, by
     * cluster id, most similar first.
     *
     * @return array<int|string, float>
     */
    public function similarities(Connection $connection, string $binaryVector): array
    {
        $this->refresh($connection);

        $bytes = strlen($binaryVector);
        if (! isset($this->groups[$bytes])) {
            return [];
        }

        $similarities = array_combine($this->groups[$bytes]['ids'], $this->scores($bytes, $binaryVector));
        arsort($similarities);

        return $similarities;
    }

    /**
     * The similarity of each cluster vector of one length to a vector, in
     * the order of the group's ids.
     *
     * @return list<float>
     */
    private function scores(int $bytes, string $binaryVector): array
    {
        $group = $this->groups[$bytes];
        $vectorBytes = max(4, $bytes); // a group is of whole, non-empty vectors
        $dimension = $bytes >> 2;

        if (VectorLiteFfi::supportsBatch()) {
            // Every cluster vector against the one vector, in a single call.
            return VectorLiteFfi::nearest($group['matrix'], $binaryVector, $dimension)[1];
        }

        $count = count($group['ids']);
        $scores = [];

        if (VectorLiteFfi::isAvailable() || $count * $dimension * 16 > self::MAX_UNPACKED_BYTES) {
            // A C dot product per cluster, or too many floats to keep unpacked.
            foreach (str_split($group['matrix'], $vectorBytes) as $clusterVector) {
                $scores[] = VectorLite::cosineSimilarityBinary($clusterVector, $binaryVector);
            }

            return $scores;
        }

        if ($group['vectors'] === null) {
            $group['vectors'] = [];
            foreach (str_split($group['matrix'], $vectorBytes) as $clusterVector) {
                $group['vectors'][] = array_values(unpack('f*', $clusterVector) ?: []);
            }
            $this->groups[$bytes]['vectors'] = $group['vectors'];
        }

        $vector = array_values(unpack('f*', $binaryVector) ?: []);
        foreach ($group['vectors'] as $clusterVector) {
            $scores[] = VectorLite::dotProductOfLists($vector, $clusterVector, $dimension);
        }

        return $scores;
    }

    /**
     * Reads the clusters again if the table changed since the last read.
     */
    private function refresh(Connection $connection): void
    {
        if (VectorLite::hasClusterVersions($connection)) {
            $grammar = $connection->getQueryGrammar();
            $this->versionQuery ??= 'select '.$grammar->wrap('version').' as vl_version from '
                .$grammar->wrapTable(VectorLite::CLUSTER_VERSIONS_TABLE).' where '.$grammar->wrap('cluster_table').' = ?';

            try {
                $version = $connection->selectOne($this->versionQuery, [$this->table], ! $this->write);
            } catch (QueryException) {
                // The table is gone: by counting the clusters, then.
                VectorLite::withoutClusterVersions($connection);
                $version = false;
            }

            if ($version !== false) {
                $this->reload($connection, 'v'.($version->vl_version ?? 0));

                return;
            }
        }

        $grammar = $connection->getQueryGrammar();
        $key = $grammar->wrap($this->keyName);
        $vector = $grammar->wrap($this->vectorColumn);
        if ($this->fallbackColumn !== null) {
            $vector = 'coalesce('.$vector.', '.$grammar->wrap($this->fallbackColumn).')';
        }

        // Postgres has no max() of a uuid: keys that aren't integers are compared as text.
        $newest = $this->numericKeys || $connection->getDriverName() !== 'pgsql' ? $key : "cast({$key} as text)";

        $state = $this->table($connection)
            ->selectRaw("count(*) as vl_clusters, count({$vector}) as vl_vectors, max({$newest}) as vl_newest")
            ->first();

        $this->reload($connection, ((int) ($state->vl_clusters ?? 0)).':'.($state->vl_vectors ?? '').':'.($state->vl_newest ?? ''));
    }

    /**
     * Reads the clusters again, unless the stamp says they are as they were
     * (and the copy is not too old).
     */
    private function reload(Connection $connection, string $stamp): void
    {
        if ($stamp === $this->stamp && microtime(true) - $this->readAt < self::MAX_AGE) {
            return;
        }

        $grammar = $connection->getQueryGrammar();
        $vector = $grammar->wrap($this->vectorColumn);
        if ($this->fallbackColumn !== null) {
            $vector = 'coalesce('.$vector.', '.$grammar->wrap($this->fallbackColumn).')';
        }

        $rows = $this->table($connection)
            ->orderBy($this->keyName)
            ->get([$this->keyName, $connection->raw($vector.' as vl_vector')]);

        $parts = [];
        foreach ($rows as $row) {
            $packed = VectorLite::bytes($row->vl_vector);
            // A vector is whole 4-byte floats; anything else can't be compared.
            if (! is_string($packed) || $packed === '' || strlen($packed) % 4 !== 0) {
                continue;
            }

            $bytes = strlen($packed);
            $parts[$bytes]['ids'][] = $row->{$this->keyName};
            $parts[$bytes]['vectors'][] = $packed;
        }

        // Join each matrix once. Rebuilding the string for every centroid
        // copies a quadratic number of bytes on a fresh index.
        $groups = [];
        foreach ($parts as $bytes => $group) {
            $groups[$bytes] = [
                'ids' => $group['ids'],
                'matrix' => implode('', $group['vectors']),
                'vectors' => null,
            ];
        }

        $this->groups = $groups;
        $this->clusters = count($rows);
        $this->stamp = $stamp;
        $this->readAt = microtime(true);
    }

    /**
     * A query on the cluster table, on the primary when this copy is for
     * placing rows.
     */
    private function table(Connection $connection): Builder
    {
        $query = $connection->table($this->table);

        return $this->write ? $query->useWritePdo() : $query;
    }

    /**
     * The object a copy belongs to: the connection's PDO (its actual
     * database), or the connection itself while it has none.
     */
    private static function owner(Connection $connection, bool $connect = true): ?object
    {
        return VectorLite::database($connection, $connect);
    }
}
