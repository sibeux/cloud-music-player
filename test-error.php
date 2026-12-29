<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

echo "PHP START<br>";

require __DIR__ . '/vendor/autoload.php';

echo "AUTOLOAD OK<br>";
