#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php.h"
#include "Zend/zend_exceptions.h"
#include "Zend/zend_interfaces.h"
#include "ext/pdo/php_pdo.h"
#include "ext/pdo/php_pdo_driver.h"

#define BRIDGE_VERSION "0.1.0-dev"
#define MYSQL_BUFFERED 1000
#define MYSQL_INIT 1002
#define BRIDGE_STATS 10000
#define BRIDGE_SQLITE 10001

typedef struct {
	zend_long number;
	zend_string *message;
} bridge_error;

typedef struct {
	zval session;
	bridge_error error;
	bool running;
} bridge_db;

typedef struct {
	zval result;
	/* Both arrays belong to the immutable Result held above. */
	zend_array *rows, *columns;
	uint32_t position;
	bridge_error error;
} bridge_stmt;

#define PROPERTY(obj, name) zend_read_property((obj)->ce, obj, ZEND_STRL(name), true, NULL)

static void clear_error(bridge_error *error)
{
	if (error->message) {
		zend_string_release(error->message);
		error->message = NULL;
	}
}

static void bridge_fetch_error(pdo_dbh_t *dbh, pdo_stmt_t *stmt, zval *info)
{
	bridge_error *error = stmt ? &((bridge_stmt *)stmt->driver_data)->error
		: &((bridge_db *)dbh->driver_data)->error;
	if (error->message && strcmp(stmt ? stmt->error_code : dbh->error_code, PDO_ERR_NONE)) {
		add_next_index_long(info, error->number);
		add_next_index_str(info, zend_string_copy(error->message));
	}
}

static void bridge_parameters(pdo_stmt_t *stmt, zval *action)
{
	if (!stmt || (stmt->active_query_string && !stmt->bound_params)) {
		ZVAL_BOOL(action, !stmt);
		return;
	}
	array_init(action);
	if (stmt->bound_params) {
		struct pdo_bound_param_data *param;
		ZEND_HASH_FOREACH_PTR(stmt->bound_params, param) {
			zval pair, value;
			array_init_size(&pair, 2);
			add_next_index_long(&pair, PDO_PARAM_TYPE(param->param_type));
			ZVAL_COPY_DEREF(&value, &param->parameter);
			add_next_index_zval(&pair, &value);
			if (param->name) {
				zend_hash_update(Z_ARRVAL_P(action), param->name, &pair);
			} else {
				zend_hash_index_update(Z_ARRVAL_P(action), param->paramno, &pair);
			}
		} ZEND_HASH_FOREACH_END();
	}
}

static bool bridge_run(pdo_dbh_t *dbh, pdo_stmt_t *stmt, const zend_string *sql, zval *result)
{
	bridge_db *db = dbh->driver_data;
	bridge_error *error = stmt ? &((bridge_stmt *)stmt->driver_data)->error : &db->error;
	char *state = stmt ? stmt->error_code : dbh->error_code;
	zval query, action;

	if (db->running) {
		zend_throw_error(NULL, "Recursive use of the experimental PDO driver");
		return false;
	}
	db->running = true;
	clear_error(error);
	ZVAL_STR_COPY(&query, (zend_string *)sql);
	bridge_parameters(stmt, &action);
	ZVAL_UNDEF(result);
	zend_call_method_with_2_params(Z_OBJ(db->session), NULL, NULL, "run", result, &query, &action);
	zval_ptr_dtor(&action);
	zval_ptr_dtor(&query);
	db->running = false;
	if (EG(exception)) {
		zval_ptr_dtor(result);
		return false;
	}
	if (Z_TYPE_P(result) == IS_OBJECT) {
		zend_object *obj = Z_OBJ_P(result);
		if (zend_string_equals_literal(obj->ce->name, "MysqlShim\\Result")) {
			memcpy(state, PDO_ERR_NONE, sizeof(pdo_error_type));
			return true;
		}
		if (zend_string_equals_literal(obj->ce->name, "MysqlShim\\QueryException")) {
			zval *code = PROPERTY(obj, "sqlState");
			zval *number = PROPERTY(obj, "errno");
			zval *message = zend_read_property(zend_ce_exception, obj, ZEND_STRL("message"), true, NULL);
			if (Z_TYPE_P(code) == IS_STRING && Z_STRLEN_P(code) == 5
				&& Z_TYPE_P(number) == IS_LONG && Z_TYPE_P(message) == IS_STRING) {
				memcpy(state, Z_STRVAL_P(code), sizeof(pdo_error_type));
				error->number = Z_LVAL_P(number);
				error->message = zend_string_copy(Z_STR_P(message));
				zval_ptr_dtor(result);
				return false;
			}
		}
	}
	zval_ptr_dtor(result);
	zend_throw_error(NULL, "Unexpected return from the SQLite bridge");
	return false;
}

