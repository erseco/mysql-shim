/* SPDX-License-Identifier: GPL-2.0-or-later */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#include "Zend/zend_exceptions.h"
#include "Zend/zend_smart_str.h"
#include "ext/spl/spl_exceptions.h"

#define VERSION_SQLITE "0.1.0-sqlite-dev"
#define CONNECT_ERROR "Use the explicitly configured local SQLite test database"
#define SERVER_VERSION "8.4.0-sqlite"
#define SESSION_CLASS "mysqlshim\\tests\\mysqli\\session"

static zend_class_entry *connection_ce, *statement_ce, *result_ce, *exception_ce;
static zend_object_handlers handlers;

ZEND_BEGIN_MODULE_GLOBALS(mysqli_sqlite)
    zend_long report, connect_errno;
ZEND_END_MODULE_GLOBALS(mysqli_sqlite)
ZEND_DECLARE_MODULE_GLOBALS(mysqli_sqlite)
#define MS(field) ZEND_MODULE_GLOBALS_ACCESSOR(mysqli_sqlite, field)

/* The GC must see statement bindings, outstanding results and all their potential cycles. */
enum slot { SESSION, CHARSET, STORED, LINK, SQL, TYPES, INPUT, CHUNKS, OUTPUT, COLUMNS, ROWS, COMPUTED, SLOTS };
typedef struct {
    zval refs[SLOTS];
    uint32_t position, params;
    bool closed, prepared, unbuffered, locked, more, running;
    zend_object std;
} handle;

static handle *payload(zend_object *obj)
{
    return (handle *)((char *)obj - XtOffsetOf(handle, std));
}

static zend_object *create(zend_class_entry *ce)
{
    handle *h = zend_object_alloc(sizeof(*h), ce);
    zend_object_std_init(&h->std, ce);
    object_properties_init(&h->std, ce);
    h->std.handlers = &handlers;
    return &h->std;
}

static void drop(zval *value)
{
    zval old;
    ZVAL_COPY_VALUE(&old, value);
    ZVAL_UNDEF(value);
    zval_ptr_dtor(&old);
}

static void unlock(handle *h)
{
    if (h->unbuffered && !Z_ISUNDEF(h->refs[LINK])) {
        payload(Z_OBJ(h->refs[LINK]))->locked = false;
        drop(&h->refs[LINK]);
    }
}

static void release(handle *h)
{
    h->closed = true;
    unlock(h);
    for (unsigned i = 0; i < SLOTS; i++) {
        drop(&h->refs[i]);
    }
}

static void destroy(zend_object *obj)
{
    release(payload(obj));
    zend_object_std_dtor(obj);
}

static HashTable *gc(zend_object *obj, zval **table, int *n)
{
    *table = payload(obj)->refs;
    *n = SLOTS;
    return zend_std_get_properties(obj);
}

/* Expose status as ordinary readable properties, but never let PHP replace them
 * or turn a slot into an arbitrary user reference during a callback. */
static zval *reject_write(zend_object *obj, zend_string *name, zval *value, void **cache_slot)
{
    zend_throw_error(NULL, "Cannot modify read-only property %s::$%s", ZSTR_VAL(obj->ce->name), ZSTR_VAL(name));
    return &EG(error_zval);
}

static void reject_unset(zend_object *obj, zend_string *name, void **cache_slot)
{
    reject_write(obj, name, NULL, cache_slot);
}

static zval *no_pointer(zend_object *obj, zend_string *name, int type, void **cache_slot)
{
    return NULL;
}

static zval *read_status(zend_object *obj, zend_string *name, int type, void **cache_slot, zval *rv)
{
    if (type != BP_VAR_R && type != BP_VAR_IS) return reject_write(obj, name, NULL, cache_slot);
    return zend_std_read_property(obj, name, type, cache_slot, rv);
}

static void set_status(zend_object *obj, const char *name, size_t length, zval *value)
{
    zend_string *key = zend_string_init(name, length, false);
    zend_std_write_property(obj, key, value, NULL);
    zend_string_release(key);
    zval_ptr_dtor(value);
}

static void set_count(zend_object *obj, const char *name, size_t length, zend_long count)
{
    zval value;
    ZVAL_LONG(&value, count);
    set_status(obj, name, length, &value);
}

static void set_message(zend_object *obj, const char *name, size_t length, const char *message)
{
    zval value;
    if (message) {
        ZVAL_STRING(&value, message);
    } else {
        ZVAL_NULL(&value);
    }
    set_status(obj, name, length, &value);
}

static handle *ready(zval *object)
{
    handle *h = payload(Z_OBJ_P(object));
    if (h->closed || h->running) {
        zend_throw_error(NULL, "%s object is closed or in use", ZSTR_VAL(Z_OBJCE_P(object)->name));
        return NULL;
    }
    if ((Z_OBJCE_P(object) == connection_ce && Z_ISUNDEF(h->refs[SESSION]))
        || (Z_OBJCE_P(object) == statement_ce && Z_ISUNDEF(h->refs[LINK]))
        || (Z_OBJCE_P(object) == result_ce && Z_ISUNDEF(h->refs[ROWS]))) {
        zend_throw_error(NULL, "Uninitialized %s", ZSTR_VAL(Z_OBJCE_P(object)->name));
        return NULL;
    }
    return h;
}

