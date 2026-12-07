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
 * Build (Linux; for aarch64 the same with aarch64-linux-gnu-gcc):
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
 * their architecture, so they only use its baseline SIMD (SSE2 / NEON).
 */

#include <stddef.h>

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

/* Four floats, readable from any address (PHP strings aren't 16-byte aligned). */
typedef float vl_float4 __attribute__((vector_size(16)));
typedef vl_float4 vl_float4_unaligned __attribute__((aligned(4), may_alias));

#define VL_LOAD(pointer) (*(const vl_float4_unaligned *) (pointer))

static inline float vl_dot(const float *a, const float *b, int dimension)
{
    vl_float4 sum0 = {0.0f, 0.0f, 0.0f, 0.0f};
    vl_float4 sum1 = sum0;
    vl_float4 sum2 = sum0;
    vl_float4 sum3 = sum0;
    float dot;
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

    sum0 = (sum0 + sum1) + (sum2 + sum3);
    dot = (sum0[0] + sum0[1]) + (sum0[2] + sum0[3]);

    for (; i < dimension; i++) {
        dot += a[i] * b[i];
    }

    return dot;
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

#endif

#if defined(__GNUC__)
/* An instruction, not a libm call (see -fno-math-errno in the build line). */
#define vl_sqrt(value) __builtin_sqrtf(value)
#else
#include <math.h>
#define vl_sqrt(value) sqrtf(value)
#endif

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
    const float *point = (const float *) points;
    const float *first = (const float *) centroids;
    int i;
    int j;

    if (k <= 0 || dimension <= 0) {
        return;
    }

    for (i = 0; i < count; i++, point += dimension) {
        const float *centroid = first;
        float best_dot = vl_dot(point, centroid, dimension);
        int best = 0;

        for (j = 1; j < k; j++) {
            float dot;

            centroid += dimension;
            dot = vl_dot(point, centroid, dimension);
            if (dot > best_dot) {
                best_dot = dot;
                best = j;
            }
        }

        out_index[i] = best;
        if (out_similarity) {
            out_similarity[i] = best_dot;
        }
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
        const float *point = all_points;
        int changed = 0;

        for (s = 0; s < scratch_size; s++) {
            scratch[s] = 0.0f;
        }
        for (j = 0; j < k; j++) {
            counts[j] = 0;
        }

        for (i = 0; i < count; i++, point += dimension) {
            const float *centroid = all_centroids;
            float best_dot = vl_dot(point, centroid, dimension);
            int best = 0;
            float *sum;

            for (j = 1; j < k; j++) {
                float dot;

                centroid += dimension;
                dot = vl_dot(point, centroid, dimension);
                if (dot > best_dot) {
                    best_dot = dot;
                    best = j;
                }
            }

            if (out_index[i] != best) {
                out_index[i] = best;
                changed++;
            }
            if (out_similarity) {
                out_similarity[i] = best_dot;
            }

            sum = scratch + (size_t) best * (size_t) dimension;
            for (d = 0; d < dimension; d++) {
                sum[d] += point[d];
            }
            counts[best]++;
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
