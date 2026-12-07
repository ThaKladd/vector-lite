/*
 * Optional native helpers for vector-lite, called through PHP's FFI
 * extension (see src/Support/VectorLiteFfi.php):
 *
 *   dot_product()  cosine similarity of two normalized vectors - what
 *                  COSIM/COSIM_CACHE and every PHP cosineSimilarity* variant
 *                  call when FFI is available.
 *   vl_nearest()   the closest centroid for a batch of vectors.
 *   vl_kmeans()    spherical k-means (Lloyd) over a batch of vectors.
 *   vl_version()   version of this file's interface.
 *
 * vl_nearest() and vl_kmeans() are what makes (re)building clusters fast;
 * a library that only has dot_product() (one built from an older version of
 * this file) still works, vector-lite then clusters in PHP.
 *
 * The same library is an SQLite extension too, loaded with PHP 8.4's
 * Pdo\Sqlite::loadExtension() (see src/Support/SqliteFunctions.php):
 *
 *   sqlite3_extension_init()  makes COSIM(a, b) an SQL function in C.
 *
 * That part is only compiled when sqlite3ext.h is found (Debian/Ubuntu:
 * libsqlite3-dev; macOS has it; for MinGW pass -I to a directory with
 * sqlite3.h and sqlite3ext.h from the SQLite amalgamation). SQLite hands the
 * extension its functions as a table, so it links against no SQLite either.
 *
 * Every vector is the raw bytes of a PHP pack('f*', ...) call (native-endian
 * 32-bit floats), so it is simply read as a float array here - no copying
 * or parsing. A batch is its vectors concatenated.
 *
 * Prebuilt copies of this file live under resources/c/lib/{platform}-{arch}/
 * for Linux (x86_64/aarch64) and Windows (x86_64) and are picked up
 * automatically - see VectorLiteFfi::defaultLibraryPath(). It calls no libc
 * functions and allocates nothing (the caller passes every buffer), so the
 * prebuilt copies link against no library at all: the Linux ones load the
 * same under glibc and musl, the Windows one imports no DLL. Only rebuild
 * this if you're targeting a platform with no prebuilt copy (e.g. macOS) or
 * want your own optimization flags.
 *
 * Build (Linux; for aarch64 the same with aarch64-linux-gnu-gcc and its libsqlite3-dev headers):
 *   gcc -O3 -fno-math-errno -fno-strict-aliasing -fno-tree-loop-distribute-patterns \
 *       -fno-stack-protector -shared -fPIC -nostdlib -o dot_product.so dot_product.c
 *
 * Build (macOS):
 *   cc -O3 -fno-math-errno -fno-strict-aliasing -shared -fPIC -o dot_product.dylib dot_product.c
 *
 * Build (Windows, MinGW-w64):
 *   x86_64-w64-mingw32-gcc -O3 -fno-math-errno -fno-strict-aliasing \
 *       -fno-tree-loop-distribute-patterns -fno-stack-protector \
 *       -shared -nostdlib -Wl,--entry=0 -o dot_product.dll dot_product.c
 *
 * -fno-tree-loop-distribute-patterns keeps the compiler from turning a loop
 * into a memset()/memcpy() call, and -fno-stack-protector from calling
 * __stack_chk_fail(): with -nostdlib there is no libc to find them in.
 *
 * No -march flag on purpose: the prebuilt copies must run on every CPU of
 * their architecture, so they are built for its baseline SIMD (SSE2 / NEON);
 * on x86-64 the batch functions check for AVX when they run (see VL_AVX).
 * Check a build: five exports (the four above and sqlite3_extension_init),
 * no undefined symbols, no NEEDED entries or imported DLLs.
 */

#include <stddef.h>

#if defined(__has_include) && !defined(VECTOR_LITE_NO_SQLITE)
#if __has_include(<sqlite3ext.h>)
#define VECTOR_LITE_SQLITE 1
#include <sqlite3ext.h>
#endif
#endif

