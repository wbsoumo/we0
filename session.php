<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/config/env.php';
require_once __DIR__ . '/backend/core/Security.php';

$csrf = Security::getCsrfToken();
$hasSession = !empty($_SESSION['user_id']);
$appId = isset($_GET['app_id']) && ctype_digit((string) $_GET['app_id']) ? (int) $_GET['app_id'] : 0;
$basePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/session.php'))), '/');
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
    <meta name="pf-app-id" content="<?= (int) $appId ?>">
    <title>Live Processing Session • PulseFlow</title>
    <link rel="icon" type="image/png" href="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css?v=<?= (int) @filemtime(__DIR__ . '/shared/css/saas.css') ?>">
</head>
<body class="pf-session-body saas-bg">

<div id="toastContainer"></div>

<!-- Auth / Error Gate -->
<div id="sessionGate" class="container py-5 d-none" style="max-width:480px;">
    <div class="card card-outline card-primary text-center p-4 mt-5">
        <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="46" height="46" class="mx-auto mb-3 rounded">
        <h5 class="font-weight-bold mb-2" id="sessionGateTitle">Authentication Required</h5>
        <p class="small text-muted mb-3" id="sessionGateMsg">Please sign in to Admin or Manager portal before opening a live processing session.</p>
        <div class="d-flex gap-2 justify-content-center">
            <a href="<?= Security::e($basePath) ?>/admin/" class="btn btn-sm btn-gradient-primary">Super Admin Login</a>
            <a href="<?= Security::e($basePath) ?>/manager/" class="btn btn-sm btn-outline-primary">Manager Login</a>
        </div>
    </div>
</div>

