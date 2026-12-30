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
    <link rel="icon" type="image/png" href="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/css/saas.css') ?>">
</head>
<body class="hold-transition sidebar-mini layout-fixed saas-bg">

<div id="toastContainer"></div>

<!-- Auth Gate -->
<div id="authGate" class="container py-5 d-none pf-auth-shell">
    <div class="card card-outline card-primary overflow-hidden mt-4">
        <div class="row no-gutters">
            <div class="col-md-5 pf-auth-aside p-4 p-md-5 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-inline-flex align-items-center px-3 py-1 rounded-pill small mb-4" style="background:rgba(255,255,255,0.14);">
                        <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="18" height="18" class="mr-2 rounded"><span>Control Plane</span>
                    </div>
                    <h2 class="h4 font-weight-bold text-white mb-2">PulseFlow Admin</h2>
                    <p class="small mb-0" style="color:rgba(255,255,255,0.78);">Orchestrate campaigns, manager permissions, live lead queues, and wallet payouts from one unified console.</p>
                </div>
                <div class="small mt-4 pt-3" style="border-top:1px solid rgba(255,255,255,0.16);color:rgba(255,255,255,0.72);">
                    Role-based access &bull; Audit logged
                </div>
            </div>
            <div class="col-md-7 p-4 p-md-5 bg-white">
                <div class="mb-4">
                    <span class="badge badge-status pf-pill-indigo mb-2">Super Admin</span>
                    <h1 class="h5 font-weight-bold mb-1">Sign in to your workspace</h1>
                </div>
                <form id="adminLoginForm">
                    <div class="form-group mb-3">
                        <label class="small font-weight-bold text-secondary" for="loginIdentifier">Email or Mobile</label>
                        <input type="text" class="form-control" id="loginIdentifier" autocomplete="username" placeholder="admin@pulseflow.in" required>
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

