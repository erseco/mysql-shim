PHP_ARG_ENABLE([pdo-mysql-sqlite], [whether to build the experimental SQLite bridge],
  [AS_HELP_STRING([--enable-pdo-mysql-sqlite], [Build the experimental PDO SQLite bridge])], [no])

PHP_ARG_ENABLE([mysql-replacement], [whether to take the mysql: DSN in an isolated runtime],
  [AS_HELP_STRING([--enable-mysql-replacement], [Requires PHP without pdo_mysql])], [no], [no])

if test "$PHP_PDO_MYSQL_SQLITE" != "no"; then
  if test "$PHP_MYSQL_REPLACEMENT" = "yes"; then
    AC_DEFINE([MYSQL_REPLACEMENT], [1], [Register the isolated pdo_mysql replacement])
  fi
  PHP_NEW_EXTENSION([pdo_mysql_sqlite], [driver.c], [$ext_shared])
  PHP_ADD_EXTENSION_DEP([pdo_mysql_sqlite], [pdo])
fi
