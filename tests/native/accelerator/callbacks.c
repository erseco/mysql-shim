/* SPDX-License-Identifier: GPL-2.0-or-later */
#include "php_mysql_sqlite_bridge.h"
#include "Zend/zend_interfaces.h"

#ifdef BRIDGE_WASM
# define sqlite3_api mysql_sqlite_bridge_sqlite_api
# include <sqlite3ext.h>
SQLITE_EXTENSION_INIT1
# undef sqlite3_auto_extension
# undef sqlite3_cancel_auto_extension
#else
# include <sqlite3.h>
#endif

enum { FUNCTIONS = 1, COLLATIONS = 2, NATIVE_WEIGHTS = 4 };

static const struct callback {
    const char *sql, *method;
    enum operation op;
} callbacks[OP_COUNT] = {
    { "mysql_fold", "fold", FOLD },
    { "lower", "lower", LOWER },
    { "upper", "upper", UPPER },
    { "mysql_soundex", "soundex", SOUNDEX },
};
static const struct callback native_fold = { "mysql_fold", NULL, FOLD };

/* SQLite's auto-extension list is process-wide. Leave other threads and nested PHP calls alone. */
#if defined(BRIDGE_WASM) || defined(PHP_WIN32)
ZEND_TLS zend_execute_data *opening;
#else
static _Thread_local zend_execute_data *opening;
#endif

void bridge_reset(void)
{
    opening = NULL;
}

static unsigned char lower(unsigned char c)
{
    return c >= 'A' && c <= 'Z' ? c + 32 : c;
}

#include "unicode.h"
#ifdef BRIDGE_BENCH_LIBRARIES
# include "libraries.h"
#endif

/* Reuse the exact PHP weights for non-ASCII, including contextual casing and invalid UTF-8. */
static zend_string *unicode(enum operation op, const unsigned char *text, int len)
{
    zend_function *fn = BRIDGE_G(methods)[op];
    zval arg, result;
    if (EG(exception)) {
        return NULL;
    }
    BRIDGE_G(unicode)++;
    ZVAL_STRINGL(&arg, (const char *)text, len);
    ZVAL_UNDEF(&result);
    zend_call_known_function(fn, NULL, fn->common.scope, &result, 1, &arg, NULL);
    zval_ptr_dtor(&arg);
    if (UNEXPECTED(Z_TYPE(result) != IS_STRING)) {
        zval_ptr_dtor(&result);
        if (!EG(exception)) {
            zend_throw_error(NULL, "Bridge text callback did not return a string");
        }
        return NULL;
    }
    return Z_STR(result);
}

static int binary(void *ctx, int na, const void *a, int nb, const void *b)
{
    BRIDGE_G(comparisons)++;
    int n = na < nb ? na : nb;
    int difference = n ? memcmp(a, b, n) : 0;
    return difference ? difference : na - nb;
}

static int compare(void *db, int na, const void *a, int nb, const void *b)
{
    const unsigned char *left = a, *right = b;
    BRIDGE_G(comparisons)++;
    int i = 0;
    for (; i < na && i < nb; i++) {
        if ((left[i] | right[i]) & 0x80) {
            break;
        }
        int difference = lower(left[i]) - lower(right[i]);
        if (difference) {
            return difference;
        }
    }
    if ((i == na || left[i] < 128) && (i == nb || right[i] < 128)) {
        return na - nb;
    }

    zend_string *l = unicode(FOLD, left, na);
    zend_string *r = unicode(FOLD, right, nb);
    if (UNEXPECTED(!l || !r)) {
        if (l) zend_string_release(l);
        if (r) zend_string_release(r);
        sqlite3_interrupt(db);
        return 0;
    }
    int difference = zend_binary_strcmp(ZSTR_VAL(l), ZSTR_LEN(l), ZSTR_VAL(r), ZSTR_LEN(r));
    zend_string_release(l);
    zend_string_release(r);
    return difference;
}

