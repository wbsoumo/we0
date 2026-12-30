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
    <link rel="icon" type="image/png" href="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/css/saas.css') ?>">
</head>
<body class="hold-transition sidebar-mini layout-fixed saas-bg">

<div id="toastContainer"></div>

<!-- Auth Gate -->
<div id="authGate" class="container py-5 d-none pf-auth-shell">
    <div class="card card-outline card-info overflow-hidden mt-4">
        <div class="row no-gutters">
            <div class="col-md-5 pf-auth-aside p-4 p-md-5 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-inline-flex align-items-center px-3 py-1 rounded-pill small mb-4" style="background:rgba(255,255,255,0.14);">
                        <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="18" height="18" class="mr-2 rounded"><span>Processing Desk</span>
                    </div>
                    <h2 class="h4 font-weight-bold text-white mb-2">PulseFlow Manager</h2>
                    <p class="small mb-0" style="color:rgba(255,255,255,0.78);">Claim live leads atomically, verify KYC documents, chat with field agents, and manage OTP approvals.</p>
                </div>
                <div class="small mt-4 pt-3" style="border-top:1px solid rgba(255,255,255,0.16);color:rgba(255,255,255,0.72);">
                    Real-time queue &bull; Atomic locks
                </div>
            </div>
            <div class="col-md-7 p-4 p-md-5 bg-white">
                <div class="mb-4">
                    <span class="badge badge-status pf-pill-sky mb-2">Backend Manager</span>
                    <h1 class="h5 font-weight-bold mb-1">Sign in to Manager Desk</h1>
                </div>
                <form id="managerLoginForm">
                    <div class="form-group mb-3">
                        <label class="small font-weight-bold text-secondary" for="loginIdentifier">Email or Mobile</label>
                        <input type="text" class="form-control" id="loginIdentifier" autocomplete="username" placeholder="manager@pulseflow.in" required>
                    </div>
                    <div class="form-group mb-4">
                        <label class="small font-weight-bold text-secondary" for="loginPassword">Password</label>
                        <input type="password" class="form-control" id="loginPassword" autocomplete="current-password" placeholder="Enter password" required>
                    </div>
                    <button type="submit" class="btn btn-gradient-primary btn-block py-2">Sign In <i class="fas fa-arrow-right ml-1"></i></button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- AdminLTE 3 Main Shell -->
