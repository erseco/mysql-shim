<?php

declare(strict_types=1);
// Configuration of a disposable Moodle tree that runs Moodle's own PHPUnit tests.
// Written into the tree by dml-ddl.sh; everything comes from the environment:
//
//   B8_DATA     directory for the data roots and, with the bridge, the SQLite files
//   B8_BACKEND  "bridge": Moodle's MySQL driver on the bridge, wired as the Playground does
//               (dbtype mysqli, dblibrary sqlite, the "file" option);
//               "mysql": the same driver on a real MySQL server (B8_MYSQL_HOST, _PORT, _USER,
//               _PASS, _NAME)
//   B8_OBSERVE  a file: when set, a subclass of the driver that changes nothing writes there
//               every statement and what the database answered
unset($CFG);
global $CFG;
$CFG = new stdClass();

$data = getenv('B8_DATA');
$observed = getenv('B8_OBSERVE') ? 'observed' : '';

// The site itself is never installed: only the PHPUnit one, under its own prefix.
$CFG->dbtype = 'mysqli';
$CFG->dblibrary = 'sqlite';
$CFG->dbhost = 'localhost';
$CFG->dbname = 'unused';
$CFG->dbuser = '';
$CFG->dbpass = '';
$CFG->prefix = 'mdl_';
$CFG->dboptions = ['file' => "$data/unused.mysql.sq3.php"];
$CFG->wwwroot = 'http://localhost';
$CFG->dataroot = "$data/moodledata";
$CFG->admin = 'admin';
$CFG->directorypermissions = 0777;

$CFG->phpunit_prefix = 'phpu_';
$CFG->phpunit_dataroot = "$data/phpunitdata";
$CFG->phpunit_dbtype = 'mysqli';
if (getenv('B8_BACKEND') === 'mysql') {
    $CFG->phpunit_dblibrary = 'native' . $observed;
    $CFG->phpunit_dbhost = getenv('B8_MYSQL_HOST');
    $CFG->phpunit_dbname = getenv('B8_MYSQL_NAME');
    $CFG->phpunit_dbuser = getenv('B8_MYSQL_USER');
    $CFG->phpunit_dbpass = getenv('B8_MYSQL_PASS');
    $CFG->phpunit_dboptions = ['dbport' => (int) getenv('B8_MYSQL_PORT'), 'dbcollation' => 'utf8mb4_unicode_ci'];
} else {
    $CFG->phpunit_dblibrary = 'sqlite' . $observed;
    $CFG->phpunit_dbhost = 'localhost';
    $CFG->phpunit_dbname = 'phpunit';
    $CFG->phpunit_dbuser = '';
    $CFG->phpunit_dbpass = '';
    $CFG->phpunit_dboptions = ['file' => "$data/phpunit.mysql.sq3.php"];
}

require_once(__DIR__ . '/lib/setup.php');
