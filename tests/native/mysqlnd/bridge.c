/* Test-only in-process backend. Load only in an isolated CLI, never as a system extension. */
#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#include "SAPI.h"
#include "Zend/zend_interfaces.h"
#include "ext/mysqlnd/mysqlnd.h"
#include "ext/mysqlnd/mysqlnd_ext_plugin.h"
#include "ext/mysqlnd/mysqlnd_alloc.h"
#include "ext/mysqlnd/mysqlnd_connection.h"
#include "ext/mysqlnd/mysqlnd_result.h"
#include "ext/mysqlnd/mysqlnd_result_meta.h"

#define LAB_HOST "bridge.invalid"

static unsigned int slot;
static MYSQLND_CLASS_METHODS_TYPE(mysqlnd_conn_data) *base, hooks;

typedef struct {
    zval session;
    bool running, multi, streaming;
} bridge_connection;

typedef struct {
    zval rows, computed;
    zend_class_entry *session_ce;
    bool native;
    func_mysqlnd_res__free_result_contents release;
} bridge_rows;

static enum_func_status reject(MYSQLND_CONN_DATA *conn, unsigned int code, const char *reason)
{
    SET_CLIENT_ERROR(conn->error_info, code, "HY000", reason);
    return FAIL;
}

static enum_func_status bridge_connect(MYSQLND_CONN_DATA *conn, MYSQLND_CSTRING host,
    MYSQLND_CSTRING user, MYSQLND_CSTRING password, MYSQLND_CSTRING database,
    unsigned int port, MYSQLND_CSTRING socket, unsigned int flags)
{
    void **data = mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    /* mysqli_init always uses the persistent allocator, even for ordinary real_connect. */
    zend_execute_data *call = EG(current_execute_data);
    if (conn->persistent && (INI_BOOL("mysqli.allow_persistent") || !call || !call->func ||
        call->func->type != ZEND_INTERNAL_FUNCTION || !call->func->internal_function.module ||
        strcmp(call->func->internal_function.module->name, "mysqli"))) {
        return reject(conn, 2002, "Disable mysqli.allow_persistent for mysqli_init. No connection pooling");
    }
    if (!data || *data || user.l || password.l || host.l != sizeof(LAB_HOST) - 1 ||
        memcmp(host.s, LAB_HOST, host.l) != 0 || (port != 0 && port != 3306)) {
        return reject(conn, 2002, "Only nonpersistent connections to " LAB_HOST " are supported");
    }

    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("mysqlshim\\tests\\mysqlnd\\session"));
    if (!ce || !zend_hash_str_exists(&ce->function_table, ZEND_STRL("open"))) {
        return reject(conn, 2002, "Require the test Session before connecting");
    }
    zval db, session;
    if (database.l) {
        ZVAL_STRINGL(&db, database.s, database.l);
    } else {
        ZVAL_EMPTY_STRING(&db);
    }
    ZVAL_UNDEF(&session);
    zend_call_method_with_1_params(NULL, ce, NULL, "open", &session, &db);
    zval_ptr_dtor(&db);
    if (EG(exception) || Z_TYPE(session) != IS_OBJECT || Z_OBJCE(session) != ce) {
        zval_ptr_dtor(&session);
        return reject(conn, 2002, "Set the explicit SQLite path and matching database name");
    }

    bridge_connection *ctx = ecalloc(1, sizeof(*ctx));
    ZVAL_COPY_VALUE(&ctx->session, &session);
    *data = ctx;
    conn->charset = conn->greet_charset = mysqlnd_find_charset_name("utf8mb4");
    conn->server_version = mnd_pestrdup("8.4.0-bridge", conn->persistent);
    conn->host_info = mnd_pestrdup("In-process test backend", conn->persistent);
    SET_EMPTY_ERROR(conn->error_info);
    return PASS;
}

static void bridge_detach(MYSQLND_CONN_DATA *conn)
{
    void **data = mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    if (data && *data) {
        bridge_connection *ctx = *data;
        *data = NULL;
        zval_ptr_dtor(&ctx->session);
        efree(ctx);
    }
}

