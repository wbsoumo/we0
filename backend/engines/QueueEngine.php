<?php
declare(strict_types=1);

class QueueEngine
{
    public static function runThrottledMaintenance(?PDO $pdo = null, int $cooldownSec = 12): void
    {
        $tsFile = STORAGE_LOGS_DIR . '/.queue_maint.ts';
        $lastRun = is_file($tsFile) ? (int) @file_get_contents($tsFile) : 0;
        if ((time() - $lastRun) < $cooldownSec) {
            return;
        }
        $pdo = $pdo ?? Database::pdo();
        $gotLock = false;
        try {
            $gotLock = (int) $pdo->query("SELECT COALESCE(GET_LOCK('pf_queue_maint', 0), 0)")->fetchColumn() === 1;
            if (!$gotLock) {
                return;
            }
            if (!is_dir(STORAGE_LOGS_DIR)) {
                @mkdir(STORAGE_LOGS_DIR, 0750, true);
            }
            @file_put_contents($tsFile, (string) time());
            self::releaseExpiredLocks($pdo);
            self::autoAssignQueuedApplications(null, false);
            NotificationEngine::scheduleOutboxFlushIfPending(10);
        } finally {
            if ($gotLock) {
                try {
                    $pdo->query("SELECT RELEASE_LOCK('pf_queue_maint')");
                } catch (Throwable) {
                }
            }
        }
    }

    public static function releaseExpiredLocks(?PDO $pdo = null): int
    {
        $pdo = $pdo ?? Database::pdo();
        $hbTtl = max(30, min(600, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90)));
        // Active processing/OTP leads tolerate browser background throttling much longer (5 min)
        // unless manager explicitly switched availability_status to "offline".
        $activeHbTtl = max($hbTtl * 3, 300);

        $stmt = $pdo->prepare(
            'SELECT a.id, a.app_uid, a.status, a.assigned_manager_id,
                    (a.lock_expires_at IS NOT NULL AND a.lock_expires_at < NOW()) AS ttl_expired,
                    (u.availability_status = "offline" OR (u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at < DATE_SUB(NOW(), INTERVAL ? SECOND))) AS manager_disconnected
             FROM applications a
             LEFT JOIN users u ON u.id = a.assigned_manager_id
             WHERE (a.status = "Assigned" AND a.lock_expires_at IS NOT NULL AND a.lock_expires_at < NOW())
                OR (
                    a.status = "Assigned"
                    AND a.assigned_manager_id IS NOT NULL
                    AND (u.availability_status IN ("offline", "take_break") OR (u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at < DATE_SUB(NOW(), INTERVAL ? SECOND)))
                )
                OR (
                    a.status IN ("Processing", "OTP Required", "Documents Required", "Verification Pending")
                    AND a.assigned_manager_id IS NOT NULL
                    AND (u.availability_status = "offline" OR (u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at < DATE_SUB(NOW(), INTERVAL ? SECOND)))
                )'
        );
        $stmt->execute([$hbTtl, $hbTtl, $activeHbTtl]);
        $expired = $stmt->fetchAll();
        if ($expired === []) {
            return 0;
        }

        $upd = $pdo->prepare(
            'UPDATE applications
             SET status = "Queued", assigned_manager_id = NULL, assigned_at = NULL, lock_expires_at = NULL,
                 lock_version = lock_version + 1
             WHERE id = ? AND status = ?'
        );
        $cancelOtp = $pdo->prepare(
            'UPDATE application_otp_requests
             SET status = "cancelled"
             WHERE application_id = ? AND status IN ("pending", "submitted")'
        );
        $hist = $pdo->prepare(
            'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
             VALUES (?, ?, "Queued", NULL, ?)'
        );

