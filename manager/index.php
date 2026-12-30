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
                <button class="btn btn-sm btn-warning font-weight-bold" id="mgrEnablePushBtn" title="Enable real-time browser notifications">
                    <i class="fas fa-bell mr-1"></i><span>Enable Alerts</span>
                </button>
            </li>
            <li class="nav-item">
                <button class="btn btn-sm btn-success font-weight-bold" id="mgrAttendanceBtn" title="Daily Check-In / Check-Out">
                    <i class="fas fa-user-check mr-1"></i><span>Check In</span>
                </button>
            </li>
            <li class="nav-item">
                <select class="custom-select custom-select-sm" id="managerAvailabilitySelect" style="width:auto;">
                    <option value="online">Online</option>
                    <option value="busy">Busy</option>
                    <option value="take_break">Take Break</option>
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
                                    <option value="Re-Verify">Re-Verify</option>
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
                            <div class="card-tools d-flex align-items-center gap-2">
                                <span class="badge badge-light border mono px-2 py-1" id="wsLockBadge">-</span>
                                <span id="procStatusBadge"></span>
                                <div class="btn-group d-none" id="wsApprovedMenuWrap">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="Approved Lead Options">
                                        <i class="fas fa-ellipsis-v"></i>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <a class="dropdown-item text-danger btn-raise-dispute" href="#" id="wsRaiseDisputeMenuItem">
                                            <i class="fas fa-exclamation-triangle mr-2"></i>Raise Dispute
                                        </a>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-sm btn-gradient-emerald" id="wsStartSessionBtn"><i class="fas fa-play-circle"></i><span>Start Application</span></button>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <!-- LEFT SIDEBAR: CUSTOMER DETAILS & DOCUMENTS -->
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
                        </div>

                        <!-- RIGHT SIDE: LATEST AGENT ACTIVITY, INTERNAL REMARKS & OTP HISTORY (No Embedded Chat) -->
                        <div class="col-lg-7 col-xl-8">
                            <div class="card card-outline card-danger d-none" id="wsDisputeStatusCard">
                                <div class="card-body py-2 small">
                                    <div class="font-weight-bold text-danger"><i class="fas fa-exclamation-triangle mr-1"></i>Dispute Raised to Admin</div>
                                    <div id="wsDisputeStatusText" class="mt-1">-</div>
                                </div>
                            </div>

                            <div class="card card-outline card-primary">
                                <div class="card-header py-2">
                                    <h3 class="card-title"><i class="fas fa-bolt text-primary mr-1"></i>Latest Agent Activity &amp; Timeline</h3>
                                    <div class="card-tools"><span class="pf-live-pill"><span class="pf-live-dot"></span><span>Live Sync</span></span></div>
                                </div>
                                <div class="card-body py-2">
                                    <div class="pf-inset-card p-2 small mb-2" id="wsLatestActivityBox">
                                        <span class="text-muted">No activity recorded yet.</span>
                                    </div>
                                    <ul class="list-group list-group-flush small" id="procHistoryList" style="max-height:220px;overflow-y:auto;"></ul>
                                </div>
                            </div>

                            <div class="card">
                                <div class="card-header">
                                    <h3 class="card-title">Internal Remarks</h3>
                                </div>
                                <div class="card-body">
                                    <form id="wsInternalNoteForm" class="input-group input-group-sm mb-2">
                                        <input class="form-control" id="wsInternalNoteInput" placeholder="Private internal remark..." required>
                                        <div class="input-group-append">
                                            <button class="btn btn-outline-secondary" type="submit">Add</button>
                                        </div>
                                    </form>
                                    <ul class="list-group list-group-flush small" id="wsInternalNotesList" style="max-height:150px;overflow-y:auto;"></ul>
                                </div>
                            </div>

                            <div id="wsMultiOtpCard" class="card">
                                <div class="card-header">
                                    <h3 class="card-title"><i class="fas fa-shield-alt text-primary"></i>OTP Request History</h3>
                                    <div class="card-tools">
                                        <span class="badge badge-light border" id="wsOtpCountBadge">0</span>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div id="wsOtpRequestsList" class="vstack gap-2 small"></div>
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
                <button type="button" class="btn btn-sm btn-outline-primary" id="mgrInspectOpenWsBtn"><i class="fas fa-columns"></i><span>Open Details</span></button>
                <button type="button" class="btn btn-sm btn-outline-danger d-none" id="mgrInspectDisputeBtn"><i class="fas fa-exclamation-triangle"></i><span>Raise Dispute</span></button>
                <button type="button" class="btn btn-sm btn-gradient-emerald" id="mgrInspectStartBtn"><i class="fas fa-play-circle"></i><span>Start Application</span></button>
            </div>
        </div>
    </div>
</div>

