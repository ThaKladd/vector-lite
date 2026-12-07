<?php

namespace ThaKladd\VectorLite\Support;

use ThaKladd\VectorLite\VectorLite;

/**
 * The clustering maths behind vector-lite's clusters, on normalized vectors
 * (spherical k-means: similarity is the dot product, a centroid is the
 * normalized mean of its vectors).
 *
 * Two jobs:
 *  - split(): cut one full cluster in two.
 *  - train()/assign(): find the centroids for a whole table at once, then
 *    tell which centroid every vector belongs to (VectorLite::rebuildClusters()).
 *
 * With the FFI library both are k-means in C. Without it, a k-means over a
 * whole table in PHP would compare every vector with every centroid, over
 * and over - minutes for 100,000 vectors - so the PHP path cuts the
 * vectors in two again and again instead (a tree of 2-means splits, a few
 * comparisons per vector), then lets every vector move to a better centroid
 * among the few closest to its own. Slightly less tight clusters, in a
 * fraction of the time.
 *
 * Nothing here is random: the same vectors always give the same clusters.
 *
 * @internal
 */
class KMeans
{
    private const SPLIT_ITERATIONS = 6;

    private const TRAIN_ITERATIONS = 10;

    /**
     * How many of the closest centroids a vector is compared with when it
     * may move (PHP path).
     */
    private const NEIGHBOURS = 32;

    private const REFINE_ROUNDS = 3;

    /**
     * The smallest part of a cluster either half gets when it is cut in two.
     */
    private const MIN_SHARE = 0.25;

    /**
     * The most memory the sample that train() works on may take.
     */
    private const SAMPLE_MEMORY = 67108864;

    private int $dimension;

    private int $count = 0;

    /**
     * FFI path: the centroids, packed and concatenated.
     */
    private string $matrix = '';

    /**
     * PHP path: the centroids as lists of floats.
     *
     * @var list<array<int, float>>
     */
    private array $centroids = [];

    /**
     * PHP path: the tree of splits. A node is [direction, left, right]: a
     * vector goes left when its dot product with the direction is >= 0.
     * A child >= 0 is another node, a child < 0 is centroid (-child - 1).
     *
     * @var list<array{0: list<float>, 1: int, 2: int}>
     */
    private array $tree = [];

    /**
     * PHP path: per centroid, the centroids closest to it (itself first).
     *
     * @var list<list<int>>
     */
    private array $neighbours = [];

    private function __construct(int $dimension)
    {
        $this->dimension = $dimension;
    }

    /**
     * Cuts a set of packed vectors (all of the same length) in two, where
     * the vectors themselves fall apart (2-means) - but never more lopsided
     * than MIN_SHARE: a cluster that was cut into 499 and 2 would be full
     * again two rows later.
     *
     * @param  list<string>  $vectors
     * @return array{0: list<int>, 1: list<int>, 2: string, 3: string, 4: list<float>}
     *                                                                                 the positions of the vectors in each half, the centroid of each half
     *                                                                                 (packed), and the similarity of every vector to its own centroid
     */
    public static function split(array $vectors): array
    {
        $count = count($vectors);
        $dimension = strlen($vectors[0] ?? '') >> 2;

        if ($count < 2) {
            return [array_keys($vectors), [], $vectors[0] ?? '', $vectors[0] ?? '', array_fill(0, $count, 1.0)];
        }

        return VectorLiteFfi::supportsBatch()
            ? self::splitNative($vectors, $dimension)
            : self::splitInPhp($vectors, $dimension);
    }

    /**
     * Which side every vector goes to, from how much closer it is to the
     * first centroid than to the second ($margins, by position): the first
     * side for those that are, but at least MIN_SHARE of them on each side.
     *
     * @param  list<float>  $margins
     * @return array{0: list<int>, 1: list<int>} the positions on the first and on the second side
     */
    private static function sides(array $margins): array
    {
        $count = count($margins);
        $least = max(1, (int) floor($count * self::MIN_SHARE));

        // Closest to the first centroid first; equal ones stay in order.
        arsort($margins);
        $ordered = array_keys($margins);

        $first = 0;
        foreach ($margins as $margin) {
            if ($margin < 0) {
                break;
            }
            $first++;
        }
        $first = max($least, min($count - $least, $first));

        $left = array_slice($ordered, 0, $first);
        $right = array_slice($ordered, $first);
        sort($left);
        sort($right);

        return [$left, $right];
    }

