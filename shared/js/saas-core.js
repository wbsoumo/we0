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

    function api(method, endpoint, data) {
        const isFormData = typeof FormData !== 'undefined' && data instanceof FormData;
        return $.ajax({
            url: apiBase + '/' + endpoint.replace(/^\/+/, ''),
            method: method,
            data: isFormData ? data : (method === 'GET' ? data : JSON.stringify(data || {})),
            contentType: isFormData ? false : (method === 'GET' ? undefined : 'application/json; charset=utf-8'),
            processData: !isFormData && method === 'GET',
            headers: { 'X-CSRF-Token': csrfToken }
        });
    }

    function toast(msg, type) {
        const iconMap = {
            error: 'bi-exclamation-octagon-fill text-danger',
            warning: 'bi-exclamation-triangle-fill text-warning',
            success: 'bi-check-circle-fill text-success'
        };
        const icon = iconMap[type] || iconMap.success;
        const id = 'pf_t_' + Date.now() + '_' + Math.floor(Math.random() * 999);
        const $wrap = $('#toastContainer');
        $wrap.append(
            `<div id="${id}" class="toast pf-toast bg-white text-dark border" role="alert">
                <div class="d-flex align-items-center px-3 py-2 gap-2">
                    <i class="bi ${icon} fs-6"></i>
                    <div class="toast-body p-0 small fw-medium flex-grow-1">${esc(msg)}</div>
                    <button type="button" class="btn-close btn-sm ms-2" data-bs-dismiss="toast"></button>
                </div>
            </div>`
        );
        const el = document.getElementById(id);
        const t = new bootstrap.Toast(el, { delay: 3400 });
        el.addEventListener('hidden.bs.toast', () => el.remove());
        t.show();
    }

    function confirmDialog(opts) {
        const cfg = opts || {};
        const dfd = $.Deferred();
        if (!$('#pfGlobalConfirmModal').length) {
            $('body').append(`
                <div class="modal fade" id="pfGlobalConfirmModal" tabindex="-1">
                    <div class="modal-dialog modal-dialog-centered modal-sm">
                        <form class="modal-content" id="pfConfirmForm">
                            <div class="modal-header py-2">
                                <h6 class="modal-title fw-bold mb-0" id="pfConfirmTitle">Confirm</h6>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <p class="small text-secondary mb-2" id="pfConfirmMsg"></p>
                                <div id="pfConfirmInputWrap" class="d-none">
                                    <label class="form-label small fw-semibold mb-1" id="pfConfirmInputLabel">Note</label>
                                    <input type="text" class="form-control form-control-sm" id="pfConfirmInput">
                                </div>
                            </div>
                            <div class="modal-footer py-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal" id="pfConfirmCancelBtn">Cancel</button>
                                <button type="submit" class="btn btn-sm btn-gradient-primary" id="pfConfirmOkBtn">Confirm</button>
                            </div>
                        </form>
                    </div>
                </div>
            `);
        }

        const modalEl = document.getElementById('pfGlobalConfirmModal');
        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
        $('#pfConfirmTitle').text(cfg.title || 'Confirm Action');
        $('#pfConfirmMsg').text(cfg.message || 'Proceed with this action?');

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
            bsModal.hide();
            dfd.resolve(val);
        });

        $(modalEl).off('hidden.bs.modal.pfconfirm').on('hidden.bs.modal.pfconfirm', function () {
            if (!resolved) {
                dfd.reject();
            }
        });

        bsModal.show();
        if (showInput) {
            setTimeout(() => document.getElementById('pfConfirmInput')?.focus(), 180);
        }
        return dfd.promise();
    }

    function avatar(name) {
        const clean = String(name || '?').trim();
        const parts = clean.split(/\s+/).filter(Boolean);
        const initials = parts.length >= 2
            ? (parts[0][0] + parts[1][0]).toUpperCase()
            : clean.slice(0, 2).toUpperCase();
        return `<span class="pf-avatar">${esc(initials || '?')}</span>`;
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
            'Processing': 'pf-pill-indigo',

            'Queued': 'pf-pill-sky',
            'Submitted': 'pf-pill-sky',
            'submitted': 'pf-pill-sky',

            'Pending Admin Review': 'pf-pill-amber',
            'In Review': 'pf-pill-amber',
            'OTP Required': 'pf-pill-amber',
            'Documents Required': 'pf-pill-amber',
            'Verification Pending': 'pf-pill-amber',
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
            return '<div class="text-muted small">No custom fields configured.</div>';
        }

        return fields.map(f => {
            const key = f.field_key;
            if (f.field_type === 'file') {
                const d = docMap[key];
                if (!d) {
                    return `<div class="col-md-6"><div class="pf-inset-card p-2 small"><div class="text-muted">${esc(f.label)}</div><div>Not uploaded</div></div></div>`;
                }
                const url = `${docUrlBase}/${d.id}`;
                return `<div class="col-md-6">
                    <div class="pf-inset-card p-2 small d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted">${esc(f.label)}</div>
                            <div class="fw-semibold text-truncate" style="max-width:170px;">${esc(d.original_name)}</div>
                        </div>
                        <a href="${esc(url)}" target="_blank" rel="noopener" class="btn btn-xs btn-outline-primary">View</a>
                    </div>
                </div>`;
            }
            const val = values && values[key] !== undefined && values[key] !== '' ? values[key] : '-';
            return `<div class="col-md-6">
                <div class="pf-inset-card p-2 small">
                    <div class="text-muted">${esc(f.label)}</div>
                    <div class="fw-semibold text-break">${esc(val)}</div>
                </div>
            </div>`;
        }).join('');
    }

    $(document).on('hide.bs.modal', '.modal', function () {
        if (document.activeElement && this.contains(document.activeElement) && typeof document.activeElement.blur === 'function') {
            document.activeElement.blur();
        }
    });

    return {
        esc,
        setCsrf,
        api,
        toast,
        confirmDialog,
        avatar,
        statusBadge,
        money,
        renderDynamicFormValues,
        apiBase
    };
})(jQuery);
