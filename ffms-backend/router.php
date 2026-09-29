<?php
/**
 * FFMS Local Development Router for PHP Built-in Server
 * Usage: php -S 127.0.0.1:8000 router.php
 * Must be run from the project root directory:
 *   cd "path/to/ffms-backend"
 *   C:\xampp\php\php.exe -S 127.0.0.1:8000 router.php
 *
 * NOTE: When running under XAMPP Apache, the .htaccess handles routing.
 * This router is only needed if using the PHP built-in server.
 */

// Resolve the project root based on this file's location
define('PROJECT_ROOT', __DIR__);

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Forward all /api/ requests to api/index.php
if (strpos($uri, '/api') === 0) {
    require PROJECT_ROOT . '/api/index.php';
    exit;
}

// Serve built React assets from dist/
$distPath = PROJECT_ROOT . '/dist' . $uri;
if ($uri !== '/' && file_exists($distPath) && !is_dir($distPath)) {
    return false; // let PHP serve the static file
}

// SPA fallback: serve dist/index.html for all non-API routes
$indexHtml = PROJECT_ROOT . '/dist/index.html';
if (file_exists($indexHtml)) {
    readfile($indexHtml);
    exit;
}

http_response_code(404);
header('Content-Type: text/plain');
echo "404 Not Found. Run 'npm run build' to generate the React frontend in dist/";
?>