/* A buffered result may keep the mysqlnd handle alive after the client disconnects. */
static enum_func_status bridge_close(MYSQLND_CONN_DATA *conn)
{
    bridge_detach(conn);
    return base->send_close(conn);
}

static void bridge_free(MYSQLND_CONN_DATA *conn)
{
    bridge_detach(conn);
    base->free_contents(conn);
}

static enum_func_status bridge_charset(MYSQLND_CONN_DATA *conn, const char *charset)
{
    if (strcasecmp(charset, "utf8mb4") != 0) {
        return reject(conn, 2019, "Only utf8mb4 is supported");
    }
    SET_EMPTY_ERROR(conn->error_info);
    return PASS;
}

static void bridge_release(MYSQLND_RES *result)
{
    bridge_rows *buf = *mysqlnd_plugin_get_plugin_result_data(result, slot);
    zval_ptr_dtor(&buf->rows);
    zval_ptr_dtor(&buf->computed);
    buf->release(result);
}

static enum_func_status bridge_copy(MYSQLND_RES *result, bridge_rows *buf, zval *values,
    zval **row, size_t *lengths, bool *fetched)
{
    if (!values || Z_TYPE_P(values) != IS_ARRAY || !zend_array_is_list(Z_ARRVAL_P(values)) ||
        zend_hash_num_elements(Z_ARRVAL_P(values)) != result->field_count) {
        return FAIL;
    }
    if (row) {
        *row = result->row_data;
        for (unsigned int i = 0; i < result->field_count; i++) {
            zval *value = zend_hash_index_find(Z_ARRVAL_P(values), i);
            zval *field = &result->row_data[i];
            if (!buf->native && Z_TYPE_P(value) == IS_DOUBLE) {
                /* Match the PHP adapter even if an application changes precision. */
                zval exact, *computed = zend_hash_index_find(Z_ARR(buf->computed), i);
                ZVAL_BOOL(&exact, computed && !zend_is_true(computed));
                ZVAL_UNDEF(field);
                zend_call_method_with_2_params(NULL, buf->session_ce, NULL, "number", field, value, &exact);
                if (UNEXPECTED(EG(exception) || Z_TYPE_P(field) != IS_STRING)) {
                    for (unsigned int j = 0; j <= i; j++) {
                        zval_ptr_dtor(&result->row_data[j]);
                        ZVAL_UNDEF(&result->row_data[j]);
                    }
                    return FAIL;
                }
            } else if (!buf->native && Z_TYPE_P(value) == IS_LONG) {
                ZVAL_STR(field, zend_long_to_str(Z_LVAL_P(value)));
            } else {
                ZVAL_COPY(field, value);
            }
            lengths[i] = Z_TYPE_P(field) == IS_STRING ? Z_STRLEN_P(field) : 0;
        }
    }
    *fetched = true;
    return PASS;
}

static enum_func_status bridge_fetch(MYSQLND_RES *result, zval **row, unsigned int flags, bool *fetched)
{
    MYSQLND_RES_BUFFERED *cursor = result->stored_data;
    bridge_rows *buf = *mysqlnd_plugin_get_plugin_result_data(result, slot);
    *fetched = false;
    if (cursor->current_row >= cursor->row_count) {
        return PASS;
    }
    zval *values = zend_hash_index_find(Z_ARRVAL(buf->rows), cursor->current_row++);
    return bridge_copy(result, buf, values, row, cursor->lengths, fetched);
}

