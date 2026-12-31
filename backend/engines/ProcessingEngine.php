<?php
declare(strict_types=1);

class ProcessingEngine
{
    public const STATUSES = [
        'New',
        'Draft',
        'Submitted',
        'Queued',
        'Assigned',
        'Processing',
        'OTP Required',
        'Documents Required',
        'Processing Completed',
        'Pending Admin Review',
        'Approved',
        'Rejected',
        'On Hold',
        // Legacy compatibility statuses
        'Verification Pending',
        'Verification Successful',
        'Verification Failed',
        'In Review',
        'Completed',
    ];

    public const MANAGER_PERMS = [
        'can_view_leads',
        'can_view_customer',
        'can_view_docs',
        'can_chat',
        'can_request_otp',
        'can_mark_wrong_otp',
        'can_update_status',
        'can_complete',
        'can_push_admin_review',
        'can_direct_approve',
        'can_approve_with_credit',
        'can_reject',
        'can_hold',
    ];

    public static function getManagerCampaignPermissions(PDO $pdo, int $campaignId, array $user): array
    {
        if (($user['role_slug'] ?? '') === 'super_admin') {
            return array_fill_keys(self::MANAGER_PERMS, true);
        }
        if (($user['role_slug'] ?? '') !== 'backend_manager') {
            return array_fill_keys(self::MANAGER_PERMS, false);
        }

        $hasAnyStmt = $pdo->prepare('SELECT 1 FROM campaign_managers WHERE campaign_id = ? LIMIT 1');
        $hasAnyStmt->execute([$campaignId]);
        $hasExplicitManagers = $hasAnyStmt->fetchColumn() !== false;

        $cSetStmt = $pdo->prepare('SELECT settings_json FROM campaigns WHERE id = ? LIMIT 1');
        $cSetStmt->execute([$campaignId]);
        $cSettings = json_decode((string) ($cSetStmt->fetchColumn() ?: '{}'), true) ?: [];
        $isRestricted = !empty($cSettings['restrict_managers']);

        if (!$hasExplicitManagers && !$isRestricted) {
            // Campaign has no restricted manager assignments: default processing rights enabled,
            // direct approval/credit reserved until explicitly granted by Super Admin.
            $defaults = array_fill_keys(self::MANAGER_PERMS, true);
            $defaults['can_direct_approve'] = false;
            $defaults['can_approve_with_credit'] = false;
            return $defaults;
        }

        $stmt = $pdo->prepare('SELECT * FROM campaign_managers WHERE campaign_id = ? AND manager_id = ? LIMIT 1');
        $stmt->execute([$campaignId, (int) $user['id']]);
        $row = $stmt->fetch();
        if (!$row) {
            return array_fill_keys(self::MANAGER_PERMS, false);
        }

        $perms = [];
        foreach (self::MANAGER_PERMS as $key) {
            $perms[$key] = !empty($row[$key]);
        }
        return $perms;
    }

    public static function requireManagerPermission(PDO $pdo, int $campaignId, array $user, string $perm): array
    {
        $perms = self::getManagerCampaignPermissions($pdo, $campaignId, $user);
        if (empty($perms[$perm])) {
            Response::error("Permission denied: missing '{$perm}' on this campaign.", 403);
        }
        return $perms;
    }

    public static function addSystemChatNote(PDO $pdo, int $appId, int $actorId, string $message, string $type = 'system'): void
    {
        $msg = Validator::cleanString($message, 2000);
        if ($msg === '') {
            return;
        }
        $t = in_array($type, ['text', 'document', 'system', 'otp_event'], true) ? $type : 'system';
        $pdo->prepare(
            'INSERT INTO application_notes (application_id, user_id, is_internal, message_type, note)
             VALUES (?, ?, 0, ?, ?)'
        )->execute([$appId, $actorId, $t, $msg]);
    }

    public static function listApplications(array $user, array $filters = []): array
    {
        $pdo = Database::pdo();
        QueueEngine::runThrottledMaintenance($pdo);

        $where = ' WHERE 1=1';
        $params = [];

        if ($user['role_slug'] === 'field_agent') {
            $where .= ' AND a.agent_id = ?';
            $params[] = (int) $user['id'];
        } elseif ($user['role_slug'] === 'backend_manager') {
            $where .= ' AND (
                a.assigned_manager_id = ?
                OR (COALESCE(c.settings_json, "") NOT LIKE \'%"restrict_managers":true%\' AND NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id))
                OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ? AND cm.can_view_leads = 1)
            )';
            $params[] = (int) $user['id'];
            $params[] = (int) $user['id'];
        }

        if (!empty($filters['status'])) {
            $where .= ' AND a.status = ?';
            $params[] = (string) $filters['status'];
        }
        if (!empty($filters['dispute_status'])) {
            $where .= ' AND a.dispute_status = ?';
            $params[] = (string) $filters['dispute_status'];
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

        $limit = max(10, min(500, (int) ($filters['limit'] ?? 200)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $limit;

        $sql = 'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.assigned_manager_id,
                       a.customer_name, a.customer_mobile, a.customer_email, a.form_data_json, a.status,
                       a.session_action, a.session_action_at, a.queue_number, a.priority, a.lock_version, a.assigned_at,
                       a.lock_expires_at, a.provider_ref, a.verification_status,
                       a.commission_snapshot, a.submitted_at, a.completed_at, a.agent_completed_at, a.review_token,
                       a.dispute_status, a.dispute_reason, a.dispute_raised_by, a.dispute_raised_at,
                       a.approved_at, a.created_at,
                       c.title AS campaign_title, c.provider_otp_enabled, c.requires_admin_approval,
                       ag.full_name AS agent_name, ag.mobile AS agent_mobile,
                       mg.full_name AS manager_name,
                       du.full_name AS dispute_raised_by_name,
                       (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id) AS doc_count
                FROM applications a
                INNER JOIN campaigns c ON c.id = a.campaign_id
                INNER JOIN users ag ON ag.id = a.agent_id
                LEFT JOIN users mg ON mg.id = a.assigned_manager_id
                LEFT JOIN users du ON du.id = a.dispute_raised_by'
            . $where . ' ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?';

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($params, [$limit, $offset]));
        $rows = $stmt->fetchAll();

        $docsByApp = [];
        $permCache = [];
        $myReviewedAppIds = [];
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
            $rStmt = $pdo->prepare(
                "SELECT application_id FROM application_reviews WHERE reviewer_id = ? AND application_id IN ({$ph})"
            );
            $rStmt->execute(array_merge([(int) $user['id']], $appIds));
            foreach ($rStmt->fetchAll() as $rvRow) {
                $myReviewedAppIds[(int) $rvRow['application_id']] = true;
            }
        }

        foreach ($rows as &$r) {
            $aid = (int) $r['id'];
            $cid = (int) $r['campaign_id'];
            $r['id'] = $aid;
            $r['campaign_id'] = $cid;
            $r['agent_id'] = (int) $r['agent_id'];
            $r['assigned_manager_id'] = $r['assigned_manager_id'] !== null ? (int) $r['assigned_manager_id'] : null;
            $r['queue_number'] = $r['queue_number'] !== null ? (int) $r['queue_number'] : null;
            $r['priority'] = (int) ($r['priority'] ?? 1);
            $r['lock_version'] = (int) ($r['lock_version'] ?? 1);
            $r['doc_count'] = (int) ($r['doc_count'] ?? 0);
            $r['commission_snapshot'] = (float) ($r['commission_snapshot'] ?? 0);
            $r['provider_otp_enabled'] = !empty($r['provider_otp_enabled']);
            $r['requires_admin_approval'] = !empty($r['requires_admin_approval']);
            $r['review_url'] = !empty($r['review_token']) ? self::buildReviewUrl((string) $r['review_token']) : null;
            $r['has_my_review'] = !empty($myReviewedAppIds[$aid]);
            $r['is_session_completed'] = !empty($r['completed_at']) || !empty($r['agent_completed_at']);
            $r['can_agent_mark_complete'] = self::canAgentMarkCompleteRow($r);
            $r['form_data'] = json_decode((string) ($r['form_data_json'] ?? '{}'), true) ?: [];
            $r['documents'] = $docsByApp[$aid] ?? [];
            if ($user['role_slug'] === 'backend_manager') {
                if (!isset($permCache[$cid])) {
                    $permCache[$cid] = self::getManagerCampaignPermissions($pdo, $cid, $user);
                }
                $perms = $permCache[$cid];
                $r['manager_permissions'] = $perms;
                if (!$perms['can_view_customer']) {
                    $r['customer_name'] = 'Restricted';
                    $r['customer_mobile'] = '**********';
                    $r['customer_email'] = null;
                    $r['form_data'] = [];
                }
                if (!$perms['can_view_docs']) {
                    $r['documents'] = [];
                    $r['doc_count'] = 0;
                }
            }
            unset($r['form_data_json']);
        }
        return $rows;
    }