static zend_string *convert(const struct callback *callback, const unsigned char *text, int len)
{
    enum operation op = callback->op;
    for (int i = 0; i < len; i++) {
        if (text[i] & 0x80) {
            return callback == &native_fold ? fold_string(text, len) : unicode(op, text, len);
        }
    }

    zend_string *out = zend_string_alloc(op == SOUNDEX && len < 4 ? 4 : len, false);
    char *dest = ZSTR_VAL(out);
    if (op == SOUNDEX) {
        char last = 0;
        int n = 0;
        for (int i = 0; i < len; i++) {
            unsigned char c = lower(text[i]);
            if (c < 'a' || c > 'z') {
                continue;
            }
            char digit = "01230120022455012623010202"[c - 'a'];
            if (n == 0) {
                dest[n++] = c - 32;
                last = digit;
            } else if (digit != '0' && digit != last) {
                dest[n++] = last = digit;
            }
        }
        while (n && n < 4) {
            dest[n++] = '0';
        }
        ZSTR_LEN(out) = n;
    } else {
        for (int i = 0; i < len; i++) {
            unsigned char c = text[i];
            dest[i] = op == UPPER ? (c >= 'a' && c <= 'z' ? c - 32 : c) : lower(c);
        }
    }
    dest[ZSTR_LEN(out)] = 0;
    return out;
}

static void scalar(sqlite3_context *ctx, int argc, sqlite3_value **argv)
{
    const struct callback *callback = sqlite3_user_data(ctx);
    enum operation op = callback->op;
    sqlite3_value *arg = argv[0];
    int type = sqlite3_value_type(arg);
    BRIDGE_G(functions)++;
    if (type == SQLITE_NULL) {
        sqlite3_result_null(ctx);
        return;
    }
    zend_string *number = NULL;
    if (type == SQLITE_INTEGER) {
        /* Match pdo_sqlite's callback width before PHP 8.4 and on 32-bit PHP. */
#if PHP_VERSION_ID >= 80400 && defined(ZEND_ENABLE_ZVAL_LONG64)
        zend_long value = sqlite3_value_int64(arg);
#else
        zend_long value = sqlite3_value_int(arg);
#endif
        if (op == FOLD) {
            sqlite3_result_int64(ctx, value);
            return;
        }
        number = zend_long_to_str(value);
    } else if (type == SQLITE_FLOAT) {
        if (op == FOLD) {
            sqlite3_result_value(ctx, arg);
            return;
        }
        number = zend_double_to_str(sqlite3_value_double(arg));
    }

    const unsigned char *text = number ? (const unsigned char *)ZSTR_VAL(number) : sqlite3_value_text(arg);
    if (!text) {
        sqlite3_result_error_nomem(ctx);
        return;
    }
    int len = number ? (int)ZSTR_LEN(number) : sqlite3_value_bytes(arg);
    zend_string *out = convert(callback, text, len);
    if (number) zend_string_release(number);
    if (UNEXPECTED(!out)) {
        sqlite3_result_error(ctx, "Bridge text callback failed", -1);
        return;
    }
    sqlite3_result_text64(ctx, ZSTR_VAL(out), ZSTR_LEN(out), SQLITE_TRANSIENT, SQLITE_UTF8);
    zend_string_release(out);
}

static int install(sqlite3 *db, char **error, const sqlite3_api_routines *api)
{
    if (!opening || !EG(current_execute_data) || EG(current_execute_data)->prev_execute_data != opening) {
        return SQLITE_OK;
    }
    opening = NULL;
    int flags = BRIDGE_G(open_flags);
#ifdef BRIDGE_WASM
    if (!api) {
        return SQLITE_ERROR;
    }
    SQLITE_EXTENSION_INIT2(api)
#endif
    if (flags & FUNCTIONS) {
        for (size_t i = 0; i < sizeof(callbacks) / sizeof(callbacks[0]); i++) {
            const struct callback *callback = i == FOLD && (flags & NATIVE_WEIGHTS) ? &native_fold : &callbacks[i];
            int rc = sqlite3_create_function_v2(db, callback->sql, 1, SQLITE_UTF8,
                (void *)callback, scalar, NULL, NULL, NULL);
            if (rc != SQLITE_OK) {
                return rc;
            }
        }
    }
    if (flags & COLLATIONS) {
        const char *names[] = { "mysql_fold", "utf8mb4_bin", "utf8mb3_bin", "utf8_bin", "ascii_bin", "latin1_bin" };
        for (size_t i = (flags & NATIVE_WEIGHTS) != 0; i < sizeof(names) / sizeof(names[0]); i++) {
            int rc = sqlite3_create_collation_v2(db, names[i], SQLITE_UTF8, db, i ? binary : compare, NULL);
            if (rc != SQLITE_OK) {
                return rc;
            }
        }
    }
    if (flags & NATIVE_WEIGHTS) {
        for (size_t i = 0; i < sizeof(folded_names) / sizeof(folded_names[0]); i++) {
            int rc = sqlite3_create_collation_v2(db, folded_names[i].name, SQLITE_UTF8,
                (void *)&folded_names[i], folded_compare, NULL);
            if (rc != SQLITE_OK) return rc;
        }
#ifdef BRIDGE_BENCH_LIBRARIES
        return benchmark_collations(db);
#endif
    }
    return SQLITE_OK;
}

