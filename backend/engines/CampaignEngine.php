<?php
declare(strict_types=1);

class CampaignEngine
{
    public static function listCampaigns(array $user, bool $onlyLive = false): array
    {
        $pdo = Database::pdo();
        $params = [];
        $selectExtra = '';
        $joinExtra = '';
        $where = ' WHERE 1=1';

        if ($onlyLive || $user['role_slug'] === 'field_agent') {
            $joinExtra = ' LEFT JOIN campaign_agent_access caa ON caa.campaign_id = c.id AND caa.agent_id = ?';
            $params[] = (int) $user['id'];
            $selectExtra = ', caa.status AS raw_access_status';
            $where .= ' AND c.status IN ("published", "draft", "paused")
                        AND (
                            c.visibility IN ("public", "need_approval")
                            OR (c.visibility = "private" AND caa.status = "approved")
                        )';
        } elseif ($user['role_slug'] === 'backend_manager') {
            $where .= ' AND c.status IN ("published", "paused", "closed")
                        AND (
                            NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = c.id)
                            OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = c.id AND cm.manager_id = ?)
                        )';
            $params[] = (int) $user['id'];
        }

        $sql = 'SELECT c.*,
                       (SELECT COUNT(*) FROM applications a WHERE a.campaign_id = c.id) AS total_applications,
                       (SELECT COUNT(*) FROM applications a WHERE a.campaign_id = c.id AND a.status = "Queued") AS queued_count,
                       (SELECT COUNT(*) FROM applications a WHERE a.campaign_id = c.id AND a.status = "Approved") AS approved_count,
                       (SELECT COUNT(*) FROM campaign_agent_access pcaa WHERE pcaa.campaign_id = c.id AND pcaa.status = "pending") AS pending_access_count'
            . $selectExtra . '
                FROM campaigns c' . $joinExtra . $where . ' ORDER BY c.priority_weight DESC, c.created_at DESC, c.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $fieldsByCamp = [];
        $mgrsByCamp = [];
        if ($rows !== []) {
            $campIds = array_map(static fn($r): int => (int) $r['id'], $rows);
            $ph = implode(',', array_fill(0, count($campIds), '?'));

            $fStmt = $pdo->prepare("SELECT * FROM campaign_fields WHERE campaign_id IN ({$ph}) ORDER BY sort_order ASC, id ASC");
            $fStmt->execute($campIds);
            foreach ($fStmt->fetchAll() as $fr) {
                $cid = (int) $fr['campaign_id'];
                $fieldsByCamp[$cid][] = [
                    'id'               => (int) $fr['id'],
                    'field_key'        => (string) $fr['field_key'],
                    'label'            => (string) $fr['label'],
                    'field_type'       => (string) $fr['field_type'],
                    'is_required'      => (bool) $fr['is_required'],
                    'options'          => json_decode((string) ($fr['options_json'] ?? '[]'), true) ?: [],
                    'validation_rules' => json_decode((string) ($fr['validation_rules_json'] ?? '{}'), true) ?: [],
                    'sort_order'       => (int) $fr['sort_order'],
                ];
            }

            $mStmt = $pdo->prepare(
                "SELECT cm.campaign_id, cm.manager_id, cm.can_process, cm.can_verify_otp,
                        cm.can_view_leads, cm.can_view_customer, cm.can_view_docs, cm.can_chat,
                        cm.can_request_otp, cm.can_mark_wrong_otp, cm.can_update_status, cm.can_complete,
                        cm.can_push_admin_review, cm.can_direct_approve, cm.can_approve_with_credit,
                        cm.can_reject, cm.can_hold,
                        u.full_name, u.email, u.mobile
                 FROM campaign_managers cm
                 INNER JOIN users u ON u.id = cm.manager_id
                 WHERE cm.campaign_id IN ({$ph})
                 ORDER BY u.full_name ASC"
            );
            $mStmt->execute($campIds);
            foreach ($mStmt->fetchAll() as $mr) {
                $cid = (int) $mr['campaign_id'];
                unset($mr['campaign_id']);
                $mr['manager_id'] = (int) $mr['manager_id'];
                foreach ([
                    'can_process', 'can_verify_otp', 'can_view_leads', 'can_view_customer',
                    'can_view_docs', 'can_chat', 'can_request_otp', 'can_mark_wrong_otp',
                    'can_update_status', 'can_complete', 'can_push_admin_review',
                    'can_direct_approve', 'can_approve_with_credit', 'can_reject', 'can_hold',
                ] as $bCol) {
                    $mr[$bCol] = !empty($mr[$bCol]);
                }
                $mgrsByCamp[$cid][] = $mr;
            }
        }

        $nowTs = time();
        foreach ($rows as &$row) {
            $cid = (int) $row['id'];
            $row['id'] = $cid;
            $row['visibility'] = (string) ($row['visibility'] ?? 'public');
            $row['allow_direct_public'] = !empty($row['allow_direct_public']);
            $row['commission_amount'] = (float) $row['commission_amount'];
            $row['priority_weight'] = (int) ($row['priority_weight'] ?? 1);
            $row['total_applications'] = (int) ($row['total_applications'] ?? 0);
            $row['queued_count'] = (int) ($row['queued_count'] ?? 0);
            $row['approved_count'] = (int) ($row['approved_count'] ?? 0);
            $row['pending_access_count'] = (int) ($row['pending_access_count'] ?? 0);
            $row['requires_admin_approval'] = (bool) $row['requires_admin_approval'];
            $row['provider_otp_enabled'] = (bool) $row['provider_otp_enabled'];
            $row['lock_ttl_seconds'] = (int) $row['lock_ttl_seconds'];
            $row['stages'] = json_decode((string) $row['stages_json'], true) ?: [];
            $row['settings'] = json_decode((string) ($row['settings_json'] ?? '{}'), true) ?: [];
            $row['completion_payout_mode'] = in_array(($row['settings']['completion_payout_mode'] ?? ''), ['verify_only', 'verify_and_credit'], true)
                ? (string) $row['settings']['completion_payout_mode']
                : 'verify_and_credit';
            $row['fields'] = $fieldsByCamp[$cid] ?? [];
            $row['assigned_managers'] = $mgrsByCamp[$cid] ?? [];
            $startsOk = empty($row['starts_at']) || strtotime((string) $row['starts_at']) <= $nowTs;
            $endsOk = empty($row['ends_at']) || strtotime((string) $row['ends_at']) >= $nowTs;
            $row['is_live'] = ($row['status'] === 'published' && $startsOk && $endsOk);
            if ($onlyLive || $user['role_slug'] === 'field_agent') {
                $rawAcc = $row['raw_access_status'] ?? null;
                $row['agent_access_status'] = ($row['visibility'] === 'public' && $row['allow_direct_public'])
                    ? 'approved'
                    : ($rawAcc ?: 'none');
            }
            unset($row['raw_access_status']);
        }
        return $rows;
    }

    public static function getCampaign(int $campaignId, ?array $user = null): ?array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? LIMIT 1');
        $stmt->execute([$campaignId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['visibility'] = (string) ($row['visibility'] ?? 'public');
        $row['allow_direct_public'] = !empty($row['allow_direct_public']);
        $row['commission_amount'] = (float) $row['commission_amount'];
        $row['priority_weight'] = (int) ($row['priority_weight'] ?? 1);
        $row['requires_admin_approval'] = (bool) $row['requires_admin_approval'];
        $row['provider_otp_enabled'] = (bool) $row['provider_otp_enabled'];
        $row['lock_ttl_seconds'] = (int) $row['lock_ttl_seconds'];
        $row['stages'] = json_decode((string) $row['stages_json'], true) ?: [];
        $row['settings'] = json_decode((string) ($row['settings_json'] ?? '{}'), true) ?: [];
        $row['completion_payout_mode'] = in_array(($row['settings']['completion_payout_mode'] ?? ''), ['verify_only', 'verify_and_credit'], true)
            ? (string) $row['settings']['completion_payout_mode']
            : 'verify_and_credit';
        $row['fields'] = FormEngine::getCampaignFields($campaignId);
        $row['assigned_managers'] = self::getCampaignManagers($campaignId);
        $row['approved_agents'] = self::getCampaignApprovedAgents($campaignId);

        $nowTs = time();
        $startsOk = empty($row['starts_at']) || strtotime((string) $row['starts_at']) <= $nowTs;
        $endsOk = empty($row['ends_at']) || strtotime((string) $row['ends_at']) >= $nowTs;
        $row['is_live'] = ($row['status'] === 'published' && $startsOk && $endsOk);

        if ($user !== null && $user['role_slug'] === 'field_agent') {
            if ($row['visibility'] === 'public' && $row['allow_direct_public']) {
                $row['agent_access_status'] = 'approved';
            } else {
                $aStmt = $pdo->prepare('SELECT status FROM campaign_agent_access WHERE campaign_id = ? AND agent_id = ? LIMIT 1');
                $aStmt->execute([$campaignId, (int) $user['id']]);
                $row['agent_access_status'] = (string) ($aStmt->fetchColumn() ?: 'none');
            }
        }
        return $row;
    }

    public static function getCampaignApprovedAgents(int $campaignId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT caa.agent_id, caa.status, caa.reviewed_at, u.full_name, u.mobile
             FROM campaign_agent_access caa
             INNER JOIN users u ON u.id = caa.agent_id
             WHERE caa.campaign_id = ? AND caa.status = "approved"
             ORDER BY u.full_name ASC'
        );
        $stmt->execute([$campaignId]);
        return $stmt->fetchAll();
    }

    public static function getCampaignManagers(int $campaignId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT cm.*, u.full_name, u.email, u.max_active_leads, u.availability_status
             FROM campaign_managers cm
             INNER JOIN users u ON u.id = cm.manager_id
             WHERE cm.campaign_id = ?'
        );
        $stmt->execute([$campaignId]);
        $rows = $stmt->fetchAll();
        $boolKeys = [
            'can_process', 'can_verify_otp', 'can_view_leads', 'can_view_customer', 'can_view_docs',
            'can_chat', 'can_request_otp', 'can_mark_wrong_otp', 'can_update_status', 'can_complete',
            'can_push_admin_review', 'can_direct_approve', 'can_approve_with_credit', 'can_reject', 'can_hold',
        ];
        foreach ($rows as &$r) {
            $r['manager_id'] = (int) $r['manager_id'];
            $r['campaign_id'] = (int) $r['campaign_id'];
            $r['max_active_leads'] = (int) ($r['max_active_leads'] ?? 5);
            foreach ($boolKeys as $bk) {
                $r[$bk] = !empty($r[$bk]);
            }
        }
        return $rows;
    }

    public static function saveCampaign(array $input, int $actorId): array
    {
        $id = (int) ($input['id'] ?? 0);
        $title = Validator::cleanString($input['title'] ?? '', 160);
        if ($title === '') {
            Response::error('Campaign title is required.', 422);
        }

        $category = Validator::cleanString($input['category'] ?? 'General', 80) ?: 'General';
        $description = Validator::cleanString($input['description'] ?? '', 4000);
        $logoUrl = Validator::cleanString($input['logo_url'] ?? '', 512);
        if ($logoUrl !== '' && filter_var($logoUrl, FILTER_VALIDATE_URL) === false) {
            Response::error('Logo URL must be a valid URL.', 422);
        }

        $rawStatus = (string) ($input['status'] ?? 'draft');
        $status = in_array($rawStatus, ['draft', 'published', 'paused', 'closed'], true) ? $rawStatus : 'draft';
        $rawVis = (string) ($input['visibility'] ?? 'public');
        $visibility = in_array($rawVis, ['public', 'need_approval', 'private'], true) ? $rawVis : 'public';
        $allowDirectPublic = !empty($input['allow_direct_public']);
        $commission = max(0.0, round((float) ($input['commission_amount'] ?? 0), 2));
        $rawDupScope = (string) ($input['duplicate_mobile_scope'] ?? 'campaign');
        $dupScope = in_array($rawDupScope, ['none', 'campaign', 'global'], true) ? $rawDupScope : 'campaign';
        $requiresApproval = !isset($input['requires_admin_approval']) || !empty($input['requires_admin_approval']);
        $providerOtp = !empty($input['provider_otp_enabled']);
        $providerCode = Validator::cleanString($input['provider_code'] ?? '', 80);
        $priorityWeight = max(1, min(10, (int) ($input['priority_weight'] ?? 1)));
        $lockTtl = max(60, min(3600, (int) ($input['lock_ttl_seconds'] ?? (env('DEFAULT_LOCK_TTL_SECONDS', '300') ?: 300))));

        $startsAt = !empty($input['starts_at']) ? date('Y-m-d H:i:s', strtotime((string) $input['starts_at'])) : null;
        $endsAt = !empty($input['ends_at']) ? date('Y-m-d H:i:s', strtotime((string) $input['ends_at'])) : null;

        $stages = $input['stages'] ?? ['Submitted', 'Queued', 'Assigned', 'Processing', 'In Review', 'Approved'];
        if (!is_array($stages) || $stages === []) {
            $stages = ['Submitted', 'Queued', 'Assigned', 'Processing', 'In Review', 'Approved'];
        }
        $settings = is_array($input['settings'] ?? null) ? $input['settings'] : [];
        $rawCpm = (string) ($input['completion_payout_mode'] ?? ($settings['completion_payout_mode'] ?? 'verify_and_credit'));
        $settings['completion_payout_mode'] = in_array($rawCpm, ['verify_only', 'verify_and_credit'], true) ? $rawCpm : 'verify_and_credit';
        $fields = $input['fields'] ?? [];
        if (!is_array($fields)) {
            $fields = [];
        }

        // Validate dynamic fields before transaction
        $cleanFields = [];
        $seenKeys = [];
        foreach ($fields as $idx => $f) {
            if (!is_array($f)) {
                continue;
            }
            $key = strtolower(trim((string) ($f['field_key'] ?? '')));
            if ($key === '') {
                $key = str_replace('-', '_', Validator::slugify((string) ($f['label'] ?? 'field_' . $idx)));
            }
            if (!Validator::isSafeFieldKey($key)) {
                Response::error("Field key '{$key}' is invalid or prohibited for security compliance.", 422);
            }
            if (isset($seenKeys[$key])) {
                Response::error("Duplicate field key '{$key}' in campaign form.", 422);
            }
            $seenKeys[$key] = true;

            $rawFType = (string) ($f['field_type'] ?? 'text');
            $fType = in_array($rawFType, ['text', 'number', 'email', 'date', 'dropdown', 'file'], true) ? $rawFType : 'text';
            $label = Validator::cleanString($f['label'] ?? $key, 120);
            $options = is_array($f['options'] ?? null) ? array_values(array_filter(array_map('trim', $f['options']))) : [];
            $rules = is_array($f['validation_rules'] ?? null) ? $f['validation_rules'] : [];

            $cleanFields[] = [
                'field_key'        => $key,
                'label'            => $label,
                'field_type'       => $fType,
                'is_required'      => !empty($f['is_required']) ? 1 : 0,
                'options_json'     => json_encode($options, JSON_UNESCAPED_UNICODE),
                'validation_json'  => json_encode($rules, JSON_UNESCAPED_UNICODE),
                'sort_order'       => (int) ($f['sort_order'] ?? $idx),
            ];
        }

        $managerIds = is_array($input['manager_ids'] ?? null) ? array_map('intval', $input['manager_ids']) : [];
        $managerAssignments = is_array($input['manager_assignments'] ?? null) ? $input['manager_assignments'] : [];
        $approvedAgentIds = is_array($input['approved_agent_ids'] ?? null) ? array_unique(array_filter(array_map('intval', $input['approved_agent_ids']))) : null;

        return Database::transaction(function (PDO $pdo) use (
            $id, $title, $category, $description, $logoUrl, $status, $visibility, $allowDirectPublic, $commission, $dupScope,
            $requiresApproval, $providerOtp, $providerCode, $priorityWeight, $lockTtl, $startsAt, $endsAt,
            $stages, $settings, $cleanFields, $managerIds, $managerAssignments, $approvedAgentIds, $actorId
        ): array {
            $oldStatus = null;
            if ($id > 0) {
                $oldStmt = $pdo->prepare('SELECT status FROM campaigns WHERE id = ? LIMIT 1');
                $oldStmt->execute([$id]);
                $oldStatus = $oldStmt->fetchColumn();
                if ($oldStatus === false) {
                    Response::error('Campaign not found.', 404);
                }

                $upd = $pdo->prepare(
                    'UPDATE campaigns
                     SET title = ?, category = ?, description = ?, logo_url = ?, status = ?, visibility = ?, allow_direct_public = ?,
                         commission_amount = ?, duplicate_mobile_scope = ?, requires_admin_approval = ?,
                         provider_otp_enabled = ?, provider_code = ?, priority_weight = ?, lock_ttl_seconds = ?,
                         starts_at = ?, ends_at = ?, stages_json = ?, settings_json = ?
                     WHERE id = ?'
                );
                $upd->execute([
                    $title, $category, $description, $logoUrl !== '' ? $logoUrl : null, $status, $visibility, $allowDirectPublic ? 1 : 0,
                    $commission, $dupScope, $requiresApproval ? 1 : 0, $providerOtp ? 1 : 0,
                    $providerCode !== '' ? $providerCode : null, $priorityWeight, $lockTtl, $startsAt, $endsAt,
                    json_encode(array_values($stages)), json_encode($settings), $id,
                ]);
                $campaignId = $id;
            } else {
                $slug = Validator::slugify($title) . '-' . bin2hex(random_bytes(3));
                $ins = $pdo->prepare(
                    'INSERT INTO campaigns
                     (title, slug, category, description, logo_url, status, visibility, allow_direct_public, commission_amount,
                      duplicate_mobile_scope, requires_admin_approval, provider_otp_enabled, provider_code,
                      priority_weight, lock_ttl_seconds, starts_at, ends_at, stages_json, settings_json, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $title, $slug, $category, $description, $logoUrl !== '' ? $logoUrl : null, $status, $visibility, $allowDirectPublic ? 1 : 0,
                    $commission, $dupScope, $requiresApproval ? 1 : 0, $providerOtp ? 1 : 0,
                    $providerCode !== '' ? $providerCode : null, $priorityWeight, $lockTtl, $startsAt, $endsAt,
                    json_encode(array_values($stages)), json_encode($settings), $actorId,
                ]);
                $campaignId = (int) $pdo->lastInsertId();
            }

            // Replace fields atomically
            $pdo->prepare('DELETE FROM campaign_fields WHERE campaign_id = ?')->execute([$campaignId]);
            $fIns = $pdo->prepare(
                'INSERT INTO campaign_fields
                 (campaign_id, field_key, label, field_type, is_required, options_json, validation_rules_json, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($cleanFields as $cf) {
                $fIns->execute([
                    $campaignId,
                    $cf['field_key'],
                    $cf['label'],
                    $cf['field_type'],
                    $cf['is_required'],
                    $cf['options_json'],
                    $cf['validation_json'],
                    $cf['sort_order'],
                ]);
            }

            // Replace campaign manager scope + granular project-specific permissions
            self::syncCampaignManagers($pdo, $campaignId, $managerAssignments !== [] ? $managerAssignments : $managerIds);

            // Optional direct agent assignment / approval whitelist from Campaign Builder
            if ($approvedAgentIds !== null) {
                if ($visibility === 'private') {
                    $pdo->prepare('DELETE FROM campaign_agent_access WHERE campaign_id = ?')->execute([$campaignId]);
                }
                if ($approvedAgentIds !== []) {
                    $aIns = $pdo->prepare(
                        'INSERT INTO campaign_agent_access (campaign_id, agent_id, status, reviewed_by, reviewed_at)
                         VALUES (?, ?, "approved", ?, NOW())
                         ON DUPLICATE KEY UPDATE status = "approved", reviewed_by = VALUES(reviewed_by), reviewed_at = NOW()'
                    );
                    foreach ($approvedAgentIds as $agId) {
                        $aIns->execute([$campaignId, $agId, $actorId]);
                    }
                }
                NotificationEngine::notifyRole(
                    'backend_manager',
                    'campaign_published',
                    'Campaign Published: ' . $title,
                    'Managers ready • Lead queue open for ' . $title,
                    'campaign',
                    $campaignId,
                    '/manager/'
                );
            }

            Security::auditLog($actorId, $id > 0 ? 'campaign.updated' : 'campaign.created', 'campaign', $campaignId, [
                'status' => $status,
                'visibility' => $visibility,
            ]);

            if ($status === 'published' && $oldStatus !== 'published') {
                if ($visibility === 'public') {
                    NotificationEngine::notifyRole(
                        'field_agent',
                        'campaign_published',
                        'New Campaign Live: ' . $title,
                        'Tap to fill form • Commission: ' . number_format($commission, 2),
                        'campaign',
                        $campaignId,
                        'pulseflow://campaign/' . $campaignId . '/form'
                    );
                } elseif ($visibility === 'need_approval') {
                    NotificationEngine::notifyRole(
                        'field_agent',
                        'campaign_published',
                        'Apply to Join Campaign: ' . $title,
                        'Request admin approval • Commission: ' . number_format($commission, 2),
                        'campaign',
                        $campaignId,
                        'pulseflow://campaign/' . $campaignId
                    );
                } elseif ($visibility === 'private' && $approvedAgentIds) {
                    foreach ($approvedAgentIds as $agId) {
                        NotificationEngine::notifyUser(
                            $agId,
                            'campaign_published',
                            'Private Campaign Assigned: ' . $title,
                            'Tap to submit leads • Commission: ' . number_format($commission, 2),
                            'campaign',
                            $campaignId,
                            'pulseflow://campaign/' . $campaignId . '/form'
                        );
                    }
                }
                NotificationEngine::notifyRole(
                    'backend_manager',
                    'campaign_published',
                    'Campaign Published: ' . $title,
                    'Managers ready • Lead queue open for ' . $title,
                    'campaign',
                    $campaignId,
                    '/manager/'
                );
            }

            return self::getCampaign($campaignId) ?? [];
        });
    }

    public static function changeStatus(int $campaignId, string $newStatus, int $actorId): array
    {
        if (!in_array($newStatus, ['draft', 'published', 'paused', 'closed'], true)) {
            Response::error('Invalid campaign status.', 422);
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id, title, status, commission_amount FROM campaigns WHERE id = ? LIMIT 1');
        $stmt->execute([$campaignId]);
        $c = $stmt->fetch();
        if (!$c) {
            Response::error('Campaign not found.', 404);
        }

        $pdo->prepare('UPDATE campaigns SET status = ? WHERE id = ?')->execute([$newStatus, $campaignId]);
        Security::auditLog($actorId, 'campaign.status_' . $newStatus, 'campaign', $campaignId);

        if ($newStatus === 'published' && $c['status'] !== 'published') {
            $full = self::getCampaign($campaignId);
            $vis = $full['visibility'] ?? 'public';
            $link = $vis === 'need_approval'
                ? 'pulseflow://campaign/' . $campaignId
                : 'pulseflow://campaign/' . $campaignId . '/form';
            if ($vis === 'private') {
                foreach ($full['approved_agents'] ?? [] as $ag) {
                    NotificationEngine::notifyUser(
                        (int) $ag['agent_id'],
                        'campaign_published',
                        'Campaign LIVE Now: ' . $c['title'],
                        'Earn ' . number_format((float) $c['commission_amount'], 2) . ' per approved application.',
                        'campaign',
                        $campaignId,
                        $link
                    );
                }
            } else {
                NotificationEngine::notifyRole(
                    'field_agent',
                    'campaign_published',
                    'Campaign LIVE Now: ' . $c['title'],
                    'Earn ' . number_format((float) $c['commission_amount'], 2) . ' per approved application.',
                    'campaign',
                    $campaignId,
                    $link
                );
            }
            NotificationEngine::notifyRole(
                'backend_manager',
                'campaign_published',
                'Campaign LIVE Now: ' . $c['title'],
                'Queue open for incoming applications.',
                'campaign',
                $campaignId,
                '/manager/'
            );
        } elseif (in_array($newStatus, ['paused', 'closed'], true)) {
            NotificationEngine::notifyRole(
                'field_agent',
                'campaign_' . $newStatus,
                'Campaign ' . ucfirst($newStatus) . ': ' . $c['title'],
                'Submissions are currently ' . $newStatus . '.',
                'campaign',
                $campaignId
            );
        }

        return self::getCampaign($campaignId) ?? [];
    }

    public static function duplicateCampaign(int $campaignId, int $actorId): array
    {
        $src = self::getCampaign($campaignId);
        if (!$src) {
            Response::error('Campaign not found.', 404);
        }

        $fields = array_map(static function (array $f): array {
            return [
                'field_key'        => $f['field_key'],
                'label'            => $f['label'],
                'field_type'       => $f['field_type'],
                'is_required'      => $f['is_required'],
                'options'          => $f['options'],
                'validation_rules' => $f['validation_rules'],
                'sort_order'       => $f['sort_order'],
            ];
        }, $src['fields']);

        return self::saveCampaign([
            'title'                   => $src['title'] . ' (Copy)',
            'category'                => $src['category'],
            'description'             => $src['description'],
            'logo_url'                => $src['logo_url'],
            'status'                  => 'draft',
            'visibility'              => $src['visibility'] ?? 'public',
            'commission_amount'       => $src['commission_amount'],
            'duplicate_mobile_scope'  => $src['duplicate_mobile_scope'],
            'requires_admin_approval' => $src['requires_admin_approval'],
            'provider_otp_enabled'    => $src['provider_otp_enabled'],
            'provider_code'           => $src['provider_code'],
            'priority_weight'         => $src['priority_weight'] ?? 1,
            'lock_ttl_seconds'        => $src['lock_ttl_seconds'],
            'stages'                  => $src['stages'],
            'settings'                => $src['settings'],
            'fields'                  => $fields,
            'manager_ids'             => array_column($src['assigned_managers'], 'manager_id'),
        ], $actorId);
    }

    public static function applyForCampaign(int $campaignId, array $agent, string $note = ''): array
    {
        $campaign = self::getCampaign($campaignId);
        if (!$campaign) {
            Response::error('Campaign not found.', 404);
        }
        if ($campaign['status'] !== 'published') {
            Response::error('Campaign is not currently published.', 422);
        }
        if ($campaign['visibility'] === 'private') {
            Response::error('Private campaigns require direct admin invitation.', 403);
        }

        $pdo = Database::pdo();
        $agentId = (int) $agent['id'];
        if ($campaign['visibility'] === 'public' && !empty($campaign['allow_direct_public'])) {
            return ['campaign_id' => $campaignId, 'agent_id' => $agentId, 'status' => 'approved'];
        }

        $existing = $pdo->prepare('SELECT status FROM campaign_agent_access WHERE campaign_id = ? AND agent_id = ? LIMIT 1');
        $existing->execute([$campaignId, $agentId]);
        $cur = $existing->fetchColumn();
        if ($cur === 'approved') {
            return ['campaign_id' => $campaignId, 'agent_id' => $agentId, 'status' => 'approved'];
        }

        $cleanNote = Validator::cleanString($note, 255);
        $pdo->prepare(
            'INSERT INTO campaign_agent_access (campaign_id, agent_id, status, request_note)
             VALUES (?, ?, "pending", ?)
             ON DUPLICATE KEY UPDATE status = "pending", request_note = VALUES(request_note), admin_note = NULL, reviewed_by = NULL, reviewed_at = NULL'
        )->execute([$campaignId, $agentId, $cleanNote !== '' ? $cleanNote : null]);

        NotificationEngine::notifyRole(
            'super_admin',
            'campaign_access_requested',
            'Campaign Access Request: ' . $campaign['title'],
            $agent['full_name'] . ' applied to join campaign.',
            'campaign',
            $campaignId
        );
        Security::auditLog($agentId, 'campaign.access_requested', 'campaign', $campaignId);

        return ['campaign_id' => $campaignId, 'agent_id' => $agentId, 'status' => 'pending'];
    }

    public static function listAccessRequests(?int $campaignId = null, ?string $status = null): array
    {
        $pdo = Database::pdo();
        $where = ' WHERE 1=1';
        $params = [];
        if ($campaignId !== null && $campaignId > 0) {
            $where .= ' AND caa.campaign_id = ?';
            $params[] = $campaignId;
        }
        if ($status !== null && in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $where .= ' AND caa.status = ?';
            $params[] = $status;
        }

        $stmt = $pdo->prepare(
            'SELECT caa.*, c.title AS campaign_title, c.visibility AS campaign_visibility,
                    u.full_name AS agent_name, u.mobile AS agent_mobile,
                    rev.full_name AS reviewer_name
             FROM campaign_agent_access caa
             INNER JOIN campaigns c ON c.id = caa.campaign_id
             INNER JOIN users u ON u.id = caa.agent_id
             LEFT JOIN users rev ON rev.id = caa.reviewed_by'
            . $where . ' ORDER BY FIELD(caa.status, "pending", "approved", "rejected"), caa.created_at DESC LIMIT 300'
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['campaign_id'] = (int) $r['campaign_id'];
            $r['agent_id'] = (int) $r['agent_id'];
        }
        return $rows;
    }

    public static function reviewAgentAccess(int $campaignId, int $agentId, string $decision, int $adminId, string $adminNote = ''): array
    {
        if (!in_array($decision, ['approved', 'rejected', 'pending'], true)) {
            Response::error('Invalid access decision.', 422);
        }

        $pdo = Database::pdo();
        $c = self::getCampaign($campaignId);
        if (!$c) {
            Response::error('Campaign not found.', 404);
        }

        $uStmt = $pdo->prepare('SELECT u.id, u.full_name, r.slug AS role_slug FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1');
        $uStmt->execute([$agentId]);
        $ag = $uStmt->fetch();
        if (!$ag || $ag['role_slug'] !== 'field_agent') {
            Response::error('Valid Field Agent not found.', 404);
        }

        $note = Validator::cleanString($adminNote, 255);
        $pdo->prepare(
            'INSERT INTO campaign_agent_access (campaign_id, agent_id, status, admin_note, reviewed_by, reviewed_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE status = VALUES(status), admin_note = VALUES(admin_note), reviewed_by = VALUES(reviewed_by), reviewed_at = NOW()'
        )->execute([$campaignId, $agentId, $decision, $note !== '' ? $note : null, $adminId]);

        Security::auditLog($adminId, 'campaign.access_' . $decision, 'campaign', $campaignId, ['agent_id' => $agentId]);

        if ($decision === 'approved') {
            NotificationEngine::notifyUser(
                $agentId,
                'campaign_access_approved',
                'Campaign Approved: ' . $c['title'],
                'Tap to open customer registration form.',
                'campaign',
                $campaignId,
                'pulseflow://campaign/' . $campaignId . '/form'
            );
        } elseif ($decision === 'rejected') {
            NotificationEngine::notifyUser(
                $agentId,
                'campaign_access_rejected',
                'Campaign Request Declined: ' . $c['title'],
                $note !== '' ? $note : 'Your request to join this campaign was declined.',
                'campaign',
                $campaignId,
                'pulseflow://campaign/' . $campaignId
            );
        }

        return ['campaign_id' => $campaignId, 'agent_id' => $agentId, 'status' => $decision];
    }

    public static function syncCampaignManagers(PDO $pdo, int $campaignId, array $assignments): void
    {
        $pdo->prepare('DELETE FROM campaign_managers WHERE campaign_id = ?')->execute([$campaignId]);
        if ($assignments === []) {
            return;
        }
        $ins = $pdo->prepare(
            'INSERT INTO campaign_managers
             (campaign_id, manager_id, can_process, can_verify_otp,
              can_view_leads, can_view_customer, can_view_docs, can_chat,
              can_request_otp, can_mark_wrong_otp, can_update_status, can_complete,
              can_push_admin_review, can_direct_approve, can_approve_with_credit, can_reject, can_hold)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
              can_process = VALUES(can_process),
              can_verify_otp = VALUES(can_verify_otp),
              can_view_leads = VALUES(can_view_leads),
              can_view_customer = VALUES(can_view_customer),
              can_view_docs = VALUES(can_view_docs),
              can_chat = VALUES(can_chat),
              can_request_otp = VALUES(can_request_otp),
              can_mark_wrong_otp = VALUES(can_mark_wrong_otp),
              can_update_status = VALUES(can_update_status),
              can_complete = VALUES(can_complete),
              can_push_admin_review = VALUES(can_push_admin_review),
              can_direct_approve = VALUES(can_direct_approve),
              can_approve_with_credit = VALUES(can_approve_with_credit),
              can_reject = VALUES(can_reject),
              can_hold = VALUES(can_hold)'
        );
        $seen = [];
        foreach ($assignments as $item) {
            $mId = is_array($item) ? (int) ($item['manager_id'] ?? $item['id'] ?? 0) : (int) $item;
            if ($mId <= 0 || isset($seen[$mId])) {
                continue;
            }
            $seen[$mId] = true;
            $cfg = is_array($item) ? $item : [];
            $b = static fn(string $k, int $def): int => array_key_exists($k, $cfg) ? (!empty($cfg[$k]) ? 1 : 0) : $def;
            $ins->execute([
                $campaignId,
                $mId,
                $b('can_update_status', 1),
                $b('can_request_otp', 1),
                $b('can_view_leads', 1),
                $b('can_view_customer', 1),
                $b('can_view_docs', 1),
                $b('can_chat', 1),
                $b('can_request_otp', 1),
                $b('can_mark_wrong_otp', 1),
                $b('can_update_status', 1),
                $b('can_complete', 1),
                $b('can_push_admin_review', 1),
                $b('can_direct_approve', 0),
                $b('can_approve_with_credit', 0),
                $b('can_reject', 1),
                $b('can_hold', 1),
            ]);
        }
        if ($seen !== []) {
            NotificationEngine::notifyUsers(
                array_keys($seen),
                'campaign_assigned',
                'Campaign Assigned to You',
                'Admin assigned or updated your campaign processing permissions.',
                'campaign',
                $campaignId,
                '/manager/'
            );
        }
    }
}
