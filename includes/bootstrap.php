<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('CONFIG_DIR', APP_ROOT . '/config');
define('DATA_DIR', APP_ROOT . '/data');
define('DB_CONFIG_FILE', CONFIG_DIR . '/database.php');
define('RULES_CONFIG_FILE', CONFIG_DIR . '/rules.php');
define('APP_SECRET_FILE', CONFIG_DIR . '/.app_secret');
define('TBL_LINKS', 'we0_tracking_links');
define('TBL_CLICKS', 'we0_tracking_clicks');

if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    $isHttps = isHttpsRequest();
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function isHttpsRequest(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return false;
}

function getAppOrigin(): string
{
    $scheme = isHttpsRequest() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', (string) $host);
    if ($host === '') {
        $host = 'localhost';
    }
    return $scheme . '://' . $host;
}

function getAppBaseUrl(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
    $dir = rtrim(dirname($script), '/');
    if (str_ends_with($dir, '/go')) {
        $dir = substr($dir, 0, -3);
    }
    if ($dir === '.' || $dir === '/') {
        $dir = '';
    }
    return getAppOrigin() . $dir;
}

function getCsrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

function verifyCsrfToken(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || $token === null || $token === '') {
        return false;
    }
    return hash_equals((string) $_SESSION['csrf_token'], $token);
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function ensureDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
}

function getAppSecret(): string
{
    ensureDirectory(CONFIG_DIR);
    if (is_file(APP_SECRET_FILE)) {
        $secret = trim((string) file_get_contents(APP_SECRET_FILE));
        if (strlen($secret) >= 32) {
            return $secret;
        }
    }
    $secret = bin2hex(random_bytes(32));
    @file_put_contents(APP_SECRET_FILE, $secret, LOCK_EX);
    @chmod(APP_SECRET_FILE, 0600);
    return $secret;
}

function hashVisitorIp(string $ip): string
{
    return hash_hmac('sha256', $ip, getAppSecret());
}

function writeProtectedPhpConfig(string $filePath, array $data): bool
{
    ensureDirectory(dirname($filePath));
    $exported = var_export($data, true);
    $content = "<?php\n"
        . "if (!defined('APP_ROOT')) {\n"
        . "    http_response_code(403);\n"
        . "    exit('403 Forbidden');\n"
        . "}\n\n"
        . "return " . $exported . ";\n";

    $tmpPath = $filePath . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmpPath, $content, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmpPath, 0600);
    return rename($tmpPath, $filePath);
}

function loadDatabaseConfig(): ?array
{
    if (!is_file(DB_CONFIG_FILE)) {
        return null;
    }
    $cfg = require DB_CONFIG_FILE;
    if (!is_array($cfg) || empty($cfg['host']) || empty($cfg['dbname']) || !array_key_exists('username', $cfg)) {
        return null;
    }
    return [
        'host'     => (string) $cfg['host'],
        'port'     => (int) ($cfg['port'] ?? 3306),
        'dbname'   => (string) $cfg['dbname'],
        'username' => (string) $cfg['username'],
        'password' => (string) ($cfg['password'] ?? ''),
        'charset'  => (string) ($cfg['charset'] ?? 'utf8mb4'),
    ];
}

function getDefaultTrafficRules(): array
{
    return [
        'country_mode'           => 'allow_all', // 'allow_all' | 'allowlist' | 'blocklist'
        'source_mode'            => 'allow_all', // 'allow_all' | 'google_or_gclid' | 'google_only'
        'country_allowlist'      => [],
        'country_blocklist'      => [],
        'ip_whitelist'           => [],
        'ip_blacklist'           => [],
        'bot_filtering'          => true,
        'duplicate_filtering'    => false,
        'duplicate_window_sec'   => 60,
        'rate_limiting'          => false,
        'rate_limit_max_clicks'  => 30,
        'rate_limit_window_min'  => 60,
        'trusted_proxies'        => [],
        'default_tracking_domain'=> '',
        'link_domains'           => [],
        'append_utm_links'       => [],
    ];
}

function loadTrafficRules(): array
{
    $defaults = getDefaultTrafficRules();
    if (!is_file(RULES_CONFIG_FILE)) {
        return $defaults;
    }
    $loaded = require RULES_CONFIG_FILE;
    if (!is_array($loaded)) {
        return $defaults;
    }
    return array_merge($defaults, $loaded);
}

require_once __DIR__ . '/validator.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/traffic.php';
