<?php

declare(strict_types=1);
// Test only: the Playground's driver, observed. See observed.php.
defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/mysqli_sqlite_moodle_database.php');
require_once(__DIR__ . '/b8_observed.php');

class mysqli_sqliteobserved_moodle_database extends mysqli_sqlite_moodle_database
{
    use b8_observed_statements;
}
