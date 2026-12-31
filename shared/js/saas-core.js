window.PulseFlow = (function ($) {
    'use strict';

    const basePath = $('meta[name="pf-base"]').attr('content') || '';
    const apiBase = basePath + '/api/v1';
    let csrfToken = $('meta[name="csrf-token"]').attr('content') || '';

    function esc(v) {
        return $('<div>').text(v == null ? '' : String(v)).html();
    }

    function setCsrf(token) {
        if (token) {
            csrfToken = token;
            $('meta[name="csrf-token"]').attr('content', token);
        }
    }

    function api(method, endpoint, data, _retried) {
        const cleanEp = endpoint.replace(/^\/+/, '');
        const isFormData = typeof FormData !== 'undefined' && data instanceof FormData;
        const dfd = $.Deferred();

        $.ajax({
            url: apiBase + '/' + cleanEp,
            method: method,
            cache: false,
            data: isFormData ? data : (method === 'GET' ? data : JSON.stringify(data || {})),
            contentType: isFormData ? false : (method === 'GET' ? undefined : 'application/json; charset=utf-8'),
            processData: !isFormData && method === 'GET',
            headers: { 'X-CSRF-Token': csrfToken }
        }).done(function (res, textStatus, xhr) {
            dfd.resolve(res, textStatus, xhr);
        }).fail(function (xhr) {
            const msg = String(xhr.responseJSON?.message || '');
            if (xhr.status === 401 && cleanEp !== 'auth/login') {
                window.dispatchEvent(new CustomEvent('pf:unauthorized', { detail: { endpoint: cleanEp } }));
                dfd.reject(xhr);
                return;
            }
            if (xhr.status === 403 && !_retried && msg.toLowerCase().includes('csrf') && cleanEp !== 'auth/login') {
                $.ajax({ url: apiBase + '/auth/me', method: 'GET' })
                    .done(meRes => {
                        if (meRes && meRes.csrf_token) {
                            setCsrf(meRes.csrf_token);
                            api(method, cleanEp, data, true).done((r, t, x) => dfd.resolve(r, t, x)).fail(x2 => dfd.reject(x2));
                        } else {
                            dfd.reject(xhr);
                        }
                    })
                    .fail(() => {
                        window.dispatchEvent(new CustomEvent('pf:unauthorized', { detail: { endpoint: cleanEp } }));
                        dfd.reject(xhr);
                    });
                return;
            }
            dfd.reject(xhr);
        });

        return dfd.promise();
    }

    function exportCsv(filename, headers, rows) {
        const escapeCell = (v) => {
            const s = String(v == null ? '' : v);
            return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
        };
        const csvLines = [headers.map(escapeCell).join(',')];
        (rows || []).forEach(r => csvLines.push(r.map(escapeCell).join(',')));
        const blob = new Blob(['\uFEFF' + csvLines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function toast(msg, type, title) {
        const tone = ['error', 'warning', 'info', 'success'].includes(type) ? type : 'success';
        const cfgMap = {
            success: { icon: 'fas fa-check', title: 'Success', cls: 'pf-toast-success', titleCls: 'text-success' },
            error:   { icon: 'fas fa-times', title: 'Action Failed', cls: 'pf-toast-error', titleCls: 'text-danger' },
            warning: { icon: 'fas fa-exclamation', title: 'Attention', cls: 'pf-toast-warning', titleCls: 'text-warning' },
            info:    { icon: 'fas fa-bell', title: 'Notification', cls: 'pf-toast-info', titleCls: 'text-primary' }
        };
        const cfg = cfgMap[tone];
        const heading = title ? String(title) : cfg.title;
        const id = 'pf_t_' + Date.now() + '_' + Math.floor(Math.random() * 999);
        const $wrap = $('#toastContainer');
        if ($wrap.children('.pf-toast').length >= 5) {
            $wrap.children('.pf-toast').first().remove();
        }
        const $el = $(`
            <div id="${id}" class="toast pf-toast ${cfg.cls}" role="alert" data-delay="3600">
                <div class="d-flex align-items-start px-3 py-2" style="gap:0.72rem;">
                    <span class="pf-toast-icon mt-1"><i class="${cfg.icon}"></i></span>
                    <div class="toast-body p-0 flex-fill min-width-0">
                        <div class="font-weight-bold small ${cfg.titleCls}" style="line-height:1.25;">${esc(heading)}</div>
                        <div class="small text-dark mt-1" style="line-height:1.35;word-break:break-word;">${esc(msg)}</div>
                    </div>
                    <button type="button" class="close ml-1 mt-0" data-dismiss="toast" aria-label="Close" style="font-size:1.15rem;line-height:1;">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="pf-toast-bar"></div>
            </div>
        `);
        $wrap.append($el);
        $el.on('hidden.bs.toast', () => $el.remove());
        $el.toast('show');
    }

    function confirmDialog(opts) {
        const cfg = opts || {};
        const dfd = $.Deferred();
        if (!$('#pfGlobalConfirmModal').length) {
            $('body').append(`
                <div class="modal fade" id="pfGlobalConfirmModal" tabindex="-1" role="dialog">
                    <div class="modal-dialog modal-dialog-centered modal-sm" role="document">
                        <form class="modal-content" id="pfConfirmForm">
                            <div class="modal-header py-2">
                                <div class="d-flex align-items-center" style="gap:0.55rem;">
                                    <span id="pfConfirmToneIcon" class="pf-toast-icon" style="width:28px;height:28px;font-size:0.8rem;background:#4f46e5;"><i class="fas fa-question"></i></span>
                                    <h6 class="modal-title font-weight-bold mb-0" id="pfConfirmTitle">Confirm</h6>
                                </div>
                                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                            </div>
                            <div class="modal-body">
                                <p class="small text-secondary mb-2" id="pfConfirmMsg"></p>
                                <div id="pfConfirmInputWrap" class="d-none">
                                    <label class="small font-weight-bold mb-1" id="pfConfirmInputLabel">Note</label>
                                    <input type="text" class="form-control form-control-sm" id="pfConfirmInput">
                                </div>
                            </div>
                            <div class="modal-footer py-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal" id="pfConfirmCancelBtn">Cancel</button>
                                <button type="submit" class="btn btn-sm btn-gradient-primary" id="pfConfirmOkBtn">Confirm</button>
                            </div>
                        </form>
                    </div>
                </div>
            `);
        }

        const $modal = $('#pfGlobalConfirmModal');
        $('#pfConfirmTitle').text(cfg.title || 'Confirm Action');
        $('#pfConfirmMsg').text(cfg.message || 'Proceed with this action?');

        const iconMap = {
            danger:  { bg: '#e11d48', cls: 'fas fa-exclamation-triangle' },
            emerald: { bg: '#059669', cls: 'fas fa-check' },
            primary: { bg: '#4f46e5', cls: 'fas fa-question' }
        };
        const ic = iconMap[cfg.tone] || iconMap.primary;
        $('#pfConfirmToneIcon').css('background', ic.bg).html(`<i class="${ic.cls}"></i>`);

        const showInput = Boolean(cfg.showInput);
        $('#pfConfirmInputWrap').toggleClass('d-none', !showInput);
        $('#pfConfirmInputLabel').text(cfg.inputLabel || 'Reason / Reference');
        $('#pfConfirmInput')
            .val(cfg.defaultValue || '')
            .attr('placeholder', cfg.placeholder || '')
            .prop('required', Boolean(cfg.requireInput));

        const okClass = cfg.tone === 'danger'
            ? 'btn-danger'
            : (cfg.tone === 'emerald' ? 'btn-gradient-emerald' : 'btn-gradient-primary');
        $('#pfConfirmOkBtn')
            .attr('class', 'btn btn-sm ' + okClass)
            .text(cfg.confirmText || 'Confirm');

        let resolved = false;
        $('#pfConfirmForm').off('submit').on('submit', function (e) {
            e.preventDefault();
            const val = showInput ? ($('#pfConfirmInput').val() || '').trim() : '';
            if (cfg.requireInput && !val) {
                toast('Please enter the required value.', 'warning');
                return;
            }
            resolved = true;
            $modal.modal('hide');
            dfd.resolve(val);
        });

        $modal.off('hidden.bs.modal.pfconfirm').on('hidden.bs.modal.pfconfirm', function () {
            if (!resolved) {
                dfd.reject();
            }
        });

        $modal.modal('show');
        if (showInput) {
            setTimeout(() => document.getElementById('pfConfirmInput')?.focus(), 180);
        }
        return dfd.promise();
    }

    // Tactile click micro-feedback + automatic form submit busy spinner
    $(document).on('click', '.btn', function () {
        const $btn = $(this);
        $btn.addClass('pf-btn-clicked');
        setTimeout(() => $btn.removeClass('pf-btn-clicked'), 160);
    });

    $(document).on('submit', 'form', function () {
        const $form = $(this);
        if ($form.attr('id') === 'pfConfirmForm' || $form.attr('data-no-busy') === '1') return;
        const $btn = $form.find('button[type="submit"]:visible').first();
        if (!$btn.length || $btn.data('pfBusy')) return;
        const origHtml = $btn.html();
        const origDisabled = $btn.prop('disabled');
        const compactBusy = String($btn.attr('data-compact-busy') || '') === '1';
        $btn.data('pfBusy', true)
            .prop('disabled', true)
            .html(compactBusy
                ? '<i class="fas fa-spinner fa-spin"></i>'
                : '<i class="fas fa-spinner fa-spin"></i><span>Processing...</span>');

        const restore = () => {
            if (!$btn.data('pfBusy')) return;
            $btn.data('pfBusy', false).prop('disabled', origDisabled).html(origHtml);
        };
        setTimeout(() => {
            if ($.active > 0) {
                $(document).one('ajaxStop.pfsubmit', restore);
                setTimeout(restore, 10000);
            } else {
                setTimeout(restore, 180);
            }
        }, 40);
    });

    function avatar(name, role) {
        const clean = String(name || 'User').trim();
        let imgName = 'avatar-agent.png';
        if (role === 'super_admin' || role === 'admin') {
            imgName = 'avatar-admin.png';
        } else if (role === 'backend_manager' || role === 'manager') {
            imgName = 'avatar-manager.png';
        }
        return `<img src="${esc(basePath)}/assets/img/${imgName}" alt="${esc(clean)}" width="30" height="30" class="rounded-circle border flex-shrink-0" style="object-fit:cover;background:#eef2ff;">`;
    }

    function statusBadge(status) {
        const map = {
            'published': 'pf-pill-green',
            'active': 'pf-pill-green',
            'Approved': 'pf-pill-green',
            'approved': 'pf-pill-indigo',
            'Completed': 'pf-pill-green',
            'Processing Completed': 'pf-pill-green',
            'Verification Successful': 'pf-pill-green',
            'verified': 'pf-pill-green',
            'paid': 'pf-pill-green',
            'online': 'pf-pill-green',
            'public': 'pf-pill-green',

            'Assigned': 'pf-pill-indigo',
            'Processing': 'pf-pill-teal',
            'In Progress': 'pf-pill-teal',

            'Queued': 'pf-pill-sky',
            'Submitted': 'pf-pill-sky',
            'submitted': 'pf-pill-sky',

            'Pending Admin Review': 'pf-pill-amber',
            'In Review': 'pf-pill-amber',
            'OTP Required': 'pf-pill-amber',
            'Documents Required': 'pf-pill-amber',
            'Verification Pending': 'pf-pill-amber',
            'take_break': 'pf-pill-amber',
            'Re-Verify': 'pf-pill-amber',
            'reverify': 'pf-pill-amber',
            'open': 'pf-pill-rose',
            'paused': 'pf-pill-amber',
            'pending': 'pf-pill-amber',
            'busy': 'pf-pill-amber',
            'need_approval': 'pf-pill-amber',

            'Rejected': 'pf-pill-red',
            'Verification Failed': 'pf-pill-red',
            'wrong_otp': 'pf-pill-red',
            'rejected': 'pf-pill-red',
            'suspended': 'pf-pill-red',

            'New': 'pf-pill-slate',
            'Draft': 'pf-pill-slate',
            'On Hold': 'pf-pill-slate',
            'closed': 'pf-pill-slate',
            'draft': 'pf-pill-slate',
            'inactive': 'pf-pill-slate',
            'expired': 'pf-pill-slate',
            'offline': 'pf-pill-slate',
            'private': 'pf-pill-slate'
        };
        const cls = map[status] || 'pf-pill-slate';
        return `<span class="badge badge-status ${cls}">${esc(status)}</span>`;
    }

    function money(val) {
        return Number(val || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function renderDynamicFormValues(fields, values, docs, docUrlBase) {
        const docMap = {};
        (docs || []).forEach(d => { docMap[d.field_key] = d; });

        if (!fields || fields.length === 0) {
            return '<div class="col-12 text-muted small">No custom fields configured.</div>';
        }

        return fields.map(f => {
            const key = f.field_key;
            if (f.field_type === 'file') {
                const d = docMap[key];
                if (!d) {
                    return `<div class="col-md-6 mb-2"><div class="pf-inset-card p-2 small"><div class="text-muted">${esc(f.label)}</div><div>Not uploaded</div></div></div>`;
                }
                const url = `${docUrlBase}/${d.id}`;
                return `<div class="col-md-6 mb-2">
                    <div class="pf-inset-card p-2 small d-flex justify-content-between align-items-center">
                        <div class="min-width-0 mr-2">
                            <div class="text-muted">${esc(f.label)}</div>
                            <div class="font-weight-bold text-truncate">${esc(d.original_name)}</div>
                        </div>
                        <a href="${esc(url)}" target="_blank" rel="noopener" class="btn btn-xs btn-outline-primary flex-shrink-0">View</a>
                    </div>
                </div>`;
            }
            const val = values && values[key] !== undefined && values[key] !== '' ? values[key] : '-';
            return `<div class="col-md-6 mb-2">
                <div class="pf-inset-card p-2 small">
                    <div class="text-muted">${esc(f.label)}</div>
                    <div class="font-weight-bold text-break">${esc(val)}</div>
                </div>
            </div>`;
        }).join('');
    }

    $(document).on('hide.bs.modal', '.modal', function () {
        if (document.activeElement && this.contains(document.activeElement) && typeof document.activeElement.blur === 'function') {
            document.activeElement.blur();
        }
    });

    function startApplicationSessionFlow(appId, label, onDone) {
        const id = Number(appId);
        if (!id) return;
        confirmDialog({
            title: 'Start Application Session?',
            message: `Are you sure you want to start processing ${label || ('Application #' + id)}? A dedicated session tab with timer, live chat & OTP console will open.`,
            tone: 'emerald',
            confirmText: 'Yes, Start Application'
        }).done(() => {
            const sessionWin = window.open('about:blank', '_blank');
            if (sessionWin && sessionWin.document) {
                sessionWin.document.write(
                    '<!doctype html><html><body style="font-family:Inter,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:#eef2fb;color:#1e1b4b;">' +
                    '<div style="text-align:center;"><h3>Starting Application Session...</h3><p style="color:#64748b;">Preparing live chat &amp; timer...</p></div></body></html>'
                );
            }
            api('POST', `applications/${id}/start-session`, {}).done(res => {
                const targetUrl = `${basePath}/session.php?app_id=${id}`;
                const onMsg = (ev) => {
                    if (ev && ev.data && ev.data.type === 'pf_session_completed' && Number(ev.data.appId) === id) {
                        window.removeEventListener('message', onMsg);
                        if (typeof onDone === 'function') onDone(null);
                        toast('Processing session completed and feedback saved.', 'success', 'Session Completed');
                    }
                };
                window.addEventListener('message', onMsg);
                if (sessionWin && !sessionWin.closed) {
                    sessionWin.location.href = targetUrl;
                    toast('Application session opened in new tab.', 'success', 'Session Started');
                } else {
                    window.location.href = targetUrl;
                }
                if (typeof onDone === 'function') onDone(res.application);
            }).fail(xhr => {
                if (sessionWin && !sessionWin.closed) sessionWin.close();
                toast(xhr.responseJSON?.message || 'Unable to start application session.', 'error');
            });
        });
    }

    function formatDuration(sec) {
        const s = Math.max(0, Math.round(Number(sec || 0)));
        if (s < 60) return `${s}s`;
        const m = Math.floor(s / 60);
        if (m < 60) return `${m}m ${s % 60}s`;
        const h = Math.floor(m / 60);
        if (h < 24) return `${h}h ${m % 60}m`;
        const d = Math.floor(h / 24);
        return `${d}d ${h % 24}h`;
    }

    function openCompletionOutcomeDialog(opts) {
        const cfg = opts || {};
        const id = Number(cfg.appId || 0);
        if (!id) return;
        if (!$('#pfCompletionOutcomeModal').length) {
            $('body').append(`
                <div class="modal fade" id="pfCompletionOutcomeModal" tabindex="-1" role="dialog">
                    <div class="modal-dialog modal-dialog-centered" role="document">
                        <div class="modal-content">
                            <div class="modal-header py-2">
                                <div class="d-flex align-items-center" style="gap:0.6rem;">
                                    <span class="pf-toast-icon" style="width:32px;height:32px;font-size:0.88rem;background:#4f46e5;"><i class="fas fa-check-double"></i></span>
                                    <div>
                                        <h6 class="modal-title font-weight-bold mb-0">Complete Application</h6>
                                        <small class="text-muted" id="pfCompSubtitle">-</small>
                                    </div>
                                </div>
                                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                            </div>
                            <div class="modal-body">
                                <div class="form-group mb-3">
                                    <label class="small font-weight-bold text-secondary mb-1" for="pfCompNoteInput">Completion Remark (optional)</label>
                                    <input type="text" class="form-control form-control-sm" id="pfCompNoteInput" placeholder="e.g. Verified documents & OTP">
                                </div>
                                <div class="row">
                                    <div class="col-sm-6 mb-2 mb-sm-0">
                                        <button type="button" class="btn btn-primary btn-block flex-column py-3 h-100" id="pfCompVerifiedBtn">
                                            <div class="d-flex align-items-center gap-2">
                                                <i class="fas fa-shield-alt"></i>
                                                <span class="font-weight-bold">Verified</span>
                                                <span class="badge badge-light text-primary d-none" id="pfCompDefVerified">Campaign Default</span>
                                            </div>
                                            <small class="text-white-50 font-weight-normal mt-1">Verify lead without wallet credit</small>
                                        </button>
                                    </div>
                                    <div class="col-sm-6">
                                        <button type="button" class="btn btn-gradient-emerald btn-block flex-column py-3 h-100" id="pfCompCreditedBtn">
                                            <div class="d-flex align-items-center gap-2">
                                                <i class="fas fa-coins"></i>
                                                <span class="font-weight-bold">Credited</span>
                                                <span class="badge badge-light text-success d-none" id="pfCompDefCredited">Campaign Default</span>
                                            </div>
                                            <small class="text-white-50 font-weight-normal mt-1" id="pfCompCreditSub">Verify &amp; credit commission</small>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer py-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-dismiss="modal">Cancel</button>
                            </div>
                        </div>
                    </div>
                </div>
            `);
        }

        const mode = cfg.completionMode === 'verify_only' ? 'verify_only' : 'verify_and_credit';
        $('#pfCompSubtitle').text(`${cfg.appUid || ('#' + id)} • ${cfg.campaignTitle || ''} (${cfg.customerName || ''})`);
        $('#pfCompNoteInput').val('');
        $('#pfCompDefVerified').toggleClass('d-none', mode !== 'verify_only');
        $('#pfCompDefCredited').toggleClass('d-none', mode !== 'verify_and_credit');
        $('#pfCompCreditSub').text(
            cfg.canCredited === false
                ? 'Requires Appr+Credit permission'
                : `Verify & credit ${money(cfg.commission || 0)}`
        );
        $('#pfCompVerifiedBtn').prop('disabled', cfg.canVerified === false);
        $('#pfCompCreditedBtn').prop('disabled', cfg.canCredited === false);

        const submitOutcome = (outcome) => {
            const note = ($('#pfCompNoteInput').val() || '').trim();
            $('#pfCompVerifiedBtn, #pfCompCreditedBtn').prop('disabled', true);
            api('POST', `applications/${id}/complete-outcome`, {
                outcome,
                note,
                lock_version: Number(cfg.lockVersion || 1)
            }).done(res => {
                $('#pfCompletionOutcomeModal').modal('hide');
                toast(
                    outcome === 'credited'
                        ? 'Marked Credited! Commission credited to agent wallet.'
                        : 'Marked Verified! Agent notified.',
                    'success',
                    outcome === 'credited' ? 'Credited' : 'Verified'
                );
                if (typeof cfg.onDone === 'function') cfg.onDone(res.application);
            }).fail(xhr => {
                $('#pfCompVerifiedBtn').prop('disabled', cfg.canVerified === false);
                $('#pfCompCreditedBtn').prop('disabled', cfg.canCredited === false);
                toast(xhr.responseJSON?.message || 'Unable to complete application.', 'error');
            });
        };

        $('#pfCompVerifiedBtn').off('click').on('click', () => submitOutcome('verified'));
        $('#pfCompCreditedBtn').off('click').on('click', () => submitOutcome('credited'));
        $('#pfCompletionOutcomeModal').modal('show');
    }

    return {
        esc,
        setCsrf,
        api,
        exportCsv,
        toast,
        confirmDialog,
        startApplicationSessionFlow,
        openCompletionOutcomeDialog,
        formatDuration,
        avatar,
        statusBadge,
        money,
        renderDynamicFormValues,
        basePath,
        baseUrl: basePath,
        apiBase
    };
})(jQuery);