static zend_long bridge_exec(pdo_dbh_t *dbh, const zend_string *sql)
{
	zval result;
	if (!bridge_run(dbh, NULL, sql, &result)) {
		return -1;
	}
	zend_long affected = zval_get_long(PROPERTY(Z_OBJ(result), "affectedRows"));
	zval_ptr_dtor(&result);
	return affected;
}

static bool command(pdo_dbh_t *dbh, const char *sql)
{
	zend_string *query = zend_string_init(sql, strlen(sql), false);
	bool success = bridge_exec(dbh, query) >= 0;
	zend_string_release(query);
	return success;
}

static bool bridge_begin(pdo_dbh_t *dbh)
{
	return command(dbh, "START TRANSACTION");
}

static bool bridge_commit(pdo_dbh_t *dbh)
{
	return command(dbh, "COMMIT");
}

static bool bridge_rollback(pdo_dbh_t *dbh)
{
	/* At executor shutdown SQLite itself rolls back on close. */
	return EG(current_execute_data) && !EG(exception) && command(dbh, "ROLLBACK");
}

static bool bridge_in_transaction(pdo_dbh_t *dbh)
{
	bridge_db *db = dbh->driver_data;
	return Z_TYPE_P(PROPERTY(Z_OBJ(db->session), "inTransaction")) == IS_TRUE;
}

static zend_string *bridge_last_id(pdo_dbh_t *dbh, const zend_string *name)
{
	bridge_db *db = dbh->driver_data;
	return zval_get_string(PROPERTY(Z_OBJ(db->session), "insertId"));
}

static zend_string *bridge_quote(pdo_dbh_t *dbh, const zend_string *text, enum pdo_param_type type)
{
	bridge_db *db = dbh->driver_data;
	zval string, binary, result;
	ZVAL_STR_COPY(&string, (zend_string *)text);
	ZVAL_BOOL(&binary, PDO_PARAM_TYPE(type) == PDO_PARAM_LOB);
	ZVAL_UNDEF(&result);
	zend_call_method_with_2_params(NULL, Z_OBJCE(db->session), NULL, "quote", &result, &string, &binary);
	zval_ptr_dtor(&string);
	if (EG(exception) || Z_TYPE(result) != IS_STRING) {
		zval_ptr_dtor(&result);
		return NULL;
	}
	return Z_STR(result);
}

static int bridge_get_attribute(pdo_dbh_t *dbh, zend_long attribute, zval *value)
{
	bridge_db *db = dbh->driver_data;
	zval key;
	switch (attribute) {
		case PDO_ATTR_AUTOCOMMIT:
			ZVAL_BOOL(value, dbh->auto_commit);
			return 1;
		case PDO_ATTR_EMULATE_PREPARES:
		case MYSQL_BUFFERED:
			ZVAL_TRUE(value);
			return 1;
		case PDO_ATTR_SERVER_VERSION:
		case PDO_ATTR_CLIENT_VERSION:
		case BRIDGE_STATS:
		case BRIDGE_SQLITE:
			ZVAL_LONG(&key, attribute);
			zend_call_method_with_1_params(Z_OBJ(db->session), NULL, NULL, "attribute", value, &key);
			return EG(exception) ? -1 : 1;
		default:
			return 0;
	}
}

