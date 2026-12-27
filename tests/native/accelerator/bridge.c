/* SPDX-License-Identifier: GPL-2.0-or-later */
#include "php_mysql_sqlite_bridge.h"

ZEND_DECLARE_MODULE_GLOBALS(mysql_sqlite_bridge)

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_scan, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, sql, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_classify, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, skeleton, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, expressions, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_stats, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

#ifdef HAVE_BRIDGE_SQLITE
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_open, 0, 2, PDO, 0)
    ZEND_ARG_TYPE_INFO(0, dsn, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, flags, IS_LONG, 0)
ZEND_END_ARG_INFO()
#endif

static PHP_FUNCTION(mysql_sqlite_bridge_stats)
{
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    add_assoc_string(return_value, "extension", "mysql_sqlite_bridge");
    add_assoc_string(return_value, "version", BRIDGE_VERSION);
    add_assoc_long(return_value, "php_api", ZEND_MODULE_API_NO);
    add_assoc_string(return_value, "php_version", PHP_VERSION);
#ifdef HAVE_BRIDGE_SQLITE
    add_assoc_bool(return_value, "sqlite_callbacks", true);
#else
    add_assoc_bool(return_value, "sqlite_callbacks", false);
#endif
    add_assoc_long(return_value, "scans", BRIDGE_G(scans));
    add_assoc_long(return_value, "classifications", BRIDGE_G(classifications));
    add_assoc_long(return_value, "plain", BRIDGE_G(plain));
    add_assoc_long(return_value, "connections", BRIDGE_G(connections));
    add_assoc_long(return_value, "comparisons", BRIDGE_G(comparisons));
    add_assoc_long(return_value, "functions", BRIDGE_G(functions));
    add_assoc_long(return_value, "unicode", BRIDGE_G(unicode));
    add_assoc_long(return_value, "native_unicode", BRIDGE_G(native_unicode));
    add_assoc_long(return_value, "native_folds", BRIDGE_G(native_folds));
#ifdef BRIDGE_BENCH_LIBRARIES
    add_assoc_long(return_value, "library_errors", BRIDGE_G(library_errors));
#endif
}

static const zend_function_entry bridge_functions[] = {
    PHP_FE(mysql_sqlite_bridge_scan, arginfo_scan)
    PHP_FE(mysql_sqlite_bridge_classify, arginfo_classify)
    PHP_FE(mysql_sqlite_bridge_stats, arginfo_stats)
#ifdef HAVE_BRIDGE_SQLITE
    PHP_FE(mysql_sqlite_bridge_open, arginfo_open)
#endif
    PHP_FE_END
};

#ifdef HAVE_BRIDGE_SQLITE
static PHP_MINIT_FUNCTION(mysql_sqlite_bridge)
{
    return bridge_startup();
}

static PHP_MSHUTDOWN_FUNCTION(mysql_sqlite_bridge)
{
    bridge_shutdown();
    return SUCCESS;
}
#endif

static PHP_RINIT_FUNCTION(mysql_sqlite_bridge)
{
#if defined(ZTS) && defined(COMPILE_DL_MYSQL_SQLITE_BRIDGE)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
#ifdef HAVE_BRIDGE_SQLITE
    bridge_reset();
#endif
    memset(ZEND_MODULE_GLOBALS_BULK(mysql_sqlite_bridge), 0, sizeof(zend_mysql_sqlite_bridge_globals));
    return SUCCESS;
}

zend_module_entry mysql_sqlite_bridge_module_entry = {
    STANDARD_MODULE_HEADER,
    "mysql_sqlite_bridge",
    bridge_functions,
#ifdef HAVE_BRIDGE_SQLITE
    PHP_MINIT(mysql_sqlite_bridge),
    PHP_MSHUTDOWN(mysql_sqlite_bridge),
#else
    NULL, NULL,
#endif
    PHP_RINIT(mysql_sqlite_bridge),
    NULL, NULL,
    BRIDGE_VERSION,
    ZEND_MODULE_GLOBALS(mysql_sqlite_bridge),
    NULL, NULL, NULL,
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_MYSQL_SQLITE_BRIDGE
# ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
# endif
ZEND_GET_MODULE(mysql_sqlite_bridge)
#endif
