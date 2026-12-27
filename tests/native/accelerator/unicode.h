/* SPDX-License-Identifier: GPL-2.0-or-later */
#include "weights.h"

enum tailoring { COMMON, SPANISH, TRADITIONAL };

static const struct collation {
    const char *name;
    enum tailoring language;
} folded_names[] = {
    {"mysql_fold", COMMON}, {"utf8mb4_general_ci", COMMON}, {"utf8mb4_unicode_ci", COMMON},
    {"utf8mb4_0900_ai_ci", COMMON}, {"utf8mb4_unicode_520_ci", COMMON},
    {"utf8mb3_unicode_ci", COMMON}, {"utf8mb3_general_ci", COMMON},
    {"utf8_unicode_ci", COMMON}, {"utf8_general_ci", COMMON}, {"ascii_general_ci", COMMON},
    {"utf8mb4_spanish_ci", SPANISH}, {"utf8mb4_es_0900_ai_ci", SPANISH},
    {"utf8mb4_spanish2_ci", TRADITIONAL}, {"utf8mb4_es_trad_0900_ai_ci", TRADITIONAL}
};

struct cursor {
    const unsigned char *p, *end;
    bool last;
};

/* Consume the longest valid prefix of a malformed sequence, matching mbstring's default '?'. */
static uint32_t decode(struct cursor *s, unsigned int lead)
{
    if (lead < 0xc2 || lead > 0xf4 || s->p == s->end) return '?';
    unsigned int second = *s->p;
    if ((lead == 0xe0 && second < 0xa0) || (lead == 0xed && second >= 0xa0)
        || (lead == 0xf0 && second < 0x90) || (lead == 0xf4 && second >= 0x90)) {
        return '?';
    }

    int count = lead < 0xe0 ? 1 : lead < 0xf0 ? 2 : 3;
    uint32_t cp = lead & (0x3f >> count);
    while (count--) {
        if (s->p == s->end || (*s->p & 0xc0) != 0x80) return '?';
        cp = (cp << 6) | (*s->p++ & 0x3f);
    }
    return cp;
}

/* Return the next folded codepoint. UTF-8 byte order agrees with codepoint order. */
static int weight(struct cursor *s, enum tailoring language)
{
    if (s->last) {
        s->last = false;
        return 0x10ffff;
    }
    if (s->p == s->end) return -1;

    unsigned char c = *s->p++;
    if (c < 128) {
        c = lower(c);
        if (c == 'i' && s->end - s->p >= 2 && s->p[0] == 0xcc && s->p[1] == 0x87) {
            s->p += 2;
        } else if (language == TRADITIONAL && s->p != s->end &&
                   ((c == 'c' && lower(*s->p) == 'h') || (c == 'l' && lower(*s->p) == 'l'))) {
            s->p++;
            s->last = true;
        }
        return c;
    }

    uint32_t cp = decode(s, c);
    if (language != COMMON && (cp == 0xd1 || cp == 0xf1)) {
        s->last = true;
        return 'n';
    }
    uint32_t page = cp >> 5;
    if (page >= sizeof(block_index) || !block_index[page]) return cp;
    return (cp & 0xffff0000) | weights[block_index[page] - 1][cp & 31];
}

static int folded_compare(void *ctx, int na, const void *a, int nb, const void *b)
{
    const struct collation *collation = ctx;
    const unsigned char *l = a ? a : (const unsigned char *)"";
    const unsigned char *r = b ? b : (const unsigned char *)"";
    struct cursor left = {l, l + na, false}, right = {r, r + nb, false};
    BRIDGE_G(comparisons)++;
    BRIDGE_G(native_unicode)++;
    for (;;) {
        int x = weight(&left, collation->language), y = weight(&right, collation->language);
        if (x != y || x < 0) return x - y;
    }
}

static zend_string *fold_string(const unsigned char *text, int len)
{
    /* A non-ASCII input of at least two bytes gives at most four. */
    zend_string *result = zend_string_safe_alloc(len, 2, 0, false);
    unsigned char *out = (unsigned char *)ZSTR_VAL(result);
    struct cursor s = {text, text + len, false};
    int cp;
    while ((cp = weight(&s, COMMON)) >= 0) {
        if (cp < 128) {
            *out++ = cp;
        } else {
            if (cp < 0x800) {
                *out++ = 0xc0 | (cp >> 6);
            } else {
                if (cp < 0x10000) {
                    *out++ = 0xe0 | (cp >> 12);
                } else {
                    *out++ = 0xf0 | (cp >> 18);
                    *out++ = 0x80 | ((cp >> 12) & 63);
                }
                *out++ = 0x80 | ((cp >> 6) & 63);
            }
            *out++ = 0x80 | (cp & 63);
        }
    }
    *out = 0;
    ZSTR_LEN(result) = out - (unsigned char *)ZSTR_VAL(result);
    BRIDGE_G(native_folds)++;
    return result;
}