#if defined(_WIN32) || defined(__CYGWIN__)
#define VECTOR_LITE_EXPORT __declspec(dllexport)
#elif defined(__GNUC__)
#define VECTOR_LITE_EXPORT __attribute__((visibility("default")))
#else
#define VECTOR_LITE_EXPORT
#endif

#define VECTOR_LITE_INTERFACE_VERSION 2

/*
 * Sixteen independent partial sums (four SIMD registers of four floats).
 * A single running float sum can't be vectorized - float addition isn't
 * associative, so the compiler has to keep the order and every addition
 * waits for the one before it. Separate sums don't wait for each other.
 *
 * The loops compare what is left (dimension - i) rather than i + 16 with
 * the dimension: 0 <= i <= dimension holds throughout, so that can't
 * overflow, whatever the dimension.
 */
#if defined(__GNUC__)

/*
 * Floats readable from any address: PHP strings aren't 16-byte aligned,
 * and a blob SQLite hands over needn't even be 4-byte aligned. On x86-64
 * and aarch64 these are the same instructions as aligned loads.
 */
typedef float vl_float4 __attribute__((vector_size(16)));
typedef vl_float4 vl_float4_unaligned __attribute__((aligned(1), may_alias));
typedef float vl_float_unaligned __attribute__((aligned(1), may_alias));

#define VL_LOAD(pointer) (*(const vl_float4_unaligned *) (pointer))
#define VL_AT(pointer, i) (((const vl_float_unaligned *) (pointer))[i])

/* The end of a dot product: the four sums added up, then the floats past the last whole four. */
static inline float vl_finish(vl_float4 sum0, vl_float4 sum1, vl_float4 sum2, vl_float4 sum3,
                              const float *a, const float *b, int i, int dimension)
{
    float dot;

    sum0 = (sum0 + sum1) + (sum2 + sum3);
    dot = (sum0[0] + sum0[1]) + (sum0[2] + sum0[3]);

    for (; i < dimension; i++) {
        dot += VL_AT(a, i) * VL_AT(b, i);
    }

    return dot;
}

static inline float vl_dot(const float *a, const float *b, int dimension)
{
    vl_float4 sum0 = {0.0f, 0.0f, 0.0f, 0.0f};
    vl_float4 sum1 = sum0;
    vl_float4 sum2 = sum0;
    vl_float4 sum3 = sum0;
    int i = 0;

    for (; dimension - i >= 16; i += 16) {
        sum0 += VL_LOAD(a + i) * VL_LOAD(b + i);
        sum1 += VL_LOAD(a + i + 4) * VL_LOAD(b + i + 4);
        sum2 += VL_LOAD(a + i + 8) * VL_LOAD(b + i + 8);
        sum3 += VL_LOAD(a + i + 12) * VL_LOAD(b + i + 12);
    }

    for (; dimension - i >= 4; i += 4) {
        sum0 += VL_LOAD(a + i) * VL_LOAD(b + i);
    }

    return vl_finish(sum0, sum1, sum2, sum3, a, b, i, dimension);
}

/*
 * vl_dot() of `a` with `shared` and of `b` with `shared` in one pass, which
 * loads `shared` once for both. The same sums in the same order as two
 * vl_dot() calls, so the same results to the bit.
 */