static bool bridge_set_attribute(pdo_dbh_t *dbh, zend_long attribute, zval *value)
{
	switch (attribute) {
		case PDO_ATTR_AUTOCOMMIT:
			if (!command(dbh, zend_is_true(value) ? "SET autocommit=1" : "SET autocommit=0")) {
				return false;
			}
			dbh->auto_commit = zend_is_true(value);
			return true;
		case PDO_ATTR_STRINGIFY_FETCHES:
			return true; /* PDO has already applied this. */
		case PDO_ATTR_PERSISTENT:
			return !zend_is_true(value);
		case PDO_ATTR_EMULATE_PREPARES:
		case MYSQL_BUFFERED:
			if (zend_is_true(value)) {
				return true;
			}
			break;
		case PDO_ATTR_TIMEOUT: {
			bridge_db *db = dbh->driver_data;
			zval status;
			ZVAL_UNDEF(&status);
			zend_call_method_with_1_params(Z_OBJ(db->session), NULL, NULL, "timeout", &status, value);
			if (Z_TYPE(status) == IS_TRUE) {
				return true;
			}
			zval_ptr_dtor(&status);
			break;
		}
		case MYSQL_INIT:
			if (Z_TYPE_P(value) == IS_STRING) {
				return bridge_exec(dbh, Z_STR_P(value)) >= 0;
			}
			break;
	}
	clear_error(&((bridge_db *)dbh->driver_data)->error);
	memcpy(dbh->error_code, "IM001", sizeof(pdo_error_type));
	return false;
}

static int bridge_cursor_close(pdo_stmt_t *stmt)
{
	bridge_stmt *s = stmt->driver_data;
	zval_ptr_dtor(&s->result);
	ZVAL_UNDEF(&s->result);
	s->rows = s->columns = NULL;
	s->position = 0;
	return 1;
}

static int bridge_destroy(pdo_stmt_t *stmt)
{
	bridge_stmt *s = stmt->driver_data;
	bridge_cursor_close(stmt);
	clear_error(&s->error);
	efree(s);
	return 1;
}

static int bridge_execute(pdo_stmt_t *stmt)
{
	bridge_stmt *s = stmt->driver_data;
	zval result;
	bridge_cursor_close(stmt);
	stmt->row_count = 0;
	php_pdo_stmt_set_column_count(stmt, 0);
	stmt->executed = false;
	if (!bridge_run(stmt->dbh, stmt, stmt->query_string, &result)) {
		return 0;
	}
	zval *columns = PROPERTY(Z_OBJ(result), "columns");
	zval *rows = PROPERTY(Z_OBJ(result), "rows");
	if (Z_TYPE_P(columns) != IS_ARRAY || Z_TYPE_P(rows) != IS_ARRAY) {
		zval_ptr_dtor(&result);
		zend_throw_error(NULL, "Malformed SQLite bridge result");
		return 0;
	}
	ZVAL_COPY_VALUE(&s->result, &result);
	s->rows = Z_ARRVAL_P(rows);
	s->columns = Z_ARRVAL_P(columns);
	php_pdo_stmt_set_column_count(stmt, zend_hash_num_elements(s->columns));
	stmt->row_count = stmt->column_count ? zend_hash_num_elements(s->rows)
		: zval_get_long(PROPERTY(Z_OBJ(result), "affectedRows"));
	return 1;
}

static int bridge_fetch(pdo_stmt_t *stmt, enum pdo_fetch_orientation orientation, zend_long offset)
{
	bridge_stmt *s = stmt->driver_data;
	if (orientation != PDO_FETCH_ORI_NEXT) {
		memcpy(stmt->error_code, "IM001", sizeof(pdo_error_type));
		return 0;
	}
	if (!s->rows || s->position >= zend_hash_num_elements(s->rows)) {
		return 0;
	}
	++s->position;
	return 1;
}