static bool call(zval *session, const char *method, uint32_t argc, zval *args, zval *out)
{
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL(SESSION_CLASS));
    zend_function *fn = ce ? zend_hash_str_find_ptr(&ce->function_table, method, strlen(method)) : NULL;
    if (!fn || !(fn->common.fn_flags & ZEND_ACC_PUBLIC) || (session && Z_OBJCE_P(session) != ce)
        || ((fn->common.fn_flags & ZEND_ACC_STATIC) != 0) != (session == NULL)) {
        zend_throw_error(NULL, "Load the experimental mysqli Session.php before connecting");
        return false;
    }
    ZVAL_UNDEF(out);
    zend_call_known_function(fn, session ? Z_OBJ_P(session) : NULL, ce, out, argc, args, NULL);
    if (EG(exception)) {
        zval_ptr_dtor(out);
        return false;
    }
    return true;
}

static void status(zval *object, zend_long no, const char *state, const char *message,
                   zend_long count, zend_long affected, zend_long id)
{
    zend_object *o = Z_OBJ_P(object);
    set_count(o, ZEND_STRL("errno"), no);
    set_message(o, ZEND_STRL("sqlstate"), state);
    set_message(o, ZEND_STRL("error"), message);
    set_count(o, ZEND_STRL("affected_rows"), affected);
    set_count(o, ZEND_STRL("insert_id"), id);
    set_count(o, ZEND_STRL("field_count"), count);
}

static bool fail(zval *link, zval *stmt, zend_long no, const char *state, const char *message)
{
    status(link, no, state, message, 0, -1, 0);
    if (stmt) {
        status(stmt, no, state, message, 0, -1, 0);
    }
    if (MS(report) & 1) {
        if (MS(report) & 2) {
            zend_object *error = zend_throw_exception(exception_ce, message, no);
            if (error) {
                zend_update_property_string(exception_ce, error, ZEND_STRL("sqlstate"), state);
            }
        } else {
            php_error_docref(NULL, E_WARNING, "(%s/%ld): %s", state, (long)no, message);
        }
    }
    return false;
}

static PHP_METHOD(mysqli_sql_exception, getSqlState)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_COPY(zend_read_property(exception_ce, Z_OBJ_P(ZEND_THIS), ZEND_STRL("sqlstate"), false, NULL));
}

static PHP_FUNCTION(mysqli_report)
{
    zend_long flags;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(flags)
    ZEND_PARSE_PARAMETERS_END();
    if (flags & ~3) {
        zend_argument_value_error(1, "supports only MYSQLI_REPORT_OFF, ERROR and STRICT");
        RETURN_THROWS();
    }
    MS(report) = flags;
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_init)
{
    ZEND_PARSE_PARAMETERS_NONE();
    object_init_ex(return_value, connection_ce);
}

static PHP_FUNCTION(mysqli_connect_errno)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG(MS(connect_errno));
}

static PHP_FUNCTION(mysqli_connect_error)
{
    ZEND_PARSE_PARAMETERS_NONE();
    if (MS(connect_errno)) {
        RETURN_STRING(CONNECT_ERROR);
    }
    RETURN_NULL();
}

