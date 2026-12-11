<?php
declare(strict_types=1);

class CampaignEngine
{
    public static function listCampaigns(array $user, bool $onlyLive = false): array
    {
        $pdo = Database::pdo();
        $params = [];
        $where = ' WHERE 1=1';

        if ($onlyLive || $user['role_slug'] === 'field_agent') {
            $where .= ' AND c.status = "published"
                        AND (c.starts_at IS NULL OR c.starts_at <= NOW())
                        AND (c.ends_at IS NULL OR c.ends_at >= NOW())';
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
                       (SELECT COUNT(*) FROM applications a WHERE a.campaign_id = c.id AND a.status = "Approved") AS approved_count
                FROM campaigns c' . $where . ' ORDER BY c.created_at DESC, c.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['commission_amount'] = (float) $row['commission_amount'];
            $row['priority_weight'] = (int) ($row['priority_weight'] ?? 1);
            $row['requires_admin_approval'] = (bool) $row['requires_admin_approval'];
            $row['provider_otp_enabled'] = (bool) $row['provider_otp_enabled'];
            $row['lock_ttl_seconds'] = (int) $row['lock_ttl_seconds'];
            $row['stages'] = json_decode((string) $row['stages_json'], true) ?: [];
            $row['settings'] = json_decode((string) ($row['settings_json'] ?? '{}'), true) ?: [];
            $row['fields'] = FormEngine::getCampaignFields((int) $row['id']);
            $row['assigned_managers'] = self::getCampaignManagers((int) $row['id']);
        }
        return $rows;
    }

    public static function getCampaign(int $campaignId): ?array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM campaigns WHERE id = ? LIMIT 1');
        $stmt->execute([$campaignId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['commission_amount'] = (float) $row['commission_amount'];
        $row['priority_weight'] = (int) ($row['priority_weight'] ?? 1);
        $row['requires_admin_approval'] = (bool) $row['requires_admin_approval'];
        $row['provider_otp_enabled'] = (bool) $row['provider_otp_enabled'];
        $row['lock_ttl_seconds'] = (int) $row['lock_ttl_seconds'];
        $row['stages'] = json_decode((string) $row['stages_json'], true) ?: [];
        $row['settings'] = json_decode((string) ($row['settings_json'] ?? '{}'), true) ?: [];
        $row['fields'] = FormEngine::getCampaignFields($campaignId);
        $row['assigned_managers'] = self::getCampaignManagers($campaignId);
        return $row;
    }

    public static function getCampaignManagers(int $campaignId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT cm.manager_id, cm.can_process, cm.can_verify_otp, u.full_name, u.email
             FROM campaign_managers cm
             INNER JOIN users u ON u.id = cm.manager_id
             WHERE cm.campaign_id = ?'
        );
        $stmt->execute([$campaignId]);
        return $stmt->fetchAll();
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

        return Database::transaction(function (PDO $pdo) use (
            $id, $title, $category, $description, $logoUrl, $status, $commission, $dupScope,
            $requiresApproval, $providerOtp, $providerCode, $priorityWeight, $lockTtl, $startsAt, $endsAt,
            $stages, $settings, $cleanFields, $managerIds, $actorId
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
                     SET title = ?, category = ?, description = ?, logo_url = ?, status = ?,
                         commission_amount = ?, duplicate_mobile_scope = ?, requires_admin_approval = ?,
                         provider_otp_enabled = ?, provider_code = ?, priority_weight = ?, lock_ttl_seconds = ?,
                         starts_at = ?, ends_at = ?, stages_json = ?, settings_json = ?
                     WHERE id = ?'
                );
                $upd->execute([
                    $title, $category, $description, $logoUrl !== '' ? $logoUrl : null, $status,
                    $commission, $dupScope, $requiresApproval ? 1 : 0, $providerOtp ? 1 : 0,
                    $providerCode !== '' ? $providerCode : null, $priorityWeight, $lockTtl, $startsAt, $endsAt,
                    json_encode(array_values($stages)), json_encode($settings), $id,
                ]);
                $campaignId = $id;
            } else {
                $slug = Validator::slugify($title) . '-' . bin2hex(random_bytes(3));
                $ins = $pdo->prepare(
                    'INSERT INTO campaigns
                     (title, slug, category, description, logo_url, status, commission_amount,
                      duplicate_mobile_scope, requires_admin_approval, provider_otp_enabled, provider_code,
                      priority_weight, lock_ttl_seconds, starts_at, ends_at, stages_json, settings_json, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $title, $slug, $category, $description, $logoUrl !== '' ? $logoUrl : null, $status,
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

            // Replace campaign manager scope
            $pdo->prepare('DELETE FROM campaign_managers WHERE campaign_id = ?')->execute([$campaignId]);
            if ($managerIds !== []) {
                $mIns = $pdo->prepare('INSERT IGNORE INTO campaign_managers (campaign_id, manager_id) VALUES (?, ?)');
                foreach (array_unique($managerIds) as $mId) {
                    if ($mId > 0) {
                        $mIns->execute([$campaignId, $mId]);
                    }
                }
            }

            Security::auditLog($actorId, $id > 0 ? 'campaign.updated' : 'campaign.created', 'campaign', $campaignId, ['status' => $status]);

            if ($status === 'published' && $oldStatus !== 'published') {
                NotificationEngine::notifyRole(
                    'field_agent',
                    'campaign_published',
                    'New Campaign Live: ' . $title,
                    'Commission: ' . number_format($commission, 2),
                    'campaign',
                    $campaignId,
                    'pulseflow://campaign/' . $campaignId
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
            NotificationEngine::notifyRole(
                'field_agent',
                'campaign_published',
                'Campaign Published: ' . $c['title'],
                'Earn ' . number_format((float) $c['commission_amount'], 2) . ' per approved application.',
                'campaign',
                $campaignId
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
}
