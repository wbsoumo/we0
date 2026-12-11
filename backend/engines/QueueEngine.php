<?php
declare(strict_types=1);

class QueueEngine
{
    public static function releaseExpiredLocks(?PDO $pdo = null): int
    {
        $pdo = $pdo ?? Database::pdo();
        $stmt = $pdo->query(
            'SELECT id, assigned_manager_id
             FROM applications
             WHERE status = "Assigned" AND lock_expires_at IS NOT NULL AND lock_expires_at < NOW()'
        );
        $expired = $stmt->fetchAll();
        if ($expired === []) {
            return 0;
        }

        $upd = $pdo->prepare(
            'UPDATE applications
             SET status = "Queued", assigned_manager_id = NULL, lock_expires_at = NULL
             WHERE id = ? AND status = "Assigned"'
        );
        $hist = $pdo->prepare(
            'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
             VALUES (?, "Assigned", "Queued", NULL, "Processing lock expired; automatically returned to queue")'
        );

        $count = 0;
        foreach ($expired as $row) {
            $appId = (int) $row['id'];
            $upd->execute([$appId]);
            if ($upd->rowCount() > 0) {
                $hist->execute([$appId]);
                $count++;
            }
        }
        return $count;
    }

    public static function submitApplication(array $agent, int $campaignId, array $input, array $files = []): array
    {
        $campaign = CampaignEngine::getCampaign($campaignId);
        if (!$campaign) {
            Response::error('Campaign not found.', 404);
        }
        if ($campaign['status'] !== 'published') {
            Response::error('This campaign is not accepting submissions.', 422);
        }
        $now = time();
        if (!empty($campaign['starts_at']) && strtotime((string) $campaign['starts_at']) > $now) {
            Response::error('Campaign has not started yet.', 422);
        }
        if (!empty($campaign['ends_at']) && strtotime((string) $campaign['ends_at']) < $now) {
            Response::error('Campaign has ended.', 422);
        }

        $customerName = Validator::cleanString($input['customer_name'] ?? '', 120);
        $customerMobile = Validator::normalizeMobile((string) ($input['customer_mobile'] ?? ''));
        $customerEmail = Validator::validateEmail($input['customer_email'] ?? null);

        if ($customerName === '' || $customerMobile === null) {
            Response::error('Customer name and valid 10-15 digit customer mobile are required.', 422);
        }

        $formValues = $input['form_data'] ?? [];
        if (is_string($formValues)) {
            $formValues = json_decode($formValues, true) ?: [];
        }
        $base64Docs = $input['documents_base64'] ?? [];
        if (is_string($base64Docs)) {
            $base64Docs = json_decode($base64Docs, true) ?: [];
        }

        $validated = FormEngine::validateSubmission($campaign, is_array($formValues) ? $formValues : [], $files, is_array($base64Docs) ? $base64Docs : []);

        return Database::transaction(function (PDO $pdo) use (
            $agent, $campaign, $campaignId, $customerName, $customerMobile, $customerEmail, $validated
        ): array {
            // Enforce duplicate mobile restrictions atomically
            $scope = $campaign['duplicate_mobile_scope'];
            if ($scope === 'campaign') {
                $dup = $pdo->prepare('SELECT id FROM applications WHERE campaign_id = ? AND customer_mobile = ? AND status != "Rejected" LIMIT 1 FOR UPDATE');
                $dup->execute([$campaignId, $customerMobile]);
                if ($dup->fetchColumn() !== false) {
                    Response::error('Customer mobile number already submitted for this campaign.', 409);
                }
            } elseif ($scope === 'global') {
                $dup = $pdo->prepare('SELECT id FROM applications WHERE customer_mobile = ? AND status != "Rejected" LIMIT 1 FOR UPDATE');
                $dup->execute([$customerMobile]);
                if ($dup->fetchColumn() !== false) {
                    Response::error('Customer mobile number already exists in the platform.', 409);
                }
            }

            $qStmt = $pdo->prepare('SELECT COALESCE(MAX(queue_number), 0) + 1 FROM applications WHERE campaign_id = ? FOR UPDATE');
            $qStmt->execute([$campaignId]);
            $queueNumber = (int) $qStmt->fetchColumn();

            $appUid = 'APP' . strtoupper(bin2hex(random_bytes(5)));
            $ins = $pdo->prepare(
                'INSERT INTO applications
                 (app_uid, campaign_id, agent_id, customer_name, customer_mobile, customer_email,
                  form_data_json, status, queue_number, commission_snapshot, submitted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "Queued", ?, ?, NOW())'
            );
            $ins->execute([
                $appUid,
                $campaignId,
                (int) $agent['id'],
                $customerName,
                $customerMobile,
                $customerEmail,
                json_encode($validated['form_data'], JSON_UNESCAPED_UNICODE),
                $queueNumber,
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
                 VALUES (?, "Submitted", "Queued", ?, ?)'
            );
            $hist->execute([$appId, (int) $agent['id'], 'Application submitted and queued at position #' . $queueNumber]);

            Security::auditLog((int) $agent['id'], 'application.submitted', 'application', $appId, ['campaign_id' => $campaignId]);

            NotificationEngine::notifyRole(
                'backend_manager',
                'application_submitted',
                'New Application Queued: ' . $appUid,
                $campaign['title'] . ' • ' . $customerName,
                'application',
                $appId
            );

            return ProcessingEngine::getApplicationDetail($appId, $agent);
        });
    }

    public static function claimApplication(array $manager, ?int $appId = null, ?int $campaignId = null): array
    {
        $managerId = (int) $manager['id'];

        return Database::transaction(function (PDO $pdo) use ($manager, $managerId, $appId, $campaignId): array {
            self::releaseExpiredLocks($pdo);

            $where = ' WHERE a.status = "Queued" AND a.assigned_manager_id IS NULL';
            $params = [];

            if ($appId !== null && $appId > 0) {
                $where .= ' AND a.id = ?';
                $params[] = $appId;
            }
            if ($campaignId !== null && $campaignId > 0) {
                $where .= ' AND a.campaign_id = ?';
                $params[] = $campaignId;
            }

            // Enforce manager campaign permissions if campaign has explicit managers assigned
            $where .= ' AND (
                NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id)
                OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ? AND cm.can_process = 1)
            )';
            $params[] = $managerId;

            $sql = 'SELECT a.id, a.campaign_id, a.agent_id, a.app_uid, c.lock_ttl_seconds
                    FROM applications a
                    INNER JOIN campaigns c ON c.id = a.campaign_id'
                . $where . ' ORDER BY a.queue_number ASC, a.id ASC LIMIT 1 FOR UPDATE';

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $target = $stmt->fetch();

            if (!$target) {
                Response::error('No claimable queued applications available (or already claimed by another manager).', 409);
            }

            $targetId = (int) $target['id'];
            $ttl = max(60, (int) $target['lock_ttl_seconds']);

            $upd = $pdo->prepare(
                'UPDATE applications
                 SET status = "Assigned", assigned_manager_id = ?, lock_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND)
                 WHERE id = ? AND status = "Queued" AND assigned_manager_id IS NULL'
            );
            $upd->execute([$managerId, $ttl, $targetId]);