<!-- Main Focused Session UI -->
<div id="sessionShell" class="d-none flex-column h-100 w-100">
    <!-- Top Session Header -->
    <header class="pf-session-topbar">
        <div class="d-flex align-items-center gap-2 min-width-0">
            <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="28" height="28" class="rounded flex-shrink-0">
            <span class="badge badge-primary mono px-2 py-1" id="sessAppUid">APP</span>
            <div class="min-width-0">
                <div class="font-weight-bold text-truncate small" id="sessCampTitle">Loading session...</div>
                <div class="text-truncate" style="font-size:0.72rem;color:#c7d2fe;" id="sessCustSummary">-</div>
            </div>
            <span id="sessStatusBadge" class="ml-1"></span>
        </div>

        <div class="d-flex align-items-center gap-2 flex-wrap justify-content-end">
            <div class="pf-session-timer-pill" title="Active session elapsed time">
                <i class="fas fa-stopwatch text-warning"></i>
                <span class="mono" id="sessElapsedTimer">00:00:00</span>
            </div>
            <span class="badge badge-light border mono px-2 py-1 d-none d-md-inline-flex" id="sessLockBadge">-</span>
            <button type="button" class="btn btn-sm btn-warning font-weight-bold" id="mgrEnablePushBtn" title="Enable real-time browser alerts">
                <i class="fas fa-bell mr-1"></i><span>Enable Alerts</span>
            </button>
            <span class="pf-live-pill d-none d-sm-inline-flex"><span class="pf-live-dot"></span><span>Live Sync</span></span>
        </div>
    </header>

    <!-- Focus Workspace Body: Chat Box (Main) + Request OTP (Side Main) + (i) Sidebar -->
    <div class="pf-session-main">
        <!-- MAIN: Live Agent Chat Box -->
        <section class="pf-session-chat-pane pf-chat-dropzone" id="sessChatDropZone">
            <div class="px-3 py-2 border-bottom d-flex align-items-center justify-content-between" style="background:#f5f7ff;">
                <div class="d-flex align-items-center gap-2 min-width-0">
                    <div class="kpi-icon kpi-emerald" style="width:36px;height:36px;"><i class="fas fa-comments"></i></div>
                    <div class="min-width-0">
                        <div class="font-weight-bold small text-truncate" id="sessAgentName">Field Agent</div>
                        <div class="text-muted text-truncate" style="font-size:0.73rem;" id="sessAgentMeta">Live Chat &bull; Auto-syncing</div>
                    </div>
                </div>
                <span class="badge badge-status pf-pill-indigo"><i class="fas fa-check-double mr-1"></i>Read Receipts On</span>
            </div>

            <div class="wa-chat-canvas" id="sessChatCanvas"></div>

            <div class="p-2 px-3 border-top" style="background:#f8faff;" id="sessComposerWrap">
                <div id="sessChatFilePreview" class="d-none small bg-white border rounded p-2 mb-2 align-items-center justify-content-between gap-2">
                    <div class="d-flex align-items-center gap-2 min-width-0">
                        <img id="sessChatThumb" src="" alt="Preview" class="rounded border d-none" style="width:42px;height:42px;object-fit:cover;">
                        <i id="sessChatDocIcon" class="fas fa-file-pdf text-danger fa-lg d-none"></i>
                        <div class="min-width-0">
                            <div id="sessChatFileName" class="font-weight-bold text-truncate text-dark" style="max-width:260px;"></div>
                            <div id="sessChatUploadStatus" class="text-primary" style="font-size:0.72rem;">Preparing upload...</div>
                        </div>
                    </div>
                    <button type="button" class="close" id="sessChatFileClear" aria-label="Clear"><span aria-hidden="true">&times;</span></button>
                </div>
                <form id="sessChatForm" class="pf-chat-composer">
                    <input type="file" id="sessChatFileInput" class="d-none" accept="image/*,application/pdf">
                    <button type="button" class="btn btn-outline-secondary pf-chat-attach-btn" id="sessChatAttachBtn" title="Attach image or PDF"><i class="fas fa-paperclip"></i></button>
                    <textarea class="form-control pf-chat-textarea" id="sessChatInput" rows="2" placeholder="Write a message, press Ctrl+V to paste a screenshot, or drag &amp; drop an image..."></textarea>
                    <button class="btn btn-gradient-emerald pf-chat-send-btn" type="submit" id="sessChatSendBtn" data-compact-busy="1">
                        <i class="fas fa-paper-plane"></i><span>Send</span>
                    </button>
                </form>
            </div>
        </section>

        <!-- SIDE MAIN: Request OTP Console -->
        <aside class="pf-session-side-pane p-3">
            <div class="card card-outline card-primary mb-3" id="sessOtpCard">
                <div class="card-header py-2">
                    <h2 class="card-title"><i class="fas fa-shield-alt text-primary"></i>Request OTP</h2>
                    <div class="card-tools">
                        <span class="badge badge-primary" id="sessOtpCountBadge">0</span>
                    </div>
                </div>
                <div class="card-body p-3">
                    <div class="d-flex flex-wrap gap-1 mb-2">
                        <button type="button" class="btn btn-xs btn-outline-primary sess-otp-preset" data-label="Customer Verification OTP">Customer OTP</button>
                        <button type="button" class="btn btn-xs btn-outline-info sess-otp-preset" data-label="Aadhaar eKYC OTP">Aadhaar OTP</button>
                        <button type="button" class="btn btn-xs btn-outline-secondary sess-otp-preset" data-label="Bank Login / Mandate OTP">Bank OTP</button>
                        <button type="button" class="btn btn-xs btn-outline-dark sess-otp-preset" data-label="eSign / Consent OTP">eSign OTP</button>
                    </div>
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold text-secondary mb-1" for="sessOtpPurposeInput">OTP Header (shown to Agent)</label>
                        <input type="text" class="form-control form-control-sm" id="sessOtpPurposeInput" value="Customer Verification OTP" placeholder="e.g. Bank OTP, Aadhaar OTP...">
                    </div>
                    <button type="button" class="btn btn-sm btn-gradient-primary btn-block mb-3" id="sessRequestOtpBtn"><i class="fas fa-key"></i><span>Request OTP</span></button>
                    <div id="sessOtpRequestsList" class="vstack gap-2 small"></div>
                </div>
            </div>

            <div class="pf-inset-card p-3 mt-auto">
                <div class="small font-weight-bold text-secondary mb-2">Finish Session</div>

                <!-- Step 1: Session Actions (Shown first until an action is submitted) -->
                <div id="sessSideActionsBox" class="mb-2">
                    <div class="d-flex flex-wrap gap-1 mb-2" style="gap:0.4rem;">
                        <button type="button" class="btn btn-xs btn-outline-primary flex-fill sess-final-act" data-action="push_admin_review" data-perm="can_push_admin_review">
                            <i class="fas fa-paper-plane mr-1"></i>Push to Admin
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-success flex-fill sess-final-act" data-action="approve_with_credit" data-perm="can_approve_with_credit">
                            <i class="fas fa-coins mr-1"></i>Approve + Credit
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-success flex-fill sess-final-act" data-action="direct_approve" data-perm="can_direct_approve">
                            <i class="fas fa-check mr-1"></i>Direct Approve
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-warning flex-fill sess-status-act" data-status="Documents Required" data-perm="can_update_status">
                            <i class="fas fa-file-upload mr-1"></i>Docs Req
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-secondary flex-fill sess-final-act" data-action="hold" data-perm="can_hold">
                            <i class="fas fa-pause-circle mr-1"></i>Hold
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-danger flex-fill sess-final-act" data-action="reject" data-perm="can_reject">
                            <i class="fas fa-times-circle mr-1"></i>Reject
                        </button>
                    </div>
                </div>

                <!-- Step 2: Mark as Completed (Shown only after Session Actions are submitted) -->
                <button type="button" class="btn btn-sm btn-gradient-emerald btn-block mb-2 d-none" id="sessSideCompleteBtn">
                    <i class="fas fa-check-circle"></i><span>Mark as Completed</span>
                </button>

                <div id="sessSideCompletedBadge" class="alert alert-success py-1 px-2 small mb-2 d-none">
                    <i class="fas fa-check-circle mr-1"></i><span>Session Completed</span>
                </div>

                <button type="button" class="btn btn-sm btn-outline-primary btn-block" id="sessSideOpenInfoBtn">
                    <i class="fas fa-info-circle"></i><span>View &amp; Download Customer Details</span>
                </button>
            </div>
        </aside>

        <!-- RIGHT SIDEBAR ICON STRIP WITH (i) INFO BUTTON -->
        <nav class="pf-session-rail" aria-label="Session tools">
            <button type="button" class="pf-rail-btn" id="btnToggleInfoDrawer" title="Customer Details & Documents (i)">
                <i class="fas fa-info-circle"></i>
                <span style="font-size:0.6rem;font-weight:700;line-height:1;">Info</span>
            </button>
            <button type="button" class="pf-rail-btn" id="btnSessManualSync" title="Sync Chat Now">
                <i class="fas fa-sync-alt"></i>
                <span style="font-size:0.6rem;font-weight:700;line-height:1;">Sync</span>
            </button>
        </nav>

        <!-- SLIDE-OVER DETAILS & DOCUMENTS DRAWER (Triggered by (i) button) -->
        <div class="pf-info-drawer" id="sessionInfoDrawer">
            <div class="card-header d-flex align-items-center justify-content-between py-2 px-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="kpi-icon kpi-blue" style="width:30px;height:30px;font-size:0.85rem;"><i class="fas fa-info"></i></span>
                    <div>
                        <h6 class="font-weight-bold mb-0">Lead Details &amp; Documents</h6>
                        <small class="text-muted" id="sessDrawerSub">-</small>
                    </div>
                </div>
                <button type="button" class="close" id="btnCloseInfoDrawer" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="p-3 border-bottom d-flex flex-wrap gap-2" style="background:#f8faff;">
                <button type="button" class="btn btn-sm btn-gradient-primary flex-fill" id="btnDownloadDetailsTxt">
                    <i class="fas fa-download"></i><span>Download Details (.txt)</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary flex-fill" id="btnDownloadDetailsCsv">
                    <i class="fas fa-file-csv"></i><span>Download CSV</span>
                </button>
            </div>
            <div class="p-3 flex-fill" style="overflow-y:auto;">
                <div class="pf-inset-card p-2 mb-3">
                    <div class="small text-muted">Customer Profile</div>
                    <div class="font-weight-bold" id="sessDrawerCustName">-</div>
                    <div class="small text-muted mono" id="sessDrawerCustContact">-</div>
                </div>
                <div class="row small mb-3">
                    <div class="col-6"><div class="pf-inset-card p-2"><div class="text-muted">Agent</div><div class="font-weight-bold" id="sessDrawerAgent">-</div></div></div>
                    <div class="col-6"><div class="pf-inset-card p-2"><div class="text-muted">Campaign</div><div class="font-weight-bold" id="sessDrawerCamp">-</div></div></div>
                </div>

                <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Submitted Form Details</h6>
                <div class="row mb-3" id="sessDrawerFields"></div>

                <h6 class="small font-weight-bold text-uppercase text-muted mb-2"><i class="fas fa-folder-open mr-1"></i>Uploaded Documents</h6>
                <div class="row" id="sessDrawerDocs"></div>
            </div>
        </div>
    </div>