    /**
     * @param  list<string>  $vectors
     * @return array{0: list<int>, 1: list<int>, 2: string, 3: string, 4: list<float>}
     */
    private static function splitInPhp(array $vectors, int $dimension): array
    {
        $points = [];
        foreach ($vectors as $vector) {
            $points[] = array_values(unpack('f*', $vector) ?: []);
        }

        [, , $centroidLeft, $centroidRight] = self::bisect($points, array_keys($points), $dimension);

        $direction = [];
        for ($i = 0; $i < $dimension; $i++) {
            $direction[] = $centroidLeft[$i] - $centroidRight[$i];
        }

        $margins = [];
        foreach ($points as $point) {
            $margins[] = VectorLite::dotProductOfLists($point, $direction, $dimension);
        }

        [$left, $right] = self::sides($margins);
        $centroidLeft = self::mean($points, $left, $dimension);
        $centroidRight = self::mean($points, $right, $dimension);

        $similarities = [];
        foreach ($left as $position) {
            $similarities[$position] = VectorLite::dotProductOfLists($points[$position], $centroidLeft, $dimension);
        }
        foreach ($right as $position) {
            $similarities[$position] = VectorLite::dotProductOfLists($points[$position], $centroidRight, $dimension);
        }
        ksort($similarities);

        return [$left, $right, pack('f*', ...$centroidLeft), pack('f*', ...$centroidRight), array_values($similarities)];
    }

    /**
     * Finds $clusters centroids for the given packed vectors (a sample of
     * the table is enough).
     *
     * @param  list<string>  $vectors  all of the same length
     */
    public static function train(array $vectors, int $clusters): self
    {
        $dimension = strlen($vectors[0] ?? '') >> 2;
        $count = count($vectors);
        $clusters = max(1, min($clusters, $count));
        $model = new self($dimension);

        if ($count === 0) {
            return $model;
        }

        if (VectorLiteFfi::supportsBatch()) {
            $model->trainNative($vectors, $clusters);
        } else {
            $model->trainTree($vectors, $clusters);
        }

        return $model;
    }

    /**
     * How many vectors (of $bytes each) train() wants for this many clusters:
     * enough to place every centroid well, few enough to stay fast - and to
     * fit in memory - on a big table. The memory wins: with more clusters
     * than fit, train() finds fewer, and the rebuild cuts the clusters that
     * get too big afterwards.
     */
    public static function sampleSize(int $clusters, int $bytes): int
    {
        if (VectorLiteFfi::supportsBatch()) {
            $wanted = max(10000, $clusters * 40);
            // Each vector is held as a string, and once more in the batch for C.
            $each = $bytes * 2;
        } else {
            $wanted = max(5000, $clusters * 20);
            // Each vector is held unpacked: 16 bytes a float.
            $each = ($bytes >> 2) * 16 + 128;
        }

        return max(1, min($wanted, intdiv(self::SAMPLE_MEMORY, max(1, $each))));
    }

    /**
     * The number of centroids found: about the number asked for (the PHP
     * path may give a few more), 0 when there was nothing to train on.
     */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * A centroid as a packed vector.
     */
    public function centroid(int $index): string
    {
        if ($this->matrix !== '') {
            return substr($this->matrix, $index * $this->dimension * 4, $this->dimension * 4);
        }

        return pack('f*', ...$this->centroids[$index]);
    }