<!-- AdminLTE 3 Main Portal Shell -->
<div id="portalShell" class="wrapper d-none">
    <nav class="main-header navbar navbar-expand navbar-white navbar-light">
        <ul class="navbar-nav align-items-center">
            <li class="nav-item">
                <a class="nav-link" data-widget="pushmenu" href="#" role="button" aria-label="Toggle navigation"><i class="fas fa-bars"></i></a>
            </li>
            <li class="nav-item d-none d-sm-inline-block">
                <span class="nav-link text-muted small font-weight-bold px-2">Super Admin Control Plane</span>
            </li>
        </ul>
        <ul class="navbar-nav ml-auto align-items-center gap-2">
            <li class="nav-item">
                <button class="btn btn-sm btn-warning font-weight-bold" id="admEnablePushBtn" title="Enable real-time browser notifications">
                    <i class="fas fa-bell mr-1"></i><span>Enable Alerts</span>
                </button>
            </li>
            <li class="nav-item">
                <span class="pf-live-pill"><span class="pf-live-dot"></span><span>Live Sync</span></span>
            </li>
            <li class="nav-item">
                <button class="btn btn-sm btn-outline-secondary" id="refreshAllBtn" title="Refresh active view"><i class="fas fa-sync-alt"></i></button>
            </li>
        </ul>
    </nav>

    <aside class="main-sidebar sidebar-light-indigo elevation-1" id="adminSidebar">
        <a href="#overview" class="brand-link">
            <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="30" height="30" class="rounded">
            <span class="brand-text">PulseFlow</span>
            <span class="badge badge-status pf-pill-indigo ml-auto">Admin</span>
        </a>

        <div class="sidebar d-flex flex-column" style="height:calc(100vh - 57px);">
            <nav class="mt-2 flex-fill" style="min-height:0;overflow-y:auto;overflow-x:hidden;">
                <ul class="nav nav-pills nav-sidebar flex-column nav-child-indent" id="adminNav" data-widget="treeview" role="menu">
                    <li class="nav-header">Operations</li>
                    <li class="nav-item">
                        <a href="#overview" class="nav-link active" data-tab="overview">
                            <i class="nav-icon fas fa-th-large"></i>
                            <p>Dashboard</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#campaigns" class="nav-link" data-tab="campaigns">
                            <i class="nav-icon fas fa-bullhorn"></i>
                            <p>Campaigns<span class="right badge badge-warning d-none" id="admNavCampBadge">0</span></p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#campaign-access" class="nav-link" data-tab="campaign-access">
                            <i class="nav-icon fas fa-user-shield"></i>
                            <p>Assign Campaigns</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#applications" class="nav-link" data-tab="applications">
                            <i class="nav-icon fas fa-file-alt"></i>
                            <p>Applications<span class="right badge badge-primary d-none" id="admNavAppsBadge">0</span></p>
                        </a>
                    </li>
                    <li class="nav-item d-none" id="admAppWsNavItem">
                        <a href="#application-workspace" class="nav-link" data-tab="application-workspace">
                            <i class="nav-icon fas fa-columns"></i>
                            <p>Lead Review</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#queue" class="nav-link" data-tab="queue">
                            <i class="nav-icon fas fa-stream"></i>
                            <p>Live Queue<span class="right badge badge-info d-none" id="admNavQueueBadge">0</span></p>
                        </a>
                    </li>

                    <li class="nav-header">People</li>
                    <li class="nav-item">
                        <a href="#agents" class="nav-link" data-tab="agents">
                            <i class="nav-icon fas fa-users"></i>
                            <p>Agents</p>
                        </a>
                    </li>
                    <li class="nav-item d-none" id="admAgentWsNavItem">
                        <a href="#agent-detail" class="nav-link" data-tab="agent-detail">
                            <i class="nav-icon fas fa-id-card"></i>
                            <p>Agent Profile</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#managers" class="nav-link" data-tab="managers">
                            <i class="nav-icon fas fa-user-tie"></i>
                            <p>Managers</p>
                        </a>
                    </li>

                    <li class="nav-header">Finance &amp; System</li>
                    <li class="nav-item">
                        <a href="#wallet" class="nav-link" data-tab="wallet">
                            <i class="nav-icon fas fa-wallet"></i>
                            <p>Wallets &amp; Payouts<span class="right badge badge-danger d-none" id="admNavWalletBadge">0</span></p>
                        </a>
                    </li>
                    <li class="nav-item has-treeview menu-open" id="admReportsNavGroup">
                        <a href="#" class="nav-link" id="admReportsParentLink">
                            <i class="nav-icon fas fa-chart-bar"></i>
                            <p>Reports<i class="right fas fa-angle-left"></i></p>
                        </a>
                        <ul class="nav nav-treeview">
                            <li class="nav-item">
                                <a href="#reports-agents" class="nav-link" data-tab="reports" data-report-type="agents">
                                    <i class="far fa-circle nav-icon"></i>
                                    <p>Field Agent Report</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="#reports-managers" class="nav-link" data-tab="reports" data-report-type="managers">
                                    <i class="far fa-circle nav-icon"></i>
                                    <p>Manager's Report</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="#reports-overall" class="nav-link" data-tab="reports" data-report-type="overall">
                                    <i class="far fa-circle nav-icon"></i>
                                    <p>Overall Website Report</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="#reports-campaigns" class="nav-link" data-tab="reports" data-report-type="campaigns">
                                    <i class="far fa-circle nav-icon"></i>
                                    <p>Campaign-wise Report</p>
                                </a>
                            </li>
                        </ul>
                    </li>
                    <li class="nav-item">
                        <a href="#notifications" class="nav-link" data-tab="notifications">
                            <i class="nav-icon fas fa-bell"></i>
                            <p>Notifications<span class="right badge badge-danger d-none" id="admNavNotifBadge">0</span></p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#settings" class="nav-link" data-tab="settings">
                            <i class="nav-icon fas fa-cog"></i>
                            <p>Settings &amp; RBAC</p>
                        </a>
                    </li>
                </ul>
            </nav>

            <div class="pf-sidebar-footer">
                <div class="d-flex align-items-center mb-2">
                    <img src="<?= Security::e($basePath) ?>/assets/img/avatar-admin.png" alt="Super Admin" width="34" height="34" class="rounded-circle border mr-2" style="object-fit:cover;background:#eef2ff;">
                    <div class="min-width-0 flex-fill">
                        <div class="small font-weight-bold text-truncate" id="adminUserName">-</div>
                        <div class="text-muted" style="font-size:0.7rem;">Super Admin</div>
                    </div>
                </div>
                <button id="adminLogoutBtn" class="btn btn-sm btn-outline-secondary btn-block"><i class="fas fa-sign-out-alt"></i><span>Sign Out</span></button>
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
                <!-- TAB: OVERVIEW -->
                <section class="admin-tab" id="tab-overview">
                    <div class="row mb-2" id="adminKpiRow"></div>
                    <div class="row">
                        <div class="col-lg-7 mb-3">
                            <div class="card card-outline card-primary h-100 mb-0">
                                <div class="card-header">
                                    <h2 class="card-title"><i class="fas fa-chart-area text-primary"></i>Campaign Performance</h2>
                                </div>
                                <div class="card-body">
                                    <canvas id="campaignChart" height="170"></canvas>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-5 mb-3">
                            <div class="card card-outline card-warning h-100 mb-0">
                                <div class="card-header">
                                    <h2 class="card-title"><i class="fas fa-clock text-warning"></i>Pending Approvals</h2>
                                    <div class="card-tools">
                                        <button class="btn btn-sm btn-outline-primary" data-jump="applications">View All</button>
                                    </div>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-sm mb-0 small">
                                            <thead><tr><th>App ID</th><th>Campaign</th><th>Status</th><th class="text-right">Action</th></tr></thead>
                                            <tbody id="overviewPendingBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: CAMPAIGNS -->
                <section class="admin-tab d-none" id="tab-campaigns">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h2 class="card-title">All Campaigns</h2>
                            <div class="card-tools">
                                <input type="search" class="form-control form-control-sm" id="campSearchInput" placeholder="Search campaigns..." style="width:190px;">
                                <select class="custom-select custom-select-sm" id="campSortSelect" style="width:auto;">
                                    <option value="priority">Sort: Priority</option>
                                    <option value="apps">Sort: Total Apps</option>
                                    <option value="commission">Sort: Commission</option>
                                </select>
                                <button class="btn btn-sm btn-gradient-primary" id="newCampaignBtn"><i class="fas fa-plus"></i><span>New Campaign</span></button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>Campaign</th><th>Visibility</th><th>Category</th><th>Commission</th><th>Dup Rule</th><th>Managers</th><th>Apps</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
                                    <tbody id="campaignsTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="card card-outline card-info">
                        <div class="card-header">
                            <h2 class="card-title">Campaign Agent Access Requests &amp; Approvals</h2>
                            <div class="card-tools">
                                <select class="custom-select custom-select-sm" id="accessStatusFilter" style="width:auto;">
                                    <option value="">All Requests</option>
                                    <option value="pending" selected>Pending Only</option>
                                    <option value="approved">Approved</option>
                                    <option value="rejected">Rejected</option>
                                </select>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>Campaign</th><th>Agent</th><th>Note</th><th>Status</th><th>Updated</th><th class="text-right">Decision</th></tr></thead>
                                    <tbody id="accessRequestsTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: ASSIGN CAMPAIGNS (AGENT & MANAGER ACCESS WORKSPACE) -->
                <section class="admin-tab d-none" id="tab-campaign-access">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div class="btn-group" role="group">
                            <button type="button" class="btn btn-sm btn-primary font-weight-bold" id="caTabAgentsBtn">
                                <i class="fas fa-users mr-1"></i>Field Agent Access
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" id="caTabManagersBtn">
                                <i class="fas fa-user-tie mr-1"></i>Backend Manager Access
                            </button>
                        </div>
                        <span class="small text-muted">Unapproved agents won't see Private campaigns; unassigned managers receive zero leads, queues, or alerts.</span>
                    </div>

                    <!-- Pane 1: Field Agents -->
                    <div id="caPaneAgents">
                        <div class="row">
                            <!-- Card A: By Campaign -> Assign Field Agents -->
                            <div class="col-lg-6 mb-3">
                                <div class="card card-outline card-success h-100 mb-0">
                                    <div class="card-header d-flex align-items-center justify-content-between">
                                        <h2 class="card-title mb-0"><i class="fas fa-bullhorn text-success mr-1"></i>Assign Agents to Campaign</h2>
                                        <span id="caAgentCampVisBadge"></span>
                                    </div>
                                    <div class="card-body">
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Select Campaign</label>
                                            <select class="form-control form-control-sm pf-select2" id="caAgentCampSelect"></select>
                                        </div>
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Search &amp; Pick Approved Field Agents</label>
                                            <select class="form-control form-control-sm pf-select2-multi" id="caCampAgentsSelect" multiple></select>
                                        </div>
                                        <div class="row mt-2">
                                            <div class="col-md-6 mb-2 mb-md-0">
                                                <div class="border border-success rounded p-2 bg-white h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-success"><i class="fas fa-check-circle mr-1"></i>Selected / Permitted</span>
                                                        <span class="badge badge-success" id="caCampAgentsSelectedCount">0</span>
                                                    </div>
                                                    <div id="caCampAgentsSelectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="border rounded p-2 bg-light h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-secondary">Not Selected</span>
                                                        <span class="badge badge-secondary" id="caCampAgentsUnselectedCount">0</span>
                                                    </div>
                                                    <div id="caCampAgentsUnselectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-footer d-flex justify-content-end">
                                        <button type="button" class="btn btn-sm btn-gradient-emerald font-weight-bold" id="caSaveCampAgentsBtn">
                                            <i class="fas fa-save mr-1"></i>Save Campaign Agents
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Card B: By Particular Agent -> Assign Campaigns -->
                            <div class="col-lg-6 mb-3">
                                <div class="card card-outline card-primary h-100 mb-0">
                                    <div class="card-header">
                                        <h2 class="card-title mb-0"><i class="fas fa-user-check text-primary mr-1"></i>Assign Campaigns to Field Agent</h2>
                                    </div>
                                    <div class="card-body">
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Select Particular Field Agent</label>
                                            <select class="form-control form-control-sm pf-select2" id="caSingleAgentSelect"></select>
                                        </div>
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Search &amp; Pick Permitted Campaigns</label>
                                            <select class="form-control form-control-sm pf-select2-multi" id="caAgentCampaignsSelect" multiple></select>
                                        </div>
                                        <div class="row mt-2">
                                            <div class="col-md-6 mb-2 mb-md-0">
                                                <div class="border border-primary rounded p-2 bg-white h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-primary"><i class="fas fa-check-circle mr-1"></i>Assigned Campaigns</span>
                                                        <span class="badge badge-primary" id="caAgentCampsSelectedCount">0</span>
                                                    </div>
                                                    <div id="caAgentCampsSelectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="border rounded p-2 bg-light h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-secondary">Not Assigned</span>
                                                        <span class="badge badge-secondary" id="caAgentCampsUnselectedCount">0</span>
                                                    </div>
                                                    <div id="caAgentCampsUnselectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-footer d-flex justify-content-end">
                                        <button type="button" class="btn btn-sm btn-gradient-primary font-weight-bold" id="caSaveSingleAgentBtn">
                                            <i class="fas fa-save mr-1"></i>Save Agent Campaigns
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Pane 2: Backend Managers -->
                    <div id="caPaneManagers" class="d-none">
                        <div class="row">
                            <!-- Card A: By Campaign -> Assign Managers -->
                            <div class="col-lg-6 mb-3">
                                <div class="card card-outline card-info h-100 mb-0">
                                    <div class="card-header">
                                        <h2 class="card-title mb-0"><i class="fas fa-bullhorn text-info mr-1"></i>Assign Managers to Campaign</h2>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-md-7 form-group mb-2">
                                                <label class="small font-weight-bold">Select Campaign</label>
                                                <select class="form-control form-control-sm pf-select2" id="caMgrCampSelect"></select>
                                            </div>
                                            <div class="col-md-5 form-group mb-2">
                                                <label class="small font-weight-bold">New Manager Preset</label>
                                                <select class="custom-select custom-select-sm" id="caCampMgrsPreset">
                                                    <option value="processing">Processing Only</option>
                                                    <option value="approval">Approval + Credit</option>
                                                    <option value="review">Review Only</option>
                                                    <option value="all">All Permissions</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Search &amp; Pick Assigned Managers (others get 0 leads/queues)</label>
                                            <select class="form-control form-control-sm pf-select2-multi" id="caCampManagersSelect" multiple></select>
                                        </div>
                                        <div class="row mt-2">
                                            <div class="col-md-6 mb-2 mb-md-0">
                                                <div class="border border-info rounded p-2 bg-white h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-info"><i class="fas fa-check-circle mr-1"></i>Assigned Managers</span>
                                                        <span class="badge badge-info" id="caCampMgrsSelectedCount">0</span>
                                                    </div>
                                                    <div id="caCampMgrsSelectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="border rounded p-2 bg-light h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-secondary">Not Assigned (Blocked)</span>
                                                        <span class="badge badge-secondary" id="caCampMgrsUnselectedCount">0</span>
                                                    </div>
                                                    <div id="caCampMgrsUnselectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-footer d-flex justify-content-end">
                                        <button type="button" class="btn btn-sm btn-gradient-primary font-weight-bold" id="caSaveCampMgrsBtn">
                                            <i class="fas fa-save mr-1"></i>Save Campaign Managers
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Card B: By Particular Manager -> Assign Campaigns -->
                            <div class="col-lg-6 mb-3">
                                <div class="card card-outline card-warning h-100 mb-0">
                                    <div class="card-header">
                                        <h2 class="card-title mb-0"><i class="fas fa-user-tie text-warning mr-1"></i>Assign Campaigns to Manager</h2>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-md-7 form-group mb-2">
                                                <label class="small font-weight-bold">Select Particular Manager</label>
                                                <select class="form-control form-control-sm pf-select2" id="caSingleMgrSelect"></select>
                                            </div>
                                            <div class="col-md-5 form-group mb-2">
                                                <label class="small font-weight-bold">Permission Preset</label>
                                                <select class="custom-select custom-select-sm" id="caSingleMgrPreset">
                                                    <option value="processing">Processing Only</option>
                                                    <option value="approval">Approval + Credit</option>
                                                    <option value="review">Review Only</option>
                                                    <option value="all">All Permissions</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Search &amp; Pick Permitted Campaigns</label>
                                            <select class="form-control form-control-sm pf-select2-multi" id="caMgrCampaignsSelect" multiple></select>
                                        </div>
                                        <div class="row mt-2">
                                            <div class="col-md-6 mb-2 mb-md-0">
                                                <div class="border border-primary rounded p-2 bg-white h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-primary"><i class="fas fa-check-circle mr-1"></i>Assigned Campaigns</span>
                                                        <span class="badge badge-primary" id="caMgrCampsSelectedCount">0</span>
                                                    </div>
                                                    <div id="caMgrCampsSelectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="border rounded p-2 bg-light h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-secondary">Not Assigned (Blocked)</span>
                                                        <span class="badge badge-secondary" id="caMgrCampsUnselectedCount">0</span>
                                                    </div>
                                                    <div id="caMgrCampsUnselectedBox" class="vstack gap-1" style="max-height:210px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-footer d-flex justify-content-end">
                                        <button type="button" class="btn btn-sm btn-gradient-primary font-weight-bold" id="caSaveSingleMgrBtn">
                                            <i class="fas fa-save mr-1"></i>Save Manager Campaigns
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: APPLICATIONS -->
                <section class="admin-tab d-none" id="tab-applications">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h2 class="card-title">All Applications</h2>
                            <div class="card-tools">
                                <input type="search" class="form-control form-control-sm" id="appSearchInput" placeholder="Search ID, customer, mobile..." style="width:220px;">
                                <select class="custom-select custom-select-sm" id="appStatusFilter" style="width:190px;">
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
                                    <option value="Re-Verify">Re-Verify</option>
                                    <option value="__disputed__">Disputed Leads</option>
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-secondary ml-1" id="exportAppsCsvBtn"><i class="fas fa-download mr-1"></i>CSV</button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Manager</th><th>Commission</th><th>Status</th><th class="text-right">Action</th></tr></thead>
                                    <tbody id="applicationsTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                        <div class="card-footer py-2 d-flex justify-content-between align-items-center bg-white">
                            <span class="small text-muted" id="appsPageInfo">Page 1</span>
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-secondary" id="appsPrevBtn">Prev</button>
                                <button type="button" class="btn btn-outline-secondary" id="appsNextBtn">Next</button>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: QUEUE -->
                <section class="admin-tab d-none" id="tab-queue">
                    <div class="row mb-2" id="adminQueueAnalyticsRow"></div>
                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Live Manager Capacity &amp; Availability</h2>
                            <div class="card-tools"><span class="small text-muted">Least-loaded balanced routing</span></div>
                        </div>
                        <div class="card-body">
                            <div class="row" id="adminQueueManagersStrip"></div>
                        </div>
                    </div>
                    <div class="card card-outline card-info">
                        <div class="card-header">
                            <h2 class="card-title">Real-Time Processing Queue</h2>
                            <div class="card-tools">
                                <select class="custom-select custom-select-sm" id="adminQueueCampaignFilter" style="min-width:170px;">
                                    <option value="">All Campaigns</option>
                                </select>
                                <button type="button" class="btn btn-sm btn-gradient-primary" id="btnQueueAutoAssign"><i class="fas fa-magic"></i><span>Auto Assign</span></button>
                                <button type="button" class="btn btn-sm btn-outline-warning" id="btnQueueReleaseExpired"><i class="fas fa-unlock"></i><span>Release Locks</span></button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnQueueRefresh" title="Refresh"><i class="fas fa-sync-alt"></i></button>
                                <span class="badge badge-info px-2 py-1" id="queueCountBadge">0 active</span>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>Pos</th><th>Priority</th><th>App ID</th><th>Campaign</th><th>Customer</th><th>Agent</th><th>Assigned Manager</th><th>Lock TTL</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
                                    <tbody id="queueTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: AGENTS -->
                <section class="admin-tab d-none" id="tab-agents">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h2 class="card-title">Field Agents</h2>
                            <div class="card-tools">
                                <input type="search" class="form-control form-control-sm" id="agentSearchInput" placeholder="Search ID, name, mobile..." style="width:200px;">
                                <button class="btn btn-sm btn-gradient-primary btn-new-user" data-role="field_agent"><i class="fas fa-plus"></i><span>Add Agent</span></button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>Agent ID</th><th>Name</th><th>Mobile</th><th>Email</th><th>Submitted</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
                                    <tbody id="agentsTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: MANAGERS -->
                <section class="admin-tab d-none" id="tab-managers">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h2 class="card-title">Backend Managers</h2>
                            <div class="card-tools">
                                <button class="btn btn-sm btn-gradient-primary btn-new-user" data-role="backend_manager"><i class="fas fa-plus"></i><span>Add Manager</span></button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>Name</th><th>Mobile</th><th>Email</th><th>Active / Max</th><th>Targets (Day / Mo)</th><th>Processed</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
                                    <tbody id="managersTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: WALLET & WITHDRAWALS -->
                <section class="admin-tab d-none" id="tab-wallet">
                    <div class="card card-outline card-warning">
                        <div class="card-header">
                            <h2 class="card-title">Withdrawal Requests</h2>
                            <div class="card-tools">
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="exportWithdrawalsCsvBtn"><i class="fas fa-download mr-1"></i>CSV</button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover small mb-0">
                                    <thead><tr><th>Request ID</th><th>Agent</th><th>Method</th><th>Amount</th><th>Status</th><th>Reference</th><th class="text-right">Actions</th></tr></thead>
                                    <tbody id="withdrawalsTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-lg-6 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h2 class="card-title">Agent Wallets</h2></div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-sm small mb-0">
                                            <thead><tr><th>Agent</th><th>Credits</th><th>Debits</th><th>Pending</th><th>Available</th></tr></thead>
                                            <tbody id="walletsTableBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h2 class="card-title">Transaction Ledger</h2></div>
                                <div class="card-body p-0">
                                    <div class="table-responsive" style="max-height:360px;">
                                        <table class="table table-sm small mb-0">
                                            <thead><tr><th>Ref</th><th>Agent</th><th>Type</th><th>Amount</th><th>Date</th></tr></thead>
                                            <tbody id="transactionsTableBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: REPORTS -->
                <section class="admin-tab d-none" id="tab-reports">
                    <!-- Active Report Bar -->
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                        <div class="d-flex align-items-center flex-wrap gap-2">
                            <span class="badge badge-light border text-muted px-2 py-1" id="repActiveFiltersBadge">Filters: All Time &bull; All Campaigns</span>
                        </div>
                        <div class="d-flex align-items-center flex-wrap gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="btnOpenReportFilters"><i class="fas fa-filter"></i><span>Analytics Filters</span></button>
                            <button type="button" class="btn btn-sm btn-gradient-primary" id="btnRefreshReport"><i class="fas fa-sync-alt"></i><span>Refresh</span></button>
                        </div>
                    </div>

                    <!-- 1. MAIN REPORT -->
                    <div class="card card-outline card-primary" id="repMainCard">
                        <div class="card-header">
                            <h2 class="card-title"><span class="badge badge-primary mr-2">Main Report</span><span id="repMainCardTitle">Field Agent Report</span></h2>
                            <div class="card-tools d-flex align-items-center gap-1">
                                <button type="button" class="btn btn-sm btn-outline-info" id="btnOpenReportColumns"><i class="fas fa-columns"></i><span>Extra Parameters</span></button>
                                <div class="btn-group">
                                    <button type="button" class="btn btn-sm btn-outline-success dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                        <i class="fas fa-download"></i><span>Download</span>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <a class="dropdown-item" href="#" id="btnExportReportCsv"><i class="fas fa-file-csv text-primary mr-2"></i>Download CSV (.csv)</a>
                                        <a class="dropdown-item" href="#" id="btnExportReportXlsx"><i class="fas fa-file-excel text-success mr-2"></i>Download Excel (.xlsx)</a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item" href="#" id="btnExportWorkbookXlsx"><i class="fas fa-layer-group text-indigo mr-2"></i>Full Excel Workbook (Main + All Sub-Reports)</a>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-tool" data-card-widget="collapse" title="Collapse Main Report"><i class="fas fa-minus"></i></button>
                            </div>
                        </div>
                        <div class="card-body pb-2">
                            <div class="row align-items-center mb-3">
                                <div class="col-md-6 mb-2 mb-md-0">
                                    <input type="search" class="form-control form-control-sm" id="repSearchInput" placeholder="Search Agent Code, ID, name, mobile, campaign, date...">
                                </div>
                                <div class="col-md-3 mb-2 mb-md-0">
                                    <select class="custom-select custom-select-sm" id="repQuickStatusFilter">
                                        <option value="">All Statuses</option>
                                    </select>
                                </div>
                                <div class="col-md-3 text-md-right">
                                    <span class="small text-muted" id="repMainRowCount">0 records</span>
                                </div>
                            </div>

                            <div class="row mb-2" id="repSummaryRow"></div>
                            <div class="table-responsive border-top pt-1">
                                <table class="table table-hover table-sm small mb-0" id="reportsMainTable">
                                    <thead id="repTableHead"></thead>
                                    <tbody id="repTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- 2. SUB-REPORTS (Directly Under Main Report) -->
                    <div class="card card-outline card-info" id="repSubCard">
                        <div class="card-header">
                            <h2 class="card-title"><span class="badge badge-info mr-2">Sub-Reports</span><span id="repSubCardTitle">Detailed Breakdown</span></h2>
                            <div class="card-tools d-flex align-items-center gap-1">
                                <button type="button" class="btn btn-sm btn-outline-info" id="btnOpenSubReportColumns"><i class="fas fa-columns"></i><span>Extra Parameters</span></button>
                                <div class="btn-group">
                                    <button type="button" class="btn btn-sm btn-outline-success dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                        <i class="fas fa-download"></i><span>Download</span>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <a class="dropdown-item" href="#" id="btnExportSubCsv"><i class="fas fa-file-csv text-primary mr-2"></i>Download Sub-Report CSV (.csv)</a>
                                        <a class="dropdown-item" href="#" id="btnExportSubXlsx"><i class="fas fa-file-excel text-success mr-2"></i>Download Sub-Report Excel (.xlsx)</a>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-tool" data-card-widget="collapse" title="Collapse Sub-Reports"><i class="fas fa-minus"></i></button>
                            </div>
                        </div>
                        <div class="card-body pb-2">
                            <ul class="nav nav-pills mb-3 gap-2" id="repSubReportTabs" role="tablist"></ul>

                            <div class="row align-items-center mb-2">
                                <div class="col-md-6 mb-2 mb-md-0">
                                    <input type="search" class="form-control form-control-sm" id="repSubSearchInput" placeholder="Search inside this sub-report...">
                                </div>
                                <div class="col-md-6 text-md-right">
                                    <span class="small text-muted" id="repSubRowCount">0 records</span>
                                </div>
                            </div>

                            <div class="table-responsive border-top pt-1" style="max-height:420px;">
                                <table class="table table-hover table-sm small mb-0" id="reportsSubTable">
                                    <thead id="repSubTableHead"></thead>
                                    <tbody id="repSubTableBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="card collapsed-card">
                        <div class="card-header">
                            <h2 class="card-title">Platform Audit &amp; Activity Logs</h2>
                            <div class="card-tools">
                                <button class="btn btn-sm btn-outline-primary" id="refreshAuditLogsBtn"><i class="fas fa-sync-alt"></i><span>Reload Logs</span></button>
                                <button type="button" class="btn btn-tool" data-card-widget="collapse" title="Expand Audit Logs"><i class="fas fa-plus"></i></button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive" style="max-height:320px;">
                                <table class="table table-sm small mb-0">
                                    <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead>
                                    <tbody id="auditLogsBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: NOTIFICATIONS -->
                <section class="admin-tab d-none" id="tab-notifications">
                    <div class="row">
                        <div class="col-lg-6 mb-3">
                            <div class="card card-outline card-primary h-100 mb-0">
                                <div class="card-header d-flex align-items-center">
                                    <img src="<?= Security::e($basePath) ?>/assets/img/icon-fcm-send.png" alt="FCM Push" width="22" height="22" class="mr-2">
                                    <h2 class="card-title mb-0">Targeted &amp; Group FCM Notification</h2>
                                </div>
                                <div class="card-body">
                                    <form id="broadcastForm">
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Audience Mode</label>
                                            <select class="custom-select custom-select-sm" id="notifTargetMode">
                                                <option value="users">Specific User(s) — Single or Multiple</option>
                                                <option value="group">Saved Custom List</option>
                                                <option value="campaign_segment">Campaign Activity Segment</option>
                                                <option value="role">Role Group (All Agents / Managers)</option>
                                            </select>
                                        </div>

                                        <!-- Mode: Specific / Multiple Users -->
                                        <div id="notifPanelUsers" class="pf-inset-card p-2 mb-2">
                                            <div class="d-flex justify-content-between align-items-center mb-2 gap-2">
                                                <input type="search" class="form-control form-control-sm" id="notifUserSearch" placeholder="Search name, mobile, Agent ID...">
                                                <button type="button" class="btn btn-xs btn-outline-primary flex-shrink-0" id="notifSelectAllUsersBtn">Select All</button>
                                                <button type="button" class="btn btn-xs btn-outline-secondary flex-shrink-0" id="notifClearUsersBtn">Clear</button>
                                            </div>
                                            <div id="notifUsersChecklist" class="border rounded bg-white p-2" style="max-height:170px;overflow-y:auto;"></div>
                                        </div>

                                        <!-- Mode: Role Group -->
                                        <div id="notifPanelRole" class="form-group mb-2 d-none">
                                            <label class="small font-weight-bold">Target Role Group</label>
                                            <select class="custom-select custom-select-sm" id="broadcastRole">
                                                <option value="field_agent">All Active Field Agents</option>
                                                <option value="backend_manager">All Active Backend Managers</option>
                                                <option value="all">All Active Users (Agents + Managers)</option>
                                            </select>
                                        </div>

                                        <!-- Mode: Saved Custom List -->
                                        <div id="notifPanelGroup" class="form-group mb-2 d-none">
                                            <label class="small font-weight-bold">Select Custom List</label>
                                            <select class="custom-select custom-select-sm" id="notifGroupSelect">
                                                <option value="">-- Choose a custom recipient list --</option>
                                            </select>
                                        </div>

                                        <!-- Mode: Campaign Activity Segment -->
                                        <div id="notifPanelCampaign" class="pf-inset-card p-2 mb-2 d-none">
                                            <div class="form-group mb-2">
                                                <label class="small font-weight-bold">Campaign</label>
                                                <select class="custom-select custom-select-sm" id="notifCampSelect">
                                                    <option value="">-- Select campaign --</option>
                                                </select>
                                            </div>
                                            <div class="form-group mb-2">
                                                <label class="small font-weight-bold">Audience Filter</label>
                                                <select class="custom-select custom-select-sm" id="notifCampSegment">
                                                    <option value="has_access">Agents with Approved Campaign Access</option>
                                                    <option value="interested">Interested (Requested Access or Saved Draft)</option>
                                                    <option value="submitted_leads">Submitted Leads on This Campaign</option>
                                                    <option value="submitted_before">Submitted / Acted Before Selected Date</option>
                                                    <option value="no_submission_yet">Has Access / Interested, No Live Lead Yet</option>
                                                    <option value="approved_leads">Has Approved Leads on This Campaign</option>
                                                </select>
                                            </div>
                                            <div class="form-group mb-0 d-none" id="notifBeforeDateWrap">
                                                <label class="small font-weight-bold">Submitted / Clicked Before Date</label>
                                                <input type="datetime-local" class="form-control form-control-sm" id="notifBeforeDate">
                                            </div>
                                        </div>

                                        <!-- Audience Preview & Save List -->
                                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                                            <div class="d-flex gap-2">
                                                <button type="button" class="btn btn-xs btn-outline-info" id="btnPreviewNotifTargets"><i class="fas fa-users mr-1"></i>Preview Audience</button>
                                                <button type="button" class="btn btn-xs btn-outline-primary" id="btnSaveCustomListFromTargets"><i class="fas fa-bookmark mr-1"></i>Save as Custom List</button>
                                            </div>
                                            <span class="badge badge-light border" id="notifPreviewCountBadge">Not previewed</span>
                                        </div>
                                        <div id="notifPreviewResult" class="d-none pf-inset-card p-2 mb-2 small" style="max-height:110px;overflow-y:auto;"></div>

                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Notification Title *</label>
                                            <input class="form-control form-control-sm" id="broadcastTitle" placeholder="e.g. Urgent Update / Bonus Live" required>
                                        </div>
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Message *</label>
                                            <textarea class="form-control form-control-sm" id="broadcastBody" rows="3" placeholder="Write notification message for selected users..." required></textarea>
                                        </div>

                                        <!-- Notification Photos: Short Icon & Big Banner Image -->
                                        <div class="row mb-2">
                                            <div class="col-md-6 mb-2 mb-md-0">
                                                <div class="pf-inset-card p-2 h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                                        <label class="small font-weight-bold mb-0">Short Icon Photo</label>
                                                        <span class="badge badge-light border" id="notifIconStateBadge">Optional</span>
                                                    </div>
                                                    <input type="file" class="form-control-file small" id="notifIconFile" accept="image/png,image/jpeg,image/webp">
                                                    <div id="notifIconPreviewBox" class="d-none mt-2">
                                                        <div class="d-flex align-items-center justify-content-between gap-2">
                                                            <img id="notifIconThumb" src="" alt="Icon" width="38" height="38" class="rounded border" style="object-fit:cover;">
                                                            <button type="button" class="btn btn-xs btn-outline-danger" id="btnRemoveNotifIcon">Remove</button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="pf-inset-card p-2 h-100">
                                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                                        <label class="small font-weight-bold mb-0">Big Banner Image</label>
                                                        <span class="badge badge-light border" id="notifBannerStateBadge">Optional</span>
                                                    </div>
                                                    <input type="file" class="form-control-file small" id="notifBannerFile" accept="image/png,image/jpeg,image/webp">
                                                    <div id="notifBannerPreviewBox" class="d-none mt-2">
                                                        <div class="d-flex align-items-center justify-content-between gap-2">
                                                            <img id="notifBannerThumb" src="" alt="Banner" width="68" height="38" class="rounded border" style="object-fit:cover;">
                                                            <button type="button" class="btn btn-xs btn-outline-danger" id="btnRemoveNotifBanner">Remove</button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="row mb-2">
                                            <div class="col-6">
                                                <label class="small font-weight-bold">Alert Style</label>
                                                <select class="custom-select custom-select-sm" id="notifAlertStyle">
                                                    <option value="standard">Standard Push &amp; Inbox</option>
                                                    <option value="high_bell">Urgent Live Alert + Loud Bell</option>
                                                </select>
                                            </div>
                                            <div class="col-6">
                                                <label class="small font-weight-bold">Open Screen (Deep Link)</label>
                                                <select class="custom-select custom-select-sm" id="notifDeepLink">
                                                    <option value="pulseflow://notifications">Notification Center</option>
                                                    <option value="pulseflow://queue">Live Queue</option>
                                                    <option value="pulseflow://wallet">Wallet &amp; Payouts</option>
                                                    <option value="campaign">Selected Campaign Form</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="custom-control custom-switch mb-3">
                                            <input type="checkbox" class="custom-control-input" id="notifDispatchNow" checked>
                                            <label class="custom-control-label small font-weight-bold" for="notifDispatchNow">Send FCM push immediately now</label>
                                        </div>
                                        <div class="d-flex flex-wrap gap-2">
                                            <button type="button" class="btn btn-sm btn-outline-info" id="btnPreviewNotifMobile"><i class="fas fa-mobile-alt"></i><span>Preview Mobile Look</span></button>
                                            <button class="btn btn-gradient-primary btn-sm flex-fill" type="submit" id="sendNotifBtn"><i class="fas fa-paper-plane"></i><span>Send Notification</span></button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6 mb-3 vstack gap-3">
                            <div class="card card-outline card-success mb-0">
                                <div class="card-header d-flex align-items-center justify-content-between">
                                    <div class="d-flex align-items-center">
                                        <img src="<?= Security::e($basePath) ?>/assets/img/avatar-agent.png" alt="Groups" width="20" height="20" class="mr-2 rounded-circle">
                                        <h2 class="card-title mb-0">Custom Recipient Lists</h2>
                                    </div>
                                    <button type="button" class="btn btn-xs btn-outline-primary" id="btnNewCustomGroup"><i class="fas fa-plus mr-1"></i>New List from Selection</button>
                                </div>
                                <div class="card-body p-0">
                                    <ul class="list-group list-group-flush small" id="customGroupsList" style="max-height:210px;overflow-y:auto;"></ul>
                                </div>
                            </div>
                            <div class="card card-outline card-info flex-fill mb-0">
                                <div class="card-header">
                                    <h2 class="card-title d-flex align-items-center"><img src="<?= Security::e($basePath) ?>/assets/img/icon-fcm-push.png" alt="Notifications" width="20" height="20" class="mr-2">Sent &amp; Recent Notifications</h2>
                                    <div class="card-tools">
                                        <input type="search" class="form-control form-control-sm" id="notifSearchInput" placeholder="Search title, message, target..." style="width:190px;">
                                        <select class="custom-select custom-select-sm" id="notifHistoryScope" style="width:auto;">
                                            <option value="sent">Sent History</option>
                                            <option value="all">All (Sent + Inbox)</option>
                                            <option value="inbox">Inbox Alerts</option>
                                        </select>
                                        <button class="btn btn-sm btn-outline-primary" id="processOutboxBtn"><i class="fas fa-paper-plane"></i><span>Process FCM Outbox</span></button>
                                        <button class="btn btn-sm btn-outline-secondary" id="markNotifsReadBtn">Mark All Read</button>
                                    </div>
                                </div>
                                <div class="card-body p-0">
                                    <ul class="list-group list-group-flush small" id="notificationsList" style="max-height:420px;overflow-y:auto;"></ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: CAMPAIGN BUILDER (FULL PAGE) -->
                <section class="admin-tab d-none" id="tab-campaign-builder">
                    <form id="campaignForm">
                        <input type="hidden" id="campId" value="0">
                        <div class="card card-outline card-primary">
                            <div class="card-header">
                                <div class="d-flex align-items-center gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="backToCampaignsBtn"><i class="fas fa-arrow-left"></i><span>Back</span></button>
                                    <h2 class="card-title" id="campaignBuilderTitle">Create Campaign</h2>
                                </div>
                                <div class="card-tools">
                                    <button type="submit" class="btn btn-sm btn-gradient-primary px-3"><i class="fas fa-check-circle"></i><span>Save Campaign</span></button>
                                </div>
                            </div>
                        </div>

                        <!-- Card 1: Basics & Visibility -->
                        <div class="card">
                            <div class="card-header">
                                <h3 class="card-title">1. Campaign Details, Visibility &amp; Assignments</h3>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-5 form-group mb-2"><label class="small font-weight-bold">Campaign Name *</label><input class="form-control form-control-sm" id="campTitle" required></div>
                                    <div class="col-md-3 form-group mb-2"><label class="small font-weight-bold">Category</label><input class="form-control form-control-sm" id="campCategory" value="Finance"></div>
                                    <div class="col-md-2 form-group mb-2"><label class="small font-weight-bold">Commission</label><input type="number" step="0.01" class="form-control form-control-sm" id="campCommission" value="150"></div>
                                    <div class="col-md-2 form-group mb-2">
                                        <label class="small font-weight-bold">Status</label>
                                        <select class="custom-select custom-select-sm" id="campStatus">
                                            <option value="published">Published (Live)</option>
                                            <option value="draft">Draft (Save Later)</option>
                                            <option value="paused">Paused</option>
                                            <option value="closed">Closed</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3 form-group mb-2">
                                        <label class="small font-weight-bold">Campaign Visibility</label>
                                        <select class="custom-select custom-select-sm" id="campVisibility">
                                            <option value="public">Public (Request &amp; Approve)</option>
                                            <option value="need_approval">Need Approval</option>
                                            <option value="private">Private (Selected Agents Only)</option>
                                        </select>
                                        <div class="custom-control custom-switch mt-1">
                                            <input class="custom-control-input" type="checkbox" id="campAllowDirectPublic">
                                            <label class="custom-control-label small" for="campAllowDirectPublic">Instant Open Access</label>
                                        </div>
                                    </div>
                                    <div class="col-md-3 form-group mb-2"><label class="small font-weight-bold">Logo URL</label><input type="url" class="form-control form-control-sm" id="campLogoUrl"></div>
                                    <div class="col-md-3 form-group mb-2">
                                        <label class="small font-weight-bold">Duplicate Mobile Rule</label>
                                        <select class="custom-select custom-select-sm" id="campDupScope">
                                            <option value="campaign">Unique per Campaign</option>
                                            <option value="global">Unique Globally</option>
                                            <option value="none">Allow Duplicates</option>
                                        </select>
                                    </div>
                                    <div class="col-md-1 form-group mb-2"><label class="small font-weight-bold">Priority</label><input type="number" min="1" max="10" class="form-control form-control-sm" id="campPriorityWeight" value="1"></div>
                                    <div class="col-md-2 form-group mb-2"><label class="small font-weight-bold">Lock TTL (sec)</label><input type="number" class="form-control form-control-sm" id="campLockTtl" value="300"></div>
                                    <div class="col-12 form-group mb-2"><label class="small font-weight-bold">Description</label><textarea class="form-control form-control-sm" id="campDescription" rows="2"></textarea></div>
                                    <div class="col-md-3 form-group mb-2"><label class="small font-weight-bold">Start Date</label><input type="datetime-local" class="form-control form-control-sm" id="campStartsAt"></div>
                                    <div class="col-md-3 form-group mb-2"><label class="small font-weight-bold">End Date</label><input type="datetime-local" class="form-control form-control-sm" id="campEndsAt"></div>
                                    <div class="col-md-3 form-group mb-2"><label class="small font-weight-bold">Provider Code</label><input class="form-control form-control-sm" id="campProviderCode" placeholder="e.g. bank_ekyc"></div>
                                    <div class="col-md-3 form-group mb-2">
                                        <label class="small font-weight-bold">Completion &amp; Commission Mode</label>
                                        <select class="custom-select custom-select-sm" id="campCompletionMode">
                                            <option value="verify_and_credit">Verified + Credited (Two-Option)</option>
                                            <option value="verify_only">Verified Only (Manual Payout Later)</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3 d-flex flex-column justify-content-end pb-2">
                                        <div class="custom-control custom-switch mb-1"><input class="custom-control-input" type="checkbox" id="campReqApproval" checked><label class="custom-control-label small" for="campReqApproval">Admin Approval</label></div>
                                        <div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="campProviderOtp"><label class="custom-control-label small" for="campProviderOtp">Provider OTP Flow</label></div>
                                    </div>
                                    <div class="col-12 mt-2">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                            <div class="d-flex flex-wrap align-items-center gap-3">
                                                <label class="small font-weight-bold mb-0">Project-Specific Manager Assignments &amp; Permissions</label>
                                                <div class="custom-control custom-switch">
                                                    <input class="custom-control-input" type="checkbox" id="campRestrictManagers">
                                                    <label class="custom-control-label small text-primary font-weight-bold" for="campRestrictManagers">Restrict to Checked Managers Only</label>
                                                </div>
                                            </div>
                                            <div class="btn-group btn-group-sm">
                                                <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="all">All Permissions</button>
                                                <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="processing">Processing Only</button>
                                                <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="review">Review Only</button>
                                                <button type="button" class="btn btn-outline-secondary btn-global-preset" data-preset="approval">Approval Enabled</button>
                                            </div>
                                        </div>
                                        <div class="table-responsive border rounded bg-white" style="max-height:290px;">
                                            <table class="table table-sm table-hover small mb-0">
                                                <thead>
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
                                    <div class="col-12 mt-3">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                            <label class="small font-weight-bold mb-0">Approved Field Agents (for Private / Pre-approved)</label>
                                            <div class="btn-group btn-group-xs">
                                                <button type="button" class="btn btn-xs btn-outline-success" id="campAgentsSelectAllBtn">Select All</button>
                                                <button type="button" class="btn btn-xs btn-outline-secondary" id="campAgentsClearBtn">Clear All</button>
                                            </div>
                                        </div>
                                        <select class="form-control form-control-sm pf-select2-multi" id="campAgentsSelect" multiple></select>
                                        <div class="row mt-2">
                                            <div class="col-md-6 mb-2 mb-md-0">
                                                <div class="border border-success rounded p-2 bg-white">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-success"><i class="fas fa-check-circle mr-1"></i>Selected / Approved Agents</span>
                                                        <span class="badge badge-success" id="campAgentsSelectedCount">0</span>
                                                    </div>
                                                    <div id="campAgentsSelectedBox" class="vstack gap-1" style="max-height:175px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="border rounded p-2 bg-light">
                                                    <div class="d-flex justify-content-between align-items-center mb-1 pb-1 border-bottom">
                                                        <span class="small font-weight-bold text-secondary">Not Selected Agents</span>
                                                        <span class="badge badge-secondary" id="campAgentsUnselectedCount">0</span>
                                                    </div>
                                                    <div id="campAgentsUnselectedBox" class="vstack gap-1" style="max-height:175px;overflow-y:auto;"></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Card 2: App Hero Branding & Core Customer Fields -->
                        <div class="card">
                            <div class="card-header"><h3 class="card-title">2. App Top Branding &amp; Core Customer Fields</h3></div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-4 form-group mb-2"><label class="small font-weight-bold">Top App Header Badge</label><input class="form-control form-control-sm" id="campBrandBadge" placeholder="Digital Banking KYC"></div>
                                    <div class="col-md-4 form-group mb-2"><label class="small font-weight-bold">Form Instruction Subtitle</label><input class="form-control form-control-sm" id="campBrandSubtitle" placeholder="Fill customer KYC details accurately"></div>
                                    <div class="col-md-4 form-group mb-2"><label class="small font-weight-bold">Primary Submit Button Label</label><input class="form-control form-control-sm" id="campSubmitLabel" value="Submit to Queue"></div>

                                    <div class="col-md-4 mt-2">
                                        <label class="small font-weight-bold">Customer Name Label</label>
                                        <input class="form-control form-control-sm mb-1" id="campCoreNameLabel" value="Customer Name">
                                        <div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="campEnforceName" checked><label class="custom-control-label small" for="campEnforceName">Enforce Alphabetic Name Typography</label></div>
                                    </div>
                                    <div class="col-md-4 mt-2">
                                        <label class="small font-weight-bold">Customer Mobile Label</label>
                                        <input class="form-control form-control-sm mb-1" id="campCoreMobileLabel" value="Customer Mobile">
                                        <div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="campEnforceMobile" checked><label class="custom-control-label small" for="campEnforceMobile">Enforce Strict 10-Digit Mobile</label></div>
                                    </div>
                                    <div class="col-md-4 mt-2">
                                        <label class="small font-weight-bold">Customer Email Label</label>
                                        <input class="form-control form-control-sm mb-1" id="campCoreEmailLabel" value="Customer Email">
                                        <div class="d-flex gap-3">
                                            <div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="campShowEmail" checked><label class="custom-control-label small" for="campShowEmail">Show Email</label></div>
                                            <div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="campRequireEmail"><label class="custom-control-label small" for="campRequireEmail">Required</label></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Card 3: Dynamic Form Fields & Document Controls -->
                        <div class="card">
                            <div class="card-header">
                                <h3 class="card-title">3. Dynamic Form Fields, KYC Presets &amp; Camera/Scanner Controls</h3>
                                <div class="card-tools">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="presetAadhaarBtn">+ Aadhaar (12 Digits)</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="presetPanBtn">+ PAN Card</button>
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="presetScanBtn"><i class="fas fa-expand mr-1"></i>+ Scan Document</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="presetPhotoBtn">+ Document Photo</button>
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="addDynamicFieldBtn"><i class="fas fa-plus"></i><span>Custom Field</span></button>
                                </div>
                            </div>
                            <div class="card-body">
                                <div id="dynamicFieldsContainer" class="vstack gap-2"></div>
                            </div>
                        </div>
                    </form>
                </section>

                <!-- TAB: FULL-PAGE ADMIN APPLICATION WORKSPACE -->
                <section class="admin-tab d-none" id="tab-application-workspace">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <div class="d-flex align-items-center gap-2 min-width-0">
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="admWsBackBtn"><i class="fas fa-arrow-left"></i><span>Applications</span></button>
                                <div class="min-width-0">
                                    <div class="font-weight-bold text-truncate" id="admWsTitle">Lead Workspace</div>
                                    <div class="small text-muted text-truncate" id="admWsSub">-</div>
                                </div>
                            </div>
                            <div class="card-tools d-flex align-items-center gap-2">
                                <span class="badge badge-light border px-2 py-1" id="admWsCommissionBadge">Commission: 0.00</span>
                                <span id="admWsStatusBadge"></span>
                                <span id="admWsDisputeBadge" class="d-none"></span>
                                <button type="button" class="btn btn-sm btn-warning font-weight-bold d-none" id="admWsReverifyBtn">
                                    <i class="fas fa-redo-alt mr-1"></i><span>Re-Verify</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-lg-5">
                            <div class="card">
                                <div class="card-header"><h3 class="card-title">Customer &amp; Uploaded Documents</h3></div>
                                <div class="card-body">
                                    <div class="pf-inset-card p-2 mb-2">
                                        <div class="font-weight-bold" id="admWsCustomerName">-</div>
                                        <div class="small text-muted mono" id="admWsCustomerContact">-</div>
                                    </div>
                                    <div class="row small mb-3">
                                        <div class="col-6"><div class="pf-inset-card p-2"><div class="text-muted">Agent</div><div class="font-weight-bold" id="admWsAgentInfo">-</div></div></div>
                                        <div class="col-6"><div class="pf-inset-card p-2"><div class="text-muted">Campaign / Mgr</div><div class="font-weight-bold" id="admWsCampInfo">-</div></div></div>
                                    </div>

                                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Submitted Form Fields</h6>
                                    <div class="row mb-3" id="admWsDynamicFields"></div>

                                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2"><i class="fas fa-folder-open mr-1"></i>Uploaded Documents</h6>
                                    <div class="row" id="admWsDocsGrid"></div>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-7">
                            <!-- Dispute Alert Card (When Manager Raised a Dispute) -->
                            <div class="card card-outline card-danger d-none" id="admWsDisputeCard">
                                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                                    <h3 class="card-title text-danger font-weight-bold"><i class="fas fa-exclamation-triangle mr-1"></i>Manager Dispute Raised</h3>
                                    <button type="button" class="btn btn-xs btn-warning font-weight-bold" id="admWsDisputeReverifyBtn">
                                        <i class="fas fa-redo-alt mr-1"></i>Click to Re-Verify
                                    </button>
                                </div>
                                <div class="card-body py-2 small">
                                    <div class="font-weight-bold" id="admWsDisputeReason">-</div>
                                    <div class="text-muted mt-1" id="admWsDisputeMeta">-</div>
                                </div>
                            </div>

                            <!-- Latest Agent Activity Summary -->
                            <div class="card card-outline card-primary">
                                <div class="card-header py-2">
                                    <h3 class="card-title"><i class="fas fa-bolt text-primary mr-1"></i>Latest Agent Activity</h3>
                                    <div class="card-tools"><span class="pf-live-pill"><span class="pf-live-dot"></span><span>Live Sync</span></span></div>
                                </div>
                                <div class="card-body py-2">
                                    <div class="pf-inset-card p-2 small mb-2" id="admWsLatestActivityBox">
                                        <span class="text-muted">No agent activity recorded yet.</span>
                                    </div>
                                    <ul class="list-group list-group-flush small" id="admWsHistoryList" style="max-height:230px;overflow-y:auto;"></ul>
                                </div>
                            </div>

                            <!-- Internal Admin & Manager Remarks -->
                            <div class="card">
                                <div class="card-header"><h3 class="card-title">Internal Admin &amp; Manager Remarks</h3></div>
                                <div class="card-body">
                                    <form id="admWsInternalForm" class="input-group input-group-sm mb-2">
                                        <input class="form-control" id="admWsInternalInput" placeholder="Add internal remark..." required>
                                        <div class="input-group-append">
                                            <button class="btn btn-outline-secondary" type="submit">Add Remark</button>
                                        </div>
                                    </form>
                                    <ul class="list-group list-group-flush small" id="admWsInternalList" style="max-height:150px;overflow-y:auto;"></ul>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header">
                                            <h3 class="card-title">OTP Request History</h3>
                                            <div class="card-tools"><span class="badge badge-light border" id="admWsOtpCount">0</span></div>
                                        </div>
                                        <div class="card-body">
                                            <div id="admWsOtpList" class="vstack gap-2 small" style="max-height:190px;overflow-y:auto;"></div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header">
                                            <h3 class="card-title"><i class="fas fa-star text-warning mr-1"></i>Behavior Reviews</h3>
                                            <div class="card-tools"><span class="badge badge-light border" id="admWsReviewCount">0</span></div>
                                        </div>
                                        <div class="card-body">
                                            <div id="admWsReviewsList" class="vstack gap-2 small" style="max-height:190px;overflow-y:auto;"></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card card-outline card-success d-none" id="admWsPendingActionsFooter">
                        <div class="card-body py-3">
                            <div class="row align-items-center">
                                <div class="col-lg-5 mb-2 mb-lg-0">
                                    <input type="text" class="form-control form-control-sm" id="admWsDecisionNote" placeholder="Approval / Rejection / Correction reason...">
                                </div>
                                <div class="col-lg-7 d-flex flex-wrap justify-content-lg-end gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-success btn-adm-ws-decision" data-decision="Approved" data-credit="0">Approve (No Credit)</button>
                                    <button type="button" class="btn btn-sm btn-gradient-emerald btn-adm-ws-decision" data-decision="Approved" data-credit="1"><i class="fas fa-coins"></i><span>Approve + Credit</span></button>
                                    <button type="button" class="btn btn-sm btn-outline-warning btn-adm-ws-decision" data-decision="Documents Required">Return Correction</button>
                                    <button type="button" class="btn btn-sm btn-danger btn-adm-ws-decision" data-decision="Rejected">Reject</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: FULL-PAGE AGENT DETAILS WORKSPACE -->
                <section class="admin-tab d-none" id="tab-agent-detail">
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <div class="d-flex align-items-center gap-3 min-width-0">
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="admAgBackBtn"><i class="fas fa-arrow-left"></i><span>All Agents</span></button>
                                <img src="<?= Security::e($basePath) ?>/assets/img/avatar-agent.png" alt="Agent" width="38" height="38" class="rounded-circle border flex-shrink-0" style="background:#eef2ff;">
                                <div class="min-width-0">
                                    <div class="font-weight-bold text-truncate" id="admAgName">Agent Workspace</div>
                                    <div class="small text-muted mono text-truncate" id="admAgMeta">-</div>
                                </div>
                            </div>
                            <div class="card-tools">
                                <span id="admAgStatusBadge"></span>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="admAgEditBtn"><i class="fas fa-pen"></i><span>Edit Profile</span></button>
                                <div class="btn-group">
                                    <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" id="admAgStatusDropdownBtn" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                        <i class="fas fa-user-cog"></i><span>Account Status</span>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-right" id="admAgStatusDropdownMenu"></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-2" id="admAgKpiRow"></div>

                    <div class="row">
                        <div class="col-lg-6 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h3 class="card-title">Approved Campaigns &amp; Offer Requests</h3></div>
                                <div class="card-body p-0">
                                    <div class="table-responsive" style="max-height:240px;">
                                        <table class="table table-sm small mb-0">
                                            <thead><tr><th>Campaign</th><th>Visibility</th><th>Access</th><th class="text-right">Action</th></tr></thead>
                                            <tbody id="admAgOffersBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h3 class="card-title">Submitted Leads</h3></div>
                                <div class="card-body p-0">
                                    <div class="table-responsive" style="max-height:240px;">
                                        <table class="table table-sm small mb-0">
                                            <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Status</th><th class="text-right">Action</th></tr></thead>
                                            <tbody id="admAgLeadsBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-lg-5 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h3 class="card-title">Transaction Ledger</h3></div>
                                <div class="card-body p-0">
                                    <div class="table-responsive" style="max-height:220px;">
                                        <table class="table table-sm small mb-0">
                                            <thead><tr><th>Ref</th><th>Type</th><th>Amount</th><th>Date</th></tr></thead>
                                            <tbody id="admAgTxBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-4 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h3 class="card-title">Withdrawal History</h3></div>
                                <div class="card-body p-0">
                                    <div class="table-responsive" style="max-height:220px;">
                                        <table class="table table-sm small mb-0">
                                            <thead><tr><th>UID</th><th>Amount</th><th>Status</th></tr></thead>
                                            <tbody id="admAgWdrBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-3 mb-3">
                            <div class="card h-100 mb-0">
                                <div class="card-header"><h3 class="card-title">Activity History</h3></div>
                                <div class="card-body p-0">
                                    <ul class="list-group list-group-flush small" id="admAgAuditList" style="max-height:220px;overflow-y:auto;"></ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- TAB: SETTINGS & RBAC -->
                <section class="admin-tab d-none" id="tab-settings">
                    <div class="row">
                        <div class="col-lg-5">
                            <div class="card card-outline card-primary">
                                <div class="card-header"><h2 class="card-title">System Settings</h2></div>
                                <div class="card-body">
                                    <form id="settingsForm">
                                        <div class="form-group mb-2"><label class="small font-weight-bold">Platform Name</label><input class="form-control form-control-sm" id="setPlatformName"></div>
                                        <div class="form-group mb-2"><label class="small font-weight-bold">Currency Code</label><input class="form-control form-control-sm" id="setCurrency"></div>
                                        <div class="row mb-2">
                                            <div class="col-6"><label class="small font-weight-bold">Default Lock TTL (sec)</label><input class="form-control form-control-sm" type="number" id="setLockTtl"></div>
                                            <div class="col-6"><label class="small font-weight-bold">Min Withdrawal</label><input class="form-control form-control-sm" type="number" step="0.01" id="setMinWithdrawal"></div>
                                        </div>
                                        <div class="row mb-2">
                                            <div class="col-6"><label class="small font-weight-bold">Queue Poll Interval (sec)</label><input class="form-control form-control-sm" type="number" min="3" max="15" id="setPollInterval" value="5"></div>
                                            <div class="col-6"><label class="small font-weight-bold">Default Max Active Leads</label><input class="form-control form-control-sm" type="number" min="1" max="100" id="setMaxActiveLeads" value="5"></div>
                                        </div>
                                        <div class="custom-control custom-switch mb-3">
                                            <input class="custom-control-input" type="checkbox" id="setAutoAssign" checked>
                                            <label class="custom-control-label small font-weight-bold" for="setAutoAssign">Auto-Assign Least-Loaded Managers</label>
                                        </div>
                                        <button class="btn btn-gradient-primary btn-sm btn-block" type="submit">Save Settings &amp; Queue Config</button>
                                    </form>
                                </div>
                            </div>
                            <div class="card card-outline card-warning">
                                <div class="card-header">
                                    <h2 class="card-title d-flex align-items-center"><img src="<?= Security::e($basePath) ?>/assets/img/icon-fcm-send.png" alt="FCM" width="20" height="20" class="mr-2">Firebase FCM HTTP v1</h2>
                                    <div class="card-tools"><span id="fcmStatusBadge" class="badge badge-secondary">Not Configured</span></div>
                                </div>
                                <div class="card-body">
                                    <div class="small text-muted mb-1 mono text-truncate" id="fcmMetaLine">-</div>
                                    <div class="small text-success font-weight-bold mb-2" id="fcmActiveUsersLine">Active FCM Users: -</div>
                                    <form id="fcmForm">
                                        <div class="form-group mb-2">
                                            <label class="small font-weight-bold">Service Account JSON</label>
                                            <textarea class="form-control form-control-sm mono" id="fcmJsonInput" rows="4" placeholder='Paste full Firebase service-account JSON ({ "type": "service_account", ... })'></textarea>
                                        </div>
                                        <div class="d-flex gap-2 mb-2">
                                            <button class="btn btn-gradient-primary btn-sm flex-fill" type="submit">Save Firebase Key</button>
                                            <button class="btn btn-outline-danger btn-sm" type="button" id="clearFcmBtn">Clear</button>
                                        </div>
                                    </form>
                                    <div class="pt-2 border-top d-flex flex-wrap gap-2">
                                        <button type="button" class="btn btn-xs btn-outline-primary flex-fill btn-jump-notif" data-mode="users"><i class="fas fa-user mr-1"></i>Send to User(s)</button>
                                        <button type="button" class="btn btn-xs btn-outline-info flex-fill btn-jump-notif" data-mode="campaign_segment"><i class="fas fa-bullhorn mr-1"></i>Send by Campaign</button>
                                        <button type="button" class="btn btn-xs btn-outline-success flex-fill btn-jump-notif" data-mode="group"><i class="fas fa-users mr-1"></i>Custom Lists</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-7">
                            <div class="card card-outline card-primary">
                                <div class="card-header"><h2 class="card-title">Role-Based Access Control (RBAC)</h2></div>
                                <div class="card-body">
                                    <div id="rbacRolesWrap" class="vstack gap-3"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </section>
    </div>