static int bridge_describe(pdo_stmt_t *stmt, int colno)
{
	bridge_stmt *s = stmt->driver_data;
	zval *name = s->columns ? zend_hash_index_find(s->columns, colno) : NULL;
	if (!name || Z_TYPE_P(name) != IS_STRING) {
		return 0;
	}
	stmt->columns[colno].name = zend_string_copy(Z_STR_P(name));
	return 1;
}

static int bridge_column(pdo_stmt_t *stmt, int colno, zval *result, enum pdo_param_type *type)
{
	bridge_stmt *s = stmt->driver_data;
	zval *row = s->rows && s->position ? zend_hash_index_find(s->rows, s->position - 1) : NULL;
	zval *column = row && Z_TYPE_P(row) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(row), colno) : NULL;
	if (!column) {
		return 0;
	}
	ZVAL_COPY(result, column);
	return 1;
}

static int bridge_metadata(pdo_stmt_t *stmt, zend_long colno, zval *value)
{
	bridge_stmt *s = stmt->driver_data;
	/* PHP 8.1-8.3 dereference the column name unconditionally after SUCCESS. */
	if (!s->columns || !stmt->columns || colno < 0 || colno >= stmt->column_count) {
		return FAILURE;
	}
	/* PDO contributes name, length and precision. Result carries no native field types. */
	array_init(value);
	return SUCCESS;
}

static int bridge_statement_attribute(pdo_stmt_t *stmt, zend_long attribute, zval *value)
{
	if (attribute != PDO_ATTR_EMULATE_PREPARES && attribute != MYSQL_BUFFERED) {
		return 0;
	}
	ZVAL_TRUE(value);
	return 1;
}

static const struct pdo_stmt_methods statement_methods = {
	.dtor = bridge_destroy,
	.executer = bridge_execute,
	.fetcher = bridge_fetch,
	.describer = bridge_describe,
	.get_col = bridge_column,
	.get_attribute = bridge_statement_attribute,
	.get_column_meta = bridge_metadata,
	.cursor_closer = bridge_cursor_close,
};

static bool bridge_prepare(pdo_dbh_t *dbh, zend_string *sql, pdo_stmt_t *stmt, zval *options)
{
	if (pdo_attr_lval(options, PDO_ATTR_CURSOR, PDO_CURSOR_FWDONLY) != PDO_CURSOR_FWDONLY
		|| !pdo_attr_lval(options, PDO_ATTR_EMULATE_PREPARES, 1)
		|| !pdo_attr_lval(options, MYSQL_BUFFERED, 1)) {
		clear_error(&((bridge_db *)dbh->driver_data)->error);
		memcpy(dbh->error_code, "IM001", sizeof(pdo_error_type));
		return false;
	}
	stmt->driver_data = ecalloc(1, sizeof(bridge_stmt));
	stmt->methods = &statement_methods;
	stmt->supports_placeholders = PDO_PLACEHOLDER_NAMED | PDO_PLACEHOLDER_POSITIONAL;
	return true;
}

static void bridge_gc(pdo_dbh_t *dbh, zend_get_gc_buffer *buffer)
{
	bridge_db *db = dbh->driver_data;
	zend_get_gc_buffer_add_zval(buffer, &db->session);
}

static void bridge_close(pdo_dbh_t *dbh)
{
	bridge_db *db = dbh->driver_data;
	clear_error(&db->error);
	zval_ptr_dtor(&db->session);
	efree(db);
}

static const struct pdo_dbh_methods connection_methods = {
	.closer = bridge_close,
	.preparer = bridge_prepare,
	.doer = bridge_exec,
	.quoter = bridge_quote,
	.begin = bridge_begin,
	.commit = bridge_commit,
	.rollback = bridge_rollback,
	.set_attribute = bridge_set_attribute,
	.last_id = bridge_last_id,
	.fetch_err = bridge_fetch_error,
	.get_attribute = bridge_get_attribute,
	.in_transaction = bridge_in_transaction,
	.get_gc = bridge_gc,
};

