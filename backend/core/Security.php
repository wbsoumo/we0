<?php
declare(strict_types=1);

class Security
{
    public static function startSession(): void
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = isPlatformHttps();
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function closeSessionIfOpen(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
    }

    public static function e(?string $val): string
    {
        return htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function getCsrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::startSession();
        if (empty($_SESSION['csrf_token']) || !$token) {
            return false;
        }
        return hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    public static function getClientIp(): string
    {
        $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '127.0.0.1';
    }

    public static function getAppSecret(): string
    {
        $secret = trim((string) env('APP_SECRET', ''));
        if (strlen($secret) >= 32) {
            return $secret;
        }
        // Fallback ephemeral per-install key in storage/logs/.app_key only if env unset
        $keyFile = STORAGE_LOGS_DIR . '/.app_key';
        if (is_file($keyFile)) {
            $stored = trim((string) file_get_contents($keyFile));
            if (strlen($stored) >= 32) {
                return $stored;
            }
        }
        if (!is_dir(STORAGE_LOGS_DIR)) {
            @mkdir(STORAGE_LOGS_DIR, 0750, true);
        }
        $generated = bin2hex(random_bytes(32));
        @file_put_contents($keyFile, $generated, LOCK_EX);
        @chmod($keyFile, 0600);
        return $generated;
    }

    public static function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, self::getAppSecret());
    }

    public static function getBearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        }
        if (preg_match('/Bearer\s+(\S+)/i', (string) $header, $m)) {
            return $m[1];
        }
        $alt = trim((string) ($_SERVER['HTTP_X_AUTH_TOKEN'] ?? ''));
        if ($alt !== '') {
            return $alt;
        }
        return null;
    }

    public static function currentUser(): ?array
    {
        $pdo = Database::pdo();

        // 1. Check Bearer token first (Android app & API clients)
        $bearer = self::getBearerToken();
        if ($bearer !== null) {
            $tokenHash = self::hashToken($bearer);
            $stmt = $pdo->prepare(
                'SELECT u.id, u.agent_code, u.full_name, u.email, u.mobile, u.status, u.role_id,
                        u.availability_status, u.max_active_leads, u.daily_target, u.monthly_target,
                        r.slug AS role_slug, r.name AS role_name, r.permissions_json,
                        s.id AS session_id, s.device_type, s.expires_at
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE s.token_hash = ? AND (s.device_type = "android" OR s.expires_at > NOW())
                 LIMIT 1'
            );
            $stmt->execute([$tokenHash]);
            $user = $stmt->fetch();
            if ($user && $user['status'] === 'active') {
                // Keep mobile agent sessions persistent until explicit Sign Out
                if ($user['device_type'] === 'android' && strtotime((string) $user['expires_at']) < (time() + 86400 * 180)) {
                    $pdo->prepare('UPDATE user_sessions SET expires_at = DATE_ADD(NOW(), INTERVAL 3650 DAY) WHERE id = ?')
                        ->execute([(int) $user['session_id']]);
                }
                $user['permissions'] = json_decode((string) $user['permissions_json'], true) ?: [];
                $user['auth_via'] = 'bearer';
                return $user;
            }
            return null;
        }

        // 2. Check Web Session
        self::startSession();
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT u.id, u.agent_code, u.full_name, u.email, u.mobile, u.status, u.role_id,
                    u.availability_status, u.max_active_leads, u.daily_target, u.monthly_target,
                    r.slug AS role_slug, r.name AS role_name, r.permissions_json
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'active') {
            unset($_SESSION['user_id']);
            return null;
        }
        $user['permissions'] = json_decode((string) $user['permissions_json'], true) ?: [];
        $user['auth_via'] = 'session';
        return $user;
    }

    public static function requireAuth(array $allowedRoles = []): array
    {
        $user = self::currentUser();
        if ($user === null) {
            Response::error('Authentication required.', 401);
        }

        // Enforce CSRF on session-authenticated state-changing requests
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($user['auth_via'] === 'session' && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? null);
            if (!self::verifyCsrf(is_string($csrf) ? $csrf : null)) {
                Response::error('Invalid or expired CSRF token.', 403);
            }
        }

        if ($allowedRoles !== [] && !in_array($user['role_slug'], $allowedRoles, true)) {
            Response::error('Insufficient permissions for this action.', 403);
        }

        return $user;
    }

    public static function hasRolePermission(array $user, string $perm): bool
    {
        if (($user['role_slug'] ?? '') === 'super_admin') {
            return true;
        }
        $perms = $user['permissions'] ?? [];
        if (in_array('*', $perms, true)) {
            return true;
        }
        return in_array($perm, $perms, true);
    }

    public static function requireRolePermission(array $user, string $perm): void
    {
        if (!self::hasRolePermission($user, $perm)) {
            Response::error('Your role does not currently have access to perform this action.', 403);
        }
    }

    public static function requireCsrfForPublicPost(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'POST') {
            return;
        }
        // Only enforce CSRF if not a stateless API bearer call; web login sends CSRF header
        if (isset($_SERVER['HTTP_X_CSRF_TOKEN']) || isset($_POST['_csrf'])) {
            $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? null);
            if (!self::verifyCsrf(is_string($csrf) ? $csrf : null)) {
                Response::error('Invalid or expired CSRF token.', 403);
            }
        }
    }

    public static function checkRateLimit(string $bucket, string $key, int $maxHits, int $windowSec): void
    {
        $pdo = Database::pdo();
        $bucketKey = hash('sha256', $bucket . ':' . $key);

        $stmt = $pdo->prepare('SELECT hits, window_expires_at FROM rate_limits WHERE bucket_key = ? LIMIT 1');
        $stmt->execute([$bucketKey]);
        $row = $stmt->fetch();

        if ($row && strtotime((string) $row['window_expires_at']) > time() && (int) $row['hits'] >= $maxHits) {
            self::auditLog(null, 'security.rate_limited', 'rate_limit', null, ['bucket' => $bucket]);
            Response::error('Too many requests. Please wait and try again.', 429);
        }

        $upsert = $pdo->prepare(
            'INSERT INTO rate_limits (bucket_key, hits, window_expires_at)
             VALUES (?, 1, DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE
               hits = IF(window_expires_at <= NOW(), 1, hits + 1),
               window_expires_at = IF(window_expires_at <= NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), window_expires_at)'
        );
        $upsert->execute([$bucketKey, $windowSec, $windowSec]);

        // Opportunistic cleanup of expired buckets (~2% of calls) so rate_limits never grows unboundedly
        try {
            if (random_int(1, 50) === 1) {
                $pdo->exec('DELETE FROM rate_limits WHERE window_expires_at < DATE_SUB(NOW(), INTERVAL 1 HOUR) LIMIT 200');
            }
        } catch (Throwable) {
        }
    }

    public static function encryptSecret(string $plaintext): string
    {
        $key = hash('sha256', self::getAppSecret(), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Unable to encrypt OTP payload.');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function decryptSecret(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $key = hash('sha256', self::getAppSecret(), true);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? null : $plain;
    }

    public static function auditLog(?int $userId, string $action, ?string $entityType = null, ?int $entityId = null, array $details = []): void
    {
        try {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details_json, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId,
                mb_substr($action, 0, 80, 'UTF-8'),
                $entityType,
                $entityId,
                json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                self::getClientIp(),
            ]);
        } catch (Throwable $e) {
            error_log('[PulseFlow] Audit log failed: ' . $e->getMessage());
        }
    }
}