        $count = 0;
        foreach ($expired as $row) {
            $appId = (int) $row['id'];
            $fromStatus = (string) $row['status'];
            $prevMgrId = $row['assigned_manager_id'] !== null ? (int) $row['assigned_manager_id'] : null;
            $reason = !empty($row['manager_disconnected'])
                ? 'Assigned manager went offline or heartbeat expired; automatically returned to queue'
                : 'Processing lock TTL expired; automatically returned to queue';
            $upd->execute([$appId, $fromStatus]);
            if ($upd->rowCount() > 0) {
                $cancelOtp->execute([$appId]);
                $hist->execute([$appId, $fromStatus, $reason]);
                if ($prevMgrId) {
                    NotificationEngine::notifyUser(
                        $prevMgrId,
                        'queue_lock_released',
                        'Lock Released: ' . ($row['app_uid'] ?? ('#' . $appId)),
                        $reason,
                        'application',
                        $appId
                    );
                }
                Security::auditLog(null, 'queue.lock_released', 'application', $appId, [
                    'from_status' => $fromStatus,
                    'previous_manager_id' => $prevMgrId,
                    'reason' => $reason,
                ]);
                $count++;
            }
        }
        return $count;
    }

    public static function submitApplication(array $agent, int $campaignId, array $input, array $files = []): array
    {
        $campaign = CampaignEngine::getCampaign($campaignId, $agent);
        if (!$campaign) {
            Response::error('Campaign not found.', 404);
        }

        $saveAsDraft = !empty($input['save_as_draft']) && !in_array((string) $input['save_as_draft'], ['0', 'false'], true);

        if ($campaign['status'] === 'closed') {
            Response::error('This campaign is closed.', 422);
        }
        if ($agent['role_slug'] === 'field_agent' && !(($campaign['visibility'] ?? 'public') === 'public' && !empty($campaign['allow_direct_public']))) {
            $accStmt = Database::pdo()->prepare('SELECT status FROM campaign_agent_access WHERE campaign_id = ? AND agent_id = ? LIMIT 1');
            $accStmt->execute([$campaignId, (int) $agent['id']]);
            if ($accStmt->fetchColumn() !== 'approved') {
                Response::error('Admin approval is required before submitting leads to this campaign.', 403);
            }
        }

        $now = time();
        if (!$saveAsDraft) {
            if ($campaign['status'] !== 'published') {
                Response::error('Campaign is not live yet. Save customer details as Draft for later.', 422);
            }
            if (!empty($campaign['starts_at']) && strtotime((string) $campaign['starts_at']) > $now) {
                Response::error('Campaign has not started yet. Save as Draft until launch.', 422);
            }
            if (!empty($campaign['ends_at']) && strtotime((string) $campaign['ends_at']) < $now) {
                Response::error('Campaign has ended.', 422);
            }
        }

        $customerName = Validator::cleanString($input['customer_name'] ?? '', 120);
        $customerMobile = Validator::normalizeMobile((string) ($input['customer_mobile'] ?? ''));
        $rawEmail = trim((string) ($input['customer_email'] ?? ''));
        $customerEmail = Validator::validateEmail($rawEmail);

        if ($customerName === '' || $customerMobile === null) {
            Response::error('Customer name and valid 10-15 digit customer mobile are required.', 422);
        }

        $coreCfg = $campaign['settings']['core_fields'] ?? [];
        if (!empty($coreCfg['enforce_name_format']) && !preg_match('/^[A-Za-z][A-Za-z\s.\'-]{1,100}$/u', $customerName)) {
            Response::error('Customer name must contain alphabetic characters only.', 422);
        }
        if (!empty($coreCfg['require_email']) && !$saveAsDraft && $customerEmail === null) {
            Response::error('A valid Customer Email is required for this campaign.', 422);
        }
        if ($rawEmail !== '' && $customerEmail === null) {
            Response::error('Customer email format is invalid.', 422);
        }

        $formValues = $input['form_data'] ?? [];
        if (is_string($formValues)) {
            $formValues = json_decode($formValues, true) ?: [];
        }
        $base64Docs = $input['documents_base64'] ?? [];
        if (is_string($base64Docs)) {
            $base64Docs = json_decode($base64Docs, true) ?: [];
        }
        $stagedDocs = $input['staged_documents'] ?? [];
        if (is_string($stagedDocs)) {
            $stagedDocs = json_decode($stagedDocs, true) ?: [];
        }

        $validated = FormEngine::validateSubmission(
            $campaign,
            is_array($formValues) ? $formValues : [],
            $files,
            is_array($base64Docs) ? $base64Docs : [],
            $saveAsDraft,
            [],
            is_array($stagedDocs) ? $stagedDocs : [],
            (int) $agent['id']
        );
        $priority = max(1, min(10, (int) ($input['priority'] ?? $campaign['priority_weight'] ?? 1)));

        $created = Database::transaction(function (PDO $pdo) use (
            $agent, $campaign, $campaignId, $customerName, $customerMobile, $customerEmail, $validated, $priority, $saveAsDraft
        ): int {
            if (!$saveAsDraft) {
                // Enforce duplicate mobile restrictions atomically against live/completed applications
                $scope = $campaign['duplicate_mobile_scope'];
                if ($scope === 'campaign') {
                    $dup = $pdo->prepare('SELECT id FROM applications WHERE campaign_id = ? AND customer_mobile = ? AND status NOT IN ("Rejected", "Draft") LIMIT 1 FOR UPDATE');
                    $dup->execute([$campaignId, $customerMobile]);
                    if ($dup->fetchColumn() !== false) {
                        Response::error('Customer mobile number already submitted for this campaign.', 409);
                    }
                } elseif ($scope === 'global') {
                    $dup = $pdo->prepare('SELECT id FROM applications WHERE customer_mobile = ? AND status NOT IN ("Rejected", "Draft") LIMIT 1 FOR UPDATE');
                    $dup->execute([$customerMobile]);
                    if ($dup->fetchColumn() !== false) {
                        Response::error('Customer mobile number already exists in the platform.', 409);
                    }
                }
            }

            $queueNumber = null;
            if (!$saveAsDraft) {
                // Atomic single-row sequence on campaigns avoids locking the entire applications history table
                $pdo->prepare('UPDATE campaigns SET next_queue_seq = LAST_INSERT_ID(next_queue_seq + 1) WHERE id = ?')
                    ->execute([$campaignId]);
                $queueNumber = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
                if ($queueNumber <= 0) {
                    $qStmt = $pdo->prepare('SELECT COALESCE(MAX(queue_number), 0) + 1 FROM applications WHERE campaign_id = ? FOR UPDATE');
                    $qStmt->execute([$campaignId]);
                    $queueNumber = (int) $qStmt->fetchColumn();
                }
            }

            $status = $saveAsDraft ? 'Draft' : 'Queued';
            $appUid = 'APP' . strtoupper(bin2hex(random_bytes(5)));
            $ins = $pdo->prepare(
                'INSERT INTO applications
                 (app_uid, campaign_id, agent_id, customer_name, customer_mobile, customer_email,
                  form_data_json, status, queue_number, priority, lock_version, commission_snapshot, submitted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ' . ($saveAsDraft ? 'NULL' : 'NOW()') . ')'
            );
            $ins->execute([
                $appUid,
                $campaignId,
                (int) $agent['id'],
                $customerName,
                $customerMobile,
                $customerEmail,
                json_encode($validated['form_data'], JSON_UNESCAPED_UNICODE),
                $status,
                $queueNumber,
                $priority,
                $campaign['commission_amount'],
            ]);
            $appId = (int) $pdo->lastInsertId();

            if ($validated['documents'] !== []) {
                $dIns = $pdo->prepare(
                    'INSERT INTO application_documents (application_id, field_key, original_name, stored_path, mime_type, file_size, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($validated['documents'] as $doc) {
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

            $hist = $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $hist->execute([
                $appId,
                $saveAsDraft ? null : 'New',
                $status,
                (int) $agent['id'],
                $saveAsDraft ? 'Lead saved as pending draft for later launch' : ('Lead entered campaign queue at position #' . $queueNumber),
            ]);

            if (!$saveAsDraft) {
                ProcessingEngine::addSystemChatNote(
                    $pdo,
                    $appId,
                    (int) $agent['id'],
                    'Lead ' . $appUid . ' joined the live queue at #' . $queueNumber . '.',
                    'system'
                );
            }

            Security::auditLog((int) $agent['id'], $saveAsDraft ? 'application.draft_saved' : 'application.submitted', 'application', $appId, ['campaign_id' => $campaignId]);

            if (!$saveAsDraft) {
                CampaignEngine::notifyEligibleManagers(
                    $pdo,
                    $campaignId,
                    'application_submitted',
                    'New Application Queued: ' . $appUid,
                    $campaign['title'] . ' • ' . $customerName . ($priority > 1 ? (' (P' . $priority . ')') : ''),
                    'application',
                    $appId,
                    'pulseflow://queue/' . $appId
                );
            }

            return $appId;
        });

        if (!$saveAsDraft) {
            self::autoAssignQueuedApplications($campaignId);
        }
        FileStorage::releaseStagedTokens($validated['staged_tokens'] ?? []);

        return ProcessingEngine::getApplicationDetail($created, $agent);
    }

    public static function launchDraftApplication(int $appId, array $agent): array
    {
        $campaignId = Database::transaction(function (PDO $pdo) use ($appId, $agent): int {
            $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Draft application not found.', 404);
            }
            if ((int) $app['agent_id'] !== (int) $agent['id'] && $agent['role_slug'] !== 'super_admin') {
                Response::error('Access denied.', 403);
            }
            if (!in_array($app['status'], ['Draft', 'New'], true)) {
                Response::error('Only pending Draft/New leads can be sent to the queue.', 409);
            }

            $campaignId = (int) $app['campaign_id'];
            $campaign = CampaignEngine::getCampaign($campaignId, $agent);
            if (!$campaign || $campaign['status'] !== 'published') {
                Response::error('Campaign is not live yet. Wait until Admin publishes the campaign.', 422);
            }
            $now = time();
            if (!empty($campaign['starts_at']) && strtotime((string) $campaign['starts_at']) > $now) {
                Response::error('Campaign has not started yet.', 422);
            }
            if (!empty($campaign['ends_at']) && strtotime((string) $campaign['ends_at']) < $now) {
                Response::error('Campaign has ended.', 422);
            }
            if ($agent['role_slug'] === 'field_agent' && !(($campaign['visibility'] ?? 'public') === 'public' && !empty($campaign['allow_direct_public']))) {
                $accStmt = $pdo->prepare('SELECT status FROM campaign_agent_access WHERE campaign_id = ? AND agent_id = ? LIMIT 1');
                $accStmt->execute([$campaignId, (int) $agent['id']]);
                if ($accStmt->fetchColumn() !== 'approved') {
                    Response::error('Admin approval is required before launching leads for this campaign.', 403);
                }
            }

            // Re-validate stored draft fields and existing uploaded document keys strictly
            $formValues = json_decode((string) $app['form_data_json'], true) ?: [];
            $dStmt = $pdo->prepare('SELECT field_key FROM application_documents WHERE application_id = ?');
            $dStmt->execute([$appId]);
            $existingDocKeys = $dStmt->fetchAll(PDO::FETCH_COLUMN);
            FormEngine::validateSubmission($campaign, $formValues, [], [], false, $existingDocKeys);

            $scope = $campaign['duplicate_mobile_scope'];
            if ($scope === 'campaign') {
                $dup = $pdo->prepare('SELECT id FROM applications WHERE campaign_id = ? AND customer_mobile = ? AND id != ? AND status NOT IN ("Rejected", "Draft") LIMIT 1 FOR UPDATE');
                $dup->execute([$campaignId, $app['customer_mobile'], $appId]);
                if ($dup->fetchColumn() !== false) {
                    Response::error('Customer mobile number already submitted for this campaign.', 409);
                }
            } elseif ($scope === 'global') {
                $dup = $pdo->prepare('SELECT id FROM applications WHERE customer_mobile = ? AND id != ? AND status NOT IN ("Rejected", "Draft") LIMIT 1 FOR UPDATE');
                $dup->execute([$app['customer_mobile'], $appId]);
                if ($dup->fetchColumn() !== false) {
                    Response::error('Customer mobile number already exists in the platform.', 409);
                }
            }

            $pdo->prepare('UPDATE campaigns SET next_queue_seq = LAST_INSERT_ID(next_queue_seq + 1) WHERE id = ?')
                ->execute([$campaignId]);
            $queueNumber = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
            if ($queueNumber <= 0) {
                $qStmt = $pdo->prepare('SELECT COALESCE(MAX(queue_number), 0) + 1 FROM applications WHERE campaign_id = ? FOR UPDATE');
                $qStmt->execute([$campaignId]);
                $queueNumber = (int) $qStmt->fetchColumn();
            }
            $priority = max(1, min(10, (int) ($campaign['priority_weight'] ?? 1)));

            $pdo->prepare(
                'UPDATE applications
                 SET status = "Queued", queue_number = ?, priority = ?, lock_version = lock_version + 1, submitted_at = NOW()
                 WHERE id = ?'
            )->execute([$queueNumber, $priority, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "Queued", ?, ?)'
            )->execute([$appId, (string) $app['status'], (int) $agent['id'], 'Pending lead joined queue at position #' . $queueNumber]);

            ProcessingEngine::addSystemChatNote(
                $pdo,
                $appId,
                (int) $agent['id'],
                'Lead ' . $app['app_uid'] . ' joined the live queue at #' . $queueNumber . '.',
                'system'
            );

            Security::auditLog((int) $agent['id'], 'application.draft_launched', 'application', $appId);

            CampaignEngine::notifyEligibleManagers(
                $pdo,
                $campaignId,
                'application_submitted',
                'New Application Queued: ' . $app['app_uid'],
                $campaign['title'] . ' • ' . $app['customer_name'],
                'application',
                $appId,
                'pulseflow://queue/' . $appId
            );

            return $campaignId;
        });

        self::autoAssignQueuedApplications($campaignId);

        return ProcessingEngine::getApplicationDetail($appId, $agent);
    }

    public static function updateDraftApplication(int $appId, array $agent, array $input, array $files = []): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM applications WHERE id = ? LIMIT 1');
        $stmt->execute([$appId]);
        $app = $stmt->fetch();
        if (!$app) {
            Response::error('Draft application not found.', 404);
        }
        if ((int) $app['agent_id'] !== (int) $agent['id'] && $agent['role_slug'] !== 'super_admin') {
            Response::error('Access denied.', 403);
        }
        if (!in_array($app['status'], ['Draft', 'New'], true)) {
            Response::error('Only Draft leads can be edited.', 409);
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

        $dStmt = $pdo->prepare('SELECT field_key FROM application_documents WHERE application_id = ?');
        $dStmt->execute([$appId]);
        $existingDocKeys = $dStmt->fetchAll(PDO::FETCH_COLUMN);

        $stagedDocs = $input['staged_documents'] ?? [];
        if (is_string($stagedDocs)) {
            $stagedDocs = json_decode($stagedDocs, true) ?: [];
        }

        $validated = FormEngine::validateSubmission(
            $campaign,
            $mergedForm,
            $files,
            [],
            true,
            $existingDocKeys,
            is_array($stagedDocs) ? $stagedDocs : [],
            (int) $agent['id']
        );

        Database::transaction(function (PDO $pdo) use ($appId, $agent, $customerName, $customerMobile, $customerEmail, $validated): void {
            $pdo->prepare(
                'UPDATE applications
                 SET customer_name = ?, customer_mobile = ?, customer_email = ?, form_data_json = ?
                 WHERE id = ? AND status IN ("Draft", "New")'
            )->execute([
                $customerName,
                $customerMobile,
                $customerEmail,
                json_encode($validated['form_data'], JSON_UNESCAPED_UNICODE),
                $appId,
            ]);

            if ($validated['documents'] !== []) {
                $dIns = $pdo->prepare(
                    'INSERT INTO application_documents (application_id, field_key, original_name, stored_path, mime_type, file_size, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($validated['documents'] as $doc) {
                    $pdo->prepare('DELETE FROM application_documents WHERE application_id = ? AND field_key = ?')
                        ->execute([$appId, $doc['field_key']]);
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
            Security::auditLog((int) $agent['id'], 'application.draft_updated', 'application', $appId);
        });
        FileStorage::releaseStagedTokens($validated['staged_tokens'] ?? []);

        return ProcessingEngine::getApplicationDetail($appId, $agent);
    }

    public static function deleteDraftApplication(int $appId, array $agent): void
    {
        Database::transaction(function (PDO $pdo) use ($appId, $agent): void {
            $stmt = $pdo->prepare('SELECT id, agent_id, status, app_uid FROM applications WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$appId]);
            $app = $stmt->fetch();
            if (!$app) {
                Response::error('Draft application not found.', 404);
            }
            if ((int) $app['agent_id'] !== (int) $agent['id'] && $agent['role_slug'] !== 'super_admin') {
                Response::error('Access denied.', 403);
            }
            if (!in_array($app['status'], ['Draft', 'New'], true)) {
                Response::error('Only saved Draft leads can be deleted.', 409);
            }

            $dStmt = $pdo->prepare('SELECT stored_path FROM application_documents WHERE application_id = ?');
            $dStmt->execute([$appId]);
            foreach ($dStmt->fetchAll(PDO::FETCH_COLUMN) as $relPath) {
                $abs = STORAGE_DOCS_DIR . '/' . ltrim((string) $relPath, '/');
                if (is_file($abs)) {
                    @unlink($abs);
                }
            }
            $pdo->prepare('DELETE FROM applications WHERE id = ?')->execute([$appId]);
            Security::auditLog((int) $agent['id'], 'application.draft_deleted', 'application', $appId, ['app_uid' => $app['app_uid']]);
        });
    }

    /**
     * Least-loaded automated lead distribution respecting manager availability,
     * project-level permissions, and max active lead workload limits.
     */
    public static function autoAssignQueuedApplications(?int $onlyCampaignId = null, bool $force = false): int
    {
        $pdo = Database::pdo();
        if (!$force) {
            $enabledStmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = "auto_assign_enabled" LIMIT 1');
            $enabledStmt->execute();
            $autoVal = $enabledStmt->fetchColumn();
            if ($autoVal !== false && trim((string) $autoVal) === '0') {
                return 0;
            }
        }

        $lockName = 'pf_auto_assign_' . (int) ($onlyCampaignId ?? 0);
        $gotLock = (int) $pdo->query("SELECT COALESCE(GET_LOCK(" . $pdo->quote($lockName) . ", 0), 0)")->fetchColumn() === 1;
        if (!$gotLock) {
            return 0;
        }

        try {
            $maxStmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = "default_max_active_leads" LIMIT 1');
            $maxStmt->execute();
            $defaultMaxActive = max(1, (int) ($maxStmt->fetchColumn() ?: 5));
            $hbTtl = max(30, min(600, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90)));

            return Database::transaction(function (PDO $pdo) use ($onlyCampaignId, $defaultMaxActive, $hbTtl): int {
                self::releaseExpiredLocks($pdo);

            $where = ' WHERE a.status IN ("Queued", "Re-Verify") AND a.assigned_manager_id IS NULL';
            $params = [];
            if ($onlyCampaignId !== null && $onlyCampaignId > 0) {
                $where .= ' AND a.campaign_id = ?';
                $params[] = $onlyCampaignId;
            }

            $qStmt = $pdo->prepare(
                'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.customer_name, a.status, a.lock_version,
                        c.title AS campaign_title, c.lock_ttl_seconds
                 FROM applications a
                 INNER JOIN campaigns c ON c.id = a.campaign_id'
                . $where . ' ORDER BY (a.status = "Re-Verify") DESC, a.priority DESC, a.queue_number ASC, a.id ASC LIMIT 50 FOR UPDATE'
            );
            $qStmt->execute($params);
            $queued = $qStmt->fetchAll();
            if ($queued === []) {
                return 0;
            }

            $mgrSql =
                'SELECT u.id, u.full_name, COALESCE(u.max_active_leads, ?) AS max_limit, u.last_assigned_at,
                        (SELECT COUNT(*) FROM applications a2
                         WHERE a2.assigned_manager_id = u.id
                           AND a2.status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending")) AS active_leads
                 FROM users u
                 INNER JOIN roles r ON r.id = u.role_id AND r.slug = "backend_manager"
                 WHERE u.status = "active"
                   AND u.availability_status = "online"
                   AND u.last_heartbeat_at IS NOT NULL
                   AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)
                   AND EXISTS (
                       SELECT 1 FROM manager_attendance ma
                       WHERE ma.user_id = u.id AND ma.work_date = CURDATE() AND ma.checked_out_at IS NULL
                   )
                   AND (
                       (
                           COALESCE((SELECT c2.settings_json FROM campaigns c2 WHERE c2.id = ? LIMIT 1), "") NOT LIKE \'%"restrict_managers":true%\'
                           AND NOT EXISTS (SELECT 1 FROM campaign_managers cm2 WHERE cm2.campaign_id = ?)
                       )
                       OR EXISTS (
                           SELECT 1 FROM campaign_managers cm
                           WHERE cm.campaign_id = ? AND cm.manager_id = u.id AND cm.can_view_leads = 1 AND cm.can_update_status = 1
                       )
                   )
                 HAVING active_leads < max_limit
                 ORDER BY active_leads ASC, COALESCE(u.last_assigned_at, "1970-01-01 00:00:00") ASC, u.id ASC
                 LIMIT 1 FOR UPDATE';

            $updApp = $pdo->prepare(
                'UPDATE applications
                 SET status = ?, assigned_manager_id = ?, assigned_at = NOW(),
                     lock_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     lock_version = lock_version + 1
                 WHERE id = ? AND status IN ("Queued", "Re-Verify") AND assigned_manager_id IS NULL AND lock_version = ?'
            );
            $updMgr = $pdo->prepare('UPDATE users SET last_assigned_at = NOW() WHERE id = ?');
            $hist = $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            );

            $assignedCount = 0;
            foreach ($queued as $app) {
                $cid = (int) $app['campaign_id'];
                $mStmt = $pdo->prepare($mgrSql);
                $mStmt->execute([$defaultMaxActive, $hbTtl, $cid, $cid, $cid]);
                $mgr = $mStmt->fetch();
                if (!$mgr) {
                    continue;
                }

                $mgrId = (int) $mgr['id'];
                $appId = (int) $app['id'];
                $ttl = max(60, (int) ($app['lock_ttl_seconds'] ?? 300));
                $curVer = (int) ($app['lock_version'] ?? 1);
                $origStatus = (string) ($app['status'] ?? 'Queued');
                $nextStatus = $origStatus === 'Re-Verify' ? 'Re-Verify' : 'Assigned';

                $updApp->execute([$nextStatus, $mgrId, $ttl, $appId, $curVer]);
                if ($updApp->rowCount() === 0) {
                    continue;
                }

                $updMgr->execute([$mgrId]);
                $hist->execute([
                    $appId,
                    $origStatus,
                    $nextStatus,
                    $mgrId,
                    ($origStatus === 'Re-Verify' ? 'Re-Verify auto-assigned to manager ' : 'Auto-assigned (least-loaded) to manager ') . $mgr['full_name'],
                ]);

                ProcessingEngine::addSystemChatNote(
                    $pdo,
                    $appId,
                    $mgrId,
                    'Connected to Manager ' . $mgr['full_name'] . ' for ' . $app['campaign_title'] . ($origStatus === 'Re-Verify' ? ' (Re-Verify).' : '.'),
                    'system'
                );

                NotificationEngine::notifyUser(
                    (int) $app['agent_id'],
                    'application_assigned',
                    ($origStatus === 'Re-Verify' ? '🔄 Re-Verify Desk Matched · ' : '⚡ Desk Matched · ') . $app['customer_name'],
                    $mgr['full_name'] . ' picked up ' . $app['app_uid'] . ' — live session starting shortly.',
                    'application',
                    $appId,
                    'pulseflow://application/' . $appId . '/chat'
                );

                NotificationEngine::notifyUser(
                    $mgrId,
                    $origStatus === 'Re-Verify' ? 'application_reverify' : 'application_assigned',
                    ($origStatus === 'Re-Verify' ? 'Re-Verify Lead Assigned: ' : 'New Lead Assigned: ') . $app['app_uid'],
                    $app['campaign_title'] . ' • ' . $app['customer_name'],
                    'application',
                    $appId,
                    'pulseflow://queue/' . $appId
                );

                Security::auditLog($mgrId, 'queue.auto_assigned', 'application', $appId, [
                    'campaign_id' => $cid,
                    'active_before' => (int) $mgr['active_leads'],
                ]);
                $assignedCount++;
            }

            return $assignedCount;
        });
        } finally {
            try {
                $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockName) . ')');
            } catch (Throwable) {
            }
        }
    }

    public static function claimApplication(array $manager, ?int $appId = null, ?int $campaignId = null, ?int $expectedVersion = null): array
    {
        $managerId = (int) $manager['id'];

        return Database::transaction(function (PDO $pdo) use ($manager, $managerId, $appId, $campaignId, $expectedVersion): array {
            self::releaseExpiredLocks($pdo);

            // Enforce manager active workload limit before allowing manual claim
            if ($manager['role_slug'] === 'backend_manager') {
                $defMaxStmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = "default_max_active_leads" LIMIT 1');
                $defMaxStmt->execute();
                $defMax = max(1, (int) ($defMaxStmt->fetchColumn() ?: 5));

                $mCapStmt = $pdo->prepare(
                    'SELECT u.status, u.availability_status, COALESCE(u.max_active_leads, ?) AS max_limit,
                            (SELECT COUNT(*) FROM applications a2
                             WHERE a2.assigned_manager_id = u.id
                               AND a2.status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending")) AS active_leads
                     FROM users u WHERE u.id = ? LIMIT 1 FOR UPDATE'
                );
                $mCapStmt->execute([$defMax, $managerId]);
                $mCap = $mCapStmt->fetch();
                if ($mCap && (int) $mCap['active_leads'] >= (int) $mCap['max_limit']) {
                    Response::error(
                        'Maximum active workload limit reached (' . $mCap['active_leads'] . ' / ' . $mCap['max_limit'] . '). Complete active leads before claiming more.',
                        409
                    );
                }
            }

            $where = ' WHERE a.status IN ("Queued", "Re-Verify") AND a.assigned_manager_id IS NULL';
            $params = [];

            if ($appId !== null && $appId > 0) {
                $where .= ' AND a.id = ?';
                $params[] = $appId;
            }
            if ($campaignId !== null && $campaignId > 0) {
                $where .= ' AND a.campaign_id = ?';
                $params[] = $campaignId;
            }

            // Enforce manager campaign permissions if campaign has explicit managers assigned or restriction flag
            if ($manager['role_slug'] !== 'super_admin') {
                $where .= ' AND (
                    (COALESCE(c.settings_json, "") NOT LIKE \'%"restrict_managers":true%\' AND NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id))
                    OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ? AND cm.can_view_leads = 1 AND cm.can_update_status = 1)
                )';
                $params[] = $managerId;
            }

            $sql = 'SELECT a.id, a.campaign_id, a.agent_id, a.app_uid, a.status, a.lock_version, c.lock_ttl_seconds
                    FROM applications a
                    INNER JOIN campaigns c ON c.id = a.campaign_id'
                . $where . ' ORDER BY (a.status = "Re-Verify") DESC, a.priority DESC, a.queue_number ASC, a.id ASC LIMIT 1 FOR UPDATE';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $target = $stmt->fetch();

            if (!$target) {
                Response::error('No claimable queued applications available (or already claimed by another manager).', 409);
            }

            $targetId = (int) $target['id'];
            $curVer = (int) ($target['lock_version'] ?? 1);
            if ($expectedVersion !== null && $expectedVersion > 0 && $curVer !== $expectedVersion) {
                Response::error('Queue state changed before claim. Please refresh.', 409);
            }
            $ttl = max(60, (int) $target['lock_ttl_seconds']);
            $origStatus = (string) ($target['status'] ?? 'Queued');
            $nextStatus = $origStatus === 'Re-Verify' ? 'Re-Verify' : 'Assigned';

            $upd = $pdo->prepare(
                'UPDATE applications
                 SET status = ?, assigned_manager_id = ?, assigned_at = NOW(),
                     lock_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     lock_version = lock_version + 1
                 WHERE id = ? AND status IN ("Queued", "Re-Verify") AND assigned_manager_id IS NULL AND lock_version = ?'
            );
            $upd->execute([$nextStatus, $managerId, $ttl, $targetId, $curVer]);

            if ($upd->rowCount() === 0) {
                Response::error('Application was claimed simultaneously by another manager.', 409);
            }

            // Mark manager online/heartbeat active on claim
            $pdo->prepare('UPDATE users SET availability_status = IF(availability_status = "offline", "online", availability_status), last_heartbeat_at = NOW() WHERE id = ?')
                ->execute([$managerId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $targetId,
                $origStatus,
                $nextStatus,
                $managerId,
                ($origStatus === 'Re-Verify' ? 'Re-Verify claimed by manager ' : 'Claimed by manager ') . $manager['full_name'],
            ]);

            NotificationEngine::notifyUser(
                (int) $target['agent_id'],
                'application_assigned',
                '⚡ Desk Matched · ' . $target['customer_name'],
                $manager['full_name'] . ' claimed ' . $target['app_uid'] . ' — session starting shortly.',
                'application',
                $targetId,
                'pulseflow://application/' . $targetId
            );

            Security::auditLog($managerId, 'queue.claimed', 'application', $targetId, ['lock_version' => $curVer + 1]);

            return ProcessingEngine::getApplicationDetail($targetId, $manager);
        });
    }

    public static function assignApplication(int $appId, int $managerId, array $admin): array
    {
        return Database::transaction(function (PDO $pdo) use ($appId, $managerId, $admin): array {
            self::releaseExpiredLocks($pdo);

            $mStmt = $pdo->prepare(
                'SELECT u.id, u.full_name, u.status, r.slug AS role_slug
                 FROM users u INNER JOIN roles r ON r.id = u.role_id
                 WHERE u.id = ? LIMIT 1'
            );
            $mStmt->execute([$managerId]);
            $mgr = $mStmt->fetch();
            if (!$mgr || $mgr['status'] !== 'active' || !in_array($mgr['role_slug'], ['backend_manager', 'super_admin'], true)) {
                Response::error('Target manager is not active.', 422);
            }

            $aStmt = $pdo->prepare(
                'SELECT a.*, c.lock_ttl_seconds
                 FROM applications a INNER JOIN campaigns c ON c.id = a.campaign_id
                 WHERE a.id = ? LIMIT 1 FOR UPDATE'
            );
            $aStmt->execute([$appId]);
            $app = $aStmt->fetch();
            if (!$app) {
                Response::error('Application not found.', 404);
            }
            if (in_array($app['status'], ['Approved', 'Rejected', 'Completed'], true)) {
                Response::error('Completed/closed applications cannot be reassigned.', 409);
            }

            $ttl = max(60, (int) $app['lock_ttl_seconds']);
            $fromStatus = (string) $app['status'];

            $pdo->prepare(
                'UPDATE applications
                 SET status = "Assigned", assigned_manager_id = ?, assigned_at = NOW(),
                     lock_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND),
                     lock_version = lock_version + 1
                 WHERE id = ?'
            )->execute([$managerId, $ttl, $appId]);

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, ?, "Assigned", ?, ?)'
            )->execute([$appId, $fromStatus, (int) $admin['id'], 'Manually assigned to ' . $mgr['full_name'] . ' by Admin']);

            NotificationEngine::notifyUser(
                $managerId,
                'application_assigned',
                'Assigned to You: ' . $app['app_uid'],
                'Admin assigned ' . $app['customer_name'] . ' to your queue.',
                'application',
                $appId,
                'pulseflow://queue/' . $appId
            );
            NotificationEngine::notifyUser(
                (int) $app['agent_id'],
                'application_assigned',
                'Application Assigned: ' . $app['app_uid'],
                'Assigned to manager ' . $mgr['full_name'] . ' for processing.',
                'application',
                $appId,
                'pulseflow://application/' . $appId
            );

            Security::auditLog((int) $admin['id'], 'queue.manual_assign', 'application', $appId, ['manager_id' => $managerId]);

            return ProcessingEngine::getApplicationDetail($appId, $admin);
        });
    }

    public static function getLiveQueue(array $user, ?int $campaignId = null): array
    {
        $pdo = Database::pdo();
        self::runThrottledMaintenance($pdo);

        $where = ' WHERE a.status IN ("Queued", "Assigned", "Processing", "OTP Required", "Documents Required", "Verification Pending", "Verification Successful", "Verification Failed", "Re-Verify")';
        $params = [];

        if ($campaignId !== null && $campaignId > 0) {
            $where .= ' AND a.campaign_id = ?';
            $params[] = $campaignId;
        }
        if ($user['role_slug'] === 'field_agent') {
            $where .= ' AND a.agent_id = ?';
            $params[] = (int) $user['id'];
        } elseif ($user['role_slug'] === 'backend_manager') {
            $where .= ' AND (
                (COALESCE(c.settings_json, "") NOT LIKE \'%"restrict_managers":true%\' AND NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id))
                OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ? AND cm.can_view_leads = 1)
            )';
            $params[] = (int) $user['id'];
        }

        $sql = 'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.assigned_manager_id,
                       a.customer_name, a.customer_mobile, a.status, a.dispute_status, a.dispute_reason, a.queue_number, a.priority,
                       a.lock_version, a.assigned_at, a.lock_expires_at, a.verification_status, a.submitted_at,
                       TIMESTAMPDIFF(SECOND, NOW(), a.lock_expires_at) AS lock_remaining_sec,
                       c.title AS campaign_title,
                       ag.full_name AS agent_name,
                       mg.full_name AS manager_name,
                       CASE WHEN mg.availability_status != "offline" AND mg.last_heartbeat_at IS NOT NULL AND mg.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL 90 SECOND) THEN mg.availability_status WHEN mg.id IS NOT NULL THEN "offline" ELSE NULL END AS manager_availability,
                       CASE
                           WHEN a.status = "Queued" THEN (
                               SELECT COUNT(*) FROM applications q
                               WHERE q.campaign_id = a.campaign_id AND q.status = "Queued"
                                 AND (q.priority > a.priority OR (q.priority = a.priority AND (q.queue_number < a.queue_number OR (q.queue_number = a.queue_number AND q.id <= a.id))))
                           )
                           ELSE NULL
                       END AS queue_position
                FROM applications a
                INNER JOIN campaigns c ON c.id = a.campaign_id
                INNER JOIN users ag ON ag.id = a.agent_id
                LEFT JOIN users mg ON mg.id = a.assigned_manager_id'
            . $where . ' ORDER BY FIELD(a.status, "Re-Verify","Assigned","Processing","OTP Required","Documents Required","Verification Pending","Verification Successful","Verification Failed","Queued"), a.priority DESC, a.queue_number ASC, a.id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if ($user['role_slug'] === 'backend_manager') {
            foreach ($rows as &$r) {
                $perms = ProcessingEngine::getManagerCampaignPermissions($pdo, (int) $r['campaign_id'], $user);
                if (!$perms['can_view_customer']) {
                    $r['customer_name'] = 'Restricted';
                    $r['customer_mobile'] = '**********';
                }
            }
        }
        return $rows;
    }

    public static function getQueueAnalytics(?int $campaignId = null): array
    {
        $pdo = Database::pdo();
        $hbTtl = max(30, min(600, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90)));

        $where = ' WHERE 1=1';
        $params = [];
        if ($campaignId !== null && $campaignId > 0) {
            $where .= ' AND a.campaign_id = ?';
            $params[] = $campaignId;
        }

        $cStmt = $pdo->prepare(
            'SELECT
                SUM(CASE WHEN a.status = "Queued" THEN 1 ELSE 0 END) AS queued_count,
                SUM(CASE WHEN a.status = "Assigned" THEN 1 ELSE 0 END) AS assigned_count,
                SUM(CASE WHEN a.status IN ("Processing", "Documents Required") THEN 1 ELSE 0 END) AS processing_count,
                SUM(CASE WHEN a.status IN ("OTP Required", "Verification Pending") THEN 1 ELSE 0 END) AS verification_pending_count,
                SUM(CASE WHEN a.status = "Verification Failed" THEN 1 ELSE 0 END) AS verification_failed_count,
                SUM(CASE WHEN a.status IN ("Pending Admin Review", "In Review", "On Hold") THEN 1 ELSE 0 END) AS in_review_count,
                COALESCE(ROUND(AVG(CASE WHEN a.status = "Queued" AND a.submitted_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, a.submitted_at, NOW()) END)), 0) AS avg_wait_seconds,
                MAX(a.updated_at) AS last_updated
             FROM applications a' . $where
        );
        $cStmt->execute($params);
        $countsRow = $cStmt->fetch() ?: [];

        $campRows = $pdo->query(
            'SELECT c.id, c.title, c.priority_weight,
                    SUM(CASE WHEN a.status = "Queued" THEN 1 ELSE 0 END) AS queued_count,
                    SUM(CASE WHEN a.status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending") THEN 1 ELSE 0 END) AS active_count
             FROM campaigns c
             LEFT JOIN applications a ON a.campaign_id = c.id
             WHERE c.status = "published"
             GROUP BY c.id
             ORDER BY c.priority_weight DESC, queued_count DESC'
        )->fetchAll();

        $mStmt = $pdo->prepare(
            'SELECT u.id, u.full_name, u.email, u.availability_status, u.max_active_leads, u.last_heartbeat_at,
                    CASE WHEN u.availability_status != "offline" AND u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL ? SECOND) THEN 1 ELSE 0 END AS is_live,
                    COUNT(a.id) AS active_locks
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id AND r.slug = "backend_manager"
             LEFT JOIN applications a ON a.assigned_manager_id = u.id AND a.status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending","Verification Successful","Verification Failed")
             WHERE u.status = "active"
             GROUP BY u.id
             ORDER BY is_live DESC, active_locks ASC, u.full_name ASC'
        );
        $mStmt->execute([$hbTtl]);
        $managers = $mStmt->fetchAll();
        foreach ($managers as &$mgrRow) {
            $mgrRow['is_live'] = (int) ($mgrRow['is_live'] ?? 0);
            if ($mgrRow['is_live'] !== 1) {
                $mgrRow['availability_status'] = 'offline';
            }
        }
        unset($mgrRow);

        $counts = [
            'queued'               => (int) ($countsRow['queued_count'] ?? 0),
            'assigned'             => (int) ($countsRow['assigned_count'] ?? 0),
            'processing'           => (int) ($countsRow['processing_count'] ?? 0),
            'verification_pending' => (int) ($countsRow['verification_pending_count'] ?? 0),
            'verification_failed'  => (int) ($countsRow['verification_failed_count'] ?? 0),
            'in_review'            => (int) ($countsRow['in_review_count'] ?? 0),
            'avg_wait_seconds'     => (int) ($countsRow['avg_wait_seconds'] ?? 0),
        ];

        $stableCounts = $counts;
        unset($stableCounts['avg_wait_seconds']);
        $syncToken = hash('sha256', json_encode([
            'counts'      => $stableCounts,
            'last_updated'=> $countsRow['last_updated'] ?? '',
            'managers'    => array_map(static fn($m) => [$m['id'], $m['availability_status'], $m['active_locks'], $m['is_live']], $managers),
        ]));

        return [
            'counts'      => $counts,
            'by_campaign' => $campRows,
            'managers'    => $managers,
            'sync_token'  => $syncToken,
        ];
    }
}