static void connect_local(INTERNAL_FUNCTION_PARAMETERS, bool real)
{
    zval *link = getThis(), created, db, session = {0};
    zend_string *host = NULL, *user = NULL, *password = NULL, *database = NULL, *socket = NULL;
    zend_long port = 0, flags = 0;
    bool null_port = true;
    if (real) {
        if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "O|S!S!S!S!l!S!l", &link, connection_ce,
            &host, &user, &password, &database, &port, &null_port, &socket, &flags) == FAILURE) {
            RETURN_THROWS();
        }
    } else {
        if (zend_parse_parameters(ZEND_NUM_ARGS(), "|S!S!S!S!l!S!", &host, &user, &password, &database,
                                  &port, &null_port, &socket) == FAILURE) {
            RETURN_THROWS();
        }
        if (link && !ZEND_NUM_ARGS()) {
            return;
        }
    }

    bool standalone = link == NULL;
    if (standalone) {
        object_init_ex(&created, connection_ce);
        link = &created;
    }
    handle *h = payload(Z_OBJ_P(link));
    if (h->closed || h->running || !Z_ISUNDEF(h->refs[SESSION])) {
        zend_throw_error(NULL, "Create a new mysqli object to reconnect");
        RETURN_THROWS();
    }
    ZVAL_NULL(&session);
    if (host && (zend_string_equals_literal(host, "localhost") || zend_string_equals_literal(host, "127.0.0.1"))
        && database && (!password || !ZSTR_LEN(password)) && (port == 0 || port == 3306)
        && (!socket || !ZSTR_LEN(socket)) && flags == 0) {
        ZVAL_STR(&db, database);
        h->running = true;
        bool ok = call(NULL, "open", 1, &db, &session);
        h->running = false;
        if (!ok) {
            if (standalone) zval_ptr_dtor(&created);
            RETURN_THROWS();
        }
    }
    if (Z_TYPE(session) != IS_OBJECT) {
        MS(connect_errno) = 2002;
        set_count(Z_OBJ_P(link), ZEND_STRL("connect_errno"), 2002);
        zval_ptr_dtor(&session);
        set_message(Z_OBJ_P(link), ZEND_STRL("connect_error"), CONNECT_ERROR);
        fail(link, NULL, 2002, "HY000", CONNECT_ERROR);
        if (standalone) zval_ptr_dtor(&created);
        RETURN_FALSE;
    }
    ZVAL_COPY_VALUE(&h->refs[SESSION], &session);
    MS(connect_errno) = 0;
    set_count(Z_OBJ_P(link), ZEND_STRL("connect_errno"), 0);
    ZVAL_STRING(&h->refs[CHARSET], "utf8mb4");
    set_message(Z_OBJ_P(link), ZEND_STRL("connect_error"), NULL);
    status(link, 0, "00000", "", 0, 0, 0);
    if (standalone) {
        RETURN_COPY_VALUE(&created);
    }
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_connect)
{
    connect_local(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static PHP_FUNCTION(mysqli_real_connect)
{
    connect_local(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

enum execution { QUERY, USE_RESULT, REAL, BATCH, NEXT, PREPARED };

static bool response(zval *link, zval *stmt, enum execution mode, zval *answer, zval *out)
{
    zval *v[7];
    if (Z_TYPE_P(answer) != IS_ARRAY) {
        goto invalid;
    }
    for (unsigned i = 0; i < 7; i++) {
        v[i] = zend_hash_index_find(Z_ARR_P(answer), i);
        if (!v[i] && i < 3) {
            goto invalid;
        }
    }
    handle *h = payload(Z_OBJ_P(link));
    if (Z_TYPE_P(v[0]) != IS_LONG) goto invalid;
    if (Z_LVAL_P(v[0])) {
        if (Z_TYPE_P(v[1]) != IS_STRING || Z_TYPE_P(v[2]) != IS_STRING) goto invalid;
        h->more = false;
        return fail(link, stmt, Z_LVAL_P(v[0]), Z_STRVAL_P(v[1]), Z_STRVAL_P(v[2]));
    }
    if (Z_TYPE_P(v[1]) != IS_ARRAY || Z_TYPE_P(v[2]) != IS_ARRAY || !v[3] || Z_TYPE_P(v[3]) != IS_ARRAY
        || !v[4] || Z_TYPE_P(v[4]) != IS_LONG || !v[5] || Z_TYPE_P(v[5]) != IS_LONG || !v[6]) goto invalid;

    h->more = zend_is_true(v[6]);
    zend_long fields = zend_hash_num_elements(Z_ARR_P(v[1]));
    zend_long rows = zend_hash_num_elements(Z_ARR_P(v[2]));
    zend_long affected = fields ? (mode == USE_RESULT ? -1 : rows) : Z_LVAL_P(v[4]);
    status(link, 0, "00000", "", fields, affected, Z_LVAL_P(v[5]));
    if (stmt) {
        status(stmt, 0, "00000", "", fields, affected, Z_LVAL_P(v[5]));
    }
    if (fields) {
        zval object;
        object_init_ex(&object, result_ce);
        handle *r = payload(Z_OBJ(object));
        ZVAL_COPY(&r->refs[COLUMNS], v[1]);
        ZVAL_COPY(&r->refs[ROWS], v[2]);
        ZVAL_COPY(&r->refs[COMPUTED], v[3]);
        r->prepared = stmt != NULL;
        r->unbuffered = mode == USE_RESULT;
        if (r->unbuffered) {
            h->locked = true;
            ZVAL_COPY(&r->refs[LINK], link);
        }
        set_count(&r->std, ZEND_STRL("num_rows"), r->unbuffered ? 0 : rows);
        set_count(&r->std, ZEND_STRL("field_count"), fields);
        set_count(&r->std, ZEND_STRL("type"), r->unbuffered ? 1 : 0);
        if (mode == QUERY || mode == USE_RESULT) {
            ZVAL_COPY_VALUE(out, &object);
            return true;
        }
        handle *owner = stmt ? payload(Z_OBJ_P(stmt)) : h;
        ZVAL_COPY_VALUE(&owner->refs[STORED], &object);
    }
    ZVAL_TRUE(out);
    return true;

invalid:
    zend_throw_error(NULL, "Invalid response from the experimental mysqli session");
    return false;
}

/* Route every operation once through the same Engine, including DDL and transaction commands. */
static void run(zval *link, zval *stmt, enum execution mode, zend_string *sql, zval *binding, zval *out)
{
    handle *h = ready(link);
    if (!h) return;
    if (h->locked || !Z_ISUNDEF(h->refs[STORED]) || (mode != NEXT && h->more)) {
        ZVAL_FALSE(out);
        fail(link, stmt, 2014, "HY000", "Commands out of sync");
        return;
    }
    if (mode == NEXT && !h->more) {
        ZVAL_FALSE(out);
        return;
    }
    zval args[2], result;
    if (sql) ZVAL_STR(&args[0], sql);
    if (binding) {
        ZVAL_COPY_VALUE(&args[1], binding);
    } else {
        ZVAL_NULL(&args[1]);
    }
    h->running = true;
    bool ok = call(&h->refs[SESSION], mode == BATCH ? "batch" : mode == NEXT ? "next" : "execute",
                   mode == BATCH ? 1 : mode == NEXT ? 0 : 2, args, &result);
    if (ok) {
        if (!response(link, stmt, mode, &result, out)) {
            ZVAL_FALSE(out);
        }
        zval_ptr_dtor(&result);
    }
    h->running = false;
}

static PHP_FUNCTION(mysqli_query)
{
    zval *link;
    zend_string *sql;
    zend_long mode = 0;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OS|l", &link, connection_ce, &sql, &mode) == FAILURE) {
        RETURN_THROWS();
    }
    if (mode != 0 && mode != 1) {
        zend_value_error("Only MYSQLI_STORE_RESULT and MYSQLI_USE_RESULT are supported");
        RETURN_THROWS();
    }
    run(link, NULL, mode ? USE_RESULT : QUERY, sql, NULL, return_value);
}

static void deferred_query(INTERNAL_FUNCTION_PARAMETERS, enum execution mode)
{
    zval *link;
    zend_string *sql;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OS", &link, connection_ce, &sql) == FAILURE) {
        RETURN_THROWS();
    }
    run(link, NULL, mode, sql, NULL, return_value);
}

static PHP_FUNCTION(mysqli_real_query)
{
    deferred_query(INTERNAL_FUNCTION_PARAM_PASSTHRU, REAL);
}

static PHP_FUNCTION(mysqli_multi_query)
{
    deferred_query(INTERNAL_FUNCTION_PARAM_PASSTHRU, BATCH);
}

#define REQUIRE_OBJECT(var, ce) \
    zval *var; \
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "O", &var, ce) == FAILURE || !ready(var)) { \
        RETURN_THROWS(); \
    }