/* The result holds the only reference to the SQLite cursor. No statement is replayed. */
static bool bridge_read(MYSQLND_RES *result, bridge_rows *buf, bool all, zval *out)
{
    MYSQLND_CONN_DATA *conn = result->conn;
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    if (!ctx || ctx->running) {
        reject(conn, 2014, "No live session or commands out of sync");
        return false;
    }
    zval mode;
    ZVAL_BOOL(&mode, all);
    ctx->running = true;
    zend_call_method_with_2_params(NULL, buf->session_ce, NULL, "read", out, &buf->rows, &mode);
    /* A user-defined SQLite function may release the frontend during a fetch.
       The result still owns the mysqlnd connection, but the session may be gone. */
    if (ctx != *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot)) {
        zval_ptr_dtor(out);
        reject(conn, 2014, "Session closed during cursor fetch");
        return false;
    }
    ctx->running = false;
    if (EG(exception) || (Z_TYPE_P(out) != IS_ARRAY && (all || Z_TYPE_P(out) != IS_FALSE))) {
        zval_ptr_dtor(out);
        reject(conn, 1105, "SQLite cursor failed");
        return false;
    }
    return true;
}

/* No native protocol packet exists to signal that the lengths are valid. */
static const size_t *bridge_lengths(const MYSQLND_RES_UNBUFFERED *cursor)
{
    return cursor->row_count && !cursor->eof_reached ? cursor->lengths : NULL;
}

static enum_func_status bridge_stream(MYSQLND_RES *result, zval **row, unsigned int flags, bool *fetched)
{
    MYSQLND_RES_UNBUFFERED *cursor = result->unbuf;
    *fetched = false;
    if (cursor->eof_reached) {
        return PASS;
    }
    bridge_rows *buf = *mysqlnd_plugin_get_plugin_result_data(result, slot);
    /* mysqlnd skips unread rows on close. SQLite can release the statement immediately. */
    bool ok = true;
    if (row) {
        zval values;
        ZVAL_UNDEF(&values);
        ok = bridge_read(result, buf, false, &values);
        if (ok && Z_TYPE(values) == IS_ARRAY) {
            ok = bridge_copy(result, buf, &values, row, cursor->lengths, fetched) == PASS;
            zval_ptr_dtor(&values);
            if (ok) {
                ++cursor->row_count;
                return PASS;
            }
            reject(result->conn, 1105, "Invalid cursor row");
        }
    }

    cursor->eof_reached = true;
    zval_ptr_dtor(&buf->rows);
    ZVAL_UNDEF(&buf->rows);
    MYSQLND_CONN_DATA *conn = result->conn;
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    if (ctx) {
        ctx->streaming = false;
        if (ok) {
            UPSERT_STATUS_SET_AFFECTED_ROWS(conn->upsert_status, cursor->row_count);
        }
    }
    return ok ? PASS : FAIL;
}

static void bridge_buffer(MYSQLND_RES *result, zval *rows)
{
    result->stored_data = mysqlnd_result_buffered_init(result, result->field_count, NULL);
    result->stored_data->row_count = zend_hash_num_elements(Z_ARRVAL_P(rows));
}

/* The pool owns the cursor and column metadata. The PHP row array is shared until the result is freed. */
static MYSQLND_RES *bridge_result(zval *names, zval *rows, zval *computed, zend_class_entry *ce, bool native)
{
    unsigned int count = zend_hash_num_elements(Z_ARRVAL_P(names));
    MYSQLND_RES *result = mysqlnd_result_init(count);
    result->type = MYSQLND_RES_NORMAL;
    result->meta = mysqlnd_result_meta_init(result, count);
    if (Z_TYPE_P(rows) == IS_ARRAY) {
        bridge_buffer(result, rows);
    }
    bridge_rows *buf = result->memory_pool->get_chunk(result->memory_pool, sizeof(*buf));
    *mysqlnd_plugin_get_plugin_result_data(result, slot) = buf;
    ZVAL_COPY(&buf->rows, rows);
    ZVAL_COPY(&buf->computed, computed);
    buf->session_ce = ce;
    buf->native = native;
    buf->release = result->m.free_result_contents;
    result->m.free_result_contents = bridge_release;
    result->m.fetch_row = bridge_fetch;
    for (unsigned int i = 0; i < count; i++) {
        MYSQLND_FIELD *field = &result->meta->fields[i];
        field->sname = zval_get_string(zend_hash_index_find(Z_ARRVAL_P(names), i));
        field->name = ZSTR_VAL(field->sname);
        field->name_length = ZSTR_LEN(field->sname);
        /* mysqlnd clones metadata via offsets into root. */
        field->root_len = 1;
        field->root = result->memory_pool->get_chunk(result->memory_pool, 1);
        *field->root = '\0';
        field->org_name = field->table = field->org_table = field->db = field->catalog = field->root;
        field->charsetnr = 45;
        field->type = MYSQL_TYPE_VAR_STRING;
        field->is_numeric = ZEND_HANDLE_NUMERIC(field->sname, field->num_key);
    }
    return result;
}

