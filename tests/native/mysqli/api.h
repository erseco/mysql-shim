/* SPDX-License-Identifier: GPL-2.0-or-later */
/* The same implementation handles the procedural and object entry points. */
#define PAIR(name, cls, object, required, ...) \
    ZEND_BEGIN_ARG_INFO_EX(method_##name, 0, 0, required) \
        __VA_ARGS__ \
    ZEND_END_ARG_INFO() \
    ZEND_BEGIN_ARG_INFO_EX(procedure_##name, 0, 0, (required) + 1) \
        ZEND_ARG_OBJ_INFO(0, object, cls, 0) \
        __VA_ARGS__ \
    ZEND_END_ARG_INFO()

#define ENDPOINT \
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, hostname, IS_STRING, 1, "null") \
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, username, IS_STRING, 1, "null") \
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, password, IS_STRING, 1, "null") \
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, database, IS_STRING, 1, "null") \
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, port, IS_LONG, 1, "null") \
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, socket, IS_STRING, 1, "null")

ZEND_BEGIN_ARG_INFO_EX(none, 0, 0, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_INFO_EX(endpoint, 0, 0, 0)
    ENDPOINT
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_INFO_EX(report, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, flags, IS_LONG, 0)
ZEND_END_ARG_INFO()

PAIR(connection, mysqli, mysql, 0, )
PAIR(real_connect, mysqli, mysql, 0, ENDPOINT ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, flags, IS_LONG, 0, "0"))
PAIR(sql, mysqli, mysql, 1, ZEND_ARG_TYPE_INFO(0, query, IS_STRING, 0))
PAIR(query, mysqli, mysql, 1,
    ZEND_ARG_TYPE_INFO(0, query, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, result_mode, IS_LONG, 0, "0"))
PAIR(options, mysqli, mysql, 2, ZEND_ARG_TYPE_INFO(0, option, IS_LONG, 0) ZEND_ARG_INFO(0, value))
PAIR(charset, mysqli, mysql, 1, ZEND_ARG_TYPE_INFO(0, charset, IS_STRING, 0))
PAIR(escape, mysqli, mysql, 1, ZEND_ARG_TYPE_INFO(0, string, IS_STRING, 0))
PAIR(autocommit, mysqli, mysql, 1, ZEND_ARG_TYPE_INFO(0, enable, _IS_BOOL, 0))
PAIR(control, mysqli, mysql, 0,
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, flags, IS_LONG, 0, "0")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, name, IS_STRING, 1, "null"))
PAIR(result, mysqli_result, result, 0, )
PAIR(row, mysqli_result, result, 0, ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, mode, IS_LONG, 0, "3"))
PAIR(all, mysqli_result, result, 0, ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, mode, IS_LONG, 0, "2"))
PAIR(seek, mysqli_result, result, 1, ZEND_ARG_TYPE_INFO(0, offset, IS_LONG, 0))
PAIR(stmt, mysqli_stmt, statement, 0, )
PAIR(input, mysqli_stmt, statement, 2, ZEND_ARG_TYPE_INFO(0, types, IS_STRING, 0) ZEND_ARG_VARIADIC_INFO(1, vars))
PAIR(output, mysqli_stmt, statement, 1, ZEND_ARG_VARIADIC_INFO(1, vars))
PAIR(execute, mysqli_stmt, statement, 0, ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, params, IS_ARRAY, 1, "null"))
PAIR(chunk, mysqli_stmt, statement, 2,
    ZEND_ARG_TYPE_INFO(0, param_num, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0))

#undef ENDPOINT
#undef PAIR

