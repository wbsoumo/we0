<?php
declare(strict_types=1);

class ReportEngine
{
    /**
     * SQL predicate matching applications actively progressing right now:
     * started processing / OTP / docs / verification, OR assigned/re-verify with non-internal chat initiated.
     */
    private static function inProgressExpr(string $alias = 'a'): string
    {
        return "({$alias}.status IN ('Processing','OTP Required','Documents Required','Verification Pending') OR ({$alias}.status IN ('Assigned','Re-Verify') AND EXISTS (SELECT 1 FROM application_notes _pn WHERE _pn.application_id = {$alias}.id AND _pn.is_internal = 0 AND _pn.message_type IN ('text','document'))))";
    }

    /**
     * SQL predicate matching leads still sitting untouched in queue.
     */
    private static function queuedOnlyExpr(string $alias = 'a'): string
    {
        return "({$alias}.status IN ('New','Submitted','Queued'))";
    }

    /**
     * SQL CASE expression distinguishing In Progress vs Queued vs Assigned vs Terminal statuses.
     */
    private static function progressStateExpr(string $alias = 'a'): string
    {
        $inProg = self::inProgressExpr($alias);
        $queued = self::queuedOnlyExpr($alias);
        return "CASE WHEN {$inProg} THEN 'In Progress' WHEN {$queued} THEN 'Queued' WHEN {$alias}.status IN ('Assigned','Re-Verify') THEN 'Assigned' WHEN {$alias}.status IN ('Processing Completed','Pending Admin Review','In Review','Verification Successful') THEN 'Pending Review' ELSE {$alias}.status END";
    }

    public static function adminDashboard(): array
    {
        $pdo = Database::pdo();
        QueueEngine::runThrottledMaintenance($pdo);
        $inProgA = self::inProgressExpr('a');
        $queuedA = self::queuedOnlyExpr('a');

        $kpis = [
            'total_campaigns'         => (int) $pdo->query('SELECT COUNT(*) FROM campaigns')->fetchColumn(),
            'live_campaigns'          => (int) $pdo->query('SELECT COUNT(*) FROM campaigns WHERE status = "published"')->fetchColumn(),
            'active_agents'           => (int) $pdo->query('SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = "field_agent" AND u.status = "active"')->fetchColumn(),
            'active_managers'         => (int) $pdo->query('SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.slug = "backend_manager" AND u.status = "active"')->fetchColumn(),
            'total_applications'      => (int) $pdo->query('SELECT COUNT(*) FROM applications')->fetchColumn(),
            'successful_applications' => (int) $pdo->query('SELECT COUNT(*) FROM applications WHERE status IN ("Approved","Completed","Processing Completed")')->fetchColumn(),
            'pending_approvals'       => (int) $pdo->query('SELECT COUNT(*) FROM applications WHERE status IN ("Pending Admin Review","Processing Completed","Completed","In Review","Verification Successful")')->fetchColumn(),
            'in_progress_applications'=> (int) $pdo->query("SELECT COUNT(*) FROM applications a WHERE {$inProgA}")->fetchColumn(),
            'queued_applications'     => (int) $pdo->query("SELECT COUNT(*) FROM applications a WHERE {$queuedA}")->fetchColumn(),
            'pending_withdrawals'     => (int) $pdo->query('SELECT COUNT(*) FROM withdrawal_requests WHERE status = "pending"')->fetchColumn(),
            'total_commissions_paid'  => (float) $pdo->query('SELECT COALESCE(SUM(amount),0) FROM wallet_transactions WHERE tx_type="credit" AND category="commission"')->fetchColumn(),
        ];

        $campaignStats = $pdo->query(
            "SELECT c.id, c.title, c.category, c.status, c.commission_amount,
                    COUNT(a.id) AS total_apps,
                    SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_apps,
                    SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_apps,
                    SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_apps,
                    SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_apps
             FROM campaigns c
             LEFT JOIN applications a ON a.campaign_id = c.id
             GROUP BY c.id
             ORDER BY total_apps DESC, c.id DESC"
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
                    (SELECT ma.checked_in_at FROM manager_attendance ma WHERE ma.user_id = u.id AND ma.work_date = CURDATE() LIMIT 1) AS today_checked_in_at,
                    (SELECT ma.checked_out_at FROM manager_attendance ma WHERE ma.user_id = u.id AND ma.work_date = CURDATE() LIMIT 1) AS today_checked_out_at,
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
                        WHEN u.availability_status IN ('online','busy','take_break') AND u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL {$hbTtl} SECOND)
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
                SUM(CASE WHEN status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending","Verification Successful","Verification Failed","Re-Verify") THEN 1 ELSE 0 END) AS active_assigned,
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

        $attStmt = $pdo->prepare(
            'SELECT work_date, checked_in_at, checked_out_at, total_active_seconds, check_in_ip
             FROM manager_attendance
             WHERE user_id = ?
             ORDER BY work_date DESC LIMIT 14'
        );
        $attStmt->execute([$managerId]);
        $attendanceHistory = $attStmt->fetchAll();
        $todayAttRow = AuthEngine::getTodayAttendance($pdo, $managerId);

        return [
            'profile'             => $profile,
            'metrics'             => $metrics,
            'today_attendance'    => AuthEngine::formatAttendancePayload($todayAttRow),
            'attendance_history'  => $attendanceHistory,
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
             INNER JOIN campaigns c ON c.id = a.campaign_id
             WHERE (a.status = "Queued" OR (a.status = "Re-Verify" AND a.assigned_manager_id IS NULL))
               AND (
                   (COALESCE(c.settings_json, "") NOT LIKE \'%"restrict_managers":true%\' AND NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id))
                   OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ? AND cm.can_view_leads = 1)
               )'
        );
        $pendingQueueStmt->execute([$managerId]);
        $pendingQueue = (int) $pendingQueueStmt->fetchColumn();

        $liveCampStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM campaigns c
             WHERE c.status = "published"
               AND (
                   (COALESCE(c.settings_json, "") NOT LIKE \'%"restrict_managers":true%\' AND NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = c.id))
                   OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = c.id AND cm.manager_id = ? AND cm.can_view_leads = 1)
               )'
        );
        $liveCampStmt->execute([$managerId]);
        $liveCampaignsCount = (int) $liveCampStmt->fetchColumn();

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
            'live_campaigns'      => $liveCampaignsCount,
            'profile'             => $detail['profile'],
            'metrics'             => $detail['metrics'],
            'today_attendance'    => $detail['today_attendance'],
            'attendance_history'  => $detail['attendance_history'],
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

        $inProgA = self::inProgressExpr('a');
        $queuedA = self::queuedOnlyExpr('a');
        $sStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total_submitted,
                    SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress,
                    SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                    SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Pending Admin Review','Verification Pending','In Review') THEN 1 ELSE 0 END) AS pending_total,
                    SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                    SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS on_hold_count
             FROM applications a WHERE a.agent_id = ?"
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
                'queued_count'    => (int) ($summary['queued_count'] ?? 0),
                'pending_count'   => (int) ($summary['pending_total'] ?? 0),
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

        $inProgA = self::inProgressExpr('a');
        $queuedA = self::queuedOnlyExpr('a');
        $statsStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total_submitted,
                    SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress,
                    SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                    SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count
             FROM applications a WHERE a.agent_id = ?"
        );
        $statsStmt->execute([$agentId]);
        $stats = $statsStmt->fetch() ?: [];

