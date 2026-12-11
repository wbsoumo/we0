<?php
declare(strict_types=1);

class NotificationEngine
{
    public static function notifyUser(
        int $userId,
        string $eventType,
        string $title,
        string $body,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $deepLink = null
    ): void {
        try {
            $pdo = Database::pdo();
            $link = $deepLink ?? self::deriveDeepLink($entityType, $entityId);

            $ins = $pdo->prepare(
                'INSERT INTO notifications (user_id, role_target, event_type, title, body, entity_type, entity_id, deep_link)
                 VALUES (?, NULL, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $userId,
                mb_substr($eventType, 0, 60, 'UTF-8'),
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $entityType,
                $entityId,
                $link,
            ]);
            $notifId = (int) $pdo->lastInsertId();

            $tokens = self::getActiveTokensForUsers($pdo, [$userId]);
            self::enqueueOutbox($pdo, $notifId, $tokens, $eventType, $title, $body, $link, $entityType, $entityId);
            self::schedulePostResponseFlush();
        } catch (Throwable $e) {
            error_log('[PulseFlow] Notification error: ' . $e->getMessage());
        }
    }

    public static function notifyRole(
        string $roleSlug,
        string $eventType,
        string $title,
        string $body,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $deepLink = null
    ): void {
        try {
            $pdo = Database::pdo();
            $link = $deepLink ?? self::deriveDeepLink($entityType, $entityId);

            $ins = $pdo->prepare(
                'INSERT INTO notifications (user_id, role_target, event_type, title, body, entity_type, entity_id, deep_link)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $roleSlug,
                mb_substr($eventType, 0, 60, 'UTF-8'),
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $entityType,
                $entityId,
                $link,
            ]);
            $notifId = (int) $pdo->lastInsertId();

            $uStmt = $pdo->prepare(
                'SELECT u.id FROM users u
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE r.slug = ? AND u.status = "active"'
            );
            $uStmt->execute([$roleSlug]);
            $userIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($userIds !== []) {
                $tokens = self::getActiveTokensForUsers($pdo, $userIds);
                self::enqueueOutbox($pdo, $notifId, $tokens, $eventType, $title, $body, $link, $entityType, $entityId);
                self::schedulePostResponseFlush();
            }
        } catch (Throwable $e) {
            error_log('[PulseFlow] Role notification error: ' . $e->getMessage());
        }
    }

    public static function listForUser(array $user, int $limit = 50): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT * FROM notifications
             WHERE user_id = ? OR role_target = ?
             ORDER BY created_at DESC, id DESC
             LIMIT ?'
        );
        $stmt->execute([(int) $user['id'], (string) $user['role_slug'], $limit]);
        return $stmt->fetchAll();
    }

    private static bool $shutdownRegistered = false;

    /**
     * Never blocks API transactions or causes client timeouts on slow FCM calls.
     * Flushes after response finishes on PHP-FPM/LiteSpeed; otherwise cPanel cron handles retries.
     */
    private static function schedulePostResponseFlush(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                @litespeed_finish_request();
            } else {
                // Avoid delaying response on servers without background flush; cron/process_notification_outbox.php delivers reliably.
                return;
            }
            try {
                self::processOutbox(10);
            } catch (Throwable $e) {
                error_log('[PulseFlow] Shutdown outbox flush error: ' . $e->getMessage());
            }
        });
    }

    public static function markAllRead(array $user): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? OR role_target = ?')
            ->execute([(int) $user['id'], (string) $user['role_slug']]);
    }

    public static function processOutbox(int $batchLimit = 50): array
    {
        $pdo = Database::pdo();
        $stats = ['processed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'skipped' => false];

        $cfg = self::getFcmServiceAccount();
        if ($cfg === null) {
            $stats['skipped'] = true;
            return $stats;
        }

        $accessToken = self::getGoogleAccessToken($cfg);
        if ($accessToken === null) {
            $stats['skipped'] = true;
            return $stats;
        }

        $stmt = $pdo->prepare(
            'SELECT * FROM notification_outbox
             WHERE status = "pending" AND next_retry_at <= NOW() AND attempts < max_attempts
             ORDER BY id ASC
             LIMIT ?'
        );
        $stmt->execute([$batchLimit]);
        $jobs = $stmt->fetchAll();

        foreach ($jobs as $job) {
            $stats['processed']++;
            $jobId = (int) $job['id'];
            $attempts = (int) $job['attempts'] + 1;
            $data = json_decode((string) ($job['data_json'] ?? '{}'), true) ?: [];

            $result = self::sendFcmV1(
                $cfg['project_id'],
                $accessToken,
                (string) $job['fcm_token'],
                (string) $job['title'],
                (string) $job['body'],
                $data
            );

            if ($result['ok']) {
                $pdo->prepare('UPDATE notification_outbox SET status = "sent", attempts = ?, sent_at = NOW(), last_error = NULL WHERE id = ?')
                    ->execute([$attempts, $jobId]);
                if (!empty($job['notification_id'])) {
                    $pdo->prepare('UPDATE notifications SET push_sent = 1 WHERE id = ?')
                        ->execute([(int) $job['notification_id']]);
                }
                $stats['sent']++;
            } else {
                $err = mb_substr((string) ($result['error'] ?? 'FCM error'), 0, 490, 'UTF-8');
                $isPermanent = !empty($result['unregistered']) || $attempts >= (int) $job['max_attempts'];
                if (!empty($result['unregistered']) && !empty($job['device_id'])) {
                    $pdo->prepare('UPDATE user_devices SET is_active = 0 WHERE id = ?')->execute([(int) $job['device_id']]);
                }
                $backoffSec = min(3600, (int) (pow(2, $attempts) * 30));
                $pdo->prepare(
                    'UPDATE notification_outbox
                     SET status = ?, attempts = ?, next_retry_at = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ?
                     WHERE id = ?'
                )->execute([$isPermanent ? 'failed' : 'pending', $attempts, $backoffSec, $err, $jobId]);
                if ($isPermanent) {
                    $stats['failed']++;
                } else {
                    $stats['retried']++;
                }
            }
        }

        return $stats;
    }

    private static function deriveDeepLink(?string $entityType, ?int $entityId): ?string
    {
        if ($entityType === 'campaign' && $entityId) {
            return 'pulseflow://campaign/' . $entityId;
        }
        if ($entityType === 'application' && $entityId) {
            return 'pulseflow://application/' . $entityId;
        }
        if ($entityType === 'wallet' || $entityType === 'withdrawal') {
            return 'pulseflow://wallet';
        }
        return null;
    }

    private static function getActiveTokensForUsers(PDO $pdo, array $userIds): array
    {
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT id AS device_id, user_id, fcm_token
             FROM user_devices
             WHERE user_id IN ({$placeholders}) AND is_active = 1 AND fcm_token != ''"
        );
        $stmt->execute(array_values($userIds));
        $devices = $stmt->fetchAll();

        $seenTokens = [];
        $out = [];
        foreach ($devices as $d) {
            $tok = (string) $d['fcm_token'];
            if (!isset($seenTokens[$tok])) {
                $seenTokens[$tok] = true;
                $out[] = [
                    'device_id' => (int) $d['device_id'],
                    'user_id'   => (int) $d['user_id'],
                    'fcm_token' => $tok,
                ];
            }
        }

        // Fallback to legacy users.fcm_token column if not already in user_devices
        $uStmt = $pdo->prepare(
            "SELECT id AS user_id, fcm_token FROM users WHERE id IN ({$placeholders}) AND fcm_token IS NOT NULL AND fcm_token != ''"
        );
        $uStmt->execute(array_values($userIds));
        foreach ($uStmt->fetchAll() as $u) {
            $tok = (string) $u['fcm_token'];
            if (!isset($seenTokens[$tok])) {
                $seenTokens[$tok] = true;
                $out[] = [
                    'device_id' => null,
                    'user_id'   => (int) $u['user_id'],
                    'fcm_token' => $tok,
                ];
            }
        }

        return $out;
    }

    private static function enqueueOutbox(
        PDO $pdo,
        int $notifId,
        array $tokens,
        string $eventType,
        string $title,
        string $body,
        ?string $deepLink,
        ?string $entityType,
        ?int $entityId
    ): void {
        if ($tokens === []) {
            return;
        }
        $dataJson = json_encode(array_filter([
            'event_type'  => $eventType,
            'entity_type' => $entityType,
            'entity_id'   => $entityId !== null ? (string) $entityId : null,
            'deep_link'   => $deepLink,
        ], static fn($v): bool => $v !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $ins = $pdo->prepare(
            'INSERT INTO notification_outbox
             (notification_id, user_id, device_id, fcm_token, title, body, deep_link, data_json, status, next_retry_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "pending", NOW())'
        );
        foreach ($tokens as $t) {
            $ins->execute([
                $notifId,
                $t['user_id'],
                $t['device_id'],
                $t['fcm_token'],
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $deepLink,
                $dataJson,
            ]);
        }
    }

    public static function getFcmServiceAccount(): ?array
    {
        $candidates = [
            STORAGE_LOGS_DIR . '/.fcm_service_account.json',
            trim((string) env('FCM_SERVICE_ACCOUNT_JSON', '')),
        ];
        foreach ($candidates as $jsonPath) {
            if ($jsonPath !== '' && is_file($jsonPath)) {
                $decoded = json_decode((string) file_get_contents($jsonPath), true);
                if (is_array($decoded) && !empty($decoded['project_id']) && !empty($decoded['client_email']) && !empty($decoded['private_key'])) {
                    return [
                        'project_id'   => (string) $decoded['project_id'],
                        'client_email' => (string) $decoded['client_email'],
                        'private_key'  => (string) $decoded['private_key'],
                    ];
                }
            }
        }

        $projectId = trim((string) env('FCM_PROJECT_ID', ''));
        $clientEmail = trim((string) env('FCM_CLIENT_EMAIL', ''));
        $privateKey = str_replace('\n', "\n", trim((string) env('FCM_PRIVATE_KEY', '')));

        if ($projectId !== '' && $clientEmail !== '' && $privateKey !== '') {
            return [
                'project_id'   => $projectId,
                'client_email' => $clientEmail,
                'private_key'  => $privateKey,
            ];
        }

        return null;
    }

    public static function saveFcmServiceAccountJson(string $rawJson): array
    {
        $decoded = json_decode(trim($rawJson), true);
        if (
            !is_array($decoded)
            || ($decoded['type'] ?? '') !== 'service_account'
            || empty($decoded['project_id'])
            || empty($decoded['client_email'])
            || empty($decoded['private_key'])
        ) {
            Response::error('Invalid Firebase service_account JSON. Must include project_id, client_email, and private_key.', 422);
        }

        $privKey = str_replace('\n', "\n", (string) $decoded['private_key']);
        if (!function_exists('openssl_pkey_get_private') || @openssl_pkey_get_private($privKey) === false) {
            Response::error('Service account private_key could not be parsed by OpenSSL.', 422);
        }

        if (!is_dir(STORAGE_LOGS_DIR)) {
            @mkdir(STORAGE_LOGS_DIR, 0750, true);
        }
        $target = STORAGE_LOGS_DIR . '/.fcm_service_account.json';
        $payload = json_encode([
            'type'         => 'service_account',
            'project_id'   => (string) $decoded['project_id'],
            'private_key'  => $privKey,
            'client_email' => (string) $decoded['client_email'],
            'token_uri'    => (string) ($decoded['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if (@file_put_contents($target, $payload, LOCK_EX) === false) {
            Response::error('Failed to store service account file on server.', 500);
        }
        @chmod($target, 0600);
        @unlink(STORAGE_LOGS_DIR . '/.fcm_oauth_cache.json');

        return [
            'project_id'   => (string) $decoded['project_id'],
            'client_email' => (string) $decoded['client_email'],
        ];
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function getGoogleAccessToken(array $sa): ?string
    {
        $cacheFile = STORAGE_LOGS_DIR . '/.fcm_oauth_cache.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['access_token']) && (int) ($cached['expires_at'] ?? 0) > (time() + 60)) {
                return (string) $cached['access_token'];
            }
        }

        if (!function_exists('openssl_sign') || !function_exists('curl_init')) {
            return null;
        }

        $now = time();
        $header = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::base64UrlEncode(json_encode([
            'iss'   => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $unsigned = $header . '.' . $claims;
        $signature = '';
        if (!@openssl_sign($unsigned, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $jwt = $unsigned . '.' . self::base64UrlEncode($signature);

        $ch = curl_init('https://oauth2.googleapis.com/token');
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS     => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ]),
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code !== 200 || !is_string($resp)) {
            return null;
        }
        $tokData = json_decode($resp, true);
        if (!is_array($tokData) || empty($tokData['access_token'])) {
            return null;
        }

        $token = (string) $tokData['access_token'];
        $expiresIn = (int) ($tokData['expires_in'] ?? 3500);
        if (!is_dir(STORAGE_LOGS_DIR)) {
            @mkdir(STORAGE_LOGS_DIR, 0750, true);
        }
        @file_put_contents($cacheFile, json_encode([
            'access_token' => $token,
            'expires_at'   => time() + $expiresIn,
        ]), LOCK_EX);

        return $token;
    }

    private static function sendFcmV1(
        string $projectId,
        string $accessToken,
        string $deviceToken,
        string $title,
        string $body,
        array $data = []
    ): array {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'cURL extension unavailable'];
        }

        $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
        $strData = [];
        foreach ($data as $k => $v) {
            $strData[(string) $k] = (string) $v;
        }
        $strData['title'] = $title;
        $strData['body'] = $body;

        $eventType = (string) ($strData['event_type'] ?? '');
        $isHighBell = in_array($eventType, ['campaign_published', 'campaign_access_approved'], true);

        if ($isHighBell) {
            // Data-only high-priority payload guarantees background/killed BroadcastReceiver wakeup for Uber-style overlay
            $payload = [
                'message' => [
                    'token'   => $deviceToken,
                    'data'    => $strData,
                    'android' => [
                        'priority' => 'HIGH',
                        'ttl'      => '120s',
                    ],
                ],
            ];
        } else {
            $payload = [
                'message' => [
                    'token'        => $deviceToken,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data'         => $strData,
                    'android'      => [
                        'priority'     => 'HIGH',
                        'notification' => [
                            'channel_id'            => 'pulseflow_high_priority',
                            'sound'                 => 'default',
                            'notification_priority' => 'PRIORITY_HIGH',
                        ],
                    ],
                ],
            ];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'error' => 'cURL init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code >= 200 && $code < 300) {
            return ['ok' => true];
        }

        $bodyStr = is_string($resp) ? $resp : 'HTTP ' . $code;
        $unregistered = str_contains($bodyStr, 'UNREGISTERED') || str_contains($bodyStr, 'NOT_FOUND');
        return ['ok' => false, 'error' => "HTTP {$code}: {$bodyStr}", 'unregistered' => $unregistered];
    }
}
