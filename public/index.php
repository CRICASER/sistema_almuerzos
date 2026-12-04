<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
if (PHP_SAPI === 'cli-server') {
    $url  = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $file = __DIR__ . $url;
    if ($url !== '/' && !preg_match('#(^|/)\.#', $url) && is_file($file)
        && strtolower((string) pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
        return false; // CSS, JS, imágenes, manifest.json, sw.js y offline.html
    }
}
require BASE_PATH . '/app/Router.php';