</div>

<!-- User Modal -->
<div class="modal fade" id="userModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-scrollable" role="document">
        <form id="userForm" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold mb-0" id="userModalTitle">User</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body vstack gap-2">
                <input type="hidden" id="usrId" value="0">
                <div><label class="small font-weight-bold">Role</label><select class="custom-select custom-select-sm" id="usrRole"><option value="field_agent">Field Agent</option><option value="backend_manager">Backend Manager</option><option value="super_admin">Super Admin</option></select></div>
                <div id="usrAgentCodeWrap"><label class="small font-weight-bold">Agent ID (auto-generated if blank)</label><input class="form-control form-control-sm mono" id="usrAgentCode" placeholder="e.g. AG1001"></div>
                <div id="usrMaxLeadsWrap" class="d-none">
                    <div class="row">
                        <div class="col-4"><label class="small font-weight-bold">Max Active</label><input type="number" min="1" max="100" class="form-control form-control-sm" id="usrMaxLeads" value="5"></div>
                        <div class="col-4"><label class="small font-weight-bold">Daily Target</label><input type="number" min="0" max="10000" class="form-control form-control-sm" id="usrDailyTarget" value="10"></div>
                        <div class="col-4"><label class="small font-weight-bold">Monthly Target</label><input type="number" min="0" max="100000" class="form-control form-control-sm" id="usrMonthlyTarget" value="200"></div>
                    </div>
                </div>
                <div><label class="small font-weight-bold">Full Name *</label><input class="form-control form-control-sm" id="usrName" required></div>
                <div><label class="small font-weight-bold">Mobile *</label><input class="form-control form-control-sm" id="usrMobile" required></div>
                <div><label class="small font-weight-bold">Email</label><input type="email" class="form-control form-control-sm" id="usrEmail"></div>
                <div><label class="small font-weight-bold">Password (leave blank to keep)</label><input type="password" class="form-control form-control-sm" id="usrPassword"></div>
                <div><label class="small font-weight-bold">Status</label><select class="custom-select custom-select-sm" id="usrStatus"><option value="active">Active</option><option value="inactive">Inactive</option><option value="suspended">Suspended</option></select></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary">Save User</button>
            </div>
        </form>
    </div>
