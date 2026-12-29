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

    function toast(msg, type) {
        const iconMap = {
            error: 'fas fa-exclamation-circle text-danger',
            warning: 'fas fa-exclamation-triangle text-warning',
            success: 'fas fa-check-circle text-success'
        };
        const icon = iconMap[type] || iconMap.success;
        const id = 'pf_t_' + Date.now() + '_' + Math.floor(Math.random() * 999);
        const $wrap = $('#toastContainer');
        const $el = $(`
            <div id="${id}" class="toast pf-toast bg-white text-dark border" role="alert" data-delay="3400">
                <div class="d-flex align-items-center px-3 py-2">
                    <i class="${icon} mr-2"></i>
                    <div class="toast-body p-0 small font-weight-bold flex-fill">${esc(msg)}</div>
                    <button type="button" class="close ml-2" data-dismiss="toast" aria-label="Close" style="font-size:1.1rem;line-height:1;">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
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
                                <h6 class="modal-title font-weight-bold mb-0" id="pfConfirmTitle">Confirm</h6>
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

    return {
        esc,
        setCsrf,
        api,
        exportCsv,
        toast,
        confirmDialog,
        avatar,
        statusBadge,
        money,
        renderDynamicFormValues,
        apiBase
    };
})(jQuery);