static int bridge_factory(pdo_dbh_t *dbh, zval *options)
{
	zend_class_entry *session = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("mysqlshim\\tests\\native\\session"));
	zval dsn, result;

	if (!session || dbh->is_persistent || (dbh->password && *dbh->password)) {
		zend_throw_exception(php_pdo_get_exception(),
			"Requires Session.php, a nonpersistent connection and an empty password", 0);
		return 0;
	}
	ZVAL_STRINGL(&dsn, dbh->data_source, dbh->data_source_len);
	ZVAL_UNDEF(&result);
	zend_call_method_with_1_params(NULL, session, NULL, "open", &result, &dsn);
	zval_ptr_dtor(&dsn);
	if (EG(exception) || Z_TYPE(result) != IS_OBJECT || Z_OBJCE(result) != session) {
		zval_ptr_dtor(&result);
		return 0;
	}
	bridge_db *db = ecalloc(1, sizeof(bridge_db));
	ZVAL_COPY_VALUE(&db->session, &result);
	dbh->driver_data = db;
	dbh->methods = &connection_methods;
	dbh->alloc_own_columns = 1;
	dbh->max_escaped_char_length = 2;
	return 1;
}

static const pdo_driver_t driver = {
#ifdef MYSQL_REPLACEMENT
	PDO_DRIVER_HEADER(mysql),
#else
	PDO_DRIVER_HEADER(mysql_sqlite),
#endif
	bridge_factory
};

static PHP_MINIT_FUNCTION(pdo_mysql_sqlite)
{
	if (php_pdo_register_driver(&driver) == FAILURE) {
		return FAILURE;
	}
#ifdef MYSQL_REPLACEMENT
	zend_declare_class_constant_long(php_pdo_get_dbh_ce(), ZEND_STRL("MYSQL_ATTR_USE_BUFFERED_QUERY"), MYSQL_BUFFERED);
	zend_declare_class_constant_long(php_pdo_get_dbh_ce(), ZEND_STRL("MYSQL_ATTR_INIT_COMMAND"), MYSQL_INIT);
# if PHP_VERSION_ID >= 80400
	zend_class_entry ce;
	INIT_NS_CLASS_ENTRY(ce, "Pdo", "Mysql", NULL);
	zend_class_entry *mysql = zend_register_internal_class_ex(&ce, php_pdo_get_dbh_ce());
	mysql->create_object = pdo_dbh_new;
	zend_declare_class_constant_long(mysql, ZEND_STRL("ATTR_USE_BUFFERED_QUERY"), MYSQL_BUFFERED);
	zend_declare_class_constant_long(mysql, ZEND_STRL("ATTR_INIT_COMMAND"), MYSQL_INIT);
	return php_pdo_register_driver_specific_ce(&driver, mysql);
# endif
#endif
	return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(pdo_mysql_sqlite)
{
	php_pdo_unregister_driver(&driver);
	return SUCCESS;
}

static const zend_module_dep dependencies[] = {
	ZEND_MOD_REQUIRED("pdo")
	ZEND_MOD_REQUIRED("pdo_sqlite")
	ZEND_MOD_END
};

zend_module_entry pdo_mysql_sqlite_module_entry = {
	STANDARD_MODULE_HEADER_EX, NULL, dependencies,
#ifdef MYSQL_REPLACEMENT
	"pdo_mysql",
#else
	"pdo_mysql_sqlite",
#endif
	NULL, PHP_MINIT(pdo_mysql_sqlite), PHP_MSHUTDOWN(pdo_mysql_sqlite),
	NULL, NULL, NULL, BRIDGE_VERSION, STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_PDO_MYSQL_SQLITE
ZEND_GET_MODULE(pdo_mysql_sqlite)
#endif