</div>

<!-- Document Lightbox Modal -->
<div class="modal fade" id="adminDocPreviewModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title font-weight-bold mb-0" id="admDocModalTitle">Document</h6>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body text-center bg-light">
                <img id="admDocModalImg" src="" alt="Document" class="img-fluid rounded d-none" style="max-height:70vh;">
                <div id="admDocModalPdf" class="py-4 d-none">
                    <p class="small text-muted mb-2">PDF or non-image file.</p>
                    <a id="admDocModalOpen" href="#" target="_blank" class="btn btn-sm btn-primary">Open File in New Tab</a>
                </div>
            </div>
            <div class="modal-footer py-2">
                <a id="admDocModalDownload" href="#" download class="btn btn-sm btn-outline-primary"><i class="fas fa-download"></i><span>Download</span></a>
            </div>
        </div>
    </div>
</div>

<!-- Full Manager Details & Target Report Modal -->
<div class="modal fade" id="managerDetailModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title font-weight-bold mb-0" id="mgrDetailTitle">Manager Details</h5>
                    <small class="text-muted" id="mgrDetailMeta">-</small>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="mgrDetailBody"></div>
        </div>
    </div>
</div>

<!-- Manual Queue Assign Modal -->
<div class="modal fade" id="assignModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
        <form id="assignForm" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold mb-0">Assign Application</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="assignAppId">
                <div class="small text-muted mb-2" id="assignAppLabel">-</div>
                <label class="small font-weight-bold">Backend Manager</label>
                <select class="custom-select custom-select-sm" id="assignManagerId" required></select>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary">Assign</button>
            </div>
        </form>
    </div>
