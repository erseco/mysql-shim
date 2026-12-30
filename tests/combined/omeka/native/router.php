<?php

declare(strict_types=1);
// Router of PHP's built-in server for the native control site: a file that
// exists is served as it is (PHP files run), everything else goes to Omeka's
// front script, as its .htaccess does. Configuration and logs are refused.
$root = $_SERVER['DOCUMENT_ROOT'];
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (preg_match('~\.ini$|^/(?:config|logs)/~', $path)) {
    http_response_code(403);
    return true;
}
if ($path !== '/' && is_file($root . $path)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
chdir($root);
require $root . '/index.php';
