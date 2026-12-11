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
        ?int $entityId = null
    ): void {
        try {
            $pdo = Database::pdo();
            $ins = $pdo->prepare(
                'INSERT INTO notifications (user_id, role_target, event_type, title, body, entity_type, entity_id)
                 VALUES (?, NULL, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $userId,
                mb_substr($eventType, 0, 60, 'UTF-8'),
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $entityType,
                $entityId,
            ]);
            $notifId = (int) $pdo->lastInsertId();

            $uStmt = $pdo->prepare('SELECT fcm_token FROM users WHERE id = ? AND fcm_token IS NOT NULL LIMIT 1');
            $uStmt->execute([$userId]);
            $fcmToken = $uStmt->fetchColumn();
            if (is_string($fcmToken) && $fcmToken !== '') {
                if (self::sendFcmPush([$fcmToken], $title, $body, ['event_type' => $eventType, 'entity_id' => (string) ($entityId ?? '')])) {
                    $pdo->prepare('UPDATE notifications SET push_sent = 1 WHERE id = ?')->execute([$notifId]);
                }
            }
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
        ?int $entityId = null
    ): void {
        try {
            $pdo = Database::pdo();
            $ins = $pdo->prepare(
                'INSERT INTO notifications (user_id, role_target, event_type, title, body, entity_type, entity_id)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $roleSlug,
                mb_substr($eventType, 0, 60, 'UTF-8'),
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $entityType,
                $entityId,
            ]);
            $notifId = (int) $pdo->lastInsertId();

            $tStmt = $pdo->prepare(
                'SELECT u.fcm_token FROM users u
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE r.slug = ? AND u.status = "active" AND u.fcm_token IS NOT NULL AND u.fcm_token != ""'
            );
            $tStmt->execute([$roleSlug]);
            $tokens = $tStmt->fetchAll(PDO::FETCH_COLUMN);
            if ($tokens !== [] && self::sendFcmPush($tokens, $title, $body, ['event_type' => $eventType, 'entity_id' => (string) ($entityId ?? '')])) {
                $pdo->prepare('UPDATE notifications SET push_sent = 1 WHERE id = ?')->execute([$notifId]);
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

    public static function markAllRead(array $user): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? OR role_target = ?')
            ->execute([(int) $user['id'], (string) $user['role_slug']]);
    }

    private static function sendFcmPush(array $tokens, string $title, string $body, array $data = []): bool
    {
        $serverKey = trim((string) env('FCM_SERVER_KEY', ''));
        if ($serverKey === '' || !function_exists('curl_init')) {
            return false;
        }
        $ch = curl_init('https://fcm.googleapis.com/fcm/send');
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => [
                'Authorization: key=' . $serverKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'registration_ids' => array_values($tokens),
                'notification'     => ['title' => $title, 'body' => $body],
                'data'             => $data,
            ]),
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return $code >= 200 && $code < 300;
    }
}