static inline void vl_dot2(const float *a, const float *b, const float *shared, int dimension, float *out)
{
    vl_float4 a0 = {0.0f, 0.0f, 0.0f, 0.0f};
    vl_float4 a1 = a0;
    vl_float4 a2 = a0;
    vl_float4 a3 = a0;
    vl_float4 b0 = a0;
    vl_float4 b1 = a0;
    vl_float4 b2 = a0;
    vl_float4 b3 = a0;
    int i = 0;

    for (; dimension - i >= 16; i += 16) {
        vl_float4 s0 = VL_LOAD(shared + i);
        vl_float4 s1 = VL_LOAD(shared + i + 4);
        vl_float4 s2 = VL_LOAD(shared + i + 8);
        vl_float4 s3 = VL_LOAD(shared + i + 12);

        a0 += VL_LOAD(a + i) * s0;
        a1 += VL_LOAD(a + i + 4) * s1;
        a2 += VL_LOAD(a + i + 8) * s2;
        a3 += VL_LOAD(a + i + 12) * s3;
        b0 += VL_LOAD(b + i) * s0;
        b1 += VL_LOAD(b + i + 4) * s1;
        b2 += VL_LOAD(b + i + 8) * s2;
        b3 += VL_LOAD(b + i + 12) * s3;
    }

    for (; dimension - i >= 4; i += 4) {
        vl_float4 s0 = VL_LOAD(shared + i);

        a0 += VL_LOAD(a + i) * s0;
        b0 += VL_LOAD(b + i) * s0;
    }

    out[0] = vl_finish(a0, a1, a2, a3, a, shared, i, dimension);
    out[1] = vl_finish(b0, b1, b2, b3, b, shared, i, dimension);
}

#else

static float vl_dot(const float *a, const float *b, int dimension)
{
    float sums[16] = {0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f,
                      0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f};
    float dot = 0.0f;
    int i = 0;
    int lane;

    for (; dimension - i >= 16; i += 16) {
        for (lane = 0; lane < 16; lane++) {
            sums[lane] += a[i + lane] * b[i + lane];
        }
    }

    for (lane = 0; lane < 16; lane++) {
        dot += sums[lane];
    }

    for (; i < dimension; i++) {
        dot += a[i] * b[i];
    }

    return dot;
}

static void vl_dot2(const float *a, const float *b, const float *shared, int dimension, float *out)
{
    out[0] = vl_dot(a, shared, dimension);
    out[1] = vl_dot(b, shared, dimension);
}

#endif

/*
 * x86-64 CPUs with AVX (nearly every one made since 2011) take the dot
 * products of vl_nearest()/vl_kmeans() eight floats at a time, chosen when
 * the library runs: it is still built for the baseline (SSE2), so it loads
 * on every x86-64 CPU. A register of eight holds the sums of two of four
 * (sum0|sum1, sum2|sum3), added in the same order, so the results are the
 * same to the bit with AVX or without - same input, same clusters, on any
 * machine.
 *
 * Four points share each centroid's loads there. Below VL_AVX_MIN floats
 * the loop of 16 doesn't run and it gains nothing (measured on 100,000
 * vectors and 286 centroids: 1.7 times as fast at 64 floats, 2.3 at 768).
 */
#if defined(__GNUC__) && defined(__x86_64__) && !defined(VECTOR_LITE_NO_AVX)
#define VL_AVX 1
#ifndef VL_AVX_MIN
#define VL_AVX_MIN 16
#endif

#include <cpuid.h>

typedef float vl_float8 __attribute__((vector_size(32)));
typedef vl_float8 vl_float8_unaligned __attribute__((aligned(1), may_alias));

#define VL_LOAD8(pointer) (*(const vl_float8_unaligned *) (pointer))
#define VL_LOW(v) ((vl_float4) {(v)[0], (v)[1], (v)[2], (v)[3]})
#define VL_HIGH(v) ((vl_float4) {(v)[4], (v)[5], (v)[6], (v)[7]})

/* -1 until checked. A race only writes the same answer twice. */
static int vl_avx = -1;

static int vl_has_avx(void)
{
    if (vl_avx < 0) {
        unsigned int eax, ebx, ecx, edx;
        int usable = 0;

        if (__get_cpuid(1, &eax, &ebx, &ecx, &edx) && (ecx & bit_OSXSAVE) && (ecx & bit_AVX)) {
            unsigned int low, high;

            /* xgetbv: does the system save the AVX registers on a task switch? */
            __asm__ volatile(".byte 0x0f, 0x01, 0xd0" : "=a"(low), "=d"(high) : "c"(0));
            (void) high;
            usable = (low & 6) == 6;
        }

        vl_avx = usable;
    }

    return vl_avx;
}

