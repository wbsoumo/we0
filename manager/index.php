<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';

$csrf = Security::getCsrfToken();
$hasSession = !empty($_SESSION['user_id']);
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
    <meta name="pf-has-session" content="<?= $hasSession ? '1' : '0' ?>">
    <title>Backend Manager Portal • PulseFlow</title>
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
                        <span class="pf-live-dot"></span><span>Processing Desk</span>
                    </div>
                    <h2 class="h4 fw-bold text-white mb-2">PulseFlow Manager</h2>
                    <p class="small text-white-50 mb-0">Claim live leads atomically, verify KYC documents, chat with field agents, and manage OTP approvals.</p>
                </div>
                <div class="small text-white-50 mt-4 pt-3 border-top border-white border-opacity-10">
                    Real-time queue • Atomic locks
                </div>
            </div>
            <div class="col-md-7 p-4 p-md-5 bg-white">
                <div class="mb-4">
                    <span class="badge badge-status pf-pill-sky mb-2">Backend Manager</span>
                    <h1 class="h5 fw-bold mb-1">Sign in to Manager Desk</h1>
                </div>
                <form id="managerLoginForm">
                    <div class="mb-3"><label class="form-label small fw-semibold text-secondary">Email or Mobile</label><input type="text" class="form-control" id="loginIdentifier" placeholder="manager@pulseflow.in" required></div>
                    <div class="mb-4"><label class="form-label small fw-semibold text-secondary">Password</label><input type="password" class="form-control" id="loginPassword" placeholder="Enter password" required></div>
                    <button type="submit" class="btn btn-gradient-primary w-100 py-2">Sign In <i class="bi bi-arrow-right ms-1"></i></button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="pf-sidebar-backdrop" id="managerSidebarBackdrop"></div>

