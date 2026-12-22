<?php
// Lokaler Testserver: bildet die Rewrite-Regel /app → app.html aus der .htaccess nach.
// Dazu dieselbe Content-Security-Policy wie live, damit der Browser-Test Verstöße bemerkt.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = realpath(__DIR__ . '/..' . ($path === '/app' ? '/app.html' : ($path === '/' ? '/index.html' : (string)$path)));
if ($file !== false && dirname($file) === dirname(__DIR__) && str_ends_with($file, '.html')) {
    if (preg_match('/Content-Security-Policy "([^"]+)"/', (string)file_get_contents(__DIR__ . '/../.htaccess'), $m)) {
        header('Content-Security-Policy: ' . $m[1]);
    }
    header('Content-Type: text/html; charset=UTF-8');
    readfile($file);
    return true;
}
return false;