/* The rest of one dot product: what the loop of 16 left, as vl_dot() does it. */
__attribute__((target("avx")))
static inline float vl_finish8(vl_float8 sum01, vl_float8 sum23, const float *a, const float *shared, int i, int dimension)
{
    vl_float4 sum0 = VL_LOW(sum01);

    for (; dimension - i >= 4; i += 4) {
        sum0 += VL_LOAD(a + i) * VL_LOAD(shared + i);
    }

    return vl_finish(sum0, VL_HIGH(sum01), VL_LOW(sum23), VL_HIGH(sum23), a, shared, i, dimension);
}

__attribute__((target("avx")))
static inline void vl_dot2_avx(const float *a, const float *b, const float *shared, int dimension, float *out)
{
    vl_float8 a01 = {0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f};
    vl_float8 a23 = a01;
    vl_float8 b01 = a01;
    vl_float8 b23 = a01;
    int i = 0;

    for (; dimension - i >= 16; i += 16) {
        vl_float8 s01 = VL_LOAD8(shared + i);
        vl_float8 s23 = VL_LOAD8(shared + i + 8);

        a01 += VL_LOAD8(a + i) * s01;
        a23 += VL_LOAD8(a + i + 8) * s23;
        b01 += VL_LOAD8(b + i) * s01;
        b23 += VL_LOAD8(b + i + 8) * s23;
    }

    out[0] = vl_finish8(a01, a23, a, shared, i, dimension);
    out[1] = vl_finish8(b01, b23, b, shared, i, dimension);
}

__attribute__((target("avx")))
static inline void vl_dot4_avx(const float *a, const float *b, const float *c, const float *d,
                               const float *shared, int dimension, float *out)
{
    vl_float8 a01 = {0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f, 0.0f};
    vl_float8 a23 = a01;
    vl_float8 b01 = a01;
    vl_float8 b23 = a01;
    vl_float8 c01 = a01;
    vl_float8 c23 = a01;
    vl_float8 d01 = a01;
    vl_float8 d23 = a01;
    int i = 0;

    for (; dimension - i >= 16; i += 16) {
        vl_float8 s01 = VL_LOAD8(shared + i);
        vl_float8 s23 = VL_LOAD8(shared + i + 8);

        a01 += VL_LOAD8(a + i) * s01;
        a23 += VL_LOAD8(a + i + 8) * s23;
        b01 += VL_LOAD8(b + i) * s01;
        b23 += VL_LOAD8(b + i + 8) * s23;
        c01 += VL_LOAD8(c + i) * s01;
        c23 += VL_LOAD8(c + i + 8) * s23;
        d01 += VL_LOAD8(d + i) * s01;
        d23 += VL_LOAD8(d + i + 8) * s23;
    }

    out[0] = vl_finish8(a01, a23, a, shared, i, dimension);
    out[1] = vl_finish8(b01, b23, b, shared, i, dimension);
    out[2] = vl_finish8(c01, c23, c, shared, i, dimension);
    out[3] = vl_finish8(d01, d23, d, shared, i, dimension);
}
#endif

#if defined(__GNUC__)
/* An instruction, not a libm call (see -fno-math-errno in the build line). */
#define vl_sqrt(value) __builtin_sqrtf(value)
#else
#include <math.h>
#define vl_sqrt(value) sqrtf(value)
#endif

/* Points per block where vl_nearest()/vl_kmeans() need room of their own: on the stack, 512 bytes. */
#define VL_BLOCK 64

