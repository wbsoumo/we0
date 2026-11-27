<?php
/**
 * Router for PHP built-in development server:
 *   php -S 127.0.0.1:8080 router.php
 */

declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Block internal directories
if (preg_match('#^/(config|includes|database|data)(/|$)#i', $uriPath)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden';
    exit;
}

// Route /go/{short_code}
if (preg_match('#^/go/([A-Za-z0-9_-]+)/?$#', $uriPath, $matches)) {
    $_GET['code'] = $matches[1];
    require __DIR__ . '/go/index.php';
    exit;
}

// Serve existing static assets directly
$filePath = __DIR__ . $uriPath;
if ($uriPath !== '/' && is_file($filePath)) {
    return false;
}

if ($uriPath === '/api.php') {
    require __DIR__ . '/api.php';
    exit;
}

require __DIR__ . '/index.php';