static enum_func_status bridge_run(MYSQLND_CONN_DATA *conn, zval *query, zval *params)
{
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    if (!ctx || ctx->running || ctx->streaming || conn->current_result ||
        (Z_TYPE_P(query) != IS_NULL && conn->m->more_results(conn))) {
        return reject(conn, 2014, "No live session or commands out of sync");
    }
    SET_EMPTY_ERROR(conn->error_info);
    UPSERT_STATUS_SET_AFFECTED_ROWS_TO_ERROR(conn->upsert_status);
    conn->field_count = 0;
    zval reply;
    ZVAL_UNDEF(&reply);
    ctx->running = true;
    zend_call_method_with_2_params(Z_OBJ(ctx->session), Z_OBJCE(ctx->session), NULL, "run", &reply, query, params);
    ctx->running = false;
    if (EG(exception) || Z_TYPE(reply) != IS_ARRAY || !zend_array_is_list(Z_ARRVAL(reply)) ||
        zend_hash_num_elements(Z_ARRVAL(reply)) < 4) {
        zval_ptr_dtor(&reply);
        return reject(conn, 1105, "Invalid compatibility engine response");
    }

#define ITEM(i) zend_hash_index_find(Z_ARRVAL(reply), (i))
    UPSERT_STATUS_SET_SERVER_STATUS(conn->upsert_status, zend_is_true(ITEM(0)) ? SERVER_STATUS_IN_TRANS : 0);
    enum_func_status status = PASS;
    if (Z_TYPE_P(ITEM(1)) == IS_LONG && Z_LVAL_P(ITEM(1)) &&
        Z_TYPE_P(ITEM(2)) == IS_STRING && Z_STRLEN_P(ITEM(2)) == 5 && Z_TYPE_P(ITEM(3)) == IS_STRING) {
        SET_CLIENT_ERROR(conn->error_info, Z_LVAL_P(ITEM(1)), Z_STRVAL_P(ITEM(2)), Z_STRVAL_P(ITEM(3)));
        status = FAIL;
    } else if (Z_TYPE_P(ITEM(2)) != IS_ARRAY || !zend_array_is_list(Z_ARRVAL_P(ITEM(2))) ||
        (Z_TYPE_P(ITEM(3)) != IS_ARRAY && !(Z_TYPE_P(ITEM(3)) == IS_OBJECT && Z_TYPE_P(params) == IS_FALSE)) ||
        zend_hash_num_elements(Z_ARRVAL(reply)) != 8 || Z_TYPE_P(ITEM(7)) != IS_ARRAY ||
        Z_TYPE_P(ITEM(4)) != IS_LONG || Z_TYPE_P(ITEM(5)) != IS_LONG) {
        status = reject(conn, 1105, "Invalid compatibility engine result");
    } else if ((conn->field_count = zend_hash_num_elements(Z_ARRVAL_P(ITEM(2))))) {
        UPSERT_STATUS_SET_LAST_INSERT_ID(conn->upsert_status, 0);
        conn->last_query_type = QUERY_SELECT;
        conn->current_result = bridge_result(ITEM(2), ITEM(3), ITEM(7), Z_OBJCE(ctx->session),
            conn->options->int_and_float_native || Z_TYPE_P(params) == IS_ARRAY);
    } else {
        conn->last_query_type = QUERY_UPSERT;
        UPSERT_STATUS_SET_AFFECTED_ROWS(conn->upsert_status, Z_LVAL_P(ITEM(4)));
        UPSERT_STATUS_SET_LAST_INSERT_ID(conn->upsert_status, Z_LVAL_P(ITEM(5)));
    }
    if (status == PASS && zend_is_true(ITEM(6))) {
        UPSERT_STATUS_SET_SERVER_STATUS(conn->upsert_status,
            UPSERT_STATUS_GET_SERVER_STATUS(conn->upsert_status) | SERVER_MORE_RESULTS_EXISTS);
    }
#undef ITEM
    zval_ptr_dtor(&reply);
    return status;
}

