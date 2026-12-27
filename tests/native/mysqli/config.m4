PHP_ARG_ENABLE([mysqli-sqlite], [whether to build the isolated mysqli replacement],
  [AS_HELP_STRING([--enable-mysqli-sqlite], [Build a test-only mysqli module. Requires a PHP runtime without mysqli.])], [no])

if test "$PHP_MYSQLI_SQLITE" != no; then
  PHP_NEW_EXTENSION([mysqli_sqlite], [mysqli.c], [$ext_shared])
fi