            if ($upd->rowCount() === 0) {
                Response::error('Application was claimed simultaneously by another manager.', 409);
            }

            $pdo->prepare(
                'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                 VALUES (?, "Queued", "Assigned", ?, ?)'
            )->execute([$targetId, $managerId, 'Claimed by manager ' . $manager['full_name']]);

            NotificationEngine::notifyUser(
                (int) $target['agent_id'],
                'application_assigned',
                'Application Assigned: ' . $target['app_uid'],
                'Assigned to manager ' . $manager['full_name'] . ' for processing.',
                'application',
                $targetId
            );

            Security::auditLog($managerId, 'queue.claimed', 'application', $targetId);

            return ProcessingEngine::getApplicationDetail($targetId, $manager);
        });
    }

    public static function getLiveQueue(array $user, ?int $campaignId = null): array
    {
        $pdo = Database::pdo();
        self::releaseExpiredLocks($pdo);

        $where = ' WHERE a.status IN ("Queued", "Assigned", "Processing", "Verification Pending", "Verification Successful", "Verification Failed")';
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
                NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id)
                OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ?)
            )';
            $params[] = (int) $user['id'];
        }

        $sql = 'SELECT a.id, a.app_uid, a.campaign_id, a.agent_id, a.assigned_manager_id,
                       a.customer_name, a.customer_mobile, a.status, a.queue_number,
                       a.lock_expires_at, a.verification_status, a.submitted_at,
                       TIMESTAMPDIFF(SECOND, NOW(), a.lock_expires_at) AS lock_remaining_sec,
                       c.title AS campaign_title,
                       ag.full_name AS agent_name,
                       mg.full_name AS manager_name,
                       (SELECT COUNT(*) FROM applications q
                        WHERE q.campaign_id = a.campaign_id AND q.status = "Queued"
                          AND (q.queue_number < a.queue_number OR (q.queue_number = a.queue_number AND q.id <= a.id))
                       ) AS queue_position
                FROM applications a
                INNER JOIN campaigns c ON c.id = a.campaign_id
                INNER JOIN users ag ON ag.id = a.agent_id
                LEFT JOIN users mg ON mg.id = a.assigned_manager_id'
            . $where . ' ORDER BY FIELD(a.status, "Assigned","Processing","Verification Pending","Verification Successful","Verification Failed","Queued"), a.queue_number ASC, a.id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