/* The closest of the `k` centroids to one point. */
static inline void vl_nearest_one(const float *point, const float *centroids, int k, int dimension,
                                  int *out_index, float *out_similarity)
{
    const float *centroid = centroids;
    float best_dot = vl_dot(point, centroid, dimension);
    int best = 0;
    int j;

    for (j = 1; j < k; j++) {
        float dot;

        centroid += dimension;
        dot = vl_dot(point, centroid, dimension);
        if (dot > best_dot) {
            best_dot = dot;
            best = j;
        }
    }

    *out_index = best;
    *out_similarity = best_dot;
}

/*
 * The closest centroid for two points at a time, so each centroid is read
 * once for both. Comparisons as in vl_nearest_one(): the first wins a tie.
 */
static void vl_nearest_pairs(const float *point, int count, const float *centroids, int k, int dimension,
                             int *out_index, float *out_similarity)
{
    int i = 0;

    for (; count - i >= 2; i += 2, point += 2 * (size_t) dimension) {
        const float *next = point + dimension;
        const float *centroid = centroids;
        float best[2];
        float dots[2];
        int index0 = 0;
        int index1 = 0;
        int j;

        vl_dot2(point, next, centroid, dimension, best);
        for (j = 1; j < k; j++) {
            centroid += dimension;
            vl_dot2(point, next, centroid, dimension, dots);
            if (dots[0] > best[0]) {
                best[0] = dots[0];
                index0 = j;
            }
            if (dots[1] > best[1]) {
                best[1] = dots[1];
                index1 = j;
            }
        }

        out_index[i] = index0;
        out_index[i + 1] = index1;
        out_similarity[i] = best[0];
        out_similarity[i + 1] = best[1];
    }

    if (i < count) {
        vl_nearest_one(point, centroids, k, dimension, out_index + i, out_similarity + i);
    }
}

#if defined(VL_AVX)
__attribute__((target("avx")))
static void vl_nearest_avx(const float *point, int count, const float *centroids, int k, int dimension,
                           int *out_index, float *out_similarity)
{
    int i = 0;
    int q;

    for (; count - i >= 4; i += 4, point += 4 * (size_t) dimension) {
        const float *centroid = centroids;
        float best[4];
        float dots[4];
        int index[4] = {0, 0, 0, 0};
        int j;

        vl_dot4_avx(point, point + dimension, point + 2 * (size_t) dimension, point + 3 * (size_t) dimension,
                    centroid, dimension, best);
        for (j = 1; j < k; j++) {
            centroid += dimension;
            vl_dot4_avx(point, point + dimension, point + 2 * (size_t) dimension, point + 3 * (size_t) dimension,
                        centroid, dimension, dots);
            for (q = 0; q < 4; q++) {
                if (dots[q] > best[q]) {
                    best[q] = dots[q];
                    index[q] = j;
                }
            }
        }

        for (q = 0; q < 4; q++) {
            out_index[i + q] = index[q];
            out_similarity[i + q] = best[q];
        }
    }

    for (; count - i >= 2; i += 2, point += 2 * (size_t) dimension) {
        const float *next = point + dimension;
        const float *centroid = centroids;
        float best[2];
        float dots[2];
        int index0 = 0;
        int index1 = 0;
        int j;

        vl_dot2_avx(point, next, centroid, dimension, best);
        for (j = 1; j < k; j++) {
            centroid += dimension;
            vl_dot2_avx(point, next, centroid, dimension, dots);
            if (dots[0] > best[0]) {
                best[0] = dots[0];
                index0 = j;
            }
            if (dots[1] > best[1]) {
                best[1] = dots[1];
                index1 = j;
            }
        }

        out_index[i] = index0;
        out_index[i + 1] = index1;
        out_similarity[i] = best[0];
        out_similarity[i + 1] = best[1];
    }

    if (i < count) {
        vl_nearest_one(point, centroids, k, dimension, out_index + i, out_similarity + i);
    }
}
#endif