static enum_func_status bridge_query(MYSQLND_CONN_DATA *conn, const char *sql, size_t length)
{
    zval query, params;
    ZVAL_STRINGL(&query, sql, length);
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    ZVAL_BOOL(&params, ctx && ctx->multi);
    enum_func_status status = bridge_run(conn, &query, &params);
    zval_ptr_dtor(&query);
    return status;
}

static enum_func_status bridge_option(MYSQLND_CONN_DATA *conn, enum_mysqlnd_server_option option)
{
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    if (!ctx || (option != MYSQL_OPTION_MULTI_STATEMENTS_ON && option != MYSQL_OPTION_MULTI_STATEMENTS_OFF)) {
        return reject(conn, 1235, "Unsupported server option");
    }
    ctx->multi = option == MYSQL_OPTION_MULTI_STATEMENTS_ON;
    return PASS;
}

static enum_func_status bridge_next(MYSQLND_CONN_DATA *conn)
{
    if (!conn->m->more_results(conn)) {
        return FAIL;
    }
    zval query, params;
    ZVAL_NULL(&query);
    ZVAL_TRUE(&params);
    return bridge_run(conn, &query, &params);
}

static MYSQLND_RES *bridge_take(MYSQLND_CONN_DATA *conn)
{
    MYSQLND_RES *result = conn->current_result;
    if (result) {
        conn->current_result = NULL;
        /* PHP 8.1 mysqli reads result->conn for error reporting. The stock destructor drops this ref. */
        result->conn = conn->m->get_reference(conn);
    }
    return result;
}

static MYSQLND_RES *bridge_store(MYSQLND_CONN_DATA *conn)
{
    MYSQLND_RES *result = bridge_take(conn);
    if (!result) {
        return NULL;
    }
    if (!result->stored_data) {
        bridge_rows *buf = *mysqlnd_plugin_get_plugin_result_data(result, slot);
        zval rows;
        ZVAL_UNDEF(&rows);
        if (!bridge_read(result, buf, true, &rows)) {
            result->m.free_result(result, true);
            return NULL;
        }
        zval_ptr_dtor(&buf->rows);
        ZVAL_COPY_VALUE(&buf->rows, &rows);
        bridge_buffer(result, &buf->rows);
    }
    UPSERT_STATUS_SET_AFFECTED_ROWS(conn->upsert_status, result->stored_data->row_count);
    return result;
}

static MYSQLND_RES *bridge_unbuffered(MYSQLND_CONN_DATA *conn)
{
    MYSQLND_RES *result = bridge_take(conn);
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(conn, slot);
    if (result && !result->stored_data && ctx) {
        ctx->streaming = true;
        result->unbuf = mysqlnd_result_unbuffered_init(result, result->field_count, NULL);
        result->unbuf->m.fetch_lengths = bridge_lengths;
        result->m.fetch_row = bridge_stream;
        return result;
    }
    if (result) {
        result->m.free_result(result, true);
    }
    reject(conn, 1235, "Unbuffered results require a supported table export");
    return NULL;
}

static MYSQLND_CLASS_METHODS_TYPE(mysqlnd_stmt) *stmt_base, statements;

static enum_func_status stmt_error(MYSQLND_STMT_DATA *stmt, unsigned int code, const char *reason)
{
    SET_CLIENT_ERROR(stmt->error_info, code, "HY000", reason);
    return reject(stmt->conn, code, reason);
}