        $liveStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM campaigns c
             LEFT JOIN campaign_agent_access caa ON caa.campaign_id = c.id AND caa.agent_id = ?
             WHERE c.status = "published"
               AND (c.starts_at IS NULL OR c.starts_at <= NOW())
               AND (c.ends_at IS NULL OR c.ends_at >= NOW())
               AND (c.visibility IN ("public", "need_approval") OR (c.visibility = "private" AND caa.status = "approved"))'
        );
        $liveStmt->execute([$agentId]);
        $liveCount = (int) $liveStmt->fetchColumn();

        return [
            'wallet'          => $wallet,
            'active_campaigns'=> $liveCount,
            'total_submitted' => (int) ($stats['total_submitted'] ?? 0),
            'in_progress'     => (int) ($stats['in_progress'] ?? 0),
            'queued_count'    => (int) ($stats['queued_count'] ?? 0),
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
        $inProgA = self::inProgressExpr('a');
        $queuedA = self::queuedOnlyExpr('a');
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
                           SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                           SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                           SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted','Re-Verify') THEN 1 ELSE 0 END) AS pending_done,
                           SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                           SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                           SUM(CASE WHEN a.status = 'Draft' THEN 1 ELSE 0 END) AS drafts_count,
                           SUM(CASE WHEN a.status IN ('OTP Required', 'Verification Pending') THEN 1 ELSE 0 END) AS otp_pending_count,
                           COALESCE(SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS filtered_commission,
                           COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type = 'credit' AND wt.category = 'commission'), 0) AS total_earned,
                           COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type = 'debit'), 0) AS total_debits,
                           COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.user_id = u.id AND wr.status IN ('pending','approved')), 0) AS pending_withdrawals,
                           COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.user_id = u.id AND wr.status = 'paid'), 0) AS paid_withdrawals,
                           COALESCE((SELECT COUNT(*) FROM application_reviews rv WHERE rv.reviewee_id = u.id OR (rv.reviewer_id = u.id AND rv.reviewee_id IS NULL)), 0) AS reviews_count,
                           COALESCE((SELECT ROUND(AVG(rv.overall_rating), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_rating,
                           COALESCE((SELECT ROUND(AVG(rv.q_behavior), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_behavior,
                           COALESCE((SELECT ROUND(AVG(rv.q_professionalism), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_professionalism,
                           COALESCE((SELECT ROUND(AVG(rv.q_communication), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_communication,
                           COALESCE((SELECT ROUND(AVG(rv.q_speed), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_speed
                    FROM users u
                    INNER JOIN roles r ON r.id = u.role_id AND r.slug = 'field_agent'
                    LEFT JOIN applications a ON a.agent_id = u.id AND {$appFilter['sql']}
                    {$whereUser}
                    GROUP BY u.id
                    ORDER BY in_progress_count DESC, total_done DESC, approved_done DESC, u.id DESC
                    LIMIT 500";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge($appFilter['params'], $uParams));
            $rows = $stmt->fetchAll();

            $sumTotal = 0;
            $sumApproved = 0;
            $sumInProgress = 0;
            $sumQueued = 0;
            $sumPending = 0;
            $sumRejected = 0;
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['total_done'] = (int) ($r['total_done'] ?? 0);
                $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
                $r['in_progress_count'] = (int) ($r['in_progress_count'] ?? 0);
                $r['queued_count'] = (int) ($r['queued_count'] ?? 0);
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
                $r['reviews_count'] = (int) ($r['reviews_count'] ?? 0);
                $r['avg_rating'] = round((float) ($r['avg_rating'] ?? 0), 2);
                $r['avg_behavior'] = round((float) ($r['avg_behavior'] ?? 0), 2);
                $r['avg_professionalism'] = round((float) ($r['avg_professionalism'] ?? 0), 2);
                $r['avg_communication'] = round((float) ($r['avg_communication'] ?? 0), 2);
                $r['avg_speed'] = round((float) ($r['avg_speed'] ?? 0), 2);
                $sumTotal += $r['total_done'];
                $sumApproved += $r['approved_done'];
                $sumInProgress += $r['in_progress_count'];
                $sumQueued += $r['queued_count'];
                $sumPending += $r['pending_done'];
                $sumRejected += $r['rejected_count'];
            }
            return [
                'type' => 'agents',
                'summary' => [
                    'entities' => count($rows),
                    'total_done' => $sumTotal,
                    'approved_done' => $sumApproved,
                    'in_progress_count' => $sumInProgress,
                    'queued_count' => $sumQueued,
                    'pending_done' => $sumPending,
                    'rejected_count' => $sumRejected,
                ],
                'rows' => $rows,
            ];
        }

        if ($type === 'managers') {
            $whereMgr = ' WHERE 1=1';
            $mParams = [];
            if ($statusFilter !== '' && in_array($statusFilter, ['active', 'inactive', 'suspended', 'online', 'busy', 'take_break', 'offline'], true)) {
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
                               WHEN u.availability_status IN ('online','busy','take_break') AND u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL {$hbTtl} SECOND)
                               THEN u.availability_status
                               ELSE 'offline'
                           END AS availability_status,
                           (SELECT ma.checked_in_at FROM manager_attendance ma WHERE ma.user_id = u.id AND ma.work_date = CURDATE() LIMIT 1) AS today_checked_in_at,
                           (SELECT ma.checked_out_at FROM manager_attendance ma WHERE ma.user_id = u.id AND ma.work_date = CURDATE() LIMIT 1) AS today_checked_out_at,
                           u.max_active_leads, u.daily_target, u.monthly_target, u.last_heartbeat_at, u.last_login_at,
                           COUNT(a.id) AS total_handled,
                           SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Verification Pending') THEN 1 ELSE 0 END) AS active_assigned,
                           SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                           SUM(CASE WHEN a.status IN ('Assigned','Re-Verify') AND NOT {$inProgA} THEN 1 ELSE 0 END) AS queued_count,
                           SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved') THEN 1 ELSE 0 END) AS completed_done,
                           SUM(CASE WHEN a.status = 'Approved' THEN 1 ELSE 0 END) AS approved_done,
                           SUM(CASE WHEN a.status IN ('Pending Admin Review','Processing Completed','In Review','Verification Successful') THEN 1 ELSE 0 END) AS pending_review,
                           SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                           SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                           SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved','Rejected') AND DATE(COALESCE(a.approved_at, a.completed_at, a.updated_at)) = CURDATE() THEN 1 ELSE 0 END) AS today_completed,
                           SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved','Rejected') AND DATE_FORMAT(COALESCE(a.approved_at, a.completed_at, a.updated_at), '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m') THEN 1 ELSE 0 END) AS month_completed,
                           (SELECT COUNT(*) FROM application_otp_requests r2 WHERE r2.requested_by = u.id) AS otp_requests_handled,
                           COALESCE((SELECT COUNT(*) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS reviews_count,
                           COALESCE((SELECT ROUND(AVG(rv.overall_rating), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_rating,
                           COALESCE((SELECT ROUND(AVG(rv.q_behavior), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_behavior,
                           COALESCE((SELECT ROUND(AVG(rv.q_professionalism), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_professionalism,
                           COALESCE((SELECT ROUND(AVG(rv.q_communication), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_communication,
                           COALESCE((SELECT ROUND(AVG(rv.q_speed), 2) FROM application_reviews rv WHERE rv.reviewee_id = u.id), 0) AS avg_speed
                    FROM users u
                    INNER JOIN roles r ON r.id = u.role_id AND r.slug = 'backend_manager'
                    LEFT JOIN applications a ON a.assigned_manager_id = u.id AND {$appFilter['sql']}
                    {$whereMgr}
                    GROUP BY u.id
                    ORDER BY in_progress_count DESC, completed_done DESC, total_handled DESC, u.id DESC
                    LIMIT 500";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge($appFilter['params'], $mParams));
            $rows = $stmt->fetchAll();

            $sumHandled = 0;
            $sumCompleted = 0;
            $sumInProgress = 0;
            $sumQueued = 0;
            $sumActive = 0;
            $sumRejected = 0;
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['max_active_leads'] = (int) ($r['max_active_leads'] ?? 5);
                $r['daily_target'] = (int) ($r['daily_target'] ?? 10);
                $r['monthly_target'] = (int) ($r['monthly_target'] ?? 200);
                $r['total_handled'] = (int) ($r['total_handled'] ?? 0);
                $r['active_assigned'] = (int) ($r['active_assigned'] ?? 0);
                $r['in_progress_count'] = (int) ($r['in_progress_count'] ?? 0);
                $r['queued_count'] = (int) ($r['queued_count'] ?? 0);
                $r['completed_done'] = (int) ($r['completed_done'] ?? 0);
                $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
                $r['pending_review'] = (int) ($r['pending_review'] ?? 0);
                $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
                $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
                $r['today_completed'] = (int) ($r['today_completed'] ?? 0);
                $r['month_completed'] = (int) ($r['month_completed'] ?? 0);
                $r['otp_requests_handled'] = (int) ($r['otp_requests_handled'] ?? 0);
                $r['reviews_count'] = (int) ($r['reviews_count'] ?? 0);
                $r['avg_rating'] = round((float) ($r['avg_rating'] ?? 0), 2);
                $r['avg_behavior'] = round((float) ($r['avg_behavior'] ?? 0), 2);
                $r['avg_professionalism'] = round((float) ($r['avg_professionalism'] ?? 0), 2);
                $r['avg_communication'] = round((float) ($r['avg_communication'] ?? 0), 2);
                $r['avg_speed'] = round((float) ($r['avg_speed'] ?? 0), 2);
                $r['daily_progress_pct'] = $r['daily_target'] > 0 ? min(100, (int) round(($r['today_completed'] / $r['daily_target']) * 100)) : 100;
                $r['monthly_progress_pct'] = $r['monthly_target'] > 0 ? min(100, (int) round(($r['month_completed'] / $r['monthly_target']) * 100)) : 100;
                $r['completion_rate'] = $r['total_handled'] > 0 ? round(($r['completed_done'] / $r['total_handled']) * 100, 1) : 0.0;
                $sumHandled += $r['total_handled'];
                $sumCompleted += $r['completed_done'];
                $sumInProgress += $r['in_progress_count'];
                $sumQueued += $r['queued_count'];
                $sumActive += $r['active_assigned'];
                $sumRejected += $r['rejected_count'];
            }
            return [
                'type' => 'managers',
                'summary' => [
                    'entities' => count($rows),
                    'total_done' => $sumHandled,
                    'approved_done' => $sumCompleted,
                    'in_progress_count' => $sumInProgress,
                    'queued_count' => $sumQueued,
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
                           SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                           SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                           SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted','Re-Verify') THEN 1 ELSE 0 END) AS pending_done,
                           SUM(CASE WHEN a.status = 'On Hold' THEN 1 ELSE 0 END) AS hold_count,
                           SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                           SUM(CASE WHEN a.status = 'Draft' THEN 1 ELSE 0 END) AS drafts_count,
                           COALESCE(SUM(CASE WHEN a.status IN ('Approved', 'Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS total_payout,
                           (SELECT COUNT(*) FROM campaign_agent_access caa WHERE caa.campaign_id = c.id AND caa.status = 'approved') AS approved_agents,
                           (SELECT COUNT(*) FROM campaign_agent_access caa WHERE caa.campaign_id = c.id AND caa.status = 'pending') AS pending_access,
                           (SELECT COUNT(*) FROM application_reviews rv WHERE rv.campaign_id = c.id) AS reviews_count,
                           COALESCE((SELECT ROUND(AVG(rv.overall_rating), 2) FROM application_reviews rv WHERE rv.campaign_id = c.id), 0) AS avg_rating
                    FROM campaigns c
                    LEFT JOIN applications a ON a.campaign_id = c.id AND {$appFilter['sql']}
                    {$whereCamp}
                    GROUP BY c.id
                    ORDER BY in_progress_count DESC, total_done DESC, c.id DESC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge($appFilter['params'], $cParams));
            $rows = $stmt->fetchAll();

            $sumTotal = 0;
            $sumApproved = 0;
            $sumInProgress = 0;
            $sumQueued = 0;
            $sumPending = 0;
            $sumRejected = 0;
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['commission_amount'] = round((float) ($r['commission_amount'] ?? 0), 2);
                $r['total_done'] = (int) ($r['total_done'] ?? 0);
                $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
                $r['in_progress_count'] = (int) ($r['in_progress_count'] ?? 0);
                $r['queued_count'] = (int) ($r['queued_count'] ?? 0);
                $r['pending_done'] = (int) ($r['pending_done'] ?? 0);
                $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
                $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
                $r['drafts_count'] = (int) ($r['drafts_count'] ?? 0);
                $r['total_payout'] = round((float) ($r['total_payout'] ?? 0), 2);
                $r['approved_agents'] = (int) ($r['approved_agents'] ?? 0);
                $r['pending_access'] = (int) ($r['pending_access'] ?? 0);
                $r['reviews_count'] = (int) ($r['reviews_count'] ?? 0);
                $r['avg_rating'] = round((float) ($r['avg_rating'] ?? 0), 2);
                $r['approval_rate'] = $r['total_done'] > 0 ? round(($r['approved_done'] / $r['total_done']) * 100, 1) : 0.0;
                $sumTotal += $r['total_done'];
                $sumApproved += $r['approved_done'];
                $sumInProgress += $r['in_progress_count'];
                $sumQueued += $r['queued_count'];
                $sumPending += $r['pending_done'] + $r['queued_count'];
                $sumRejected += $r['rejected_count'];
            }
            return [
                'type' => 'campaigns',
                'summary' => [
                    'entities' => count($rows),
                    'total_done' => $sumTotal,
                    'approved_done' => $sumApproved,
                    'in_progress_count' => $sumInProgress,
                    'queued_count' => $sumQueued,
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
                       SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                       SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                       SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted','Re-Verify') THEN 1 ELSE 0 END) AS pending_done,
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
        $sumInProgress = 0;
        $sumQueued = 0;
        $sumPending = 0;
        $sumRejected = 0;
        foreach ($rows as &$r) {
            $r['total_done'] = (int) ($r['total_done'] ?? 0);
            $r['approved_done'] = (int) ($r['approved_done'] ?? 0);
            $r['in_progress_count'] = (int) ($r['in_progress_count'] ?? 0);
            $r['queued_count'] = (int) ($r['queued_count'] ?? 0);
            $r['pending_done'] = (int) ($r['pending_done'] ?? 0);
            $r['hold_count'] = (int) ($r['hold_count'] ?? 0);
            $r['rejected_count'] = (int) ($r['rejected_count'] ?? 0);
            $r['drafts_count'] = (int) ($r['drafts_count'] ?? 0);
            $r['active_agents'] = (int) ($r['active_agents'] ?? 0);
            $r['active_managers'] = (int) ($r['active_managers'] ?? 0);
            $r['commission_credited'] = round((float) ($r['commission_credited'] ?? 0), 2);
            $r['approval_rate'] = $r['total_done'] > 0 ? round(($r['approved_done'] / $r['total_done']) * 100, 1) : 0.0;
            $sumTotal += $r['total_done'];
            $sumApproved += $r['approved_done'];
            $sumInProgress += $r['in_progress_count'];
            $sumQueued += $r['queued_count'];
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
                'in_progress_count' => $sumInProgress,
                'queued_count' => $sumQueued,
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
        $progressCase = self::progressStateExpr('a');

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
                    ({$progressCase}) AS progress_state,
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

    public static function subReportMap(): array
    {
        return [
            'agents' => [
                'in_progress_leads' => 'Live In-Progress Leads',
                'agent_campaigns'   => 'Campaign-wise Breakdown',
                'agent_timeline'    => 'Date / Time-wise Activity',
                'agent_leads'       => 'Lead Submissions Log',
                'agent_wallet'      => 'Wallet & Payout Summary',
                'reviews_log'       => 'Ratings & Survey Feedback',
            ],
            'managers' => [
                'in_progress_leads' => 'Live In-Progress Leads',
                'manager_campaigns' => 'Campaign-wise Workload',
                'manager_targets'   => 'Daily & Monthly Targets',
                'manager_otp'       => 'OTP Verification Activity',
                'manager_leads'     => 'Processed Leads Log',
                'reviews_log'       => 'Ratings & Survey Feedback',
            ],
            'overall' => [
                'in_progress_leads' => 'Live In-Progress Leads',
                'overall_status'    => 'Status Funnel Breakdown',
                'overall_hourly'    => 'Hourly Time-Slot Traffic',
                'overall_campaigns' => 'Campaign Performance Summary',
                'overall_audit'     => 'Platform Audit & Activity Logs',
                'reviews_log'       => 'Ratings & Survey Feedback',
            ],
            'campaigns' => [
                'in_progress_leads' => 'Live In-Progress Leads',
                'campaign_agents'   => 'Agent-wise Breakdown',
                'campaign_timeline' => 'Date & Time-wise Trend',
                'campaign_access'   => 'Access & Offer Requests',
                'campaign_leads'    => 'Campaign Leads Log',
                'reviews_log'       => 'Ratings & Survey Feedback',
            ],
        ];
    }

    public static function generateSubReport(string $type, string $subType, array $filters = []): array
    {
        $pdo = Database::pdo();
        $map = self::subReportMap();
        $type = isset($map[$type]) ? $type : 'agents';
        if (!isset($map[$type][$subType])) {
            $subType = (string) array_key_first($map[$type]);
        }

        $hbTtl = max(30, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90));
        $appFilter = self::buildAppFilterSql($filters, 'a');
        $inProgA = self::inProgressExpr('a');
        $queuedA = self::queuedOnlyExpr('a');
        $progressCase = self::progressStateExpr('a');
        $search = trim((string) ($filters['sub_search'] ?? $filters['search'] ?? ''));
        $groupBy = in_array(($filters['group_by'] ?? 'daily'), ['daily', 'hourly', 'monthly'], true)
            ? (string) $filters['group_by']
            : 'daily';
        $periodExpr = match ($groupBy) {
            'hourly'  => "DATE_FORMAT(a.created_at, '%H:00')",
            'monthly' => "DATE_FORMAT(a.created_at, '%Y-%m')",
            default   => "DATE(a.created_at)",
        };

        $columns = [];
        $rows = [];

        switch ($subType) {
            case 'in_progress_leads':
                $columns = [
                    ['key' => 'app_uid', 'label' => 'App ID', 'type' => 'text'],
                    ['key' => 'progress_state', 'label' => 'Progress State', 'type' => 'text'],
                    ['key' => 'status', 'label' => 'Current Stage', 'type' => 'text'],
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'agent_code', 'label' => 'Agent Code', 'type' => 'text'],
                    ['key' => 'agent_name', 'label' => 'Agent Name', 'type' => 'text'],
                    ['key' => 'manager_name', 'label' => 'Manager', 'type' => 'text'],
                    ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text'],
                    ['key' => 'chat_count', 'label' => 'Chat Msgs', 'type' => 'int'],
                    ['key' => 'pending_otp_count', 'label' => 'Pending OTPs', 'type' => 'int'],
                    ['key' => 'last_activity_at', 'label' => 'Last Activity', 'type' => 'text'],
                ];
                $extraWhere = '';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere = ' AND (a.app_uid LIKE ? OR a.customer_name LIKE ? OR c.title LIKE ? OR ag.full_name LIKE ? OR COALESCE(ag.agent_code, "") LIKE ? OR COALESCE(mg.full_name, "") LIKE ? OR a.status LIKE ?)';
                    array_push($extraParams, $like, $like, $like, $like, $like, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT a.app_uid, 'In Progress' AS progress_state, a.status,
                            c.title AS campaign_title,
                            COALESCE(ag.agent_code, CONCAT('AG', LPAD(ag.id, 4, '0'))) AS agent_code,
                            ag.full_name AS agent_name,
                            COALESCE(mg.full_name, 'Unassigned') AS manager_name,
                            a.customer_name,
                            (SELECT COUNT(*) FROM application_notes an WHERE an.application_id = a.id AND an.is_internal = 0 AND an.message_type IN ('text','document')) AS chat_count,
                            (SELECT COUNT(*) FROM application_otp_requests r WHERE r.application_id = a.id AND r.status = 'pending') AS pending_otp_count,
                            GREATEST(COALESCE((SELECT MAX(an2.created_at) FROM application_notes an2 WHERE an2.application_id = a.id), a.updated_at), a.updated_at) AS last_activity_at
                     FROM applications a
                     INNER JOIN campaigns c ON c.id = a.campaign_id
                     INNER JOIN users ag ON ag.id = a.agent_id
                     LEFT JOIN users mg ON mg.id = a.assigned_manager_id
                     WHERE {$inProgA} AND {$appFilter['sql']} {$extraWhere}
                     ORDER BY last_activity_at DESC, a.id DESC
                     LIMIT 500"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                break;

            case 'agent_campaigns':
            case 'campaign_agents':
                $columns = [
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                    ['key' => 'agent_code', 'label' => 'Agent Code', 'type' => 'text'],
                    ['key' => 'agent_id', 'label' => 'Agent ID', 'type' => 'int'],
                    ['key' => 'agent_name', 'label' => 'Agent Name', 'type' => 'text'],
                    ['key' => 'total_done', 'label' => 'Total Done', 'type' => 'int'],
                    ['key' => 'in_progress_count', 'label' => 'In Progress', 'type' => 'int'],
                    ['key' => 'queued_count', 'label' => 'Queued', 'type' => 'int'],
                    ['key' => 'approved_done', 'label' => 'Approved', 'type' => 'int'],
                    ['key' => 'pending_done', 'label' => 'Pending', 'type' => 'int'],
                    ['key' => 'rejected_count', 'label' => 'Rejected', 'type' => 'int'],
                    ['key' => 'earned_commission', 'label' => 'Commission', 'type' => 'money'],
                ];
                $extraWhere = '';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere = ' AND (c.title LIKE ? OR c.category LIKE ? OR u.full_name LIKE ? OR COALESCE(u.agent_code, "") LIKE ? OR CAST(u.id AS CHAR) = ?)';
                    array_push($extraParams, $like, $like, $like, $like, $search);
                }
                $orderBy = $subType === 'campaign_agents' ? 'c.title ASC, total_done DESC' : 'total_done DESC, c.title ASC';
                $stmt = $pdo->prepare(
                    "SELECT c.id AS campaign_id, c.title AS campaign_title, c.category,
                            u.id AS agent_id, COALESCE(u.agent_code, CONCAT('AG', LPAD(u.id, 4, '0'))) AS agent_code,
                            u.full_name AS agent_name,
                            COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                            SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                            SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                            SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_done,
                            SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted','Re-Verify') THEN 1 ELSE 0 END) AS pending_done,
                            SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                            COALESCE(SUM(CASE WHEN a.status IN ('Approved','Completed') THEN a.commission_snapshot ELSE 0 END), 0) AS earned_commission
                     FROM applications a
                     INNER JOIN campaigns c ON c.id = a.campaign_id
                     INNER JOIN users u ON u.id = a.agent_id
                     WHERE {$appFilter['sql']} {$extraWhere}
                     GROUP BY c.id, u.id
                     ORDER BY {$orderBy}
                     LIMIT 500"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                break;

            case 'agent_timeline':
                $columns = [
                    ['key' => 'period_label', 'label' => 'Period', 'type' => 'text'],
                    ['key' => 'agent_code', 'label' => 'Agent Code', 'type' => 'text'],
                    ['key' => 'agent_id', 'label' => 'Agent ID', 'type' => 'int'],
                    ['key' => 'agent_name', 'label' => 'Agent Name', 'type' => 'text'],
                    ['key' => 'total_done', 'label' => 'Total Done', 'type' => 'int'],
                    ['key' => 'in_progress_count', 'label' => 'In Progress', 'type' => 'int'],
                    ['key' => 'queued_count', 'label' => 'Queued', 'type' => 'int'],
                    ['key' => 'approved_done', 'label' => 'Approved', 'type' => 'int'],
                    ['key' => 'pending_done', 'label' => 'Pending', 'type' => 'int'],
                    ['key' => 'rejected_count', 'label' => 'Rejected', 'type' => 'int'],
                ];
                $extraWhere = '';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere = ' AND (u.full_name LIKE ? OR COALESCE(u.agent_code, "") LIKE ? OR CAST(u.id AS CHAR) = ? OR DATE(a.created_at) LIKE ?)';
                    array_push($extraParams, $like, $like, $search, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT {$periodExpr} AS period_label,
                            u.id AS agent_id, COALESCE(u.agent_code, CONCAT('AG', LPAD(u.id, 4, '0'))) AS agent_code,
                            u.full_name AS agent_name,
                            COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                            SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                            SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                            SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_done,
                            SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted','Re-Verify') THEN 1 ELSE 0 END) AS pending_done,
                            SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count
                     FROM applications a
                     INNER JOIN users u ON u.id = a.agent_id
                     WHERE {$appFilter['sql']} {$extraWhere}
                     GROUP BY period_label, u.id
                     ORDER BY period_label DESC, total_done DESC
                     LIMIT 500"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                break;

            case 'agent_leads':
            case 'manager_leads':
            case 'campaign_leads':
                $columns = [
                    ['key' => 'app_uid', 'label' => 'App ID', 'type' => 'text'],
                    ['key' => 'progress_state', 'label' => 'Progress State', 'type' => 'text'],
                    ['key' => 'status', 'label' => 'Current Stage', 'type' => 'text'],
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'agent_code', 'label' => 'Agent Code', 'type' => 'text'],
                    ['key' => 'agent_name', 'label' => 'Agent Name', 'type' => 'text'],
                    ['key' => 'manager_name', 'label' => 'Manager', 'type' => 'text'],
                    ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text'],
                    ['key' => 'customer_mobile', 'label' => 'Customer Mobile', 'type' => 'text'],
                    ['key' => 'chat_count', 'label' => 'Chat Msgs', 'type' => 'int'],
                    ['key' => 'commission_snapshot', 'label' => 'Commission', 'type' => 'money'],
                    ['key' => 'created_at', 'label' => 'Submitted At', 'type' => 'text'],
                ];
                $extraWhere = $subType === 'manager_leads' ? ' AND a.assigned_manager_id IS NOT NULL' : '';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere .= ' AND (a.app_uid LIKE ? OR a.customer_name LIKE ? OR a.customer_mobile LIKE ? OR c.title LIKE ? OR ag.full_name LIKE ? OR COALESCE(ag.agent_code, "") LIKE ? OR COALESCE(mg.full_name, "") LIKE ? OR a.status LIKE ?)';
                    array_push($extraParams, $like, $like, $like, $like, $like, $like, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT a.app_uid, ({$progressCase}) AS progress_state, a.status,
                            c.title AS campaign_title,
                            COALESCE(ag.agent_code, CONCAT('AG', LPAD(ag.id, 4, '0'))) AS agent_code,
                            ag.full_name AS agent_name, COALESCE(mg.full_name, 'Unassigned') AS manager_name,
                            a.customer_name, a.customer_mobile,
                            (SELECT COUNT(*) FROM application_notes an WHERE an.application_id = a.id AND an.is_internal = 0 AND an.message_type IN ('text','document')) AS chat_count,
                            a.commission_snapshot, a.created_at
                     FROM applications a
                     INNER JOIN campaigns c ON c.id = a.campaign_id
                     INNER JOIN users ag ON ag.id = a.agent_id
                     LEFT JOIN users mg ON mg.id = a.assigned_manager_id
                     WHERE {$appFilter['sql']} {$extraWhere}
                     ORDER BY ({$inProgA}) DESC, a.id DESC
                     LIMIT 500"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                break;

            case 'agent_wallet':
                $columns = [
                    ['key' => 'agent_code', 'label' => 'Agent Code', 'type' => 'text'],
                    ['key' => 'agent_id', 'label' => 'Agent ID', 'type' => 'int'],
                    ['key' => 'agent_name', 'label' => 'Agent Name', 'type' => 'text'],
                    ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                    ['key' => 'total_credits', 'label' => 'Total Credited', 'type' => 'money'],
                    ['key' => 'total_debits', 'label' => 'Total Debited', 'type' => 'money'],
                    ['key' => 'pending_withdrawals', 'label' => 'Pending Withdrawals', 'type' => 'money'],
                    ['key' => 'paid_withdrawals', 'label' => 'Paid Withdrawals', 'type' => 'money'],
                    ['key' => 'available_balance', 'label' => 'Available Balance', 'type' => 'money'],
                ];
                $extraWhere = ' WHERE 1=1';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere .= ' AND (u.full_name LIKE ? OR COALESCE(u.agent_code, "") LIKE ? OR CAST(u.id AS CHAR) = ? OR u.mobile LIKE ?)';
                    array_push($extraParams, $like, $like, $search, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT u.id AS agent_id, COALESCE(u.agent_code, CONCAT('AG', LPAD(u.id, 4, '0'))) AS agent_code,
                            u.full_name AS agent_name, u.status,
                            COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type = 'credit'), 0) AS total_credits,
                            COALESCE((SELECT SUM(wt.amount) FROM wallet_transactions wt WHERE wt.user_id = u.id AND wt.tx_type = 'debit'), 0) AS total_debits,
                            COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.user_id = u.id AND wr.status IN ('pending','approved')), 0) AS pending_withdrawals,
                            COALESCE((SELECT SUM(wr.amount) FROM withdrawal_requests wr WHERE wr.user_id = u.id AND wr.status = 'paid'), 0) AS paid_withdrawals
                     FROM users u
                     INNER JOIN roles r ON r.id = u.role_id AND r.slug = 'field_agent'
                     {$extraWhere}
                     ORDER BY total_credits DESC, u.id DESC
                     LIMIT 500"
                );
                $stmt->execute($extraParams);
                $rows = $stmt->fetchAll();
                foreach ($rows as &$r) {
                    $r['available_balance'] = round(max(0.0, (float) $r['total_credits'] - (float) $r['total_debits'] - (float) $r['pending_withdrawals']), 2);
                }
                unset($r);
                break;

            case 'manager_campaigns':
                $columns = [
                    ['key' => 'manager_id', 'label' => 'Manager ID', 'type' => 'int'],
                    ['key' => 'manager_name', 'label' => 'Manager Name', 'type' => 'text'],
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'total_handled', 'label' => 'Handled', 'type' => 'int'],
                    ['key' => 'active_assigned', 'label' => 'Active', 'type' => 'int'],
                    ['key' => 'completed_done', 'label' => 'Completed', 'type' => 'int'],
                    ['key' => 'approved_done', 'label' => 'Approved', 'type' => 'int'],
                    ['key' => 'pending_review', 'label' => 'Pending Review', 'type' => 'int'],
                    ['key' => 'rejected_count', 'label' => 'Rejected', 'type' => 'int'],
                ];
                $extraWhere = '';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere = ' AND (mg.full_name LIKE ? OR c.title LIKE ? OR CAST(mg.id AS CHAR) = ?)';
                    array_push($extraParams, $like, $like, $search);
                }
                $stmt = $pdo->prepare(
                    "SELECT mg.id AS manager_id, mg.full_name AS manager_name, c.title AS campaign_title,
                            COUNT(a.id) AS total_handled,
                            SUM(CASE WHEN a.status IN ('Assigned','Processing','OTP Required','Documents Required','Verification Pending') THEN 1 ELSE 0 END) AS active_assigned,
                            SUM(CASE WHEN a.status IN ('Processing Completed','Pending Admin Review','Completed','In Review','Approved') THEN 1 ELSE 0 END) AS completed_done,
                            SUM(CASE WHEN a.status = 'Approved' THEN 1 ELSE 0 END) AS approved_done,
                            SUM(CASE WHEN a.status IN ('Pending Admin Review','Processing Completed','In Review','Verification Successful') THEN 1 ELSE 0 END) AS pending_review,
                            SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count
                     FROM applications a
                     INNER JOIN users mg ON mg.id = a.assigned_manager_id
                     INNER JOIN campaigns c ON c.id = a.campaign_id
                     WHERE a.assigned_manager_id IS NOT NULL AND {$appFilter['sql']} {$extraWhere}
                     GROUP BY mg.id, c.id
                     ORDER BY total_handled DESC
                     LIMIT 500"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                break;

            case 'manager_targets':
                $columns = [
                    ['key' => 'manager_id', 'label' => 'Manager ID', 'type' => 'int'],
                    ['key' => 'manager_name', 'label' => 'Manager Name', 'type' => 'text'],
                    ['key' => 'availability_status', 'label' => 'Availability', 'type' => 'text'],
                    ['key' => 'active_assigned', 'label' => 'Active Leads', 'type' => 'int'],
                    ['key' => 'max_active_leads', 'label' => 'Max Limit', 'type' => 'int'],
                    ['key' => 'today_completed', 'label' => 'Today Done', 'type' => 'int'],
                    ['key' => 'daily_target', 'label' => 'Daily Target', 'type' => 'int'],
                    ['key' => 'daily_progress_pct', 'label' => 'Daily Progress %', 'type' => 'percent'],
                    ['key' => 'month_completed', 'label' => 'Month Done', 'type' => 'int'],
                    ['key' => 'monthly_target', 'label' => 'Monthly Target', 'type' => 'int'],
                    ['key' => 'monthly_progress_pct', 'label' => 'Monthly Progress %', 'type' => 'percent'],
                ];
                $mgrMain = self::generateReport('managers', array_merge($filters, ['search' => $search]));
                foreach ($mgrMain['rows'] as $mr) {
                    $rows[] = [
                        'manager_id'           => $mr['id'],
                        'manager_name'         => $mr['full_name'],
                        'availability_status'  => $mr['availability_status'],
                        'active_assigned'      => $mr['active_assigned'],
                        'max_active_leads'     => $mr['max_active_leads'],
                        'today_completed'      => $mr['today_completed'],
                        'daily_target'         => $mr['daily_target'],
                        'daily_progress_pct'   => $mr['daily_progress_pct'],
                        'month_completed'      => $mr['month_completed'],
                        'monthly_target'       => $mr['monthly_target'],
                        'monthly_progress_pct' => $mr['monthly_progress_pct'],
                    ];
                }
                break;

            case 'manager_otp':
                $columns = [
                    ['key' => 'request_uid', 'label' => 'OTP Req ID', 'type' => 'text'],
                    ['key' => 'app_uid', 'label' => 'App ID', 'type' => 'text'],
                    ['key' => 'manager_name', 'label' => 'Manager', 'type' => 'text'],
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'agent_name', 'label' => 'Agent', 'type' => 'text'],
                    ['key' => 'purpose_label', 'label' => 'Purpose', 'type' => 'text'],
                    ['key' => 'status', 'label' => 'OTP Status', 'type' => 'text'],
                    ['key' => 'created_at', 'label' => 'Requested At', 'type' => 'text'],
                    ['key' => 'verified_at', 'label' => 'Verified At', 'type' => 'text'],
                ];
                $otpWhere = '1=1';
                $otpParams = [];
                if (!empty($filters['campaign_id'])) {
                    $otpWhere .= ' AND o.campaign_id = ?';
                    $otpParams[] = (int) $filters['campaign_id'];
                }
                if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_from'])) {
                    $otpWhere .= ' AND DATE(o.created_at) >= ?';
                    $otpParams[] = (string) $filters['date_from'];
                }
                if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_to'])) {
                    $otpWhere .= ' AND DATE(o.created_at) <= ?';
                    $otpParams[] = (string) $filters['date_to'];
                }
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $otpWhere .= ' AND (o.request_uid LIKE ? OR a.app_uid LIKE ? OR mg.full_name LIKE ? OR ag.full_name LIKE ? OR c.title LIKE ? OR o.status LIKE ?)';
                    array_push($otpParams, $like, $like, $like, $like, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT o.request_uid, a.app_uid, mg.full_name AS manager_name, c.title AS campaign_title,
                            ag.full_name AS agent_name, o.purpose_label, o.status, o.created_at, COALESCE(o.verified_at, '-') AS verified_at
                     FROM application_otp_requests o
                     INNER JOIN applications a ON a.id = o.application_id
                     INNER JOIN campaigns c ON c.id = o.campaign_id
                     INNER JOIN users mg ON mg.id = o.requested_by
                     INNER JOIN users ag ON ag.id = a.agent_id
                     WHERE {$otpWhere}
                     ORDER BY o.id DESC
                     LIMIT 500"
                );
                $stmt->execute($otpParams);
                $rows = $stmt->fetchAll();
                break;

            case 'overall_status':
                $columns = [
                    ['key' => 'progress_state', 'label' => 'Progress State', 'type' => 'text'],
                    ['key' => 'status', 'label' => 'System Status', 'type' => 'text'],
                    ['key' => 'total_count', 'label' => 'Total Leads', 'type' => 'int'],
                    ['key' => 'share_pct', 'label' => 'Share %', 'type' => 'percent'],
                    ['key' => 'unique_agents', 'label' => 'Unique Agents', 'type' => 'int'],
                    ['key' => 'unique_campaigns', 'label' => 'Campaigns', 'type' => 'int'],
                    ['key' => 'commission_value', 'label' => 'Commission Value', 'type' => 'money'],
                ];
                $extraWhere = '';
                $extraParams = [];
                if ($search !== '') {
                    $extraWhere = " AND (a.status LIKE ? OR ({$progressCase}) LIKE ?)";
                    $extraParams[] = '%' . $search . '%';
                    $extraParams[] = '%' . $search . '%';
                }
                $stmt = $pdo->prepare(
                    "SELECT ({$progressCase}) AS progress_state,
                            a.status, COUNT(*) AS total_count,
                            COUNT(DISTINCT a.agent_id) AS unique_agents,
                            COUNT(DISTINCT a.campaign_id) AS unique_campaigns,
                            COALESCE(SUM(a.commission_snapshot), 0) AS commission_value
                     FROM applications a
                     WHERE {$appFilter['sql']} {$extraWhere}
                     GROUP BY progress_state, a.status
                     ORDER BY total_count DESC"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                $grand = array_sum(array_map(static fn($r) => (int) $r['total_count'], $rows));
                foreach ($rows as &$r) {
                    $r['total_count'] = (int) $r['total_count'];
                    $r['share_pct'] = $grand > 0 ? round(($r['total_count'] / $grand) * 100, 1) : 0.0;
                }
                unset($r);
                break;

            case 'overall_hourly':
                $columns = [
                    ['key' => 'hour_slot', 'label' => 'Hour Slot', 'type' => 'text'],
                    ['key' => 'total_done', 'label' => 'Total Done', 'type' => 'int'],
                    ['key' => 'in_progress_count', 'label' => 'In Progress', 'type' => 'int'],
                    ['key' => 'queued_count', 'label' => 'Queued', 'type' => 'int'],
                    ['key' => 'approved_done', 'label' => 'Approved', 'type' => 'int'],
                    ['key' => 'pending_done', 'label' => 'Pending', 'type' => 'int'],
                    ['key' => 'rejected_count', 'label' => 'Rejected', 'type' => 'int'],
                    ['key' => 'active_agents', 'label' => 'Active Agents', 'type' => 'int'],
                ];
                $stmt = $pdo->prepare(
                    "SELECT DATE_FORMAT(a.created_at, '%H:00') AS hour_slot,
                            COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                            SUM(CASE WHEN {$inProgA} THEN 1 ELSE 0 END) AS in_progress_count,
                            SUM(CASE WHEN {$queuedA} THEN 1 ELSE 0 END) AS queued_count,
                            SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_done,
                            SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted','Re-Verify') THEN 1 ELSE 0 END) AS pending_done,
                            SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count,
                            COUNT(DISTINCT a.agent_id) AS active_agents
                     FROM applications a
                     WHERE {$appFilter['sql']}
                     GROUP BY hour_slot
                     ORDER BY hour_slot ASC"
                );
                $stmt->execute($appFilter['params']);
                $rows = $stmt->fetchAll();
                if ($search !== '') {
                    $qLower = strtolower($search);
                    $rows = array_values(array_filter($rows, static fn($r) => str_contains(strtolower((string) $r['hour_slot']), $qLower)));
                }
                break;

            case 'overall_campaigns':
                $columns = [
                    ['key' => 'id', 'label' => 'Campaign ID', 'type' => 'int'],
                    ['key' => 'title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                    ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                    ['key' => 'total_done', 'label' => 'Total Done', 'type' => 'int'],
                    ['key' => 'in_progress_count', 'label' => 'In Progress', 'type' => 'int'],
                    ['key' => 'queued_count', 'label' => 'Queued', 'type' => 'int'],
                    ['key' => 'approved_done', 'label' => 'Approved', 'type' => 'int'],
                    ['key' => 'pending_done', 'label' => 'Pending', 'type' => 'int'],
                    ['key' => 'rejected_count', 'label' => 'Rejected', 'type' => 'int'],
                    ['key' => 'total_payout', 'label' => 'Total Payout', 'type' => 'money'],
                ];
                $campMain = self::generateReport('campaigns', array_merge($filters, ['search' => $search]));
                $rows = $campMain['rows'];
                break;

            case 'overall_audit':
                $columns = [
                    ['key' => 'created_at', 'label' => 'Time', 'type' => 'text'],
                    ['key' => 'actor_name', 'label' => 'Actor', 'type' => 'text'],
                    ['key' => 'action', 'label' => 'Action', 'type' => 'text'],
                    ['key' => 'entity_ref', 'label' => 'Entity', 'type' => 'text'],
                    ['key' => 'details_json', 'label' => 'Details', 'type' => 'text'],
                ];
                $aWhere = '1=1';
                $aParams = [];
                if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_from'])) {
                    $aWhere .= ' AND DATE(al.created_at) >= ?';
                    $aParams[] = (string) $filters['date_from'];
                }
                if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_to'])) {
                    $aWhere .= ' AND DATE(al.created_at) <= ?';
                    $aParams[] = (string) $filters['date_to'];
                }
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $aWhere .= ' AND (COALESCE(u.full_name, "") LIKE ? OR al.action LIKE ? OR COALESCE(al.entity_type, "") LIKE ?)';
                    array_push($aParams, $like, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT al.created_at, COALESCE(u.full_name, 'System') AS actor_name, al.action,
                            CONCAT(COALESCE(al.entity_type, ''), IF(al.entity_id IS NOT NULL, CONCAT('#', al.entity_id), '')) AS entity_ref,
                            COALESCE(al.details_json, '') AS details_json
                     FROM audit_logs al
                     LEFT JOIN users u ON u.id = al.user_id
                     WHERE {$aWhere}
                     ORDER BY al.id DESC
                     LIMIT 300"
                );
                $stmt->execute($aParams);
                $rows = $stmt->fetchAll();
                break;

            case 'campaign_timeline':
                $columns = [
                    ['key' => 'period_label', 'label' => 'Period', 'type' => 'text'],
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'total_done', 'label' => 'Total Done', 'type' => 'int'],
                    ['key' => 'approved_done', 'label' => 'Approved', 'type' => 'int'],
                    ['key' => 'pending_done', 'label' => 'Pending', 'type' => 'int'],
                    ['key' => 'rejected_count', 'label' => 'Rejected', 'type' => 'int'],
                ];
                $extraWhere = '';
                $extraParams = [];
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $extraWhere = ' AND (c.title LIKE ? OR DATE(a.created_at) LIKE ?)';
                    array_push($extraParams, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT {$periodExpr} AS period_label, c.title AS campaign_title,
                            COUNT(CASE WHEN a.status != 'Draft' THEN 1 END) AS total_done,
                            SUM(CASE WHEN a.status IN ('Approved','Completed') THEN 1 ELSE 0 END) AS approved_done,
                            SUM(CASE WHEN a.status IN ('Queued','Assigned','Processing','OTP Required','Documents Required','Processing Completed','Pending Admin Review','Verification Pending','Verification Successful','In Review','New','Submitted') THEN 1 ELSE 0 END) AS pending_done,
                            SUM(CASE WHEN a.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_count
                     FROM applications a
                     INNER JOIN campaigns c ON c.id = a.campaign_id
                     WHERE {$appFilter['sql']} {$extraWhere}
                     GROUP BY period_label, c.id
                     ORDER BY period_label DESC, total_done DESC
                     LIMIT 500"
                );
                $stmt->execute(array_merge($appFilter['params'], $extraParams));
                $rows = $stmt->fetchAll();
                break;

            case 'campaign_access':
                $columns = [
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'agent_code', 'label' => 'Agent Code', 'type' => 'text'],
                    ['key' => 'agent_name', 'label' => 'Agent Name', 'type' => 'text'],
                    ['key' => 'access_status', 'label' => 'Access Status', 'type' => 'text'],
                    ['key' => 'request_note', 'label' => 'Request Note', 'type' => 'text'],
                    ['key' => 'admin_note', 'label' => 'Admin Note', 'type' => 'text'],
                    ['key' => 'updated_at', 'label' => 'Updated At', 'type' => 'text'],
                ];
                $accWhere = '1=1';
                $accParams = [];
                if (!empty($filters['campaign_id'])) {
                    $accWhere .= ' AND c.id = ?';
                    $accParams[] = (int) $filters['campaign_id'];
                }
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $accWhere .= ' AND (c.title LIKE ? OR u.full_name LIKE ? OR COALESCE(u.agent_code, "") LIKE ? OR caa.status LIKE ?)';
                    array_push($accParams, $like, $like, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT c.title AS campaign_title,
                            COALESCE(u.agent_code, CONCAT('AG', LPAD(u.id, 4, '0'))) AS agent_code,
                            u.full_name AS agent_name,
                            caa.status AS access_status,
                            COALESCE(caa.request_note, '') AS request_note,
                            COALESCE(caa.admin_note, '') AS admin_note,
                            caa.updated_at
                     FROM campaign_agent_access caa
                     INNER JOIN campaigns c ON c.id = caa.campaign_id
                     INNER JOIN users u ON u.id = caa.agent_id
                     WHERE {$accWhere}
                     ORDER BY caa.updated_at DESC
                     LIMIT 500"
                );
                $stmt->execute($accParams);
                $rows = $stmt->fetchAll();
                break;

            case 'reviews_log':
                $columns = [
                    ['key' => 'app_uid', 'label' => 'App UID', 'type' => 'text'],
                    ['key' => 'campaign_title', 'label' => 'Campaign', 'type' => 'text'],
                    ['key' => 'reviewee_name', 'label' => 'Rated Agent / Manager', 'type' => 'text'],
                    ['key' => 'reviewer_name', 'label' => 'Submitted By', 'type' => 'text'],
                    ['key' => 'reviewer_role', 'label' => 'Role', 'type' => 'text'],
                    ['key' => 'overall_rating', 'label' => 'Overall (1-5)', 'type' => 'int'],
                    ['key' => 'q_behavior', 'label' => 'Q1 Behavior (1-5)', 'type' => 'int'],
                    ['key' => 'q_professionalism', 'label' => 'Q2 Professionalism (1-5)', 'type' => 'int'],
                    ['key' => 'q_communication', 'label' => 'Q3 Communication (1-5)', 'type' => 'int'],
                    ['key' => 'q_speed', 'label' => 'Q4 Speed / Support (1-5)', 'type' => 'int'],
                    ['key' => 'admin_message', 'label' => 'Message for Admin', 'type' => 'text'],
                    ['key' => 'created_at', 'label' => 'Submitted At', 'type' => 'text'],
                ];
                $rvWhere = '1=1';
                $rvParams = [];
                if (!empty($filters['campaign_id'])) {
                    $rvWhere .= ' AND rv.campaign_id = ?';
                    $rvParams[] = (int) $filters['campaign_id'];
                }
                if (!empty($filters['date_from'])) {
                    $rvWhere .= ' AND DATE(rv.created_at) >= ?';
                    $rvParams[] = (string) $filters['date_from'];
                }
                if (!empty($filters['date_to'])) {
                    $rvWhere .= ' AND DATE(rv.created_at) <= ?';
                    $rvParams[] = (string) $filters['date_to'];
                }
                if ($search !== '') {
                    $like = '%' . $search . '%';
                    $rvWhere .= ' AND (a.app_uid LIKE ? OR c.title LIKE ? OR u1.full_name LIKE ? OR COALESCE(u2.full_name, "") LIKE ? OR COALESCE(rv.admin_message, "") LIKE ?)';
                    array_push($rvParams, $like, $like, $like, $like, $like);
                }
                $stmt = $pdo->prepare(
                    "SELECT a.app_uid, c.title AS campaign_title,
                            COALESCE(u2.full_name, '-') AS reviewee_name,
                            u1.full_name AS reviewer_name, rv.reviewer_role,
                            rv.overall_rating, rv.q_behavior, rv.q_professionalism, rv.q_communication, rv.q_speed,
                            COALESCE(rv.admin_message, '') AS admin_message,
                            rv.created_at
                     FROM application_reviews rv
                     INNER JOIN applications a ON a.id = rv.application_id
                     INNER JOIN campaigns c ON c.id = rv.campaign_id
                     INNER JOIN users u1 ON u1.id = rv.reviewer_id
                     LEFT JOIN users u2 ON u2.id = rv.reviewee_id
                     WHERE {$rvWhere}
                     ORDER BY rv.id DESC
                     LIMIT 500"
                );
                $stmt->execute($rvParams);
                $rows = $stmt->fetchAll();
                break;
        }

        return [
            'type'     => $type,
            'sub_type' => $subType,
            'title'    => $map[$type][$subType],
            'options'  => $map[$type],
            'columns'  => $columns,
            'rows'     => $rows,
        ];
    }

    public static function mainColumnSpecs(string $type): array
    {
        return match ($type) {
            'agents' => [
                'agent_code'          => ['Agent Code', 'text'],
                'id'                  => ['Agent ID', 'int'],
                'full_name'           => ['Agent Name', 'text'],
                'mobile'              => ['Mobile', 'text'],
                'email'               => ['Email', 'text'],
                'status'              => ['Account Status', 'text'],
                'total_done'          => ['Total Done', 'int'],
                'in_progress_count'   => ['In Progress', 'int'],
                'queued_count'        => ['Queued', 'int'],
                'approved_done'       => ['Approved Done', 'int'],
                'pending_done'        => ['Pending Done', 'int'],
                'rejected_count'      => ['Rejected', 'int'],
                'hold_count'          => ['On Hold', 'int'],
                'drafts_count'        => ['Drafts Saved', 'int'],
                'otp_pending_count'   => ['OTP Pending', 'int'],
                'approval_rate'       => ['Approval Rate %', 'percent'],
                'filtered_commission' => ['Filtered Earned', 'money'],
                'total_earned'        => ['Total Commission', 'money'],
                'available_balance'   => ['Available Balance', 'money'],
                'paid_withdrawals'    => ['Withdrawn Paid', 'money'],
                'reviews_count'       => ['Reviews Count', 'int'],
                'avg_rating'          => ['Avg Rating (1-5)', 'text'],
                'avg_behavior'        => ['Behavior Avg', 'text'],
                'avg_professionalism' => ['Professionalism Avg', 'text'],
                'avg_communication'   => ['Communication Avg', 'text'],
                'avg_speed'           => ['Response Speed Avg', 'text'],
                'last_login_at'       => ['Last Login', 'text'],
                'created_at'          => ['Joined Date', 'text'],
            ],
            'managers' => [
                'id'                   => ['Manager ID', 'int'],
                'full_name'            => ['Manager Name', 'text'],
                'mobile'               => ['Mobile', 'text'],
                'email'                => ['Email', 'text'],
                'availability_status'  => ['Availability', 'text'],
                'in_progress_count'    => ['In Progress', 'int'],
                'active_assigned'      => ['Active Assigned', 'int'],
                'total_handled'        => ['Total Handled', 'int'],
                'completed_done'       => ['Completed Done', 'int'],
                'approved_done'        => ['Approved Done', 'int'],
                'pending_review'       => ['Pending Review', 'int'],
                'rejected_count'       => ['Rejected', 'int'],
                'hold_count'           => ['On Hold', 'int'],
                'today_completed'      => ['Daily Done', 'int'],
                'month_completed'      => ['Monthly Done', 'int'],
                'completion_rate'      => ['Completion Rate %', 'percent'],
                'otp_requests_handled' => ['OTP Requests Handled', 'int'],
                'reviews_count'        => ['Reviews Count', 'int'],
                'avg_rating'           => ['Avg Rating (1-5)', 'text'],
                'avg_behavior'         => ['Behavior Avg', 'text'],
                'avg_professionalism'  => ['Professionalism Avg', 'text'],
                'avg_communication'    => ['Communication Avg', 'text'],
                'avg_speed'            => ['Response Speed Avg', 'text'],
                'today_checked_in_at'  => ['Today Check-In', 'text'],
                'today_checked_out_at' => ['Today Check-Out', 'text'],
                'last_heartbeat_at'    => ['Last Heartbeat', 'text'],
            ],
            'campaigns' => [
                'id'                => ['Campaign ID', 'int'],
                'title'             => ['Campaign Name', 'text'],
                'category'          => ['Category', 'text'],
                'status'            => ['Status', 'text'],
                'total_done'        => ['Total Done', 'int'],
                'in_progress_count' => ['In Progress', 'int'],
                'queued_count'      => ['Queued', 'int'],
                'approved_done'     => ['Approved Done', 'int'],
                'pending_done'      => ['Pending Done', 'int'],
                'rejected_count'    => ['Rejected', 'int'],
                'reviews_count'     => ['Reviews Count', 'int'],
                'avg_rating'        => ['Avg Rating (1-5)', 'text'],
                'visibility'        => ['Visibility', 'text'],
                'commission_amount' => ['Commission / Lead', 'money'],
                'total_payout'      => ['Total Payout', 'money'],
                'approval_rate'     => ['Approval Rate %', 'percent'],
                'hold_count'        => ['On Hold', 'int'],
                'drafts_count'      => ['Drafts', 'int'],
                'approved_agents'   => ['Approved Agents', 'int'],
                'pending_access'    => ['Pending Access Req', 'int'],
            ],
            default => [
                'period_label'        => ['Date / Time Period', 'text'],
                'total_done'          => ['Total Done', 'int'],
                'in_progress_count'   => ['In Progress', 'int'],
                'queued_count'        => ['Queued', 'int'],
                'approved_done'       => ['Approved Done', 'int'],
                'pending_done'        => ['Pending Done', 'int'],
                'rejected_count'      => ['Rejected', 'int'],
                'commission_credited' => ['Commission Earned', 'money'],
                'approval_rate'       => ['Approval Rate %', 'percent'],
                'hold_count'          => ['On Hold', 'int'],
                'drafts_count'        => ['Drafts Saved', 'int'],
                'active_agents'       => ['Active Agents', 'int'],
                'active_managers'     => ['Active Managers', 'int'],
            ],
        };
    }

    public static function formatFilterSubtitle(array $filters): string
    {
        $parts = ['Generated: ' . date('Y-m-d H:i:s')];
        if (!empty($filters['date_from']) || !empty($filters['date_to'])) {
            $parts[] = 'Date: ' . ($filters['date_from'] ?: 'Start') . ' to ' . ($filters['date_to'] ?: 'Now');
        } else {
            $parts[] = 'Date: All Time';
        }
        if (!empty($filters['time_from']) || !empty($filters['time_to'])) {
            $parts[] = 'Time: ' . ($filters['time_from'] ?: '00:00') . ' - ' . ($filters['time_to'] ?: '23:59');
        }
        if (!empty($filters['campaign_id'])) {
            $parts[] = 'Campaign #' . (int) $filters['campaign_id'];
        }
        if (!empty($filters['status'])) {
            $parts[] = 'Status: ' . $filters['status'];
        }
        if (!empty($filters['search'])) {
            $parts[] = 'Search: ' . $filters['search'];
        }
        return implode('  |  ', $parts);
    }

    private static function buildMainSheet(string $type, array $filters, array $selectedCols): array
    {
        $rep = self::generateReport($type, $filters);
        $specs = self::mainColumnSpecs($type);
        $keys = !empty($selectedCols)
            ? array_values(array_filter($selectedCols, static fn($k) => isset($specs[$k])))
            : array_keys($specs);
        if (empty($keys)) {
            $keys = array_keys($specs);
        }

        $headers = [];
        $types = [];
        foreach ($keys as $k) {
            $headers[] = $specs[$k][0];
            $types[] = $specs[$k][1];
        }

        $rows = [];
        foreach ($rep['rows'] as $r) {
            $line = [];
            foreach ($keys as $k) {
                $line[] = $r[$k] ?? '';
            }
            $rows[] = $line;
        }

        $titleMap = [
            'agents'    => 'Field Agent Report — Main Report',
            'managers'  => "Manager's Report — Main Report",
            'overall'   => 'Overall Website Report — Main Report',
            'campaigns' => 'Campaign-wise Report — Main Report',
        ];
        $s = $rep['summary'] ?? [];
        return [
            'name'     => 'Main Report',
            'title'    => $titleMap[$type] ?? 'PulseFlow Main Report',
            'subtitle' => self::formatFilterSubtitle($filters),
            'summary'  => [
                ['Records', (int) ($s['entities'] ?? count($rows))],
                ['Total Done', (int) ($s['total_done'] ?? 0)],
                ['In Progress', (int) ($s['in_progress_count'] ?? 0)],
                ['Queued', (int) ($s['queued_count'] ?? 0)],
                ['Approved', (int) ($s['approved_done'] ?? 0)],
                ['Pending', (int) ($s['pending_done'] ?? 0)],
                ['Rejected', (int) ($s['rejected_count'] ?? 0)],
            ],
            'headers'  => $headers,
            'types'    => $types,
            'rows'     => $rows,
        ];
    }

    private static function buildSubSheet(string $type, string $subType, array $filters, array $selectedCols): array
    {
        $sub = self::generateSubReport($type, $subType, $filters);
        $cols = $sub['columns'] ?? [];
        if (!empty($selectedCols)) {
            $filteredCols = array_values(array_filter($cols, static fn($c) => in_array($c['key'], $selectedCols, true)));
            if (!empty($filteredCols)) {
                $cols = $filteredCols;
            }
        }
        $headers = array_map(static fn($c) => $c['label'], $cols);
        $types = array_map(static fn($c) => $c['type'], $cols);
        $rows = [];
        foreach (($sub['rows'] ?? []) as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[] = $r[$c['key']] ?? '';
            }
            $rows[] = $line;
        }

        return [
            'name'     => $sub['title'] ?? 'Sub-Report',
            'title'    => ucfirst($type) . ' Sub-Report — ' . ($sub['title'] ?? $subType),
            'subtitle' => self::formatFilterSubtitle($filters),
            'summary'  => [['Sub-Report Rows', count($rows)]],
            'headers'  => $headers,
            'types'    => $types,
            'rows'     => $rows,
        ];
    }

    public static function exportReport(string $format, string $scope, string $type, string $subType, array $filters, array $columns = []): void
    {
        $format = strtolower($format) === 'csv' ? 'csv' : 'xlsx';
        $scope = in_array($scope, ['main', 'sub', 'workbook'], true) ? $scope : 'main';
        $type = in_array($type, ['agents', 'managers', 'overall', 'campaigns'], true) ? $type : 'agents';

        if ($format === 'csv') {
            $sheet = $scope === 'sub'
                ? self::buildSubSheet($type, $subType, $filters, $columns)
                : self::buildMainSheet($type, $filters, $columns);
            $fileSlug = $scope === 'sub' ? "{$type}-{$subType}" : "{$type}-main-report";
            $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', "pulseflow-{$fileSlug}.csv");

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $safeName . '"');
            header('Cache-Control: max-age=0, no-cache, must-revalidate');
            echo "\xEF\xBB\xBF";
            $out = fopen('php://output', 'w');
            if ($out !== false) {
                fputcsv($out, $sheet['headers']);
                foreach ($sheet['rows'] as $row) {
                    fputcsv($out, array_map(static fn($v) => is_scalar($v) ? (string) $v : '', $row));
                }
                fclose($out);
            }
            exit;
        }

        // Styled multi-sheet or single-sheet Excel (.xlsx)
        $sheets = [];
        if ($scope === 'sub') {
            $sheets[] = self::buildSubSheet($type, $subType, $filters, $columns);
            $filename = "pulseflow-{$type}-{$subType}.xlsx";
        } elseif ($scope === 'workbook') {
            $sheets[] = self::buildMainSheet($type, $filters, $columns);
            $map = self::subReportMap();
            foreach (array_keys($map[$type] ?? []) as $st) {
                $sheets[] = self::buildSubSheet($type, (string) $st, $filters, []);
            }
            $filename = "pulseflow-{$type}-full-workbook.xlsx";
        } else {
            $sheets[] = self::buildMainSheet($type, $filters, $columns);
            $filename = "pulseflow-{$type}-main-report.xlsx";
        }

        XlsxExporter::outputWorkbook($filename, $sheets);
    }
}