<div id="portalShell" class="wrapper d-none">
    <nav class="main-header navbar navbar-expand navbar-white navbar-light">
        <ul class="navbar-nav align-items-center">
            <li class="nav-item">
                <a class="nav-link" data-widget="pushmenu" href="#" role="button" aria-label="Toggle navigation"><i class="fas fa-bars"></i></a>
            </li>
            <li class="nav-item d-none d-sm-inline-block">
                <span class="nav-link text-muted small font-weight-bold px-2">Manager Desk</span>
            </li>
        </ul>
        <ul class="navbar-nav ml-auto align-items-center gap-2">
            <li class="nav-item d-none d-sm-inline-block">
                <span class="badge badge-status pf-pill-slate mono" id="mgrLoadBadge">Load: 0/5</span>
            </li>
            <li class="nav-item">
                <select class="custom-select custom-select-sm" id="managerAvailabilitySelect" style="width:auto;">
                    <option value="online">Online</option>
                    <option value="busy">Busy</option>
                    <option value="offline">Offline</option>
                </select>
            </li>
            <li class="nav-item">
                <button class="btn btn-sm btn-gradient-primary" id="claimNextBtn"><i class="fas fa-bolt"></i><span>Claim Next</span></button>
            </li>
            <li class="nav-item">
                <button class="btn btn-sm btn-outline-secondary" id="refreshBtn" title="Refresh view"><i class="fas fa-sync-alt"></i></button>
            </li>
        </ul>
    </nav>

    <aside class="main-sidebar sidebar-light-indigo elevation-1" id="managerSidebar">
        <a href="#dashboard" class="brand-link">
            <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="30" height="30" class="rounded">
            <span class="brand-text">PulseFlow</span>
            <span class="badge badge-status pf-pill-sky ml-auto">Manager</span>
        </a>

        <div class="sidebar d-flex flex-column" style="height:calc(100vh - 57px);">
            <nav class="mt-2 flex-fill" style="min-height:0;overflow-y:auto;overflow-x:hidden;">
                <ul class="nav nav-pills nav-sidebar flex-column nav-child-indent" id="managerNav" data-widget="treeview" role="menu">
                    <li class="nav-header">Workspace</li>
                    <li class="nav-item">
                        <a href="#dashboard" class="nav-link active" data-tab="dashboard">
                            <i class="nav-icon fas fa-tachometer-alt"></i>
                            <p>Dashboard</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#queue" class="nav-link" data-tab="queue">
                            <i class="nav-icon fas fa-layer-group"></i>
                            <p>Live Queue<span class="right badge badge-warning d-none" id="mgrNavQueueBadge">0</span></p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#mine" class="nav-link" data-tab="mine">
                            <i class="nav-icon fas fa-briefcase"></i>
                            <p>My Applications<span class="right badge badge-primary d-none" id="mgrNavMineBadge">0</span></p>
                        </a>
                    </li>
                    <li class="nav-item d-none" id="mgrWorkspaceNavItem">
                        <a href="#workspace" class="nav-link" data-tab="workspace">
                            <i class="nav-icon fas fa-comments"></i>
                            <p>Active Workspace</p>
                        </a>
                    </li>

                    <li class="nav-header">Directory</li>
                    <li class="nav-item">
                        <a href="#campaigns" class="nav-link" data-tab="campaigns">
                            <i class="nav-icon fas fa-bullhorn"></i>
                            <p>Live Campaigns</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#notifications" class="nav-link" data-tab="notifications">
                            <i class="nav-icon fas fa-bell"></i>
                            <p>Notifications<span class="right badge badge-danger d-none" id="mgrNavNotifBadge">0</span></p>
                        </a>
                    </li>
                </ul>
            </nav>

            <div class="pf-sidebar-footer">
                <div class="d-flex align-items-center mb-2">
                    <img src="<?= Security::e($basePath) ?>/assets/img/avatar-manager.png" alt="Backend Manager" width="34" height="34" class="rounded-circle border mr-2" style="object-fit:cover;background:#eef2ff;">
                    <div class="min-width-0 flex-fill">
                        <div class="small font-weight-bold text-truncate" id="managerUserName">-</div>
                        <div class="text-muted" style="font-size:0.7rem;">Backend Manager</div>
                    </div>
                </div>
                <button id="managerLogoutBtn" class="btn btn-sm btn-outline-secondary btn-block"><i class="fas fa-sign-out-alt"></i><span>Sign Out</span></button>
            </div>
        </div>
    </aside>

    <div class="content-wrapper">
        <section class="content-header">
            <div class="container-fluid">
                <div class="row align-items-center">
                    <div class="col-sm-6">
                        <h1 id="pageHeading">Dashboard</h1>
                    </div>
                </div>
            </div>
        </section>

        <section class="content pb-4">
            <div class="container-fluid">
                <!-- KPIs -->
                <div class="row mb-2" id="managerKpiRow"></div>

                <!-- TAB: MANAGER DASHBOARD -->
                <section class="mgr-tab" id="tab-dashboard">
                    <div class="row">
                        <div class="col-lg-5 mb-3">
                            <div class="card card-outline card-primary h-100 mb-0">
                                <div class="card-header">
                                    <h2 class="card-title"><i class="fas fa-bullseye text-primary"></i>Expected Performance Targets</h2>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <div class="d-flex justify-content-between small font-weight-bold mb-1">
                                            <span>Today's Completion</span>
                                            <span id="mgrDailyTargetText">0 / 10 (0%)</span>
                                        </div>
                                        <div class="progress progress-sm rounded">
                                            <div class="progress-bar bg-primary" id="mgrDailyTargetBar" style="width:0%"></div>
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <div class="d-flex justify-content-between small font-weight-bold mb-1">
                                            <span>Monthly Target</span>
                                            <span id="mgrMonthlyTargetText">0 / 200 (0%)</span>
                                        </div>
                                        <div class="progress progress-sm rounded">
                                            <div class="progress-bar bg-success" id="mgrMonthlyTargetBar" style="width:0%"></div>
                                        </div>
                                    </div>
                                    <div class="row text-center mt-3" id="mgrOutcomeMiniRow"></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-7 mb-3">
                            <div class="card card-outline card-info h-100 mb-0">
                                <div class="card-header">
                                    <h2 class="card-title"><i class="fas fa-chart-line text-info"></i>7-Day Processing Trend vs Daily Target</h2>
                                </div>
                                <div class="card-body">
                                    <canvas id="mgrTrendChart" height="150"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-lg-7 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header">
                                    <h2 class="card-title">Assigned Projects &amp; Active Permissions</h2>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0 small">
                                            <thead><tr><th>Campaign</th><th>Handled / Done</th><th>Granted Permissions</th></tr></thead>
                                            <tbody id="mgrDashCampaignsBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-5 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header">
                                    <h2 class="card-title">Recent Handled Leads</h2>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0 small">
                                            <thead><tr><th>Lead</th><th>Campaign</th><th>Status</th><th class="text-right">Action</th></tr></thead>
                                            <tbody id="mgrDashRecentBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: QUEUE -->
                <section class="mgr-tab d-none" id="tab-queue">
                    <div class="card card-outline card-warning">
                        <div class="card-header">
                            <h2 class="card-title">Incoming &amp; Active Queue</h2>
                            <div class="card-tools">
                                <select class="custom-select custom-select-sm" id="queueCampaignFilter" style="min-width:190px;">
                                    <option value="">All Campaigns</option>
                                </select>
                                <span class="pf-live-pill" id="mgrPollBadge"><span class="pf-live-dot"></span><span>Live Sync</span></span>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0 small">
                                    <thead><tr><th>Pos</th><th>Priority</th><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Assigned</th><th>Lock</th><th>Status</th><th class="text-right">Action</th></tr></thead>
                                    <tbody id="mgrQueueBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: MY APPLICATIONS -->
                <section class="mgr-tab d-none" id="tab-mine">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h2 class="card-title">My Assigned Applications</h2>
                            <div class="card-tools">
                                <input type="search" class="form-control form-control-sm" id="mgrAppSearch" placeholder="Search ID, customer, mobile..." style="width:210px;">
                                <select class="custom-select custom-select-sm" id="mgrAppStatus" style="width:185px;">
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
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0 small">
                                    <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>OTP</th><th>Status</th><th class="text-right">Action</th></tr></thead>
                                    <tbody id="mgrAppsBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: CAMPAIGNS -->
                <section class="mgr-tab d-none" id="tab-campaigns">
                    <div class="row" id="mgrCampaignsGrid"></div>
                </section>

                <!-- TAB: NOTIFICATIONS -->
                <section class="mgr-tab d-none" id="tab-notifications">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h2 class="card-title">Notifications</h2>
                            <div class="card-tools">
                                <button class="btn btn-sm btn-outline-secondary" id="mgrMarkReadBtn">Mark All Read</button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <ul class="list-group list-group-flush small" id="mgrNotifsList"></ul>
                        </div>
                    </div>
                </section>

                <!-- TAB: DEDICATED APPLICATION PROCESSING WORKSPACE -->
                <section class="mgr-tab d-none" id="tab-workspace">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <div class="d-flex align-items-center gap-2 min-width-0">
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="wsBackBtn"><i class="fas fa-arrow-left"></i><span>Back</span></button>
                                <div class="min-width-0">
                                    <div class="font-weight-bold text-truncate" id="procTitle">Application Workspace</div>
                                    <div class="small text-muted text-truncate" id="procSub">-</div>
                                </div>
                            </div>
                            <div class="card-tools">
                                <span class="badge badge-light border mono px-2 py-1" id="wsLockBadge">-</span>
                                <span id="procStatusBadge"></span>
                                <button type="button" class="btn btn-sm btn-gradient-emerald" id="wsStartSessionBtn"><i class="fas fa-play-circle"></i><span>Start Application</span></button>
                            </div>
                        </div>
                        <div class="card-body py-2">
                            <div class="d-flex flex-wrap align-items-center gap-2 pb-2 border-bottom">
                                <span class="small font-weight-bold text-muted mr-1" style="min-width:85px;">Stage:</span>
                                <button type="button" class="btn btn-sm btn-outline-primary btn-proc-status" data-status="Processing">Processing</button>
                                <button type="button" class="btn btn-sm btn-outline-warning btn-proc-status" data-status="Documents Required">Docs Required</button>
                                <button type="button" class="btn btn-sm btn-outline-success btn-proc-status" data-status="Processing Completed">Complete Processing</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary btn-proc-status" data-status="Queued">Release to Queue</button>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-2 pt-2" id="wsFinalActionsBar">
                                <span class="small font-weight-bold text-muted mr-1" style="min-width:85px;">Final Action:</span>
                                <button type="button" class="btn btn-sm btn-outline-warning btn-final-action" data-action="push_admin_review" data-perm="can_push_admin_review">Push Admin Review</button>
                                <button type="button" class="btn btn-sm btn-outline-success btn-final-action" data-action="direct_approve" data-perm="can_direct_approve">Direct Approve</button>
                                <button type="button" class="btn btn-sm btn-gradient-emerald btn-final-action" data-action="approve_with_credit" data-perm="can_approve_with_credit">Approve + Credit Balance</button>
                                <button type="button" class="btn btn-sm btn-outline-danger btn-final-action" data-action="reject" data-perm="can_reject">Reject</button>
                                <button type="button" class="btn btn-sm btn-outline-dark btn-final-action" data-action="hold" data-perm="can_hold">Put On Hold</button>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <!-- LEFT SIDEBAR: CUSTOMER DETAILS, DOCUMENTS & OTP -->
                        <div class="col-lg-5 col-xl-4">
                            <div class="card">
                                <div class="card-header">
                                    <h3 class="card-title">Customer &amp; Form Details</h3>
                                </div>
                                <div class="card-body">
                                    <div class="pf-inset-card p-2 mb-3">
                                        <div class="font-weight-bold" id="procCustomerName">-</div>
                                        <div class="small text-muted mono" id="procCustomerMeta">-</div>
                                    </div>
                                    <div class="row mb-2" id="procDynamicFields"></div>

                                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2 mt-2"><i class="fas fa-folder-open mr-1"></i>Documents</h6>
                                    <div class="row" id="wsDocsSidebar"></div>
                                </div>
                            </div>

                            <!-- Restricted Manager Multi-OTP Console -->
                            <div id="wsMultiOtpCard" class="card">
                                <div class="card-header">
                                    <h3 class="card-title"><i class="fas fa-shield-alt text-primary"></i>Restricted OTP Console</h3>
                                    <div class="card-tools">
                                        <span class="badge badge-light border" id="wsOtpCountBadge">0</span>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="input-group input-group-sm mb-2">
                                        <input type="text" class="form-control" id="wsOtpPurposeInput" placeholder="OTP label (e.g. Aadhaar / Bank OTP)" value="Customer Verification OTP">
                                        <div class="input-group-append">
                                            <button type="button" class="btn btn-gradient-primary" id="btnRequestCustomerOtp">Request OTP</button>
                                        </div>
                                    </div>
                                    <div id="wsOtpRequestsList" class="vstack gap-2 small"></div>
                                </div>
                            </div>

                            <!-- Legacy Provider OTP Verification (when enabled) -->
                            <div id="procOtpCard" class="card d-none">
                                <div class="card-header">
                                    <h3 class="card-title"><i class="fas fa-check-shield text-primary"></i>Official Provider OTP</h3>
                                    <div class="card-tools"><span id="procOtpStatusBadge"></span></div>
                                </div>
                                <div class="card-body">
                                    <button type="button" class="btn btn-sm btn-gradient-primary btn-block mb-2" id="btnInitiateOtp">Initiate Provider OTP</button>
                                    <div class="input-group input-group-sm">
                                        <input type="text" class="form-control mono" id="providerOtpInput" placeholder="Enter OTP">
                                        <div class="input-group-append">
                                            <button type="button" class="btn btn-outline-success" id="btnConfirmOtp">Verify</button>
                                        </div>
                                    </div>
                                    <div id="sandboxOtpAlert" class="small text-primary mt-2 d-none"></div>
                                </div>
                            </div>

                            <!-- Internal Remarks & Timeline -->
                            <div class="card">
                                <div class="card-header">
                                    <h3 class="card-title">Remarks &amp; Status Timeline</h3>
                                </div>
                                <div class="card-body">
                                    <form id="wsInternalNoteForm" class="input-group input-group-sm mb-2">
                                        <input class="form-control" id="wsInternalNoteInput" placeholder="Private internal remark..." required>
                                        <div class="input-group-append">
                                            <button class="btn btn-outline-secondary" type="submit">Add</button>
                                        </div>
                                    </form>
                                    <ul class="list-group list-group-flush small mb-3" id="wsInternalNotesList" style="max-height:130px;overflow-y:auto;"></ul>

                                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Status Timeline</h6>
                                    <ul class="list-group list-group-flush small" id="procHistoryList" style="max-height:170px;overflow-y:auto;"></ul>
                                </div>
                            </div>
                        </div>

                        <!-- RIGHT SIDE: WHATSAPP-STYLE LIVE AGENT CHAT -->
                        <div class="col-lg-7 col-xl-8">
                            <div class="card h-100">
                                <div class="card-header">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="kpi-icon kpi-emerald" style="width:36px;height:36px;"><i class="fab fa-whatsapp"></i></div>
                                        <div>
                                            <div class="font-weight-bold small" id="wsChatAgentName">Field Agent</div>
                                            <div class="text-muted" style="font-size:0.74rem;" id="wsChatAgentMeta">Live Chat &bull; Auto-refresh</div>
                                        </div>
                                    </div>
                                    <div class="card-tools">
                                        <span class="badge badge-light border"><i class="fas fa-check-double text-primary mr-1"></i>Read Receipts On</span>
                                    </div>
                                </div>
                                <div class="card-body d-flex flex-column">
                                    <div class="wa-chat-canvas flex-fill mb-2" id="wsChatMessages"></div>

                                    <div id="wsChatFilePreview" class="d-none small text-primary bg-light border rounded px-2 py-1 mb-2 justify-content-between align-items-center">
                                        <span id="wsChatFileName" class="text-truncate"></span>
                                        <button type="button" class="close" id="wsChatFileClear" aria-label="Clear"><span aria-hidden="true">&times;</span></button>
                                    </div>

                                    <form id="procNoteForm" class="pf-chat-composer">
                                        <input type="file" id="wsChatFileInput" class="d-none" accept="image/*,application/pdf">
                                        <button type="button" class="btn btn-outline-secondary pf-chat-attach-btn" id="wsChatAttachBtn" title="Attach Image or PDF"><i class="fas fa-paperclip"></i></button>
                                        <textarea class="form-control pf-chat-textarea" id="procNoteInput" rows="2" placeholder="Type message to field agent... (Enter to send, Shift+Enter for new line)"></textarea>
                                        <button class="btn btn-gradient-emerald pf-chat-send-btn" type="submit" id="wsChatSendBtn" data-compact-busy="1"><i class="fas fa-paper-plane"></i><span>Send</span></button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </section>
    </div>