#define METHOD(name, fn, info) ZEND_ME_MAPPING(name, mysqli_##fn, method_##info, ZEND_ACC_PUBLIC)
static const zend_function_entry connection_methods[] = {
    ZEND_ME_MAPPING(__construct, mysqli_connect, endpoint, ZEND_ACC_PUBLIC)
    ZEND_ME_MAPPING(connect, mysqli_connect, endpoint, ZEND_ACC_PUBLIC)
    METHOD(real_connect, real_connect, real_connect)
    METHOD(options, options, options)
    METHOD(query, query, query)
    METHOD(real_query, real_query, sql)
    METHOD(multi_query, multi_query, sql)
    METHOD(store_result, store_result, connection)
    METHOD(more_results, more_results, connection)
    METHOD(next_result, next_result, connection)
    METHOD(prepare, prepare, sql)
    METHOD(real_escape_string, real_escape_string, escape)
    METHOD(escape_string, real_escape_string, escape)
    METHOD(set_charset, set_charset, charset)
    METHOD(character_set_name, character_set_name, connection)
    METHOD(get_server_info, get_server_info, connection)
    METHOD(autocommit, autocommit, autocommit)
    METHOD(begin_transaction, begin_transaction, control)
    METHOD(commit, commit, control)
    METHOD(rollback, rollback, control)
    METHOD(close, close, connection)
    PHP_FE_END
};

static const zend_function_entry result_methods[] = {
    METHOD(fetch_assoc, fetch_assoc, result)
    METHOD(fetch_row, fetch_row, result)
    METHOD(fetch_array, fetch_array, row)
    METHOD(fetch_all, fetch_all, all)
    METHOD(fetch_object, fetch_object, result)
    METHOD(data_seek, data_seek, seek)
    METHOD(close, free_result, result)
    METHOD(free, free_result, result)
    METHOD(free_result, free_result, result)
    PHP_FE_END
};

static const zend_function_entry statement_methods[] = {
    METHOD(bind_param, stmt_bind_param, input)
    METHOD(send_long_data, stmt_send_long_data, chunk)
    METHOD(execute, stmt_execute, execute)
    METHOD(get_result, stmt_get_result, stmt)
    METHOD(bind_result, stmt_bind_result, output)
    METHOD(fetch, stmt_fetch, stmt)
    METHOD(close, stmt_close, stmt)
    PHP_FE_END
};

static const zend_function_entry exception_methods[] = {
    PHP_ME(mysqli_sql_exception, getSqlState, none, ZEND_ACC_PUBLIC)
    PHP_FE_END
};
#undef METHOD

#define PROC(name, info) PHP_FE(mysqli_##name, procedure_##info)
static const zend_function_entry functions[] = {
    PHP_FE(mysqli_report, report)
    PHP_FE(mysqli_init, none)
    PHP_FE(mysqli_connect, endpoint)
    PHP_FE(mysqli_connect_errno, none)
    PHP_FE(mysqli_connect_error, none)
    PROC(real_connect, real_connect)
    PROC(options, options)
    PROC(query, query)
    PROC(real_query, sql)
    PROC(multi_query, sql)
    PROC(store_result, connection)
    PROC(more_results, connection)
    PROC(next_result, connection)
    PROC(prepare, sql)
    PROC(real_escape_string, escape)
    PROC(set_charset, charset)
    PROC(character_set_name, connection)
    PROC(get_server_info, connection)
    PROC(autocommit, autocommit)
    PROC(begin_transaction, control)
    PROC(commit, control)
    PROC(rollback, control)
    PROC(close, connection)
    PROC(errno, connection)
    PROC(error, connection)
    PROC(sqlstate, connection)
    PROC(insert_id, connection)
    PROC(affected_rows, connection)
    PROC(field_count, connection)
    PROC(num_rows, result)
    PROC(num_fields, result)
    PROC(fetch_assoc, result)
    PROC(fetch_row, result)
    PROC(fetch_array, row)
    PROC(fetch_all, all)
    PROC(fetch_object, result)
    PROC(data_seek, seek)
    PROC(free_result, result)
    PROC(stmt_bind_param, input)
    PROC(stmt_bind_result, output)
    PROC(stmt_send_long_data, chunk)
    PROC(stmt_execute, execute)
    PROC(stmt_get_result, stmt)
    PROC(stmt_fetch, stmt)
    PROC(stmt_close, stmt)
    PROC(stmt_errno, stmt)
    PROC(stmt_error, stmt)
    PROC(stmt_sqlstate, stmt)
    PROC(stmt_insert_id, stmt)
    PROC(stmt_affected_rows, stmt)
    PROC(stmt_param_count, stmt)
    PROC(sqlite_diagnostics, connection)
    PHP_FE_END
};
#undef PROC