    /**
     * The centroid of each packed vector, and how similar it is to it.
     *
     * @param  list<string>  $vectors
     * @return array{0: list<int>, 1: list<float>}
     */
    public function assign(array $vectors): array
    {
        if ($vectors === [] || $this->count === 0) {
            return [[], []];
        }

        if ($this->matrix !== '') {
            return VectorLiteFfi::nearest(implode('', $vectors), $this->matrix, $this->dimension);
        }

        $dimension = $this->dimension;
        $indexes = [];
        $similarities = [];

        foreach ($vectors as $vector) {
            $point = array_values(unpack('f*', $vector) ?: []);

            // Down the tree to a first centroid...
            $node = $this->tree === [] ? -1 : 0;
            while ($node >= 0) {
                $branch = $this->tree[$node];
                $node = VectorLite::dotProductOfLists($point, $branch[0], $dimension) >= 0 ? $branch[1] : $branch[2];
            }

            // ...then the best of the centroids around it.
            $best = -$node - 1;
            $bestSimilarity = -INF;
            foreach ($this->neighbours[$best] as $candidate) {
                $similarity = VectorLite::dotProductOfLists($point, $this->centroids[$candidate], $dimension);
                if ($similarity > $bestSimilarity) {
                    $bestSimilarity = $similarity;
                    $best = $candidate;
                }
            }

            $indexes[] = $best;
            $similarities[] = $bestSimilarity;
        }

        return [$indexes, $similarities];
    }

    /**
     * @param  list<string>  $vectors
     */
    private function trainNative(array $vectors, int $clusters): void
    {
        $count = count($vectors);

        // Evenly spread over the sample: no randomness, and vectors that
        // arrived together (and are often alike) don't all seed one corner.
        $seeds = '';
        for ($index = 0; $index < $clusters; $index++) {
            $seeds .= $vectors[intdiv($index * $count, $clusters)];
        }

        // Keep the work bounded: fewer rounds when there is a lot to compare.
        $iterations = (int) max(4, min(self::TRAIN_ITERATIONS, intdiv(600000000, max(1, $count * $clusters))));
        $result = VectorLiteFfi::kmeans(implode('', $vectors), $seeds, $this->dimension, $iterations);

        // A centroid no vector chose is of no use to anyone.
        $bytes = $this->dimension * 4;
        $matrix = '';
        $kept = 0;
        foreach ($result['counts'] as $index => $members) {
            if ($members > 0) {
                $matrix .= substr($result['centroids'], $index * $bytes, $bytes);
                $kept++;
            }
        }

        $this->matrix = $matrix;
        $this->count = $kept;
    }

    /**
     * @param  list<string>  $vectors
     */
    private function trainTree(array $vectors, int $clusters): void
    {
        $dimension = $this->dimension;
        $count = count($vectors);

        $points = [];
        foreach ($vectors as $vector) {
            $points[] = array_values(unpack('f*', $vector) ?: []);
        }

        // Keep cutting groups in two until none is larger than this. The cuts
        // are rarely even, so groups end up at about 70% of it on average -
        // which makes about $clusters of them.
        $leafSize = max(1, (int) ceil($count / max(1.0, $clusters * 0.7)));
        $assignment = array_fill(0, $count, 0);
        $centroids = [];
        $tree = [];

        // [the group's points, where its node or centroid goes: [parent node, side]]
        $pending = [[array_keys($points), null]];
        while ($pending !== []) {
            [$keys, $slot] = array_pop($pending);

            if (count($keys) <= $leafSize) {
                $index = count($centroids);
                $centroids[] = self::mean($points, $keys, $dimension);
                foreach ($keys as $key) {
                    $assignment[$key] = $index;
                }
                if ($slot !== null) {
                    $tree[$slot[0]][$slot[1]] = -$index - 1;
                }

                continue;
            }

            [$left, $right, $centroidLeft, $centroidRight] = self::bisect($points, $keys, $dimension);

            $direction = [];
            for ($i = 0; $i < $dimension; $i++) {
                $direction[] = $centroidLeft[$i] - $centroidRight[$i];
            }

            $node = count($tree);
            $tree[] = [$direction, 0, 0];
            if ($slot !== null) {
                $tree[$slot[0]][$slot[1]] = $node;
            }

            $pending[] = [$right, [$node, 2]];
            $pending[] = [$left, [$node, 1]];
        }

        // Let every vector move to the best centroid near its own, and the
        // centroids follow: repairs what the straight cuts separated.
        $total = count($centroids);
        $neighbours = self::neighbours($centroids, $dimension);
        for ($round = 0; $round < self::REFINE_ROUNDS && $total > 1; $round++) {
            $members = [];
            $moved = 0;

            foreach ($points as $key => $point) {
                $current = $assignment[$key];
                $best = $current;
                $bestSimilarity = -INF;
                foreach ($neighbours[$current] as $candidate) {
                    $similarity = VectorLite::dotProductOfLists($point, $centroids[$candidate], $dimension);
                    if ($similarity > $bestSimilarity) {
                        $bestSimilarity = $similarity;
                        $best = $candidate;
                    }
                }

                if ($best !== $current) {
                    $assignment[$key] = $best;
                    $moved++;
                }
                $members[$best][] = $key;
            }

            if ($moved === 0) {
                break;
            }

            // A centroid that lost all its vectors stays where it was.
            foreach ($members as $index => $keys) {
                $centroids[$index] = self::mean($points, $keys, $dimension);
            }
        }

        $this->centroids = $centroids;
        /** @var list<array{0: list<float>, 1: int, 2: int}> $tree a node's sides are only ever set to node or leaf numbers */
        $this->tree = $tree;
        $this->neighbours = $total > 1 ? self::neighbours($centroids, $dimension) : [[0]];
        $this->count = $total;
    }

