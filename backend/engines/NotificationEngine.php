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
        ?string $deepLink = null,
        ?string $iconUrl = null,
        ?string $imageUrl = null
    ): void {
        try {
            $pdo = Database::pdo();
            $link = $deepLink ?? self::deriveDeepLink($entityType, $entityId);

            $ins = $pdo->prepare(
                'INSERT INTO notifications (user_id, role_target, event_type, title, body, entity_type, entity_id, deep_link, icon_url, image_url)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $roleSlug,
                mb_substr($eventType, 0, 60, 'UTF-8'),
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $entityType,
                $entityId,
                $link,
                $iconUrl,
                $imageUrl,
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
                self::enqueueOutbox($pdo, $notifId, $tokens, $eventType, $title, $body, $link, $entityType, $entityId, $iconUrl, $imageUrl);
                self::schedulePostResponseFlush();
            }
        } catch (Throwable $e) {
            error_log('[PulseFlow] Role notification error: ' . $e->getMessage());
        }
    }

    public static function notifyUsers(
        array $userIds,
        string $eventType,
        string $title,
        string $body,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $deepLink = null,
        ?string $iconUrl = null,
        ?string $imageUrl = null
    ): array {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn(int $v): bool => $v > 0)));
        if ($cleanIds === []) {
            return ['notified_users' => 0, 'queued_devices' => 0];
        }

        $pdo = Database::pdo();
        $link = $deepLink ?? self::deriveDeepLink($entityType, $entityId);
        $cleanEvent = mb_substr($eventType, 0, 60, 'UTF-8');
        $cleanTitle = mb_substr($title, 0, 160, 'UTF-8');
        $cleanBody = mb_substr($body, 0, 500, 'UTF-8');

        $ph = implode(',', array_fill(0, count($cleanIds), '?'));
        $uStmt = $pdo->prepare("SELECT id FROM users WHERE id IN ({$ph}) AND status = 'active'");
        $uStmt->execute($cleanIds);
        $activeIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($activeIds === []) {
            return ['notified_users' => 0, 'queued_devices' => 0];
        }

        $ins = $pdo->prepare(
            'INSERT INTO notifications (user_id, role_target, event_type, title, body, entity_type, entity_id, deep_link, icon_url, image_url)
             VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $tokensByUser = [];
        foreach (self::getActiveTokensForUsers($pdo, $activeIds) as $tok) {
            $tokensByUser[(int) $tok['user_id']][] = $tok;
        }

        $queuedDevices = 0;
        foreach ($activeIds as $uid) {
            $ins->execute([$uid, $cleanEvent, $cleanTitle, $cleanBody, $entityType, $entityId, $link, $iconUrl, $imageUrl]);
            $notifId = (int) $pdo->lastInsertId();
            $uTokens = $tokensByUser[$uid] ?? [];
            if ($uTokens !== []) {
                self::enqueueOutbox($pdo, $notifId, $uTokens, $cleanEvent, $cleanTitle, $cleanBody, $link, $entityType, $entityId, $iconUrl, $imageUrl);
                $queuedDevices += count($uTokens);
            }
        }

        if ($queuedDevices > 0) {
            self::schedulePostResponseFlush();
        }

        return ['notified_users' => count($activeIds), 'queued_devices' => $queuedDevices];
    }

    public static function resolveTargetUsers(array $criteria): array
    {
        $pdo = Database::pdo();
        $mode = trim((string) ($criteria['mode'] ?? 'users'));
        $targetIds = [];

        if ($mode === 'users') {
            $raw = is_array($criteria['user_ids'] ?? null) ? $criteria['user_ids'] : [];
            $targetIds = array_values(array_unique(array_filter(array_map('intval', $raw), static fn(int $v): bool => $v > 0)));
        } elseif ($mode === 'role') {
            $role = trim((string) ($criteria['role_target'] ?? 'field_agent'));
            if ($role === 'all') {
                $targetIds = array_map('intval', $pdo->query(
                    'SELECT id FROM users WHERE status = "active"'
                )->fetchAll(PDO::FETCH_COLUMN));
            } else {
                $stmt = $pdo->prepare(
                    'SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = ? AND u.status = "active"'
                );
                $stmt->execute([$role]);
                $targetIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            }
        } elseif ($mode === 'group') {
            $groupId = (int) ($criteria['group_id'] ?? 0);
            if ($groupId > 0) {
                $gStmt = $pdo->prepare('SELECT member_user_ids_json FROM notification_groups WHERE id = ? LIMIT 1');
                $gStmt->execute([$groupId]);
                $json = $gStmt->fetchColumn();
                if ($json !== false) {
                    $decoded = json_decode((string) $json, true);
                    if (is_array($decoded)) {
                        $targetIds = array_map('intval', $decoded);
                    }
                }
            }
            $extra = is_array($criteria['user_ids'] ?? null) ? array_map('intval', $criteria['user_ids']) : [];
            $targetIds = array_values(array_unique(array_filter(array_merge($targetIds, $extra), static fn(int $v): bool => $v > 0)));
        } elseif ($mode === 'campaign_segment') {
            $campaignId = (int) ($criteria['campaign_id'] ?? 0);
            $segment = trim((string) ($criteria['segment'] ?? 'has_access'));
            $beforeRaw = trim((string) ($criteria['before_date'] ?? ''));
            $beforeDt = null;
            if ($beforeRaw !== '') {
                $ts = strtotime($beforeRaw);
                if ($ts !== false) {
                    $beforeDt = date('Y-m-d H:i:s', strlen($beforeRaw) <= 10 ? strtotime(date('Y-m-d 23:59:59', $ts)) : $ts);
                }
            }

            if ($campaignId > 0) {
                $cStmt = $pdo->prepare('SELECT id, visibility, allow_direct_public FROM campaigns WHERE id = ? LIMIT 1');
                $cStmt->execute([$campaignId]);
                $camp = $cStmt->fetch();

                if ($camp) {
                    if ($segment === 'has_access') {
                        if (($camp['visibility'] ?? 'public') === 'public' && !empty($camp['allow_direct_public'])) {
                            $targetIds = array_map('intval', $pdo->query(
                                'SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = "field_agent" AND u.status = "active"'
                            )->fetchAll(PDO::FETCH_COLUMN));
                        } else {
                            $st = $pdo->prepare('SELECT agent_id FROM campaign_agent_access WHERE campaign_id = ? AND status = "approved"');
                            $st->execute([$campaignId]);
                            $targetIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                        }
                    } elseif ($segment === 'interested') {
                        $st = $pdo->prepare(
                            'SELECT agent_id FROM campaign_agent_access WHERE campaign_id = ? AND status IN ("pending", "approved")
                             UNION
                             SELECT agent_id FROM applications WHERE campaign_id = ? AND status = "Draft"'
                        );
                        $st->execute([$campaignId, $campaignId]);
                        $targetIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    } elseif ($segment === 'submitted_leads') {
                        $st = $pdo->prepare('SELECT DISTINCT agent_id FROM applications WHERE campaign_id = ? AND status != "Draft"');
                        $st->execute([$campaignId]);
                        $targetIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    } elseif ($segment === 'submitted_before') {
                        $cutoff = $beforeDt ?? date('Y-m-d H:i:s');
                        $st = $pdo->prepare(
                            'SELECT DISTINCT agent_id FROM applications WHERE campaign_id = ? AND created_at <= ?
                             UNION
                             SELECT DISTINCT agent_id FROM campaign_agent_access WHERE campaign_id = ? AND created_at <= ?'
                        );
                        $st->execute([$campaignId, $cutoff, $campaignId, $cutoff]);
                        $targetIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    } elseif ($segment === 'no_submission_yet') {
                        if (($camp['visibility'] ?? 'public') === 'public' && !empty($camp['allow_direct_public'])) {
                            $st = $pdo->prepare(
                                'SELECT u.id FROM users u
                                 INNER JOIN roles r ON r.id = u.role_id AND r.slug = "field_agent"
                                 WHERE u.status = "active"
                                   AND NOT EXISTS (SELECT 1 FROM applications a WHERE a.campaign_id = ? AND a.agent_id = u.id AND a.status != "Draft")'
                            );
                            $st->execute([$campaignId]);
                        } else {
                            $st = $pdo->prepare(
                                'SELECT caa.agent_id FROM campaign_agent_access caa
                                 WHERE caa.campaign_id = ? AND caa.status IN ("pending", "approved")
                                   AND NOT EXISTS (SELECT 1 FROM applications a WHERE a.campaign_id = ? AND a.agent_id = caa.agent_id AND a.status != "Draft")'
                            );
                            $st->execute([$campaignId, $campaignId]);
                        }
                        $targetIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    } elseif ($segment === 'approved_leads') {
                        $st = $pdo->prepare('SELECT DISTINCT agent_id FROM applications WHERE campaign_id = ? AND status = "Approved"');
                        $st->execute([$campaignId]);
                        $targetIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    }
                }
            }
        }

        if ($targetIds === []) {
            return ['users' => [], 'user_ids' => [], 'fcm_devices' => 0];
        }

        $targetIds = array_values(array_unique($targetIds));
        $ph = implode(',', array_fill(0, count($targetIds), '?'));
        $uStmt = $pdo->prepare(
            "SELECT u.id, u.agent_code, u.full_name, u.mobile, u.email, r.slug AS role_slug,
                    (SELECT COUNT(DISTINCT d.fcm_token) FROM user_devices d WHERE d.user_id = u.id AND d.is_active = 1 AND d.fcm_token != '') AS device_count,
                    (u.fcm_token IS NOT NULL AND u.fcm_token != '') AS has_legacy_fcm
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id IN ({$ph}) AND u.status = 'active'
             ORDER BY u.full_name ASC"
        );
        $uStmt->execute($targetIds);
        $users = $uStmt->fetchAll();

        $totalDevices = 0;
        $validIds = [];
        foreach ($users as &$u) {
            $u['id'] = (int) $u['id'];
            $cnt = max((int) $u['device_count'], !empty($u['has_legacy_fcm']) ? 1 : 0);
            $u['fcm_ready'] = $cnt > 0;
            $u['fcm_devices'] = $cnt;
            $totalDevices += $cnt;
            $validIds[] = $u['id'];
            unset($u['device_count'], $u['has_legacy_fcm']);
        }

        return [
            'users'       => $users,
            'user_ids'    => $validIds,
            'fcm_devices' => $totalDevices,
        ];
    }

    public static function listGroups(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query(
            'SELECT ng.*, u.full_name AS creator_name
             FROM notification_groups ng
             LEFT JOIN users u ON u.id = ng.created_by
             ORDER BY ng.id DESC'
        )->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $ids = json_decode((string) ($r['member_user_ids_json'] ?? '[]'), true) ?: [];
            $r['member_user_ids'] = array_values(array_unique(array_map('intval', $ids)));
            $r['member_count'] = count($r['member_user_ids']);
            unset($r['member_user_ids_json']);
        }
        return $rows;
    }

    public static function saveGroup(array $input, int $actorId): array
    {
        $pdo = Database::pdo();
        $id = (int) ($input['id'] ?? 0);
        $name = Validator::cleanString((string) ($input['name'] ?? ''), 120);
        $desc = Validator::cleanString((string) ($input['description'] ?? ''), 255);
        $rawIds = is_array($input['member_user_ids'] ?? null) ? $input['member_user_ids'] : [];
        $memberIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn(int $v): bool => $v > 0)));

        if ($name === '') {
            Response::error('Custom list name is required.', 422);
        }
        if ($memberIds === []) {
            Response::error('Select at least one user for this custom list.', 422);
        }

        $json = json_encode($memberIds);
        if ($id > 0) {
            $pdo->prepare('UPDATE notification_groups SET name = ?, description = ?, member_user_ids_json = ? WHERE id = ?')
                ->execute([$name, $desc !== '' ? $desc : null, $json, $id]);
        } else {
            $pdo->prepare('INSERT INTO notification_groups (name, description, member_user_ids_json, created_by) VALUES (?, ?, ?, ?)')
                ->execute([$name, $desc !== '' ? $desc : null, $json, $actorId]);
            $id = (int) $pdo->lastInsertId();
        }
        Security::auditLog($actorId, 'notification_group.saved', 'notification_group', $id, ['members' => count($memberIds)]);

        $list = self::listGroups();
        foreach ($list as $g) {
            if ($g['id'] === $id) {
                return $g;
            }
        }
        return ['id' => $id, 'name' => $name, 'member_user_ids' => $memberIds, 'member_count' => count($memberIds)];
    }

    public static function deleteGroup(int $groupId, int $actorId): void
    {
        Database::pdo()->prepare('DELETE FROM notification_groups WHERE id = ?')->execute([$groupId]);
        Security::auditLog($actorId, 'notification_group.deleted', 'notification_group', $groupId);
    }

    public static function listForUser(array $user, int $limit = 50, int $offset = 0, ?string $search = null): array
    {
        $pdo = Database::pdo();
        $uid = (int) $user['id'];
        $role = (string) $user['role_slug'];
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        $whereExtra = '';
        $params = [$uid, $uid, $uid, $role];
        $cleanQ = trim((string) ($search ?? ''));
        if ($cleanQ !== '') {
            $like = '%' . $cleanQ . '%';
            $whereExtra = ' AND (n.title LIKE ? OR n.body LIKE ? OR n.event_type LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        array_push($params, $limit, $offset);

        $stmt = $pdo->prepare(
            'SELECT n.id, n.user_id, n.role_target, n.event_type, n.title, n.body,
                    n.entity_type, n.entity_id, n.deep_link, n.icon_url, n.image_url, n.push_sent, n.created_at,
                    CASE
                        WHEN n.user_id = ? THEN n.is_read
                        WHEN nr.id IS NOT NULL THEN 1
                        ELSE 0
                    END AS is_read
             FROM notifications n
             LEFT JOIN notification_reads nr ON nr.notification_id = n.id AND nr.user_id = ?
             WHERE (n.user_id = ? OR n.role_target = ?)' . $whereExtra . '
             ORDER BY n.created_at DESC, n.id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function recordDispatch(array $data): int
    {
        $pdo = Database::pdo();
        $ins = $pdo->prepare(
            'INSERT INTO notification_dispatches
             (sent_by, target_mode, target_summary, alert_style, title, body, deep_link, icon_url, image_url, recipient_count, queued_devices, fcm_sent_count)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            !empty($data['sent_by']) ? (int) $data['sent_by'] : null,
            mb_substr((string) ($data['target_mode'] ?? 'users'), 0, 40, 'UTF-8'),
            mb_substr((string) ($data['target_summary'] ?? ''), 0, 160, 'UTF-8'),
            mb_substr((string) ($data['alert_style'] ?? 'standard'), 0, 30, 'UTF-8'),
            mb_substr((string) ($data['title'] ?? ''), 0, 160, 'UTF-8'),
            mb_substr((string) ($data['body'] ?? ''), 0, 500, 'UTF-8'),
            !empty($data['deep_link']) ? (string) $data['deep_link'] : null,
            !empty($data['icon_url']) ? (string) $data['icon_url'] : null,
            !empty($data['image_url']) ? (string) $data['image_url'] : null,
            max(0, (int) ($data['recipient_count'] ?? 0)),
            max(0, (int) ($data['queued_devices'] ?? 0)),
            max(0, (int) ($data['fcm_sent_count'] ?? 0)),
        ]);
        return (int) $pdo->lastInsertId();
    }

    public static function listDispatches(?string $search = null, int $limit = 100): array
    {
        $pdo = Database::pdo();
        $limit = max(1, min(300, $limit));
        $where = ' WHERE 1=1';
        $params = [];
        $cleanQ = trim((string) ($search ?? ''));
        if ($cleanQ !== '') {
            $like = '%' . $cleanQ . '%';
            $where .= ' AND (nd.title LIKE ? OR nd.body LIKE ? OR nd.target_summary LIKE ? OR COALESCE(u.full_name, "") LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $params[] = $limit;
        $stmt = $pdo->prepare(
            'SELECT nd.*, u.full_name AS sender_name
             FROM notification_dispatches nd
             LEFT JOIN users u ON u.id = nd.sent_by'
            . $where . ' ORDER BY nd.id DESC LIMIT ?'
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['recipient_count'] = (int) $r['recipient_count'];
            $r['queued_devices'] = (int) $r['queued_devices'];
            $r['fcm_sent_count'] = (int) $r['fcm_sent_count'];
        }
        return $rows;
    }

    private static bool $shutdownRegistered = false;

    /**
     * Never blocks API transactions or causes client timeouts on slow FCM calls.
     * Flushes HTTP buffers first, then runs outbox only under a non-blocking lock.
     */
    private static function schedulePostResponseFlush(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;
        register_shutdown_function(static function (): void {
            @ignore_user_abort(true);
            @set_time_limit(20);
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @flush();
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                @litespeed_finish_request();
            }
            try {
                self::processOutbox(15);
            } catch (Throwable $e) {
                error_log('[PulseFlow] Shutdown outbox flush error: ' . $e->getMessage());
            }
        });
    }

    public static function flushIfPending(int $batchLimit = 15): void
    {
        try {
            $pdo = Database::pdo();
            $hasPending = $pdo->query(
                'SELECT 1 FROM notification_outbox
                 WHERE status = "pending" AND next_retry_at <= NOW() AND attempts < max_attempts
                 LIMIT 1'
            )->fetchColumn();
            if ($hasPending) {
                self::processOutbox($batchLimit);
            }
        } catch (Throwable $e) {
            error_log('[PulseFlow] Outbox flushIfPending error: ' . $e->getMessage());
        }
    }

    /**
     * Checks throttled (once per 10s) whether failed/retried push items are ready,
     * and schedules flush strictly post-response so GET endpoints return in <200ms.
     */
    public static function scheduleOutboxFlushIfPending(int $cooldownSec = 10): void
    {
        try {
            $tsFile = STORAGE_LOGS_DIR . '/.outbox_sched.ts';
            $last = is_file($tsFile) ? (int) @file_get_contents($tsFile) : 0;
            if ((time() - $last) < $cooldownSec) {
                return;
            }
            if (!is_dir(STORAGE_LOGS_DIR)) {
                @mkdir(STORAGE_LOGS_DIR, 0750, true);
            }
            @file_put_contents($tsFile, (string) time());
            $pdo = Database::pdo();
            $hasPending = $pdo->query(
                'SELECT 1 FROM notification_outbox
                 WHERE status = "pending" AND next_retry_at <= NOW() AND attempts < max_attempts
                 LIMIT 1'
            )->fetchColumn();
            if ($hasPending) {
                self::schedulePostResponseFlush();
            }
        } catch (Throwable $e) {
            error_log('[PulseFlow] Outbox scheduleOutboxFlushIfPending error: ' . $e->getMessage());
        }
    }

    public static function markReadById(array $user, int $notifId): void
    {
        if ($notifId <= 0) {
            return;
        }
        $pdo = Database::pdo();
        $uid = (int) $user['id'];
        $role = (string) $user['role_slug'];

        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ? AND is_read = 0')
            ->execute([$notifId, $uid]);

        $pdo->prepare(
            'INSERT IGNORE INTO notification_reads (notification_id, user_id)
             SELECT id, ? FROM notifications WHERE id = ? AND role_target = ?'
        )->execute([$uid, $notifId, $role]);
    }

    public static function markAllRead(array $user): void
    {
        $pdo = Database::pdo();
        $uid = (int) $user['id'];
        $role = (string) $user['role_slug'];

        // Mark direct user notifications read
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0')
            ->execute([$uid]);

        // Track role-wide broadcasts per-user without wiping unread state for other users
        $pdo->prepare(
            'INSERT IGNORE INTO notification_reads (notification_id, user_id)
             SELECT n.id, ? FROM notifications n WHERE n.role_target = ?'
        )->execute([$uid, $role]);
    }

    public static function processOutbox(int $batchLimit = 50): array
    {
        $stats = ['processed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0, 'skipped' => false];

        if (!is_dir(STORAGE_LOGS_DIR)) {
            @mkdir(STORAGE_LOGS_DIR, 0750, true);
        }
        $lockFp = @fopen(STORAGE_LOGS_DIR . '/.outbox_flush.lock', 'c');
        if ($lockFp !== false && !@flock($lockFp, LOCK_EX | LOCK_NB)) {
            @fclose($lockFp);
            $stats['skipped'] = true;
            return $stats;
        }

        try {
            $pdo = Database::pdo();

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
        } finally {
            if ($lockFp !== false) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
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
            "SELECT id AS device_id, user_id, fcm_token, COALESCE(platform, 'android') AS platform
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
                    'platform'  => (string) ($d['platform'] ?? 'android'),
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
                    'platform'  => 'android',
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
        ?int $entityId,
        ?string $iconUrl = null,
        ?string $imageUrl = null
    ): void {
        if ($tokens === []) {
            return;
        }

        $placeholders = [];
        $values = [];
        foreach ($tokens as $t) {
            $plat = (string) ($t['platform'] ?? 'android');
            $baseAppUrl = rtrim((string) env('APP_URL', 'https://we0.site'), '/');
            $webUrl = $baseAppUrl . '/manager/';
            if (is_string($deepLink) && (str_starts_with($deepLink, '/admin') || str_starts_with($deepLink, '/session.php') || str_starts_with($deepLink, '/manager'))) {
                $webUrl = $baseAppUrl . $deepLink;
            } elseif ($plat === 'web' && $entityType === 'application' && $entityId !== null && $eventType === 'application_chat') {
                $webUrl = $baseAppUrl . '/session.php?app_id=' . $entityId;
            }
            $style = self::resolveEventStyle($eventType);
            $rowData = array_filter([
                'notification_id' => (string) $notifId,
                'event_type'      => $eventType,
                'entity_type'     => $entityType,
                'entity_id'       => $entityId !== null ? (string) $entityId : null,
                'deep_link'       => $deepLink,
                'web_url'         => $webUrl,
                'icon_url'        => $iconUrl,
                'image_url'       => $imageUrl,
                'device_platform' => $plat,
                'channel_id'      => $style['channel_id'],
                'category'        => $style['category'],
                'badge_label'     => $style['badge_label'],
                'cta_label'       => $style['cta_label'],
                'accent_color'    => $style['accent_color'],
            ], static fn($v): bool => $v !== null && $v !== '');
            $rowDataJson = json_encode($rowData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, "pending", NOW())';
            array_push(
                $values,
                $notifId,
                $t['user_id'],
                $t['device_id'],
                $t['fcm_token'],
                mb_substr($title, 0, 160, 'UTF-8'),
                mb_substr($body, 0, 500, 'UTF-8'),
                $deepLink,
                $rowDataJson
            );
            if (count($placeholders) >= 100) {
                $sql = 'INSERT INTO notification_outbox
                        (notification_id, user_id, device_id, fcm_token, title, body, deep_link, data_json, status, next_retry_at)
                        VALUES ' . implode(', ', $placeholders);
                $pdo->prepare($sql)->execute($values);
                $placeholders = [];
                $values = [];
            }
        }
        if ($placeholders !== []) {
            $sql = 'INSERT INTO notification_outbox
                    (notification_id, user_id, device_id, fcm_token, title, body, deep_link, data_json, status, next_retry_at)
                    VALUES ' . implode(', ', $placeholders);
            $pdo->prepare($sql)->execute($values);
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
                        'project_id' => (string) $decoded['project_id'],
                        'client_email' => (string) $decoded['client_email'],
                        'private_key' => (string) $decoded['private_key'],
                    ];
                }
            }
        }

        $projectId = trim((string) env('FCM_PROJECT_ID', ''));
        $clientEmail = trim((string) env('FCM_CLIENT_EMAIL', ''));
        $privateKey = str_replace('\n', "\n", trim((string) env('FCM_PRIVATE_KEY', '')));

        if ($projectId !== '' && $clientEmail !== '' && $privateKey !== '') {
            return [
                'project_id' => $projectId,
                'client_email' => $clientEmail,
                'private_key' => $privateKey,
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
            'type' => 'service_account',
            'project_id' => (string) $decoded['project_id'],
            'private_key' => $privKey,
            'client_email' => (string) $decoded['client_email'],
            'token_uri' => (string) ($decoded['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if (@file_put_contents($target, $payload, LOCK_EX) === false) {
            Response::error('Failed to store service account file on server.', 500);
        }
        @chmod($target, 0600);
        @unlink(STORAGE_LOGS_DIR . '/.fcm_oauth_cache.json');

        return [
            'project_id' => (string) $decoded['project_id'],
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
            'iss' => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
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
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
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
            'expires_at' => time() + $expiresIn,
        ]), LOCK_EX);

        return $token;
    }

    /**
     * Resolve channel routing, badge text, accent color, and CTA button per event type.
     */
    public static function resolveEventStyle(string $eventType): array
    {
        return match ($eventType) {
            'commission_credited' => [
                'channel_id'   => 'pulseflow_rewards_v1',
                'category'     => 'money',
                'badge_label'  => 'MONEY CREDITED',
                'cta_label'    => 'Open Wallet',
                'accent_color' => '#10B981',
                'is_high_bell' => true,
            ],
            'withdrawal_paid', 'withdrawal_approved' => [
                'channel_id'   => 'pulseflow_rewards_v1',
                'category'     => 'money',
                'badge_label'  => 'PAYOUT SENT',
                'cta_label'    => 'Open Wallet',
                'accent_color' => '#10B981',
                'is_high_bell' => true,
            ],
            'application_approved' => [
                'channel_id'   => 'pulseflow_rewards_v1',
                'category'     => 'money',
                'badge_label'  => 'APPROVED',
                'cta_label'    => 'View Lead',
                'accent_color' => '#10B981',
                'is_high_bell' => true,
            ],
            'application_verified' => [
                'channel_id'   => 'pulseflow_rewards_v1',
                'category'     => 'money',
                'badge_label'  => 'VERIFIED',
                'cta_label'    => 'Rate Session',
                'accent_color' => '#2563EB',
                'is_high_bell' => true,
            ],
            'processing_started' => [
                'channel_id'   => 'pulseflow_live_session_v1',
                'category'     => 'live',
                'badge_label'  => 'LIVE DESK',
                'cta_label'    => 'Open Live Chat',
                'accent_color' => '#059669',
                'is_high_bell' => true,
            ],
            'otp_requested' => [
                'channel_id'   => 'pulseflow_live_session_v1',
                'category'     => 'live',
                'badge_label'  => 'OTP NEEDED',
                'cta_label'    => 'Enter OTP',
                'accent_color' => '#F59E0B',
                'is_high_bell' => true,
            ],
            'otp_wrong' => [
                'channel_id'   => 'pulseflow_live_session_v1',
                'category'     => 'live',
                'badge_label'  => 'RETRY OTP',
                'cta_label'    => 'Retry OTP',
                'accent_color' => '#D97706',
                'is_high_bell' => true,
            ],
            'documents_required' => [
                'channel_id'   => 'pulseflow_live_session_v1',
                'category'     => 'action',
                'badge_label'  => 'FIX DOCS',
                'cta_label'    => 'Re-Upload Docs',
                'accent_color' => '#E11D48',
                'is_high_bell' => true,
            ],
            'application_assigned', 'application_reverify' => [
                'channel_id'   => 'pulseflow_live_session_v1',
                'category'     => 'live',
                'badge_label'  => $eventType === 'application_reverify' ? 'RE-VERIFY' : 'MATCHED',
                'cta_label'    => 'View Queue',
                'accent_color' => '#0284C7',
                'is_high_bell' => true,
            ],
            'campaign_published', 'campaign_access_approved' => [
                'channel_id'   => 'pulseflow_live_session_v1',
                'category'     => 'campaign',
                'badge_label'  => $eventType === 'campaign_access_approved' ? 'UNLOCKED' : 'LIVE OFFER',
                'cta_label'    => 'Accept & Start',
                'accent_color' => '#6366F1',
                'is_high_bell' => true,
            ],
            'application_chat' => [
                'channel_id'   => 'pulseflow_high_priority',
                'category'     => 'chat',
                'badge_label'  => 'CHAT',
                'cta_label'    => 'Reply',
                'accent_color' => '#2563EB',
                'is_high_bell' => false,
            ],
            default => [
                'channel_id'   => 'pulseflow_high_priority',
                'category'     => 'update',
                'badge_label'  => 'UPDATE',
                'cta_label'    => 'Open',
                'accent_color' => '#475569',
                'is_high_bell' => false,
            ],
        };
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
        $style = self::resolveEventStyle($eventType);
        $isHighBell = $style['is_high_bell'];
        $bannerImg = trim((string) ($strData['image_url'] ?? ''));
        $iconImg = trim((string) ($strData['icon_url'] ?? ''));
        $pushImg = $bannerImg !== '' ? $bannerImg : ($iconImg !== '' ? $iconImg : null);
        $devicePlat = strtolower((string) ($strData['device_platform'] ?? 'android'));

        if ($devicePlat === 'web') {
            $webUrl = trim((string) ($strData['web_url'] ?? ''));
            if ($webUrl === '') {
                $webUrl = rtrim((string) env('APP_URL', 'https://we0.site'), '/') . '/manager/';
            }
            $payload = [
                'message' => [
                    'token' => $deviceToken,
                    'data'  => $strData,
                    'webpush' => [
                        'headers' => [
                            'Urgency' => 'high',
                            'TTL'     => '120',
                        ],
                        'fcm_options' => [
                            'link' => $webUrl,
                        ],
                    ],
                ],
            ];
        } elseif ($isHighBell) {
            // Data-only high-priority payload guarantees background/killed BroadcastReceiver wakeup for Uber-style overlay
            $payload = [
                'message' => [
                    'token' => $deviceToken,
                    'data' => $strData,
                    'android' => [
                        'priority' => 'HIGH',
                        'ttl' => '120s',
                    ],
                ],
            ];
        } else {
            $notifBlock = ['title' => $title, 'body' => $body];
            $androidNotif = [
                'channel_id' => $style['channel_id'],
                'color' => $style['accent_color'],
                'sound' => 'default',
                'notification_priority' => 'PRIORITY_HIGH',
            ];
            if ($pushImg !== null) {
                $notifBlock['image'] = $pushImg;
                $androidNotif['image'] = $pushImg;
            }
            $payload = [
                'message' => [
                    'token' => $deviceToken,
                    'notification' => $notifBlock,
                    'data' => $strData,
                    'android' => [
                        'priority' => 'HIGH',
                        'notification' => $androidNotif,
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
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => [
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
