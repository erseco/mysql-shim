/* SPDX-License-Identifier: GPL-2.0-or-later */
#ifndef PHP_MYSQL_SQLITE_BRIDGE_H
#define PHP_MYSQL_SQLITE_BRIDGE_H

#ifdef HAVE_CONFIG_H
# include "config.h"
#endif
#include "php.h"
#if defined(ZTS) && defined(COMPILE_DL_MYSQL_SQLITE_BRIDGE)
ZEND_TSRMLS_CACHE_EXTERN()
#endif

#define BRIDGE_VERSION "0.1.0-dev"

enum operation { FOLD, LOWER, UPPER, SOUNDEX, OP_COUNT };

ZEND_BEGIN_MODULE_GLOBALS(mysql_sqlite_bridge)
    zend_ulong scans, classifications, plain, comparisons, functions, unicode, connections;
    zend_ulong native_unicode, native_folds;
#ifdef BRIDGE_BENCH_LIBRARIES
    zend_ulong library_errors;
#endif
    zend_function *methods[OP_COUNT];
    int open_flags;
ZEND_END_MODULE_GLOBALS(mysql_sqlite_bridge)
ZEND_EXTERN_MODULE_GLOBALS(mysql_sqlite_bridge)
#define BRIDGE_G(field) ZEND_MODULE_GLOBALS_ACCESSOR(mysql_sqlite_bridge, field)

PHP_FUNCTION(mysql_sqlite_bridge_scan);
PHP_FUNCTION(mysql_sqlite_bridge_classify);

#ifdef HAVE_BRIDGE_SQLITE
PHP_FUNCTION(mysql_sqlite_bridge_open);
zend_result bridge_startup(void);
void bridge_shutdown(void);
void bridge_reset(void);
#endif

extern zend_module_entry mysql_sqlite_bridge_module_entry;
#define phpext_mysql_sqlite_bridge_ptr &mysql_sqlite_bridge_module_entry

#endif