    /**
     * Cuts the listed points in two with 2-means.
     *
     * @param  array<int, list<float>>  $points
     * @param  list<int>  $keys  which of the points
     * @return array{0: list<int>, 1: list<int>, 2: array<int, float>, 3: array<int, float>} the keys and the centroid of each half
     */
    private static function bisect(array $points, array $keys, int $dimension): array
    {
        $count = count($keys);
        if ($count < 2) {
            $centroid = self::mean($points, $keys, $dimension);

            return [$keys, [], $centroid, $centroid];
        }

        // Start from two vectors far apart: the one least like the group as
        // a whole, and the one least like that one.
        $total = array_fill(0, $dimension, 0.0);
        foreach ($keys as $key) {
            $point = $points[$key];
            for ($i = 0; $i < $dimension; $i++) {
                $total[$i] += $point[$i];
            }
        }

        $centroidLeft = $points[self::leastSimilar($points, $keys, $total, $dimension)];
        $centroidRight = $points[self::leastSimilar($points, $keys, $centroidLeft, $dimension)];

        $left = [];
        $previousLeft = null;
        for ($iteration = 0; $iteration <= self::SPLIT_ITERATIONS; $iteration++) {
            // One dot product per vector says which centroid is closer.
            $direction = [];
            for ($i = 0; $i < $dimension; $i++) {
                $direction[] = $centroidLeft[$i] - $centroidRight[$i];
            }

            $left = [];
            $sumLeft = array_fill(0, $dimension, 0.0);
            foreach ($keys as $key) {
                $point = $points[$key];
                if (VectorLite::dotProductOfLists($point, $direction, $dimension) >= 0) {
                    $left[] = $key;
                    for ($i = 0; $i < $dimension; $i++) {
                        $sumLeft[$i] += $point[$i];
                    }
                }
            }

            $leftCount = count($left);
            if ($leftCount === 0 || $leftCount === $count || $left === $previousLeft) {
                break;
            }
            $previousLeft = $left;

            $sumRight = [];
            for ($i = 0; $i < $dimension; $i++) {
                $sumRight[] = $total[$i] - $sumLeft[$i];
            }

            $nextLeft = self::normalized($sumLeft, $dimension);
            $nextRight = self::normalized($sumRight, $dimension);
            if ($nextLeft === null || $nextRight === null) {
                break;
            }
            $centroidLeft = $nextLeft;
            $centroidRight = $nextRight;
        }

        $leftCount = count($left);
        if ($leftCount === 0 || $leftCount === $count) {
            // All on one side (identical vectors, say): cut in half.
            $left = array_slice($keys, 0, intdiv($count, 2));
        }

        $right = array_keys(array_diff_key(array_flip($keys), array_flip($left)));

        return [$left, $right, self::mean($points, $left, $dimension), self::mean($points, $right, $dimension)];
    }