</div>

<!-- Mark as Completed & Customer Behavior Rating Modal -->
<div class="modal fade" id="sessFinishReviewModal" tabindex="-1" role="dialog" data-backdrop="static">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <div class="d-flex align-items-center" style="gap:0.55rem;">
                    <span class="pf-toast-icon" style="width:32px;height:32px;font-size:0.88rem;background:#059669;"><i class="fas fa-star"></i></span>
                    <div>
                        <h6 class="modal-title font-weight-bold mb-0">Complete Session &amp; Rate Behavior</h6>
                        <small class="text-muted" id="sessRevSubTitle">-</small>
                    </div>
                </div>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <form id="sessFinishReviewForm">
                <div class="modal-body">
                    <div class="pf-inset-card p-3 mb-2">
                        <div class="small font-weight-bold mb-1">1. How was the customer / agent behavior?</div>
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="d-flex" style="gap:0.35rem;" data-star-group="q_behavior"></div>
                            <span class="small font-weight-bold text-primary" id="lbl_q_behavior">5/5</span>
                        </div>
                    </div>
                    <div class="pf-inset-card p-3 mb-3">
                        <div class="small font-weight-bold mb-1">2. How cooperative &amp; smooth was the session?</div>
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="d-flex" style="gap:0.35rem;" data-star-group="q_communication"></div>
                            <span class="small font-weight-bold text-primary" id="lbl_q_communication">5/5</span>
                        </div>
                    </div>
                    <div class="form-group mb-0">
                        <label class="small font-weight-bold text-secondary mb-1" for="sessRevAdminNote">Additional Note for Admin (optional)</label>
                        <textarea class="form-control form-control-sm" id="sessRevAdminNote" rows="2" maxlength="1000" placeholder="Any remark about customer behavior or handling..."></textarea>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-gradient-emerald font-weight-bold" id="sessFinishReviewSubmitBtn">
                        <i class="fas fa-check-circle mr-1"></i><span>Submit &amp; Complete</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Multiple OTP Action Choice Modal (New OTP vs Incorrect OTP Retry) -->
