<?php

namespace ThaKladd\VectorLite\Enums;

use ThaKladd\VectorLite\Services\EmbeddingService;
use ThaKladd\VectorLite\Support\VectorLiteFfi;
use ThaKladd\VectorLite\VectorLite;

enum ReduceBy: string
{
    case RPM = 'rpm'; // Random Projection Method
    case NEW_EMBEDDING = 'new_embedding'; // Create a new embedding with specified dimensions
    case CHUNKED_AGGREGATION = 'chunked_aggregation'; // Aggregate chunks of the vector into a new one

    /**
     * Identifies a projection matrix cache file written by this class.
     */
    private const MATRIX_CACHE_MAGIC = 'VLRP';

    public function reduceVector(array|string $vectorData, ?int $toDimensions = null): array
    {
        $toDimensions = $toDimensions ?? config('vector-lite.clustering_dimensions');

        return match ($this) {
            self::RPM => $this->reduceByRandomProjection($vectorData, $toDimensions),
            self::CHUNKED_AGGREGATION => $this->reduceByChunkedAggregation($vectorData, $toDimensions),
            self::NEW_EMBEDDING => $this->createNewEmbedding($vectorData, $toDimensions),
        };
    }

    /**
     * Reduces a packed vector, as stored in a vector column - the same
     * result as reduceVector() on its floats, without unpacking it first
     * where that can be avoided (the random projection, with FFI).
     */
    public function reduceBinaryVector(string $binaryVector, ?int $toDimensions = null): array
    {
        $toDimensions = $toDimensions ?? config('vector-lite.clustering_dimensions');

        if ($this === self::RPM) {
            return $this->projectBinary($binaryVector, $toDimensions);
        }

        return $this->reduceVector(VectorLite::binaryVectorToArray($binaryVector), $toDimensions);
    }

    private function reduceByRandomProjection(array $vector, int $toDimensions): array
    {
        if (! array_is_list($vector)) {
            $vector = array_values($vector);
        }

        if (VectorLiteFfi::isAvailable()) {
            return $this->projectBinary(pack('f*', ...$vector), $toDimensions);
        }

        $vectorDimensions = count($vector);
        $reducedVector = [];
        foreach (self::projectionWeights($toDimensions, $vectorDimensions) as $weights) {
            $reducedVector[] = VectorLite::dotProductOfLists($vector, $weights, $vectorDimensions);
        }

        return $reducedVector;
    }

    /**
     * Random projection of a packed vector: one dot product per output
     * dimension, in C when FFI is available.
     */
    private function projectBinary(string $binaryVector, int $toDimensions): array
    {
        $vectorDimensions = strlen($binaryVector) >> 2;
        $library = VectorLiteFfi::handle();

        if ($library === null) {
            return $this->reduceByRandomProjection(VectorLite::binaryVectorToArray($binaryVector), $toDimensions);
        }

        $reducedVector = [];
        foreach (self::projectionMatrix($toDimensions, $vectorDimensions)['rows'] as $row) {
            // @phpstan-ignore-next-line method.notFound
            $reducedVector[] = $library->dot_product($row, $binaryVector, $vectorDimensions);
        }

        return $reducedVector;
    }

    private function reduceByChunkedAggregation(array $vector, int $toDimensions): array
    {
        $vectorDimensions = count($vector);
        $chunkSize = (int) floor($vectorDimensions / $toDimensions);
        $reducedVector = [];

        for ($i = 0; $i < $toDimensions; $i++) {
            $chunk = array_slice($vector, $i * $chunkSize, $chunkSize);
            $reducedVector[] = array_sum($chunk) / max(count($chunk), 1);
        }

        return $reducedVector;
    }

    /**
     * A second, smaller embedding of the same document text, through the same
     * configured endpoint (and document prefix) as the full vector.
     */
    private function createNewEmbedding(string $input, int $toDimensions): array
    {
        $embeddingService = app(EmbeddingService::class);

        return $embeddingService->createEmbedding($input, $toDimensions, EmbeddingInputType::Document);
    }

    /**
     * The rows of the projection matrix as lists of floats, for the PHP path.
     *
     * @return list<list<float>>
     */
    private static function projectionWeights(int $outputDim, int $inputDim): array
    {
        static $weights = [];

        $matrix = self::projectionMatrix($outputDim, $inputDim);

        return $weights[$matrix['path']] ??= array_map(
            static fn (string $row): array => array_values(unpack('f*', $row)),
            $matrix['rows']
        );
    }