zend_result bridge_startup(void)
{
    return sqlite3_auto_extension((void (*)(void))install) == SQLITE_OK ? SUCCESS : FAILURE;
}

void bridge_shutdown(void)
{
    sqlite3_cancel_auto_extension((void (*)(void))install);
}

PHP_FUNCTION(mysql_sqlite_bridge_open)
{
    zend_string *dsn;
    zend_long flags;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_PATH_STR(dsn)
        Z_PARAM_LONG(flags)
    ZEND_PARSE_PARAMETERS_END();
    if (!dsn || strncmp(ZSTR_VAL(dsn), "sqlite:", sizeof("sqlite:") - 1) != 0) {
        zend_argument_value_error(1, "must be an explicit sqlite: DSN");
        RETURN_THROWS();
    }
    if (flags <= 0 || (flags > 3 && flags != 6 && flags != 7)) {
        zend_argument_value_error(2, "must enable functions (1), collations (2) or both (3), optionally with native weights (6 or 7)");
        RETURN_THROWS();
    }
#ifdef BRIDGE_BENCH_LIBRARIES
    if (!zend_string_equals_literal(dsn, "sqlite::memory:")) {
        zend_argument_value_error(1, "library comparisons require a disposable in-memory database");
        RETURN_THROWS();
    }
#endif

    zend_class_entry *pdo = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("pdo"));
    if (!pdo || pdo->type != ZEND_INTERNAL_CLASS || opening) {
        zend_throw_error(NULL, "Bridge requires a non-recursive PDO open");
        RETURN_THROWS();
    }
    for (size_t i = 0; i < ((flags & FUNCTIONS) ? OP_COUNT : 1); i++) {
        if (i == FOLD && (flags & NATIVE_WEIGHTS)) continue;
        const char *class_name = i == FOLD ? "MysqlShim\\Accents" : "MysqlShim\\Functions";
        zend_string *name = zend_string_init(class_name, strlen(class_name), false);
        zend_class_entry *ce = zend_lookup_class(name);
        zend_string_release(name);
        const char *method = callbacks[i].method;
        zend_function *fn = ce ? zend_hash_str_find_ptr(&ce->function_table, method, strlen(method)) : NULL;
        if (!fn || !(fn->common.fn_flags & ZEND_ACC_STATIC) || !(fn->common.fn_flags & ZEND_ACC_PUBLIC)) {
            if (!EG(exception)) {
                zend_throw_error(NULL, "Missing bridge callback %s::%s", class_name, method);
            }
            RETURN_THROWS();
        }
        BRIDGE_G(methods)[i] = fn;
    }

    zval arg;
    ZVAL_STR(&arg, dsn);
    BRIDGE_G(open_flags) = (int)flags;
    opening = execute_data;
#if PHP_VERSION_ID >= 80400
    zend_call_method_with_1_params(NULL, pdo, NULL, "connect", return_value, &arg);
#else
    object_init_ex(return_value, pdo);
    zend_call_method_with_1_params(Z_OBJ_P(return_value), pdo, NULL, "__construct", NULL, &arg);
#endif
    bool missed = opening != NULL;
    opening = NULL;
    if (EG(exception)) {
        RETURN_THROWS();
    }
    if (missed) {
        zend_throw_error(NULL, "PDO SQLite did not run the bridge auto-extension. Check the linked SQLite library");
        RETURN_THROWS();
    }
    BRIDGE_G(connections)++;
}
