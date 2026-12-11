<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';

$csrf = Security::getCsrfToken();
$scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/manager/index.php'))), '/');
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
    <title>Backend Manager Portal • PulseFlow</title>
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
            <div class="kpi-icon kpi-violet mx-auto mb-3"><i class="bi bi-inboxes"></i></div>
            <h1 class="h5 fw-bold mb-1">Manager Portal Sign In</h1>
        </div>
        <form id="managerLoginForm">
            <div class="mb-3"><label class="form-label small fw-semibold">Email or Mobile</label><input type="text" class="form-control" id="loginIdentifier" required></div>
            <div class="mb-3"><label class="form-label small fw-semibold">Password</label><input type="password" class="form-control" id="loginPassword" required></div>
            <button type="submit" class="btn btn-gradient-primary w-100">Sign In</button>
        </form>
    </div>
</div>

<!-- Main Shell -->
<div id="portalShell" class="d-none d-flex">
    <aside class="glass-sidebar p-3 d-flex flex-column" id="managerSidebar">
        <div class="d-flex align-items-center justify-content-between mb-4 px-2">
            <span class="fw-bold fs-5 brand-gradient">PulseFlow</span>
            <span class="badge text-bg-secondary">Manager</span>
        </div>
        <ul class="nav nav-pills flex-column gap-1 mb-auto" id="managerNav">
            <li><a href="#queue" class="nav-link active" data-tab="queue"><i class="bi bi-layers"></i>Live Queue</a></li>
            <li><a href="#mine" class="nav-link" data-tab="mine"><i class="bi bi-briefcase"></i>My Applications</a></li>
            <li><a href="#campaigns" class="nav-link" data-tab="campaigns"><i class="bi bi-megaphone"></i>Live Campaigns</a></li>
            <li><a href="#notifications" class="nav-link" data-tab="notifications"><i class="bi bi-bell"></i>Notifications</a></li>
        </ul>
        <div class="pt-3 border-top mt-3">
            <div class="small fw-semibold px-2 text-truncate" id="managerUserName">-</div>
            <button id="managerLogoutBtn" class="btn btn-sm btn-outline-danger w-100 mt-2"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</button>
        </div>
    </aside>

    <div class="flex-grow-1 p-3 p-lg-4" style="min-width:0;">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
            <div class="d-flex align-items-center gap-2">
                <button class="btn btn-sm btn-outline-secondary d-lg-none" id="mobileSidebarBtn"><i class="bi bi-list"></i></button>
                <h1 class="h4 fw-bold mb-0" id="pageHeading">Live Queue</h1>
            </div>
            <div class="d-flex align-items-center gap-2">
                <select class="form-select form-select-sm" id="managerAvailabilitySelect" style="width:auto;">
                    <option value="online">Online</option>
                    <option value="busy">Busy</option>
                    <option value="offline">Offline</option>
                </select>
                <button class="btn btn-sm btn-gradient-primary" id="claimNextBtn"><i class="bi bi-lightning-charge me-1"></i>Claim Next</button>
                <button class="btn btn-sm btn-outline-primary" id="refreshBtn"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
        </div>

        <!-- KPIs -->
        <div class="row g-3 mb-4" id="managerKpiRow"></div>

        <!-- TAB: QUEUE -->
        <section class="mgr-tab" id="tab-queue">
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h6 fw-semibold mb-0">Incoming &amp; Active Queue</h2>
                    <div class="d-flex gap-2">
                        <select class="form-select form-select-sm" id="queueCampaignFilter" style="min-width:190px;">
                            <option value="">All Campaigns</option>
                        </select>
                        <span class="badge text-bg-light border align-self-center" id="mgrPollBadge"><i class="bi bi-broadcast text-success me-1"></i>Live Sync</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>Pos</th><th>Priority</th><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Assigned</th><th>Lock</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                        <tbody id="mgrQueueBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: MY APPLICATIONS -->
        <section class="mgr-tab d-none" id="tab-mine">
            <div class="glass-card p-3 p-md-4">
                <div class="row g-2 mb-3">
                    <div class="col-md-4"><input type="search" class="form-control form-control-sm" id="mgrAppSearch" placeholder="Search ID, customer, mobile..."></div>
                    <div class="col-md-3">
                        <select class="form-select form-select-sm" id="mgrAppStatus">
                            <option value="">All Statuses</option>
                            <option value="Assigned">Assigned</option>
                            <option value="Processing">Processing</option>
                            <option value="Verification Pending">Verification Pending</option>
                            <option value="Verification Successful">Verification Successful</option>
                            <option value="Verification Failed">Verification Failed</option>
                            <option value="In Review">In Review</option>
                            <option value="Completed">Completed</option>
                            <option value="Approved">Approved</option>
                            <option value="Rejected">Rejected</option>
                        </select>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>OTP</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                        <tbody id="mgrAppsBody"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- TAB: CAMPAIGNS -->
        <section class="mgr-tab d-none" id="tab-campaigns">
            <div class="row g-3" id="mgrCampaignsGrid"></div>
        </section>

        <!-- TAB: NOTIFICATIONS -->
        <section class="mgr-tab d-none" id="tab-notifications">
            <div class="glass-card p-3 p-md-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 fw-semibold mb-0">Notifications</h2>
                    <button class="btn btn-sm btn-outline-secondary" id="mgrMarkReadBtn">Mark All Read</button>
                </div>
                <ul class="list-group list-group-flush small" id="mgrNotifsList"></ul>
            </div>
        </section>
    </div>