static PHP_FUNCTION(mysqli_more_results)
{
    REQUIRE_OBJECT(link, connection_ce)
    RETURN_BOOL(payload(Z_OBJ_P(link))->more);
}

static PHP_FUNCTION(mysqli_next_result)
{
    REQUIRE_OBJECT(link, connection_ce)
    run(link, NULL, NEXT, NULL, NULL, return_value);
}

static void take_result(zval *object, zval *out)
{
    zval *stored = &payload(Z_OBJ_P(object))->refs[STORED];
    if (Z_ISUNDEF_P(stored)) {
        ZVAL_FALSE(out);
    } else {
        ZVAL_COPY_VALUE(out, stored);
        ZVAL_UNDEF(stored);
    }
}

static PHP_FUNCTION(mysqli_store_result)
{
    REQUIRE_OBJECT(link, connection_ce)
    take_result(link, return_value);
}

static PHP_FUNCTION(mysqli_close)
{
    REQUIRE_OBJECT(link, connection_ce)
    release(payload(Z_OBJ_P(link)));
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_sqlite_diagnostics)
{
    REQUIRE_OBJECT(link, connection_ce)
    call(&payload(Z_OBJ_P(link))->refs[SESSION], "diagnostics", 0, NULL, return_value);
}
static PHP_FUNCTION(mysqli_set_charset)
{
    zval *link;
    zend_string *charset;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OS", &link, connection_ce, &charset) == FAILURE
        || !ready(link)) {
        RETURN_THROWS();
    }
    if (!zend_string_equals_literal_ci(charset, "utf8mb4") && !zend_string_equals_literal_ci(charset, "utf8")
        && !zend_string_equals_literal_ci(charset, "utf8mb3")) {
        RETURN_BOOL(fail(link, NULL, 2019, "HY000", "Only UTF-8 is supported"));
    }
    zval *value = &payload(Z_OBJ_P(link))->refs[CHARSET];
    drop(value);
    ZVAL_STR_COPY(value, charset);
    status(link, 0, "00000", "", 0, 0, 0);
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_character_set_name)
{
    REQUIRE_OBJECT(link, connection_ce)
    RETURN_COPY(&payload(Z_OBJ_P(link))->refs[CHARSET]);
}

static PHP_FUNCTION(mysqli_options)
{
    zval *link, *value;
    zend_long option;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "Olz", &link, connection_ce, &option, &value) == FAILURE) {
        RETURN_THROWS();
    }
    RETURN_BOOL(fail(link, NULL, 2054, "HY000", "MySQL client options are unsupported"));
}

static PHP_FUNCTION(mysqli_real_escape_string)
{
    zval *link;
    zend_string *text;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OS", &link, connection_ce, &text) == FAILURE
        || !ready(link)) {
        RETURN_THROWS();
    }
    smart_str output = {0};
    for (size_t i = 0; i < ZSTR_LEN(text); i++) {
        char c = ZSTR_VAL(text)[i];
        switch (c) {
            case '\0': c = '0'; break;
            case '\n': c = 'n'; break;
            case '\r': c = 'r'; break;
            case '\x1a': c = 'Z'; break;
            case '\\': case '\'': case '"': break;
            default:
                smart_str_appendc(&output, c);
                continue;
        }
        smart_str_appendc(&output, '\\');
        smart_str_appendc(&output, c);
    }
    RETURN_STR(smart_str_extract(&output));
}

static void transaction(INTERNAL_FUNCTION_PARAMETERS, const char *sql)
{
    zval *link;
    zend_long flags = 0;
    zend_string *name = NULL;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "O|lS!", &link, connection_ce, &flags, &name) == FAILURE
        || !ready(link)) {
        RETURN_THROWS();
    }
    if (flags || name) {
        RETURN_BOOL(fail(link, NULL, 1235, "42000", "Transaction flags and names are unsupported"));
    }
    zend_string *command = zend_string_init(sql, strlen(sql), false);
    run(link, NULL, QUERY, command, NULL, return_value);
    zend_string_release(command);
}