</div>

<!-- Lead Inspect Details Modal (Inspect Before Starting Session) -->
<div class="modal fade" id="mgrInspectModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title font-weight-bold mb-0" id="mgrInspectTitle">Inspect Lead</h5>
                    <small class="text-muted" id="mgrInspectSub">-</small>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="mgrInspectBody"></div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Close</button>
                <button type="button" class="btn btn-sm btn-outline-primary" id="mgrInspectOpenWsBtn"><i class="fas fa-columns"></i><span>Open Desk View</span></button>
                <button type="button" class="btn btn-sm btn-gradient-emerald" id="mgrInspectStartBtn"><i class="fas fa-play-circle"></i><span>Start Application</span></button>
            </div>
        </div>
    </div>
</div>

<!-- Lightbox Preview Modal for Sidebar Documents -->
<div class="modal fade" id="docPreviewModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title font-weight-bold mb-0" id="docModalTitle">Document</h6>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body text-center bg-light">
                <img id="docModalImg" src="" alt="Document" class="img-fluid rounded d-none" style="max-height:70vh;">
                <div id="docModalPdfNotice" class="py-4 d-none">
                    <p class="small text-muted mb-2">PDF or non-image file.</p>
                    <a id="docModalOpenLink" href="#" target="_blank" class="btn btn-sm btn-primary">Open File in New Tab</a>
                </div>
            </div>
            <div class="modal-footer py-2">
                <a id="docModalDownloadBtn" href="#" download class="btn btn-sm btn-outline-primary"><i class="fas fa-download"></i><span>Download</span></a>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/js/saas-core.js') ?>"></script>
<script src="<?= Security::e($scriptDir) ?>/assets/manager.js?v=<?= (int) @filemtime(__DIR__ . '/assets/manager.js') ?>"></script>
</body>
</html>
