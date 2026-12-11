<?php
declare(strict_types=1);

class ProcessingEngine
{
    public const STATUSES = [
        'Draft',
        'Submitted',
        'Queued',
        'Assigned',
        'Processing',
        'Verification Pending',
        'Verification Successful',
        'Verification Failed',
        'In Review',
        'Approved',
        'Rejected',
        'Completed',
    ];

    public static function listApplications(array $user, array $filters = []): array
    {
        $pdo = Database::pdo();
        QueueEngine::releaseExpiredLocks($pdo);

        $where = ' WHERE 1=1';
        $params = [];

        if ($user['role_slug'] === 'field_agent') {
            $where .= ' AND a.agent_id = ?';
            $params[] = (int) $user['id'];
        } elseif ($user['role_slug'] === 'backend_manager') {
            $where .= ' AND (
                a.assigned_manager_id = ?
                OR NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id)
                OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ?)
            )';
            $params[] = (int) $user['id'];
            $params[] = (int) $user['id'];
        }

        if (!empty($filters['status'])) {
            $where .= ' AND a.status = ?';
            $params[] = (string) $filters['status'];
        }
        if (!empty($filters['campaign_id'])) {
            $where .= ' AND a.campaign_id = ?';
            $params[] = (int) $filters['campaign_id'];
        }
        if (!empty($filters['mine']) && $user['role_slug'] === 'backend_manager') {
            $where .= ' AND a.assigned_manager_id = ?';
            $params[] = (int) $user['id'];
        }
        if (!empty($filters['search'])) {
            $like = '%' . trim((string) $filters['search']) . '%';
            $where .= ' AND (a.app_uid LIKE ? OR a.customer_name LIKE ? OR a.customer_mobile LIKE ? OR c.title LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        $sql = 'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.assigned_manager_id,
                       a.customer_name, a.customer_mobile, a.customer_email, a.form_data_json, a.status,
                       a.queue_number, a.priority, a.lock_version, a.assigned_at,
                       a.lock_expires_at, a.provider_ref, a.verification_status,
                       a.commission_snapshot, a.submitted_at, a.completed_at, a.approved_at, a.created_at,
                       c.title AS campaign_title, c.provider_otp_enabled, c.requires_admin_approval,
                       ag.full_name AS agent_name, ag.mobile AS agent_mobile,
                       mg.full_name AS manager_name,
                       (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id) AS doc_count
                FROM applications a
                INNER JOIN campaigns c ON c.id = a.campaign_id
                INNER JOIN users ag ON ag.id = a.agent_id
                LEFT JOIN users mg ON mg.id = a.assigned_manager_id'
            . $where . ' ORDER BY a.created_at DESC, a.id DESC LIMIT 200';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $docsByApp = [];
        if ($rows !== []) {
            $appIds = array_map(static fn($r): int => (int) $r['id'], $rows);
            $ph = implode(',', array_fill(0, count($appIds), '?'));
            $dStmt = $pdo->prepare(
                "SELECT id, application_id, field_key, original_name, mime_type, file_size, created_at
                 FROM application_documents WHERE application_id IN ({$ph}) ORDER BY id ASC"
            );
            $dStmt->execute($appIds);
            foreach ($dStmt->fetchAll() as $doc) {
                $doc['id'] = (int) $doc['id'];
                $aid = (int) $doc['application_id'];
                $doc['application_id'] = $aid;
                $doc['file_size'] = (int) $doc['file_size'];
                $docsByApp[$aid][] = $doc;
            }
        }

        foreach ($rows as &$r) {
            $aid = (int) $r['id'];
            $r['id'] = $aid;
            $r['campaign_id'] = (int) $r['campaign_id'];
            $r['agent_id'] = (int) $r['agent_id'];
            $r['assigned_manager_id'] = $r['assigned_manager_id'] !== null ? (int) $r['assigned_manager_id'] : null;
            $r['queue_number'] = $r['queue_number'] !== null ? (int) $r['queue_number'] : null;
            $r['priority'] = (int) ($r['priority'] ?? 1);
            $r['lock_version'] = (int) ($r['lock_version'] ?? 1);
            $r['doc_count'] = (int) ($r['doc_count'] ?? 0);
            $r['commission_snapshot'] = (float) ($r['commission_snapshot'] ?? 0);
            $r['provider_otp_enabled'] = !empty($r['provider_otp_enabled']);
            $r['requires_admin_approval'] = !empty($r['requires_admin_approval']);
            $r['form_data'] = json_decode((string) ($r['form_data_json'] ?? '{}'), true) ?: [];
            $r['documents'] = $docsByApp[$aid] ?? [];
            unset($r['form_data_json']);
        }
        return $rows;
    }

    public static function getApplicationDetail(int $appId, array $user, bool $markRead = false): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.*, c.title AS campaign_title, c.category AS campaign_category,
                    c.provider_otp_enabled, c.provider_code, c.requires_admin_approval, c.stages_json,
                    ag.full_name AS agent_name, ag.mobile AS agent_mobile,
                    mg.full_name AS manager_name,
                    CASE WHEN a.lock_expires_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, NOW(), a.lock_expires_at) ELSE NULL END AS lock_remaining_sec
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             INNER JOIN users ag ON ag.id = a.agent_id
             LEFT JOIN users mg ON mg.id = a.assigned_manager_id
             WHERE a.id = ?
             LIMIT 1'
        );
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }

        if ($user['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== (int) $user['id']) {
            Response::error('Access denied.', 403);
        }

        if ($markRead) {
            self::markChatNotesRead($pdo, $appId, $user);
        }

        $app['id'] = (int) $app['id'];
        $app['campaign_id'] = (int) $app['campaign_id'];
        $app['agent_id'] = (int) $app['agent_id'];
        $app['assigned_manager_id'] = $app['assigned_manager_id'] !== null ? (int) $app['assigned_manager_id'] : null;
        $app['priority'] = (int) ($app['priority'] ?? 1);
        $app['lock_version'] = (int) ($app['lock_version'] ?? 1);
        $app['lock_remaining_sec'] = $app['lock_remaining_sec'] !== null ? max(0, (int) $app['lock_remaining_sec']) : null;
        $app['commission_snapshot'] = (float) $app['commission_snapshot'];
        $app['provider_otp_enabled'] = (bool) $app['provider_otp_enabled'];
        $app['requires_admin_approval'] = (bool) $app['requires_admin_approval'];
        $app['form_data'] = json_decode((string) $app['form_data_json'], true) ?: [];
        $app['stages'] = json_decode((string) $app['stages_json'], true) ?: [];
        $app['fields'] = FormEngine::getCampaignFields((int) $app['campaign_id']);

        // Queue position if queued
        if ($app['status'] === 'Queued') {
            $qPos = $pdo->prepare(
                'SELECT COUNT(*) FROM applications
                 WHERE campaign_id = ? AND status = "Queued"
                   AND (priority > ? OR (priority = ? AND (queue_number < ? OR (queue_number = ? AND id <= ?))))'
            );
            $qPos->execute([
                (int) $app['campaign_id'],
                $app['priority'],
                $app['priority'],
                (int) $app['queue_number'],
                (int) $app['queue_number'],
                $appId,
            ]);
            $app['queue_position'] = (int) $qPos->fetchColumn();
        } else {
            $app['queue_position'] = null;
        }

        $dStmt = $pdo->prepare('SELECT id, field_key, original_name, mime_type, file_size, created_at FROM application_documents WHERE application_id = ? ORDER BY id ASC');
        $dStmt->execute([$appId]);
        $app['documents'] = $dStmt->fetchAll();

        $hStmt = $pdo->prepare(
            'SELECT h.*, u.full_name AS actor_name
             FROM application_status_history h
             LEFT JOIN users u ON u.id = h.changed_by
             WHERE h.application_id = ?
             ORDER BY h.created_at DESC, h.id DESC'
        );
        $hStmt->execute([$appId]);
        $app['history'] = $hStmt->fetchAll();

        $nSql = 'SELECT n.*, u.full_name AS author_name, r.slug AS author_role
                 FROM application_notes n
                 INNER JOIN users u ON u.id = n.user_id
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE n.application_id = ?';
        if ($user['role_slug'] === 'field_agent') {
            $nSql .= ' AND n.is_internal = 0';
        }
        $nSql .= ' ORDER BY n.created_at DESC, n.id DESC';
        $nStmt = $pdo->prepare($nSql);
        $nStmt->execute([$appId]);
        $notes = $nStmt->fetchAll();
        $syncParts = [];
        foreach ($notes as &$n) {
            $n['id'] = (int) $n['id'];
            $n['application_id'] = (int) $n['application_id'];
            $n['user_id'] = (int) $n['user_id'];
            $n['is_internal'] = (int) $n['is_internal'];
            $n['read_by'] = $n['read_by'] !== null ? (int) $n['read_by'] : null;
            $syncParts[] = $n['id'] . ':' . ($n['read_at'] ?? '');
        }
        unset($n);
        $app['notes'] = $notes;
        $app['chat_sync_token'] = sha1(implode('|', $syncParts));

        $pvStmt = $pdo->prepare('SELECT id, provider_code, provider_session_id, status, response_code, response_message, verified_at, expires_at, created_at FROM provider_verifications WHERE application_id = ? ORDER BY id DESC LIMIT 10');
        $pvStmt->execute([$appId]);
        $app['verifications'] = $pvStmt->fetchAll();

        return $app;
    }

    public static function markChatRead(int $appId, array $user): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id, agent_id FROM applications WHERE id = ? LIMIT 1');
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if ($user['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== (int) $user['id']) {
            Response::error('Access denied.', 403);
        }
        self::markChatNotesRead($pdo, $appId, $user);
        return self::getApplicationDetail($appId, $user, false);
    }

    private static function markChatNotesRead(PDO $pdo, int $appId, array $user): void
    {
        $roleFilter = $user['role_slug'] === 'field_agent'
            ? "r.slug <> 'field_agent'"
            : "r.slug = 'field_agent'";

        $sql = "UPDATE application_notes n
                INNER JOIN users u ON u.id = n.user_id
                INNER JOIN roles r ON r.id = u.role_id
                SET n.read_at = NOW(), n.read_by = ?
                WHERE n.application_id = ?
                  AND n.is_internal = 0
                  AND n.read_at IS NULL
                  AND {$roleFilter}";
        $pdo->prepare($sql)->execute([(int) $user['id'], $appId]);
    }

    public static function managerUpdateStatus(int $appId, array $manager, string $toStatus, string $note = '', ?int $expectedLockVersion = null): array
    {
        $allowedManagerTargets = ['Processing', 'Verification Pending', 'In Review', 'Completed', 'Rejected', 'Queued'];
        if (!in_array($toStatus, $allowedManagerTargets, true)) {
            Response::error('Invalid manager status transition.', 422);
        }

        return Database::transaction(function (PDO $pdo) use ($appId, $manager, $toStatus, $note, $expectedLockVersion): array {
            $stmt = $pdo->prepare(
                'SELECT a.*, c.lock_ttl_seconds
                 FROM applications a
                 INNER JOIN campaigns c ON c.id = a.campaign_id
                 WHERE a.id = ? LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }

            if ((int) $app['assigned_manager_id'] !== (int) $manager['id'] && $manager['role_slug'] !== 'super_admin') {
                Response::error('Application is not currently assigned to you.', 403);
            }
            if ($expectedLockVersion !== null && $expectedLockVersion > 0 && (int) ($app['lock_version'] ?? 1) !== $expectedLockVersion) {
                Response::error('Application was modified concurrently (lock version mismatch).', 409);
            }

            $fromStatus = (string) $app['status'];
            $ttl = max(60, (int) ($app['lock_ttl_seconds'] ?? 300));

            if ($toStatus === 'Queued') {
                // Release back to queue
                $pdo->prepare(
                    'UPDATE applications
                     SET status = "Queued", assigned_manager_id = NULL, assigned_at = NULL,
                         lock_expires_at = NULL, lock_version = lock_version + 1
                     WHERE id = ?'
                )->execute([$appId]);
            } else {
                $completedExpr = $toStatus === 'Completed' ? ', completed_at = NOW()' : '';
                $lockExpr = in_array($toStatus, ['Processing', 'Verification Pending'], true)
                    ? ", lock_expires_at = DATE_ADD(NOW(), INTERVAL {$ttl} SECOND)"
                    : ', lock_expires_at = NULL';
                $pdo->prepare("UPDATE applications SET status = ?, lock_version = lock_version + 1{$completedExpr}{$lockExpr} WHERE id = ?")
                    ->execute([$toStatus, $appId]);
            }

            // Refresh manager heartbeat on processing action
            if ($manager['role_slug'] === 'backend_manager') {
                $pdo->prepare('UPDATE users SET last_heartbeat_at = NOW() WHERE id = ?')->execute([(int) $manager['id']]);
            }

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, $fromStatus, $toStatus, (int) $manager['id'], $note !== '' ? $note : null]);

            if ($note !== '') {
                $pdo->prepare('INSERT INTO application_notes (application_id, user_id, is_internal, note) VALUES (?, ?, 1, ?)')
                    ->execute([$appId, (int) $manager['id'], $note]);
            }

            $deepLink = 'pulseflow://application/' . $appId;
            if ($toStatus === 'Processing') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'processing_started', 'Processing Started: ' . $app['app_uid'], 'Your application is now being processed.', 'application', $appId, $deepLink);
            } elseif ($toStatus === 'Rejected') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_rejected', 'Application Rejected: ' . $app['app_uid'], $note !== '' ? $note : 'Application was rejected during processing.', 'application', $appId, $deepLink);
            } elseif (in_array($toStatus, ['In Review', 'Completed'], true)) {
                NotificationEngine::notifyRole('super_admin', 'application_review', 'Ready for Approval: ' . $app['app_uid'], 'Marked ' . $toStatus . ' by ' . $manager['full_name'], 'application', $appId, $deepLink);
            }

            Security::auditLog((int) $manager['id'], 'application.status_' . strtolower(str_replace(' ', '_', $toStatus)), 'application', $appId);

            return self::getApplicationDetail($appId, $manager);
        });
    }

    public static function addNote(int $appId, array $user, string $note, bool $isInternal = true): array
    {
        $clean = Validator::cleanString($note, 2000);
        if ($clean === '') {
            Response::error('Note text cannot be empty.', 422);
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.app_uid, a.agent_id, a.assigned_manager_id, a.customer_name
             FROM applications a WHERE a.id = ? LIMIT 1'
        );
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if ($user['role_slug'] === 'field_agent') {
            if ((int) $app['agent_id'] !== (int) $user['id']) {
                Response::error('Access denied.', 403);
            }
            $isInternal = false;
        }

        $pdo->prepare('INSERT INTO application_notes (application_id, user_id, is_internal, note) VALUES (?, ?, ?, ?)')
            ->execute([$appId, (int) $user['id'], $isInternal ? 1 : 0, $clean]);

        if (!$isInternal) {
            $chatLink = 'pulseflow://application/' . $appId . '/chat';
            $preview = mb_substr($clean, 0, 140, 'UTF-8');
            if ($user['role_slug'] === 'field_agent') {
                if (!empty($app['assigned_manager_id'])) {
                    NotificationEngine::notifyUser(
                        (int) $app['assigned_manager_id'],
                        'application_chat',
                        'Agent Message: ' . $app['app_uid'],
                        $user['full_name'] . ': ' . $preview,
                        'application',
                        $appId,
                        $chatLink
                    );
                } else {
                    NotificationEngine::notifyRole(
                        'backend_manager',
                        'application_chat',
                        'Agent Message: ' . $app['app_uid'],
                        $user['full_name'] . ': ' . $preview,
                        'application',
                        $appId,
                        $chatLink
                    );
                }
            } else {
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'application_chat',
                    'Message on ' . $app['app_uid'],
                    $user['full_name'] . ': ' . $preview,
                    'application',
                    $appId,
                    $chatLink
                );
            }
        }

        return self::getApplicationDetail($appId, $user);
    }

    public static function adminDecision(int $appId, array $admin, string $decision, string $note = ''): array
    {
        if (!in_array($decision, ['Approved', 'Rejected', 'In Review'], true)) {
            Response::error('Invalid admin decision.', 422);
        }

        return Database::transaction(function (PDO $pdo) use ($appId, $admin, $decision, $note): array {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }

            $fromStatus = (string) $app['status'];
            $deepLink = 'pulseflow://application/' . $appId;
            if ($decision === 'Approved') {
                $pdo->prepare('UPDATE applications SET status = "Approved", approved_at = NOW(), lock_expires_at = NULL, lock_version = lock_version + 1 WHERE id = ?')
                    ->execute([$appId]);
                WalletEngine::creditCommissionForApplication($pdo, $app, (int) $admin['id']);
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'application_approved',
                    'Application Approved: ' . $app['app_uid'],
                    'Commission credited: ' . number_format((float) $app['commission_snapshot'], 2),
                    'application',
                    $appId,
                    $deepLink
                );
            } else {
                $pdo->prepare('UPDATE applications SET status = ?, lock_expires_at = NULL, lock_version = lock_version + 1 WHERE id = ?')
                    ->execute([$decision, $appId]);
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    $decision === 'Rejected' ? 'application_rejected' : 'application_in_review',
                    'Application ' . $decision . ': ' . $app['app_uid'],
                    $note !== '' ? $note : ('Status updated to ' . $decision . ' by Admin.'),
                    'application',
                    $appId,
                    $deepLink
                );
            }

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, $fromStatus, $decision, (int) $admin['id'], $note !== '' ? $note : null]);

            Security::auditLog((int) $admin['id'], 'application.admin_' . strtolower(str_replace(' ', '_', $decision)), 'application', $appId);

            return self::getApplicationDetail($appId, $admin);
        });
    }

    /**
     * Initiates verification strictly through the configured official provider API (or explicit local sandbox).
     */
    public static function initiateProviderVerification(int $appId, array $manager): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.*, c.provider_otp_enabled, c.provider_code
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             WHERE a.id = ? LIMIT 1'
        );
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if (empty($app['provider_otp_enabled'])) {
            Response::error('Provider OTP verification is not enabled for this campaign.', 422);
        }
        if ((int) $app['assigned_manager_id'] !== (int) $manager['id'] && $manager['role_slug'] !== 'super_admin') {
            Response::error('Only the assigned manager can initiate provider verification.', 403);
        }

        $providerCode = (string) ($app['provider_code'] ?: 'official_provider');
        $resp = self::callProviderApi('/verify/initiate', [
            'provider_code' => $providerCode,
            'application_uid' => $app['app_uid'],
            'customer_mobile' => $app['customer_mobile'],
            'customer_name' => $app['customer_name'],
        ]);

        if (empty($resp['session_id'])) {
            Response::error('Provider verification initiation failed: ' . ($resp['message'] ?? 'Unknown provider error'), 502);
        }

        $sessionId = (string) $resp['session_id'];

        return Database::transaction(function (PDO $pdo) use ($appId, $app, $manager, $providerCode, $sessionId, $resp): array {
            $pdo->prepare(
                'INSERT INTO provider_verifications
                 (application_id, provider_code, provider_session_id, status, response_code, response_message, initiated_by, expires_at)
                 VALUES (?, ?, ?, "pending", ?, ?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE))'
            )->execute([
                        $appId,
                        $providerCode,
                        $sessionId,
                        (string) ($resp['code'] ?? 'OTP_SENT'),
                        (string) ($resp['message'] ?? 'Verification challenge sent via official provider.'),
                        (int) $manager['id'],
                    ]);

            $fromStatus = (string) $app['status'];
            $pdo->prepare(
                'UPDATE applications
                 SET status = "Verification Pending", verification_status = "pending", provider_ref = ?,
                     lock_expires_at = DATE_ADD(NOW(), INTERVAL 300 SECOND), lock_version = lock_version + 1
                 WHERE id = ?'
            )->execute([$sessionId, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "Verification Pending", ?, ?)'
            )->execute([$appId, $fromStatus, (int) $manager['id'], 'Official provider verification initiated (' . $sessionId . ')']);

            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'verification_required',
                'Customer Verification Required: ' . $app['app_uid'],
                'Official provider verification OTP sent to customer.',
                'application',
                $appId,
                'pulseflow://application/' . $appId
            );

            $detail = self::getApplicationDetail($appId, $manager);
            if (!empty($resp['sandbox_otp']) && env('APP_ENV', 'production') === 'local' && envBool('PROVIDER_SANDBOX_MODE', false)) {
                $detail['sandbox_provider_otp'] = $resp['sandbox_otp'];
            }
            return $detail;
        });
    }

    /**
     * Submits OTP to the official provider API and transitions state strictly from the verified provider response.
     */
    public static function confirmProviderOtp(int $appId, array $actor, string $otp): array
    {
        $otp = trim($otp);
        if (!preg_match('/^\d{4,8}$/', $otp)) {
            Response::error('Valid numeric OTP (4-8 digits) is required.', 422);
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1');
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }

        if ($actor['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== (int) $actor['id']) {
            Response::error('Access denied.', 403);
        }
        if ($actor['role_slug'] === 'backend_manager' && (int) $app['assigned_manager_id'] !== (int) $actor['id']) {
            Response::error('Only the assigned manager or agent can submit verification.', 403);
        }

        $pvStmt = $pdo->prepare('SELECT * FROM provider_verifications WHERE application_id = ? ORDER BY id DESC LIMIT 1');
        $pvStmt->execute([$appId]);
        $pv = $pvStmt->fetch();
        if (!$pv) {
            Response::error('No active provider verification session found.', 404);
        }

        if ($pv['status'] === 'successful') {
            Response::error('Verification has already succeeded for this application.', 409);
        }
        if (!empty($pv['expires_at']) && strtotime((string) $pv['expires_at']) < time()) {
            $pdo->prepare('UPDATE provider_verifications SET status = "expired", response_code = "EXPIRED", response_message = "Provider session expired" WHERE id = ?')
                ->execute([(int) $pv['id']]);
            $pdo->prepare('UPDATE applications SET status = "Verification Failed", verification_status = "expired" WHERE id = ?')
                ->execute([$appId]);
            Response::error('Provider verification session expired. Please re-initiate verification.', 410);
        }

        $resp = self::callProviderApi('/verify/confirm', [
            'provider_code' => $pv['provider_code'],
            'session_id' => $pv['provider_session_id'],
            'otp' => $otp,
        ]);

        $providerStatus = (string) ($resp['status'] ?? 'failed');
        if (!in_array($providerStatus, ['successful', 'failed', 'expired'], true)) {
            $providerStatus = 'failed';
        }

        return Database::transaction(function (PDO $pdo) use ($appId, $app, $pv, $actor, $providerStatus, $resp): array {
            $pdo->prepare(
                'UPDATE provider_verifications
                 SET status = ?, response_code = ?, response_message = ?,
                     verified_at = CASE WHEN ? = "successful" THEN NOW() ELSE NULL END
                 WHERE id = ?'
            )->execute([
                        $providerStatus,
                        (string) ($resp['code'] ?? strtoupper($providerStatus)),
                        (string) ($resp['message'] ?? ''),
                        $providerStatus,
                        (int) $pv['id'],
                    ]);

            $fromStatus = (string) $app['status'];
            $toStatus = $providerStatus === 'successful' ? 'Verification Successful' : 'Verification Failed';

            $pdo->prepare('UPDATE applications SET status = ?, verification_status = ?, lock_version = lock_version + 1 WHERE id = ?')
                ->execute([$toStatus, $providerStatus, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                        $appId,
                        $fromStatus,
                        $toStatus,
                        (int) $actor['id'],
                        'Provider response [' . ($resp['code'] ?? $providerStatus) . ']: ' . ($resp['message'] ?? ''),
                    ]);

            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'verification_' . $providerStatus,
                'Verification ' . ucfirst($providerStatus) . ': ' . $app['app_uid'],
                (string) ($resp['message'] ?? ('Verification status: ' . $toStatus)),
                'application',
                $appId,
                'pulseflow://application/' . $appId
            );

            Security::auditLog((int) $actor['id'], 'provider.otp_' . $providerStatus, 'application', $appId);

            return self::getApplicationDetail($appId, $actor);
        });
    }

    private static function callProviderApi(string $endpoint, array $payload): array
    {
        $baseUrl = rtrim((string) env('PROVIDER_API_BASE_URL', ''), '/');
        $apiKey = (string) env('PROVIDER_API_KEY', '');

        if ($baseUrl !== '') {
            $ch = curl_init($baseUrl . $endpoint);
            if ($ch === false) {
                Response::error('Failed to initialize provider HTTP client.', 500);
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $apiKey,
                ],
                CURLOPT_POSTFIELDS => json_encode($payload),
            ]);
            $body = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($body === false || $httpCode >= 500) {
                Response::error('Provider verification service unreachable.', 502);
            }
            $decoded = json_decode((string) $body, true);
            if (!is_array($decoded)) {
                Response::error('Invalid response from official provider API.', 502);
            }
            return $decoded;
        }

        // Strict sandbox adapter ONLY when explicitly enabled in local environment
        if (env('APP_ENV', 'production') === 'local' && envBool('PROVIDER_SANDBOX_MODE', false)) {
            $pdo = Database::pdo();
            if ($endpoint === '/verify/initiate') {
                $sessionId = 'prv_sbx_' . bin2hex(random_bytes(6));
                $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $pdo->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute(['sandbox_otp_' . $sessionId, Security::hashToken($sessionId . ':' . $otp)]);
                return [
                    'session_id' => $sessionId,
                    'status' => 'pending',
                    'code' => 'SANDBOX_OTP_SENT',
                    'message' => 'Sandbox provider verification challenge created.',
                    'sandbox_otp' => $otp,
                ];
            }

            if ($endpoint === '/verify/confirm') {
                $sessionId = (string) ($payload['session_id'] ?? '');
                $otp = (string) ($payload['otp'] ?? '');
                $key = 'sandbox_otp_' . $sessionId;
                $sStmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
                $sStmt->execute([$key]);
                $expected = $sStmt->fetchColumn();
                if ($expected === false) {
                    return ['status' => 'expired', 'code' => 'SANDBOX_EXPIRED', 'message' => 'Verification session expired.'];
                }
                if (hash_equals((string) $expected, Security::hashToken($sessionId . ':' . $otp))) {
                    $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$key]);
                    return ['status' => 'successful', 'code' => 'SANDBOX_VERIFIED', 'message' => 'Sandbox provider confirmed OTP.'];
                }
                return ['status' => 'failed', 'code' => 'SANDBOX_INVALID_OTP', 'message' => 'Incorrect verification OTP.'];
            }
        }

        Response::error('Official provider API (PROVIDER_API_BASE_URL) is not configured.', 503);
    }
}
