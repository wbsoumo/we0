<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/config/env.php';
require_once __DIR__ . '/backend/core/Security.php';

$csrf = Security::getCsrfToken();
$token = trim((string) ($_GET['token'] ?? ''));
$appId = isset($_GET['app_id']) && ctype_digit((string) $_GET['app_id']) ? (int) $_GET['app_id'] : 0;
$basePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/review.php'))), '/');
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
    <meta name="pf-review-token" content="<?= Security::e($token) ?>">
    <meta name="pf-app-id" content="<?= (int) $appId ?>">
    <title>Session Review &amp; Feedback • PulseFlow</title>
    <link rel="icon" type="image/png" href="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css?v=<?= (int) @filemtime(__DIR__ . '/shared/css/saas.css') ?>">
    <style>
        .rv-star-group { display: inline-flex; gap: 0.35rem; align-items: center; }
        .rv-star-btn {
            border: 1px solid #e2e8f0; background: #fff; color: #cbd5e1;
            width: 38px; height: 38px; border-radius: 10px; font-size: 1.05rem;
            display: inline-flex; align-items: center; justify-content: center;
            cursor: pointer; transition: all .15s ease;
        }
        .rv-star-btn.active { background: #fef3c7; border-color: #f59e0b; color: #f59e0b; }
        .rv-star-btn:hover { transform: translateY(-1px); border-color: #f59e0b; }
        .rv-q-card { border: 1px solid #e2e8f0; border-radius: 12px; padding: 0.85rem 1rem; background: #f8fafc; }
    </style>
</head>
<body class="saas-bg py-4">
<div id="toastContainer"></div>

<div class="container" style="max-width:720px;">
    <div class="card card-outline card-primary shadow-sm">
        <div class="card-header d-flex align-items-center justify-content-between py-3">
            <div class="d-flex align-items-center gap-2">
                <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow" width="34" height="34" class="rounded">
                <div>
                    <h5 class="font-weight-bold mb-0">Session Experience Review</h5>
                    <small class="text-muted">Rate the agent/operator &amp; share feedback with Admin</small>
                </div>
            </div>
            <span class="badge badge-primary mono px-2 py-1" id="rvAppUidBadge">...</span>
        </div>

        <div class="card-body">
            <div id="rvLoading" class="text-center py-5 text-muted">
                <i class="fas fa-spinner fa-spin fa-2x text-primary mb-2"></i>
                <div>Loading review form...</div>
            </div>

            <div id="rvErrorBox" class="alert alert-danger d-none mb-0"></div>

            <div id="rvFormWrap" class="d-none">
                <div class="pf-inset-card p-3 mb-3">
                    <div class="row small">
                        <div class="col-sm-6 mb-2 mb-sm-0">
                            <div class="text-muted">Campaign</div>
                            <div class="font-weight-bold" id="rvCampTitle">-</div>
                        </div>
                        <div class="col-sm-6">
                            <div class="text-muted">Customer</div>
                            <div class="font-weight-bold" id="rvCustomer">-</div>
                        </div>
                        <div class="col-sm-6 mt-2">
                            <div class="text-muted">Manager / Operator</div>
                            <div class="font-weight-bold text-primary" id="rvManagerName">-</div>
                        </div>
                        <div class="col-sm-6 mt-2">
                            <div class="text-muted">Field Agent</div>
                            <div class="font-weight-bold text-success" id="rvAgentName">-</div>
                        </div>
                    </div>
                </div>

                <div id="rvSuccessBanner" class="alert alert-success d-none mb-3">
                    <i class="fas fa-check-circle mr-1"></i>
                    <strong>Thank you!</strong> Your review and survey responses have been saved for Admin reports.
                </div>

                <form id="reviewSubmitForm">
                    <div class="rv-q-card mb-3 bg-white border-primary">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="font-weight-bold">Overall Rating (1 to 5 Stars)</div>
                                <small class="text-muted">How satisfied are you with this session overall?</small>
                            </div>
                            <div class="rv-star-group" data-field="overall_rating"></div>
                        </div>
                    </div>

                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Quick Survey Questions</h6>

                    <div class="rv-q-card mb-2">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="font-weight-bold small">1. How was the behavior &amp; politeness?</div>
                                <small class="text-muted">Respectful tone and helpful attitude</small>
                            </div>
                            <div class="rv-star-group" data-field="q_behavior"></div>
                        </div>
                    </div>

                    <div class="rv-q-card mb-2">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="font-weight-bold small">2. How professional was the handling?</div>
                                <small class="text-muted">Accurate verification and clear workflow</small>
                            </div>
                            <div class="rv-star-group" data-field="q_professionalism"></div>
                        </div>
                    </div>

                    <div class="rv-q-card mb-2">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="font-weight-bold small">3. How clear was the communication?</div>
                                <small class="text-muted">Clear instructions during chat &amp; OTP</small>
                            </div>
                            <div class="rv-star-group" data-field="q_communication"></div>
                        </div>
                    </div>

                    <div class="rv-q-card mb-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="font-weight-bold small">4. How responsive &amp; fast was the support?</div>
                                <small class="text-muted">Timely replies and quick completion</small>
                            </div>
                            <div class="rv-star-group" data-field="q_speed"></div>
                        </div>
                    </div>

                    <div class="form-group mb-3">
                        <label class="small font-weight-bold text-secondary mb-1" for="rvAdminMsg">Additional Message for Admin (Optional)</label>
                        <textarea class="form-control" id="rvAdminMsg" rows="3" maxlength="1500" placeholder="Share any extra remarks, appreciation, or issues for the Admin team..."></textarea>
                    </div>

                    <button type="submit" class="btn btn-gradient-primary btn-block font-weight-bold py-2" id="rvSubmitBtn">
                        <i class="fas fa-star mr-1"></i><span>Submit Review</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="<?= Security::e($basePath) ?>/shared/js/saas-core.js?v=<?= (int) @filemtime(__DIR__ . '/shared/js/saas-core.js') ?>"></script>
<script>
(function ($) {
    const token = $('meta[name="pf-review-token"]').attr('content') || '';
    const appId = Number($('meta[name="pf-app-id"]').attr('content') || 0);
    const scores = { overall_rating: 5, q_behavior: 5, q_professionalism: 5, q_communication: 5, q_speed: 5 };

    function renderStarGroups() {
        $('.rv-star-group').each(function () {
            const field = $(this).data('field');
            const cur = Number(scores[field] || 5);
            let html = '';
            for (let i = 1; i <= 5; i++) {
                html += `<button type="button" class="rv-star-btn ${i <= cur ? 'active' : ''}" data-field="${field}" data-val="${i}" title="${i} star${i > 1 ? 's' : ''}"><i class="fas fa-star"></i></button>`;
            }
            html += `<span class="small font-weight-bold text-dark ml-1">${cur}/5</span>`;
            $(this).html(html);
        });
    }

    $(document).on('click', '.rv-star-btn', function () {
        const field = $(this).data('field');
        const val = Number($(this).data('val'));
        scores[field] = val;
        renderStarGroups();
    });

    function showError(msg) {
        $('#rvLoading').addClass('d-none');
        $('#rvErrorBox').removeClass('d-none').text(msg);
    }

    if (!token && !appId) {
        showError('Invalid or missing review link.');
        return;
    }

    const loadUrl = token
        ? `reviews/token/${encodeURIComponent(token)}`
        : `applications/${appId}`;

    PF.api('GET', loadUrl).done(res => {
        const app = res.application || {};
        $('#rvLoading').addClass('d-none');
        $('#rvFormWrap').removeClass('d-none');
        $('#rvAppUidBadge').text(app.app_uid || ('APP #' + app.id));
        $('#rvCampTitle').text(app.campaign_title || '-');
        $('#rvCustomer').text(app.customer_name || '-');
        $('#rvManagerName').text(app.manager_name || 'Assigned Manager');
        $('#rvAgentName').text((app.agent_name || 'Field Agent') + (app.agent_code ? ` (${app.agent_code})` : ''));

        const existing = res.reviews && res.reviews[0] ? res.reviews[0] : (app.my_review || null);
        if (existing) {
            scores.overall_rating = Number(existing.overall_rating || 5);
            scores.q_behavior = Number(existing.q_behavior || 5);
            scores.q_professionalism = Number(existing.q_professionalism || 5);
            scores.q_communication = Number(existing.q_communication || 5);
            scores.q_speed = Number(existing.q_speed || 5);
            $('#rvAdminMsg').val(existing.admin_message || '');
            $('#rvSuccessBanner').removeClass('d-none');
            $('#rvSubmitBtn span').text('Update Submitted Review');
        }
        renderStarGroups();
    }).fail(xhr => {
        showError(xhr.responseJSON?.message || 'Unable to load review page.');
    });

    $('#reviewSubmitForm').on('submit', function (e) {
        e.preventDefault();
        const postUrl = token
            ? `reviews/token/${encodeURIComponent(token)}`
            : `applications/${appId}/review`;
        const payload = Object.assign({}, scores, {
            admin_message: ($('#rvAdminMsg').val() || '').trim()
        });
        $('#rvSubmitBtn').prop('disabled', true);
        PF.api('POST', postUrl, payload).done(() => {
            $('#rvSuccessBanner').removeClass('d-none');
            $('#rvSubmitBtn').prop('disabled', false);
            $('#rvSubmitBtn span').text('Review Saved ✓');
            PF.toast('Review saved successfully!', 'success', 'Thank You');
        }).fail(xhr => {
            $('#rvSubmitBtn').prop('disabled', false);
            PF.toast(xhr.responseJSON?.message || 'Failed to save review.', 'error');
        });
    });
})(jQuery);
</script>
</body>
</html>