<div class="modal fade" id="sessOtpChoiceModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header py-2" style="background:linear-gradient(135deg,#4f46e5,#2563eb);color:#ffffff;">
                <h5 class="modal-title font-weight-bold mb-0"><i class="fas fa-key mr-2"></i>Next OTP Action</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="pf-inset-card p-2 small mb-3">
                    <div class="text-muted">Previous OTP Collected:</div>
                    <div class="font-weight-bold text-dark" id="sessOtpChoicePrevMeta">-</div>
                </div>

                <div class="vstack gap-2 mb-3">
                    <label class="pf-inset-card p-2 d-flex align-items-start gap-2 mb-0" style="cursor:pointer;">
                        <input type="radio" name="sessOtpActionMode" value="new" id="sessOtpModeNew" checked class="mt-1">
                        <div class="flex-fill min-width-0">
                            <div class="small font-weight-bold text-primary">Request New OTP (2nd / Next Step OTP)</div>
                            <div class="text-muted mb-2" style="font-size:0.74rem;">Sends a brand-new OTP request message to the Agent with the chosen OTP header.</div>
                            <div id="sessOtpNewFieldsWrap">
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    <button type="button" class="btn btn-xs btn-outline-info sess-otp-modal-preset" data-label="Bank Login / Mandate OTP">Bank OTP</button>
                                    <button type="button" class="btn btn-xs btn-outline-primary sess-otp-modal-preset" data-label="Aadhaar eKYC OTP">Aadhaar OTP</button>
                                    <button type="button" class="btn btn-xs btn-outline-dark sess-otp-modal-preset" data-label="eSign / Consent OTP">eSign OTP</button>
                                    <button type="button" class="btn btn-xs btn-outline-secondary sess-otp-modal-preset" data-label="Card / Payment OTP">Card OTP</button>
                                </div>
                                <input type="text" class="form-control form-control-sm" id="sessOtpNewHeaderInput" placeholder="Enter OTP Header (e.g. Bank OTP)...">
                            </div>
                        </div>
                    </label>

                    <label class="pf-inset-card p-2 d-flex align-items-start gap-2 mb-0" style="cursor:pointer;">
                        <input type="radio" name="sessOtpActionMode" value="wrong" id="sessOtpModeWrong" class="mt-1">
                        <div class="flex-fill min-width-0">
                            <div class="small font-weight-bold text-danger">Incorrect OTP — Re-enter Same OTP</div>
                            <div class="text-muted mb-2" style="font-size:0.74rem;">Flags the collected OTP as wrong and asks the Agent to re-enter the exact same OTP header.</div>
                            <div id="sessOtpWrongFieldsWrap" class="d-none">
                                <select class="custom-select custom-select-sm mb-2" id="sessOtpWrongTargetSelect"></select>
                                <input type="text" class="form-control form-control-sm" id="sessOtpWrongReasonInput" value="Incorrect OTP" placeholder="Reason (optional)...">
                            </div>
                        </div>
                    </label>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-gradient-primary font-weight-bold" id="sessOtpChoiceSubmitBtn">
                    <i class="fas fa-paper-plane mr-1"></i><span>Send New OTP Request</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Document Preview Lightbox -->
<div class="modal fade" id="sessDocPreviewModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title font-weight-bold mb-0" id="sessDocModalTitle">Document</h6>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body text-center bg-light">
                <img id="sessDocModalImg" src="" alt="Document" class="img-fluid rounded d-none" style="max-height:70vh;">
                <div id="sessDocModalPdf" class="py-4 d-none">
                    <p class="small text-muted mb-2">PDF or document file.</p>
                    <a id="sessDocModalOpen" href="#" target="_blank" class="btn btn-sm btn-primary">Open File in New Tab</a>
                </div>
            </div>
            <div class="modal-footer py-2">
                <a id="sessDocModalDownload" href="#" download class="btn btn-sm btn-gradient-primary"><i class="fas fa-download"></i><span>Download File</span></a>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-app-compat.js"></script>
<script src="https://www.gstatic.com/firebasejs/10.14.1/firebase-messaging-compat.js"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js?v=<?= (int) @filemtime(__DIR__ . '/shared/js/saas-core.js') ?>"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/web-push.js?v=<?= (int) @filemtime(__DIR__ . '/shared/js/web-push.js') ?>"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/session-workspace.js?v=<?= (int) @filemtime(__DIR__ . '/shared/js/session-workspace.js') ?>"></script>
</body>
</html>
