<?php
/**
 * Router for PHP built-in development server:
 *   php -S 127.0.0.1:8080 router.php
 */

declare(strict_types=1);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Block internal/sensitive paths
if (preg_match('#^/(\.env|backend/config|backend/core|backend/engines|database|storage|cron)(/|$)#i', $uriPath)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden';
    exit;
}

// Route /api/v1/...
if (preg_match('#^/api/v1/(.*)$#', $uriPath, $m)) {
    $_GET['route'] = $m[1];
    $_SERVER['SCRIPT_NAME'] = '/backend/api/v1/index.php';
    require __DIR__ . '/backend/api/v1/index.php';
    exit;
}

// Serve static assets
$filePath = __DIR__ . $uriPath;
if ($uriPath !== '/' && is_file($filePath)) {
    return false;
}

// Directory index routing for /admin, /manager, /install
foreach (['/admin', '/manager', '/install'] as $prefix) {
    if ($uriPath === $prefix || $uriPath === $prefix . '/') {
        $_SERVER['SCRIPT_NAME'] = $prefix . '/index.php';
        require __DIR__ . $prefix . '/index.php';
        exit;
    }
}

require __DIR__ . '/index.php';