/* The closest centroid for each of `count` points, by the fastest path this CPU has. */
static void vl_nearest_points(const float *points, int count, const float *centroids, int k, int dimension,
                              int *out_index, float *out_similarity)
{
#if defined(VL_AVX)
    if (dimension >= VL_AVX_MIN && vl_has_avx()) {
        vl_nearest_avx(points, count, centroids, k, dimension, out_index, out_similarity);

        return;
    }
#endif

    vl_nearest_pairs(points, count, centroids, k, dimension, out_index, out_similarity);
}

VECTOR_LITE_EXPORT int vl_version(void)
{
    return VECTOR_LITE_INTERFACE_VERSION;
}

/*
 * Dot product of two vectors of `dimension` floats.
 */
VECTOR_LITE_EXPORT float dot_product(const char *vector_a, const char *vector_b, int dimension)
{
    return vl_dot((const float *) vector_a, (const float *) vector_b, dimension);
}

/*
 * For each of `count` vectors in `points`, the index of the centroid (of
 * `k` in `centroids`) with the highest dot product, and that dot product.
 * The first centroid wins a tie. `out_similarity` may be NULL.
 */
VECTOR_LITE_EXPORT void vl_nearest(
    const char *points, int count,
    const char *centroids, int k,
    int dimension,
    int *out_index, float *out_similarity)
{
    const float *all_points = (const float *) points;
    float similarity[VL_BLOCK];
    int i;

    if (k <= 0 || dimension <= 0 || count <= 0) {
        return;
    }

    if (out_similarity) {
        vl_nearest_points(all_points, count, (const float *) centroids, k, dimension, out_index, out_similarity);

        return;
    }

    for (i = 0; i < count; i += VL_BLOCK) {
        int block = count - i < VL_BLOCK ? count - i : VL_BLOCK;

        vl_nearest_points(all_points + (size_t) i * (size_t) dimension, block, (const float *) centroids, k,
                          dimension, out_index + i, similarity);
    }
}

/*
 * Spherical k-means: moves the `k` vectors in `centroids` (the caller's
 * starting points, updated in place) to the normalized mean of the vectors
 * assigned to them, at most `iterations` times, stopping early once no
 * vector changes centroid. A centroid that ends up with no vectors is left
 * where it was.
 *
 * On return `out_index`/`out_similarity` hold each vector's closest final
 * centroid and its dot product with it, and `counts` how many vectors each
 * centroid got. `scratch` is work space for k * dimension floats.
 *
 * Returns the number of iterations that ran.
 */
VECTOR_LITE_EXPORT int vl_kmeans(
    const char *points, int count, int dimension,
    char *centroids, int k, int iterations,
    int *out_index, float *out_similarity,
    float *scratch, int *counts)
{
    const float *all_points = (const float *) points;
    float *all_centroids = (float *) centroids;
    size_t scratch_size = (size_t) k * (size_t) dimension;
    int ran = 0;
    int converged = 0;
    int i;
    int j;
    int d;
    size_t s;

    if (k <= 0 || count <= 0 || dimension <= 0) {
        return 0;
    }

    for (i = 0; i < count; i++) {
        out_index[i] = -1;
    }

    while (ran < iterations) {
        int changed = 0;

        for (s = 0; s < scratch_size; s++) {
            scratch[s] = 0.0f;
        }
        for (j = 0; j < k; j++) {
            counts[j] = 0;
        }

        for (i = 0; i < count; i += VL_BLOCK) {
            const float *block = all_points + (size_t) i * (size_t) dimension;
            int size = count - i < VL_BLOCK ? count - i : VL_BLOCK;
            int best[VL_BLOCK];
            float best_dot[VL_BLOCK];
            int q;

            vl_nearest_points(block, size, all_centroids, k, dimension, best, best_dot);

            for (q = 0; q < size; q++) {
                const float *point = block + (size_t) q * (size_t) dimension;
                float *sum = scratch + (size_t) best[q] * (size_t) dimension;

                if (out_index[i + q] != best[q]) {
                    out_index[i + q] = best[q];
                    changed++;
                }
                if (out_similarity) {
                    out_similarity[i + q] = best_dot[q];
                }

                for (d = 0; d < dimension; d++) {
                    sum[d] += point[d];
                }
                counts[best[q]]++;
            }
        }

        ran++;

        if (changed == 0) {
            /* Nothing moved: the centroids already are the means of this assignment. */
            converged = 1;
            break;
        }

        for (j = 0; j < k; j++) {
            float *sum = scratch + (size_t) j * (size_t) dimension;
            float *centroid = all_centroids + (size_t) j * (size_t) dimension;
            float norm;

            if (counts[j] == 0) {
                continue;
            }

            norm = vl_sqrt(vl_dot(sum, sum, dimension));
            if (!(norm > 0.0f)) {
                continue;
            }

            for (d = 0; d < dimension; d++) {
                centroid[d] = sum[d] / norm;
            }
        }
    }

    if (!converged) {
        /* The centroids moved after the last pass: assign once more against the final ones. */
        vl_nearest(points, count, centroids, k, dimension, out_index, out_similarity);

        for (j = 0; j < k; j++) {
            counts[j] = 0;
        }
        for (i = 0; i < count; i++) {
            counts[out_index[i]]++;
        }
    }

    return ran;
}