static PHP_FUNCTION(mysqli_begin_transaction)
{
    transaction(INTERNAL_FUNCTION_PARAM_PASSTHRU, "START TRANSACTION");
}

static PHP_FUNCTION(mysqli_commit)
{
    transaction(INTERNAL_FUNCTION_PARAM_PASSTHRU, "COMMIT");
}

static PHP_FUNCTION(mysqli_rollback)
{
    transaction(INTERNAL_FUNCTION_PARAM_PASSTHRU, "ROLLBACK");
}

static PHP_FUNCTION(mysqli_autocommit)
{
    zval *link;
    bool enabled;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "Ob", &link, connection_ce, &enabled) == FAILURE) {
        RETURN_THROWS();
    }
    const char *sql = enabled ? "SET autocommit=1" : "SET autocommit=0";
    zend_string *command = zend_string_init(sql, strlen(sql), false);
    run(link, NULL, QUERY, command, NULL, return_value);
    zend_string_release(command);
}

/* Plain text protocol numbers are strings. Binary protocol results keep Engine types. */
static bool field(handle *r, uint32_t i, zval *value, zval *out)
{
    if (!r->prepared && Z_TYPE_P(value) == IS_LONG) {
        ZVAL_STR(out, zend_long_to_str(Z_LVAL_P(value)));
    } else if (!r->prepared && Z_TYPE_P(value) == IS_DOUBLE) {
        zval args[2], *computed = zend_hash_index_find(Z_ARR(r->refs[COMPUTED]), i);
        ZVAL_COPY_VALUE(&args[0], value);
        ZVAL_BOOL(&args[1], computed && !zend_is_true(computed));
        if (!call(NULL, "number", 2, args, out)) return false;
    } else {
        ZVAL_COPY(out, value);
    }
    return true;
}

static void fetch(handle *r, zend_long mode, zval *out)
{
    zval *row = zend_hash_index_find(Z_ARR(r->refs[ROWS]), r->position);
    if (!row) {
        if (r->unbuffered && !Z_ISUNDEF(r->refs[LINK])) {
            set_count(&r->std, ZEND_STRL("num_rows"), r->position);
            set_count(Z_OBJ(r->refs[LINK]), ZEND_STRL("affected_rows"), r->position);
            unlock(r);
        }
        ZVAL_NULL(out);
        return;
    }
    uint32_t count = zend_hash_num_elements(Z_ARR(r->refs[COLUMNS]));
    array_init_size(out, count);
    r->running = true;
    for (uint32_t i = 0; i < count; i++) {
        zval *column = zend_hash_index_find(Z_ARR(r->refs[COLUMNS]), i);
        zval *item = Z_TYPE_P(row) == IS_ARRAY ? zend_hash_index_find(Z_ARR_P(row), i) : NULL;
        if (!column || Z_TYPE_P(column) != IS_STRING || !item) {
            zend_throw_error(NULL, "Invalid mysqli row");
            break;
        }
        zval value;
        if (!field(r, i, item, &value)) break;
        if (mode & 2) {
            if (mode & 1) Z_TRY_ADDREF(value);
            zend_hash_index_update(Z_ARR_P(out), i, &value);
        }
        if (mode & 1) {
            zend_symtable_update(Z_ARR_P(out), Z_STR_P(column), &value);
        }
    }
    r->running = false;
    r->position++;
}

enum shape { ASSOCIATIVE, NUMERIC, BOTH, OBJECT, ALL };
static void read_rows(INTERNAL_FUNCTION_PARAMETERS, enum shape shape)
{
    zval *object;
    zend_long mode = shape == BOTH ? 3 : shape == ALL || shape == NUMERIC ? 2 : 1;
    const char *format = shape == BOTH || shape == ALL ? "O|l" : "O";
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), format, &object, result_ce, &mode) == FAILURE) {
        RETURN_THROWS();
    }
    if (mode < 1 || mode > 3) {
        zend_value_error("Expected MYSQLI_ASSOC, MYSQLI_NUM or MYSQLI_BOTH");
        RETURN_THROWS();
    }
    handle *r = ready(object);
    if (!r) RETURN_THROWS();
    if (shape == ALL) {
        array_init(return_value);
        for (;;) {
            zval row;
            fetch(r, mode, &row);
            if (EG(exception)) {
                zval_ptr_dtor(&row);
                RETURN_THROWS();
            }
            if (Z_TYPE(row) == IS_NULL) return;
            add_next_index_zval(return_value, &row);
        }
    }
    fetch(r, mode, return_value);
    if (shape == OBJECT && !EG(exception) && Z_TYPE_P(return_value) == IS_ARRAY) {
        convert_to_object(return_value);
    }
}

static PHP_FUNCTION(mysqli_fetch_assoc)
{
    read_rows(INTERNAL_FUNCTION_PARAM_PASSTHRU, ASSOCIATIVE);
}

static PHP_FUNCTION(mysqli_fetch_row)
{
    read_rows(INTERNAL_FUNCTION_PARAM_PASSTHRU, NUMERIC);
}

static PHP_FUNCTION(mysqli_fetch_array)
{
    read_rows(INTERNAL_FUNCTION_PARAM_PASSTHRU, BOTH);
}