</div>

<!-- Role Permissions Popup Modal -->
<div class="modal fade" id="rbacPermModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-scrollable" role="document">
        <form id="rbacPermForm" class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title font-weight-bold mb-0" id="rbacModalTitle">Manage Role Permissions</h5>
                    <small class="text-muted" id="rbacModalSubtitle">-</small>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="rbacRoleId" value="0">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small font-weight-bold text-muted">Allowed Access Options</span>
                    <button type="button" class="btn btn-xs btn-outline-primary" id="rbacSelectAllBtn">Toggle All</button>
                </div>
                <div id="rbacModalCheckboxes" class="vstack gap-2"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary"><i class="fas fa-save mr-1"></i>Save Permissions</button>
            </div>
        </form>
    </div>
</div>

<!-- Mobile Notification Preview Popup Modal -->
<div class="modal fade" id="notifMobilePreviewModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-centered" role="document" style="max-width:420px;">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold mb-0"><i class="fas fa-mobile-alt mr-2 text-primary"></i>Mobile Notification Preview</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body bg-light">
                <div class="mx-auto p-3 shadow-sm" style="max-width:340px;background:#0f172a;border-radius:26px;border:4px solid #334155;">
                    <div class="d-flex justify-content-between align-items-center text-white-50 px-2 pb-2" style="font-size:0.7rem;">
                        <span>12:30 PM</span>
                        <span><i class="fas fa-signal mr-1"></i><i class="fas fa-wifi mr-1"></i><i class="fas fa-battery-full"></i></span>
                    </div>

                    <div class="text-white-50 small font-weight-bold px-1 mb-1" style="font-size:0.68rem;letter-spacing:0.04em;">LOCK SCREEN / PUSH TRAY</div>
                    <div class="bg-white rounded p-3 mb-3 shadow-sm">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <div class="d-flex align-items-center gap-2">
                                <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="16" height="16" class="rounded">
                                <span class="small font-weight-bold text-secondary">PulseFlow &bull; now</span>
                            </div>
                            <i class="fas fa-chevron-down text-muted" style="font-size:0.7rem;"></i>
                        </div>
                        <div class="d-flex align-items-start justify-content-between gap-2">
                            <div class="min-width-0 flex-fill">
                                <div class="font-weight-bold text-dark" style="font-size:0.88rem;" id="mobPrevTitle">Notification Title</div>
                                <div class="text-secondary mt-1" style="font-size:0.78rem;line-height:1.35;" id="mobPrevBody">Your message preview will appear here.</div>
                            </div>
                            <img id="mobPrevIcon" src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="Icon" width="42" height="42" class="rounded border flex-shrink-0" style="object-fit:cover;">
                        </div>
                        <img id="mobPrevBanner" src="" alt="Big Banner" class="img-fluid rounded mt-2 w-100 d-none" style="max-height:150px;object-fit:cover;">
                    </div>

                    <div class="text-white-50 small font-weight-bold px-1 mb-1" style="font-size:0.68rem;letter-spacing:0.04em;" id="mobPrevModeLabel">IN-APP VIEW</div>
                    <div class="rounded p-3" id="mobPrevInAppCard" style="background:#ffffff;border:1px solid #e2e8f0;">
                        <div class="d-flex align-items-start gap-2">
                            <img id="mobPrevAppIcon" src="<?= Security::e($basePath) ?>/assets/img/icon-fcm-push.png" alt="Alert" width="34" height="34" class="rounded flex-shrink-0" style="object-fit:cover;">
                            <div class="min-width-0 flex-fill">
                                <div class="font-weight-bold" style="font-size:0.82rem;" id="mobPrevAppTitle">Notification Title</div>
                                <div class="small mt-1" style="font-size:0.75rem;" id="mobPrevAppBody">Message text</div>
                            </div>
                        </div>
                        <img id="mobPrevAppBanner" src="" alt="In-App Banner" class="img-fluid rounded mt-2 w-100 d-none" style="max-height:125px;object-fit:cover;">
                        <div id="mobPrevUrgentBtns" class="d-none mt-2 d-flex gap-2">
                            <span class="btn btn-xs btn-outline-light flex-fill disabled">Skip</span>
                            <span class="btn btn-xs btn-success flex-fill disabled">Accept &amp; Start</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Close Preview</button>
            </div>
        </div>
    </div>