static enum_func_status bridge_prepare(MYSQLND_STMT *s, const char *sql, size_t length)
{
    MYSQLND_STMT_DATA *stmt = s->data;
    bridge_connection *ctx = *mysqlnd_plugin_get_plugin_connection_data_data(stmt->conn, slot);
    void **data = mysqlnd_plugin_get_plugin_stmt_data(s, slot);
    if (!ctx || ctx->running || ctx->streaming || *data) {
        return stmt_error(stmt, 2014, "Need a live session and a new statement handle");
    }
    zval query, count;
    ZVAL_STRINGL(&query, sql, length);
    ZVAL_UNDEF(&count);
    zend_call_method_with_1_params(Z_OBJ(ctx->session), Z_OBJCE(ctx->session), NULL, "countparams", &count, &query);
    if (EG(exception) || Z_TYPE(count) != IS_LONG || Z_LVAL(count) < 0 || Z_LVAL(count) > 65535) {
        zval_ptr_dtor(&query);
        zval_ptr_dtor(&count);
        return stmt_error(stmt, 1390, "Invalid parameter count");
    }
    *data = Z_STR(query);
    stmt->param_count = Z_LVAL(count);
    stmt->state = MYSQLND_STMT_PREPARED;
    SET_EMPTY_ERROR(stmt->error_info);
    SET_EMPTY_ERROR(stmt->conn->error_info);
    return PASS;
}

static enum_func_status bridge_reset(MYSQLND_STMT *s)
{
    MYSQLND_STMT_DATA *stmt = s->data;
    if (stmt->state < MYSQLND_STMT_PREPARED) {
        return stmt_error(stmt, 2030, "Statement not prepared");
    }
    if (stmt->result) {
        stmt->result->m.free_result(stmt->result, true);
        stmt->result = NULL;
    }
    stmt->state = MYSQLND_STMT_PREPARED;
    SET_EMPTY_ERROR(stmt->error_info);
    return PASS;
}

static enum_func_status bridge_execute(MYSQLND_STMT *s)
{
    MYSQLND_STMT_DATA *stmt = s->data;
    MYSQLND_CONN_DATA *conn = stmt->conn;
    zend_string *sql = *mysqlnd_plugin_get_plugin_stmt_data(s, slot);
    UPSERT_STATUS_RESET(stmt->upsert_status);
    UPSERT_STATUS_SET_AFFECTED_ROWS_TO_ERROR(stmt->upsert_status);
    if (!sql || bridge_reset(s) == FAIL) {
        return stmt_error(stmt, 2030, "Statement not prepared");
    }
    zval query, params;
    ZVAL_STR(&query, sql);
    array_init_size(&params, stmt->param_count);
    for (unsigned int i = 0; i < stmt->param_count; i++) {
        if (!stmt->param_bind || Z_ISUNDEF(stmt->param_bind[i].zv)) {
            zval_ptr_dtor(&params);
            return stmt_error(stmt, 2031, "Missing parameter");
        }
        zval param;
        ZVAL_COPY_DEREF(&param, &stmt->param_bind[i].zv);
        if (stmt->param_bind[i].type == MYSQL_TYPE_LONG_BLOB || Z_TYPE(param) > IS_STRING) {
            zval_ptr_dtor(&param);
            zval_ptr_dtor(&params);
            return stmt_error(stmt, 1235, "Long data and non-scalar parameters are unsupported");
        }
        if (Z_TYPE(param) != IS_NULL) {
            switch (stmt->param_bind[i].type) {
                case MYSQL_TYPE_VAR_STRING: convert_to_string(&param); break;
                case MYSQL_TYPE_LONGLONG:
                case MYSQL_TYPE_LONG:
                case MYSQL_TYPE_TINY: convert_to_long(&param); break;
                case MYSQL_TYPE_DOUBLE: convert_to_double(&param); break;
                default:
                    zval_ptr_dtor(&param);
                    zval_ptr_dtor(&params);
                    return stmt_error(stmt, 1235, "Unsupported parameter type");
            }
        }
        add_next_index_zval(&params, &param);
        if (EG(exception)) {
            zval_ptr_dtor(&params);
            return FAIL;
        }
    }
    enum_func_status status = bridge_run(conn, &query, &params);
    zval_ptr_dtor(&params);
    if (status == FAIL) {
        COPY_CLIENT_ERROR(stmt->error_info, *conn->error_info);
        return FAIL;
    }
    if (stmt->field_count != conn->field_count && stmt->result_bind) {
        s->m->free_stmt_result(s);
    }
    stmt->field_count = conn->field_count;
    stmt->result = bridge_store(conn);
    *stmt->upsert_status = *conn->upsert_status;
    stmt->execute_count++;
    stmt->state = stmt->result ? MYSQLND_STMT_USER_FETCHING : MYSQLND_STMT_EXECUTED;
    return PASS;
}

