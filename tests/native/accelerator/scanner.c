/* SPDX-License-Identifier: GPL-2.0-or-later */
#include "php_mysql_sqlite_bridge.h"
#include "Zend/zend_smart_str.h"
#include <ctype.h>

static bool comment_byte(unsigned char c)
{
#ifdef BRIDGE_WASM
    /* The browser host uses the C locale but does not export iscntrl(). */
    return c <= 32 || c == 127;
#else
    return isspace(c) || iscntrl(c);
#endif
}

/* Read one literal, including its closing delimiter. No C string operations on SQL bytes. */
static const char *literal(const char *p, const char *end, smart_str *sqlite,
                           zval *literals, bool *direct, bool *slash)
{
    char quote = *p++;
    smart_str value = {0};
    smart_str_appendc(sqlite, '\'');
    bool has_slash = false;

    while (p < end) {
        char c = *p++;
        if (c == quote) {
            if (p == end || *p != quote) {
                smart_str_appendc(sqlite, '\'');
                add_next_index_str(literals, smart_str_extract(&value));
                *slash |= has_slash;
                return p;
            }
            p++;
        } else if (c == '\\') {
            if (p == end) {
                break;
            }
            c = *p++;
            switch (c) {
                case '0': c = '\0'; break;
                case 'b': c = '\b'; break;
                case 'n': c = '\n'; break;
                case 'r': c = '\r'; break;
                case 't': c = '\t'; break;
                case 'Z': c = '\x1a'; break;
                case '%':
                case '_':
                    smart_str_appendc(&value, '\\');
                    smart_str_appendc(sqlite, '\\');
                    has_slash = true;
                    break;
            }
        }
        if (c == '\'') {
            smart_str_appendc(sqlite, '\'');
        }
        *direct &= c != '\0';
        has_slash |= c == '\\';
        smart_str_appendc(&value, c);
        smart_str_appendc(sqlite, c);
    }
    smart_str_free(&value);
    return NULL;
}

PHP_FUNCTION(mysql_sqlite_bridge_scan)
{
    zend_string *sql;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(sql)
    ZEND_PARSE_PARAMETERS_END();

    const char *start = ZSTR_VAL(sql), *p = start, *end = p + ZSTR_LEN(sql);
    bool direct = true, slash = false, terminated = true;
    smart_str sqlite = {0}, skeleton = {0};
    zval literals;
    array_init(&literals);
    BRIDGE_G(scans)++;

    while (p < end) {
        const char *token = p;
        char c = *p;
        if (c == '`') {
            p++;
            while (p < end && (*p != '`' || (p + 1 < end && p[1] == '`'))) {
                p += *p == '`' ? 2 : 1;
            }
            if (p == end) {
                terminated = false;
                break;
            }
            p++;
            continue;
        }
        bool dashes = c == '-' && p + 1 < end && p[1] == '-';
        bool block = c == '/' && p + 1 < end && p[1] == '*';
        if (!dashes && !block && c != '#' && c != '\'' && c != '"') {
            p++;
            continue;
        }

        smart_str_appendl(&sqlite, start, p - start);
        smart_str_appendl(&skeleton, start, p - start);
        if (c == '\'' || c == '"') {
            p = literal(p, end, &sqlite, &literals, &direct, &slash);
            if (!p) {
                terminated = false;
                start = token;
                break;
            }
            smart_str_appendc(&skeleton, '?');
        } else if (dashes && p + 2 < end && !comment_byte((unsigned char)p[2])) {
            smart_str_appends(&sqlite, "- ");
            smart_str_appendc(&skeleton, '-');
            p++;
        } else {
            if (block) {
                p += 2;
                while (end - p >= 2 && !(p[0] == '*' && p[1] == '/')) {
                    p++;
                }
                if (end - p < 2) {
                    terminated = false;
                    start = token;
                    break;
                }
                p += 2;
                if (token[2] == '!' || token[2] == '+') {
                    direct = false;
                    smart_str_appendl(&skeleton, token, p - token);
                    start = p;
                    continue;
                }
            } else {
                while (p < end && *p != '\n') {
                    p++;
                }
            }
            smart_str_appendc(&sqlite, ' ');
            smart_str_appendc(&skeleton, ' ');
        }
        start = p;
    }

    array_init_size(return_value, 5);
    bool plain = start == ZSTR_VAL(sql) && terminated;
    if (direct && terminated) {
        if (!plain) {
            smart_str_appendl(&sqlite, start, end - start);
        }
        add_next_index_str(return_value, plain ? zend_string_copy(sql) : smart_str_extract(&sqlite));
    } else {
        smart_str_free(&sqlite);
        add_next_index_null(return_value);
    }
    if (!plain) {
        smart_str_appendl(&skeleton, start, end - start);
    }
    add_next_index_str(return_value, plain ? zend_string_copy(sql) : smart_str_extract(&skeleton));
    add_next_index_zval(return_value, &literals);
    add_next_index_bool(return_value, slash);
    add_next_index_bool(return_value, terminated);
}