<!-- Main Shell -->
<div id="portalShell" class="d-none d-flex">
    <aside class="glass-sidebar p-3 d-flex flex-column" id="managerSidebar">
        <div class="d-flex align-items-center justify-content-between mb-3 px-2 py-1">
            <div class="d-flex align-items-center gap-2">
                <span class="kpi-icon kpi-violet" style="width:30px;height:30px;font-size:0.9rem;"><i class="bi bi-inboxes"></i></span>
                <span class="fw-bold fs-5 brand-gradient pf-heading">PulseFlow</span>
            </div>
            <span class="badge badge-status pf-pill-sky">Manager</span>
        </div>
        <ul class="nav nav-pills flex-column gap-1 mb-auto" id="managerNav">
            <li class="pf-nav-section">Workspace</li>
            <li><a href="#dashboard" class="nav-link active" data-tab="dashboard"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a></li>
            <li><a href="#queue" class="nav-link d-flex justify-content-between align-items-center" data-tab="queue"><span><i class="bi bi-layers"></i>Live Queue</span><span class="badge rounded-pill text-bg-warning d-none" id="mgrNavQueueBadge">0</span></a></li>
            <li><a href="#mine" class="nav-link d-flex justify-content-between align-items-center" data-tab="mine"><span><i class="bi bi-briefcase"></i>My Applications</span><span class="badge rounded-pill text-bg-primary d-none" id="mgrNavMineBadge">0</span></a></li>
            <li class="d-none" id="mgrWorkspaceNavItem"><a href="#workspace" class="nav-link" data-tab="workspace"><i class="bi bi-chat-square-text"></i><span>Active Workspace</span></a></li>
            <li class="pf-nav-section">Directory</li>
            <li><a href="#campaigns" class="nav-link" data-tab="campaigns"><i class="bi bi-megaphone"></i><span>Live Campaigns</span></a></li>
            <li><a href="#notifications" class="nav-link d-flex justify-content-between align-items-center" data-tab="notifications"><span><i class="bi bi-bell"></i>Notifications</span><span class="badge rounded-pill text-bg-danger d-none" id="mgrNavNotifBadge">0</span></a></li>
        </ul>
        <div class="pt-3 border-top mt-3">
            <div class="d-flex align-items-center gap-2 px-2 mb-2">
                <span class="pf-avatar">BM</span>
                <div class="small fw-semibold text-truncate" id="managerUserName">-</div>
            </div>
            <button id="managerLogoutBtn" class="btn btn-sm btn-outline-secondary w-100"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</button>
        </div>
    </aside>

    <div class="flex-grow-1 d-flex flex-column" style="min-width:0;">
        <header class="pf-topbar d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2 min-width-0">
                <button class="btn btn-sm btn-outline-secondary d-lg-none" id="mobileSidebarBtn"><i class="bi bi-list"></i></button>
                <span class="text-muted small d-none d-sm-inline">Manager /</span>
                <h1 class="h5 fw-bold mb-0 text-truncate" id="pageHeading">Dashboard</h1>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="badge badge-status pf-pill-slate mono" id="mgrLoadBadge">Load: 0/5</span>
                <select class="form-select form-select-sm" id="managerAvailabilitySelect" style="width:auto;">
                    <option value="online">Online</option>
                    <option value="busy">Busy</option>
                    <option value="offline">Offline</option>
                </select>
                <button class="btn btn-sm btn-gradient-primary" id="claimNextBtn"><i class="bi bi-lightning-charge me-1"></i>Claim Next</button>
                <button class="btn btn-sm btn-outline-secondary" id="refreshBtn" title="Refresh view"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
        </header>
        <div class="p-3 p-lg-4">

        <!-- KPIs -->
        <div class="row g-3 mb-4" id="managerKpiRow"></div>

        <!-- TAB: MANAGER DASHBOARD -->
        <section class="mgr-tab" id="tab-dashboard">
            <div class="row g-4 mb-4">
                <div class="col-lg-5">
                    <div class="glass-card p-3 p-md-4 h-100">
                        <h2 class="h6 fw-semibold mb-3">Expected Performance Targets</h2>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between small fw-semibold mb-1">
                                <span>Today's Completion</span>
                                <span id="mgrDailyTargetText">0 / 10 (0%)</span>
                            </div>
                            <div class="progress" style="height:10px;">
                                <div class="progress-bar bg-primary" id="mgrDailyTargetBar" style="width:0%"></div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between small fw-semibold mb-1">
                                <span>Monthly Target</span>
                                <span id="mgrMonthlyTargetText">0 / 200 (0%)</span>
                            </div>
                            <div class="progress" style="height:10px;">
                                <div class="progress-bar bg-success" id="mgrMonthlyTargetBar" style="width:0%"></div>
                            </div>
                        </div>
                        <div class="row g-2 text-center mt-2" id="mgrOutcomeMiniRow"></div>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="glass-card p-3 p-md-4 h-100">
                        <h2 class="h6 fw-semibold mb-3">7-Day Processing Trend vs Daily Target</h2>
                        <canvas id="mgrTrendChart" height="150"></canvas>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="glass-card p-3 p-md-4 h-100">
                        <h2 class="h6 fw-semibold mb-3">Assigned Projects &amp; Active Permissions</h2>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Campaign</th><th>Handled / Done</th><th>Granted Permissions</th></tr></thead>
                                <tbody id="mgrDashCampaignsBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="glass-card p-3 p-md-4 h-100">
                        <h2 class="h6 fw-semibold mb-3">Recent Handled Leads</h2>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small mb-0">
                                <thead><tr><th>Lead</th><th>Campaign</th><th>Status</th><th></th></tr></thead>
                                <tbody id="mgrDashRecentBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- TAB: QUEUE -->
        <section class="mgr-tab d-none" id="tab-queue">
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

        <!-- TAB: DEDICATED APPLICATION PROCESSING WORKSPACE -->
        <section class="mgr-tab d-none" id="tab-workspace">
            <div class="glass-card p-3 mb-3">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="wsBackBtn"><i class="bi bi-arrow-left me-1"></i>Back</button>
                        <div>
                            <div class="fw-bold" id="procTitle">Application Workspace</div>
                            <div class="small text-muted" id="procSub">-</div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge text-bg-light border mono" id="wsLockBadge">-</span>
                        <span id="procStatusBadge"></span>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-3 pt-2 border-top align-items-center">
                    <span class="small fw-semibold text-muted me-1">Stage:</span>
                    <button type="button" class="btn btn-sm btn-outline-primary btn-proc-status" data-status="Processing">Processing</button>
                    <button type="button" class="btn btn-sm btn-outline-warning btn-proc-status" data-status="Documents Required">Docs Required</button>
                    <button type="button" class="btn btn-sm btn-outline-success btn-proc-status" data-status="Processing Completed">Complete Processing</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary btn-proc-status" data-status="Queued">Release to Queue</button>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-2 pt-2 border-top align-items-center" id="wsFinalActionsBar">
                    <span class="small fw-semibold text-muted me-1">Final Action:</span>
                    <button type="button" class="btn btn-sm btn-outline-warning btn-final-action" data-action="push_admin_review" data-perm="can_push_admin_review">Push Admin Review</button>
                    <button type="button" class="btn btn-sm btn-outline-success btn-final-action" data-action="direct_approve" data-perm="can_direct_approve">Direct Approve</button>
                    <button type="button" class="btn btn-sm btn-gradient-emerald btn-final-action" data-action="approve_with_credit" data-perm="can_approve_with_credit">Approve + Credit Balance</button>
                    <button type="button" class="btn btn-sm btn-outline-danger btn-final-action" data-action="reject" data-perm="can_reject">Reject</button>
                    <button type="button" class="btn btn-sm btn-outline-dark btn-final-action" data-action="hold" data-perm="can_hold">Put On Hold</button>
                </div>
            </div>

            <div class="row g-3">
                <!-- LEFT SIDEBAR: CUSTOMER DETAILS, DOCUMENTS & OTP -->
                <div class="col-lg-5 col-xl-4">
                    <div class="glass-card p-3 mb-3">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Customer &amp; Form Sidebar</h6>
                        <div class="p-2 rounded border bg-white mb-3">
                            <div class="fw-bold" id="procCustomerName">-</div>
                            <div class="small text-muted mono" id="procCustomerMeta">-</div>
                        </div>
                        <div class="row g-2 mb-3" id="procDynamicFields"></div>

                        <h6 class="small fw-bold text-uppercase text-muted mb-2"><i class="bi bi-folder2-open me-1"></i>Documents</h6>
                        <div class="row g-2" id="wsDocsSidebar"></div>
                    </div>

                    <!-- Restricted Manager Multi-OTP Console -->
                    <div id="wsMultiOtpCard" class="glass-card p-3 mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="small fw-bold mb-0"><i class="bi bi-shield-lock text-primary me-1"></i>Restricted OTP Console</h6>
                            <span class="badge text-bg-light border" id="wsOtpCountBadge">0</span>
                        </div>
                        <div class="input-group input-group-sm mb-2">
                            <input type="text" class="form-control" id="wsOtpPurposeInput" placeholder="OTP label (e.g. Aadhaar / Bank OTP)" value="Customer Verification OTP">
                            <button type="button" class="btn btn-gradient-primary" id="btnRequestCustomerOtp">Request OTP</button>
                        </div>
                        <div id="wsOtpRequestsList" class="vstack gap-2 small"></div>
                    </div>

                    <!-- Legacy Provider OTP Verification (when enabled) -->
                    <div id="procOtpCard" class="glass-card p-3 mb-3 d-none">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="small fw-bold mb-0"><i class="bi bi-shield-check text-primary me-1"></i>Official Provider OTP</h6>
                            <span id="procOtpStatusBadge"></span>
                        </div>
                        <div class="d-grid gap-2">
                            <button type="button" class="btn btn-sm btn-gradient-primary" id="btnInitiateOtp">Initiate Provider OTP</button>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control mono" id="providerOtpInput" placeholder="Enter OTP">
                                <button type="button" class="btn btn-outline-success" id="btnConfirmOtp">Verify</button>
                            </div>
                        </div>
                        <div id="sandboxOtpAlert" class="small text-primary mt-2 d-none"></div>
                    </div>

                    <!-- Internal Remarks & Timeline -->
                    <div class="glass-card p-3">
                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Internal Manager Remarks</h6>
                        <form id="wsInternalNoteForm" class="input-group input-group-sm mb-2">
                            <input class="form-control" id="wsInternalNoteInput" placeholder="Private internal remark..." required>
                            <button class="btn btn-outline-secondary" type="submit">Add</button>
                        </form>
                        <ul class="list-group list-group-flush small mb-3" id="wsInternalNotesList" style="max-height:130px;overflow-y:auto;"></ul>

                        <h6 class="small fw-bold text-uppercase text-muted mb-2">Status Timeline</h6>
                        <ul class="list-group list-group-flush small" id="procHistoryList" style="max-height:170px;overflow-y:auto;"></ul>
                    </div>
                </div>

                <!-- RIGHT SIDE: WHATSAPP-STYLE LIVE AGENT CHAT -->
                <div class="col-lg-7 col-xl-8">
                    <div class="glass-card p-3 h-100 d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-center pb-2 mb-2 border-bottom">
                            <div class="d-flex align-items-center gap-2">
                                <div class="kpi-icon kpi-emerald" style="width:36px;height:36px;"><i class="bi bi-whatsapp"></i></div>
                                <div>
                                    <div class="fw-bold small" id="wsChatAgentName">Field Agent</div>
                                    <div class="text-muted" style="font-size:0.75rem;" id="wsChatAgentMeta">Live Chat • Auto-refresh 2s</div>
                                </div>
                            </div>
                            <span class="badge text-bg-light border"><i class="bi bi-check2-all text-primary me-1"></i>Read Receipts On</span>
                        </div>

                        <div class="wa-chat-canvas flex-grow-1 mb-2" id="wsChatMessages"></div>

                        <div id="wsChatFilePreview" class="d-none small text-primary bg-light border rounded px-2 py-1 mb-2 d-flex justify-content-between align-items-center">
                            <span id="wsChatFileName" class="text-truncate"></span>
                            <button type="button" class="btn-close btn-sm" id="wsChatFileClear"></button>
                        </div>

                        <form id="procNoteForm" class="d-flex gap-2 align-items-center">
                            <input type="file" id="wsChatFileInput" class="d-none" accept="image/*,application/pdf">
                            <button type="button" class="btn btn-outline-secondary" id="wsChatAttachBtn" title="Attach Image or PDF"><i class="bi bi-paperclip"></i></button>
                            <input class="form-control" id="procNoteInput" placeholder="Type message to field agent..." autocomplete="off">
                            <button class="btn btn-gradient-emerald px-4" type="submit" id="wsChatSendBtn"><i class="bi bi-send-fill me-1"></i>Send</button>
                        </form>
                    </div>
                </div>
            </div>
        </section>
        </div>
    </div>
</div>

<!-- Lightbox Preview Modal for Sidebar Documents -->
<div class="modal fade" id="docPreviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold mb-0" id="docModalTitle">Document</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center bg-light">
                <img id="docModalImg" src="" alt="Document" class="img-fluid rounded d-none" style="max-height:70vh;">
                <div id="docModalPdfNotice" class="py-4 d-none">
                    <p class="small text-muted mb-2">PDF or non-image file.</p>
                    <a id="docModalOpenLink" href="#" target="_blank" class="btn btn-sm btn-primary">Open File in New Tab</a>
                </div>
            </div>
            <div class="modal-footer py-2">
                <a id="docModalDownloadBtn" href="#" download class="btn btn-sm btn-outline-primary"><i class="bi bi-download me-1"></i>Download</a>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js"></script>
<script src="<?= Security::e($scriptDir) ?>/assets/manager.js"></script>
</body>
</html>