    /**
     * The projection matrix for one (input, output) dimension pair, so every
     * vector of that size is projected the same way. A vector of another
     * length (e.g. after switching embedding models) gets its own matrix -
     * never a stale one.
     *
     * The matrix itself lives in storage/app/random_project_{in}_{out}.json,
     * as it always has; that file is what keeps the reduced vectors of a
     * table comparable, so keep it with the database. Parsing it takes
     * milliseconds though, on every request that reduces a vector, so it is
     * read from a packed copy next to it (.bin) that is rebuilt whenever it
     * does not belong to the .json file. A .json file whose shape doesn't
     * match the pair is regenerated rather than used.
     *
     * @return array{path: string, rows: list<string>} the rows as packed floats
     */
    private static function projectionMatrix(int $outputDim, int $inputDim): array
    {
        static $matrices = [];

        $filePath = storage_path("app/random_project_{$inputDim}_{$outputDim}.json");

        if (isset($matrices[$filePath])) {
            return $matrices[$filePath];
        }

        $cachePath = substr($filePath, 0, -5).'.bin';

        // The common case: the packed copy belongs to the .json file.
        $rows = is_file($filePath) ? self::readMatrixCache($cachePath, $filePath, $outputDim, $inputDim) : null;
        if ($rows !== null) {
            return $matrices[$filePath] = ['path' => $filePath, 'rows' => $rows];
        }

        // Making the matrix or its packed copy: one process at a time, so
        // that two that start at once end up with one and the same matrix,
        // and the packed copy is always made from the one in the .json file.
        $lock = @fopen($filePath.'.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }

        try {
            return $matrices[$filePath] = ['path' => $filePath, 'rows' => self::loadOrCreateMatrix($filePath, $cachePath, $outputDim, $inputDim)];
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * The rows of the matrix, packed: from the .json file when it has the
     * right shape, a new random one otherwise. Writes the packed copy.
     *
     * @return list<string>
     */
    private static function loadOrCreateMatrix(string $filePath, string $cachePath, int $outputDim, int $inputDim): array
    {
        $rowBytes = $inputDim * 4;

        if (is_file($filePath)) {
            // Made by another process while this one waited for the lock?
            $rows = self::readMatrixCache($cachePath, $filePath, $outputDim, $inputDim);
            if ($rows !== null) {
                return $rows;
            }

            $matrix = json_decode((string) file_get_contents($filePath), true);
            if (self::matrixHasShape($matrix, $outputDim, $inputDim)) {
                $packed = self::packMatrix($matrix);
                self::writeMatrixCache($cachePath, $filePath, $outputDim, $inputDim, $packed);

                return str_split($packed, $rowBytes);
            }
        }

        $matrix = [];
        for ($i = 0; $i < $outputDim; $i++) {
            $row = [];
            for ($j = 0; $j < $inputDim; $j++) {
                // Uniformly sampled from [-1, 1]
                $row[] = mt_rand() / mt_getrandmax() * 2 - 1;
            }
            $matrix[] = $row;
        }

        // Whole or not at all: a process reading it never sees half a file.
        // Without it every process would project with a matrix of its own.
        if (! self::writeAtomically($filePath, (string) json_encode($matrix))) {
            throw new \RuntimeException("VectorLite: could not write the projection matrix to {$filePath} - the folder must be writable.");
        }

        $packed = self::packMatrix($matrix);
        self::writeMatrixCache($cachePath, $filePath, $outputDim, $inputDim, $packed);

        return str_split($packed, $rowBytes);
    }

    /**
     * Writes a file by renaming a complete copy over it.
     */
    private static function writeAtomically(string $path, string $contents): bool
    {
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($temporary, $contents) === false) {
            return false;
        }

        if (! @rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    /**
     * @param  array<int, array<int, float|int>>  $matrix
     */
    private static function packMatrix(array $matrix): string
    {
        $packed = '';
        foreach ($matrix as $row) {
            $packed .= pack('f*', ...$row);
        }

        return $packed;
    }

    /**
     * The packed copy of a matrix, if it was made from this very .json file
     * (same size and modification time) and has the right shape.
     *
     * @return list<string>|null
     */
    private static function readMatrixCache(string $cachePath, string $filePath, int $outputDim, int $inputDim): ?array
    {
        if (! is_file($cachePath)) {
            return null;
        }

        clearstatcache(true, $filePath);
        $contents = @file_get_contents($cachePath);
        $header = self::matrixCacheHeader($filePath, $outputDim, $inputDim);
        if ($contents === false || $header === null || ! str_starts_with($contents, $header)) {
            return null;
        }

        $packed = substr($contents, strlen($header));
        if (strlen($packed) !== $outputDim * $inputDim * 4) {
            return null;
        }

        return str_split($packed, $inputDim * 4);
    }

    private static function writeMatrixCache(string $cachePath, string $filePath, int $outputDim, int $inputDim, string $packed): void
    {
        clearstatcache(true, $filePath);
        $header = self::matrixCacheHeader($filePath, $outputDim, $inputDim);
        if ($header !== null) {
            // Only a cache: a read-only storage folder must not break anything.
            self::writeAtomically($cachePath, $header.$packed);
        }
    }

    private static function matrixCacheHeader(string $filePath, int $outputDim, int $inputDim): ?string
    {
        $size = @filesize($filePath);
        $modified = @filemtime($filePath);
        if ($size === false || $modified === false) {
            return null;
        }

        return self::MATRIX_CACHE_MAGIC.pack('VVPP', $outputDim, $inputDim, $size, $modified);
    }

    private static function matrixHasShape(mixed $matrix, int $rows, int $columns): bool
    {
        if (! is_array($matrix) || count($matrix) !== $rows) {
            return false;
        }

        foreach ($matrix as $row) {
            if (! is_array($row) || count($row) !== $columns) {
                return false;
            }
        }

        return true;
    }
}