static MYSQLND_RES *bridge_stmt_store(MYSQLND_STMT *s)
{
    return s->data->result;
}

static MYSQLND_RES *bridge_stmt_get(MYSQLND_STMT *s)
{
    MYSQLND_RES *result = s->data->result;
    s->data->result = NULL;
    s->data->state = MYSQLND_STMT_PREPARED;
    return result;
}

static enum_func_status bridge_stmt_free(MYSQLND_STMT *s, bool implicit)
{
    zend_string *sql = *mysqlnd_plugin_get_plugin_stmt_data(s, slot);
    if (sql) {
        zend_string_release(sql);
    }
    return stmt_base->dtor(s, implicit);
}

PHP_MINIT_FUNCTION(mysqlnd_bridge)
{
    const char *worker = getenv("MYSQL_SQLITE_BRIDGE_FPM_TEST");
    if (strcmp(sapi_module.name, "cli") && strcmp(sapi_module.name, "cli-server")
        && (strcmp(sapi_module.name, "fpm-fcgi") || !worker || strcmp(worker, "1"))
#ifdef __EMSCRIPTEN__
        && strcmp(sapi_module.name, "wasm") && strcmp(sapi_module.name, "uwsgi")
#endif
    ) {
        return FAILURE;
    }
    slot = mysqlnd_plugin_register();
    base = mysqlnd_conn_data_get_methods();
    hooks = *base;
    hooks.connect = bridge_connect;
    hooks.set_charset = bridge_charset;
    hooks.query = bridge_query;
    hooks.set_server_option = bridge_option;
    hooks.next_result = bridge_next;
    hooks.store_result = bridge_store;
    hooks.use_result = bridge_unbuffered;
    hooks.send_close = bridge_close;
    hooks.free_contents = bridge_free;
    mysqlnd_conn_data_set_methods(&hooks);
    stmt_base = mysqlnd_stmt_get_methods();
    statements = *stmt_base;
    statements.prepare = bridge_prepare;
    statements.execute = bridge_execute;
    statements.get_result = bridge_stmt_get;
    statements.store_result = bridge_stmt_store;
    statements.free_result = bridge_reset;
    statements.reset = bridge_reset;
    statements.dtor = bridge_stmt_free;
    mysqlnd_stmt_set_methods(&statements);
    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(mysqlnd_bridge)
{
    if (mysqlnd_stmt_get_methods() == &statements) {
        mysqlnd_stmt_set_methods(stmt_base);
    }
    if (mysqlnd_conn_data_get_methods() == &hooks) {
        mysqlnd_conn_data_set_methods(base);
    }
    return SUCCESS;
}

static const zend_module_dep dependencies[] = {
    ZEND_MOD_REQUIRED("mysqlnd")
    ZEND_MOD_END
};

zend_module_entry mysqlnd_bridge_module_entry = {
    STANDARD_MODULE_HEADER_EX, NULL, dependencies,
    "mysqlnd_bridge", NULL, PHP_MINIT(mysqlnd_bridge), PHP_MSHUTDOWN(mysqlnd_bridge),
    NULL, NULL, NULL, "0.1.0-dev", STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_MYSQLND_BRIDGE
ZEND_GET_MODULE(mysqlnd_bridge)
#endif
