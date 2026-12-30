<?php

declare(strict_types=1);
// Test only: Moodle's MySQL driver on a real server, observed. See observed.php.
defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/mysqli_native_moodle_database.php');
require_once(__DIR__ . '/b8_observed.php');

class mysqli_nativeobserved_moodle_database extends mysqli_native_moodle_database
{
    use b8_observed_statements;
}
