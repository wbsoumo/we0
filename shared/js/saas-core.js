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
        const bg = type === 'error' ? 'text-bg-danger' : (type === 'warning' ? 'text-bg-warning' : 'text-bg-success');
        const id = 'pf_t_' + Date.now() + '_' + Math.floor(Math.random() * 999);
        const $wrap = $('#toastContainer');
        $wrap.append(
            `<div id="${id}" class="toast align-items-center ${bg} border-0" role="alert">
                <div class="d-flex">
                    <div class="toast-body small">${esc(msg)}</div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            </div>`
        );
        const el = document.getElementById(id);
        const t = new bootstrap.Toast(el, { delay: 3200 });
        el.addEventListener('hidden.bs.toast', () => el.remove());
        t.show();
    }

    function statusBadge(status) {
        const map = {
            'published': 'text-bg-success',
            'active': 'text-bg-success',
            'Approved': 'text-bg-success',
            'Completed': 'text-bg-success',
            'Processing Completed': 'text-bg-success',
            'Verification Successful': 'text-bg-success',
            'verified': 'text-bg-success',
            'paid': 'text-bg-success',
            'New': 'text-bg-secondary',
            'Draft': 'text-bg-secondary',
            'Queued': 'text-bg-info',
            'Submitted': 'text-bg-info',
            'submitted': 'text-bg-info',
            'Assigned': 'text-bg-primary',
            'Processing': 'text-bg-primary',
            'Pending Admin Review': 'text-bg-warning',
            'In Review': 'text-bg-warning',
            'OTP Required': 'text-bg-warning',
            'Documents Required': 'text-bg-warning',
            'Verification Pending': 'text-bg-warning',
            'On Hold': 'text-bg-secondary',
            'paused': 'text-bg-warning',
            'pending': 'text-bg-warning',
            'approved': 'text-bg-primary',
            'Rejected': 'text-bg-danger',
            'Verification Failed': 'text-bg-danger',
            'wrong_otp': 'text-bg-danger',
            'rejected': 'text-bg-danger',
            'closed': 'text-bg-secondary',
            'draft': 'text-bg-secondary',
            'inactive': 'text-bg-secondary',
            'suspended': 'text-bg-danger',
            'expired': 'text-bg-secondary',
            'online': 'text-bg-success',
            'busy': 'text-bg-warning',
            'offline': 'text-bg-secondary',
            'public': 'text-bg-success',
            'need_approval': 'text-bg-warning',
            'private': 'text-bg-dark'
        };
        const cls = map[status] || 'text-bg-light';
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
                    return `<div class="col-md-6"><div class="p-2 rounded bg-white border small"><div class="text-muted">${esc(f.label)}</div><div>Not uploaded</div></div></div>`;
                }
                const url = `${docUrlBase}/${d.id}`;
                return `<div class="col-md-6">
                    <div class="p-2 rounded bg-white border small d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted">${esc(f.label)}</div>
                            <div class="fw-semibold text-truncate" style="max-width:170px;">${esc(d.original_name)}</div>
                        </div>
                        <a href="${esc(url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">View</a>
                    </div>
                </div>`;
            }
            const val = values && values[key] !== undefined && values[key] !== '' ? values[key] : '-';
            return `<div class="col-md-6">
                <div class="p-2 rounded bg-white border small">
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
        statusBadge,
        money,
        renderDynamicFormValues,
        apiBase
    };
})(jQuery);