/* False asks PHP to apply the complete policy. True skips only one group of regexes. */
static bool ascii_word(unsigned char c)
{
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_';
}

static bool plain(const char *p, const char *end, bool expressions)
{
    char previous = 0;
    bool after_by = false;
    while (p < end) {
        unsigned char c = *p++;
        if (c == ' ' || c == '\t' || c == '\r' || c == '\n') {
            continue;
        }
        if (ascii_word(c)) {
            char word[32];
            size_t n = 0;
            bool number = c >= '0' && c <= '9';
            for (;;) {
                if (n == sizeof(word) - 1 || (expressions && number && (c < '0' || c > '9'))) {
                    return false;
                }
                word[n++] = c >= 'A' && c <= 'Z' ? c + 32 : c;
                if (p == end || !ascii_word(*p)) {
                    break;
                }
                c = *p++;
            }
            word[n] = 0;
#define IS(name) (n == sizeof(name) - 1 && memcmp(word, name, sizeof(name) - 1) == 0)
#define PREFIX(name) (n >= sizeof(name) - 1 && memcmp(word, name, sizeof(name) - 1) == 0)
#define SUFFIX(name) (n >= sizeof(name) - 1 && memcmp(word + n - (sizeof(name) - 1), name, sizeof(name) - 1) == 0)
            if (expressions) {
                if (IS("div") || IS("mod") || IS("having") || IS("with") || IS("union") || IS("except")
                    || IS("intersect") || IS("case") || IS("nullif") || IS("straight_join") || IS("binary")
                    /* The PHP regex also matches adjacent tokens such as NULLIN and x_ciBETWEEN. */
                    || (SUFFIX("in") && !IS("join")) || SUFFIX("between")
                    || IS("end") || IS("null") || IS("true") || IS("false")
                    || SUFFIX("_bin") || SUFFIX("_ci") || SUFFIX("_cs") || SUFFIX("_ks")
                    || (previous == '*' && !IS("from")) || (previous == '.' && word[0] == 'e')) {
                    return false;
                }
                after_by |= IS("by");
            } else if (IS("returning") || IS("conflict") || IS("glob") || IS("nulls") || IS("rowid") || IS("oid")
                       || IS("_rowid_") || IS("xor") || IS("div") || IS("mod") || IS("regexp") || IS("rlike")
                       || IS("binary") || IS("cast") || IS("convert") || IS("interval") || IS("dual")
                       || IS("ignore") || IS("duplicate") || IS("straight_join") || IS("partition")
                       || IS("for") || IS("lock") || IS("use") || IS("force") || IS("outfile") || IS("dumpfile")
                       || IS("information_schema") || IS("performance_schema") || IS("mysql")
                       || PREFIX("0x") || PREFIX("0b") || PREFIX("sql_") || PREFIX("sqlite_") || PREFIX("_wp_sqlite_")) {
                return false;
            }
            bool introducer = word[0] == '_' || IS("x") || IS("b") || IS("n")
                || IS("date") || IS("time") || IS("timestamp");
#undef IS
#undef PREFIX
#undef SUFFIX
            previous = number ? '0' : (introducer ? 'q' : 'a');
            continue;
        }
        if (expressions && previous == '*' && c != ',') {
            return false;
        }
        switch (c) {
            case '?':
                if (previous == '?' || previous == 'q') {
                    return false;
                }
                break;
            case '=':
                if (expressions ? (after_by || (previous != 'a' && previous != 'q' && previous != '`')) : previous == '=') {
                    return false;
                }
                break;
            case ';':
                while (p < end && (*p == ' ' || *p == '\t' || *p == '\r' || *p == '\n')) {
                    p++;
                }
                return p == end;
            case '(':
            case ')':
            case '<':
            case '>':
            case '!':
            case '+':
                if (expressions || (c == '>' && previous == '=')) {
                    return false;
                }
                break;
            case '`':
            case '$':
            case '.':
            case ',':
            case '*':
                break;
            default:
                return false;
        }
        previous = c;
    }
    return true;
}

PHP_FUNCTION(mysql_sqlite_bridge_classify)
{
    zend_string *skeleton;
    bool expressions = false;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_STR(skeleton)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(expressions)
    ZEND_PARSE_PARAMETERS_END();

    BRIDGE_G(classifications)++;
    bool ok = plain(ZSTR_VAL(skeleton), ZSTR_VAL(skeleton) + ZSTR_LEN(skeleton), expressions);
    BRIDGE_G(plain) += ok;
    RETURN_BOOL(ok);
}
