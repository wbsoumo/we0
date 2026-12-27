<?php
declare(strict_types=1);

class ReportEngine
{
    public static function adminDashboard(): array
    {
        $pdo = Database::pdo();
        QueueEngine::releaseExpiredLocks($pdo);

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
            'SELECT u.id, u.full_name, u.email, u.status,
                    COUNT(a.id) AS total_handled,
                    SUM(CASE WHEN a.status IN ("Assigned","Processing","Verification Pending") THEN 1 ELSE 0 END) AS active_assigned,
                    SUM(CASE WHEN a.status IN ("Completed","Approved","In Review") THEN 1 ELSE 0 END) AS completed_count
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id AND r.slug = "backend_manager"
             LEFT JOIN applications a ON a.assigned_manager_id = u.id
             GROUP BY u.id
             ORDER BY completed_count DESC, total_handled DESC'
        )->fetchAll();

        return [
            'kpis'            => $kpis,
            'campaign_report' => $campaignStats,
            'agent_report'    => $agentStats,
            'manager_report'  => $managerStats,
        ];
    }

    public static function managerDashboard(int $managerId): array
    {
        $pdo = Database::pdo();
        QueueEngine::releaseExpiredLocks($pdo);

        $assignedStmt = $pdo->prepare('SELECT COUNT(*) FROM applications WHERE assigned_manager_id = ? AND status IN ("Assigned","Processing","OTP Required","Documents Required","Verification Pending","Verification Successful","Verification Failed")');
        $assignedStmt->execute([$managerId]);

        $completedStmt = $pdo->prepare('SELECT COUNT(*) FROM applications WHERE assigned_manager_id = ? AND status IN ("Processing Completed","Pending Admin Review","Completed","In Review","Approved")');
        $completedStmt->execute([$managerId]);

        $pendingQueueStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM applications a
             WHERE a.status = "Queued"
               AND (
                   NOT EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id)
                   OR EXISTS (SELECT 1 FROM campaign_managers cm WHERE cm.campaign_id = a.campaign_id AND cm.manager_id = ?)
               )'
        );
        $pendingQueueStmt->execute([$managerId]);

        return [
            'assigned_active' => (int) $assignedStmt->fetchColumn(),
            'completed_total' => (int) $completedStmt->fetchColumn(),
            'pending_queue'   => (int) $pendingQueueStmt->fetchColumn(),
            'live_campaigns'  => (int) $pdo->query('SELECT COUNT(*) FROM campaigns WHERE status = "published"')->fetchColumn(),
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
