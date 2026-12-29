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
}
