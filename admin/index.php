<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';

$csrf = Security::getCsrfToken();
$hasSession = !empty($_SESSION['user_id']);
$scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'))), '/');
$basePath = rtrim(dirname($scriptDir), '/');
if ($basePath === '.' || $basePath === '/') {
    $basePath = '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= Security::e($csrf) ?>">
    <meta name="pf-base" content="<?= Security::e($basePath) ?>">
    <meta name="pf-has-session" content="<?= $hasSession ? '1' : '0' ?>">
    <title>Super Admin Portal • PulseFlow</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css">
</head>
<body class="saas-bg">

<div class="toast-container position-fixed bottom-0 end-0 p-3" id="toastContainer"></div>

<!-- Auth Gate -->
<div id="authGate" class="container py-5 d-none pf-auth-shell">
    <div class="glass-card overflow-hidden mt-4">
        <div class="row g-0">
            <div class="col-md-5 pf-auth-aside p-4 p-md-5 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-inline-flex align-items-center gap-2 px-2 py-1 rounded-pill bg-white bg-opacity-10 small mb-4">
                        <span class="pf-live-dot"></span><span>Control Plane</span>
                    </div>
                    <h2 class="h4 fw-bold text-white mb-2">PulseFlow Admin</h2>
                    <p class="small text-white-50 mb-0">Orchestrate campaigns, manager permissions, live lead queues, and wallet payouts from one unified console.</p>
                </div>
                <div class="small text-white-50 mt-4 pt-3 border-top border-white border-opacity-10">
                    Role-based access • Audit logged
                </div>
            </div>
            <div class="col-md-7 p-4 p-md-5 bg-white">
                <div class="mb-4">
                    <span class="badge badge-status pf-pill-indigo mb-2">Super Admin</span>
                    <h1 class="h5 fw-bold mb-1">Sign in to your workspace</h1>
                </div>
                <form id="adminLoginForm">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-secondary">Email or Mobile</label>
                        <input type="text" class="form-control" id="loginIdentifier" placeholder="admin@pulseflow.in" required>
                    </div>
                    <div class="mb-4">
                        <label class="form-label small fw-semibold text-secondary">Password</label>
                        <input type="password" class="form-control" id="loginPassword" placeholder="Enter password" required>
                    </div>
                    <button type="submit" class="btn btn-gradient-primary w-100 py-2">Sign In <i class="bi bi-arrow-right ms-1"></i></button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="pf-sidebar-backdrop" id="adminSidebarBackdrop"></div>

<!-- Main Portal Shell -->
<div id="portalShell" class="d-none d-flex">
    <aside class="glass-sidebar p-3 d-flex flex-column" id="adminSidebar">
        <div class="d-flex align-items-center justify-content-between mb-3 px-2 py-1">
            <div class="d-flex align-items-center gap-2">
                <span class="kpi-icon kpi-blue" style="width:30px;height:30px;font-size:0.9rem;"><i class="bi bi-layers-half"></i></span>
                <span class="fw-bold fs-5 brand-gradient pf-heading">PulseFlow</span>
            </div>
            <span class="badge badge-status pf-pill-indigo">Admin</span>
        </div>
        <ul class="nav nav-pills flex-column gap-1 mb-auto" id="adminNav">
            <li class="pf-nav-section">Operations</li>
            <li><a href="#overview" class="nav-link active" data-tab="overview"><i class="bi bi-grid-1x2"></i><span>Dashboard</span></a></li>
            <li><a href="#campaigns" class="nav-link d-flex justify-content-between align-items-center" data-tab="campaigns"><span><i class="bi bi-megaphone"></i>Campaigns</span><span class="badge rounded-pill text-bg-warning d-none" id="admNavCampBadge">0</span></a></li>
            <li><a href="#applications" class="nav-link d-flex justify-content-between align-items-center" data-tab="applications"><span><i class="bi bi-file-earmark-check"></i>Applications</span><span class="badge rounded-pill text-bg-primary d-none" id="admNavAppsBadge">0</span></a></li>
            <li class="d-none" id="admAppWsNavItem"><a href="#application-workspace" class="nav-link" data-tab="application-workspace"><i class="bi bi-window-sidebar"></i><span>Lead Review</span></a></li>
            <li><a href="#queue" class="nav-link d-flex justify-content-between align-items-center" data-tab="queue"><span><i class="bi bi-layers"></i>Live Queue</span><span class="badge rounded-pill text-bg-info d-none" id="admNavQueueBadge">0</span></a></li>
            <li class="pf-nav-section">People</li>
            <li><a href="#agents" class="nav-link" data-tab="agents"><i class="bi bi-people"></i><span>Agents</span></a></li>
            <li class="d-none" id="admAgentWsNavItem"><a href="#agent-detail" class="nav-link" data-tab="agent-detail"><i class="bi bi-person-vcard"></i><span>Agent Profile</span></a></li>
            <li><a href="#managers" class="nav-link" data-tab="managers"><i class="bi bi-person-badge"></i><span>Managers</span></a></li>
            <li class="pf-nav-section">Finance &amp; System</li>
            <li><a href="#wallet" class="nav-link d-flex justify-content-between align-items-center" data-tab="wallet"><span><i class="bi bi-wallet2"></i>Wallets &amp; Payouts</span><span class="badge rounded-pill text-bg-danger d-none" id="admNavWalletBadge">0</span></a></li>
            <li><a href="#reports" class="nav-link" data-tab="reports"><i class="bi bi-bar-chart"></i><span>Reports</span></a></li>
            <li><a href="#notifications" class="nav-link d-flex justify-content-between align-items-center" data-tab="notifications"><span><i class="bi bi-bell"></i>Notifications</span><span class="badge rounded-pill text-bg-danger d-none" id="admNavNotifBadge">0</span></a></li>
            <li><a href="#settings" class="nav-link" data-tab="settings"><i class="bi bi-gear"></i><span>Settings &amp; RBAC</span></a></li>
        </ul>
        <div class="pt-3 border-top mt-3">
            <div class="d-flex align-items-center gap-2 px-2 mb-2">
                <span class="pf-avatar">SA</span>
                <div class="small fw-semibold text-truncate" id="adminUserName">-</div>
            </div>
            <button id="adminLogoutBtn" class="btn btn-sm btn-outline-secondary w-100"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</button>
        </div>
    </aside>

    <div class="flex-grow-1 d-flex flex-column" style="min-width:0;">
        <header class="pf-topbar d-flex justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2 min-width-0">
                <button class="btn btn-sm btn-outline-secondary d-lg-none" id="mobileSidebarBtn"><i class="bi bi-list"></i></button>
                <span class="text-muted small d-none d-sm-inline">Admin /</span>
                <h1 class="h5 fw-bold mb-0 text-truncate" id="pageHeading">Dashboard</h1>
            </div>
            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <span class="pf-live-pill"><span class="pf-live-dot"></span><span>Live Sync</span></span>
                <button class="btn btn-sm btn-outline-secondary" id="refreshAllBtn" title="Refresh active view"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
        </header>
        <div class="p-3 p-lg-4">

        <!-- TAB: OVERVIEW -->
        <section class="admin-tab" id="tab-overview">
            <div class="row g-3 mb-4" id="adminKpiRow"></div>
            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="glass-card p-3 p-md-4 h-100">
                        <h2 class="h6 fw-semibold mb-3">Campaign Performance</h2>
                        <canvas id="campaignChart" height="170"></canvas>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="glass-card p-3 p-md-4 h-100">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h6 fw-semibold mb-0">Pending Approvals</h2>
                            <button class="btn btn-sm btn-outline-primary" data-jump="applications">View All</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0 small">
                                <thead><tr><th>App ID</th><th>Campaign</th><th>Status</th><th></th></tr></thead>
                                <tbody id="overviewPendingBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: CAMPAIGNS -->
        <section class="admin-tab d-none" id="tab-campaigns">
            <div class="glass-card p-3 p-md-4 mb-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h6 fw-semibold mb-0">All Campaigns</h2>
                    <div class="d-flex flex-wrap gap-2">
                        <input type="search" class="form-control form-control-sm" id="campSearchInput" placeholder="Search campaigns..." style="width:190px;">
                        <select class="form-select form-select-sm" id="campSortSelect" style="width:auto;">
                            <option value="priority">Sort: Priority</option>
                            <option value="apps">Sort: Total Apps</option>
                            <option value="commission">Sort: Commission</option>
                        </select>
                        <button class="btn btn-sm btn-gradient-primary" id="newCampaignBtn"><i class="bi bi-plus-lg me-1"></i>New Campaign</button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Campaign</th><th>Visibility</th><th>Category</th><th>Commission</th><th>Dup Rule</th><th>Managers</th><th>Apps</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                        <tbody id="campaignsTableBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h6 fw-semibold mb-0">Campaign Agent Access Requests &amp; Approvals</h2>
                    <select class="form-select form-select-sm" id="accessStatusFilter" style="width:auto;">
                        <option value="">All Requests</option>
                        <option value="pending" selected>Pending Only</option>
                        <option value="approved">Approved</option>
                        <option value="rejected">Rejected</option>
                    </select>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Campaign</th><th>Agent</th><th>Note</th><th>Status</th><th>Updated</th><th class="text-end">Decision</th></tr></thead>
                        <tbody id="accessRequestsTableBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: APPLICATIONS -->
        <section class="admin-tab d-none" id="tab-applications">
            <div class="glass-card p-3 p-md-4">
                <div class="row g-2 mb-3 align-items-center">
                    <div class="col-md-4"><input type="search" class="form-control form-control-sm" id="appSearchInput" placeholder="Search ID, customer, mobile..."></div>
                    <div class="col-md-3">
                        <select class="form-select form-select-sm" id="appStatusFilter">
                            <option value="">All Statuses</option>
                            <option value="New">New</option>
                            <option value="Queued">Queued</option>
                            <option value="Assigned">Assigned</option>
                            <option value="Processing">Processing</option>
                            <option value="OTP Required">OTP Required</option>
                            <option value="Documents Required">Documents Required</option>
                            <option value="Processing Completed">Processing Completed</option>
                            <option value="Pending Admin Review">Pending Admin Review</option>
                            <option value="Approved">Approved</option>
                            <option value="Rejected">Rejected</option>
                            <option value="On Hold">On Hold</option>
                            <option value="Verification Pending">Verification Pending</option>
                            <option value="Verification Successful">Verification Successful</option>
                            <option value="Verification Failed">Verification Failed</option>
                            <option value="In Review">In Review</option>
                            <option value="Completed">Completed</option>
                        </select>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Manager</th><th>Commission</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                        <tbody id="applicationsTableBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: QUEUE -->
        <section class="admin-tab d-none" id="tab-queue">
            <div class="row g-2 mb-3" id="adminQueueAnalyticsRow"></div>
            <div class="glass-card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 class="h6 fw-semibold mb-0">Live Manager Capacity &amp; Availability</h2>
                    <span class="small text-muted">Least-loaded balanced routing</span>
                </div>
                <div class="row g-2" id="adminQueueManagersStrip"></div>
            </div>
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h6 fw-semibold mb-0">Real-Time Processing Queue</h2>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <select class="form-select form-select-sm" id="adminQueueCampaignFilter" style="min-width:170px;">
                            <option value="">All Campaigns</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-gradient-primary" id="btnQueueAutoAssign"><i class="bi bi-magic me-1"></i>Run Auto Assign</button>
                        <button type="button" class="btn btn-sm btn-outline-warning" id="btnQueueReleaseExpired"><i class="bi bi-unlock me-1"></i>Release Expired Locks</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnQueueRefresh"><i class="bi bi-arrow-clockwise"></i></button>
                        <span class="badge text-bg-info" id="queueCountBadge">0 active</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Pos</th><th>Priority</th><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Assigned Manager</th><th>Lock TTL</th><th>Status</th><th class="text-end">Assign / Reassign</th></tr></thead>
                        <tbody id="queueTableBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: AGENTS -->
        <section class="admin-tab d-none" id="tab-agents">
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h6 fw-semibold mb-0">Field Agents</h2>
                    <div class="d-flex gap-2">
                        <input type="search" class="form-control form-control-sm" id="agentSearchInput" placeholder="Search ID, name, mobile..." style="width:200px;">
                        <button class="btn btn-sm btn-gradient-primary btn-new-user" data-role="field_agent"><i class="bi bi-plus-lg me-1"></i>Add Agent</button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Agent ID</th><th>Name</th><th>Mobile</th><th>Email</th><th>Submitted</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                        <tbody id="agentsTableBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: MANAGERS -->
        <section class="admin-tab d-none" id="tab-managers">
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 fw-semibold mb-0">Backend Managers</h2>
                    <button class="btn btn-sm btn-gradient-primary btn-new-user" data-role="backend_manager"><i class="bi bi-plus-lg me-1"></i>Add Manager</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Name</th><th>Mobile</th><th>Email</th><th>Active / Max</th><th>Targets (Day / Mo)</th><th>Processed</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                        <tbody id="managersTableBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: WALLET & WITHDRAWALS -->
        <section class="admin-tab d-none" id="tab-wallet">
            <div class="row g-4">
                <div class="col-12">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Withdrawal Requests</h2>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle small mb-0">
                                <thead><tr><th>Request ID</th><th>Agent</th><th>Method</th><th>Amount</th><th>Status</th><th>Reference</th><th class="text-end">Actions</th></tr></thead>
                                <tbody id="withdrawalsTableBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Agent Wallets</h2>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Agent</th><th>Credits</th><th>Debits</th><th>Pending</th><th>Available</th></tr></thead>
                                <tbody id="walletsTableBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Transaction Ledger</h2>
                        <div class="table-responsive" style="max-height:360px;">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Ref</th><th>Agent</th><th>Type</th><th>Amount</th><th>Date</th></tr></thead>
                                <tbody id="transactionsTableBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: REPORTS -->
        <section class="admin-tab d-none" id="tab-reports">
            <div class="row g-4">
                <div class="col-12">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Campaign Performance Report</h2>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Campaign</th><th>Status</th><th>Total</th><th>Queued</th><th>Approved</th><th>Rejected</th></tr></thead>
                                <tbody id="reportCampaignsBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Agent Performance</h2>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Agent</th><th>Submitted</th><th>Approved</th><th>Earned</th></tr></thead>
                                <tbody id="reportAgentsBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Manager Performance &amp; Expected Targets</h2>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Manager</th><th>Daily (Act/Tgt)</th><th>Monthly (Act/Tgt)</th><th>Approved / Hold / Rej</th><th></th></tr></thead>
                                <tbody id="reportManagersBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-12">
                    <div class="glass-card p-3 p-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h6 fw-semibold mb-0">Platform Audit &amp; Activity Logs</h2>
                            <button class="btn btn-sm btn-outline-primary" id="refreshAuditLogsBtn"><i class="bi bi-arrow-clockwise me-1"></i>Reload Logs</button>
                        </div>
                        <div class="table-responsive" style="max-height:360px;">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead>
                                <tbody id="auditLogsBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: NOTIFICATIONS -->
        <section class="admin-tab d-none" id="tab-notifications">
            <div class="row g-4">
                <div class="col-lg-5">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Broadcast Notification</h2>
                        <form id="broadcastForm">
                            <div class="mb-2">
                                <label class="form-label small fw-semibold">Target Role</label>
                                <select class="form-select form-select-sm" id="broadcastRole">
                                    <option value="field_agent">Field Agents</option>
                                    <option value="backend_manager">Backend Managers</option>
                                </select>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-semibold">Title</label>
                                <input class="form-control form-control-sm" id="broadcastTitle" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Message</label>
                                <textarea class="form-control form-control-sm" id="broadcastBody" rows="3" required></textarea>
                            </div>
                            <button class="btn btn-gradient-primary btn-sm w-100" type="submit">Send Notification</button>
                        </form>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="glass-card p-3 p-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h2 class="h6 fw-semibold mb-0">Recent Notifications</h2>
                            <div class="d-flex gap-2">
                                <button class="btn btn-sm btn-outline-primary" id="processOutboxBtn"><i class="bi bi-send me-1"></i>Process FCM Outbox</button>
                                <button class="btn btn-sm btn-outline-secondary" id="markNotifsReadBtn">Mark All Read</button>
                            </div>
                        </div>
                        <ul class="list-group list-group-flush small" id="notificationsList"></ul>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: CAMPAIGN BUILDER (FULL PAGE) -->
        <section class="admin-tab d-none" id="tab-campaign-builder">
            <form id="campaignForm">
                <input type="hidden" id="campId" value="0">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="backToCampaignsBtn"><i class="bi bi-arrow-left me-1"></i>Back</button>
                        <h2 class="h5 fw-bold mb-0" id="campaignBuilderTitle">Create Campaign</h2>
                    </div>
                    <button type="submit" class="btn btn-sm btn-gradient-primary px-4"><i class="bi bi-check2-circle me-1"></i>Save Campaign</button>
                </div>

                <!-- Card 1: Basics & Visibility -->
                <div class="glass-card p-3 p-md-4 mb-4">
                    <h3 class="h6 fw-bold mb-3">1. Campaign Details, Visibility &amp; Assignments</h3>
                    <div class="row g-3">
                        <div class="col-md-5"><label class="form-label small fw-semibold">Campaign Name *</label><input class="form-control form-control-sm" id="campTitle" required></div>
                        <div class="col-md-3"><label class="form-label small fw-semibold">Category</label><input class="form-control form-control-sm" id="campCategory" value="Finance"></div>
                        <div class="col-md-2"><label class="form-label small fw-semibold">Commission</label><input type="number" step="0.01" class="form-control form-control-sm" id="campCommission" value="150"></div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Status</label>
                            <select class="form-select form-select-sm" id="campStatus">
                                <option value="published">Published (Live)</option>
                                <option value="draft">Draft (Save Later Allowed)</option>
                                <option value="paused">Paused</option>
                                <option value="closed">Closed</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Campaign Visibility</label>
                            <select class="form-select form-select-sm" id="campVisibility">
                                <option value="public">Public (Request &amp; Approve)</option>
                                <option value="need_approval">Need Approval</option>
                                <option value="private">Private (Selected Agents Only)</option>
                            </select>
                            <div class="form-check form-switch mt-1">
                                <input class="form-check-input" type="checkbox" id="campAllowDirectPublic">
                                <label class="form-check-label small" for="campAllowDirectPublic">Instant Open Access (Skip Request)</label>
                            </div>
                        </div>
                        <div class="col-md-3"><label class="form-label small fw-semibold">Logo URL</label><input type="url" class="form-control form-control-sm" id="campLogoUrl"></div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Duplicate Mobile Rule</label>
                            <select class="form-select form-select-sm" id="campDupScope">
                                <option value="campaign">Unique per Campaign</option>
                                <option value="global">Unique Globally</option>
                                <option value="none">Allow Duplicates</option>
                            </select>
                        </div>
                        <div class="col-md-1"><label class="form-label small fw-semibold">Priority</label><input type="number" min="1" max="10" class="form-control form-control-sm" id="campPriorityWeight" value="1"></div>
                        <div class="col-md-2"><label class="form-label small fw-semibold">Lock TTL (sec)</label><input type="number" class="form-control form-control-sm" id="campLockTtl" value="300"></div>
                        <div class="col-12"><label class="form-label small fw-semibold">Description</label><textarea class="form-control form-control-sm" id="campDescription" rows="2"></textarea></div>
                        <div class="col-md-3"><label class="form-label small fw-semibold">Start Date</label><input type="datetime-local" class="form-control form-control-sm" id="campStartsAt"></div>
                        <div class="col-md-3"><label class="form-label small fw-semibold">End Date</label><input type="datetime-local" class="form-control form-control-sm" id="campEndsAt"></div>
                        <div class="col-md-3"><label class="form-label small fw-semibold">Provider Code</label><input class="form-control form-control-sm" id="campProviderCode" placeholder="e.g. bank_ekyc"></div>
                        <div class="col-md-3 d-flex flex-column justify-content-end gap-1">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="campReqApproval" checked><label class="form-check-label small" for="campReqApproval">Admin Approval</label></div>
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="campProviderOtp"><label class="form-check-label small" for="campProviderOtp">Provider OTP Flow</label></div>
                        </div>
                        <div class="col-12">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                <label class="form-label small fw-semibold mb-0">Project-Specific Manager Assignments &amp; Permissions (leave all unchecked for default global access)</label>
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="all">All Permissions</button>
                                    <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="processing">Processing Only</button>
                                    <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="review">Review Only</button>
                                    <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="approval">Approval Enabled</button>
                                </div>
                            </div>
                            <div class="table-responsive border rounded bg-white" style="max-height:290px;">
                                <table class="table table-sm table-hover align-middle small mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Assign</th>
                                            <th>Manager</th>
                                            <th>Preset</th>
                                            <th>View Leads</th>
                                            <th>Customer</th>
                                            <th>Docs</th>
                                            <th>Chat</th>
                                            <th>Req OTP</th>
                                            <th>Wrong OTP</th>
                                            <th>Status</th>
                                            <th>Complete</th>
                                            <th>Push Review</th>
                                            <th>Direct Appr</th>
                                            <th>Appr + Credit</th>
                                            <th>Reject</th>
                                            <th>Hold</th>
                                        </tr>
                                    </thead>
                                    <tbody id="campManagersPermTable"></tbody>
                                </table>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Approved Field Agents (for Private / Pre-approved)</label>
                            <select class="form-select form-select-sm" id="campAgentsSelect" multiple size="3"></select>
                        </div>
                    </div>
                </div>

                <!-- Card 2: App Hero Branding & Core Customer Fields -->
                <div class="glass-card p-3 p-md-4 mb-4">
                    <h3 class="h6 fw-bold mb-3">2. App Top Branding &amp; Core Customer Fields</h3>
                    <div class="row g-3">
                        <div class="col-md-4"><label class="form-label small fw-semibold">Top App Header Badge (e.g. Digital Banking KYC)</label><input class="form-control form-control-sm" id="campBrandBadge" placeholder="Digital Banking KYC"></div>
                        <div class="col-md-4"><label class="form-label small fw-semibold">Form Instruction Subtitle</label><input class="form-control form-control-sm" id="campBrandSubtitle" placeholder="Fill customer KYC details accurately"></div>
                        <div class="col-md-4"><label class="form-label small fw-semibold">Primary Submit Button Label</label><input class="form-control form-control-sm" id="campSubmitLabel" value="Submit to Queue"></div>

                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Customer Name Label</label>
                            <input class="form-control form-control-sm mb-1" id="campCoreNameLabel" value="Customer Name">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="campEnforceName" checked><label class="form-check-label small" for="campEnforceName">Enforce Alphabetic Name Typography</label></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Customer Mobile Label</label>
                            <input class="form-control form-control-sm mb-1" id="campCoreMobileLabel" value="Customer Mobile">
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="campEnforceMobile" checked><label class="form-check-label small" for="campEnforceMobile">Enforce Strict 10-Digit Mobile</label></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Customer Email Label</label>
                            <input class="form-control form-control-sm mb-1" id="campCoreEmailLabel" value="Customer Email">
                            <div class="d-flex gap-3">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="campShowEmail" checked><label class="form-check-label small" for="campShowEmail">Show Email</label></div>
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="campRequireEmail"><label class="form-check-label small" for="campRequireEmail">Required</label></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Card 3: Dynamic Form Fields & Document Controls -->
                <div class="glass-card p-3 p-md-4 mb-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h3 class="h6 fw-bold mb-0">3. Dynamic Form Fields, KYC Presets &amp; Camera/Gallery Controls</h3>
                        <div class="d-flex flex-wrap gap-1">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="presetAadhaarBtn">+ Aadhaar (12 Digits)</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="presetPanBtn">+ PAN Card</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="presetPhotoBtn">+ Document Photo</button>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="addDynamicFieldBtn"><i class="bi bi-plus-lg me-1"></i>Custom Field</button>
                        </div>
                    </div>
                    <div id="dynamicFieldsContainer" class="vstack gap-2"></div>
                </div>
            </form>
        </section>

<!-- TAB: FULL-PAGE ADMIN APPLICATION WORKSPACE -->
        <section class="admin-tab d-none" id="tab-application-workspace">
            <div class="glass-card p-3 mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="admWsBackBtn"><i class="bi bi-arrow-left me-1"></i>Applications</button>
                        <div>
                            <div class="fw-bold" id="admWsTitle">Lead Workspace</div>
                            <div class="small text-muted" id="admWsSub">-</div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge text-bg-light border" id="admWsCommissionBadge">Commission: 0.00</span>
                        <span id="admWsStatusBadge"></span>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <!-- Left: Customer, Dynamic Fields, Uploaded Documents, Agent & Campaign Info -->
                <div class="col-lg-5">
                    <div class="glass-card p-3 mb-3">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Customer Details</h6>
                        <div class="p-2 rounded border bg-white mb-2">
                            <div class="fw-bold" id="admWsCustomerName">-</div>
                            <div class="small text-muted mono" id="admWsCustomerContact">-</div>
                        </div>
                        <div class="row g-2 small mb-3">
                            <div class="col-6"><div class="p-2 rounded border bg-white"><div class="text-muted">Agent</div><div class="fw-semibold" id="admWsAgentInfo">-</div></div></div>
                            <div class="col-6"><div class="p-2 rounded border bg-white"><div class="text-muted">Campaign / Mgr</div><div class="fw-semibold" id="admWsCampInfo">-</div></div></div>
                        </div>

                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Submitted Form Fields</h6>
                        <div class="row g-2 mb-3" id="admWsDynamicFields"></div>

                        <h6 class="small fw-bold text-uppercase text-muted mb-2"><i class="bi bi-folder2-open me-1"></i>Uploaded Documents</h6>
                        <div class="row g-2" id="admWsDocsGrid"></div>
                    </div>
                </div>

                <!-- Right: Complete Chat History, OTP Request History, Timeline & Internal Remarks -->
                <div class="col-lg-7">
                    <div class="glass-card p-3 mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="small fw-bold text-uppercase text-muted mb-0"><i class="bi bi-whatsapp text-success me-1"></i>Agent–Manager Chat History</h6>
                            <span class="badge text-bg-light border">Live Sync</span>
                        </div>
                        <div class="wa-chat-canvas mb-2" style="height:290px;" id="admWsChatCanvas"></div>
                        <form id="admWsChatForm" class="d-flex gap-2">
                            <input class="form-control form-control-sm" id="admWsChatInput" placeholder="Send message to Agent..." required>
                            <button class="btn btn-sm btn-gradient-emerald px-3" type="submit"><i class="bi bi-send-fill me-1"></i>Send</button>
                        </form>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="glass-card p-3 h-100">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h6 class="small fw-bold text-uppercase text-muted mb-0">OTP Request History</h6>
                                    <span class="badge text-bg-light border" id="admWsOtpCount">0</span>
                                </div>
                                <div id="admWsOtpList" class="vstack gap-2 small" style="max-height:200px;overflow-y:auto;"></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="glass-card p-3 h-100">
                                <h6 class="small fw-bold text-uppercase text-muted mb-2">Processing Activity &amp; Timeline</h6>
                                <ul class="list-group list-group-flush small mb-2" id="admWsHistoryList" style="max-height:200px;overflow-y:auto;"></ul>
                            </div>
                        </div>
                    </div>

                    <div class="glass-card p-3 mt-3">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Internal Admin &amp; Manager Remarks</h6>
                        <form id="admWsInternalForm" class="input-group input-group-sm mb-2">
                            <input class="form-control" id="admWsInternalInput" placeholder="Add internal remark..." required>
                            <button class="btn btn-outline-secondary" type="submit">Add Remark</button>
                        </form>
                        <ul class="list-group list-group-flush small" id="admWsInternalList" style="max-height:130px;overflow-y:auto;"></ul>
                    </div>
                </div>
            </div>

            <!-- Bottom Admin Final Action Bar -->
            <div class="glass-card p-3">
                <div class="row g-2 align-items-center">
                    <div class="col-lg-4">
                        <input type="text" class="form-control form-control-sm" id="admWsDecisionNote" placeholder="Approval / Rejection / Correction reason or note...">
                    </div>
                    <div class="col-lg-8 d-flex flex-wrap justify-content-lg-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-success btn-adm-ws-decision" data-decision="Approved" data-credit="0">Approve (No Credit)</button>
                        <button type="button" class="btn btn-sm btn-gradient-emerald btn-adm-ws-decision" data-decision="Approved" data-credit="1"><i class="bi bi-cash-coin me-1"></i>Approve + Credit Balance</button>
                        <button type="button" class="btn btn-sm btn-outline-warning btn-adm-ws-decision" data-decision="Documents Required">Return for Correction</button>
                        <button type="button" class="btn btn-sm btn-outline-primary btn-adm-ws-decision" data-decision="In Review">In Review</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary btn-adm-ws-decision" data-decision="On Hold">Put On Hold</button>
                        <button type="button" class="btn btn-sm btn-danger btn-adm-ws-decision" data-decision="Rejected">Reject</button>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: FULL-PAGE AGENT DETAILS WORKSPACE -->
        <section class="admin-tab d-none" id="tab-agent-detail">
            <div class="glass-card p-3 mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="admAgBackBtn"><i class="bi bi-arrow-left me-1"></i>All Agents</button>
                        <div>
                            <div class="fw-bold" id="admAgName">Agent Workspace</div>
                            <div class="small text-muted mono" id="admAgMeta">-</div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span id="admAgStatusBadge"></span>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="admAgEditBtn">Edit Profile</button>
                        <button type="button" class="btn btn-sm btn-outline-success btn-ag-quick-status" data-status="active">Activate</button>
                        <button type="button" class="btn btn-sm btn-outline-warning btn-ag-quick-status" data-status="inactive">Deactivate</button>
                        <button type="button" class="btn btn-sm btn-outline-danger btn-ag-quick-status" data-status="suspended">Suspend</button>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-3" id="admAgKpiRow"></div>

            <div class="row g-3 mb-3">
                <div class="col-lg-6">
                    <div class="glass-card p-3 h-100">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Approved Campaigns &amp; Offer Requests</h6>
                        <div class="table-responsive" style="max-height:240px;">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Campaign</th><th>Visibility</th><th>Access</th><th class="text-end">Action</th></tr></thead>
                                <tbody id="admAgOffersBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="glass-card p-3 h-100">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Submitted Leads</h6>
                        <div class="table-responsive" style="max-height:240px;">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Status</th><th></th></tr></thead>
                                <tbody id="admAgLeadsBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-5">
                    <div class="glass-card p-3 h-100">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Transaction Ledger</h6>
                        <div class="table-responsive" style="max-height:220px;">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Ref</th><th>Type</th><th>Amount</th><th>Date</th></tr></thead>
                                <tbody id="admAgTxBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="glass-card p-3 h-100">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Withdrawal History</h6>
                        <div class="table-responsive" style="max-height:220px;">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>UID</th><th>Amount</th><th>Status</th></tr></thead>
                                <tbody id="admAgWdrBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3">
                    <div class="glass-card p-3 h-100">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Activity History</h6>
                        <ul class="list-group list-group-flush small" id="admAgAuditList" style="max-height:220px;overflow-y:auto;"></ul>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: SETTINGS & RBAC -->
        <section class="admin-tab d-none" id="tab-settings">
            <div class="row g-4">
                <div class="col-lg-5">
                    <div class="glass-card p-3 p-md-4 mb-4">
                        <h2 class="h6 fw-semibold mb-3">System Settings</h2>
                        <form id="settingsForm">
                            <div class="mb-2"><label class="form-label small fw-semibold">Platform Name</label><input class="form-control form-control-sm" id="setPlatformName"></div>
                            <div class="mb-2"><label class="form-label small fw-semibold">Currency Code</label><input class="form-control form-control-sm" id="setCurrency"></div>
                            <div class="row g-2 mb-2">
                                <div class="col-6"><label class="form-label small fw-semibold">Default Lock TTL (sec)</label><input class="form-control form-control-sm" type="number" id="setLockTtl"></div>
                                <div class="col-6"><label class="form-label small fw-semibold">Min Withdrawal</label><input class="form-control form-control-sm" type="number" step="0.01" id="setMinWithdrawal"></div>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6"><label class="form-label small fw-semibold">Queue Poll Interval (sec)</label><input class="form-control form-control-sm" type="number" min="3" max="15" id="setPollInterval" value="5"></div>
                                <div class="col-6"><label class="form-label small fw-semibold">Default Max Active Leads</label><input class="form-control form-control-sm" type="number" min="1" max="100" id="setMaxActiveLeads" value="5"></div>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="setAutoAssign" checked>
                                <label class="form-check-label small fw-semibold" for="setAutoAssign">Auto-Assign Least-Loaded Managers</label>
                            </div>
                            <button class="btn btn-gradient-primary btn-sm w-100" type="submit">Save Settings &amp; Queue Config</button>
                        </form>
                    </div>
                    <div class="glass-card p-3 p-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h2 class="h6 fw-semibold mb-0">Firebase FCM HTTP v1</h2>
                            <span id="fcmStatusBadge" class="badge text-bg-secondary">Not Configured</span>
                        </div>
                        <div class="small text-muted mb-2 mono text-truncate" id="fcmMetaLine">-</div>
                        <form id="fcmForm">
                            <div class="mb-2">
                                <label class="form-label small fw-semibold">Service Account JSON (stored privately outside webroot)</label>
                                <textarea class="form-control form-control-sm mono" id="fcmJsonInput" rows="4" placeholder='Paste full Firebase service-account JSON ({ "type": "service_account", ... })'></textarea>
                            </div>
                            <div class="d-flex gap-2">
                                <button class="btn btn-gradient-primary btn-sm flex-grow-1" type="submit">Save Firebase Key</button>
                                <button class="btn btn-outline-danger btn-sm" type="button" id="clearFcmBtn">Clear</button>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="glass-card p-3 p-md-4">
                        <h2 class="h6 fw-semibold mb-3">Role-Based Access Control (RBAC)</h2>
                        <div id="rbacRolesWrap" class="vstack gap-3"></div>
                    </div>
                </div>
            </div>
        </section>
        </div>
    </div>
</div>

<!-- User Modal -->
<div class="modal fade" id="userModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <form id="userForm" class="modal-content">
            <div class="modal-header"><h5 class="modal-title fw-bold" id="userModalTitle">User</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body vstack gap-2">
                <input type="hidden" id="usrId" value="0">
                <div><label class="form-label small fw-semibold">Role</label><select class="form-select form-select-sm" id="usrRole"><option value="field_agent">Field Agent</option><option value="backend_manager">Backend Manager</option><option value="super_admin">Super Admin</option></select></div>
                <div id="usrAgentCodeWrap"><label class="form-label small fw-semibold">Agent ID (auto-generated if blank)</label><input class="form-control form-control-sm mono" id="usrAgentCode" placeholder="e.g. AG1001"></div>
                <div id="usrMaxLeadsWrap" class="d-none">
                    <div class="row g-2">
                        <div class="col-4"><label class="form-label small fw-semibold">Max Active</label><input type="number" min="1" max="100" class="form-control form-control-sm" id="usrMaxLeads" value="5"></div>
                        <div class="col-4"><label class="form-label small fw-semibold">Daily Target</label><input type="number" min="0" max="10000" class="form-control form-control-sm" id="usrDailyTarget" value="10"></div>
                        <div class="col-4"><label class="form-label small fw-semibold">Monthly Target</label><input type="number" min="0" max="100000" class="form-control form-control-sm" id="usrMonthlyTarget" value="200"></div>
                    </div>
                </div>
                <div><label class="form-label small fw-semibold">Full Name *</label><input class="form-control form-control-sm" id="usrName" required></div>
                <div><label class="form-label small fw-semibold">Mobile *</label><input class="form-control form-control-sm" id="usrMobile" required></div>
                <div><label class="form-label small fw-semibold">Email</label><input type="email" class="form-control form-control-sm" id="usrEmail"></div>
                <div><label class="form-label small fw-semibold">Password (leave blank to keep)</label><input type="password" class="form-control form-control-sm" id="usrPassword"></div>
                <div><label class="form-label small fw-semibold">Status</label><select class="form-select form-select-sm" id="usrStatus"><option value="active">Active</option><option value="inactive">Inactive</option><option value="suspended">Suspended</option></select></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary">Save User</button>
            </div>
        </form>
    </div>
</div>

<!-- Document Lightbox Modal -->
<div class="modal fade" id="adminDocPreviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold mb-0" id="admDocModalTitle">Document</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center bg-light">
                <img id="admDocModalImg" src="" alt="Document" class="img-fluid rounded d-none" style="max-height:70vh;">
                <div id="admDocModalPdf" class="py-4 d-none">
                    <p class="small text-muted mb-2">PDF or non-image file.</p>
                    <a id="admDocModalOpen" href="#" target="_blank" class="btn btn-sm btn-primary">Open File in New Tab</a>
                </div>
            </div>
            <div class="modal-footer py-2">
                <a id="admDocModalDownload" href="#" download class="btn btn-sm btn-outline-primary"><i class="bi bi-download me-1"></i>Download</a>
            </div>
        </div>
    </div>
</div>

<!-- Full Manager Details & Target Report Modal -->
<div class="modal fade" id="managerDetailModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="mgrDetailTitle">Manager Details</h5>
                    <small class="text-muted" id="mgrDetailMeta">-</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="mgrDetailBody"></div>
        </div>
    </div>
</div>

<!-- Manual Queue Assign Modal -->
<div class="modal fade" id="assignModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <form id="assignForm" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Assign Application</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="assignAppId">
                <div class="small text-muted mb-2" id="assignAppLabel">-</div>
                <label class="form-label small fw-semibold">Backend Manager</label>
                <select class="form-select form-select-sm" id="assignManagerId" required></select>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary">Assign</button>
            </div>
        </form>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js"></script>
<script src="<?= Security::e($scriptDir) ?>/assets/admin.js"></script>
</body>
</html>
