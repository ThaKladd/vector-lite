<?php

namespace ThaKladd\VectorLite\Support;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Optional native math through PHP's FFI extension: the dot product behind
 * COSIM/COSIM_CACHE and every PHP cosineSimilarity* variant, and the batch
 * helpers (nearest centroid, k-means) that make building clusters fast.
 *
 * On by default ("vector-lite.ffi.enabled"), and used whenever it can be:
 * when the "ffi" extension is loaded, php.ini's "ffi.enable" allows it, and
 * a library exists for the platform. Otherwise everything silently runs in
 * PHP - status() says which, and why.
 *
 * vector-lite ships prebuilt libraries (built from resources/c/dot_product.c)
 * for Linux x86_64/aarch64 and Windows x86_64 under resources/c/lib/ - these
 * are picked automatically for the running OS/architecture, so nothing needs
 * to be compiled to use this on those platforms. "library_path" only needs
 * to be set to override that (e.g. a custom build, or an unsupported
 * platform such as macOS). A library that only has dot_product() - one
 * built from the 0.5 source - is still used for the dot product; clustering
 * then runs in PHP.
 *
 * "ffi.enable" defaults to "preload": FFI works on the command line, but in
 * a web request only for libraries loaded by an opcache.preload script.
 * preload() is that script's one call. Without it (and without
 * ffi.enable=true) web requests use the PHP implementation.
 *
 * Availability is resolved lazily and memoized until reset(), which
 * VectorLiteConfig calls when the "vector-lite" config changes.
 */
class VectorLiteFfi
{
    /**
     * The name the library is preloaded under - see preload().
     */
    public const SCOPE = 'VECTOR_LITE';

    /**
     * The largest number C's "int" holds: the most floats in a vector, and
     * vectors in a batch, that can be handed over.
     */
    private const C_INT_MAX = 2147483647;

    private const DOT_PRODUCT_CDEF = 'float dot_product(const char *vector_a, const char *vector_b, int dimension);';

    private const BATCH_CDEF = '
        void vl_nearest(const char *points, int count, const char *centroids, int k, int dimension, int *out_index, float *out_similarity);
        int vl_kmeans(const char *points, int count, int dimension, char *centroids, int k, int iterations, int *out_index, float *out_similarity, float *scratch, int *counts);
        int vl_version(void);
    ';

    /**
     * The loaded library, or null when FFI can't be used. Only meaningful
     * once $resolved is true. Public so the per-row similarity functions can
     * read it without a method call - use handle() everywhere else.
     *
     * @internal
     */
    public static ?\FFI $library = null;

    /**
     * @internal
     */
    public static bool $resolved = false;

    private static bool $batch = false;

    private static ?string $source = null;

    private static ?string $reason = null;

    /**
     * Whether the dot product runs in C.
     */
    public static function isAvailable(): bool
    {
        return (self::$resolved ? self::$library : self::handle()) !== null;
    }

    /**
     * Whether the loaded library also has the batch helpers used for
     * clustering (vl_nearest/vl_kmeans). False for a library built from the
     * 0.5 source, which only has dot_product().
     */
    public static function supportsBatch(): bool
    {
        return self::isAvailable() && self::$batch;
    }

    /**
     * The loaded library, or null when FFI can't be used.
     */
    public static function handle(): ?\FFI
    {
        if (! self::$resolved) {
            self::resolve();
        }

        return self::$library;
    }

    /**
     * The library to use: "vector-lite.ffi.library_path", or the one shipped
     * for this platform. Null when there is none. Whether FFI can load it
     * is another matter: the SQLite extension doesn't need FFI.
     */
    public static function libraryPath(): ?string
    {
        $configured = config('vector-lite.ffi.library_path');
        if (is_string($configured) && $configured !== '') {
            return is_file($configured) ? $configured : null;
        }

        return self::defaultLibraryPath();
    }

