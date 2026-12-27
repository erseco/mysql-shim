PHP_ARG_ENABLE([mysql-sqlite-bridge], [whether to enable the experimental accelerator],
  [AS_HELP_STRING([--enable-mysql-sqlite-bridge], [Build the experimental accelerator])], [no])
PHP_ARG_ENABLE([bridge-sqlite], [whether to register SQLite callbacks],
  [AS_HELP_STRING([--disable-bridge-sqlite], [Build just the SQL scanner and classifier])], [yes], [no])
PHP_ARG_ENABLE([bridge-wasm], [whether to use the host PHP-WASM SQLite API],
  [AS_HELP_STRING([--enable-bridge-wasm], [Use the host's sqlite3ext.h API table])], [no], [no])

if test "$PHP_MYSQL_SQLITE_BRIDGE" != no; then
  if test "$PHP_BRIDGE_WASM" != no; then
    AC_DEFINE([BRIDGE_WASM], [1], [Use the host's SQLite API table and C locale])
  fi
  if test "$PHP_BRIDGE_SQLITE" != no; then
    AC_DEFINE([HAVE_BRIDGE_SQLITE], [1], [Include SQLite callbacks])
    if test "$PHP_BRIDGE_WASM" = no; then
      PKG_CHECK_MODULES([BRIDGE], [sqlite3 >= 3.8.7])
      PHP_EVAL_INCLINE([$BRIDGE_CFLAGS])
      PHP_EVAL_LIBLINE([$BRIDGE_LIBS], [MYSQL_SQLITE_BRIDGE_SHARED_LIBADD])
      PHP_SUBST([MYSQL_SQLITE_BRIDGE_SHARED_LIBADD])
    fi
    PHP_NEW_EXTENSION([mysql_sqlite_bridge], [bridge.c scanner.c callbacks.c], [$ext_shared])
  else
    PHP_NEW_EXTENSION([mysql_sqlite_bridge], [bridge.c scanner.c], [$ext_shared])
  fi
fi
