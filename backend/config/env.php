<?php
declare(strict_types=1);

define('PLATFORM_ROOT', dirname(__DIR__, 2));
define('STORAGE_DOCS_DIR', PLATFORM_ROOT . '/storage/documents');
define('STORAGE_LOGS_DIR', PLATFORM_ROOT . '/storage/logs');
define('ENV_FILE_PATH', PLATFORM_ROOT . '/.env');

/**
 * Loads environment variables from .env (when present) and OS environment.
 * Never embeds hardcoded credentials or API secrets.
 */
function loadPlatformEnv(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    if (is_file(ENV_FILE_PATH)) {
        $lines = file(ENV_FILE_PATH, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                    continue;
                }
                [$key, $val] = explode('=', $trimmed, 2);
                $key = trim($key);
                $val = trim($val);
                if (
                    (str_starts_with($val, '"') && str_ends_with($val, '"'))
                    || (str_starts_with($val, "'") && str_ends_with($val, "'"))
                ) {
                    $val = substr($val, 1, -1);
                }
                if ($key !== '' && getenv($key) === false) {
                    putenv($key . '=' . $val);
                    $_ENV[$key] = $val;
                }
            }
        }
    }

    $tz = env('APP_TIMEZONE', 'UTC');
    if ($tz !== '') {
        @date_default_timezone_set($tz);
    }
}

function env(string $key, ?string $default = null): ?string
{
    loadPlatformEnv();
    $val = getenv($key);
    if ($val === false) {
        return $_ENV[$key] ?? $default;
    }
    return (string) $val;
}

function envBool(string $key, bool $default = false): bool
{
    $val = env($key);
    if ($val === null || $val === '') {
        return $default;
    }
    return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
}

function getDbEnvConfig(): array
{
    return [
        'host'     => env('DB_HOST', 'localhost') ?: 'localhost',
        'port'     => (int) (env('DB_PORT', '3306') ?: 3306),
        'dbname'   => env('DB_NAME', '') ?: '',
        'username' => env('DB_USER', '') ?: '',
        'password' => env('DB_PASS', '') ?? '',
        'charset'  => env('DB_CHARSET', 'utf8mb4') ?: 'utf8mb4',
    ];
}

function isPlatformHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return false;
}

function getPlatformBaseUrl(): string
{
    $configured = rtrim((string) env('APP_URL', ''), '/');
    if ($configured !== '' && $configured !== 'https://your-domain.com') {
        return $configured;
    }
    $scheme = isPlatformHttps() ? 'https' : 'http';
    $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return $scheme . '://' . ($host !== '' ? $host : 'localhost');
}

loadPlatformEnv();