</div>

<!-- Blocking Notification Sending Status Modal (Prevents Double-Send) -->
<div class="modal fade" id="notifSendingModal" tabindex="-1" role="dialog" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
        <div class="modal-content text-center">
            <div class="modal-body p-4">
                <div id="notifSendingIconWrap" class="mb-3">
                    <div class="spinner-border text-primary" role="status" style="width:2.6rem;height:2.6rem;"></div>
                </div>
                <h6 class="font-weight-bold mb-1" id="notifSendingTitle">Preparing for Sending...</h6>
                <p class="small text-muted mb-3" id="notifSendingDetail">Preparing recipients and notification payload. Please wait...</p>
                <div class="progress mb-3 d-none" id="notifSendingProgressWrap" style="height:6px;">
                    <div class="progress-bar progress-bar-striped progress-bar-animated bg-primary" style="width:100%;"></div>
                </div>
                <button type="button" class="btn btn-sm btn-gradient-primary btn-block d-none" id="notifSendingDoneBtn" data-dismiss="modal">Done</button>
            </div>
        </div>
    </div>
</div>

<!-- Report Analytics Filters Modal -->
<div class="modal fade" id="reportFiltersModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-scrollable" role="document">
        <form id="reportFiltersForm" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold mb-0"><i class="fas fa-filter mr-2 text-primary"></i>Report Analytics Filters</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body vstack gap-3">
                <div>
                    <label class="small font-weight-bold">Date Range Preset</label>
                    <select class="custom-select custom-select-sm" id="repFilterPreset">
                        <option value="all">All Time</option>
                        <option value="today">Today</option>
                        <option value="yesterday">Yesterday</option>
                        <option value="last7">Last 7 Days</option>
                        <option value="last30">Last 30 Days</option>
                        <option value="this_month">This Month</option>
                        <option value="custom">Custom Date Range</option>
                    </select>
                </div>
                <div class="row">
                    <div class="col-6"><label class="small font-weight-bold">From Date</label><input type="date" class="form-control form-control-sm" id="repFilterDateFrom"></div>
                    <div class="col-6"><label class="small font-weight-bold">To Date</label><input type="date" class="form-control form-control-sm" id="repFilterDateTo"></div>
                </div>
                <div class="row">
                    <div class="col-6"><label class="small font-weight-bold">Time From (Hour Window)</label><input type="time" class="form-control form-control-sm" id="repFilterTimeFrom"></div>
                    <div class="col-6"><label class="small font-weight-bold">Time To (Hour Window)</label><input type="time" class="form-control form-control-sm" id="repFilterTimeTo"></div>
                </div>
                <div class="row">
                    <div class="col-6">
                        <label class="small font-weight-bold">Time-wise Grouping</label>
                        <select class="custom-select custom-select-sm" id="repFilterGroupBy">
                            <option value="daily">Date-wise (Daily)</option>
                            <option value="hourly">Time-wise (Hourly Slots)</option>
                            <option value="monthly">Month-wise</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="small font-weight-bold">Campaign Filter</label>
                        <select class="custom-select custom-select-sm" id="repFilterCampaignId">
                            <option value="">All Campaigns</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnResetReportFilters">Reset All</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary"><i class="fas fa-check mr-1"></i>Apply Filters</button>
            </div>
        </form>
    </div>