#if defined(VECTOR_LITE_SQLITE)
/*
 * COSIM(a, b) as an SQLite function in C, for PHP's
 * Pdo\Sqlite::loadExtension() (see SqliteFunctions): the same answers as
 * VectorLite::cosineSimilarityBinary() with FFI - -1 for NULL, an empty
 * vector, vectors of different lengths or bytes that are no whole number
 * of floats, and a dot product kept within [-1, 1] - without a call into
 * PHP per row.
 *
 * SQLite hands the extension its functions as a table (sqlite3_api), so
 * the library still links against nothing. Static, not
 * SQLITE_EXTENSION_INIT1: that would export it.
 */
static const sqlite3_api_routines *sqlite3_api;

static void vl_sqlite_cosim(sqlite3_context *context, int argc, sqlite3_value **argv)
{
    const void *a;
    const void *b;
    int bytes;
    float dot;

    (void) argc;

    if (sqlite3_value_type(argv[0]) == SQLITE_NULL || sqlite3_value_type(argv[1]) == SQLITE_NULL) {
        sqlite3_result_double(context, -1.0);

        return;
    }

    /* Text as well as blobs, as PHP takes both: rows written as text by older versions. */
    a = sqlite3_value_blob(argv[0]);
    bytes = sqlite3_value_bytes(argv[0]);
    b = sqlite3_value_blob(argv[1]);
    if (a == 0 || b == 0 || bytes <= 0 || (bytes & 3) != 0 || sqlite3_value_bytes(argv[1]) != bytes) {
        sqlite3_result_double(context, -1.0);

        return;
    }

    dot = vl_dot((const float *) a, (const float *) b, bytes >> 2);
    sqlite3_result_double(context, dot > 1.0f ? 1.0 : (dot < -1.0f ? -1.0 : (double) dot));
}

VECTOR_LITE_EXPORT int sqlite3_extension_init(sqlite3 *db, char **error, const sqlite3_api_routines *api)
{
    int flags = SQLITE_UTF8;

    (void) error;
    sqlite3_api = api;

#if defined(SQLITE_DETERMINISTIC)
    /* As PHP registers its functions. Unknown to SQLite before 3.8.3. */
    if (sqlite3_libversion_number() >= 3008003) {
        flags |= SQLITE_DETERMINISTIC;
    }
#endif

    /*
     * For exactly two arguments: SQLite prefers that to PHP's COSIM, which
     * is registered for any number, whichever of the two came first.
     */
    return sqlite3_create_function(db, "COSIM", 2, flags, 0, vl_sqlite_cosim, 0, 0);
}
#endif
