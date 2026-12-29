<?php
declare(strict_types=1);

class ReportEngine
{
    public static function adminDashboard(): array
    {
        $pdo = Database::pdo();
        QueueEngine::runThrottledMaintenance($pdo);

        $kpis = [
            'total_campaigns'         => (int) $pdo->query('SELECT COUNT(*) FROM campaigns')->fetchColumn(),
            'live_campaigns'          => (int) $pdo->query('SELECT COUNT(*) FROM campaigns WHERE status = "published"')->fetchColumn(),
            'active_agents'           => (int) $pdo->query('SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = "field_agent" AND u.status = "active"')->fetchColumn(),
            'active_managers'         => (int) $pdo->query('SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = "backend_manager" AND u.status = "active"')->fetchColumn(),
            'total_applications'      => (int) $pdo->query('SELECT COUNT(*) FROM applications')->fetchColumn(),
            'successful_applications' => (int) $pdo->query('SELECT COUNT(*) FROM applications WHERE status IN ("Approved","Completed","Processing Completed")')->fetchColumn(),
            'pending_approvals'       => (int) $pdo->query('SELECT COUNT(*) FROM applications WHERE status IN ("Pending Admin Review","Processing Completed","Completed","In Review","Verification Successful")')->fetchColumn(),
            'queued_applications'     => (int) $pdo->query('SELECT COUNT(*) FROM applications WHERE status = "Queued"')->fetchColumn(),
            'pending_withdrawals'     => (int) $pdo->query('SELECT COUNT(*) FROM withdrawal_requests WHERE status = "pending"')->fetchColumn(),
            'total_commissions_paid'  => (float) $pdo->query('SELECT COALESCE(SUM(amount),0) FROM wallet_transactions WHERE tx_type="credit" AND category="commission"')->fetchColumn(),
        ];

        $campaignStats = $pdo->query(
            'SELECT c.id, c.title, c.category, c.status, c.commission_amount,
                    COUNT(a.id) AS total_apps,
                    SUM(CASE WHEN a.status = "Queued" THEN 1 ELSE 0 END) AS queued_apps,
                    SUM(CASE WHEN a.status IN ("Approved","Completed") THEN 1 ELSE 0 END) AS approved_apps,
                    SUM(CASE WHEN a.status = "Rejected" THEN 1 ELSE 0 END) AS rejected_apps
             FROM campaigns c
             LEFT JOIN applications a ON a.campaign_id = c.id
             GROUP BY c.id
             ORDER BY total_apps DESC, c.id DESC'
        )->fetchAll();

        $agentStats = $pdo->query(
            'SELECT u.id, u.full_name, u.mobile, u.status,
                    COUNT(a.id) AS total_submitted,
                    SUM(CASE WHEN a.status = "Approved" THEN 1 ELSE 0 END) AS approved_count,
                    COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type="credit" AND wt.category="commission"), 0) AS earned_total
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id AND r.slug = "field_agent"
             LEFT JOIN applications a ON a.agent_id = u.id
             GROUP BY u.id
             ORDER BY approved_count DESC, total_submitted DESC'
        )->fetchAll();

        $managerStats = $pdo->query(
            'SELECT u.id, u.full_name, u.email, u.mobile, u.status, u.availability_status,
                    u.max_active_leads, u.daily_target, u.monthly_target, u.last_heartbeat_at, u.last_login_at,
                    COUNT(a.id) AS total_handled,
                    SUM(CASE WHEN a.status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending") THEN 1 ELSE 0 END) AS active_assigned,
                    SUM(CASE WHEN a.status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved") THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN a.status = "Approved" THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN a.status = "Rejected" THEN 1 ELSE 0 END) AS rejected_count,
                    SUM(CASE WHEN a.status = "On Hold" THEN 1 ELSE 0 END) AS on_hold_count,
                    SUM(CASE WHEN a.status IN ("Pending Admin Review","Processing Completed","In Review") THEN 1 ELSE 0 END) AS pending_review_count,
                    SUM(CASE WHEN a.status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved","Rejected") AND DATE(COALESCE(a.approved_at, a.completed_at, a.updated_at)) = CURDATE() THEN 1 ELSE 0 END) AS today_completed,
                    SUM(CASE WHEN a.status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved","Rejected") AND DATE_FORMAT(COALESCE(a.approved_at, a.completed_at, a.updated_at), "%Y-%m") = DATE_FORMAT(NOW(), "%Y-%m") THEN 1 ELSE 0 END) AS month_completed
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id AND r.slug = "backend_manager"
             LEFT JOIN applications a ON a.assigned_manager_id = u.id
             GROUP BY u.id
             ORDER BY completed_count DESC, total_handled DESC'
        )->fetchAll();

        foreach ($managerStats as &$ms) {
            $dTarget = max(0, (int) ($ms['daily_target'] ?? 10));
            $mTarget = max(0, (int) ($ms['monthly_target'] ?? 200));
            $tDone = (int) ($ms['today_completed'] ?? 0);
            $mDone = (int) ($ms['month_completed'] ?? 0);
            $ms['id'] = (int) $ms['id'];
            $ms['max_active_leads'] = (int) ($ms['max_active_leads'] ?? 5);
            $ms['daily_target'] = $dTarget;
            $ms['monthly_target'] = $mTarget;
            $ms['today_completed'] = $tDone;
            $ms['month_completed'] = $mDone;
            $ms['daily_progress_pct'] = $dTarget > 0 ? min(100, (int) round(($tDone / $dTarget) * 100)) : 100;
            $ms['monthly_progress_pct'] = $mTarget > 0 ? min(100, (int) round(($mDone / $mTarget) * 100)) : 100;
        }
        unset($ms);

        $kpis['pending_offer_requests'] = (int) $pdo->query('SELECT COUNT(*) FROM campaign_agent_access WHERE status = "pending"')->fetchColumn();
        $kpis['unread_notifications'] = (int) $pdo->query(
            'SELECT COUNT(*) FROM notifications n
             WHERE (n.user_id IN (SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = "super_admin") AND n.is_read = 0)
                OR (n.role_target = "super_admin" AND NOT EXISTS (
                    SELECT 1 FROM notification_reads nr
                    INNER JOIN users u ON u.id = nr.user_id
                    INNER JOIN roles r ON r.id = u.role_id AND r.slug = "super_admin"
                    WHERE nr.notification_id = n.id
                ))'
        )->fetchColumn();

        return [
            'kpis'            => $kpis,
            'campaign_report' => $campaignStats,
            'agent_report'    => $agentStats,
            'manager_report'  => $managerStats,
            'sidebar_counts'  => [
                'pending_approvals'      => $kpis['pending_approvals'],
                'pending_offer_requests' => $kpis['pending_offer_requests'],
                'queued_applications'    => $kpis['queued_applications'],
                'pending_withdrawals'    => $kpis['pending_withdrawals'],
                'unread_notifications'   => $kpis['unread_notifications'],
            ],
        ];
    }

    public static function managerDetailReport(int $managerId): array
    {
        $pdo = Database::pdo();
        QueueEngine::runThrottledMaintenance($pdo);
        $hbTtl = max(30, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90));

        $pStmt = $pdo->prepare(
            "SELECT u.id, u.full_name, u.email, u.mobile, u.status,
                    CASE
                        WHEN u.availability_status IN ('online','busy') AND u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL {$hbTtl} SECOND)
                        THEN u.availability_status
                        ELSE 'offline'
                    END AS availability_status,
                    u.max_active_leads, u.daily_target, u.monthly_target,
                    u.last_heartbeat_at, u.last_login_at, u.created_at,
                    r.slug AS role_slug, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = ? AND r.slug IN ('backend_manager','super_admin')
             LIMIT 1"
        );
        $pStmt->execute([$managerId]);
        $profile = $pStmt->fetch();
        if (!$profile) {
            Response::error('Manager not found.', 404);
        }
        $profile['id'] = (int) $profile['id'];
        $profile['max_active_leads'] = (int) ($profile['max_active_leads'] ?? 5);
        $profile['daily_target'] = (int) ($profile['daily_target'] ?? 10);
        $profile['monthly_target'] = (int) ($profile['monthly_target'] ?? 200);

        $mStmt = $pdo->prepare(
            'SELECT
                COUNT(*) AS total_handled,
                SUM(CASE WHEN status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending","Verification Successful","Verification Failed") THEN 1 ELSE 0 END) AS active_assigned,
                SUM(CASE WHEN status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved") THEN 1 ELSE 0 END) AS completed_total,
                SUM(CASE WHEN status = "Approved" THEN 1 ELSE 0 END) AS approved_count,
                SUM(CASE WHEN status = "Rejected" THEN 1 ELSE 0 END) AS rejected_count,
                SUM(CASE WHEN status = "On Hold" THEN 1 ELSE 0 END) AS on_hold_count,
                SUM(CASE WHEN status IN ("Pending Admin Review","Processing Completed","In Review") THEN 1 ELSE 0 END) AS pending_review_count,
                SUM(CASE WHEN status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved","Rejected") AND DATE(COALESCE(approved_at, completed_at, updated_at)) = CURDATE() THEN 1 ELSE 0 END) AS today_completed,
                SUM(CASE WHEN status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved","Rejected") AND DATE_FORMAT(COALESCE(approved_at, completed_at, updated_at), "%Y-%m") = DATE_FORMAT(NOW(), "%Y-%m") THEN 1 ELSE 0 END) AS month_completed
             FROM applications
             WHERE assigned_manager_id = ?'
        );
        $mStmt->execute([$managerId]);
        $agg = $mStmt->fetch() ?: [];

        $otpStmt = $pdo->prepare('SELECT COUNT(*) FROM application_otp_requests WHERE requested_by = ?');
        $otpStmt->execute([$managerId]);
        $otpCount = (int) $otpStmt->fetchColumn();

        $dTarget = $profile['daily_target'];
        $mTarget = $profile['monthly_target'];
        $todayDone = (int) ($agg['today_completed'] ?? 0);
        $monthDone = (int) ($agg['month_completed'] ?? 0);
        $totalHandled = (int) ($agg['total_handled'] ?? 0);
        $completedTotal = (int) ($agg['completed_total'] ?? 0);

        $metrics = [
            'total_handled'        => $totalHandled,
            'active_assigned'      => (int) ($agg['active_assigned'] ?? 0),
            'completed_total'      => $completedTotal,
            'approved_count'       => (int) ($agg['approved_count'] ?? 0),
            'rejected_count'       => (int) ($agg['rejected_count'] ?? 0),
            'on_hold_count'        => (int) ($agg['on_hold_count'] ?? 0),
            'pending_review_count' => (int) ($agg['pending_review_count'] ?? 0),
            'today_completed'      => $todayDone,
            'month_completed'      => $monthDone,
            'daily_target'         => $dTarget,
            'monthly_target'       => $mTarget,
            'daily_progress_pct'   => $dTarget > 0 ? min(100, (int) round(($todayDone / $dTarget) * 100)) : 100,
            'monthly_progress_pct' => $mTarget > 0 ? min(100, (int) round(($monthDone / $mTarget) * 100)) : 100,
            'completion_rate_pct'  => $totalHandled > 0 ? (int) round(($completedTotal / $totalHandled) * 100) : 0,
            'otp_requests_handled' => $otpCount,
        ];

        $cStmt = $pdo->prepare(
            'SELECT c.id, c.title, c.category, c.status, c.visibility,
                    cm.can_view_leads, cm.can_view_customer, cm.can_view_docs, cm.can_chat,
                    cm.can_request_otp, cm.can_mark_wrong_otp, cm.can_update_status, cm.can_complete,
                    cm.can_push_admin_review, cm.can_direct_approve, cm.can_approve_with_credit,
                    cm.can_reject, cm.can_hold,
                    (SELECT COUNT(*) FROM applications a WHERE a.campaign_id = c.id AND a.assigned_manager_id = ?) AS total_assigned,
                    (SELECT COUNT(*) FROM applications a WHERE a.campaign_id = c.id AND a.assigned_manager_id = ? AND a.status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved")) AS total_completed
             FROM campaign_managers cm
             INNER JOIN campaigns c ON c.id = cm.campaign_id
             WHERE cm.manager_id = ?
             ORDER BY c.title ASC'
        );
        $cStmt->execute([$managerId, $managerId, $managerId]);
        $assignedCampaigns = $cStmt->fetchAll();

        // 7-day trend
        $tStmt = $pdo->prepare(
            'SELECT DATE(COALESCE(approved_at, completed_at, updated_at)) AS day_date,
                    COUNT(*) AS handled_count,
                    SUM(CASE WHEN status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved") THEN 1 ELSE 0 END) AS completed_count
             FROM applications
             WHERE assigned_manager_id = ?
               AND COALESCE(approved_at, completed_at, updated_at) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
             GROUP BY DATE(COALESCE(approved_at, completed_at, updated_at))
             ORDER BY day_date ASC'
        );
        $tStmt->execute([$managerId]);
        $trendMap = [];
        foreach ($tStmt->fetchAll() as $tr) {
            $trendMap[(string) $tr['day_date']] = [
                'handled'   => (int) $tr['handled_count'],
                'completed' => (int) $tr['completed_count'],
            ];
        }
        $dailyTrend = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $dailyTrend[] = [
                'date'      => $d,
                'label'     => date('D d', strtotime($d)),
                'handled'   => $trendMap[$d]['handled'] ?? 0,
                'completed' => $trendMap[$d]['completed'] ?? 0,
                'target'    => $dTarget,
            ];
        }

        $rStmt = $pdo->prepare(
            'SELECT a.id, a.app_uid, a.customer_name, a.status, a.updated_at, c.title AS campaign_title, ag.full_name AS agent_name
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             INNER JOIN users ag ON ag.id = a.agent_id
             WHERE a.assigned_manager_id = ?
             ORDER BY a.updated_at DESC LIMIT 20'
        );
        $rStmt->execute([$managerId]);
        $recentApps = $rStmt->fetchAll();

        $aStmt = $pdo->prepare(
            'SELECT action, entity_type, entity_id, details_json, created_at
             FROM audit_logs
             WHERE user_id = ?
             ORDER BY id DESC LIMIT 20'
        );
        $aStmt->execute([$managerId]);
        $recentAudit = $aStmt->fetchAll();

        return [
            'profile'             => $profile,
            'metrics'             => $metrics,
            'assigned_campaigns'  => $assignedCampaigns,
            'daily_trend'         => $dailyTrend,
            'recent_applications' => $recentApps,
            'recent_audit'        => $recentAudit,
        ];
    }

    public static function managerDashboard(int $managerId): array
    {
        $pdo = Database::pdo();
        $detail = self::managerDetailReport($managerId);

        $pendingQueueStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM applications a
             WHERE a.status = "Queued"
               AND (
                   NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id)
                   OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ? AND cm.can_view_leads = 1)
               )'
        );
        $pendingQueueStmt->execute([$managerId]);
        $pendingQueue = (int) $pendingQueueStmt->fetchColumn();

        $unreadStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM notifications n
             LEFT JOIN notification_reads nr ON nr.notification_id = n.id AND nr.user_id = ?
             WHERE (n.user_id = ? AND n.is_read = 0)
                OR (n.role_target = "backend_manager" AND nr.id IS NULL)'
        );
        $unreadStmt->execute([$managerId, $managerId]);
        $unreadNotifs = (int) $unreadStmt->fetchColumn();

        return [
            'assigned_active'     => $detail['metrics']['active_assigned'],
            'completed_total'     => $detail['metrics']['completed_total'],
            'pending_queue'       => $pendingQueue,
            'live_campaigns'      => (int) $pdo->query('SELECT COUNT(*) FROM campaigns WHERE status = "published"')->fetchColumn(),
            'profile'             => $detail['profile'],
            'metrics'             => $detail['metrics'],
            'assigned_campaigns'  => $detail['assigned_campaigns'],
            'daily_trend'         => $detail['daily_trend'],
            'recent_applications' => $detail['recent_applications'],
            'sidebar_counts'      => [
                'pending_queue'        => $pendingQueue,
                'assigned_active'      => $detail['metrics']['active_assigned'],
                'unread_notifications' => $unreadNotifs,
            ],
        ];
    }

    public static function agentDetailReport(int $agentId): array
    {
        $pdo = Database::pdo();
        $pStmt = $pdo->prepare(
            'SELECT u.id, u.agent_code, u.full_name, u.email, u.mobile, u.status, u.last_login_at, u.created_at
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id AND r.slug = "field_agent"
             WHERE u.id = ? LIMIT 1'
        );
        $pStmt->execute([$agentId]);
        $profile = $pStmt->fetch();
        if (!$profile) {
            Response::error('Field agent not found.', 404);
        }
        $profile['id'] = (int) $profile['id'];

        $wallet = WalletEngine::getWalletSummary($agentId, $pdo);
        $transactions = WalletEngine::listTransactions($agentId);
        $withdrawals = WalletEngine::listWithdrawals($agentId);

        $sStmt = $pdo->prepare(
            'SELECT COUNT(*) AS total_submitted,
                    SUM(CASE WHEN status IN ("Queued","Assigned","Processing","OTP Required","Documents Required","Pending Admin Review","Verification Pending","In Review") THEN 1 ELSE 0 END) AS in_progress,
                    SUM(CASE WHEN status IN ("Approved","Completed") THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN status = "Rejected" THEN 1 ELSE 0 END) AS rejected_count,
                    SUM(CASE WHEN status = "On Hold" THEN 1 ELSE 0 END) AS on_hold_count
             FROM applications WHERE agent_id = ?'
        );
        $sStmt->execute([$agentId]);
        $summary = $sStmt->fetch() ?: [];

        $cStmt = $pdo->prepare(
            'SELECT c.id AS campaign_id, c.title AS campaign_title, c.category, c.status AS campaign_status,
                    c.visibility, c.allow_direct_public, c.commission_amount,
                    caa.status AS access_status, caa.request_note, caa.admin_note, caa.reviewed_at, caa.updated_at
             FROM campaigns c
             LEFT JOIN campaign_agent_access caa ON caa.campaign_id = c.id AND caa.agent_id = ?
             WHERE caa.id IS NOT NULL OR (c.visibility = "public" AND c.allow_direct_public = 1)
             ORDER BY FIELD(COALESCE(caa.status, "approved"), "pending", "approved", "rejected"), c.id DESC'
        );
        $cStmt->execute([$agentId]);
        $offerAccess = $cStmt->fetchAll();

        $lStmt = $pdo->prepare(
            'SELECT a.id, a.app_uid, a.customer_name, a.customer_mobile, a.status, a.commission_snapshot,
                    a.created_at, a.updated_at, c.title AS campaign_title, mg.full_name AS manager_name
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             LEFT JOIN users mg ON mg.id = a.assigned_manager_id
             WHERE a.agent_id = ?
             ORDER BY a.id DESC LIMIT 100'
        );
        $lStmt->execute([$agentId]);
        $leads = $lStmt->fetchAll();

        $aStmt = $pdo->prepare(
            'SELECT action, entity_type, entity_id, details_json, created_at
             FROM audit_logs WHERE user_id = ? ORDER BY id DESC LIMIT 30'
        );
        $aStmt->execute([$agentId]);
        $recentAudit = $aStmt->fetchAll();

        return [
            'profile'       => $profile,
            'summary'       => [
                'total_submitted' => (int) ($summary['total_submitted'] ?? 0),
                'in_progress'     => (int) ($summary['in_progress'] ?? 0),
                'pending_count'   => (int) ($summary['in_progress'] ?? 0),
                'approved_count'  => (int) ($summary['approved_count'] ?? 0),
                'rejected_count'  => (int) ($summary['rejected_count'] ?? 0),
                'on_hold_count'   => (int) ($summary['on_hold_count'] ?? 0),
            ],
            'wallet'        => $wallet,
            'transactions'  => $transactions,
            'withdrawals'   => $withdrawals,
            'offer_access'  => $offerAccess,
            'applications'  => $leads,
            'recent_audit'  => $recentAudit,
        ];
    }

    public static function agentDashboard(int $agentId): array
    {
        $pdo = Database::pdo();
        $wallet = WalletEngine::getWalletSummary($agentId, $pdo);

        $statsStmt = $pdo->prepare(
            'SELECT COUNT(*) AS total_submitted,
                    SUM(CASE WHEN status IN ("Queued","Assigned","Processing","Verification Pending","In Review") THEN 1 ELSE 0 END) AS in_progress,
                    SUM(CASE WHEN status IN ("Approved","Completed") THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN status = "Rejected" THEN 1 ELSE 0 END) AS rejected_count
             FROM applications WHERE agent_id = ?'
        );
        $statsStmt->execute([$agentId]);
        $stats = $statsStmt->fetch() ?: [];

        $liveCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM campaigns
             WHERE status = "published"
               AND (starts_at IS NULL OR starts_at <= NOW())
               AND (ends_at IS NULL OR ends_at >= NOW())'
        )->fetchColumn();

        return [
            'wallet'          => $wallet,
            'active_campaigns'=> $liveCount,
            'total_submitted' => (int) ($stats['total_submitted'] ?? 0),
            'in_progress'     => (int) ($stats['in_progress'] ?? 0),
            'approved_count'  => (int) ($stats['approved_count'] ?? 0),
            'rejected_count'  => (int) ($stats['rejected_count'] ?? 0),
        ];
    }

    private static function buildAppFilterSql(array $filters, string $alias = 'a'): array
    {
        $clauses = ['1=1'];
        $params = [];

        if (!empty($filters['campaign_id'])) {
            $clauses[] = "{$alias}.campaign_id = ?";
            $params[] = (int) $filters['campaign_id'];
        }
        if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_from'])) {
            $clauses[] = "DATE({$alias}.created_at) >= ?";
            $params[] = (string) $filters['date_from'];
        }
        if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_to'])) {
            $clauses[] = "DATE({$alias}.created_at) <= ?";
            $params[] = (string) $filters['date_to'];
        }
        if (!empty($filters['time_from']) && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string) $filters['time_from'])) {
            $tf = strlen((string) $filters['time_from']) === 5 ? $filters['time_from'] . ':00' : (string) $filters['time_from'];
            $clauses[] = "TIME({$alias}.created_at) >= ?";
            $params[] = $tf;
        }
        if (!empty($filters['time_to']) && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string) $filters['time_to'])) {
            $tt = strlen((string) $filters['time_to']) === 5 ? $filters['time_to'] . ':59' : (string) $filters['time_to'];
            $clauses[] = "TIME({$alias}.created_at) <= ?";
            $params[] = $tt;
        }

        return ['sql' => implode(' AND ', $clauses), 'params' => $params];
    }

    public static function generateReport(string $type, array $filters = []): array
    {
        $pdo = Database::pdo();
        $hbTtl = max(30, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90));
        $appFilter = self::buildAppFilterSql($filters, 'a');
        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = trim((string) ($filters['status'] ?? ''));

        if ($type === 'agents') {
            $whereUser = ' WHERE 1=1';
            $uParams = [];
            if ($statusFilter !== '' && in_array($statusFilter, ['active', 'inactive', 'suspended'], true)) {
                $whereUser .= ' AND u.status = ?';
                $uParams[] = $statusFilter;
            }
            if ($search !== '') {
                $like = '%' . $search . '%';
                $whereUser .= ' AND (CAST(u.id AS CHAR) = ? OR COALESCE(u.agent_code, "") LIKE ? OR u.full_name LIKE ? OR u.mobile LIKE ? OR COALESCE(u.email, "") LIKE ?)';
                array_push($uParams, $search, $like, $like, $like, $like);
            }

            $sql = "SELECT u.id, COALESCE(u.agent_code, CONCAT('AG', LPAD(u.id, 4, '0'))) AS agent_code,
                           u.full_name, u.mobile, u.email, u.status, u.last_login_at, u.created_at,
                           COUNT(CASE WHEN a.id IS NOT NULL AND a.status != 'Draft' THEN 1 END) AS total_done,
                           SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN 1 ELSE 0 END) AS approved_done,
                           SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted') THEN 1 ELSE 0 END) AS pending_done,
                           SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                           SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                           SUM(CASE WHEN a.status = 'Draft' THEN 1 ELSE 0 END) AS drafts_count,
                           SUM(CASE WHEN a.status IN ('OTP Required', 'Verification Pending') THEN 1 ELSE 0 END) AS otp_pending_count,
                           COALESCE(SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS filtered_commission,
                           COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type = 'credit' AND wt.category = 'commission'), 0) AS total_earned,
                           COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type = 'debit'), 0) AS total_debits,
                           COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.user_id = u.id AND wr.status IN ('pending','approved')), 0) AS pending_withdrawals,
                           COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.user_id = u.id AND wr.status = 'paid'), 0) AS paid_withdrawals
                    FROM users u
                    INNER JOIN roles r ON r.id = u.role_id AND r.slug = 'field_agent'
                    LEFT JOIN applications a ON a.agent_id = u.id AND {$appFilter['sql']}
                    {$whereUser}
                    GROUP BY u.id
                    ORDER BY total_done DESC, approved_done DESC, u.id DESC
                    LIMIT 500";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge($appFilter['params'], $uParams));
            $rows = $stmt->fetchAll();

            $sumTotal = 0;
            $sumApproved = 0;
            $sumPending = 0;
            $sumRejected = 0;
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['total_done'] = (int) ($r['total_done'] ?? 0);
                $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
                $r['pending_done'] = (int) ($r['pending_done'] ?? 0);
                $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
                $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
                $r['drafts_count'] = (int) ($r['drafts_count'] ?? 0);
                $r['otp_pending_count'] = (int) ($r['otp_pending_count'] ?? 0);
                $r['approval_rate'] = $r['total_done'] > 0 ? round(($r['approved_done'] / $r['total_done']) * 100, 1) : 0.0;
                $r['filtered_commission'] = round((float) ($r['filtered_commission'] ?? 0), 2);
                $r['total_earned'] = round((float) ($r['total_earned'] ?? 0), 2);
                $r['paid_withdrawals'] = round((float) ($r['paid_withdrawals'] ?? 0), 2);
                $r['available_balance'] = round(max(0.0, (float) $r['total_earned'] - (float) $r['total_debits'] - (float) $r['pending_withdrawals']), 2);
                $sumTotal += $r['total_done'];
                $sumApproved += $r['approved_done'];
                $sumPending += $r['pending_done'];
                $sumRejected += $r['rejected_count'];
            }
            return [
                'type' => 'agents',
                'summary' => [
                    'entities' => count($rows),
                    'total_done' => $sumTotal,
                    'approved_done' => $sumApproved,
                    'pending_done' => $sumPending,
                    'rejected_count' => $sumRejected,
                ],
                'rows' => $rows,
            ];
        }

        if ($type === 'managers') {
            $whereMgr = ' WHERE 1=1';
            $mParams = [];
            if ($statusFilter !== '' && in_array($statusFilter, ['active', 'inactive', 'suspended', 'online', 'busy', 'offline'], true)) {
                if (in_array($statusFilter, ['active', 'inactive', 'suspended'], true)) {
                    $whereMgr .= ' AND u.status = ?';
                } else {
                    $whereMgr .= ' AND u.availability_status = ?';
                }
                $mParams[] = $statusFilter;
            }
            if ($search !== '') {
                $like = '%' . $search . '%';
                $whereMgr .= ' AND (CAST(u.id AS CHAR) = ? OR u.full_name LIKE ? OR u.mobile LIKE ? OR COALESCE(u.email, "") LIKE ?)';
                array_push($mParams, $search, $like, $like, $like);
            }

            $sql = "SELECT u.id, u.full_name, u.email, u.mobile, u.status,
                           CASE
                               WHEN u.availability_status IN ('online','busy') AND u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL {$hbTtl} SECOND)
                               THEN u.availability_status
                               ELSE 'offline'
                           END AS availability_status,
                           u.max_active_leads, u.daily_target, u.monthly_target, u.last_heartbeat_at, u.last_login_at,
                           COUNT(a.id) AS total_handled,
                           SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Verification Pending') THEN 1 ELSE 0 END) AS active_assigned,
                           SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved') THEN 1 ELSE 0 END) AS completed_done,
                           SUM(CASE WHEN a.status = 'Approved' THEN 1 ELSE 0 END) AS approved_done,
                           SUM(CASE WHEN a.status IN ('Pending Admin Review','Processing Completed','In Review','Verification Successful') THEN 1 ELSE 0 END) AS pending_review,
                           SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                           SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                           SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved','Rejected') AND DATE(COALESCE(a.approved_at, a.completed_at, a.updated_at)) = CURDATE() THEN 1 ELSE 0 END) AS today_completed,
                           SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved','Rejected') AND DATE_FORMAT(COALESCE(a.approved_at, a.completed_at, a.updated_at), '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m') THEN 1 ELSE 0 END) AS month_completed,
                           (SELECT COUNT(*) FROM application_otp_requests r2 WHERE r2.requested_by = u.id) AS otp_requests_handled
                    FROM users u
                    INNER JOIN roles r ON r.id = u.role_id AND r.slug = 'backend_manager'
                    LEFT JOIN applications a ON a.assigned_manager_id = u.id AND {$appFilter['sql']}
                    {$whereMgr}
                    GROUP BY u.id
                    ORDER BY completed_done DESC, total_handled DESC, u.id DESC
                    LIMIT 500";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge($appFilter['params'], $mParams));
            $rows = $stmt->fetchAll();

            $sumHandled = 0;
            $sumCompleted = 0;
            $sumActive = 0;
            $sumRejected = 0;
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['max_active_leads'] = (int) ($r['max_active_leads'] ?? 5);
                $r['daily_target'] = (int) ($r['daily_target'] ?? 10);
                $r['monthly_target'] = (int) ($r['monthly_target'] ?? 200);
                $r['total_handled'] = (int) ($r['total_handled'] ?? 0);
                $r['active_assigned'] = (int) ($r['active_assigned'] ?? 0);
                $r['completed_done'] = (int) ($r['completed_done'] ?? 0);
                $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
                $r['pending_review'] = (int) ($r['pending_review'] ?? 0);
                $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
                $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
                $r['today_completed'] = (int) ($r['today_completed'] ?? 0);
                $r['month_completed'] = (int) ($r['month_completed'] ?? 0);
                $r['otp_requests_handled'] = (int) ($r['otp_requests_handled'] ?? 0);
                $r['daily_progress_pct'] = $r['daily_target'] > 0 ? min(100, (int) round(($r['today_completed'] / $r['daily_target']) * 100)) : 100;
                $r['monthly_progress_pct'] = $r['monthly_target'] > 0 ? min(100, (int) round(($r['month_completed'] / $r['monthly_target']) * 100)) : 100;
                $r['completion_rate'] = $r['total_handled'] > 0 ? round(($r['completed_done'] / $r['total_handled']) * 100, 1) : 0.0;
                $sumHandled += $r['total_handled'];
                $sumCompleted += $r['completed_done'];
                $sumActive += $r['active_assigned'];
                $sumRejected += $r['rejected_count'];
            }
            return [
                'type' => 'managers',
                'summary' => [
                    'entities' => count($rows),
                    'total_done' => $sumHandled,
                    'approved_done' => $sumCompleted,
                    'pending_done' => $sumActive,
                    'rejected_count' => $sumRejected,
                ],
                'rows' => $rows,
            ];
        }

        if ($type === 'campaigns') {
            $whereCamp = ' WHERE 1=1';
            $cParams = [];
            if ($statusFilter !== '' && in_array($statusFilter, ['draft', 'published', 'paused', 'closed'], true)) {
                $whereCamp .= ' AND c.status = ?';
                $cParams[] = $statusFilter;
            }
            if (!empty($filters['campaign_id'])) {
                $whereCamp .= ' AND c.id = ?';
                $cParams[] = (int) $filters['campaign_id'];
            }
            if ($search !== '') {
                $like = '%' . $search . '%';
                $whereCamp .= ' AND (CAST(c.id AS CHAR) = ? OR c.title LIKE ? OR c.category LIKE ?)';
                array_push($cParams, $search, $like, $like);
            }

            $sql = "SELECT c.id, c.title, c.category, c.status, c.visibility, c.commission_amount,
                           COUNT(CASE WHEN a.id IS NOT NULL AND a.status != 'Draft' THEN 1 END) AS total_done,
                           SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN 1 ELSE 0 END) AS approved_done,
                           SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted') THEN 1 ELSE 0 END) AS pending_done,
                           SUM(CASE WHEN a.status = 'Queued' THEN 1 ELSE 0 END) AS queued_count,
                           SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                           SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                           SUM(CASE WHEN a.status = 'Draft' THEN 1 ELSE 0 END) AS drafts_count,
                           COALESCE(SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS total_payout,
                           (SELECT COUNT(*) FROM campaign_agent_access caa WHERE caa.campaign_id = c.id AND caa.status = 'approved') AS approved_agents,
                           (SELECT COUNT(*) FROM campaign_agent_access caa WHERE caa.campaign_id = c.id AND caa.status = 'pending') AS pending_access
                    FROM campaigns c
                    LEFT JOIN applications a ON a.campaign_id = c.id AND {$appFilter['sql']}
                    {$whereCamp}
                    GROUP BY c.id
                    ORDER BY total_done DESC, c.id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge($appFilter['params'], $cParams));
            $rows = $stmt->fetchAll();

            $sumTotal = 0;
            $sumApproved = 0;
            $sumPending = 0;
            $sumRejected = 0;
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['commission_amount'] = round((float) ($r['commission_amount'] ?? 0), 2);
                $r['total_done'] = (int) ($r['total_done'] ?? 0);
                $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
                $r['pending_done'] = (int) ($r['pending_done'] ?? 0);
                $r['queued_count'] = (int) ($r['queued_count'] ?? 0);
                $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
                $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
                $r['drafts_count'] = (int) ($r['drafts_count'] ?? 0);
                $r['total_payout'] = round((float) ($r['total_payout'] ?? 0), 2);
                $r['approved_agents'] = (int) ($r['approved_agents'] ?? 0);
                $r['pending_access'] = (int) ($r['pending_access'] ?? 0);
                $r['approval_rate'] = $r['total_done'] > 0 ? round(($r['approved_done'] / $r['total_done']) * 100, 1) : 0.0;
                $sumTotal += $r['total_done'];
                $sumApproved += $r['approved_done'];
                $sumPending += $r['pending_done'] + $r['queued_count'];
                $sumRejected += $r['rejected_count'];
            }
            return [
                'type' => 'campaigns',
                'summary' => [
                    'entities' => count($rows),
                    'total_done' => $sumTotal,
                    'approved_done' => $sumApproved,
                    'pending_done' => $sumPending,
                    'rejected_count' => $sumRejected,
                ],
                'rows' => $rows,
            ];
        }

        // Default: Overall Website Report (time-wise / date-wise breakdown)
        $groupBy = in_array(($filters['group_by'] ?? 'daily'), ['daily', 'hourly', 'monthly'], true)
            ? (string) $filters['group_by']
            : 'daily';

        $periodExpr = match ($groupBy) {
            'hourly'  => "DATE_FORMAT(a.created_at, '%H:00')",
            'monthly' => "DATE_FORMAT(a.created_at, '%Y-%m')",
            default   => "DATE(a.created_at)",
        };

        $sql = "SELECT {$periodExpr} AS period_label,
                       COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                       SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN 1 ELSE 0 END) AS approved_done,
                       SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted') THEN 1 ELSE 0 END) AS pending_done,
                       SUM(CASE WHEN a.status = 'Queued' THEN 1 ELSE 0 END) AS queued_count,
                       SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                       SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                       SUM(CASE WHEN a.status = 'Draft' THEN 1 ELSE 0 END) AS drafts_count,
                       COUNT(DISTINCT a.agent_id) AS active_agents,
                       COUNT(DISTINCT CASE WHEN a.assigned_manager_id IS NOT NULL THEN a.assigned_manager_id END) AS active_managers,
                       COALESCE(SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS commission_credited
                FROM applications a
                WHERE {$appFilter['sql']}
                GROUP BY period_label
                ORDER BY period_label DESC
                LIMIT 365";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($appFilter['params']);
        $rows = $stmt->fetchAll();

        if ($search !== '') {
            $qLower = strtolower($search);
            $rows = array_values(array_filter($rows, static fn(array $r): bool => str_contains(strtolower((string) $r['period_label']), $qLower)));
        }

        $sumTotal = 0;
        $sumApproved = 0;
        $sumPending = 0;
        $sumRejected = 0;
        foreach ($rows as &$r) {
            $r['total_done'] = (int) ($r['total_done'] ?? 0);
            $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
            $r['pending_done'] = (int) ($r['pending_done'] ?? 0);
            $r['queued_count'] = (int) ($r['queued_count'] ?? 0);
            $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
            $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
            $r['drafts_count'] = (int) ($r['drafts_count'] ?? 0);
            $r['active_agents'] = (int) ($r['active_agents'] ?? 0);
            $r['active_managers'] = (int) ($r['active_managers'] ?? 0);
            $r['commission_credited'] = round((float) ($r['commission_credited'] ?? 0), 2);
            $r['approval_rate'] = $r['total_done'] > 0 ? round(($r['approved_done'] / $r['total_done']) * 100, 1) : 0.0;
            $sumTotal += $r['total_done'];
            $sumApproved += $r['approved_done'];
            $sumPending += $r['pending_done'] + $r['queued_count'];
            $sumRejected += $r['rejected_count'];
        }

        return [
            'type' => 'overall',
            'group_by' => $groupBy,
            'summary' => [
                'entities' => count($rows),
                'total_done' => $sumTotal,
                'approved_done' => $sumApproved,
                'pending_done' => $sumPending,
                'rejected_count' => $sumRejected,
            ],
            'rows' => $rows,
        ];
    }

    public static function filteredAgentDetailReport(int $agentId, array $filters = []): array
    {
        $pdo = Database::pdo();
        $base = self::agentDetailReport($agentId);
        $appFilter = self::buildAppFilterSql($filters, 'a');

        // Campaign-wise breakdown for this agent
        $cStmt = $pdo->prepare(
            "SELECT c.id AS campaign_id, c.title AS campaign_title, c.category,
                    COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                    SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN 1 ELSE 0 END) AS approved_done,
                    SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted') THEN 1 ELSE 0 END) AS pending_done,
                    SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                    SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                    COALESCE(SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS earned_commission
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             WHERE a.agent_id = ? AND {$appFilter['sql']}
             GROUP BY c.id
             ORDER BY total_done DESC"
        );
        $cStmt->execute(array_merge([$agentId], $appFilter['params']));
        $byCampaign = $cStmt->fetchAll();

        // Time/Date-wise breakdown for this agent
        $groupBy = in_array(($filters['group_by'] ?? 'daily'), ['daily', 'hourly', 'monthly'], true)
            ? (string) $filters['group_by']
            : 'daily';
        $periodExpr = match ($groupBy) {
            'hourly'  => "DATE_FORMAT(a.created_at, '%H:00')",
            'monthly' => "DATE_FORMAT(a.created_at, '%Y-%m')",
            default   => "DATE(a.created_at)",
        };
        $tStmt = $pdo->prepare(
            "SELECT {$periodExpr} AS period_label,
                    COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                    SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN 1 ELSE 0 END) AS approved_done,
                    SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted') THEN 1 ELSE 0 END) AS pending_done,
                    SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count
             FROM applications a
             WHERE a.agent_id = ? AND {$appFilter['sql']}
             GROUP BY period_label
             ORDER BY period_label DESC
             LIMIT 90"
        );
        $tStmt->execute(array_merge([$agentId], $appFilter['params']));
        $byPeriod = $tStmt->fetchAll();

        // Filtered leads list
        $lStmt = $pdo->prepare(
            "SELECT a.id, a.app_uid, a.customer_name, a.customer_mobile, a.status,
                    a.commission_snapshot, a.created_at, c.title AS campaign_title, mg.full_name AS manager_name
             FROM applications a
             INNER JOIN campaigns c ON c.id = a.campaign_id
             LEFT JOIN users mg ON mg.id = a.assigned_manager_id
             WHERE a.agent_id = ? AND {$appFilter['sql']}
             ORDER BY a.id DESC LIMIT 200"
        );
        $lStmt->execute(array_merge([$agentId], $appFilter['params']));
        $filteredLeads = $lStmt->fetchAll();

        $base['filtered'] = [
            'filters'      => $filters,
            'by_campaign'  => $byCampaign,
            'by_period'    => $byPeriod,
            'applications' => $filteredLeads,
        ];
        return $base;
    }
}