    public static function getApplicationDetail(int $appId, array $user, bool $markRead = false): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.*, c.title AS campaign_title, c.category AS campaign_category,
                    c.provider_otp_enabled, c.provider_code, c.requires_admin_approval, c.stages_json, c.settings_json AS campaign_settings_json,
                    ag.full_name AS agent_name, ag.mobile AS agent_mobile,
                    mg.full_name AS manager_name,
                    du.full_name AS dispute_raised_by_name,
                    CASE WHEN a.lock_expires_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, NOW(), a.lock_expires_at) ELSE NULL END AS lock_remaining_sec
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             INNER JOIN users ag ON ag.id = a.agent_id
             LEFT JOIN users mg ON mg.id = a.assigned_manager_id
             LEFT JOIN users du ON du.id = a.dispute_raised_by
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

        $perms = self::getManagerCampaignPermissions($pdo, (int) $app['campaign_id'], $user);
        if ($user['role_slug'] === 'backend_manager' && empty($perms['can_view_leads']) && (int) ($app['assigned_manager_id'] ?? 0) !== (int) $user['id']) {
            Response::error('Access denied: you do not have permission to view leads for this campaign.', 403);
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
        $campSettings = json_decode((string) ($app['campaign_settings_json'] ?? '{}'), true) ?: [];
        $app['completion_payout_mode'] = in_array(($campSettings['completion_payout_mode'] ?? ''), ['verify_only', 'verify_and_credit'], true)
            ? (string) $campSettings['completion_payout_mode']
            : 'verify_and_credit';
        $app['core_fields'] = is_array($campSettings['core_fields'] ?? null) ? $campSettings['core_fields'] : [];
        unset($app['campaign_settings_json']);
        $app['fields'] = FormEngine::getCampaignFields((int) $app['campaign_id']);
        $app['manager_permissions'] = $user['role_slug'] === 'field_agent' ? null : $perms;

        if ($user['role_slug'] === 'backend_manager' && empty($perms['can_view_customer'])) {
            $app['customer_name'] = 'Restricted';
            $app['customer_mobile'] = '**********';
            $app['customer_email'] = null;
            $app['form_data'] = [];
        }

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

        if ($user['role_slug'] === 'backend_manager' && empty($perms['can_view_docs'])) {
            $app['documents'] = [];
        } else {
            $dStmt = $pdo->prepare('SELECT id, field_key, original_name, mime_type, file_size, created_at FROM application_documents WHERE application_id = ? ORDER BY id ASC');
            $dStmt->execute([$appId]);
            $app['documents'] = $dStmt->fetchAll();
        }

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
            $n['message_type'] = (string) ($n['message_type'] ?? 'text');
            $n['document_id'] = $n['document_id'] !== null ? (int) $n['document_id'] : null;
            $n['read_by'] = $n['read_by'] !== null ? (int) $n['read_by'] : null;
            $syncParts[] = $n['id'] . ':' . ($n['read_at'] ?? '');
        }
        unset($n);
        $app['notes'] = $notes;

        $otpReqs = self::fetchOtpRequestsForApplication($pdo, $appId, $user, $perms);
        $app['otp_requests'] = $otpReqs;
        $otpSync = array_map(static fn(array $o): string => $o['id'] . ':' . $o['status'], $otpReqs);

        $revStmt = $pdo->prepare(
            'SELECT rv.*, u1.full_name AS reviewer_name, u2.full_name AS reviewee_name
             FROM application_reviews rv
             INNER JOIN users u1 ON u1.id = rv.reviewer_id
             LEFT JOIN users u2 ON u2.id = rv.reviewee_id
             WHERE rv.application_id = ?
             ORDER BY rv.id DESC'
        );
        $revStmt->execute([$appId]);
        $reviews = $revStmt->fetchAll();
        $myReview = null;
        foreach ($reviews as &$rv) {
            $rv['id'] = (int) $rv['id'];
            $rv['application_id'] = (int) $rv['application_id'];
            $rv['campaign_id'] = (int) $rv['campaign_id'];
            $rv['reviewer_id'] = (int) $rv['reviewer_id'];
            $rv['reviewee_id'] = $rv['reviewee_id'] !== null ? (int) $rv['reviewee_id'] : null;
            $rv['overall_rating'] = (int) $rv['overall_rating'];
            $rv['q_behavior'] = (int) $rv['q_behavior'];
            $rv['q_professionalism'] = (int) $rv['q_professionalism'];
            $rv['q_communication'] = (int) $rv['q_communication'];
            $rv['q_speed'] = (int) $rv['q_speed'];
            if ($rv['reviewer_id'] === (int) $user['id']) {
                $myReview = $rv;
            }
        }
        unset($rv);
        $app['reviews'] = $reviews;
        $app['my_review'] = $myReview;
        $app['has_my_review'] = $myReview !== null;
        $app['review_url'] = !empty($app['review_token']) ? self::buildReviewUrl((string) $app['review_token']) : null;
        $app['can_agent_mark_complete'] = self::canAgentMarkCompleteRow($app);
        $app['is_session_completed'] = !empty($app['completed_at']) || !empty($app['agent_completed_at']);
        $app['credited_commission'] = WalletEngine::getNetApplicationCommission($pdo, $appId);

        $app['chat_sync_token'] = sha1(
            implode('|', $syncParts)
            . '#' . $app['status']
            . '#' . (string) ($app['session_action'] ?? '')
            . '#' . (string) ($app['dispute_status'] ?? 'none')
            . '#' . (string) $app['credited_commission']
            . '#' . (string) ($app['completed_at'] ?? '')
            . '#' . (string) ($app['agent_completed_at'] ?? '')
            . '#' . count($reviews)
            . '#' . implode(',', $otpSync)
        );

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

    public static function startApplicationSession(int $appId, array $user): array
    {
        $role = (string) ($user['role_slug'] ?? '');
        if ($role !== 'backend_manager') {
            Response::error('Only Backend Managers can start a live chat application session.', 403);
        }

        Database::transaction(function (PDO $pdo) use ($appId, $user, $role): void {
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
            $fromStatus = (string) $app['status'];
            if ($fromStatus === 'Draft') {
                Response::error('Draft leads must be submitted to queue before starting a session.', 409);
            }
            if ($fromStatus === 'Approved') {
                Response::error('Approved leads cannot start a new session unless Admin opens Re-Verify.', 409);
            }
            if (!empty($app['completed_at']) || !empty($app['agent_completed_at'])) {
                Response::error('This session is already marked as completed. Ask Admin to Re-Verify if needed.', 409);
            }

            $cid = (int) $app['campaign_id'];
            self::requireManagerPermission($pdo, $cid, $user, 'can_view_leads');
            $curMgr = $app['assigned_manager_id'] !== null ? (int) $app['assigned_manager_id'] : null;
            if ($curMgr !== null && $curMgr !== (int) $user['id']) {
                $expired = !empty($app['lock_expires_at']) && strtotime((string) $app['lock_expires_at']) < time();
                if (!$expired && in_array($fromStatus, ['Assigned', 'Processing', 'OTP Required', 'Documents Required', 'Verification Pending'], true)) {
                    Response::error('Application is currently locked by another manager.', 409);
                }
            }

            $ttl = max(60, (int) ($app['lock_ttl_seconds'] ?? 300));
            $uid = (int) $user['id'];
            if (in_array($fromStatus, ['New', 'Submitted', 'Queued', 'Assigned', 'Re-Verify'], true)) {
                $assignMgrId = $app['assigned_manager_id'] !== null ? (int) $app['assigned_manager_id'] : $uid;
                $pdo->prepare(
                    "UPDATE applications
                     SET status = 'Processing',
                         assigned_manager_id = ?,
                         assigned_at = COALESCE(assigned_at, NOW()),
                         lock_expires_at = DATE_ADD(NOW(), INTERVAL {$ttl} SECOND),
                         lock_version = lock_version + 1
                     WHERE id = ?"
                )->execute([$assignMgrId, $appId]);

                $histMsg = $fromStatus === 'Re-Verify'
                    ? 'Re-Verify processing session started by manager'
                    : 'Application processing session started';
                $pdo->prepare(
                    'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                     VALUES (?, ?, "Processing", ?, ?)'
                )->execute([$appId, $fromStatus, $uid, $histMsg]);

                self::addSystemChatNote($pdo, $appId, $uid, ($fromStatus === 'Re-Verify' ? 'Re-verification session started by ' : 'Processing session started by ') . ($user['full_name'] ?? 'Manager') . '.');
                $mgrDisp = (string) ($user['full_name'] ?? 'Manager');
                $custDisp = (string) ($app['customer_name'] ?? 'Customer');
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'processing_started',
                    ($fromStatus === 'Re-Verify' ? '🟢 LIVE RE-VERIFY · ' : '🟢 LIVE NOW · ') . $mgrDisp . ' Started Session',
                    $custDisp . ' (' . $app['app_uid'] . ') desk is open — tap now to join live chat!',
                    'application',
                    $appId,
                    'pulseflow://application/' . $appId . '/chat'
                );
            } elseif (in_array($fromStatus, ['Processing', 'OTP Required', 'Documents Required', 'Verification Pending'], true)) {
                if ((int) ($app['assigned_manager_id'] ?? 0) === $uid) {
                    $pdo->prepare(
                        "UPDATE applications
                         SET lock_expires_at = DATE_ADD(NOW(), INTERVAL {$ttl} SECOND),
                             lock_version = lock_version + 1
                         WHERE id = ?"
                    )->execute([$appId]);
                }
            }

            if ($role === 'backend_manager') {
                $pdo->prepare('UPDATE users SET last_heartbeat_at = NOW() WHERE id = ?')->execute([$uid]);
            }
            Security::auditLog($uid, 'application.session_started', 'application', $appId, ['from_status' => $fromStatus]);
        });

        $detail = self::getApplicationDetail($appId, $user, true);
        $detail['session_started_at'] = gmdate('c');
        return $detail;
    }

    public static function managerUpdateStatus(int $appId, array $manager, string $toStatus, string $note = '', ?int $expectedLockVersion = null): array
    {
        $allowedManagerTargets = [
            'Processing',
            'OTP Required',
            'Documents Required',
            'Processing Completed',
            'Pending Admin Review',
            'On Hold',
            'Verification Pending',
            'In Review',
            'Completed',
            'Rejected',
            'Queued',
        ];
        if (!in_array($toStatus, $allowedManagerTargets, true)) {
            Response::error('Invalid manager status transition.', 422);
        }

        $res = Database::transaction(function (PDO $pdo) use ($appId, $manager, $toStatus, $note, $expectedLockVersion): array {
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
            $cid = (int) $app['campaign_id'];
            self::requireManagerPermission($pdo, $cid, $manager, 'can_update_status');
            if (in_array($toStatus, ['Processing Completed', 'Completed'], true)) {
                self::requireManagerPermission($pdo, $cid, $manager, 'can_complete');
            } elseif (in_array($toStatus, ['Pending Admin Review', 'In Review'], true)) {
                self::requireManagerPermission($pdo, $cid, $manager, 'can_push_admin_review');
            } elseif ($toStatus === 'Rejected') {
                self::requireManagerPermission($pdo, $cid, $manager, 'can_reject');
            } elseif ($toStatus === 'On Hold') {
                self::requireManagerPermission($pdo, $cid, $manager, 'can_hold');
            }

            if ($expectedLockVersion !== null && $expectedLockVersion > 0 && (int) ($app['lock_version'] ?? 1) !== $expectedLockVersion) {
                Response::error('Application was modified concurrently (lock version mismatch).', 409);
            }

            $fromStatus = (string) $app['status'];
            if (in_array($fromStatus, ['Approved', 'Rejected', 'Draft'], true) && $manager['role_slug'] !== 'super_admin') {
                Response::error("Lead is already finalized ({$fromStatus}) and cannot be transitioned.", 409);
            }
            if ($toStatus === 'Rejected' && trim($note) === '') {
                Response::error('A rejection reason is required.', 422);
            }
            $ttl = max(60, (int) ($app['lock_ttl_seconds'] ?? 300));
            $freedCapacity = false;

            if ($toStatus === 'Queued') {
                // Release back to queue
                $pdo->prepare(
                    'UPDATE applications
                     SET status = "Queued", assigned_manager_id = NULL, assigned_at = NULL,
                         lock_expires_at = NULL, lock_version = lock_version + 1
                     WHERE id = ?'
                )->execute([$appId]);
                $freedCapacity = true;
            } else {
                $isCompleted = in_array($toStatus, ['Processing Completed', 'Completed'], true);
                $isActiveLock = in_array($toStatus, ['Processing', 'OTP Required', 'Documents Required', 'Verification Pending'], true);
                $completedExpr = $isCompleted ? ', completed_at = COALESCE(completed_at, NOW())' : '';
                $actionExpr = in_array($toStatus, ['Documents Required', 'Processing Completed', 'Completed', 'Pending Admin Review', 'On Hold', 'Rejected'], true)
                    ? ', session_action = ?, session_action_by = ?, session_action_at = NOW()'
                    : '';
                $lockExpr = $isActiveLock
                    ? ", lock_expires_at = DATE_ADD(NOW(), INTERVAL {$ttl} SECOND)"
                    : ', lock_expires_at = NULL';
                $updateParams = [$toStatus];
                if ($actionExpr !== '') {
                    $actionSlug = strtolower(str_replace(' ', '_', $toStatus));
                    array_push($updateParams, $actionSlug, (int) $manager['id']);
                }
                $updateParams[] = $appId;
                $pdo->prepare("UPDATE applications SET status = ?, lock_version = lock_version + 1{$completedExpr}{$actionExpr}{$lockExpr} WHERE id = ?")
                    ->execute($updateParams);
                $freedCapacity = !$isActiveLock;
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
                $pdo->prepare('INSERT INTO application_notes (application_id, user_id, is_internal, message_type, note) VALUES (?, ?, 1, "text", ?)')
                    ->execute([$appId, (int) $manager['id'], $note]);
            }

            self::addSystemChatNote(
                $pdo,
                $appId,
                (int) $manager['id'],
                'Lead status updated to ' . $toStatus . ($note !== '' && $toStatus === 'Rejected' ? (': ' . $note) : '.')
            );

            $deepLink = 'pulseflow://application/' . $appId . '/chat';
            $mgrDisp = (string) ($manager['full_name'] ?? 'Manager');
            $custDisp = (string) ($app['customer_name'] ?? 'Customer');
            if ($toStatus === 'Processing') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'processing_started', '🟢 LIVE NOW · ' . $mgrDisp . ' Started Session', $custDisp . ' (' . $app['app_uid'] . ') desk is open — tap now to join live chat!', 'application', $appId, $deepLink);
            } elseif ($toStatus === 'Documents Required') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'documents_required', '📄 Quick Fix Needed · Re-upload Docs', ($note !== '' ? $note : 'Manager requested clearer files.') . ' Tap to upload for ' . $custDisp . '.', 'application', $appId, 'pulseflow://application/' . $appId . '/documents');
            } elseif ($toStatus === 'Rejected') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_rejected', '❌ Not Approved · ' . $custDisp, $note !== '' ? $note : 'Lead could not be approved during review.', 'application', $appId, $deepLink);
            } elseif ($toStatus === 'On Hold') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_on_hold', '⏸️ Placed On Hold · ' . $custDisp, $note !== '' ? $note : 'Lead placed on hold by manager. Tap for remarks.', 'application', $appId, $deepLink);
            } elseif (in_array($toStatus, ['Pending Admin Review', 'Processing Completed', 'In Review', 'Completed'], true)) {
                NotificationEngine::notifyRole('super_admin', 'application_review', '📋 Ready for Review: ' . $app['app_uid'], 'Marked ' . $toStatus . ' by ' . $mgrDisp, 'application', $appId, $deepLink);
            }

            Security::auditLog((int) $manager['id'], 'application.status_' . strtolower(str_replace(' ', '_', $toStatus)), 'application', $appId);

            return ['freed' => $freedCapacity, 'campaign_id' => $cid];
        });

        if (!empty($res['freed'])) {
            QueueEngine::autoAssignQueuedApplications((int) $res['campaign_id']);
        }

        return self::getApplicationDetail($appId, $manager);
    }

    public static function completeWithOutcome(int $appId, array $actor, string $outcome, string $note = '', ?int $expectedLockVersion = null): array
    {
        $outcome = strtolower(trim($outcome));
        if (!in_array($outcome, ['verified', 'credited'], true)) {
            Response::error('Completion outcome must be either verified or credited.', 422);
        }
        $cleanNote = Validator::cleanString($note, 500);

        $cid = Database::transaction(function (PDO $pdo) use ($appId, $actor, $outcome, $cleanNote, $expectedLockVersion): int {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ((int) ($app['assigned_manager_id'] ?? 0) !== (int) $actor['id'] && $actor['role_slug'] !== 'super_admin') {
                Response::error('Application is not currently assigned to you.', 403);
            }
            if ($expectedLockVersion !== null && $expectedLockVersion > 0 && (int) ($app['lock_version'] ?? 1) !== $expectedLockVersion) {
                Response::error('Application was modified concurrently (lock version mismatch).', 409);
            }

            $campId = (int) $app['campaign_id'];
            self::requireManagerPermission($pdo, $campId, $actor, $outcome === 'credited' ? 'can_approve_with_credit' : 'can_complete');

            $fromStatus = (string) $app['status'];
            if (in_array($fromStatus, ['Rejected', 'Draft'], true) && $actor['role_slug'] !== 'super_admin') {
                Response::error("Lead status ({$fromStatus}) cannot be completed.", 409);
            }

            $uid = (int) $actor['id'];
            $reviewToken = self::ensureReviewToken($pdo, $app);
            $reviewUrl = self::buildReviewUrl($reviewToken);
            $deepLink = 'pulseflow://application/' . $appId . '/review';

            if ($outcome === 'credited') {
                $targetStatus = 'Approved';
                $pdo->prepare(
                    'UPDATE applications
                     SET status = "Approved",
                         session_action = COALESCE(session_action, "approve_with_credit"),
                         session_action_by = COALESCE(session_action_by, ?),
                         session_action_at = COALESCE(session_action_at, NOW()),
                         verification_status = "successful",
                         completed_at = COALESCE(completed_at, NOW()),
                         approved_at = COALESCE(approved_at, NOW()),
                         lock_expires_at = NULL,
                         lock_version = lock_version + 1
                     WHERE id = ?'
                )->execute([$uid, $appId]);

                WalletEngine::creditCommissionForApplication($pdo, $app, $uid);

                $histNote = $cleanNote !== '' ? $cleanNote : 'Completed & Credited commission to agent wallet';
                $pdo->prepare('INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$appId, $fromStatus, $targetStatus, $uid, $histNote]);

                $amtText = number_format((float) $app['commission_snapshot'], 2);
                self::addSystemChatNote($pdo, $appId, $uid, "Application marked Completed & Credited! Commission ({$amtText}) added to wallet. Submit Review: {$reviewUrl}");
                $amtWhole = number_format((float) $app['commission_snapshot'], 0);
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'commission_credited',
                    '🎉 +INR ' . $amtWhole . ' Credited! Happy Earning!',
                    $app['customer_name'] . ' (' . $app['app_uid'] . ') approved & credited! Tap to rate your session.',
                    'application',
                    $appId,
                    $deepLink
                );
                Security::auditLog($uid, 'application.marked_credited', 'application', $appId, ['note' => $cleanNote]);
            } else {
                $targetStatus = 'Verification Successful';
                $pdo->prepare(
                    'UPDATE applications
                     SET status = "Verification Successful",
                         session_action = COALESCE(session_action, "verified"),
                         session_action_by = COALESCE(session_action_by, ?),
                         session_action_at = COALESCE(session_action_at, NOW()),
                         verification_status = "successful",
                         completed_at = COALESCE(completed_at, NOW()),
                         lock_expires_at = NULL,
                         lock_version = lock_version + 1
                     WHERE id = ?'
                )->execute([$uid, $appId]);

                $histNote = $cleanNote !== '' ? $cleanNote : 'Completed & Verified (commission credit pending)';
                $pdo->prepare('INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$appId, $fromStatus, $targetStatus, $uid, $histNote]);

                self::addSystemChatNote($pdo, $appId, $uid, "Application marked Completed & Verified. Submit Review: {$reviewUrl}");
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'application_verified',
                    '✅ Verified & Completed · ' . $app['customer_name'],
                    'Lead (' . $app['app_uid'] . ') passed verification! Tap to submit session review.',
                    'application',
                    $appId,
                    $deepLink
                );
                Security::auditLog($uid, 'application.marked_verified', 'application', $appId, ['note' => $cleanNote]);
            }

            if ($actor['role_slug'] === 'backend_manager') {
                $pdo->prepare('UPDATE users SET last_heartbeat_at = NOW() WHERE id = ?')->execute([$uid]);
            }

            return $campId;
        });

        QueueEngine::autoAssignQueuedApplications($cid);
        return self::getApplicationDetail($appId, $actor);
    }

    public static function managerFinalAction(int $appId, array $manager, string $action, string $note = '', ?int $expectedLockVersion = null): array
    {
        $actionMap = [
            'push_admin_review'   => ['status' => 'Pending Admin Review', 'perm' => 'can_push_admin_review',   'credit' => false],
            'direct_approve'      => ['status' => 'Approved',             'perm' => 'can_direct_approve',      'credit' => false],
            'approve_with_credit' => ['status' => 'Approved',             'perm' => 'can_approve_with_credit', 'credit' => true],
            'reject'              => ['status' => 'Rejected',             'perm' => 'can_reject',              'credit' => false],
            'hold'                => ['status' => 'On Hold',              'perm' => 'can_hold',                'credit' => false],
        ];
        if (!isset($actionMap[$action])) {
            Response::error('Invalid final manager action.', 422);
        }
        $cleanNote = Validator::cleanString($note, 500);
        if ($action === 'reject' && $cleanNote === '') {
            Response::error('A rejection reason is required.', 422);
        }

        $cfg = $actionMap[$action];
        $cid = Database::transaction(function (PDO $pdo) use ($appId, $manager, $action, $cfg, $cleanNote, $expectedLockVersion): int {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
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

            $campId = (int) $app['campaign_id'];
            self::requireManagerPermission($pdo, $campId, $manager, $cfg['perm']);

            $fromStatus = (string) $app['status'];
            if (in_array($fromStatus, ['Approved', 'Rejected', 'Draft'], true) && $manager['role_slug'] !== 'super_admin') {
                Response::error("Lead is already finalized ({$fromStatus}) and cannot accept final action '{$action}'.", 409);
            }
            $targetStatus = $cfg['status'];
            $approvedSql = $targetStatus === 'Approved' ? ', approved_at = COALESCE(approved_at, NOW())' : '';

            $pdo->prepare(
                "UPDATE applications
                 SET status = ?,
                     session_action = ?,
                     session_action_by = ?,
                     session_action_at = NOW(),
                     lock_expires_at = NULL,
                     lock_version = lock_version + 1{$approvedSql}
                 WHERE id = ?"
            )->execute([$targetStatus, $action, (int) $manager['id'], $appId]);

            if ($cfg['credit']) {
                WalletEngine::creditCommissionForApplication($pdo, $app, (int) $manager['id']);
            }

            $histNote = $cleanNote !== '' ? $cleanNote : ('Manager final action: ' . $action);
            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, $fromStatus, $targetStatus, (int) $manager['id'], $histNote]);

            $actionHuman = match ($action) {
                'push_admin_review'   => 'Pushed for Admin Review',
                'direct_approve'      => 'Direct Approved',
                'approve_with_credit' => 'Approved & Agent Balance Credited',
                'reject'              => 'Rejected' . ($cleanNote !== '' ? ': ' . $cleanNote : ''),
                'hold'                => 'Put On Hold' . ($cleanNote !== '' ? ': ' . $cleanNote : ''),
                default               => $targetStatus,
            };
            self::addSystemChatNote(
                $pdo,
                $appId,
                (int) $manager['id'],
                "Session action taken ({$actionHuman}). Agent can now tap Mark as Completed."
            );

            $deepLink = 'pulseflow://application/' . $appId . '/chat';
            if ($targetStatus === 'Pending Admin Review') {
                NotificationEngine::notifyRole('super_admin', 'application_review', 'Pending Admin Review: ' . $app['app_uid'], 'Pushed by ' . $manager['full_name'], 'application', $appId, $deepLink);
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_in_review', 'Pending Admin Review: ' . $app['app_uid'], 'Manager completed processing and pushed for Admin review.', 'application', $appId, $deepLink);
            } elseif ($targetStatus === 'Approved') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_approved', 'Lead Approved: ' . $app['app_uid'], $cfg['credit'] ? ('Approved & Commission credited: ' . number_format((float) $app['commission_snapshot'], 2)) : 'Approved directly by Manager.', 'application', $appId, $deepLink);
            } elseif ($targetStatus === 'Rejected') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_rejected', 'Lead Rejected: ' . $app['app_uid'], $cleanNote, 'application', $appId, $deepLink);
            } elseif ($targetStatus === 'On Hold') {
                NotificationEngine::notifyUser((int) $app['agent_id'], 'application_on_hold', 'Lead On Hold: ' . $app['app_uid'], $cleanNote !== '' ? $cleanNote : 'Placed on hold.', 'application', $appId, $deepLink);
            }

            Security::auditLog((int) $manager['id'], 'application.manager_' . $action, 'application', $appId, ['note' => $cleanNote]);

            return $campId;
        });

        QueueEngine::autoAssignQueuedApplications($cid);

        return self::getApplicationDetail($appId, $manager);
    }

    public static function uploadChatAttachment(int $appId, array $user, array $input = [], array $files = []): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.campaign_id, a.agent_id, a.assigned_manager_id, a.status, a.completed_at, a.agent_completed_at
             FROM applications a WHERE a.id = ? LIMIT 1'
        );
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if ($app['status'] === 'Draft') {
            Response::error('Attachments are available after sending the Draft lead to the queue.', 409);
        }
        if ($user['role_slug'] === 'super_admin') {
            Response::error('Only Backend Managers can send chat messages or attachments.', 403);
        }
        if (!empty($app['completed_at']) || !empty($app['agent_completed_at']) || in_array($app['status'], ['Approved', 'Rejected'], true)) {
            Response::error('This session is completed/finalized and chat is closed.', 409);
        }
        if ($user['role_slug'] === 'field_agent') {
            if ((int) $app['agent_id'] !== (int) $user['id']) {
                Response::error('Access denied.', 403);
            }
        } elseif ($user['role_slug'] === 'backend_manager') {
            if (!empty($app['assigned_manager_id']) && (int) $app['assigned_manager_id'] !== (int) $user['id']) {
                Response::error('Only the assigned manager can upload chat attachments.', 403);
            }
            if (empty($app['assigned_manager_id']) && $app['status'] === 'Queued') {
                Response::error('Claim the lead before sending chat attachments to the agent.', 409);
            }
            self::requireManagerPermission($pdo, (int) $app['campaign_id'], $user, 'can_chat');
        }

        $uploadedFile = $files['attachment'] ?? ($files['file'] ?? null);
        $uploadErr = is_array($uploadedFile) ? (int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $hasMultipart = is_array($uploadedFile) && $uploadErr !== UPLOAD_ERR_NO_FILE;
        $b64Data = trim((string) ($input['file_base64'] ?? ($input['attachment_base64'] ?? '')));
        $b64Name = trim((string) ($input['file_name'] ?? ($input['attachment_name'] ?? 'attachment.jpg')));

        if (!$hasMultipart && $b64Data === '') {
            Response::error('Attachment file is required.', 422);
        }

        try {
            $stored = $hasMultipart
                ? FileStorage::storeUploadedDocument($uploadedFile)
                : FileStorage::storeBase64Document($b64Data, $b64Name !== '' ? $b64Name : 'attachment.jpg');
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }

        $dIns = $pdo->prepare(
            'INSERT INTO application_documents (application_id, field_key, original_name, stored_path, mime_type, file_size, uploaded_by)
             VALUES (?, "chat_attachment", ?, ?, ?, ?, ?)'
        );
        $dIns->execute([
            $appId,
            $stored['original_name'],
            $stored['stored_path'],
            $stored['mime_type'],
            $stored['file_size'],
            (int) $user['id'],
        ]);
        $docId = (int) $pdo->lastInsertId();

        return [
            'id'            => $docId,
            'field_key'     => 'chat_attachment',
            'original_name' => $stored['original_name'],
            'mime_type'     => $stored['mime_type'],
            'file_size'     => (int) $stored['file_size'],
        ];
    }

    public static function addNote(int $appId, array $user, string $note, bool $isInternal = true, array $files = [], array $input = []): array
    {
        $clean = Validator::cleanString($note, 2000);
        $uploadedFile = $files['attachment'] ?? ($files['file'] ?? null);
        $uploadErr = is_array($uploadedFile) ? (int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $hasFile = is_array($uploadedFile) && $uploadErr !== UPLOAD_ERR_NO_FILE;
        $b64Data = trim((string) ($input['attachment_base64'] ?? ($input['file_base64'] ?? '')));
        $b64Name = trim((string) ($input['attachment_name'] ?? ($input['file_name'] ?? 'attachment.jpg')));
        $preDocId = !empty($input['document_id']) ? (int) $input['document_id'] : null;

        if ($clean === '' && !$hasFile && $b64Data === '' && !$preDocId) {
            Response::error('Message text or attachment file is required.', 422);
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.assigned_manager_id, a.customer_name, a.status, a.completed_at, a.agent_completed_at
             FROM applications a WHERE a.id = ? LIMIT 1'
        );
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if ($app['status'] === 'Draft') {
            Response::error('Chat and notes are available after sending the Draft lead to the queue.', 409);
        }
        if ($user['role_slug'] === 'field_agent') {
            if ((int) $app['agent_id'] !== (int) $user['id']) {
                Response::error('Access denied.', 403);
            }
            $isInternal = false;
        } elseif ($user['role_slug'] === 'backend_manager') {
            if (!empty($app['assigned_manager_id']) && (int) $app['assigned_manager_id'] !== (int) $user['id']) {
                Response::error('Only the assigned manager can post notes on an assigned lead.', 403);
            }
            if (empty($app['assigned_manager_id']) && $app['status'] === 'Queued' && !$isInternal) {
                Response::error('Claim the lead before sending chat messages to the agent.', 409);
            }
            self::requireManagerPermission($pdo, (int) $app['campaign_id'], $user, $isInternal ? 'can_view_leads' : 'can_chat');
        } elseif ($user['role_slug'] === 'super_admin' && !$isInternal) {
            Response::error('Only Backend Managers can send chat messages to agents.', 403);
        }
        if (!$isInternal && (!empty($app['completed_at']) || !empty($app['agent_completed_at']) || in_array($app['status'], ['Approved', 'Rejected'], true))) {
            Response::error('This session is completed/finalized and chat is closed.', 409);
        }

        $docId = null;
        $attName = null;
        $attMime = null;
        $msgType = 'text';
        if ($preDocId !== null && $preDocId > 0) {
            $dCheck = $pdo->prepare(
                'SELECT id, original_name, mime_type, uploaded_by FROM application_documents WHERE id = ? AND application_id = ? LIMIT 1'
            );
            $dCheck->execute([$preDocId, $appId]);
            $docRow = $dCheck->fetch();
            if (!$docRow) {
                Response::error('Uploaded attachment not found for this application.', 404);
            }
            if ($user['role_slug'] !== 'super_admin' && (int) $docRow['uploaded_by'] !== (int) $user['id']) {
                Response::error('Attachment ownership mismatch.', 403);
            }
            $docId = (int) $docRow['id'];
            $attName = (string) $docRow['original_name'];
            $attMime = (string) $docRow['mime_type'];
            $msgType = 'document';
            if ($clean === '') {
                $clean = 'Shared document: ' . $attName;
            }
        } elseif ($hasFile || $b64Data !== '') {
            try {
                $stored = $hasFile
                    ? FileStorage::storeUploadedDocument($uploadedFile)
                    : FileStorage::storeBase64Document($b64Data, $b64Name !== '' ? $b64Name : 'attachment.jpg');
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 422);
            }
            $dIns = $pdo->prepare(
                'INSERT INTO application_documents (application_id, field_key, original_name, stored_path, mime_type, file_size, uploaded_by)
                 VALUES (?, "chat_attachment", ?, ?, ?, ?, ?)'
            );
            $dIns->execute([
                $appId,
                $stored['original_name'],
                $stored['stored_path'],
                $stored['mime_type'],
                $stored['file_size'],
                (int) $user['id'],
            ]);
            $docId = (int) $pdo->lastInsertId();
            $attName = $stored['original_name'];
            $attMime = $stored['mime_type'];
            $msgType = 'document';
            if ($clean === '') {
                $clean = 'Shared document: ' . $attName;
            }
        }

        $pdo->prepare(
            'INSERT INTO application_notes
             (application_id, user_id, is_internal, message_type, note, document_id, attachment_name, attachment_mime)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$appId, (int) $user['id'], $isInternal ? 1 : 0, $msgType, $clean, $docId, $attName, $attMime]);

        // Initiating non-internal chat by manager guarantees the application moves to Processing (In Progress)
        if (
            !$isInternal
            && $user['role_slug'] === 'backend_manager'
            && in_array((string) $app['status'], ['New', 'Submitted', 'Queued', 'Assigned', 'Re-Verify'], true)
        ) {
            $fromStatus = (string) $app['status'];
            $ttl = max(60, (int) env('APPLICATION_LOCK_TTL_SECONDS', '300'));
            $mgrId = (int) $user['id'];
            $pdo->prepare(
                "UPDATE applications
                 SET status = 'Processing',
                     assigned_manager_id = COALESCE(assigned_manager_id, ?),
                     assigned_at = COALESCE(assigned_at, NOW()),
                     lock_expires_at = DATE_ADD(NOW(), INTERVAL {$ttl} SECOND),
                     lock_version = lock_version + 1
                 WHERE id = ? AND status IN ('New','Submitted','Queued','Assigned','Re-Verify')"
            )->execute([$mgrId, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "Processing", ?, ?)'
            )->execute([$appId, $fromStatus, $mgrId, 'Chat initiated by manager; application in progress']);
        }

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
                    CampaignEngine::notifyEligibleManagers(
                        $pdo,
                        (int) $app['campaign_id'],
                        'application_chat',
                        'Agent Message: ' . $app['app_uid'],
                        $user['full_name'] . ': ' . $preview,
                        'application',
                        $appId,
                        $chatLink,
                        'can_chat'
                    );
                    NotificationEngine::notifyRole(
                        'super_admin',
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

    // ------------------------------------------------------------------
    // Multi-OTP Request & Restricted Secure Interface (Prompt Section 4)
    // ------------------------------------------------------------------
    public static function fetchOtpRequestsForApplication(PDO $pdo, int $appId, array $user, ?array $perms = null): array
    {
        $pdo->prepare(
            'UPDATE application_otp_requests
             SET status = "expired"
             WHERE application_id = ? AND status = "pending" AND expires_at IS NOT NULL AND expires_at <= NOW()'
        )->execute([$appId]);

        $stmt = $pdo->prepare(
            'SELECT r.*, req.full_name AS requested_by_name, sub.full_name AS submitted_by_name, ver.full_name AS verified_by_name
             FROM application_otp_requests r
             LEFT JOIN users req ON req.id = r.requested_by
             LEFT JOIN users sub ON sub.id = r.submitted_by
             LEFT JOIN users ver ON ver.id = r.verified_by
             WHERE r.application_id = ?
             ORDER BY r.sequence_no DESC, r.id DESC'
        );
        $stmt->execute([$appId]);
        $rows = $stmt->fetchAll();

        $canReveal = false;
        if ($user['role_slug'] === 'super_admin') {
            $canReveal = true;
        } elseif ($user['role_slug'] === 'backend_manager') {
            $canReveal = !empty(($perms ?? [])['can_request_otp']);
        }

        $out = [];
        foreach ($rows as $r) {
            $otpVal = null;
            if ($canReveal && $r['status'] === 'submitted' && !empty($r['otp_ciphertext'])) {
                $otpVal = Security::decryptSecret((string) $r['otp_ciphertext']);
            }
            $out[] = [
                'id'                => (int) $r['id'],
                'request_uid'       => (string) $r['request_uid'],
                'application_id'    => (int) $r['application_id'],
                'sequence_no'       => (int) $r['sequence_no'],
                'purpose_label'     => (string) $r['purpose_label'],
                'status'            => (string) $r['status'],
                'otp_masked'        => $r['otp_masked'],
                'otp_value'         => $otpVal,
                'wrong_reason'      => $r['wrong_reason'],
                'requested_by_name' => $r['requested_by_name'],
                'submitted_by_name' => $r['submitted_by_name'],
                'verified_by_name'  => $r['verified_by_name'],
                'submitted_at'      => $r['submitted_at'],
                'verified_at'       => $r['verified_at'],
                'expires_at'        => $r['expires_at'],
                'created_at'        => $r['created_at'],
            ];
        }
        return $out;
    }

    public static function listOtpRequests(int $appId, array $user): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id, campaign_id, agent_id, assigned_manager_id FROM applications WHERE id = ? LIMIT 1');
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Application not found.', 404);
        }
        if ($user['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== (int) $user['id']) {
            Response::error('Access denied.', 403);
        }
        $perms = self::getManagerCampaignPermissions($pdo, (int) $app['campaign_id'], $user);
        if ($user['role_slug'] === 'backend_manager' && empty($perms['can_request_otp'])) {
            Response::error('Permission denied: missing can_request_otp for this campaign.', 403);
        }
        if ($user['role_slug'] !== 'field_agent') {
            Security::auditLog((int) $user['id'], 'otp.restricted_panel_viewed', 'application', $appId);
        }
        return self::fetchOtpRequestsForApplication($pdo, $appId, $user, $perms);
    }

    public static function requestCustomerOtp(int $appId, array $manager, string $purposeLabel = 'Customer OTP', int $ttlSeconds = 300): array
    {
        $purpose = Validator::cleanString($purposeLabel, 120) ?: 'Customer OTP';
        $ttl = max(60, min(900, $ttlSeconds));

        return Database::transaction(function (PDO $pdo) use ($appId, $manager, $purpose, $ttl): array {
            $stmt = $pdo->prepare(
                'SELECT a.*, c.title AS campaign_title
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
                Response::error('Only the assigned manager can request an OTP.', 403);
            }
            $perms = self::requireManagerPermission($pdo, (int) $app['campaign_id'], $manager, 'can_request_otp');

            $seqStmt = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM application_otp_requests WHERE application_id = ?');
            $seqStmt->execute([$appId]);
            $seq = (int) $seqStmt->fetchColumn();
            $reqUid = 'OTP-' . strtoupper(bin2hex(random_bytes(4)));

            $pdo->prepare(
                'INSERT INTO application_otp_requests
                 (request_uid, application_id, campaign_id, requested_by, sequence_no, purpose_label, status, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, "pending", DATE_ADD(NOW(), INTERVAL ? SECOND))'
            )->execute([$reqUid, $appId, (int) $app['campaign_id'], (int) $manager['id'], $seq, $purpose, $ttl]);
            $reqId = (int) $pdo->lastInsertId();

            $fromStatus = (string) $app['status'];
            $pdo->prepare(
                'UPDATE applications
                 SET status = "OTP Required", verification_status = "pending",
                     lock_expires_at = DATE_ADD(NOW(), INTERVAL 300 SECOND), lock_version = lock_version + 1
                 WHERE id = ?'
            )->execute([$appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "OTP Required", ?, ?)'
            )->execute([$appId, $fromStatus, (int) $manager['id'], "OTP Request #{$seq} ({$reqUid}): {$purpose}"]);

            $chatNote = $seq > 1
                ? "New OTP Request #{$seq} ({$purpose}) sent ({$reqUid})."
                : "OTP Request #{$seq} ({$purpose}) sent ({$reqUid}).";
            self::addSystemChatNote(
                $pdo,
                $appId,
                (int) $manager['id'],
                $chatNote,
                'otp_event'
            );

            $custName = !empty($perms['can_view_customer']) ? (string) $app['customer_name'] : 'Customer';
            $pushTitle = $seq > 1
                ? "🔐 Action Needed · New OTP #{$seq}: {$purpose}"
                : "🔐 Action Needed · {$purpose}";
            $pushBody = $seq > 1
                ? "Manager {$manager['full_name']} sent a NEW {$purpose} prompt for {$custName} ({$reqUid}). Tap to enter."
                : "Manager {$manager['full_name']} requested {$purpose} for {$custName} ({$reqUid}). Tap to submit.";
            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'otp_requested',
                $pushTitle,
                $pushBody,
                'application',
                $appId,
                'pulseflow://application/' . $appId . '/otp/' . $reqId
            );

            Security::auditLog((int) $manager['id'], 'otp.requested', 'application_otp_request', $reqId, [
                'application_id' => $appId,
                'request_uid'    => $reqUid,
                'sequence_no'    => $seq,
            ]);

            return self::getApplicationDetail($appId, $manager);
        });
    }

    public static function submitCustomerOtp(int $appId, array $agent, int $reqId, string $otp): array
    {
        $cleanOtp = trim($otp);
        if (!preg_match('/^[A-Za-z0-9]{4,10}$/', $cleanOtp)) {
            Response::error('Enter a valid 4-10 character OTP.', 422);
        }

        return Database::transaction(function (PDO $pdo) use ($appId, $agent, $reqId, $cleanOtp): array {
            $stmt = $pdo->prepare(
                'SELECT a.*, c.title AS campaign_title
                 FROM applications a
                 INNER JOIN campaigns c ON c.id = a.campaign_id
                 WHERE a.id = ? LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ($agent['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== (int) $agent['id']) {
                Response::error('Access denied.', 403);
            }

            $rStmt = $pdo->prepare(
                'SELECT *, CASE WHEN expires_at IS NOT NULL AND expires_at <= NOW() THEN 1 ELSE 0 END AS is_expired_now
                 FROM application_otp_requests WHERE id = ? AND application_id = ? LIMIT 1 FOR UPDATE'
            );
            $rStmt->execute([$reqId, $appId]);
            $req = $rStmt->fetch();
            if (!$req) {
                Response::error('OTP request not found.', 404);
            }
            if ($req['status'] !== 'pending') {
                Response::error('This OTP request is already ' . $req['status'] . '. Wait for a fresh request if needed.', 409);
            }
            if (!empty($req['is_expired_now'])) {
                $pdo->prepare('UPDATE application_otp_requests SET status = "expired" WHERE id = ?')->execute([$reqId]);
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                Response::error('OTP request expired. Ask manager to resend OTP request.', 410);
            }

            $cipher = Security::encryptSecret($cleanOtp);
            $masked = str_repeat('*', max(4, strlen($cleanOtp)));

            $pdo->prepare(
                'UPDATE application_otp_requests
                 SET status = "submitted", otp_ciphertext = ?, otp_masked = ?, submitted_by = ?, submitted_at = NOW()
                 WHERE id = ?'
            )->execute([$cipher, $masked, (int) $agent['id'], $reqId]);

            $fromStatus = (string) $app['status'];
            $nextStatus = $fromStatus === 'OTP Required' ? 'Processing' : $fromStatus;
            $pdo->prepare(
                'UPDATE applications SET status = ?, lock_version = lock_version + 1 WHERE id = ?'
            )->execute([$nextStatus, $appId]);

            if ($nextStatus !== $fromStatus) {
                $pdo->prepare(
                    'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([$appId, $fromStatus, $nextStatus, (int) $agent['id'], 'OTP submitted by agent (' . $req['request_uid'] . ')']);
            }

            // Prompt 4.6 & 4.12: Exact chat notification without exposing raw OTP in chat history
            $chatNotif = 'OTP received for ' . $app['campaign_title'] . ', Customer: ' . $app['customer_name'] . '.';
            self::addSystemChatNote($pdo, $appId, (int) $agent['id'], $chatNotif, 'otp_event');

            if (!empty($app['assigned_manager_id'])) {
                NotificationEngine::notifyUser(
                    (int) $app['assigned_manager_id'],
                    'otp_submitted',
                    'OTP Received: ' . $app['app_uid'],
                    $chatNotif . ' (' . $req['request_uid'] . ')',
                    'application',
                    $appId,
                    'pulseflow://queue/' . $appId
                );
            }

            Security::auditLog((int) $agent['id'], 'otp.submitted', 'application_otp_request', $reqId, [
                'application_id' => $appId,
                'request_uid'    => $req['request_uid'],
            ]);

            return self::getApplicationDetail($appId, $agent);
        });
    }

    public static function markOtpWrong(int $appId, array $manager, int $reqId, string $reason = '', bool $autoReissue = true): array
    {
        $cleanReason = Validator::cleanString($reason, 255) ?: 'OTP entered was incorrect or expired';

        return Database::transaction(function (PDO $pdo) use ($appId, $manager, $reqId, $cleanReason, $autoReissue): array {
            $stmt = $pdo->prepare(
                'SELECT a.*, c.title AS campaign_title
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
                Response::error('Only the assigned manager can mark OTP wrong.', 403);
            }
            self::requireManagerPermission($pdo, (int) $app['campaign_id'], $manager, 'can_mark_wrong_otp');

            $rStmt = $pdo->prepare('SELECT * FROM application_otp_requests WHERE id = ? AND application_id = ? LIMIT 1 FOR UPDATE');
            $rStmt->execute([$reqId, $appId]);
            $req = $rStmt->fetch();
            if (!$req) {
                Response::error('OTP request not found.', 404);
            }

            // Scrub stored ciphertext when invalidated
            $pdo->prepare(
                'UPDATE application_otp_requests SET status = "wrong_otp", wrong_reason = ?, otp_ciphertext = NULL WHERE id = ?'
            )->execute([$cleanReason, $reqId]);

            $newReqId = $reqId;
            $newReqUid = $req['request_uid'];
            if ($autoReissue) {
                $seqStmt = $pdo->prepare('SELECT COALESCE(MAX(sequence_no), 0) + 1 FROM application_otp_requests WHERE application_id = ?');
                $seqStmt->execute([$appId]);
                $seq = (int) $seqStmt->fetchColumn();
                $newReqUid = 'OTP-' . strtoupper(bin2hex(random_bytes(4)));
                $pdo->prepare(
                    'INSERT INTO application_otp_requests
                     (request_uid, application_id, campaign_id, requested_by, sequence_no, purpose_label, status, expires_at)
                     VALUES (?, ?, ?, ?, ?, ?, "pending", DATE_ADD(NOW(), INTERVAL 300 SECOND))'
                )->execute([$newReqUid, $appId, (int) $app['campaign_id'], (int) $manager['id'], $seq, $req['purpose_label']]);
                $newReqId = (int) $pdo->lastInsertId();
            }

            $fromStatus = (string) $app['status'];
            $pdo->prepare(
                'UPDATE applications SET status = "OTP Required", verification_status = "failed", lock_version = lock_version + 1 WHERE id = ?'
            )->execute([$appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "OTP Required", ?, ?)'
            )->execute([$appId, $fromStatus, (int) $manager['id'], "Wrong OTP flagged on {$req['request_uid']}: {$cleanReason}"]);

            $purpose = (string) ($req['purpose_label'] ?? 'Customer OTP');
            self::addSystemChatNote(
                $pdo,
                $appId,
                (int) $manager['id'],
                "Incorrect OTP reported for {$purpose} ({$req['request_uid']}): {$cleanReason}. Please re-enter the same {$purpose} ({$newReqUid}).",
                'otp_event'
            );

            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'otp_wrong',
                "⚠️ Re-enter {$purpose} · Code Didn't Match",
                "Previous {$purpose} ({$req['request_uid']}) was marked wrong ({$cleanReason}). Tap now to submit a fresh code for {$app['customer_name']}.",
                'application',
                $appId,
                'pulseflow://application/' . $appId . '/otp/' . $newReqId
            );

            Security::auditLog((int) $manager['id'], 'otp.marked_wrong', 'application_otp_request', $reqId, [
                'application_id' => $appId,
                'reason'         => $cleanReason,
                'reissued_id'    => $autoReissue ? $newReqId : null,
            ]);

            return self::getApplicationDetail($appId, $manager);
        });
    }

    public static function markOtpVerified(int $appId, array $manager, int $reqId): array
    {
        return Database::transaction(function (PDO $pdo) use ($appId, $manager, $reqId): array {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ((int) $app['assigned_manager_id'] !== (int) $manager['id'] && $manager['role_slug'] !== 'super_admin') {
                Response::error('Only the assigned manager can mark OTP verified.', 403);
            }
            self::requireManagerPermission($pdo, (int) $app['campaign_id'], $manager, 'can_request_otp');

            $rStmt = $pdo->prepare('SELECT * FROM application_otp_requests WHERE id = ? AND application_id = ? LIMIT 1 FOR UPDATE');
            $rStmt->execute([$reqId, $appId]);
            $req = $rStmt->fetch();
            if (!$req) {
                Response::error('OTP request not found.', 404);
            }

            // Scrub stored ciphertext after verification
            $pdo->prepare(
                'UPDATE application_otp_requests SET status = "verified", otp_ciphertext = NULL, verified_by = ?, verified_at = NOW() WHERE id = ?'
            )->execute([(int) $manager['id'], $reqId]);

            $fromStatus = (string) $app['status'];
            $nextStatus = $fromStatus === 'OTP Required' ? 'Processing' : $fromStatus;
            $pdo->prepare('UPDATE applications SET status = ?, verification_status = "successful", lock_version = lock_version + 1 WHERE id = ?')
                ->execute([$nextStatus, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, $fromStatus, $nextStatus, (int) $manager['id'], "OTP verified ({$req['request_uid']})"]);

            self::addSystemChatNote($pdo, $appId, (int) $manager['id'], "OTP verified successfully ({$req['request_uid']}).", 'otp_event');

            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'otp_verified',
                '✅ OTP Verified · ' . $app['customer_name'],
                "Code {$req['request_uid']} confirmed! Processing is moving forward.",
                'application',
                $appId,
                'pulseflow://application/' . $appId . '/chat'
            );

            Security::auditLog((int) $manager['id'], 'otp.verified', 'application_otp_request', $reqId, ['application_id' => $appId]);

            return self::getApplicationDetail($appId, $manager);
        });
    }

    public static function cancelOtpRequest(int $appId, array $manager, int $reqId): array
    {
        return Database::transaction(function (PDO $pdo) use ($appId, $manager, $reqId): array {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ((int) $app['assigned_manager_id'] !== (int) $manager['id'] && $manager['role_slug'] !== 'super_admin') {
                Response::error('Only the assigned manager can cancel an OTP request.', 403);
            }
            self::requireManagerPermission($pdo, (int) $app['campaign_id'], $manager, 'can_request_otp');

            $rStmt = $pdo->prepare('SELECT * FROM application_otp_requests WHERE id = ? AND application_id = ? LIMIT 1 FOR UPDATE');
            $rStmt->execute([$reqId, $appId]);
            $req = $rStmt->fetch();
            if (!$req) {
                Response::error('OTP request not found.', 404);
            }
            if ($req['status'] !== 'pending') {
                Response::error('Only pending OTP requests can be cancelled.', 409);
            }

            $pdo->prepare('UPDATE application_otp_requests SET status = "expired", otp_ciphertext = NULL WHERE id = ?')
                ->execute([$reqId]);

            $fromStatus = (string) $app['status'];
            $nextStatus = $fromStatus === 'OTP Required' ? 'Processing' : $fromStatus;
            $pdo->prepare('UPDATE applications SET status = ?, verification_status = "none", lock_version = lock_version + 1 WHERE id = ?')
                ->execute([$nextStatus, $appId]);

            self::addSystemChatNote($pdo, $appId, (int) $manager['id'], "OTP Request #{$req['sequence_no']} ({$req['request_uid']}) cancelled by Manager.", 'otp_event');
            Security::auditLog((int) $manager['id'], 'otp.cancelled', 'application_otp_request', $reqId, ['application_id' => $appId]);

            return self::getApplicationDetail($appId, $manager);
        });
    }

    public static function adminDecision(int $appId, array $admin, string $decision, string $note = '', bool $creditBalance = true, bool $reverseCredit = false): array
    {
        $allowed = ['Approved', 'Rejected', 'On Hold', 'Documents Required', 'In Review', 'Pending Admin Review'];
        if (!in_array($decision, $allowed, true)) {
            Response::error('Invalid admin decision.', 422);
        }
        $cleanNote = Validator::cleanString($note, 500);
        if ($decision === 'Rejected' && $cleanNote === '') {
            Response::error('A rejection reason is required.', 422);
        }

        $cid = Database::transaction(function (PDO $pdo) use ($appId, $admin, $decision, $cleanNote, $creditBalance, $reverseCredit): int {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }

            $fromStatus = (string) $app['status'];
            if ($fromStatus === 'Draft') {
                Response::error('Draft leads must be submitted to the queue before Admin decision.', 409);
            }

            $netCredited = WalletEngine::getNetApplicationCommission($pdo, $appId);
            if ($fromStatus === 'Approved' && $decision !== 'Approved' && $netCredited > 0 && !$reverseCredit) {
                Response::error(
                    'Commission (' . number_format($netCredited, 2) . ') has already been credited for this lead. Enable commission reversal/clawback before changing status from Approved.',
                    409,
                    ['requires_clawback' => true, 'credited_amount' => $netCredited]
                );
            }

            $deepLink = 'pulseflow://application/' . $appId . '/chat';
            if ($decision === 'Approved') {
                $pdo->prepare('UPDATE applications SET status = "Approved", approved_at = NOW(), lock_expires_at = NULL, lock_version = lock_version + 1 WHERE id = ?')
                    ->execute([$appId]);
                if ($creditBalance) {
                    WalletEngine::creditCommissionForApplication($pdo, $app, (int) $admin['id']);
                }
                self::addSystemChatNote(
                    $pdo,
                    $appId,
                    (int) $admin['id'],
                    $creditBalance
                        ? 'Admin approved lead and credited agent balance.'
                        : 'Admin approved lead (no wallet credit).'
                );
                $amtApprove = number_format((float) $app['commission_snapshot'], 0);
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'application_approved',
                    $creditBalance
                        ? ('🏆 Approved & +INR ' . $amtApprove . ' Credited!')
                        : ('🏆 Lead Approved · ' . $app['customer_name']),
                    $creditBalance
                        ? ($app['app_uid'] . ' approved by Admin! +INR ' . $amtApprove . ' added to your wallet.')
                        : ($app['app_uid'] . ' passed final Admin review.'),
                    'application',
                    $appId,
                    $deepLink
                );
                if (!empty($app['assigned_manager_id']) && (int) $app['assigned_manager_id'] !== (int) $admin['id']) {
                    NotificationEngine::notifyUser(
                        (int) $app['assigned_manager_id'],
                        'application_approved',
                        'Lead Approved by Admin: ' . $app['app_uid'],
                        $creditBalance ? 'Approved & agent wallet credited.' : 'Approved by Admin.',
                        'application',
                        $appId,
                        '/manager/'
                    );
                }
            } else {
                if ($netCredited > 0 && $reverseCredit) {
                    WalletEngine::reverseCommissionForApplication($pdo, $app, (int) $admin['id'], $cleanNote);
                }
                $pdo->prepare('UPDATE applications SET status = ?, lock_expires_at = NULL, lock_version = lock_version + 1 WHERE id = ?')
                    ->execute([$decision, $appId]);
                self::addSystemChatNote(
                    $pdo,
                    $appId,
                    (int) $admin['id'],
                    'Admin set status to ' . $decision . ($reverseCredit && $netCredited > 0 ? ' (Commission reversed)' : '') . ($cleanNote !== '' ? (': ' . $cleanNote) : '.')
                );
                $evType = match ($decision) {
                    'Rejected' => 'application_rejected',
                    'On Hold' => 'application_on_hold',
                    'Documents Required' => 'documents_required',
                    default => 'application_in_review',
                };
                $evTitle = match ($decision) {
                    'Documents Required' => '📄 Quick Fix Needed · Re-upload Docs',
                    'Rejected' => '❌ Not Approved · ' . $app['customer_name'],
                    'On Hold' => '⏸️ Placed On Hold · ' . $app['customer_name'],
                    default => '📋 Lead In Review · ' . $app['customer_name'],
                };
                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    $evType,
                    $evTitle,
                    $cleanNote !== '' ? $cleanNote : ('Status updated to ' . $decision . ' by Admin (' . $app['app_uid'] . ').'),
                    'application',
                    $appId,
                    $decision === 'Documents Required' ? ('pulseflow://application/' . $appId . '/documents') : $deepLink
                );
                if (!empty($app['assigned_manager_id']) && (int) $app['assigned_manager_id'] !== (int) $admin['id']) {
                    NotificationEngine::notifyUser(
                        (int) $app['assigned_manager_id'],
                        $evType,
                        'Admin Updated ' . $app['app_uid'] . ': ' . $decision,
                        $cleanNote !== '' ? $cleanNote : ('Lead status updated to ' . $decision . '.'),
                        'application',
                        $appId,
                        '/manager/'
                    );
                }
            }

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, $fromStatus, $decision, (int) $admin['id'], $cleanNote !== '' ? $cleanNote : null]);

            Security::auditLog(
                (int) $admin['id'],
                'application.admin_' . strtolower(str_replace(' ', '_', $decision)),
                'application',
                $appId,
                ['credit_balance' => $creditBalance, 'note' => $cleanNote]
            );

            return (int) $app['campaign_id'];
        });

        QueueEngine::autoAssignQueuedApplications($cid);

        return self::getApplicationDetail($appId, $admin);
    }

    /**
     * Re-upload required documents & corrected details when a lead is marked 'Documents Required',
     * moving it cleanly back to Processing (assigned manager) or Pending Admin Review for re-verification.
     */
    public static function resubmitDocuments(int $appId, array $agent, array $input, array $files = []): array
    {
        $cleanNote = Validator::cleanString((string) ($input['note'] ?? ''), 500);

        Database::transaction(function (PDO $pdo) use ($appId, $agent, $input, $files, $cleanNote): void {
            $stmt = $pdo->prepare(
                'SELECT a.*, c.title AS campaign_title, c.lock_ttl_seconds
                 FROM applications a
                 INNER JOIN campaigns c ON c.id = a.campaign_id
                 WHERE a.id = ? LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ($agent['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== (int) $agent['id']) {
                Response::error('Access denied.', 403);
            }
            $fromStatus = (string) $app['status'];
            if ($fromStatus !== 'Documents Required') {
                Response::error('Documents can only be re-submitted when application status is Documents Required.', 409);
            }

            $campaign = CampaignEngine::getCampaign((int) $app['campaign_id'], $agent);
            if (!$campaign) {
                Response::error('Campaign not found.', 404);
            }

            $customerName = isset($input['customer_name'])
                ? Validator::cleanString((string) $input['customer_name'], 120)
                : (string) $app['customer_name'];
            $customerMobile = isset($input['customer_mobile'])
                ? Validator::normalizeMobile((string) $input['customer_mobile'])
                : (string) $app['customer_mobile'];
            $rawEmail = array_key_exists('customer_email', $input)
                ? trim((string) ($input['customer_email'] ?? ''))
                : (string) ($app['customer_email'] ?? '');
            $customerEmail = $rawEmail === '' ? null : Validator::validateEmail($rawEmail);

            if ($customerName === '' || $customerMobile === null) {
                Response::error('Customer name and valid 10-15 digit customer mobile are required.', 422);
            }
            if ($rawEmail !== '' && $customerEmail === null) {
                Response::error('Customer email format is invalid.', 422);
            }

            $existingForm = json_decode((string) $app['form_data_json'], true) ?: [];
            $incomingForm = $input['form_data'] ?? $existingForm;
            if (is_string($incomingForm)) {
                $incomingForm = json_decode($incomingForm, true) ?: [];
            }
            $mergedForm = array_merge($existingForm, is_array($incomingForm) ? $incomingForm : []);

            $dStmt = $pdo->prepare('SELECT DISTINCT field_key FROM application_documents WHERE application_id = ?');
            $dStmt->execute([$appId]);
            $existingDocKeys = $dStmt->fetchAll(PDO::FETCH_COLUMN);

            try {
                $validated = FormEngine::validateSubmission($campaign, $mergedForm, $files, [], false, $existingDocKeys);
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 422);
            }

            $coreChanged = $customerName !== (string) $app['customer_name']
                || $customerMobile !== (string) $app['customer_mobile']
                || ($customerEmail ?? '') !== (string) ($app['customer_email'] ?? '');
            $formChanged = $validated['form_data'] != $existingForm;

            if ($validated['documents'] === [] && !$coreChanged && !$formChanged && $cleanNote === '') {
                Response::error('Upload at least one updated document or update details before submitting for re-verification.', 422);
            }

            if ($validated['documents'] !== []) {
                $delDoc = $pdo->prepare('DELETE FROM application_documents WHERE application_id = ? AND field_key = ?');
                $dIns = $pdo->prepare(
                    'INSERT INTO application_documents (application_id, field_key, original_name, stored_path, mime_type, file_size, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($validated['documents'] as $doc) {
                    $delDoc->execute([$appId, $doc['field_key']]);
                    $dIns->execute([
                        $appId,
                        $doc['field_key'],
                        $doc['original_name'],
                        $doc['stored_path'],
                        $doc['mime_type'],
                        $doc['file_size'],
                        (int) $agent['id'],
                    ]);
                }
            }

            $hasAssignedManager = !empty($app['assigned_manager_id']);
            $nextStatus = $hasAssignedManager ? 'Processing' : 'Pending Admin Review';
            $ttl = max(60, (int) ($app['lock_ttl_seconds'] ?? 300));
            $lockExpr = $hasAssignedManager
                ? ", lock_expires_at = DATE_ADD(NOW(), INTERVAL {$ttl} SECOND)"
                : ', lock_expires_at = NULL';

            $pdo->prepare(
                "UPDATE applications
                 SET customer_name = ?, customer_mobile = ?, customer_email = ?, form_data_json = ?,
                     status = ?, verification_status = 'pending', lock_version = lock_version + 1{$lockExpr}
                 WHERE id = ?"
            )->execute([
                $customerName,
                $customerMobile,
                $customerEmail,
                json_encode($validated['form_data'], JSON_UNESCAPED_UNICODE),
                $nextStatus,
                $appId,
            ]);

            $docLabels = array_map(static fn (array $d): string => (string) $d['field_key'], $validated['documents']);
            $historyNote = 'Agent re-submitted documents for re-verification'
                . ($docLabels !== [] ? ' (' . implode(', ', $docLabels) . ')' : '')
                . ($cleanNote !== '' ? ': ' . $cleanNote : '.');

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, $fromStatus, $nextStatus, (int) $agent['id'], $historyNote]);

            self::addSystemChatNote($pdo, $appId, (int) $agent['id'], $historyNote);

            $deepLink = 'pulseflow://application/' . $appId . '/chat';
            if ($hasAssignedManager) {
                NotificationEngine::notifyUser(
                    (int) $app['assigned_manager_id'],
                    'documents_resubmitted',
                    'Documents Re-Uploaded: ' . $app['app_uid'],
                    ($agent['full_name'] ?? 'Agent') . ' uploaded requested documents for re-verification.',
                    'application',
                    $appId,
                    $deepLink
                );
            }
            NotificationEngine::notifyRole(
                'super_admin',
                'documents_resubmitted',
                'Re-Verification Ready: ' . $app['app_uid'],
                ($agent['full_name'] ?? 'Agent') . ' re-submitted documents (' . $app['campaign_title'] . ').',
                'application',
                $appId,
                $deepLink
            );

            Security::auditLog((int) $agent['id'], 'application.documents_resubmitted', 'application', $appId, [
                'next_status' => $nextStatus,
                'docs'        => $docLabels,
            ]);
        });

        return self::getApplicationDetail($appId, $agent);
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

    public static function buildReviewUrl(string $token): string
    {
        $configured = rtrim((string) env('APP_URL', ''), '/');
        if ($configured === '') {
            $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
            if ($host !== '') {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
                $base = preg_replace('#/backend/api/v1$#', '', $scriptDir) ?: '';
                $configured = $scheme . '://' . $host . rtrim((string) $base, '/');
            } else {
                $configured = 'https://we0.site';
            }
        }
        return $configured . '/review.php?token=' . rawurlencode($token);
    }

    public static function ensureReviewToken(PDO $pdo, array $app): string
    {
        $existing = trim((string) ($app['review_token'] ?? ''));
        if ($existing !== '') {
            return $existing;
        }
        $token = bin2hex(random_bytes(16));
        $pdo->prepare('UPDATE applications SET review_token = ? WHERE id = ? AND review_token IS NULL')
            ->execute([$token, (int) $app['id']]);
        $check = $pdo->prepare('SELECT review_token FROM applications WHERE id = ? LIMIT 1');
        $check->execute([(int) $app['id']]);
        return (string) ($check->fetchColumn() ?: $token);
    }

    public static function canAgentMarkCompleteRow(array $app): bool
    {
        if (!empty($app['agent_completed_at'])) {
            return false;
        }
        if (!empty($app['session_action'])) {
            return true;
        }
        return in_array((string) ($app['status'] ?? ''), [
            'Pending Admin Review',
            'Processing Completed',
            'Verification Successful',
            'Approved',
            'Rejected',
            'On Hold',
            'Completed',
        ], true);
    }

    public static function agentMarkCompleted(int $appId, array $actor): array
    {
        $uid = (int) $actor['id'];
        Database::transaction(function (PDO $pdo) use ($appId, $actor, $uid): void {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ($actor['role_slug'] === 'field_agent' && (int) $app['agent_id'] !== $uid) {
                Response::error('Access denied.', 403);
            }
            if (!self::canAgentMarkCompleteRow($app) && empty($app['completed_at']) && empty($app['agent_completed_at'])) {
                Response::error('Session action must be chosen by manager/admin before marking completed.', 409);
            }

            $token = self::ensureReviewToken($pdo, $app);
            $reviewUrl = self::buildReviewUrl($token);
            $wasAlreadyDone = !empty($app['agent_completed_at']);

            if (!$wasAlreadyDone) {
                $pdo->prepare(
                    'UPDATE applications
                     SET agent_completed_at = NOW(),
                         completed_at = COALESCE(completed_at, NOW()),
                         lock_version = lock_version + 1
                     WHERE id = ?'
                )->execute([$appId]);

                $pdo->prepare(
                    'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([$appId, (string) $app['status'], (string) $app['status'], $uid, 'Agent marked session as completed']);

                self::addSystemChatNote(
                    $pdo,
                    $appId,
                    $uid,
                    "Session marked as completed. Submit your review here: {$reviewUrl}"
                );

                if (!empty($app['assigned_manager_id'])) {
                    NotificationEngine::notifyUser(
                        (int) $app['assigned_manager_id'],
                        'session_completed',
                        'Session Completed: ' . $app['app_uid'],
                        $actor['full_name'] . ' marked the session as completed.',
                        'application',
                        $appId,
                        '/session.php?app_id=' . $appId
                    );
                }

                Security::auditLog($uid, 'application.agent_completed', 'application', $appId);
            }
        });

        return self::getApplicationDetail($appId, $actor);
    }

    private static function validateRatingScore(mixed $val, string $label): int
    {
        $n = (int) $val;
        if ($n < 1 || $n > 5) {
            Response::error("{$label} rating must be between 1 and 5.", 422);
        }
        return $n;
    }

    public static function submitApplicationReview(int $appId, array $user, array $input): array
    {
        $overall = self::validateRatingScore($input['overall_rating'] ?? 0, 'Overall');
        $behavior = self::validateRatingScore($input['q_behavior'] ?? $overall, 'Behavior');
        $professionalism = self::validateRatingScore($input['q_professionalism'] ?? $overall, 'Professionalism');
        $communication = self::validateRatingScore($input['q_communication'] ?? $overall, 'Communication');
        $speed = self::validateRatingScore($input['q_speed'] ?? $overall, 'Response speed');
        $adminMsg = Validator::cleanString((string) ($input['admin_message'] ?? ''), 1500);
        $markCompleted = !empty($input['mark_completed']);

        $uid = (int) $user['id'];
        $roleSlug = (string) ($user['role_slug'] ?? 'field_agent');

        Database::transaction(function (PDO $pdo) use ($appId, $uid, $roleSlug, $overall, $behavior, $professionalism, $communication, $speed, $adminMsg, $markCompleted): void {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }

            $isAgent = (int) $app['agent_id'] === $uid;
            $isManager = (int) ($app['assigned_manager_id'] ?? 0) === $uid;
            if ($roleSlug === 'field_agent' && !$isAgent) {
                Response::error('Access denied.', 403);
            }
            if ($roleSlug === 'backend_manager' && !$isManager) {
                Response::error('Only the assigned manager can submit a review for this session.', 403);
            }

            $eligible = !empty($app['completed_at'])
                || !empty($app['agent_completed_at'])
                || !empty($app['session_action'])
                || in_array((string) $app['status'], [
                    'Pending Admin Review',
                    'Processing Completed',
                    'Verification Successful',
                    'Approved',
                    'Rejected',
                    'On Hold',
                    'Completed',
                ], true);
            if (!$eligible) {
                Response::error('Session must be marked as completed before submitting a review.', 409);
            }

            self::ensureReviewToken($pdo, $app);

            if ($markCompleted && empty($app['completed_at'])) {
                $pdo->prepare(
                    'UPDATE applications
                     SET completed_at = NOW(),
                         lock_expires_at = NULL,
                         lock_version = lock_version + 1
                     WHERE id = ?'
                )->execute([$appId]);
                $pdo->prepare(
                    'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([$appId, (string) $app['status'], (string) $app['status'], $uid, 'Session marked as completed with behavior rating']);
                Security::auditLog($uid, 'application.session_completed', 'application', $appId);
            }

            // Determine who is being reviewed:
            // Field Agent reviews the assigned Manager (handler), whereas Manager/Admin reviews the Field Agent.
            $revieweeId = $roleSlug === 'field_agent'
                ? ($app['assigned_manager_id'] !== null ? (int) $app['assigned_manager_id'] : null)
                : (int) $app['agent_id'];

            $pdo->prepare(
                'INSERT INTO application_reviews
                    (application_id, campaign_id, reviewer_id, reviewer_role, reviewee_id,
                     overall_rating, q_behavior, q_professionalism, q_communication, q_speed, admin_message)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    reviewee_id = VALUES(reviewee_id),
                    overall_rating = VALUES(overall_rating),
                    q_behavior = VALUES(q_behavior),
                    q_professionalism = VALUES(q_professionalism),
                    q_communication = VALUES(q_communication),
                    q_speed = VALUES(q_speed),
                    admin_message = VALUES(admin_message),
                    updated_at = NOW()'
            )->execute([
                $appId,
                (int) $app['campaign_id'],
                $uid,
                $roleSlug,
                $revieweeId,
                $overall,
                $behavior,
                $professionalism,
                $communication,
                $speed,
                $adminMsg !== '' ? $adminMsg : null,
            ]);

            self::addSystemChatNote(
                $pdo,
                $appId,
                $uid,
                "Review submitted ({$overall}/5 stars)."
            );

            NotificationEngine::notifyRole(
                'super_admin',
                'session_review_submitted',
                'New Session Review: ' . $app['app_uid'] . " ({$overall}/5)",
                $adminMsg !== '' ? $adminMsg : 'Rating and feedback survey submitted.',
                'application',
                $appId,
                '/admin/'
            );

            Security::auditLog($uid, 'application.review_submitted', 'application', $appId, [
                'overall_rating' => $overall,
                'reviewee_id'    => $revieweeId,
            ]);
        });

        return self::getApplicationDetail($appId, $user);
    }

    public static function getReviewFormByToken(string $token): array
    {
        $clean = trim($token);
        if (!preg_match('/^[a-f0-9]{16,64}$/i', $clean)) {
            Response::error('Invalid review link token.', 422);
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.assigned_manager_id,
                    a.customer_name, a.status, a.session_action, a.completed_at, a.agent_completed_at,
                    c.title AS campaign_title, c.category AS campaign_category,
                    ag.full_name AS agent_name, ag.agent_code,
                    mg.full_name AS manager_name
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             INNER JOIN users ag ON ag.id = a.agent_id
             LEFT JOIN users mg ON mg.id = a.assigned_manager_id
             WHERE a.review_token = ?
             LIMIT 1'
        );
        $stmt->execute([$clean]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Review link not found or expired.', 404);
        }

        $rvStmt = $pdo->prepare(
            'SELECT rv.*, u1.full_name AS reviewer_name, u2.full_name AS reviewee_name
             FROM application_reviews rv
             INNER JOIN users u1 ON u1.id = rv.reviewer_id
             LEFT JOIN users u2 ON u2.id = rv.reviewee_id
             WHERE rv.application_id = ?
             ORDER BY rv.id DESC'
        );
        $rvStmt->execute([(int) $app['id']]);
        $reviews = $rvStmt->fetchAll();

        return [
            'application' => [
                'id'                 => (int) $app['id'],
                'app_uid'            => $app['app_uid'],
                'campaign_title'     => $app['campaign_title'],
                'campaign_category'  => $app['campaign_category'],
                'customer_name'      => $app['customer_name'],
                'status'             => $app['status'],
                'agent_id'           => (int) $app['agent_id'],
                'agent_name'         => $app['agent_name'],
                'agent_code'         => $app['agent_code'],
                'assigned_manager_id'=> $app['assigned_manager_id'] !== null ? (int) $app['assigned_manager_id'] : null,
                'manager_name'       => $app['manager_name'],
            ],
            'reviews' => $reviews,
        ];
    }

    public static function submitReviewByToken(string $token, array $input, ?array $authUser = null): array
    {
        $info = self::getReviewFormByToken($token);
        $app = $info['application'];
        $appId = (int) $app['id'];

        $pdo = Database::pdo();
        // If authenticated as Admin/Manager/Agent, record as that logged-in user; otherwise bind to the application's Field Agent token owner
        if ($authUser !== null) {
            $actor = $authUser;
        } else {
            $uStmt = $pdo->prepare(
                'SELECT u.*, r.slug AS role_slug
                 FROM users u
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE u.id = ? LIMIT 1'
            );
            $uStmt->execute([(int) $app['agent_id']]);
            $actor = $uStmt->fetch();
            if (!$actor) {
                Response::error('Reviewer account not found.', 404);
            }
        }

        self::submitApplicationReview($appId, $actor, $input);
        return self::getReviewFormByToken($token);
    }

    public static function raiseDispute(int $appId, array $actor, string $reason): array
    {
        $cleanReason = Validator::cleanString($reason, 500);
        if ($cleanReason === '') {
            Response::error('Please provide a reason for raising this dispute.', 422);
        }
        $uid = (int) $actor['id'];

        Database::transaction(function (PDO $pdo) use ($appId, $actor, $uid, $cleanReason): void {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if ($actor['role_slug'] === 'backend_manager') {
                self::requireManagerPermission($pdo, (int) $app['campaign_id'], $actor, 'can_view_leads');
            }
            if ((string) $app['status'] !== 'Approved') {
                Response::error('Disputes can only be raised on Approved applications.', 409);
            }
            if ((string) ($app['dispute_status'] ?? 'none') === 'open') {
                Response::error('A dispute is already open on this application.', 409);
            }

            $pdo->prepare(
                'UPDATE applications
                 SET dispute_status = "open",
                     dispute_reason = ?,
                     dispute_raised_by = ?,
                     dispute_raised_at = NOW(),
                     lock_version = lock_version + 1
                 WHERE id = ?'
            )->execute([$cleanReason, $uid, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([$appId, (string) $app['status'], (string) $app['status'], $uid, 'Dispute Raised by ' . ($actor['full_name'] ?? 'Manager') . ': ' . $cleanReason]);

            $pdo->prepare(
                'INSERT INTO application_notes (application_id, user_id, is_internal, message_type, note)
                 VALUES (?, ?, 1, "text", ?)'
            )->execute([$appId, $uid, 'Dispute Raised: ' . $cleanReason]);

            NotificationEngine::notifyRole(
                'super_admin',
                'dispute_raised',
                'Dispute Raised: ' . $app['app_uid'],
                ($actor['full_name'] ?? 'Manager') . ' raised a dispute: ' . $cleanReason,
                'application',
                $appId,
                '/admin/'
            );

            Security::auditLog($uid, 'application.dispute_raised', 'application', $appId, ['reason' => $cleanReason]);
        });

        return self::getApplicationDetail($appId, $actor);
    }

    public static function adminReverify(
        int $appId,
        array $admin,
        string $note = '',
        string $assignMode = 'same',
        ?int $targetManagerId = null
    ): array {
        if (($admin['role_slug'] ?? '') !== 'super_admin') {
            Response::error('Only Super Admin can mark an application for Re-Verify.', 403);
        }
        $cleanNote = Validator::cleanString($note, 500);
        $mode = in_array($assignMode, ['same', 'specific', 'queue'], true) ? $assignMode : 'same';
        $uid = (int) $admin['id'];

        $campaignId = Database::transaction(function (PDO $pdo) use ($appId, $uid, $cleanNote, $mode, $targetManagerId): int {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            $fromStatus = (string) $app['status'];
            $cid = (int) $app['campaign_id'];

            $reversedAmt = WalletEngine::reverseCommissionForApplication(
                $pdo,
                $app,
                $uid,
                $cleanNote !== '' ? $cleanNote : 'Commission reversed during Re-Verify'
            );

            $nextMgrId = $app['assigned_manager_id'] !== null ? (int) $app['assigned_manager_id'] : null;
            $targetMgrName = null;

            if ($mode === 'specific') {
                $tid = (int) ($targetManagerId ?? 0);
                if ($tid <= 0) {
                    Response::error('Select a manager to assign Re-Verify.', 422);
                }
                $mStmt = $pdo->prepare(
                    'SELECT u.id, u.full_name, u.status, r.slug AS role_slug
                     FROM users u INNER JOIN roles r ON r.id = u.role_id
                     WHERE u.id = ? LIMIT 1'
                );
                $mStmt->execute([$tid]);
                $mRow = $mStmt->fetch();
                if (!$mRow || $mRow['status'] !== 'active' || $mRow['role_slug'] !== 'backend_manager') {
                    Response::error('Selected manager is not an active Backend Manager.', 422);
                }
                $eligible = CampaignEngine::getEligibleManagerIdsForCampaign($pdo, $cid, 'can_view_leads');
                if (!in_array($tid, $eligible, true)) {
                    Response::error('Selected manager does not have permission on this campaign.', 403);
                }
                $nextMgrId = $tid;
                $targetMgrName = (string) $mRow['full_name'];
            } elseif ($mode === 'queue') {
                $nextMgrId = null;
            } elseif ($nextMgrId !== null) {
                $mStmt = $pdo->prepare('SELECT full_name FROM users WHERE id = ? LIMIT 1');
                $mStmt->execute([$nextMgrId]);
                $targetMgrName = (string) ($mStmt->fetchColumn() ?: 'Manager');
            }

            $disputeReason = $cleanNote !== '' ? $cleanNote : (string) ($app['dispute_reason'] ?? '');

            $pdo->prepare(
                'UPDATE applications
                 SET status = "Re-Verify",
                     dispute_status = "reverify",
                     dispute_reason = ?,
                     assigned_manager_id = ?,
                     assigned_at = CASE WHEN ? IS NULL THEN NULL ELSE COALESCE(assigned_at, NOW()) END,
                     session_action = NULL,
                     session_action_by = NULL,
                     session_action_at = NULL,
                     completed_at = NULL,
                     agent_completed_at = NULL,
                     verification_status = "pending",
                     lock_expires_at = NULL,
                     lock_version = lock_version + 1
                 WHERE id = ?'
            )->execute([$disputeReason !== '' ? $disputeReason : null, $nextMgrId, $nextMgrId, $appId]);

            $assignDesc = $nextMgrId !== null
                ? ('Assigned to ' . ($targetMgrName ?: ('Manager #' . $nextMgrId)))
                : 'Sent to Re-Verify queue for next free manager';
            $histNote = ($cleanNote !== '' ? ('Admin opened Re-Verify: ' . $cleanNote) : 'Admin marked application for Re-Verify')
                . ' • ' . $assignDesc;
            if ($reversedAmt > 0) {
                $histNote .= ' • Commission (' . number_format($reversedAmt, 2) . ') reversed pending re-approval';
            }
            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "Re-Verify", ?, ?)'
            )->execute([$appId, $fromStatus, $uid, $histNote]);

            self::addSystemChatNote(
                $pdo,
                $appId,
                $uid,
                'Admin marked application for Re-Verify (' . $assignDesc . ').' . ($cleanNote !== '' ? (' Instruction: ' . $cleanNote) : '')
            );

            if ($nextMgrId !== null) {
                NotificationEngine::notifyUser(
                    $nextMgrId,
                    'application_reverify',
                    'Re-Verify Opened: ' . $app['app_uid'],
                    ($cleanNote !== '' ? $cleanNote : 'Admin enabled Re-Verify. Open lead and click Re-Verify & Start.'),
                    'application',
                    $appId,
                    '/manager/'
                );
            } else {
                CampaignEngine::notifyEligibleManagers(
                    $pdo,
                    $cid,
                    'application_reverify',
                    'Re-Verify Ready to Claim: ' . $app['app_uid'],
                    ($cleanNote !== '' ? $cleanNote : 'Admin reopened lead for Re-Verify. Claim from Live Queue.'),
                    'application',
                    $appId,
                    '/manager/'
                );
            }
            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'application_reverify',
                'Re-Verification Required: ' . $app['app_uid'],
                'Admin opened re-verification on this lead.',
                'application',
                $appId,
                'pulseflow://application/' . $appId
            );

            Security::auditLog($uid, 'application.reverify_opened', 'application', $appId, [
                'note'        => $cleanNote,
                'assign_mode' => $mode,
                'manager_id'  => $nextMgrId,
            ]);
            return $cid;
        });

        if ($mode === 'queue') {
            QueueEngine::autoAssignQueuedApplications($campaignId);
        }

        return self::getApplicationDetail($appId, $admin);
    }
}