<!-- Daily Check-In Required Modal -->
<div class="modal fade" id="mgrCheckInModal" tabindex="-1" role="dialog" data-backdrop="static">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <div class="d-flex align-items-center" style="gap:0.6rem;">
                    <span class="pf-toast-icon" style="width:34px;height:34px;background:#059669;"><i class="fas fa-calendar-check"></i></span>
                    <div>
                        <h6 class="modal-title font-weight-bold mb-0">Daily Morning Check-In</h6>
                        <small class="text-muted" id="mgrCheckInDateLbl">-</small>
                    </div>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <p class="small text-secondary mb-2">Mark yourself <strong>Checked In</strong> for today to count attendance, go <strong>Online</strong>, receive incoming lead pop-ups, and let queued agents connect with you.</p>
                <div class="pf-inset-card p-2 small text-muted mb-0">
                    <i class="fas fa-info-circle text-primary mr-1"></i>Please remember to click <strong>Check Out</strong> or <strong>Sign Out</strong> at the end of your shift so leads are not routed to you while away.
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal" id="btnStayOfflineCheckIn">Stay Offline</button>
                <button type="button" class="btn btn-sm btn-gradient-emerald font-weight-bold" id="btnConfirmCheckIn">
                    <i class="fas fa-check-circle mr-1"></i><span>Mark as Checked In &amp; Go Online</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Incoming Lead Assignment Pop-up -->
<div class="modal fade" id="mgrIncomingLeadModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content border-success">
            <div class="modal-header py-2 text-white" style="background:linear-gradient(135deg,#059669,#4f46e5);">
                <div class="d-flex align-items-center" style="gap:0.6rem;">
                    <i class="fas fa-bell fa-lg"></i>
                    <div>
                        <h6 class="modal-title font-weight-bold mb-0" id="incLeadModalTitle">New Incoming Lead Assigned!</h6>
                        <small class="text-white-50">Connected to you while Online &amp; Free</small>
                    </div>
                </div>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <span class="badge badge-primary mono px-2 py-1" id="incLeadUid">APP</span>
                        <span class="badge badge-warning ml-1 d-none" id="incLeadReverifyBadge"><i class="fas fa-redo mr-1"></i>RE-VERIFY</span>
                    </div>
                    <span class="badge badge-success font-weight-bold" id="incLeadComm">INR 0.00</span>
                </div>
                <h5 class="font-weight-bold mb-1" id="incLeadCamp">-</h5>
                <div class="pf-inset-card p-2 small mb-2">
                    <div class="font-weight-bold" id="incLeadCustomer">-</div>
                    <div class="text-muted mono" id="incLeadMobile">-</div>
                </div>
                <div class="alert alert-warning py-1 px-2 small mb-2 d-none" id="incLeadReverifyNote"></div>
                <div class="small text-muted" id="incLeadAgent">Field Agent: -</div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Dismiss</button>
                <button type="button" class="btn btn-sm btn-outline-primary" id="btnIncomingInspect">Inspect</button>
                <button type="button" class="btn btn-sm btn-gradient-emerald font-weight-bold" id="btnIncomingStartApp">
                    <i class="fas fa-play-circle mr-1"></i><span>Start Application</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Blinking Claim Next Waiting Radar Screen -->
<div class="modal fade" id="mgrClaimWaitModal" tabindex="-1" role="dialog" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content text-center">
            <div class="modal-body py-5 px-4">
                <div class="mb-4">
                    <span class="pf-radar-beacon">
                        <i class="fas fa-satellite-dish"></i>
                    </span>
                </div>
                <div class="badge badge-success pf-blink-label px-3 py-1 mb-2" style="font-size:0.78rem;letter-spacing:0.06em;">
                    LIVE RADAR &bull; ONLINE &amp; FREE
                </div>
                <h4 class="font-weight-bold mb-1 pf-blink-label">Lead Is Coming...</h4>
                <p class="small text-muted mb-3">Scanning queue every 2.5 seconds. Stay on this screen — the next incoming lead will claim &amp; pop up automatically.</p>
                <div class="d-inline-flex align-items-center gap-2 pf-inset-card px-3 py-2 mb-4">
                    <i class="fas fa-stopwatch text-primary"></i>
                    <span class="mono font-weight-bold" id="mgrWaitElapsedTxt">00:00</span>
                </div>
                <div>
                    <button type="button" class="btn btn-sm btn-outline-danger px-4" id="btnStopClaimWait">
                        <i class="fas fa-stop-circle mr-1"></i><span>Stop Waiting</span>
                    </button>
                </div>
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
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-app-compat.js"></script>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-messaging-compat.js"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/js/saas-core.js') ?>"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/web-push.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/js/web-push.js') ?>"></script>
<script src="<?= Security::e($scriptDir) ?>/assets/manager.js?v=<?= (int) @filemtime(__DIR__ . '/assets/manager.js') ?>"></script>
</body>
</html>