    /**
     * The prebuilt library shipped for the running OS/architecture, if any.
     * Covers Linux (x86_64/aarch64 - the library links against nothing, so
     * it runs the same under glibc or musl) and Windows x86_64. macOS has no
     * shipped binary yet: compile resources/c/dot_product.c yourself and set
     * "vector-lite.ffi.library_path" to use it there.
     */
    public static function defaultLibraryPath(): ?string
    {
        $platform = match (PHP_OS_FAMILY) {
            'Windows' => 'windows',
            'Linux' => 'linux',
            default => null,
        };

        $arch = match (strtolower(php_uname('m'))) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };

        if ($platform === null || $arch === null) {
            return null;
        }

        $extension = $platform === 'windows' ? 'dll' : 'so';
        $path = dirname(__DIR__, 2)."/resources/c/lib/{$platform}-{$arch}/dot_product.{$extension}";

        return is_file($path) ? $path : null;
    }

    /**
     * Dot product of two equal-length, packed ('f*') float vectors, computed
     * in C via the loaded library. Only call this when isAvailable() is true.
     *
     * @throws InvalidArgumentException for vectors of different lengths, or that are not whole floats
     */
    public static function dotProduct(string $binaryVectorA, string $binaryVectorB): float
    {
        $library = self::$resolved ? self::$library : self::handle();
        if ($library === null) {
            throw new RuntimeException('VectorLite: FFI dot product is not available. Check the "vector-lite.ffi" config and that the "ffi" extension plus the compiled library are present.');
        }

        // C reads as many floats from both as the length says: never past the end of either.
        $bytes = strlen($binaryVectorA);
        if ($bytes !== strlen($binaryVectorB) || $bytes % 4 !== 0 || ($bytes >> 2) > self::C_INT_MAX) {
            throw new InvalidArgumentException(sprintf(
                'VectorLite: a dot product needs two packed vectors of the same number of floats, got %d and %d bytes.',
                $bytes,
                strlen($binaryVectorB)
            ));
        }

        // dot_product() is defined by the CDEF string at runtime, not on the FFI class itself.
        // @phpstan-ignore-next-line method.notFound
        return (float) $library->dot_product($binaryVectorA, $binaryVectorB, $bytes >> 2);
    }

    /**
     * Checks a batch of packed vectors of $dimension floats each, before C
     * reads it: how many vectors it holds.
     *
     * @throws InvalidArgumentException
     */
    private static function batchSize(string $vectors, int $dimension, string $name): int
    {
        if ($dimension < 1 || $dimension > self::C_INT_MAX) {
            throw new InvalidArgumentException('VectorLite: a vector has 1 to '.self::C_INT_MAX." floats, not {$dimension}.");
        }

        $bytes = strlen($vectors);
        $size = $dimension * 4;
        if ($bytes % $size !== 0 || intdiv($bytes, $size) > self::C_INT_MAX) {
            throw new InvalidArgumentException("VectorLite: {$name} ({$bytes} bytes) is not a whole number of vectors of {$dimension} floats.");
        }

        return intdiv($bytes, $size);
    }

    /**
     * For every vector in $points (packed vectors of $dimension floats,
     * concatenated), the index of its closest centroid in $centroids (same
     * layout) and the similarity to it. Only call when supportsBatch().
     *
     * @return array{0: list<int>, 1: list<float>} the indexes and the similarities, in the order of $points
     */
    public static function nearest(string $points, string $centroids, int $dimension): array
    {
        $library = self::batchLibrary();
        $count = self::batchSize($points, $dimension, 'the points');
        $k = self::batchSize($centroids, $dimension, 'the centroids');
        if ($count < 1 || $k < 1) {
            return [[], []];
        }

        $indexes = $library->new("int[{$count}]");
        $similarities = $library->new("float[{$count}]");

        // @phpstan-ignore-next-line method.notFound
        $library->vl_nearest($points, $count, $centroids, $k, $dimension, $indexes, $similarities);

        return [
            array_values(unpack('l*', \FFI::string($indexes, $count * 4)) ?: []),
            array_values(unpack('f*', \FFI::string($similarities, $count * 4)) ?: []),
        ];
    }

    /**
     * Spherical k-means over $points, starting from $centroids (both packed
     * vectors of $dimension floats, concatenated). Only call when
     * supportsBatch().
     *
     * @return array{centroids: string, assignment: list<int>, similarity: list<float>, counts: list<int>}
     *                                                                                                     the moved centroids (same layout), and per vector its centroid index
     *                                                                                                     and similarity to it, and per centroid how many vectors it got
     */
    public static function kmeans(string $points, string $centroids, int $dimension, int $iterations): array
    {
        $library = self::batchLibrary();
        $count = self::batchSize($points, $dimension, 'the points');
        $k = self::batchSize($centroids, $dimension, 'the centroids');
        $size = $dimension * 4;
        if ($count < 1 || $k < 1) {
            return ['centroids' => $centroids, 'assignment' => [], 'similarity' => [], 'counts' => array_fill(0, $k, 0)];
        }

        // The centroids are written to, so they need a buffer of their own -
        // a PHP string must never be modified through a pointer.
        $bytes = strlen($centroids); // $k * $size: batchSize() checked it is whole vectors
        $centroidBuffer = $library->new("char[{$bytes}]");
        \FFI::memcpy($centroidBuffer, $centroids, $bytes);

        $indexes = $library->new("int[{$count}]");
        $similarities = $library->new("float[{$count}]");
        $scratch = $library->new('float['.($k * $dimension).']');
        $counts = $library->new("int[{$k}]");

        // @phpstan-ignore-next-line method.notFound
        $library->vl_kmeans($points, $count, $dimension, $centroidBuffer, $k, $iterations, $indexes, $similarities, $scratch, $counts);

        return [
            'centroids' => \FFI::string($centroidBuffer, $bytes),
            'assignment' => array_values(unpack('l*', \FFI::string($indexes, $count * 4)) ?: []),
            'similarity' => array_values(unpack('f*', \FFI::string($similarities, $count * 4)) ?: []),
            'counts' => array_values(unpack('l*', \FFI::string($counts, $k * 4)) ?: []),
        ];
    }

    /**
     * Loads the library under SCOPE, for use from an opcache.preload script:
     *
     *     require __DIR__.'/vendor/autoload.php';
     *     \ThaKladd\VectorLite\Support\VectorLiteFfi::preload();
     *
     * With php.ini's default "ffi.enable=preload", that is what lets web
     * requests (PHP-FPM) use FFI: a library can then only be loaded while
     * preloading. Without a preload script, set "ffi.enable=true" instead.
     *
     * @param  string|null  $libraryPath  defaults to the library shipped for this platform
     * @return bool whether the library was loaded
     */
    public static function preload(?string $libraryPath = null): bool
    {
        $libraryPath ??= self::defaultLibraryPath();
        if (! extension_loaded('ffi') || empty($libraryPath) || ! is_file($libraryPath)) {
            return false;
        }

        // FFI::load() takes the scope and the library from the header itself.
        foreach ([self::DOT_PRODUCT_CDEF.self::BATCH_CDEF, self::DOT_PRODUCT_CDEF] as $declarations) {
            $header = tempnam(sys_get_temp_dir(), 'vector-lite-ffi');
            if ($header === false) {
                return false;
            }

            try {
                file_put_contents($header, sprintf(
                    "#define FFI_SCOPE \"%s\"\n#define FFI_LIB \"%s\"\n%s\n",
                    self::SCOPE,
                    addcslashes($libraryPath, '"\\'),
                    $declarations
                ));

                if (\FFI::load($header) !== null) {
                    return true;
                }
            } catch (Throwable) {
                // An older library without the batch helpers: try the dot product alone.
            } finally {
                @unlink($header);
            }
        }

        return false;
    }

    /**
     * What vector-lite found, for `php artisan vector-lite:status` and bug reports.
     *
     * @return array{enabled: bool, extension: bool, ini: string, library: ?string, available: bool, batch: bool, version: ?int, reason: ?string}
     */
    public static function status(): array
    {
        $available = self::isAvailable();
        $version = null;
        if ($available && self::$batch) {
            try {
                // @phpstan-ignore-next-line method.notFound
                $version = (int) self::$library->vl_version();
            } catch (Throwable) {
                $version = null;
            }
        }

        return [
            'enabled' => (bool) config('vector-lite.ffi.enabled', true),
            'extension' => extension_loaded('ffi'),
            'ini' => (string) ini_get('ffi.enable'),
            'library' => self::$source,
            'available' => $available,
            'batch' => $available && self::$batch,
            'version' => $version,
            'reason' => $available ? null : self::$reason,
        ];
    }

    /**
     * Forget the memoized availability/instance, e.g. between tests that
     * toggle "vector-lite.ffi.*" config values.
     */
    public static function reset(): void
    {
        self::$library = null;
        self::$resolved = false;
        self::$batch = false;
        self::$source = null;
        self::$reason = null;
    }

    private static function batchLibrary(): \FFI
    {
        $library = self::handle();
        if ($library === null || ! self::$batch) {
            throw new RuntimeException('VectorLite: the FFI batch helpers are not available. Check VectorLiteFfi::supportsBatch() first.');
        }

        return $library;
    }

    private static function resolve(): void
    {
        self::$library = null;
        self::$batch = false;
        self::$source = null;
        self::$reason = null;
        self::$resolved = true;

        if (! config('vector-lite.ffi.enabled', true)) {
            self::$reason = '"vector-lite.ffi.enabled" is off';

            return;
        }

        if (! extension_loaded('ffi')) {
            self::$reason = 'the "ffi" PHP extension is not loaded';

            return;
        }

        $configuredPath = config('vector-lite.ffi.library_path');

        // A library preloaded with preload() works whatever "ffi.enable" says.
        // An explicitly configured library always wins over it.
        if (empty($configuredPath) && self::resolvePreloaded()) {
            return;
        }

        $libraryPath = $configuredPath ?: self::defaultLibraryPath();
        if (empty($libraryPath) || ! is_file($libraryPath)) {
            self::$reason = empty($configuredPath)
                ? 'no library is shipped for '.PHP_OS_FAMILY.'/'.php_uname('m').' - compile resources/c/dot_product.c and set "vector-lite.ffi.library_path"'
                : "the library [{$configuredPath}] does not exist";

            return;
        }

        try {
            self::$library = \FFI::cdef(self::DOT_PRODUCT_CDEF.self::BATCH_CDEF, $libraryPath);
            self::$batch = true;
        } catch (Throwable $exception) {
            // Either FFI is not allowed here at all, or this is a library
            // from before the batch helpers - the second attempt tells.
            try {
                self::$library = \FFI::cdef(self::DOT_PRODUCT_CDEF, $libraryPath);
            } catch (Throwable) {
                self::$library = null;
                self::$reason = self::explain($exception);

                return;
            }
        }

        self::$source = $libraryPath;
    }

    private static function resolvePreloaded(): bool
    {
        try {
            $library = \FFI::scope(self::SCOPE);
        } catch (Throwable) {
            return false;
        }

        self::$library = $library;
        self::$source = 'preloaded ('.self::SCOPE.')';

        try {
            // @phpstan-ignore-next-line method.notFound
            self::$batch = (int) $library->vl_version() >= 2;
        } catch (Throwable) {
            self::$batch = false;
        }

        return true;
    }

    private static function explain(Throwable $exception): string
    {
        $ini = (string) ini_get('ffi.enable');
        if ($ini !== '1' && strtolower($ini) !== 'true' && strtolower($ini) !== 'on' && PHP_SAPI !== 'cli') {
            return 'php.ini has "ffi.enable='.$ini.'", which only allows FFI on the command line and for preloaded libraries - set "ffi.enable=true" or preload the library (see VectorLiteFfi::preload())';
        }

        return 'the library could not be loaded: '.$exception->getMessage();
    }
}
