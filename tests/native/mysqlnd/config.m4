PHP_ARG_ENABLE([mysqlnd_bridge], [test the isolated SQLite backend],
  [AS_HELP_STRING([--enable-mysqlnd-bridge], [Build an experimental mysqlnd backend for CLI tests])], [no])

if test "$PHP_MYSQLND_BRIDGE" != "no"; then
  PHP_NEW_EXTENSION([mysqlnd_bridge], [bridge.c], [$ext_shared])
  PHP_ADD_EXTENSION_DEP([mysqlnd_bridge], [mysqlnd])
fi
