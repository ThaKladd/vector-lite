<?php

namespace ThaKladd\VectorLite\Support;

use Illuminate\Database\Connection;
use ThaKladd\VectorLite\VectorLite;
use WeakMap;

/**
 * The cluster vectors (centroids) of one cluster table, held in this
 * process, to find the clusters closest to a vector without a query per
 * comparison: one C call over all of them with FFI, a PHP loop without.
 * Works the same on every database.
 *
 * It is a copy, so it is checked on every use: a cluster vector only ever
 * changes together with a new cluster row (a split, a rebuild) or by losing
 * it (a cluster retired by a rebuild), so the number of clusters, the
 * number of them with a vector and the highest id tell whether the copy is
 * current. With keys that don't count up (random UUIDs) a split and a
 * deletion in between two uses could leave all three as they were, so a
 * copy is also read again once it is MAX_AGE seconds old.
 *
 * Copies are kept per PDO object - per actual database - not per connection
 * name, so reconnecting to another database never reuses one.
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

    private function __construct(
        private readonly string $table,
        private readonly string $keyName,
        private readonly string $vectorColumn,
        private readonly ?string $fallbackColumn,
    ) {}

    /**
     * @param  string  $vectorColumn  the column of the cluster table with the vector rows are matched to
     * @param  string|null  $fallbackColumn  the column to take a cluster's vector from when it has none in $vectorColumn
     */
    public static function for(Connection $connection, string $table, string $keyName, string $vectorColumn, ?string $fallbackColumn = null): self
    {
        self::$instances ??= new WeakMap;

        $owner = self::owner($connection);
        $key = $table.'|'.$keyName.'|'.$vectorColumn.'|'.$fallbackColumn;
        $indexes = self::$instances[$owner] ?? [];

        if (! isset($indexes[$key])) {
            $indexes[$key] = new self($table, $keyName, $vectorColumn, $fallbackColumn);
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
        $dimension = $bytes >> 2;

        if (VectorLiteFfi::supportsBatch()) {
            // Every cluster vector against the one vector, in a single call.
            return VectorLiteFfi::nearest($group['matrix'], $binaryVector, $dimension)[1];
        }

        $count = count($group['ids']);
        $scores = [];

        if (VectorLiteFfi::isAvailable() || $count * $dimension * 16 > self::MAX_UNPACKED_BYTES) {
            // A C dot product per cluster, or too many floats to keep unpacked.
            foreach (str_split($group['matrix'], $bytes) as $clusterVector) {
                $scores[] = VectorLite::cosineSimilarityBinary($clusterVector, $binaryVector);
            }

            return $scores;
        }

        if ($group['vectors'] === null) {
            $group['vectors'] = [];
            foreach (str_split($group['matrix'], $bytes) as $clusterVector) {
                $group['vectors'][] = array_values(unpack('f*', $clusterVector));
            }
            $this->groups[$bytes]['vectors'] = $group['vectors'];
        }

        $vector = array_values(unpack('f*', $binaryVector));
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
        $grammar = $connection->getQueryGrammar();
        $key = $grammar->wrap($this->keyName);
        $vector = $grammar->wrap($this->vectorColumn);
        if ($this->fallbackColumn !== null) {
            $vector = 'coalesce('.$vector.', '.$grammar->wrap($this->fallbackColumn).')';
        }

        $state = $connection->table($this->table)
            ->selectRaw("count(*) as vl_clusters, count({$vector}) as vl_vectors, max({$key}) as vl_newest")
            ->first();

        $clusters = (int) ($state->vl_clusters ?? 0);
        $stamp = $clusters.':'.($state->vl_vectors ?? '').':'.($state->vl_newest ?? '');
        if ($stamp === $this->stamp && microtime(true) - $this->readAt < self::MAX_AGE) {
            return;
        }

        $groups = [];
        if ($clusters > 0) {
            $rows = $connection->table($this->table)
                ->orderBy($this->keyName)
                ->get([$this->keyName, $connection->raw($vector.' as vl_vector')]);

            foreach ($rows as $row) {
                $vector = $row->vl_vector;
                // A vector is whole 4-byte floats; anything else can't be compared.
                if (! is_string($vector) || $vector === '' || strlen($vector) % 4 !== 0) {
                    continue;
                }

                $bytes = strlen($vector);
                $groups[$bytes]['ids'][] = $row->{$this->keyName};
                $groups[$bytes]['matrix'] = ($groups[$bytes]['matrix'] ?? '').$vector;
                $groups[$bytes]['vectors'] = null;
            }
        }

        $this->groups = $groups;
        $this->clusters = $clusters;
        $this->stamp = $stamp;
        $this->readAt = microtime(true);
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