    /**
     * The same cut in C.
     *
     * @param  list<string>  $vectors
     * @return array{0: list<int>, 1: list<int>, 2: string, 3: string, 4: list<float>}
     */
    private static function splitNative(array $vectors, int $dimension): array
    {
        $bytes = $dimension * 4;
        $points = implode('', $vectors);

        // One round with a single centroid gives every vector's similarity to
        // the centroid of them all; then the two starting vectors as in bisect().
        $first = self::lowest(VectorLiteFfi::kmeans($points, $vectors[0], $dimension, 1)['similarity']);
        $second = self::lowest(VectorLiteFfi::nearest($points, $vectors[$first], $dimension)[1]);

        $centroids = VectorLiteFfi::kmeans($points, $vectors[$first].$vectors[$second], $dimension, self::SPLIT_ITERATIONS + 1)['centroids'];

        $toFirst = VectorLiteFfi::nearest($points, substr($centroids, 0, $bytes), $dimension)[1];
        $toSecond = VectorLiteFfi::nearest($points, substr($centroids, $bytes, $bytes), $dimension)[1];

        $margins = [];
        foreach ($toFirst as $position => $similarity) {
            $margins[] = $similarity - $toSecond[$position];
        }

        [$left, $right] = self::sides($margins);

        // The exact centroid of each side, and how close its vectors are to it.
        $similarities = [];
        $centroid = [];
        foreach ([$left, $right] as $side => $positions) {
            $members = '';
            foreach ($positions as $position) {
                $members .= $vectors[$position];
            }

            $result = VectorLiteFfi::kmeans($members, $vectors[$positions[0]], $dimension, 1);
            $centroid[$side] = $result['centroids'];
            foreach ($positions as $index => $position) {
                $similarities[$position] = $result['similarity'][$index];
            }
        }
        ksort($similarities);

        return [$left, $right, $centroid[0], $centroid[1], array_values($similarities)];
    }

    /**
     * @param  list<float>  $values
     */
    private static function lowest(array $values): int
    {
        $lowest = 0;
        foreach ($values as $position => $value) {
            if ($value < $values[$lowest]) {
                $lowest = $position;
            }
        }

        return $lowest;
    }

    /**
     * @param  array<int, list<float>>  $points
     * @param  list<int>  $keys
     * @param  array<int, float>  $reference
     */
    private static function leastSimilar(array $points, array $keys, array $reference, int $dimension): int
    {
        $least = $keys[0];
        $leastSimilarity = INF;
        foreach ($keys as $key) {
            $similarity = VectorLite::dotProductOfLists($points[$key], $reference, $dimension);
            if ($similarity < $leastSimilarity) {
                $leastSimilarity = $similarity;
                $least = $key;
            }
        }

        return $least;
    }

    /**
     * The normalized mean of the listed points.
     *
     * @param  array<int, list<float>>  $points
     * @param  list<int>  $keys
     * @return array<int, float>
     */
    private static function mean(array $points, array $keys, int $dimension): array
    {
        $sum = array_fill(0, $dimension, 0.0);
        foreach ($keys as $key) {
            $point = $points[$key];
            for ($i = 0; $i < $dimension; $i++) {
                $sum[$i] += $point[$i];
            }
        }

        return self::normalized($sum, $dimension) ?? ($keys === [] ? $sum : $points[$keys[0]]);
    }

    /**
     * @param  array<int, float>  $vector
     * @return array<int, float>|null null for a vector without a direction
     */
    private static function normalized(array $vector, int $dimension): ?array
    {
        $norm = sqrt(VectorLite::dotProductOfLists($vector, $vector, $dimension));
        if (! ($norm > 0.0) || ! is_finite($norm)) {
            return null;
        }

        $inverse = 1.0 / $norm;
        for ($i = 0; $i < $dimension; $i++) {
            $vector[$i] *= $inverse;
        }

        return $vector;
    }

    /**
     * Per centroid, the centroids closest to it, itself first.
     *
     * @param  list<array<int, float>>  $centroids
     * @return list<list<int>>
     */
    private static function neighbours(array $centroids, int $dimension): array
    {
        $keep = min(self::NEIGHBOURS, count($centroids));

        $neighbours = [];
        foreach ($centroids as $index => $centroid) {
            $similarities = [];
            foreach ($centroids as $other => $otherCentroid) {
                $similarities[$other] = $index === $other
                    ? INF
                    : VectorLite::dotProductOfLists($centroid, $otherCentroid, $dimension);
            }

            arsort($similarities);
            $neighbours[] = array_slice(array_keys($similarities), 0, $keep);
        }

        return $neighbours;
    }
}
