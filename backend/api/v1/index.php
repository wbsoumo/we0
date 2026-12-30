<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/env.php';
require_once dirname(__DIR__, 2) . '/core/Database.php';
require_once dirname(__DIR__, 2) . '/core/Response.php';
require_once dirname(__DIR__, 2) . '/core/Security.php';
require_once dirname(__DIR__, 2) . '/core/Validator.php';
require_once dirname(__DIR__, 2) . '/core/FileStorage.php';
require_once dirname(__DIR__, 2) . '/core/XlsxExporter.php';
require_once dirname(__DIR__, 2) . '/engines/AuthEngine.php';
require_once dirname(__DIR__, 2) . '/engines/CampaignEngine.php';
require_once dirname(__DIR__, 2) . '/engines/FormEngine.php';
require_once dirname(__DIR__, 2) . '/engines/QueueEngine.php';
require_once dirname(__DIR__, 2) . '/engines/ProcessingEngine.php';
require_once dirname(__DIR__, 2) . '/engines/WalletEngine.php';
require_once dirname(__DIR__, 2) . '/engines/NotificationEngine.php';
require_once dirname(__DIR__, 2) . '/engines/ReportEngine.php';

function getRequestInput(): array
{
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $raw = trim((string) file_get_contents('php://input'));
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            Response::error('Malformed JSON request body.', 400);
        }
        return $decoded;
    }
    return $_POST;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && function_exists('set_time_limit')) {
    @set_time_limit(90);
}
$route = trim((string) ($_GET['route'] ?? ''), '/');
$segments = $route === '' ? [] : explode('/', $route);
$resource = $segments[0] ?? '';
$rawSeg1 = $segments[1] ?? '';
$idSeg = ($rawSeg1 !== '' && ctype_digit($rawSeg1) && (int) $rawSeg1 > 0) ? (int) $rawSeg1 : null;
$subAction = $segments[2] ?? $rawSeg1;

$isDocumentsStage = $resource === 'documents' && $rawSeg1 === 'stage';
if (!$isDocumentsStage && $rawSeg1 !== '' && $idSeg === null && in_array($resource, ['campaigns', 'managers', 'agents', 'roles', 'applications', 'documents', 'withdrawals', 'notification-groups'], true)) {
    Response::error('Invalid resource ID.', 400);
}

