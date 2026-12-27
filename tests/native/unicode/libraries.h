/* SPDX-License-Identifier: GPL-2.0-or-later */
/* Disposable in-memory comparison only. Reject the entire sample on any library error. */
/* Bit 1 enables ICU, bit 2 enables utf8proc. */
#if BRIDGE_BENCH_LIBRARIES & 1
#ifdef BRIDGE_WASM
/* Only the four public ICU 74 C exports of the pinned PHP-WASM intl.so. */
typedef struct UCollator UCollator;
typedef int32_t UErrorCode;
typedef int32_t UCollationResult;
#define U_ZERO_ERROR 0
#define U_FAILURE(code) ((code) > 0)
#define UCOL_PRIMARY 0
#define ucol_open ucol_open_74
#define ucol_close ucol_close_74
#define ucol_setStrength ucol_setStrength_74
#define ucol_strcollUTF8 ucol_strcollUTF8_74
extern UCollator *ucol_open(const char *, UErrorCode *);
extern void ucol_close(UCollator *);
extern void ucol_setStrength(UCollator *, int32_t);
extern UCollationResult ucol_strcollUTF8(const UCollator *, const char *, int32_t, const char *, int32_t, UErrorCode *);
#else
#include <unicode/ucol.h>
#endif

static int compare_icu(void *ctx, int na, const void *a, int nb, const void *b)
{
    UErrorCode status = U_ZERO_ERROR;
    UCollationResult result = ucol_strcollUTF8(ctx, a, na, b, nb, &status);
    BRIDGE_G(comparisons)++;
    if (U_FAILURE(status)) BRIDGE_G(library_errors)++;
    return result;
}

static void close_icu(void *ctx)
{
    ucol_close(ctx);
}
#endif

#if BRIDGE_BENCH_LIBRARIES & 2
#include <utf8proc.h>

static int compare_utf8proc(void *ctx, int na, const void *a, int nb, const void *b)
{
    utf8proc_uint8_t *left = NULL, *right = NULL;
    int flags = UTF8PROC_CASEFOLD | UTF8PROC_DECOMPOSE | UTF8PROC_STRIPMARK;
    utf8proc_ssize_t l = utf8proc_map(a, na, &left, flags);
    utf8proc_ssize_t r = utf8proc_map(b, nb, &right, flags);
    int result = 0;
    BRIDGE_G(comparisons)++;
    if (l < 0 || r < 0) {
        BRIDGE_G(library_errors)++;
    } else {
        result = zend_binary_strcmp((const char *)left, l, (const char *)right, r);
    }
    free(left);
    free(right);
    return result;
}
#endif

static int benchmark_collations(sqlite3 *db)
{
#if BRIDGE_BENCH_LIBRARIES & 1
    const char *names[] = {"lab_icu", "lab_icu_es", "lab_icu_trad"};
    const char *locales[] = {"root", "es", "es@collation=traditional"};
    for (size_t i = 0; i < sizeof(names) / sizeof(names[0]); i++) {
        UErrorCode status = U_ZERO_ERROR;
        UCollator *collator = ucol_open(locales[i], &status);
        if (!collator) return SQLITE_ERROR;
        if (U_FAILURE(status)) {
            ucol_close(collator);
            return SQLITE_ERROR;
        }
        ucol_setStrength(collator, UCOL_PRIMARY);
        int rc = sqlite3_create_collation_v2(db, names[i], SQLITE_UTF8, collator, compare_icu, close_icu);
        if (rc != SQLITE_OK) {
            ucol_close(collator);
            return rc;
        }
    }
#endif
#if BRIDGE_BENCH_LIBRARIES & 2
    return sqlite3_create_collation_v2(db, "lab_utf8proc", SQLITE_UTF8, NULL, compare_utf8proc, NULL);
#else
    return SQLITE_OK;
#endif
}