static PHP_FUNCTION(mysqli_fetch_all)
{
    read_rows(INTERNAL_FUNCTION_PARAM_PASSTHRU, ALL);
}

static PHP_FUNCTION(mysqli_fetch_object)
{
    read_rows(INTERNAL_FUNCTION_PARAM_PASSTHRU, OBJECT);
}

static PHP_FUNCTION(mysqli_num_rows)
{
    REQUIRE_OBJECT(object, result_ce)
    handle *r = payload(Z_OBJ_P(object));
    if (r->unbuffered && !Z_ISUNDEF(r->refs[LINK])) {
        zend_throw_error(NULL, "Cannot count an active MYSQLI_USE_RESULT cursor");
        RETURN_THROWS();
    }
    RETURN_LONG(zend_hash_num_elements(Z_ARR(r->refs[ROWS])));
}

static PHP_FUNCTION(mysqli_data_seek)
{
    zval *object;
    zend_long offset;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "Ol", &object, result_ce, &offset) == FAILURE) {
        RETURN_THROWS();
    }
    handle *r = ready(object);
    if (!r) RETURN_THROWS();
    if (r->unbuffered) {
        zend_throw_error(NULL, "Cannot seek an unbuffered result");
        RETURN_THROWS();
    }
    if (offset < 0) {
        zend_value_error("Offset must be non-negative");
        RETURN_THROWS();
    }
    if ((zend_ulong)offset >= zend_hash_num_elements(Z_ARR(r->refs[ROWS]))) {
        RETURN_FALSE;
    }
    r->position = (uint32_t)offset;
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_free_result)
{
    REQUIRE_OBJECT(object, result_ce)
    release(payload(Z_OBJ_P(object)));
}
static PHP_FUNCTION(mysqli_prepare)
{
    zval *link, arg, count;
    zend_string *sql;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OS", &link, connection_ce, &sql) == FAILURE
        || !ready(link)) {
        RETURN_THROWS();
    }
    ZVAL_STR(&arg, sql);
    if (!call(NULL, "parameters", 1, &arg, &count)) RETURN_THROWS();
    if (Z_TYPE(count) != IS_LONG || Z_LVAL(count) < 0 || (zend_ulong)Z_LVAL(count) > UINT32_MAX) {
        zval_ptr_dtor(&count);
        RETURN_BOOL(fail(link, NULL, 1064, "42000", "Expected one statement"));
    }
    object_init_ex(return_value, statement_ce);
    handle *s = payload(Z_OBJ_P(return_value));
    ZVAL_COPY(&s->refs[LINK], link);
    ZVAL_STR_COPY(&s->refs[SQL], sql);
    s->params = (uint32_t)Z_LVAL(count);
    set_count(&s->std, ZEND_STRL("param_count"), s->params);
    status(link, 0, "00000", "", 0, 0, 0);
}