try {
    // ------------------------------------------------------------------
    // Health
    // ------------------------------------------------------------------
    if ($resource === 'health' && $method === 'GET') {
        $pdo = Database::pdo();
        $pdo->query('SELECT 1');
        $cfgStmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('min_app_version','latest_app_version','force_app_update')");
        $cfgMap = [];
        foreach ($cfgStmt->fetchAll() as $sr) {
            $cfgMap[$sr['setting_key']] = $sr['setting_value'];
        }
        Response::success([
            'status'      => 'healthy',
            'timestamp'   => gmdate('c'),
            'app_version' => [
                'min_version'    => $cfgMap['min_app_version'] ?? '1.0.0',
                'latest_version' => $cfgMap['latest_app_version'] ?? '1.0.0',
                'force_update'   => ($cfgMap['force_app_update'] ?? '0') === '1',
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Authentication
    // ------------------------------------------------------------------
    if ($resource === 'auth') {
        $authAction = $segments[1] ?? '';

        if ($authAction === 'login' && $method === 'POST') {
            Security::requireCsrfForPublicPost();
            $in = getRequestInput();
            $res = AuthEngine::loginWithPassword(
                (string) ($in['identifier'] ?? $in['email'] ?? $in['mobile'] ?? ''),
                (string) ($in['password'] ?? ''),
                ($in['device_type'] ?? 'web') === 'android' ? 'android' : 'web'
            );
            Response::success($res, 'Login successful.');
        }

        if ($authAction === 'otp' && ($segments[2] ?? '') === 'request' && $method === 'POST') {
            $in = getRequestInput();
            $identifier = (string) ($in['identifier'] ?? $in['agent_id'] ?? $in['mobile'] ?? '');
            $res = AuthEngine::requestAgentOtp($identifier);
            Response::success($res, 'OTP sent successfully.');
        }

        if ($authAction === 'otp' && ($segments[2] ?? '') === 'verify' && $method === 'POST') {
            $in = getRequestInput();
            $identifier = (string) ($in['identifier'] ?? $in['agent_id'] ?? $in['mobile'] ?? '');
            $res = AuthEngine::verifyAgentOtp(
                $identifier,
                (string) ($in['otp'] ?? ''),
                isset($in['fcm_token']) ? (string) $in['fcm_token'] : null,
                isset($in['device_uuid']) ? (string) $in['device_uuid'] : null,
                isset($in['platform']) ? (string) $in['platform'] : 'android',
                isset($in['app_version']) ? (string) $in['app_version'] : null
            );
            Response::success($res, 'OTP verified.');
        }

        if ($authAction === 'logout' && $method === 'POST') {
            $user = Security::requireAuth();
            $in = getRequestInput();
            AuthEngine::logout($user, isset($in['device_uuid']) ? (string) $in['device_uuid'] : null);
            Response::success([], 'Logged out.');
        }

        if ($authAction === 'me' && $method === 'GET') {
            $user = Security::requireAuth();
            Response::success([
                'user'       => AuthEngine::sanitizeUser($user),
                'csrf_token' => Security::getCsrfToken(),
            ]);
        }

        if ($authAction === 'profile' && $method === 'POST') {
            $user = Security::requireAuth();
            $in = getRequestInput();
            $fullName = Validator::cleanString($in['full_name'] ?? $user['full_name'], 120);
            $email = Validator::validateEmail($in['email'] ?? $user['email']);
            $fcm = isset($in['fcm_token']) ? Validator::cleanString((string) $in['fcm_token'], 255) : null;

            $pdo = Database::pdo();
            if ($fcm !== null) {
                $pdo->prepare('UPDATE users SET full_name = ?, email = ?, fcm_token = ? WHERE id = ?')
                    ->execute([$fullName, $email, $fcm !== '' ? $fcm : null, (int) $user['id']]);
            } else {
                $pdo->prepare('UPDATE users SET full_name = ?, email = ? WHERE id = ?')
                    ->execute([$fullName, $email, (int) $user['id']]);
            }
            $updated = Security::currentUser();
            Response::success(['user' => AuthEngine::sanitizeUser($updated ?? $user)], 'Profile updated.');
        }
    }

    // ------------------------------------------------------------------
    // Dashboards & Reports
    // ------------------------------------------------------------------
    if ($resource === 'dashboard' && $method === 'GET') {
        $user = Security::requireAuth();
        Security::closeSessionIfOpen();
        if ($user['role_slug'] === 'super_admin') {
            Response::success(ReportEngine::adminDashboard());
        } elseif ($user['role_slug'] === 'backend_manager') {
            Response::success(ReportEngine::managerDashboard((int) $user['id']));
        } else {
            Response::success(ReportEngine::agentDashboard((int) $user['id']));
        }
    }

    // ------------------------------------------------------------------
    // Campaigns & Dynamic Builder
    // ------------------------------------------------------------------
    if ($resource === 'campaigns') {
        if ($method === 'GET' && $idSeg === null) {
            $user = Security::requireAuth();
            $onlyLive = !empty($_GET['live']);
            Response::success(['campaigns' => CampaignEngine::listCampaigns($user, $onlyLive)]);
        }

        if ($method === 'GET' && $idSeg !== null) {
            $user = Security::requireAuth();
            $c = CampaignEngine::getCampaign($idSeg, $user);
            if (!$c) {
                Response::error('Campaign not found.', 404);
            }
            if ($user['role_slug'] === 'field_agent') {
                if ($c['status'] !== 'published') {
                    Response::error('Campaign is not currently live.', 403);
                }
                if (($c['visibility'] ?? 'public') === 'private' && ($c['agent_access_status'] ?? 'none') !== 'approved') {
                    Response::error('This private campaign is invite-only.', 403);
                }
            }
            if ($user['role_slug'] === 'backend_manager') {
                $perms = ProcessingEngine::getManagerCampaignPermissions(Database::pdo(), $idSeg, $user);
                if (empty($perms['can_view_leads'])) {
                    Response::error('Access denied: you are not assigned to this campaign.', 403);
                }
            }
            Response::success(['campaign' => $c]);
        }

        if ($method === 'POST' && $idSeg === null) {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $campaign = CampaignEngine::saveCampaign($in, (int) $admin['id']);
            Response::success(['campaign' => $campaign], 'Campaign saved.', !empty($in['id']) ? 200 : 201);
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'status') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $campaign = CampaignEngine::changeStatus($idSeg, (string) ($in['status'] ?? ''), (int) $admin['id']);
            Response::success(['campaign' => $campaign], 'Campaign status updated.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'duplicate') {
            $admin = Security::requireAuth(['super_admin']);
            $campaign = CampaignEngine::duplicateCampaign($idSeg, (int) $admin['id']);
            Response::success(['campaign' => $campaign], 'Campaign duplicated.', 201);
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'managers') {
            $admin = Security::requireAuth(['super_admin']);
            if (!CampaignEngine::getCampaign($idSeg)) {
                Response::error('Campaign not found.', 404);
            }
            $in = getRequestInput();
            $assignments = is_array($in['manager_assignments'] ?? null) ? $in['manager_assignments'] : [];
            $restrictManagers = isset($in['restrict_managers']) ? !empty($in['restrict_managers']) : true;
            Database::transaction(static function (PDO $pdo) use ($idSeg, $assignments, $restrictManagers, $admin): void {
                CampaignEngine::setCampaignRestrictManagers($pdo, $idSeg, $restrictManagers || $assignments !== []);
                CampaignEngine::syncCampaignManagers($pdo, $idSeg, $assignments);
                Security::auditLog((int) $admin['id'], 'campaign.managers_updated', 'campaign', $idSeg);
            });
            Response::success(['campaign' => CampaignEngine::getCampaign($idSeg)], 'Project manager permissions updated.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'agents') {
            $admin = Security::requireAuth(['super_admin']);
            $c = CampaignEngine::getCampaign($idSeg);
            if (!$c) {
                Response::error('Campaign not found.', 404);
            }
            $in = getRequestInput();
            $agentIds = is_array($in['approved_agent_ids'] ?? null) ? $in['approved_agent_ids'] : [];
            $replaceAll = !isset($in['replace_all']) || !empty($in['replace_all']);
            Database::transaction(static function (PDO $pdo) use ($idSeg, $agentIds, $replaceAll, $admin): void {
                CampaignEngine::syncCampaignApprovedAgents($pdo, $idSeg, $agentIds, (int) $admin['id'], $replaceAll);
                Security::auditLog((int) $admin['id'], 'campaign.agents_updated', 'campaign', $idSeg, ['count' => count($agentIds)]);
            });
            Response::success(['campaign' => CampaignEngine::getCampaign($idSeg)], 'Campaign approved agents updated.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'apply') {
            $agent = Security::requireAuth(['field_agent']);
            Security::requireRolePermission($agent, 'campaigns.request_access');
            $in = getRequestInput();
            $res = CampaignEngine::applyForCampaign($idSeg, $agent, (string) ($in['note'] ?? ''));
            Response::success(['access' => $res], 'Application to join campaign submitted.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'access') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $agentId = (int) ($in['agent_id'] ?? 0);
            $decision = (string) ($in['decision'] ?? '');
            $note = (string) ($in['note'] ?? '');
            if ($agentId <= 0) {
                Response::error('agent_id is required.', 422);
            }
            $res = CampaignEngine::reviewAgentAccess($idSeg, $agentId, $decision, (int) $admin['id'], $note);
            Response::success(['access' => $res], 'Agent campaign access updated.');
        }
    }

    if ($resource === 'campaign-access' && $method === 'GET') {
        Security::requireAuth(['super_admin']);
        $campaignId = isset($_GET['campaign_id']) ? (int) $_GET['campaign_id'] : null;
        $statusFilter = isset($_GET['status']) ? trim((string) $_GET['status']) : null;
        Response::success(['requests' => CampaignEngine::listAccessRequests($campaignId, $statusFilter)]);
    }

    // ------------------------------------------------------------------
    // Users & RBAC (Super Admin) & Manager Reports
    // ------------------------------------------------------------------
    if ($resource === 'managers' && $idSeg !== null) {
        if ($method === 'GET' && $subAction === 'report') {
            $user = Security::requireAuth(['super_admin', 'backend_manager']);
            if ($user['role_slug'] === 'backend_manager') {
                Security::requireRolePermission($user, 'reports.own');
                if ((int) $user['id'] !== $idSeg) {
                    Response::error('Access denied.', 403);
                }
            }
            Response::success(['report' => ReportEngine::managerDetailReport($idSeg)]);
        }
        if ($method === 'POST' && $subAction === 'targets') {
            $admin = Security::requireAuth(['super_admin']);
            ReportEngine::managerDetailReport($idSeg); // verifies manager exists (404 if not)
            $in = getRequestInput();
            $daily = max(0, min(10000, (int) ($in['daily_target'] ?? 10)));
            $monthly = max(0, min(100000, (int) ($in['monthly_target'] ?? 200)));
            $maxActive = max(1, min(100, (int) ($in['max_active_leads'] ?? 5)));
            $pdo = Database::pdo();
            $upd = $pdo->prepare('UPDATE users SET daily_target = ?, monthly_target = ?, max_active_leads = ? WHERE id = ?');
            $upd->execute([$daily, $monthly, $maxActive, $idSeg]);
            Security::auditLog((int) $admin['id'], 'manager.targets_updated', 'user', $idSeg, [
                'daily_target' => $daily,
                'monthly_target' => $monthly,
                'max_active_leads' => $maxActive,
            ]);
            Response::success(['report' => ReportEngine::managerDetailReport($idSeg)], 'Manager targets updated.');
        }
    }

    if ($resource === 'agents' && $idSeg !== null && $method === 'GET' && $subAction === 'report') {
        Security::requireAuth(['super_admin']);
        Response::success(['report' => ReportEngine::agentDetailReport($idSeg)]);
    }

    if ($resource === 'reports' && $method === 'GET') {
        Security::requireAuth(['super_admin']);
        Security::closeSessionIfOpen();
        $filters = [
            'campaign_id' => $_GET['campaign_id'] ?? null,
            'date_from'   => $_GET['date_from'] ?? null,
            'date_to'     => $_GET['date_to'] ?? null,
            'time_from'   => $_GET['time_from'] ?? null,
            'time_to'     => $_GET['time_to'] ?? null,
            'status'      => $_GET['status'] ?? null,
            'search'      => $_GET['search'] ?? null,
            'sub_search'  => $_GET['sub_search'] ?? null,
            'group_by'    => $_GET['group_by'] ?? 'daily',
        ];
        if (($segments[1] ?? '') === 'agent' && !empty($segments[2]) && ctype_digit((string) $segments[2])) {
            Response::success(['report' => ReportEngine::filteredAgentDetailReport((int) $segments[2], $filters)]);
        }
        $type = in_array(($_GET['type'] ?? 'agents'), ['agents', 'managers', 'overall', 'campaigns'], true)
            ? (string) $_GET['type']
            : 'agents';
        if (($segments[1] ?? '') === 'sub') {
            $subType = trim((string) ($_GET['sub_type'] ?? ''));
            Response::success(['sub_report' => ReportEngine::generateSubReport($type, $subType, $filters)]);
        }
        Response::success([
            'report'      => ReportEngine::generateReport($type, $filters),
            'sub_options' => ReportEngine::subReportMap()[$type] ?? [],
        ]);
    }

    if ($resource === 'reports' && ($segments[1] ?? '') === 'export' && ($method === 'POST' || $method === 'GET')) {
        Security::requireAuth(['super_admin']);
        Security::closeSessionIfOpen();
        $in = $method === 'POST' ? getRequestInput() : $_GET;
        $format = (string) ($in['format'] ?? 'xlsx');
        $scope = (string) ($in['scope'] ?? 'main');
        $type = (string) ($in['type'] ?? 'agents');
        $subType = (string) ($in['sub_type'] ?? '');
        $columns = is_array($in['columns'] ?? null) ? $in['columns'] : [];
        $filtersRaw = is_array($in['filters'] ?? null) ? $in['filters'] : $in;
        $filters = [
            'campaign_id' => $filtersRaw['campaign_id'] ?? null,
            'date_from'   => $filtersRaw['date_from'] ?? null,
            'date_to'     => $filtersRaw['date_to'] ?? null,
            'time_from'   => $filtersRaw['time_from'] ?? null,
            'time_to'     => $filtersRaw['time_to'] ?? null,
            'status'      => $filtersRaw['status'] ?? null,
            'search'      => $filtersRaw['search'] ?? null,
            'sub_search'  => $filtersRaw['sub_search'] ?? null,
            'group_by'    => $filtersRaw['group_by'] ?? 'daily',
        ];
        ReportEngine::exportReport($format, $scope, $type, $subType, $filters, $columns);
    }

    if ($resource === 'users') {
        $admin = Security::requireAuth(['super_admin']);
        if ($idSeg !== null && $subAction === 'campaign-access') {
            if ($method === 'GET') {
                Response::success(CampaignEngine::getUserCampaignAccessSummary($idSeg));
            }
            if ($method === 'POST') {
                $in = getRequestInput();
                $campaignIds = is_array($in['campaign_ids'] ?? null) ? $in['campaign_ids'] : [];
                $preset = (string) ($in['manager_preset'] ?? 'processing');
                Response::success(
                    CampaignEngine::syncUserCampaignAccess($idSeg, $campaignIds, (int) $admin['id'], $preset),
                    'User campaign access updated.'
                );
            }
        }
        if ($method === 'GET') {
            Security::closeSessionIfOpen();
            $role = isset($_GET['role']) ? trim((string) $_GET['role']) : null;
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 300;
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $offset = ($page - 1) * max(1, min(1000, $limit));
            Response::success(['users' => AuthEngine::listUsers($role, $limit, $offset)]);
        }
        if ($method === 'POST') {
            $in = getRequestInput();
            $res = AuthEngine::createOrUpdateUser($in, (int) $admin['id']);
            Response::success($res, !empty($in['id']) ? 'User updated.' : 'User created.', !empty($in['id']) ? 200 : 201);
        }
    }

    if ($resource === 'roles') {
        $admin = Security::requireAuth(['super_admin']);
        $pdo = Database::pdo();
        $roleCatalog = [
            'backend_manager' => [
                'campaigns.view'       => 'View Assigned Campaigns',
                'queue.claim'          => 'Claim Leads from Queue',
                'applications.process' => 'Process Assigned Leads & Take Final Actions',
                'otp.initiate'         => 'Request & Verify Customer OTPs',
                'notes.create'         => 'Chat with Agents & Internal Remarks',
                'reports.own'          => 'View Own Processing Reports',
            ],
            'field_agent' => [
                'campaigns.view_live'      => 'Browse Live & Approved Campaigns',
                'campaigns.request_access' => 'Request Access to Approval Offers',
                'applications.submit'      => 'Submit Customer Leads & Drafts',
                'applications.view_own'    => 'View Own Lead History & Chat',
                'wallet.view_own'          => 'View Wallet Balance & Transactions',
                'withdrawals.request'      => 'Request Wallet Withdrawals',
                'notifications.view_own'   => 'Receive Live Notifications & Alerts',
            ],
        ];
        if ($method === 'GET') {
            Security::closeSessionIfOpen();
            $roles = $pdo->query('SELECT * FROM roles ORDER BY id ASC')->fetchAll();
            foreach ($roles as &$r) {
                $r['permissions'] = json_decode((string) $r['permissions_json'], true) ?: [];
                $r['locked'] = ($r['slug'] === 'super_admin');
                $r['available_permissions'] = $roleCatalog[$r['slug']] ?? [];
            }
            Response::success(['roles' => $roles]);
        }
        if ($method === 'POST' && $idSeg !== null) {
            $chkRole = $pdo->prepare('SELECT id, slug, name FROM roles WHERE id = ? LIMIT 1');
            $chkRole->execute([$idSeg]);
            $roleRow = $chkRole->fetch();
            if (!$roleRow) {
                Response::error('Role not found.', 404);
            }
            $slug = (string) $roleRow['slug'];
            if ($slug === 'super_admin') {
                Response::error('Super Admin permissions are permanently locked and cannot be modified.', 403);
            }
            $allowedKeys = array_keys($roleCatalog[$slug] ?? []);
            $in = getRequestInput();
            $rawPerms = is_array($in['permissions'] ?? null) ? $in['permissions'] : [];
            $perms = array_values(array_unique(array_intersect(
                array_map(static fn($p): string => trim((string) $p), $rawPerms),
                $allowedKeys
            )));
            $pdo->prepare('UPDATE roles SET permissions_json = ? WHERE id = ?')->execute([json_encode($perms), $idSeg]);
            Security::auditLog((int) $admin['id'], 'role.permissions_updated', 'role', $idSeg, ['slug' => $slug, 'permissions' => $perms]);
            Response::success(['permissions' => $perms], 'Role permissions updated.');
        }
    }

    // ------------------------------------------------------------------
    // Device Tokens (FCM HTTP v1) & Manager Heartbeat
    // ------------------------------------------------------------------
    if ($resource === 'devices' && ($segments[1] ?? '') === 'register' && $method === 'POST') {
        $user = Security::requireAuth();
        $in = getRequestInput();
        $deviceUuid = Validator::cleanString((string) ($in['device_uuid'] ?? ''), 128);
        $fcmToken = Validator::cleanString((string) ($in['fcm_token'] ?? ''), 512);
        $platform = in_array(($in['platform'] ?? 'android'), ['android', 'ios', 'web'], true) ? (string) $in['platform'] : 'android';
        $appVersion = isset($in['app_version']) ? Validator::cleanString((string) $in['app_version'], 32) : null;
        if ($deviceUuid === '' || $fcmToken === '') {
            Response::error('device_uuid and fcm_token are required.', 422);
        }
        AuthEngine::registerDeviceToken((int) $user['id'], $deviceUuid, $platform, $fcmToken, $appVersion);
        Response::success(['registered' => true], 'Device token registered.');
    }

    if ($resource === 'manager' && ($segments[1] ?? '') === 'heartbeat' && $method === 'POST') {
        $manager = Security::requireAuth(['backend_manager', 'super_admin']);
        $in = getRequestInput();
        $availability = isset($in['availability_status']) ? (string) $in['availability_status'] : null;
        $res = AuthEngine::heartbeat($manager, $availability);
        Response::success($res, 'Heartbeat recorded.');
    }

    if ($resource === 'manager' && ($segments[1] ?? '') === 'check-in' && $method === 'POST') {
        $manager = Security::requireAuth(['backend_manager']);
        $res = AuthEngine::checkInManager($manager);
        Response::success($res, 'Checked in for today. You are now Online.');
    }

    if ($resource === 'manager' && ($segments[1] ?? '') === 'check-out' && $method === 'POST') {
        $manager = Security::requireAuth(['backend_manager']);
        $res = AuthEngine::checkOutManager($manager);
        Response::success($res, 'Checked out for today. Availability set Offline.');
    }

    // ------------------------------------------------------------------
    // Live Queue
    // ------------------------------------------------------------------
    if ($resource === 'queue') {
        if ($method === 'GET' && ($segments[1] ?? '') === '') {
            $user = Security::requireAuth();
            Security::closeSessionIfOpen();
            $campaignId = isset($_GET['campaign_id']) ? (int) $_GET['campaign_id'] : null;
            $queue = QueueEngine::getLiveQueue($user, $campaignId);
            $analytics = in_array($user['role_slug'], ['super_admin', 'backend_manager'], true)
                ? QueueEngine::getQueueAnalytics($campaignId)
                : null;
            $basePollStmt = Database::pdo()->prepare('SELECT setting_value FROM system_settings WHERE setting_key = "queue_poll_interval_seconds" LIMIT 1');
            $basePollStmt->execute();
            $basePoll = max(3, min(15, (int) ($basePollStmt->fetchColumn() ?: (env('POLL_INTERVAL_SECONDS', '5') ?: 5))));
            $adaptivePoll = $queue === [] ? max($basePoll, 5) : $basePoll;
            $syncToken = $analytics['sync_token'] ?? hash('sha256', json_encode(array_map(
                static fn($r) => [$r['id'], $r['status'], $r['lock_version'] ?? 1, $r['queue_position'] ?? 0],
                $queue
            )));
            Response::success([
                'queue'         => $queue,
                'analytics'     => $analytics,
                'sync_token'    => $syncToken,
                'poll_interval' => $adaptivePoll,
            ]);
        }
        if ($method === 'GET' && ($segments[1] ?? '') === 'analytics') {
            Security::requireAuth(['backend_manager', 'super_admin']);
            $campaignId = isset($_GET['campaign_id']) ? (int) $_GET['campaign_id'] : null;
            Response::success(['analytics' => QueueEngine::getQueueAnalytics($campaignId)]);
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'claim') {
            $manager = Security::requireAuth(['backend_manager', 'super_admin']);
            Security::requireRolePermission($manager, 'queue.claim');
            $in = getRequestInput();
            $appId = !empty($in['application_id']) ? (int) $in['application_id'] : null;
            $campaignId = !empty($in['campaign_id']) ? (int) $in['campaign_id'] : null;
            $expectedVer = !empty($in['lock_version']) ? (int) $in['lock_version'] : null;
            $app = QueueEngine::claimApplication($manager, $appId, $campaignId, $expectedVer);
            Response::success(['application' => $app], 'Application claimed.');
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'assign') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $appId = (int) ($in['application_id'] ?? 0);
            $managerId = (int) ($in['manager_id'] ?? 0);
            if ($appId <= 0 || $managerId <= 0) {
                Response::error('application_id and manager_id are required.', 422);
            }
            $app = QueueEngine::assignApplication($appId, $managerId, $admin);
            Response::success(['application' => $app], 'Application assigned to manager.');
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'auto-assign') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $campaignId = !empty($in['campaign_id']) ? (int) $in['campaign_id'] : null;
            $assigned = QueueEngine::autoAssignQueuedApplications($campaignId, true);
            Security::auditLog((int) $admin['id'], 'queue.manual_auto_assign', 'queue', $campaignId, ['assigned' => $assigned]);
            Response::success([
                'assigned_count' => $assigned,
                'analytics'      => QueueEngine::getQueueAnalytics($campaignId),
            ], $assigned . ' lead(s) auto-assigned.');
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'release-expired') {
            $admin = Security::requireAuth(['super_admin']);
            $released = QueueEngine::releaseExpiredLocks();
            Security::auditLog((int) $admin['id'], 'queue.manual_release_expired', 'queue', null, ['released' => $released]);
            Response::success(['released_count' => $released], $released . ' expired lock(s) released.');
        }
    }

    // ------------------------------------------------------------------
    // Applications & Processing
    // ------------------------------------------------------------------
    if ($resource === 'applications') {
        if ($method === 'GET' && $idSeg === null) {
            $user = Security::requireAuth();
            Security::closeSessionIfOpen();
            $apps = ProcessingEngine::listApplications($user, [
                'status'         => $_GET['status'] ?? null,
                'dispute_status' => $_GET['dispute_status'] ?? null,
                'campaign_id'    => $_GET['campaign_id'] ?? null,
                'mine'           => $_GET['mine'] ?? null,
                'search'         => $_GET['search'] ?? null,
                'page'           => $_GET['page'] ?? 1,
                'limit'          => $_GET['limit'] ?? 200,
            ]);
            Response::success(['applications' => $apps]);
        }

        if ($method === 'POST' && $idSeg === null) {
            $agent = Security::requireAuth(['field_agent', 'super_admin']);
            Security::requireRolePermission($agent, 'applications.submit');
            Security::checkRateLimit('app_submit', (string) $agent['id'], 30, 60);
            $in = getRequestInput();
            $campaignId = (int) ($in['campaign_id'] ?? 0);
            if ($campaignId <= 0) {
                Response::error('campaign_id is required.', 422);
            }
            $app = QueueEngine::submitApplication($agent, $campaignId, $in, $_FILES);
            Response::success(
                ['application' => $app],
                ($app['status'] ?? '') === 'Draft' ? 'Lead saved as Draft.' : 'Application submitted to queue.',
                201
            );
        }

        if (in_array($method, ['PUT', 'POST'], true) && $idSeg !== null && $subAction === 'draft') {
            $agent = Security::requireAuth(['field_agent', 'super_admin']);
            $in = getRequestInput();
            $app = QueueEngine::updateDraftApplication($idSeg, $agent, $in, $_FILES);
            Response::success(['application' => $app], 'Draft lead updated.');
        }

        if ($method === 'DELETE' && $idSeg !== null && ($segments[2] ?? '') === '') {
            $agent = Security::requireAuth(['field_agent', 'super_admin']);
            QueueEngine::deleteDraftApplication($idSeg, $agent);
            Response::success([], 'Draft lead deleted.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'submit-draft') {
            $agent = Security::requireAuth(['field_agent', 'super_admin']);
            Security::requireRolePermission($agent, 'applications.submit');
            $app = QueueEngine::launchDraftApplication($idSeg, $agent);
            Response::success(['application' => $app], 'Draft lead sent to queue.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'resubmit-documents') {
            $agent = Security::requireAuth(['field_agent', 'super_admin']);
            Security::requireRolePermission($agent, 'applications.submit');
            $in = getRequestInput();
            $app = ProcessingEngine::resubmitDocuments($idSeg, $agent, $in, $_FILES);
            Response::success(['application' => $app], 'Documents submitted for re-verification.');
        }

        if ($method === 'GET' && $idSeg !== null && ($segments[2] ?? '') === '') {
            $user = Security::requireAuth();
            Response::success([
                'application' => ProcessingEngine::getApplicationDetail($idSeg, $user, !empty($_GET['mark_read'])),
            ]);
        }

        if ($method === 'POST' && $idSeg !== null && ($segments[2] ?? '') === 'chat' && ($segments[3] ?? '') === 'read') {
            $user = Security::requireAuth();
            Response::success(['application' => ProcessingEngine::markChatRead($idSeg, $user)], 'Chat marked read.');
        }

        if ($method === 'POST' && $idSeg !== null && ($segments[2] ?? '') === 'chat' && ($segments[3] ?? '') === 'upload') {
            $user = Security::requireAuth();
            if ($user['role_slug'] === 'backend_manager') {
                Security::requireRolePermission($user, 'notes.create');
            }
            $in = getRequestInput();
            $doc = ProcessingEngine::uploadChatAttachment($idSeg, $user, $in, $_FILES);
            Response::success(['document' => $doc], 'Attachment uploaded.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'start-session') {
            $user = Security::requireAuth(['backend_manager']);
            Security::requireRolePermission($user, 'applications.process');
            $app = ProcessingEngine::startApplicationSession($idSeg, $user);
            Response::success([
                'application'        => $app,
                'session_started_at' => $app['session_started_at'] ?? gmdate('c'),
            ], 'Application session started.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'dispute') {
            $manager = Security::requireAuth(['backend_manager', 'super_admin']);
            $in = getRequestInput();
            $app = ProcessingEngine::raiseDispute($idSeg, $manager, (string) ($in['reason'] ?? ''));
            Response::success(['application' => $app], 'Dispute raised and sent to Admin.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'reverify') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $assignMode = (string) ($in['assign_mode'] ?? 'same');
            $targetMgrId = !empty($in['target_manager_id']) ? (int) $in['target_manager_id'] : null;
            $app = ProcessingEngine::adminReverify($idSeg, $admin, (string) ($in['note'] ?? ''), $assignMode, $targetMgrId);
            Response::success(['application' => $app], 'Application marked for Re-Verify.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'status') {
            $manager = Security::requireAuth(['backend_manager', 'super_admin']);
            Security::requireRolePermission($manager, 'applications.process');
            $in = getRequestInput();
            $expectedVer = !empty($in['lock_version']) ? (int) $in['lock_version'] : null;
            $app = ProcessingEngine::managerUpdateStatus(
                $idSeg,
                $manager,
                (string) ($in['status'] ?? ''),
                (string) ($in['note'] ?? ''),
                $expectedVer
            );
            Response::success(['application' => $app], 'Status updated.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'notes') {
            $user = Security::requireAuth();
            if ($user['role_slug'] === 'backend_manager') {
                Security::requireRolePermission($user, 'notes.create');
            }
            $in = getRequestInput();
            $isInternal = !isset($in['is_internal'])
                ? ($user['role_slug'] !== 'field_agent')
                : (!empty($in['is_internal']) && !in_array((string) $in['is_internal'], ['0', 'false'], true));
            $app = ProcessingEngine::addNote(
                $idSeg,
                $user,
                (string) ($in['note'] ?? ''),
                $isInternal,
                $_FILES,
                $in
            );
            Response::success(['application' => $app], 'Message sent.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'final-action') {
            $manager = Security::requireAuth(['backend_manager', 'super_admin']);
            Security::requireRolePermission($manager, 'applications.process');
            $in = getRequestInput();
            $expectedVer = !empty($in['lock_version']) ? (int) $in['lock_version'] : null;
            $app = ProcessingEngine::managerFinalAction(
                $idSeg,
                $manager,
                (string) ($in['action'] ?? ''),
                (string) ($in['note'] ?? ''),
                $expectedVer
            );
            Response::success(['application' => $app], 'Final action completed.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'complete-outcome') {
            $actor = Security::requireAuth(['backend_manager', 'super_admin']);
            Security::requireRolePermission($actor, 'applications.process');
            $in = getRequestInput();
            $expectedVer = !empty($in['lock_version']) ? (int) $in['lock_version'] : null;
            $app = ProcessingEngine::completeWithOutcome(
                $idSeg,
                $actor,
                (string) ($in['outcome'] ?? ''),
                (string) ($in['note'] ?? ''),
                $expectedVer
            );
            Response::success(['application' => $app], 'Application completion recorded.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'agent-complete') {
            $actor = Security::requireAuth(['field_agent', 'super_admin']);
            $app = ProcessingEngine::agentMarkCompleted($idSeg, $actor);
            Response::success(['application' => $app], 'Session marked as completed. Review link generated.');
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'review') {
            $user = Security::requireAuth(['field_agent', 'backend_manager', 'super_admin']);
            $in = getRequestInput();
            $app = ProcessingEngine::submitApplicationReview($idSeg, $user, $in);
            Response::success(['application' => $app], 'Thank you! Your review has been saved.');
        }

        if ($idSeg !== null && ($segments[2] ?? '') === 'otp-requests') {
            $reqIdSeg = isset($segments[3]) && ctype_digit($segments[3]) ? (int) $segments[3] : null;
            $reqAction = $segments[4] ?? ($segments[3] ?? '');

            if ($method === 'GET' && $reqIdSeg === null) {
                $user = Security::requireAuth();
                Response::success(['otp_requests' => ProcessingEngine::listOtpRequests($idSeg, $user)]);
            }
            if ($method === 'POST' && $reqIdSeg === null) {
                $manager = Security::requireAuth(['backend_manager', 'super_admin']);
                Security::requireRolePermission($manager, 'otp.initiate');
                $in = getRequestInput();
                $app = ProcessingEngine::requestCustomerOtp(
                    $idSeg,
                    $manager,
                    (string) ($in['purpose_label'] ?? 'Customer OTP'),
                    (int) ($in['ttl_seconds'] ?? 300)
                );
                Response::success(['application' => $app], 'OTP request dispatched to agent.');
            }
            if ($method === 'POST' && $reqIdSeg !== null && $reqAction === 'submit') {
                $agent = Security::requireAuth(['field_agent', 'super_admin']);
                $in = getRequestInput();
                $app = ProcessingEngine::submitCustomerOtp($idSeg, $agent, $reqIdSeg, (string) ($in['otp'] ?? ''));
                Response::success(['application' => $app], 'OTP submitted securely.');
            }
            if ($method === 'POST' && $reqIdSeg !== null && $reqAction === 'wrong') {
                $manager = Security::requireAuth(['backend_manager', 'super_admin']);
                $in = getRequestInput();
                $autoReissue = !isset($in['auto_reissue']) || !empty($in['auto_reissue']);
                $app = ProcessingEngine::markOtpWrong(
                    $idSeg,
                    $manager,
                    $reqIdSeg,
                    (string) ($in['reason'] ?? ''),
                    $autoReissue
                );
                Response::success(['application' => $app], 'OTP marked incorrect and agent notified.');
            }
            if ($method === 'POST' && $reqIdSeg !== null && $reqAction === 'verify') {
                $manager = Security::requireAuth(['backend_manager', 'super_admin']);
                $app = ProcessingEngine::markOtpVerified($idSeg, $manager, $reqIdSeg);
                Response::success(['application' => $app], 'OTP marked verified.');
            }
            if ($method === 'POST' && $reqIdSeg !== null && $reqAction === 'cancel') {
                $manager = Security::requireAuth(['backend_manager', 'super_admin']);
                $app = ProcessingEngine::cancelOtpRequest($idSeg, $manager, $reqIdSeg);
                Response::success(['application' => $app], 'OTP request cancelled.');
            }
        }

        if ($method === 'POST' && $idSeg !== null && $subAction === 'decision') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $creditBalance = !isset($in['credit_balance'])
                || (!in_array((string) $in['credit_balance'], ['0', 'false'], true) && !empty($in['credit_balance']));
            $reverseCredit = !empty($in['reverse_credit']) && !in_array((string) $in['reverse_credit'], ['0', 'false'], true);
            $app = ProcessingEngine::adminDecision(
                $idSeg,
                $admin,
                (string) ($in['decision'] ?? ''),
                (string) ($in['note'] ?? ''),
                $creditBalance,
                $reverseCredit
            );
            Response::success(['application' => $app], 'Application decision recorded.');
        }

        if ($method === 'POST' && $idSeg !== null && ($segments[2] ?? '') === 'otp') {
            $otpAction = $segments[3] ?? '';
            if ($otpAction === 'initiate') {
                $manager = Security::requireAuth(['backend_manager', 'super_admin']);
                $app = ProcessingEngine::initiateProviderVerification($idSeg, $manager);
                Response::success(['application' => $app], 'Official provider OTP initiated.');
            }
            if ($otpAction === 'confirm') {
                $actor = Security::requireAuth(['field_agent', 'backend_manager', 'super_admin']);
                $in = getRequestInput();
                $app = ProcessingEngine::confirmProviderOtp($idSeg, $actor, (string) ($in['otp'] ?? ''));
                Response::success(['application' => $app], 'Verification response recorded.');
            }
        }
    }

    // ------------------------------------------------------------------
    // Secure Private Document Download & Background Pre-Upload Staging
    // ------------------------------------------------------------------
    if ($resource === 'documents' && $method === 'POST' && ($segments[1] ?? '') === 'stage') {
        $agent = Security::requireAuth(['field_agent', 'super_admin']);
        Security::requireRolePermission($agent, 'applications.submit');
        Security::closeSessionIfOpen();
        $file = $_FILES['file'] ?? $_FILES['document'] ?? $_FILES['attachment'] ?? (reset($_FILES) ?: null);
        if (!is_array($file)) {
            Response::error('No file received for upload.', 422);
        }
        $fieldKey = Validator::cleanString((string) ($_POST['field_key'] ?? ''), 80);
        try {
            $staged = FileStorage::stageUploadedDocument((int) $agent['id'], $fieldKey, $file);
            Response::success(['staged' => $staged], 'Document uploaded.');
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Response::error('Upload failed: ' . $e->getMessage(), 500);
        }
    }

    if ($resource === 'documents' && $method === 'GET' && $idSeg !== null) {
        $user = Security::requireAuth();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT d.*, a.agent_id, a.campaign_id
             FROM application_documents d
             INNER JOIN applications a ON a.id = d.application_id
             WHERE d.id = ? LIMIT 1'
        );
        $stmt->execute([$idSeg]);
        $doc = $stmt->fetch();
        if (!$doc) {
            Response::error('Document not found.', 404);
        }
        if ($user['role_slug'] === 'field_agent' && (int) $doc['agent_id'] !== (int) $user['id']) {
            Response::error('Access denied.', 403);
        }
        if ($user['role_slug'] === 'backend_manager') {
            ProcessingEngine::requireManagerPermission($pdo, (int) $doc['campaign_id'], $user, 'can_view_docs');
        }
        FileStorage::streamDocument($doc);
    }

    // ------------------------------------------------------------------
    // Wallet & Withdrawals
    // ------------------------------------------------------------------
    if ($resource === 'wallet') {
        if ($method === 'GET' && ($segments[1] ?? '') === '') {
            $user = Security::requireAuth();
            if ($user['role_slug'] === 'field_agent') {
                Security::requireRolePermission($user, 'wallet.view_own');
            }
            Security::closeSessionIfOpen();
            $limit = max(10, min(500, (int) ($_GET['limit'] ?? 200)));
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $offset = ($page - 1) * $limit;
            if ($user['role_slug'] === 'super_admin') {
                Response::success([
                    'wallets'      => WalletEngine::listWalletsWithBalances(),
                    'transactions' => WalletEngine::listTransactions(null, $limit, $offset),
                ]);
            }
            Response::success([
                'summary'         => WalletEngine::getWalletSummary((int) $user['id']),
                'transactions'    => WalletEngine::listTransactions((int) $user['id'], $limit, $offset),
                'withdrawals'     => WalletEngine::listWithdrawals((int) $user['id'], $limit, $offset),
                'payout_profiles' => WalletEngine::listPayoutProfiles((int) $user['id']),
            ]);
        }
        if (($segments[1] ?? '') === 'payout-profiles') {
            $user = Security::requireAuth(['field_agent', 'super_admin']);
            $profId = isset($segments[2]) && ctype_digit($segments[2]) ? (int) $segments[2] : null;
            if ($method === 'GET') {
                Response::success(['payout_profiles' => WalletEngine::listPayoutProfiles((int) $user['id'])]);
            }
            if ($method === 'POST') {
                $in = getRequestInput();
                $prof = WalletEngine::savePayoutProfile(
                    (int) $user['id'],
                    (string) ($in['label'] ?? 'Primary'),
                    (string) ($in['payout_method'] ?? 'upi'),
                    (string) ($in['payout_account'] ?? ''),
                    !empty($in['is_default'])
                );
                Response::success(['profile' => $prof], 'Payout profile saved.', 201);
            }
            if ($method === 'DELETE' && $profId !== null) {
                WalletEngine::deletePayoutProfile((int) $user['id'], $profId);
                Response::success([], 'Payout profile removed.');
            }
        }
    }

    if ($resource === 'withdrawals') {
        if ($method === 'GET') {
            $user = Security::requireAuth();
            Security::closeSessionIfOpen();
            $targetUid = $user['role_slug'] === 'super_admin' ? null : (int) $user['id'];
            $limit = max(10, min(500, (int) ($_GET['limit'] ?? 200)));
            $page = max(1, (int) ($_GET['page'] ?? 1));
            Response::success(['withdrawals' => WalletEngine::listWithdrawals($targetUid, $limit, ($page - 1) * $limit)]);
        }
        if ($method === 'POST' && $idSeg === null) {
            $agent = Security::requireAuth(['field_agent']);
            Security::requireRolePermission($agent, 'withdrawals.request');
            Security::checkRateLimit('withdrawal_req', (string) $agent['id'], 10, 300);
            $in = getRequestInput();
            $wr = WalletEngine::requestWithdrawal(
                $agent,
                (float) ($in['amount'] ?? 0),
                (string) ($in['payout_method'] ?? 'bank_transfer'),
                is_array($in['payout_details'] ?? null) ? $in['payout_details'] : ['account' => (string) ($in['payout_account'] ?? '')]
            );
            Response::success(['withdrawal' => $wr], 'Withdrawal request submitted.', 201);
        }
        if ($method === 'POST' && $idSeg !== null && $subAction === 'process') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $res = WalletEngine::processWithdrawal(
                $idSeg,
                (int) $admin['id'],
                (string) ($in['action'] ?? ''),
                (string) ($in['payment_reference'] ?? ''),
                (string) ($in['note'] ?? '')
            );
            Response::success(['withdrawal' => $res], 'Withdrawal updated.');
        }
    }

    // ------------------------------------------------------------------
    // Notifications
    // ------------------------------------------------------------------
    if ($resource === 'notifications') {
        if ($method === 'GET') {
            $user = Security::requireAuth();
            if ($user['role_slug'] === 'field_agent') {
                Security::requireRolePermission($user, 'notifications.view_own');
            }
            Security::closeSessionIfOpen();
            $limit = max(10, min(200, (int) ($_GET['limit'] ?? 50)));
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $search = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
            $payload = [
                'notifications' => NotificationEngine::listForUser($user, $limit, ($page - 1) * $limit, $search),
            ];
            if ($user['role_slug'] === 'super_admin') {
                $payload['dispatches'] = NotificationEngine::listDispatches($search, 100);
            }
            Response::success($payload);
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'read-all') {
            $user = Security::requireAuth();
            NotificationEngine::markAllRead($user);
            Response::success([], 'Notifications marked as read.');
        }
        if ($method === 'POST' && $idSeg !== null && ($segments[2] ?? '') === 'read') {
            $user = Security::requireAuth();
            NotificationEngine::markReadById($user, $idSeg);
            Response::success(['notification_id' => $idSeg], 'Notification marked as read.');
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'upload-media') {
            $admin = Security::requireAuth(['super_admin']);
            $file = $_FILES['file'] ?? ($_FILES['image'] ?? null);
            if (!is_array($file)) {
                Response::error('Please choose a JPG, PNG, or WEBP image file.', 422);
            }
            $stored = FileStorage::storePublicNotificationImage($file);
            Security::auditLog((int) $admin['id'], 'notification.media_uploaded', 'notification_media', null, [
                'name' => $stored['original_name'],
                'size' => $stored['file_size'],
            ]);
            Response::success($stored, 'Notification image uploaded.');
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'broadcast') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $targetRole = (string) ($in['role_target'] ?? 'field_agent');
            $title = Validator::cleanString($in['title'] ?? '', 160);
            $body = Validator::cleanString($in['body'] ?? '', 500);
            $iconUrl = trim((string) ($in['icon_url'] ?? ''));
            $imageUrl = trim((string) ($in['image_url'] ?? ''));
            if ($title === '' || $body === '') {
                Response::error('Title and message are required.', 422);
            }
            NotificationEngine::notifyRole(
                $targetRole,
                'admin_broadcast',
                $title,
                $body,
                null,
                null,
                'pulseflow://notifications',
                $iconUrl !== '' ? $iconUrl : null,
                $imageUrl !== '' ? $imageUrl : null
            );
            NotificationEngine::recordDispatch([
                'sent_by'        => (int) $admin['id'],
                'target_mode'    => 'role',
                'target_summary' => 'Role: ' . $targetRole,
                'alert_style'    => 'standard',
                'title'          => $title,
                'body'           => $body,
                'deep_link'      => 'pulseflow://notifications',
                'icon_url'       => $iconUrl !== '' ? $iconUrl : null,
                'image_url'      => $imageUrl !== '' ? $imageUrl : null,
            ]);
            Security::auditLog((int) $admin['id'], 'notification.broadcast', 'role', null, ['role' => $targetRole]);
            Response::success([], 'Notification dispatched.');
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'preview-targets') {
            Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $resolved = NotificationEngine::resolveTargetUsers($in);
            Response::success([
                'recipient_count' => count($resolved['user_ids']),
                'fcm_devices'     => $resolved['fcm_devices'],
                'users'           => array_slice($resolved['users'], 0, 100),
            ]);
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'send-targeted') {
            $admin = Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $title = Validator::cleanString((string) ($in['title'] ?? ''), 160);
            $body = Validator::cleanString((string) ($in['body'] ?? ''), 500);
            if ($title === '' || $body === '') {
                Response::error('Title and message are required.', 422);
            }

            $resolved = NotificationEngine::resolveTargetUsers($in);
            if ($resolved['user_ids'] === []) {
                Response::error('No active users matched this audience selection.', 422);
            }

            $eventType = ($in['alert_style'] ?? 'standard') === 'high_bell'
                ? 'campaign_published'
                : 'admin_broadcast';
            $campId = !empty($in['campaign_id']) ? (int) $in['campaign_id'] : null;
            $linkTarget = trim((string) ($in['deep_link'] ?? ''));
            $deepLink = $linkTarget !== ''
                ? $linkTarget
                : ($campId ? ('pulseflow://campaign/' . $campId . '/form') : 'pulseflow://notifications');
            $iconUrl = trim((string) ($in['icon_url'] ?? ''));
            $imageUrl = trim((string) ($in['image_url'] ?? ''));

            $res = NotificationEngine::notifyUsers(
                $resolved['user_ids'],
                $eventType,
                $title,
                $body,
                $campId ? 'campaign' : null,
                $campId,
                $deepLink,
                $iconUrl !== '' ? $iconUrl : null,
                $imageUrl !== '' ? $imageUrl : null
            );
            $outbox = !empty($in['dispatch_now']) ? NotificationEngine::processOutbox(100) : null;
            $targetSummary = trim((string) ($in['target_summary'] ?? ''));
            if ($targetSummary === '') {
                $targetSummary = match ((string) ($in['mode'] ?? 'users')) {
                    'role' => 'Role: ' . (string) ($in['role_target'] ?? 'field_agent'),
                    'group' => 'Custom List #' . (int) ($in['group_id'] ?? 0),
                    'campaign_segment' => 'Campaign #' . (int) ($in['campaign_id'] ?? 0) . ' (' . (string) ($in['segment'] ?? '') . ')',
                    default => $res['notified_users'] . ' Selected User(s)',
                };
            }
            $dispatchId = NotificationEngine::recordDispatch([
                'sent_by'         => (int) $admin['id'],
                'target_mode'     => (string) ($in['mode'] ?? 'users'),
                'target_summary'  => $targetSummary,
                'alert_style'     => (string) ($in['alert_style'] ?? 'standard'),
                'title'           => $title,
                'body'            => $body,
                'deep_link'       => $deepLink,
                'icon_url'        => $iconUrl !== '' ? $iconUrl : null,
                'image_url'       => $imageUrl !== '' ? $imageUrl : null,
                'recipient_count' => $res['notified_users'],
                'queued_devices'  => $res['queued_devices'],
                'fcm_sent_count'  => (int) ($outbox['sent'] ?? 0),
            ]);
            Security::auditLog((int) $admin['id'], 'notification.targeted_send', 'notification', $campId, [
                'dispatch_id'    => $dispatchId,
                'mode'           => (string) ($in['mode'] ?? 'users'),
                'segment'        => $in['segment'] ?? null,
                'notified_users' => $res['notified_users'],
                'queued_devices' => $res['queued_devices'],
            ]);
            Response::success([
                'dispatch_id'    => $dispatchId,
                'notified_users' => $res['notified_users'],
                'queued_devices' => $res['queued_devices'],
                'outbox'         => $outbox,
            ], "Notification queued for {$res['notified_users']} user(s) ({$res['queued_devices']} FCM device(s)).");
        }
        if ($method === 'POST' && ($segments[1] ?? '') === 'process-outbox') {
            Security::requireAuth(['super_admin']);
            $in = getRequestInput();
            $limit = max(1, min(200, (int) ($in['limit'] ?? 50)));
            Response::success(['outbox' => NotificationEngine::processOutbox($limit)], 'Outbox processed.');
        }
    }

    if ($resource === 'notification-groups') {
        $admin = Security::requireAuth(['super_admin']);
        if ($method === 'GET' && $idSeg === null) {
            Security::closeSessionIfOpen();
            Response::success(['groups' => NotificationEngine::listGroups()]);
        }
        if ($method === 'POST') {
            $in = getRequestInput();
            if ($idSeg !== null) {
                $in['id'] = $idSeg;
            }
            $group = NotificationEngine::saveGroup($in, (int) $admin['id']);
            Response::success(['group' => $group], 'Custom recipient list saved.', !empty($in['id']) ? 200 : 201);
        }
        if ($method === 'DELETE' && $idSeg !== null) {
            NotificationEngine::deleteGroup($idSeg, (int) $admin['id']);
            Response::success([], 'Custom recipient list deleted.');
        }
    }

    // ------------------------------------------------------------------
    // Review Links (Token-authenticated + Logged-in Review Page)
    // ------------------------------------------------------------------
    if ($resource === 'reviews' && ($segments[1] ?? '') === 'token') {
        $token = (string) ($segments[2] ?? '');
        if ($method === 'GET') {
            Response::success(ProcessingEngine::getReviewFormByToken($token));
        }
        if ($method === 'POST') {
            $authUser = Security::currentUser();
            $in = getRequestInput();
            $data = ProcessingEngine::submitReviewByToken($token, $in, $authUser);
            Response::success($data, 'Thank you! Your review and survey feedback have been saved.');
        }
    }

    // ------------------------------------------------------------------
    // System Settings
    // ------------------------------------------------------------------
    if ($resource === 'settings') {
        $admin = Security::requireAuth(['super_admin']);
        $pdo = Database::pdo();
        if ($method === 'GET') {
            $rows = $pdo->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll();
            $map = [];
            foreach ($rows as $r) {
                if (!str_starts_with((string) $r['setting_key'], 'sandbox_otp_')) {
                    $map[$r['setting_key']] = $r['setting_value'];
                }
            }
            $fcmSa = NotificationEngine::getFcmServiceAccount();
            $activeDevices = (int) $pdo->query('SELECT COUNT(DISTINCT user_id) FROM user_devices WHERE is_active = 1 AND fcm_token != ""')->fetchColumn();
            Response::success([
                'settings' => $map,
                'fcm'      => [
                    'configured'    => $fcmSa !== null,
                    'project_id'    => $fcmSa['project_id'] ?? null,
                    'client_email'  => $fcmSa['client_email'] ?? null,
                    'active_users'  => $activeDevices,
                ],
            ]);
        }
        if ($method === 'POST') {
            $in = getRequestInput();
            $allowedKeys = [
                'platform_name',
                'currency_symbol',
                'default_lock_ttl_seconds',
                'min_withdrawal_amount',
                'auto_assign_enabled',
                'queue_poll_interval_seconds',
                'default_max_active_leads',
            ];
            $stmt = $pdo->prepare('REPLACE INTO system_settings (setting_key, setting_value) VALUES (?, ?)');
            foreach ($allowedKeys as $k) {
                if (array_key_exists($k, $in)) {
                    $stmt->execute([$k, Validator::cleanString((string) $in[$k], 255)]);
                }
            }
            if (!empty($in['clear_fcm_service_account'])) {
                @unlink(STORAGE_LOGS_DIR . '/.fcm_service_account.json');
                @unlink(STORAGE_LOGS_DIR . '/.fcm_oauth_cache.json');
                Security::auditLog((int) $admin['id'], 'settings.fcm_cleared');
            } elseif (!empty($in['fcm_service_account_json'])) {
                $saMeta = NotificationEngine::saveFcmServiceAccountJson((string) $in['fcm_service_account_json']);
                Security::auditLog((int) $admin['id'], 'settings.fcm_updated', 'fcm', null, $saMeta);
            }
            Security::auditLog((int) $admin['id'], 'settings.updated');
            $fcmSa = NotificationEngine::getFcmServiceAccount();
            Response::success([
                'fcm' => [
                    'configured'   => $fcmSa !== null,
                    'project_id'   => $fcmSa['project_id'] ?? null,
                    'client_email' => $fcmSa['client_email'] ?? null,
                ],
            ], 'System settings updated.');
        }
    }

    // ------------------------------------------------------------------
    // Audit & Activity Logs (Super Admin)
    // ------------------------------------------------------------------
    if ($resource === 'audit-logs' && $method === 'GET') {
        Security::requireAuth(['super_admin']);
        $limit = max(10, min(300, (int) ($_GET['limit'] ?? 100)));
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT al.*, u.full_name AS actor_name, r.slug AS actor_role
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             LEFT JOIN roles r ON r.id = u.role_id
             ORDER BY al.id DESC LIMIT ?'
        );
        $stmt->execute([$limit]);
        Response::success(['logs' => $stmt->fetchAll()]);
    }

    Response::error('Endpoint not found.', 404);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422);
} catch (PDOException $e) {
    error_log('[PulseFlow API DB Error] ' . $e->getMessage());
    Response::error('Database operation failed.', 500);
} catch (Throwable $e) {
    error_log('[PulseFlow API Error] ' . $e->getMessage());
    $msg = env('APP_ENV', 'production') === 'local'
        ? ($e->getMessage() ?: 'Unexpected server error.')
        : 'Unexpected server error.';
    Response::error($msg, 500);
}