</div>

<!-- Report Extra Parameters / Columns Selector Modal -->
<div class="modal fade" id="reportColumnsModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-scrollable" role="document">
        <form id="reportColumnsForm" class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title font-weight-bold mb-0"><i class="fas fa-columns mr-2 text-info"></i>Select Report Parameters</h5>
                    <small class="text-muted" id="repColsModalSub">Choose columns to show in table and CSV export.</small>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between mb-2">
                    <button type="button" class="btn btn-xs btn-outline-primary" id="btnSelectAllReportCols">Select All</button>
                    <button type="button" class="btn btn-xs btn-outline-secondary" id="btnDefaultReportCols">Reset Defaults</button>
                </div>
                <div id="repColumnsCheckboxes" class="vstack gap-2"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-gradient-primary">Apply Columns</button>
            </div>
        </form>
    </div>
</div>

<!-- Detailed Agent Drilldown Report Modal (Filtered Analytics) -->
<div class="modal fade" id="reportAgentDetailModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title font-weight-bold mb-0" id="repAgDetTitle">In-Detail Agent Report</h5>
                    <small class="text-muted" id="repAgDetMeta">-</small>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="repAgDetBody"></div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-primary" id="repAgDetOpenProfileBtn"><i class="fas fa-id-card mr-1"></i>Open Full Agent Workspace</button>
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js" crossorigin="anonymous"></script>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-app-compat.js"></script>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-messaging-compat.js"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/js/saas-core.js') ?>"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/web-push.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/shared/js/web-push.js') ?>"></script>
<script src="<?= Security::e($scriptDir) ?>/assets/admin.js?v=<?= (int) @filemtime(__DIR__ . '/assets/admin.js') ?>"></script>
</body>
</html>