static void bind_references(INTERNAL_FUNCTION_PARAMETERS, bool output)
{
    zval *object, *arguments;
    zend_string *types = NULL;
    uint32_t count;
    if (output) {
        if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "O+", &object, statement_ce,
                                         &arguments, &count) == FAILURE) RETURN_THROWS();
    } else {
        if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OS+", &object, statement_ce,
                                         &types, &arguments, &count) == FAILURE) RETURN_THROWS();
    }
    handle *s = ready(object);
    if (!s) RETURN_THROWS();
    if (!output) {
        if (!types || ZSTR_LEN(types) != count || count != s->params) {
            zend_argument_count_error("Expected one type and one variable per parameter");
            RETURN_THROWS();
        }
        for (uint32_t i = 0; i < count; i++) {
            char type = ZSTR_VAL(types)[i];
            if (type != 's' && type != 'd' && type != 'b' && type != 'i') {
                zend_value_error("Expected only i, d, s or b parameter types");
                RETURN_THROWS();
            }
        }
    }
    zval refs;
    array_init_size(&refs, count);
    for (uint32_t i = 0; i < count; i++) {
        if (!Z_ISREF(arguments[i])) {
            zval_ptr_dtor(&refs);
            zend_throw_error(NULL, "Expected references for bound variables");
            RETURN_THROWS();
        }
        Z_TRY_ADDREF(arguments[i]);
        add_next_index_zval(&refs, &arguments[i]);
    }
    s->running = true;
    zval *target = &s->refs[output ? OUTPUT : INPUT];
    drop(target);
    ZVAL_COPY_VALUE(target, &refs);
    if (!output) {
        drop(&s->refs[TYPES]);
        drop(&s->refs[CHUNKS]);
        ZVAL_STR_COPY(&s->refs[TYPES], types);
        array_init(&s->refs[CHUNKS]);
    }
    s->running = false;
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_stmt_bind_param)
{
    bind_references(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static PHP_FUNCTION(mysqli_stmt_bind_result)
{
    bind_references(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

static PHP_FUNCTION(mysqli_stmt_send_long_data)
{
    zval *object;
    zend_long index;
    zend_string *chunk;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "OlS", &object, statement_ce, &index, &chunk) == FAILURE) {
        RETURN_THROWS();
    }
    handle *s = ready(object);
    if (!s) RETURN_THROWS();
    if (index < 0 || (zend_ulong)index >= s->params || Z_ISUNDEF(s->refs[TYPES])
        || Z_STRVAL(s->refs[TYPES])[index] != 'b') {
        zend_value_error("Expected a bound binary parameter");
        RETURN_THROWS();
    }
    HashTable *chunks = Z_ARR(s->refs[CHUNKS]);
    zval value, *previous = zend_hash_index_find(chunks, index);
    if (previous) {
        ZVAL_STR(&value, zend_string_concat2(Z_STRVAL_P(previous), Z_STRLEN_P(previous), ZSTR_VAL(chunk), ZSTR_LEN(chunk)));
    } else {
        ZVAL_STR_COPY(&value, chunk);
    }
    zend_hash_index_update(chunks, index, &value);
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_stmt_execute)
{
    zval *object, *values = NULL;
    if (zend_parse_method_parameters(ZEND_NUM_ARGS(), getThis(), "O|a!", &object, statement_ce, &values) == FAILURE) {
        RETURN_THROWS();
    }
    handle *s = ready(object);
    if (!s) RETURN_THROWS();
    zval *link = &s->refs[LINK];
    if (values && (!zend_array_is_list(Z_ARR_P(values)) || zend_hash_num_elements(Z_ARR_P(values)) != s->params)) {
        zend_value_error("Expected one positional value per parameter");
        RETURN_THROWS();
    }
    if (s->params && !values && Z_ISUNDEF(s->refs[INPUT])) {
        RETURN_BOOL(fail(link, object, 2031, "HY000", "No data supplied for parameters"));
    }
    s->running = true;
    drop(&s->refs[STORED]);
    if (values && s->params) {
        /* As in mysqlnd, execute($params) replaces the previous bindings. */
        zend_string *types = zend_string_alloc(s->params, false);
        memset(ZSTR_VAL(types), 's', s->params);
        ZSTR_VAL(types)[s->params] = '\0';
        drop(&s->refs[TYPES]);
        drop(&s->refs[INPUT]);
        drop(&s->refs[CHUNKS]);
        ZVAL_STR(&s->refs[TYPES], types);
        ZVAL_COPY(&s->refs[INPUT], values);
        array_init(&s->refs[CHUNKS]);
        if (EG(exception)) {
            s->running = false;
            RETURN_THROWS();
        }
    }
    zval binding;
    ZVAL_UNDEF(&binding);
    if (s->params) {
        array_init_size(&binding, 3);
        Z_TRY_ADDREF(s->refs[TYPES]);
        add_next_index_zval(&binding, &s->refs[TYPES]);
        Z_TRY_ADDREF(s->refs[INPUT]);
        add_next_index_zval(&binding, &s->refs[INPUT]);
        add_next_index_zval(&binding, &s->refs[CHUNKS]);
        array_init(&s->refs[CHUNKS]);
    }
    run(link, object, PREPARED, Z_STR(s->refs[SQL]), s->params ? &binding : NULL, return_value);
    zval_ptr_dtor(&binding);
    s->running = false;
}

static PHP_FUNCTION(mysqli_stmt_get_result)
{
    REQUIRE_OBJECT(stmt, statement_ce)
    take_result(stmt, return_value);
}

static PHP_FUNCTION(mysqli_stmt_fetch)
{
    REQUIRE_OBJECT(stmt, statement_ce)
    handle *s = payload(Z_OBJ_P(stmt));
    if (Z_ISUNDEF(s->refs[STORED])) RETURN_NULL();
    handle *r = payload(Z_OBJ(s->refs[STORED]));
    if (Z_ISUNDEF(s->refs[OUTPUT])
        || zend_hash_num_elements(Z_ARR(s->refs[OUTPUT])) != zend_hash_num_elements(Z_ARR(r->refs[COLUMNS]))) {
        zend_argument_count_error("Bind one output variable per column before fetching");
        RETURN_THROWS();
    }
    zval row = {0};
    fetch(r, 2, &row);
    if (Z_TYPE(row) != IS_ARRAY) RETURN_NULL();
    s->running = true;
    if (!EG(exception)) {
        zval *target;
        uint32_t i = 0;
        ZEND_HASH_FOREACH_VAL(Z_ARR(s->refs[OUTPUT]), target) {
            zval *value = zend_hash_index_find(Z_ARR(row), i++);
            if (!value) {
                zend_throw_error(NULL, "Missing output column");
                break;
            }
            ZEND_TRY_ASSIGN_REF_COPY(target, value);
            if (EG(exception)) break;
        } ZEND_HASH_FOREACH_END();
    }
    s->running = false;
    zval_ptr_dtor(&row);
    if (EG(exception)) RETURN_THROWS();
    RETURN_TRUE;
}

static PHP_FUNCTION(mysqli_stmt_close)
{
    REQUIRE_OBJECT(stmt, statement_ce)
    release(payload(Z_OBJ_P(stmt)));
    RETURN_TRUE;
}

#define GETTER(name, ce, field_name) \
    static PHP_FUNCTION(name) { \
        REQUIRE_OBJECT(object, ce) \
        RETURN_COPY(zend_read_property(ce, Z_OBJ_P(object), ZEND_STRL(field_name), false, NULL)); \
    }
GETTER(mysqli_errno, connection_ce, "errno")
GETTER(mysqli_error, connection_ce, "error")
GETTER(mysqli_sqlstate, connection_ce, "sqlstate")
GETTER(mysqli_insert_id, connection_ce, "insert_id")
GETTER(mysqli_affected_rows, connection_ce, "affected_rows")
GETTER(mysqli_field_count, connection_ce, "field_count")
GETTER(mysqli_get_server_info, connection_ce, "server_info")
GETTER(mysqli_num_fields, result_ce, "field_count")
GETTER(mysqli_stmt_errno, statement_ce, "errno")
GETTER(mysqli_stmt_error, statement_ce, "error")
GETTER(mysqli_stmt_sqlstate, statement_ce, "sqlstate")
GETTER(mysqli_stmt_insert_id, statement_ce, "insert_id")
GETTER(mysqli_stmt_affected_rows, statement_ce, "affected_rows")
GETTER(mysqli_stmt_param_count, statement_ce, "param_count")
#undef GETTER

#include "api.h"

static void common_properties(zend_class_entry *ce)
{
    zend_declare_property_long(ce, ZEND_STRL("errno"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_long(ce, ZEND_STRL("affected_rows"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_long(ce, ZEND_STRL("insert_id"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_long(ce, ZEND_STRL("field_count"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_string(ce, ZEND_STRL("error"), "", ZEND_ACC_PUBLIC);
    zend_declare_property_string(ce, ZEND_STRL("sqlstate"), "00000", ZEND_ACC_PUBLIC);
}

static zend_class_entry *register_handle(const char *name, const zend_function_entry *methods)
{
    zend_class_entry tmp;
    INIT_CLASS_ENTRY_EX(tmp, name, strlen(name), methods);
    zend_class_entry *ce = zend_register_internal_class(&tmp);
    ce->create_object = create;
    ce->ce_flags |= ZEND_ACC_FINAL | ZEND_ACC_NOT_SERIALIZABLE | ZEND_ACC_NO_DYNAMIC_PROPERTIES;
    return ce;
}

static PHP_MINIT_FUNCTION(mysqli_sqlite)
{
    memcpy(&handlers, zend_get_std_object_handlers(), sizeof(handlers));
    handlers.offset = XtOffsetOf(handle, std);
    handlers.free_obj = destroy;
    handlers.get_gc = gc;
    handlers.clone_obj = NULL;
    handlers.write_property = reject_write;
    handlers.read_property = read_status;
    handlers.unset_property = reject_unset;
    handlers.get_property_ptr_ptr = no_pointer;

    connection_ce = register_handle("mysqli", connection_methods);
    common_properties(connection_ce);
    zend_declare_property_long(connection_ce, ZEND_STRL("connect_errno"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_null(connection_ce, ZEND_STRL("connect_error"), ZEND_ACC_PUBLIC);
    zend_declare_property_string(connection_ce, ZEND_STRL("server_info"), SERVER_VERSION, ZEND_ACC_PUBLIC);
    zend_declare_property_long(connection_ce, ZEND_STRL("server_version"), 80400, ZEND_ACC_PUBLIC);
    statement_ce = register_handle("mysqli_stmt", statement_methods);
    common_properties(statement_ce);
    zend_declare_property_long(statement_ce, ZEND_STRL("param_count"), 0, ZEND_ACC_PUBLIC);
    result_ce = register_handle("mysqli_result", result_methods);
    zend_declare_property_long(result_ce, ZEND_STRL("num_rows"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_long(result_ce, ZEND_STRL("field_count"), 0, ZEND_ACC_PUBLIC);
    zend_declare_property_long(result_ce, ZEND_STRL("type"), 0, ZEND_ACC_PUBLIC);
    zend_class_entry tmp;
    INIT_CLASS_ENTRY(tmp, "mysqli_sql_exception", exception_methods);
    exception_ce = zend_register_internal_class_ex(&tmp, spl_ce_RuntimeException);
    exception_ce->ce_flags |= ZEND_ACC_FINAL;
    zend_declare_property_string(exception_ce, ZEND_STRL("sqlstate"), "00000", ZEND_ACC_PROTECTED);

    REGISTER_LONG_CONSTANT("MYSQLI_STORE_RESULT", 0, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_USE_RESULT", 1, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_ASSOC", 1, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_NUM", 2, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_BOTH", 3, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_REPORT_OFF", 0, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_REPORT_ERROR", 1, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_REPORT_STRICT", 2, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_CLIENT_COMPRESS", 32, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_CLIENT_SSL", 2048, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT", 1073741824, CONST_PERSISTENT);
    REGISTER_LONG_CONSTANT("MYSQLI_OPT_CONNECT_TIMEOUT", 0, CONST_PERSISTENT);
    return SUCCESS;
}

static PHP_RINIT_FUNCTION(mysqli_sqlite)
{
#if defined(ZTS) && defined(COMPILE_DL_MYSQLI_SQLITE)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    MS(report) = 3;
    MS(connect_errno) = 0;
    return SUCCESS;
}

/* The shared object has a distinct file name. PHP refuses to load two modules called mysqli. */
zend_module_entry mysqli_sqlite_module_entry = {
    STANDARD_MODULE_HEADER,
    "mysqli",
    functions,
    PHP_MINIT(mysqli_sqlite),
    NULL,
    PHP_RINIT(mysqli_sqlite),
    NULL, NULL,
    VERSION_SQLITE,
    ZEND_MODULE_GLOBALS(mysqli_sqlite),
    NULL, NULL, NULL,
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_MYSQLI_SQLITE
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(mysqli_sqlite)
#endif
