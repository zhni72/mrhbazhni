<?php
if (getenv('FINAL01_QA') !== '1') exit(90);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file('/var/www/html' . $path)) return false;
require '/var/www/html/index.php';
