<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';

$csrf = Security::getCsrfToken();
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
    <title>Super Admin Portal • PulseFlow</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css">
</head>
<body class="saas-bg">

<div class="toast-container position-fixed bottom-0 end-0 p-3" id="toastContainer"></div>

<!-- Auth Gate -->
<div id="authGate" class="container py-5 d-none" style="max-width:420px;">
    <div class="glass-card p-4 p-md-5 mt-5">
        <div class="text-center mb-4">
            <div class="kpi-icon kpi-blue mx-auto mb-3"><i class="bi bi-shield-lock"></i></div>
            <h1 class="h5 fw-bold mb-1">Super Admin Sign In</h1>
        </div>
        <form id="adminLoginForm">
            <div class="mb-3">
                <label class="form-label small fw-semibold">Email or Mobile</label>
                <input type="text" class="form-control" id="loginIdentifier" required>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-semibold">Password</label>
                <input type="password" class="form-control" id="loginPassword" required>
            </div>
            <button type="submit" class="btn btn-gradient-primary w-100">Sign In</button>
        </form>
    </div>
</div>

<!-- Main Portal Shell -->
<div id="portalShell" class="d-none d-flex">
    <aside class="glass-sidebar p-3 d-flex flex-column" id="adminSidebar">
        <div class="d-flex align-items-center justify-content-between mb-4 px-2">
            <span class="fw-bold fs-5 brand-gradient">PulseFlow</span>
            <span class="badge text-bg-primary">Admin</span>
        </div>
        <ul class="nav nav-pills flex-column gap-1 mb-auto" id="adminNav">
            <li><a href="#overview" class="nav-link active" data-tab="overview"><i class="bi bi-grid-1x2"></i>Dashboard</a></li>
            <li><a href="#campaigns" class="nav-link" data-tab="campaigns"><i class="bi bi-megaphone"></i>Campaigns</a></li>
            <li><a href="#applications" class="nav-link" data-tab="applications"><i class="bi bi-file-earmark-check"></i>Applications</a></li>
            <li><a href="#queue" class="nav-link" data-tab="queue"><i class="bi bi-layers"></i>Live Queue</a></li>
            <li><a href="#agents" class="nav-link" data-tab="agents"><i class="bi bi-people"></i>Agents</a></li>
            <li><a href="#managers" class="nav-link" data-tab="managers"><i class="bi bi-person-badge"></i>Managers</a></li>
            <li><a href="#wallet" class="nav-link" data-tab="wallet"><i class="bi bi-wallet2"></i>Wallets &amp; Payouts</a></li>
            <li><a href="#reports" class="nav-link" data-tab="reports"><i class="bi bi-bar-chart"></i>Reports</a></li>
            <li><a href="#notifications" class="nav-link" data-tab="notifications"><i class="bi bi-bell"></i>Notifications</a></li>
            <li><a href="#settings" class="nav-link" data-tab="settings"><i class="bi bi-gear"></i>Settings &amp; RBAC</a></li>
        </ul>
        <div class="pt-3 border-top mt-3">
            <div class="small fw-semibold px-2 text-truncate" id="adminUserName">-</div>
            <button id="adminLogoutBtn" class="btn btn-sm btn-outline-danger w-100 mt-2"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</button>
        </div>
    </aside>

    <div class="flex-grow-1 p-3 p-lg-4" style="min-width:0;">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-2">
                <button class="btn btn-sm btn-outline-secondary d-lg-none" id="mobileSidebarBtn"><i class="bi bi-list"></i></button>
                <h1 class="h4 fw-bold mb-0" id="pageHeading">Dashboard</h1>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge text-bg-light border"><i class="bi bi-broadcast text-success me-1"></i>Live Sync</span>
                <button class="btn btn-sm btn-outline-primary" id="refreshAllBtn"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
        </div>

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
                    <button class="btn btn-sm btn-gradient-primary" id="newCampaignBtn"><i class="bi bi-plus-lg me-1"></i>New Campaign</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Campaign</th><th>Visibility</th><th>Category</th><th>Commission</th><th>Dup Rule</th><th>Apps</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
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
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h6 fw-semibold mb-0">Real-Time Processing Queue</h2>
                    <div class="d-flex align-items-center gap-2">
                        <select class="form-select form-select-sm" id="adminQueueCampaignFilter" style="min-width:170px;">
                            <option value="">All Campaigns</option>
                        </select>
                        <span class="badge text-bg-info" id="queueCountBadge">0 active</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Pos</th><th>Priority</th><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Assigned Manager</th><th>Lock TTL</th><th>Status</th><th class="text-end">Assign</th></tr></thead>
                        <tbody id="queueTableBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: AGENTS -->
        <section class="admin-tab d-none" id="tab-agents">
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 fw-semibold mb-0">Field Agents</h2>
                    <button class="btn btn-sm btn-gradient-primary btn-new-user" data-role="field_agent"><i class="bi bi-plus-lg me-1"></i>Add Agent</button>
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
                            <label class="form-label small fw-semibold">Project-Specific Manager Assignments &amp; Permissions (leave all unchecked for default global manager access)</label>
                            <div class="table-responsive border rounded bg-white" style="max-height:260px;">
                                <table class="table table-sm table-hover align-middle small mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Assign</th>
                                            <th>Manager</th>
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

<!-- Application Approval Modal -->
<div class="modal fade" id="appDetailModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="appModalTitle">Application</h5>
                    <small class="text-muted" id="appModalSub"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="appModalBody"></div>
            <div class="modal-footer flex-wrap justify-content-between gap-2">
                <input type="text" class="form-control form-control-sm flex-grow-1" style="min-width:180px;" id="adminDecisionNote" placeholder="Decision note (optional)">
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-warning" id="btnAdminReview">In Review</button>
                    <button type="button" class="btn btn-sm btn-danger" id="btnAdminReject">Reject</button>
                    <button type="button" class="btn btn-sm btn-gradient-emerald" id="btnAdminApprove">Approve &amp; Credit</button>
                </div>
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