</div>

<!-- Processing Workspace Modal -->
<div class="modal fade" id="processModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="procTitle">Application Workspace</h5>
                    <small class="text-muted" id="procSub"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4">
                    <div class="col-lg-7">
                        <div class="p-3 rounded border bg-light mb-3 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="fw-bold" id="procCustomerName">-</div>
                                <div class="small text-muted mono" id="procCustomerMeta">-</div>
                            </div>
                            <div id="procStatusBadge"></div>
                        </div>

                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Customer &amp; Dynamic Fields</h6>
                        <div class="row g-2 mb-4" id="procDynamicFields"></div>

                        <!-- Provider OTP Panel -->
                        <div id="procOtpCard" class="p-3 rounded border bg-white mb-4 d-none">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="small fw-bold mb-0"><i class="bi bi-shield-check text-primary me-1"></i>Official Provider OTP Verification</h6>
                                <span id="procOtpStatusBadge"></span>
                            </div>
                            <div class="d-flex flex-wrap gap-2 align-items-center">
                                <button type="button" class="btn btn-sm btn-gradient-primary" id="btnInitiateOtp">Initiate Provider OTP</button>
                                <div class="input-group input-group-sm" style="max-width:260px;">
                                    <input type="text" class="form-control mono" id="providerOtpInput" placeholder="Enter OTP">
                                    <button type="button" class="btn btn-outline-success" id="btnConfirmOtp">Verify OTP</button>
                                </div>
                            </div>
                            <div id="sandboxOtpAlert" class="small text-primary mt-2 d-none"></div>
                        </div>

                        <!-- Processing Status Controls -->
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Processing Status</h6>
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <button type="button" class="btn btn-sm btn-outline-primary btn-proc-status" data-status="Processing">Processing</button>
                            <button type="button" class="btn btn-sm btn-outline-warning btn-proc-status" data-status="In Review">In Review</button>
                            <button type="button" class="btn btn-sm btn-gradient-emerald btn-proc-status" data-status="Completed">Completed</button>
                            <button type="button" class="btn btn-sm btn-outline-danger btn-proc-status" data-status="Rejected">Rejected</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary btn-proc-status" data-status="Queued">Release to Queue</button>
                        </div>
                    </div>

                    <div class="col-lg-5">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Agent Chat &amp; Internal Notes</h6>
                        <form id="procNoteForm" class="mb-3">
                            <div class="input-group input-group-sm mb-2">
                                <input class="form-control" id="procNoteInput" placeholder="Message agent or add internal note..." required>
                                <button class="btn btn-primary" type="submit">Send</button>
                            </div>
                            <select class="form-select form-select-sm" id="procNoteVisibility">
                                <option value="0" selected>Send to Field Agent (Chat)</option>
                                <option value="1">Internal Remark Only (Hidden from Agent)</option>
                            </select>
                        </form>
                        <ul class="list-group list-group-flush small mb-4" id="procNotesList" style="max-height:190px;overflow-y:auto;"></ul>

                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Activity Timeline</h6>
                        <ul class="list-group list-group-flush small" id="procHistoryList" style="max-height:200px;overflow-y:auto;"></ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js"></script>
<script src="<?= Security::e($scriptDir) ?>/assets/manager.js"></script>
</body>
</html>
