$(function () {
    'use strict';
    const PF = window.PulseFlow;

    const appId = Number($('meta[name="pf-app-id"]').attr('content') || 0);
    let currentUser = null;
    let currentApp = null;
    let lastChatSignature = '';
    let pollTimer = null;
    let timerInterval = null;
    let heartbeatInterval = null;
    const sessionStartMs = Date.now();
    const docModal = {
        show: () => $('#sessDocPreviewModal').modal('show'),
        hide: () => $('#sessDocPreviewModal').modal('hide')
    };

    function showGate(title, msg) {
        $('#sessionShell').removeClass('d-flex').addClass('d-none');
        $('#sessionGateTitle').text(title);
        $('#sessionGateMsg').text(msg);
        $('#sessionGate').removeClass('d-none');
    }

    function startSessionTimer() {
        if (timerInterval) clearInterval(timerInterval);
        const tick = () => {
            const elapsed = Math.max(0, Math.floor((Date.now() - sessionStartMs) / 1000));
            const h = String(Math.floor(elapsed / 3600)).padStart(2, '0');
            const m = String(Math.floor((elapsed % 3600) / 60)).padStart(2, '0');
            const s = String(elapsed % 60).padStart(2, '0');
            $('#sessElapsedTimer').text(`${h}:${m}:${s}`);
        };
        tick();
        timerInterval = setInterval(tick, 1000);
    }

    function startSyncPolling() {
        if (pollTimer) clearInterval(pollTimer);
        pollTimer = setInterval(() => {
            if (!document.hidden && appId > 0) {
                fetchSessionState(true);
            }
        }, 2000);
    }

    function initAuth() {
        if (!appId) {
            showGate('Missing Application ID', 'Open an application from the Admin or Manager portal to start a live processing session.');
            return;
        }
        PF.api('GET', 'auth/me').done(res => {
            const u = res.user;
            if (!u || u.role !== 'backend_manager') {
                showGate('Manager Session Only', 'Live processing chat sessions are accessible exclusively to Backend Managers after clicking Start Application.');
                return;
            }
            currentUser = u;
            PF.setCsrf(res.csrf_token);
            $('#sessionGate').addClass('d-none');
            $('#sessionShell').removeClass('d-none').addClass('d-flex');
            startSessionTimer();
            fetchSessionState(false);
            startSyncPolling();
            if (u.role === 'backend_manager') {
                heartbeatInterval = setInterval(() => {
                    PF.api('POST', 'manager/heartbeat', { availability_status: 'online' });
                }, 20000);
            }
        }).fail(() => {
            showGate('Sign In Required', 'Your session has expired. Please sign in to Admin or Manager portal first.');
        });
    }

    function buildChatSignature(a) {
        const notes = (a.notes || []).filter(n => Number(n.is_internal) === 0);
        const otps = a.otp_requests || [];
        return JSON.stringify([
            a.status,
            a.lock_remaining_sec,
            notes.map(n => `${n.id}:${n.read_at || ''}`),
            otps.map(o => `${o.id}:${o.status}:${o.otp_value || ''}`)
        ]);
    }

    function fetchSessionState(fromPoll = false) {
        if (!appId) return;
        PF.api('GET', `applications/${appId}`, { mark_read: 1, _t: Date.now() }).done(res => {
            const a = res.application;
            if (!a) return;
            const sig = buildChatSignature(a);
            if (fromPoll && sig === lastChatSignature) {
                return;
            }
            renderSession(a);
        }).fail(xhr => {
            if (!fromPoll) {
                showGate('Unable to Open Session', xhr.responseJSON?.message || 'Application could not be loaded.');
            }
        });
    }

    function renderSession(a) {
        currentApp = a;
        lastChatSignature = buildChatSignature(a);
        document.title = `${a.app_uid} • ${a.customer_name} | PulseFlow Session`;

        $('#sessAppUid').text(a.app_uid);
        $('#sessCampTitle').text(a.campaign_title || 'Campaign Session');
        $('#sessCustSummary').text(`${a.customer_name || '-'} (${a.customer_mobile || '-'})`);
        $('#sessStatusBadge').html(PF.statusBadge(a.status));
        $('#sessLockBadge').text(a.lock_remaining_sec > 0 ? `Lock: ${a.lock_remaining_sec}s` : (a.manager_name ? `Mgr: ${a.manager_name}` : 'Active'));

        $('#sessAgentName').text(a.agent_name || 'Field Agent');
        $('#sessAgentMeta').text(`${a.agent_mobile || ''} • WhatsApp Live Chat (2s Sync)`);

        // Role / permission visibility on actions
        if (currentUser && currentUser.role === 'backend_manager' && a.manager_permissions) {
            const p = a.manager_permissions;
            $('.sess-final-act, .sess-status-act').each(function () {
                const req = $(this).data('perm');
                $(this).toggleClass('d-none', req ? !p[req] : false);
            });
            $('#sessSideCompleteBtn').prop('disabled', !p.can_complete && !a.session_action);
            $('#sessOtpCard').toggleClass('d-none', !p.can_request_otp);
            $('#sessChatInput, #sessChatAttachBtn, #sessChatSendBtn').prop('disabled', !p.can_chat);
        }

        const isCompleted = Boolean(a.completed_at || a.agent_completed_at || a.is_session_completed);
        const hasSessionAction = Boolean(a.session_action);
        const chatClosed = isCompleted || a.status === 'Approved' || a.status === 'Rejected';
        if (chatClosed) {
            $('#sessChatInput').prop('disabled', true).attr('placeholder', 'Session marked as completed — chat is closed.');
            $('#sessChatAttachBtn, #sessChatSendBtn').prop('disabled', true);
        } else if (!currentUser || currentUser.role !== 'backend_manager' || !a.manager_permissions || a.manager_permissions.can_chat) {
            $('#sessChatInput').prop('disabled', false).attr('placeholder', 'Write a message to the agent... (Enter to send, Shift+Enter for new line)');
            $('#sessChatAttachBtn, #sessChatSendBtn').prop('disabled', false);
        }
        // Step 1: Show Session Actions until submitted; Step 2: Then show ONLY Mark as Completed
        $('#sessSideActionsBox').toggleClass('d-none', hasSessionAction || isCompleted);
        $('#sessSideCompleteBtn').toggleClass('d-none', !hasSessionAction || isCompleted);
        $('#sessSideCompletedBadge').toggleClass('d-none', !isCompleted);

        // Chat Rendering (WhatsApp left-right: Field Agent LEFT, Admin/Manager RIGHT)
        const publicChat = (a.notes || []).filter(n => Number(n.is_internal) === 0).slice().reverse();
        const chatEl = document.getElementById('sessChatCanvas');
        const wasAtBottom = chatEl ? (chatEl.scrollHeight - chatEl.scrollTop - chatEl.clientHeight < 90) : true;
        const linkifyReviewUrls = (rawText) => {
            const escaped = PF.esc(rawText || '');
            return escaped.replace(/(https?:\/\/[^\s<"]+\/review\.php\?token=[a-zA-Z0-9]+)/g, '<a href="$1" target="_blank" class="font-weight-bold text-primary text-underline">$1</a>');
        };

        $('#sessChatCanvas').html(publicChat.length
            ? publicChat.map(n => {
                const timeStr = (n.created_at || '').slice(11, 16) || n.created_at;
                if (n.message_type === 'system' || n.message_type === 'otp_event') {
                    return `<div class="wa-system-pill ${n.message_type === 'otp_event' ? 'otp' : ''}">${linkifyReviewUrls(n.note)} <span class="text-muted ml-1">${PF.esc(timeStr)}</span></div>`;
                }
                const isMine = n.author_role !== 'field_agent';
                const tick = isMine
                    ? (n.read_at
                        ? '<i class="fas fa-check-double wa-tick-read" title="Read by agent"></i>'
                        : '<i class="fas fa-check-double wa-tick-sent" title="Delivered"></i>')
                    : '';
                let attHtml = '';
                if (n.document_id) {
                    const docUrl = `${PF.apiBase}/documents/${n.document_id}`;
                    const isImg = (n.attachment_mime || '').startsWith('image/');
                    attHtml = isImg
                        ? `<a href="#" class="btn-sess-doc-preview d-block mb-1" data-url="${PF.esc(docUrl)}" data-name="${PF.esc(n.attachment_name || 'Image')}" data-img="1"><img src="${PF.esc(docUrl)}" class="img-fluid rounded" style="max-height:190px;"></a>`
                        : `<a href="${PF.esc(docUrl)}" target="_blank" class="btn btn-sm btn-light border d-flex align-items-center gap-1 mb-1"><i class="fas fa-file-pdf text-danger"></i><span class="text-truncate" style="max-width:200px;">${PF.esc(n.attachment_name || 'Document')}</span></a>`;
                }
                return `
                    <div class="wa-msg-row ${isMine ? 'mine' : 'theirs'}">
                        <div class="wa-bubble ${isMine ? 'mine' : 'theirs'}">
                            ${!isMine ? `<div class="font-weight-bold text-primary mb-1" style="font-size:0.72rem;">${PF.esc(n.author_name)}</div>` : ''}
                            ${attHtml}
                            <div style="white-space:pre-wrap;">${PF.esc(n.note)}</div>
                            <div class="wa-meta"><span>${PF.esc(timeStr)}</span>${tick}</div>
                        </div>
                    </div>`;
            }).join('')
            : '<div class="text-center text-muted small my-auto py-5">Session active. No messages yet — write to the agent below.</div>');

        if (chatEl && wasAtBottom) {
            chatEl.scrollTop = chatEl.scrollHeight;
        }

        // OTP Console
        const otpReqs = a.otp_requests || [];
        const canWrongOtp = !currentUser || currentUser.role === 'super_admin' || !a.manager_permissions || a.manager_permissions.can_mark_wrong_otp;
        $('#sessOtpCountBadge').text(otpReqs.length);
        $('#sessOtpRequestsList').html(otpReqs.length
            ? otpReqs.map(o => `
                <div class="pf-inset-card p-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="mono font-weight-bold">#${o.sequence_no} ${PF.esc(o.request_uid)}</span>
                        ${PF.statusBadge(o.status)}
                    </div>
                    <div class="text-muted mb-1">${PF.esc(o.purpose_label)}</div>
                    ${o.otp_value ? `
                        <div class="p-2 rounded border border-success d-flex justify-content-between align-items-center mb-2" style="background:#dcfce7;">
                            <span class="font-weight-bold text-success">Submitted OTP:</span>
                            <span class="font-weight-bold mono text-dark" style="font-size:1.05rem;letter-spacing:0.08em;">${PF.esc(o.otp_value)}</span>
                        </div>` : (o.otp_masked ? `<div class="text-muted mono mb-1">OTP: ${PF.esc(o.otp_masked)}</div>` : '')}
                    ${o.wrong_reason ? `<div class="text-danger mb-1">Reason: ${PF.esc(o.wrong_reason)}</div>` : ''}
                    ${o.status === 'pending' ? `
                        <div class="d-flex justify-content-end">
                            <button type="button" class="btn btn-xs btn-outline-secondary btn-sess-otp-cancel" data-req-id="${o.id}">Cancel</button>
                        </div>` : ''}
                    ${o.status === 'submitted' ? `
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-xs btn-success flex-fill btn-sess-otp-verify" data-req-id="${o.id}">Mark Verified</button>
                            ${canWrongOtp ? `<button type="button" class="btn btn-xs btn-outline-danger flex-fill btn-sess-otp-wrong" data-req-id="${o.id}">Wrong OTP</button>` : ''}
                        </div>` : ''}
                </div>`).join('')
            : '<div class="text-muted">No OTP requests sent yet.</div>');

        // Details Drawer Content ((i) Sidebar)
        $('#sessDrawerSub').text(`${a.app_uid} • ${a.status}`);
        $('#sessDrawerCustName').text(a.customer_name || '-');
        $('#sessDrawerCustContact').text(`${a.customer_mobile || '-'}${a.customer_email ? ' • ' + a.customer_email : ''}`);
        $('#sessDrawerAgent').text(`${a.agent_name || '-'} (${a.agent_mobile || '-'})`);
        $('#sessDrawerCamp').text(a.campaign_title || '-');

        const nonFileFields = (a.fields || []).filter(f => f.field_type !== 'file');
        $('#sessDrawerFields').html(nonFileFields.length
            ? nonFileFields.map(f => `
                <div class="col-12 mb-2">
                    <div class="pf-inset-card p-2 small d-flex justify-content-between align-items-center">
                        <span class="text-muted mr-2">${PF.esc(f.label)}</span>
                        <span class="font-weight-bold text-right text-break">${PF.esc((a.form_data || {})[f.field_key] ?? '-')}</span>
                    </div>
                </div>`).join('')
            : '<div class="col-12 small text-muted">No custom fields.</div>');

        const canViewDocs = !currentUser || currentUser.role === 'super_admin' || !a.manager_permissions || a.manager_permissions.can_view_docs;
        const docs = a.documents || [];
        $('#sessDrawerDocs').html(!canViewDocs
            ? '<div class="col-12 small text-danger">Document viewing restricted.</div>'
            : (docs.length
                ? docs.map(d => {
                    const url = `${PF.apiBase}/documents/${d.id}`;
                    const isImg = (d.mime_type || '').startsWith('image/');
                    return `
                        <div class="col-6 mb-2">
                            <div class="doc-preview-tile text-center">
                                <a href="#" class="btn-sess-doc-preview text-decoration-none d-block mb-1" data-url="${PF.esc(url)}" data-name="${PF.esc(d.original_name)}" data-img="${isImg ? '1' : '0'}">
                                    ${isImg
                            ? `<img src="${PF.esc(url)}" class="img-fluid rounded mb-1" style="height:74px;width:100%;object-fit:cover;">`
                            : `<div class="py-3 text-primary"><i class="fas fa-file-pdf fa-2x"></i></div>`}
                                    <div class="small font-weight-bold text-truncate text-dark">${PF.esc(d.field_key)}</div>
                                    <div class="text-muted text-truncate" style="font-size:0.68rem;">${PF.esc(d.original_name)}</div>
                                </a>
                                <a href="${PF.esc(url)}" download="${PF.esc(d.original_name)}" class="btn btn-xs btn-outline-primary btn-block"><i class="fas fa-download"></i><span>Download</span></a>
                            </div>
                        </div>`;
                }).join('')
                : '<div class="col-12 small text-muted">No documents uploaded.</div>'));
    }

    // Smooth auto-growing textarea & Enter-to-send
    $('#sessChatInput').on('input', function () {
        this.style.height = 'auto';
        this.style.height = Math.min(132, Math.max(46, this.scrollHeight)) + 'px';
    }).on('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            $('#sessChatForm').trigger('submit');
        }
    });

    $('#sessChatAttachBtn').on('click', () => $('#sessChatFileInput').click());
    $('#sessChatFileInput').on('change', function () {
        const f = this.files && this.files[0];
        if (f) {
            $('#sessChatFileName').text(f.name);
            $('#sessChatFilePreview').removeClass('d-none').addClass('d-flex');
        } else {
            $('#sessChatFilePreview').removeClass('d-flex').addClass('d-none');
        }
    });
    $('#sessChatFileClear').on('click', function () {
        $('#sessChatFileInput').val('');
        $('#sessChatFilePreview').removeClass('d-flex').addClass('d-none');
    });

    $('#sessChatForm').on('submit', function (e) {
        e.preventDefault();
        if (!appId) return;
        const msg = $('#sessChatInput').val().trim();
        const fileEl = document.getElementById('sessChatFileInput');
        const file = fileEl && fileEl.files ? fileEl.files[0] : null;
        if (!msg && !file) return;

        let req;
        if (file) {
            const fd = new FormData();
            fd.append('note', msg);
            fd.append('is_internal', '0');
            fd.append('attachment', file);
            req = PF.api('POST', `applications/${appId}/notes`, fd);
        } else {
            req = PF.api('POST', `applications/${appId}/notes`, { note: msg, is_internal: 0 });
        }
        req.done(res => {
            $('#sessChatInput').val('').css('height', '46px');
            $('#sessChatFileInput').val('');
            $('#sessChatFilePreview').removeClass('d-flex').addClass('d-none');
            if (res.application) renderSession(res.application);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to send message.', 'error'));
    });

    // Request OTP actions
    $('.sess-otp-preset').on('click', function () {
        $('#sessOtpPurposeInput').val($(this).data('label'));
    });

    $('#sessRequestOtpBtn').on('click', function () {
        if (!appId) return;
        const purpose = $('#sessOtpPurposeInput').val().trim() || 'Customer Verification OTP';
        PF.api('POST', `applications/${appId}/otp-requests`, { purpose_label: purpose })
            .done(res => {
                PF.toast('OTP request pushed to Agent App.', 'success', 'OTP Requested');
                if (res.application) renderSession(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to request OTP.', 'error'));
    });

    $(document).on('click', '.btn-sess-otp-verify', function () {
        const reqId = Number($(this).data('req-id'));
        PF.api('POST', `applications/${appId}/otp-requests/${reqId}/verify`, {})
            .done(res => {
                PF.toast('OTP marked verified.', 'success', 'Verified');
                if (res.application) renderSession(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Verification failed.', 'error'));
    });

    $(document).on('click', '.btn-sess-otp-wrong', function () {
        const reqId = Number($(this).data('req-id'));
        PF.confirmDialog({
            title: 'Mark OTP Incorrect',
            message: 'Notify the agent and automatically issue a retry OTP request?',
            tone: 'danger',
            showInput: true,
            defaultValue: 'Incorrect OTP',
            inputLabel: 'Reason',
            confirmText: 'Flag & Reissue'
        }).done(val => {
            PF.api('POST', `applications/${appId}/otp-requests/${reqId}/wrong`, { reason: val || 'Incorrect OTP', auto_reissue: true })
                .done(res => {
                    PF.toast('Wrong OTP flagged & retry sent to Agent.', 'warning', 'OTP Retry');
                    if (res.application) renderSession(res.application);
                })
                .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
        });
    });

    $(document).on('click', '.btn-sess-otp-cancel', function () {
        const reqId = Number($(this).data('req-id'));
        PF.api('POST', `applications/${appId}/otp-requests/${reqId}/cancel`, {})
            .done(res => {
                PF.toast('OTP request cancelled.', 'info');
                if (res.application) renderSession(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Cancel failed.', 'error'));
    });

    // (i) Sidebar Info Drawer + Downloads
    function toggleDrawer(forceState) {
        const $drawer = $('#sessionInfoDrawer');
        const next = typeof forceState === 'boolean' ? forceState : !$drawer.hasClass('open');
        $drawer.toggleClass('open', next);
        $('#btnToggleInfoDrawer').toggleClass('active', next);
    }

    $('#btnToggleInfoDrawer').on('click', () => toggleDrawer());
    $('#sessSideOpenInfoBtn').on('click', () => toggleDrawer(true));
    $('#btnCloseInfoDrawer').on('click', () => toggleDrawer(false));

    $('#btnSessManualSync').on('click', function () {
        fetchSessionState(false);
        PF.toast('Chat & OTP status synced.', 'info', 'Synced');
    });

    $(document).on('click', '.btn-sess-doc-preview', function (e) {
        e.preventDefault();
        const url = $(this).data('url');
        const name = $(this).data('name');
        const isImg = $(this).data('img') === '1' || $(this).data('img') === 1;
        $('#sessDocModalTitle').text(name);
        $('#sessDocModalDownload').attr('href', url).attr('download', name);
        if (isImg) {
            $('#sessDocModalPdf').addClass('d-none');
            $('#sessDocModalImg').attr('src', url).removeClass('d-none');
        } else {
            $('#sessDocModalImg').addClass('d-none');
            $('#sessDocModalOpen').attr('href', url);
            $('#sessDocModalPdf').removeClass('d-none');
        }
        docModal.show();
    });

    $('#btnDownloadDetailsTxt').on('click', function () {
        if (!currentApp) return;
        const a = currentApp;
        const lines = [
            `PULSEFLOW APPLICATION DETAILS (${a.app_uid})`,
            `==================================================`,
            `Campaign        : ${a.campaign_title || '-'}`,
            `Status          : ${a.status || '-'}`,
            `Submitted At    : ${a.submitted_at || a.created_at || '-'}`,
            `Commission      : ${a.commission_snapshot || 0}`,
            ``,
            `CUSTOMER PROFILE`,
            `Name            : ${a.customer_name || '-'}`,
            `Mobile          : ${a.customer_mobile || '-'}`,
            `Email           : ${a.customer_email || '-'}`,
            ``,
            `AGENT & MANAGER`,
            `Field Agent     : ${a.agent_name || '-'} (${a.agent_mobile || '-'})`,
            `Assigned Mgr    : ${a.manager_name || 'Unassigned'}`,
            ``,
            `SUBMITTED FORM FIELDS`
        ];
        (a.fields || []).filter(f => f.field_type !== 'file').forEach(f => {
            lines.push(`- ${f.label}: ${(a.form_data || {})[f.field_key] ?? '-'}`);
        });
        lines.push('', 'UPLOADED DOCUMENTS');
        (a.documents || []).forEach(d => {
            lines.push(`- ${d.field_key}: ${d.original_name} (${d.mime_type})`);
        });
        const blob = new Blob([lines.join('\r\n')], { type: 'text/plain;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${a.app_uid}-details.txt`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        PF.toast(`Downloaded ${a.app_uid}-details.txt`, 'success', 'Export Complete');
    });

    $('#btnDownloadDetailsCsv').on('click', function () {
        if (!currentApp) return;
        const a = currentApp;
        const rows = [
            ['App UID', a.app_uid],
            ['Campaign', a.campaign_title || ''],
            ['Status', a.status || ''],
            ['Customer Name', a.customer_name || ''],
            ['Customer Mobile', a.customer_mobile || ''],
            ['Customer Email', a.customer_email || ''],
            ['Agent', `${a.agent_name || ''} (${a.agent_mobile || ''})`],
            ['Manager', a.manager_name || ''],
            ['Submitted At', a.submitted_at || a.created_at || '']
        ];
        (a.fields || []).filter(f => f.field_type !== 'file').forEach(f => {
            rows.push([f.label, String((a.form_data || {})[f.field_key] ?? '')]);
        });
        (a.documents || []).forEach(d => {
            rows.push([`Doc: ${d.field_key}`, d.original_name]);
        });
        PF.exportCsv(`${a.app_uid}-details.csv`, ['Field', 'Value'], rows);
        PF.toast(`Downloaded ${a.app_uid}-details.csv`, 'success', 'Export Complete');
    });

    // Mark as Completed -> Rating Pop-up -> Submit -> Close Tab & Return to Source Window
    const revScores = { q_behavior: 5, q_communication: 5 };

    function renderFinishStars() {
        $('[data-star-group]').each(function () {
            const key = $(this).data('star-group');
            const val = Number(revScores[key] || 5);
            let html = '';
            for (let i = 1; i <= 5; i++) {
                const active = i <= val;
                html += `<button type="button" class="btn btn-sm ${active ? 'btn-warning text-white' : 'btn-outline-secondary'} sess-star-pick" data-key="${key}" data-val="${i}" style="width:36px;height:36px;padding:0;"><i class="fas fa-star"></i></button>`;
            }
            $(this).html(html);
            $(`#lbl_${key}`).text(`${val}/5`);
        });
    }

    $(document).on('click', '.sess-star-pick', function () {
        const key = $(this).data('key');
        revScores[key] = Number($(this).data('val') || 5);
        renderFinishStars();
    });

    function openFinishReviewModal() {
        if (!appId) return;
        const a = currentApp || {};
        revScores.q_behavior = 5;
        revScores.q_communication = 5;
        $('#sessRevSubTitle').text(`${a.app_uid || ('#' + appId)} • ${a.customer_name || ''}`);
        $('#sessRevAdminNote').val('');
        $('#sessFinishReviewSubmitBtn').prop('disabled', false);
        renderFinishStars();
        $('#sessFinishReviewModal').modal('show');
    }

    $('#sessSideCompleteBtn').on('click', openFinishReviewModal);

    $('#sessFinishReviewForm').on('submit', function (e) {
        e.preventDefault();
        if (!appId) return;
        const overall = Math.round((revScores.q_behavior + revScores.q_communication) / 2);
        const $btn = $('#sessFinishReviewSubmitBtn').prop('disabled', true);
        PF.api('POST', `applications/${appId}/review`, {
            overall_rating: overall,
            q_behavior: revScores.q_behavior,
            q_professionalism: revScores.q_communication,
            q_communication: revScores.q_communication,
            q_speed: overall,
            admin_message: ($('#sessRevAdminNote').val() || '').trim(),
            mark_completed: 1
        }).done(() => {
            $('#sessFinishReviewModal').modal('hide');
            PF.toast('Session completed and review saved!', 'success', 'Completed');
            try {
                if (window.opener && !window.opener.closed) {
                    window.opener.postMessage({ type: 'pf_session_completed', appId }, '*');
                }
            } catch (_) {}
            setTimeout(() => {
                window.close();
                setTimeout(() => {
                    const fallback = (currentUser && currentUser.role === 'super_admin')
                        ? `${PF.baseUrl || ''}/admin/`
                        : `${PF.baseUrl || ''}/manager/`;
                    window.location.href = fallback;
                }, 250);
            }, 350);
        }).fail(xhr => {
            $btn.prop('disabled', false);
            PF.toast(xhr.responseJSON?.message || 'Unable to save review.', 'error');
        });
    });

    $(document).on('click', '.sess-status-act', function (e) {
        e.preventDefault();
        if (!appId) return;
        const targetStatus = $(this).data('status');
        PF.confirmDialog({
            title: 'Request Required Documents',
            message: 'Ask the Field Agent to re-upload documents and corrections for this lead?',
            tone: 'primary',
            showInput: true,
            requireInput: true,
            inputLabel: 'What documents or corrections are needed?',
            confirmText: 'Request Re-Upload'
        }).done(note => {
            PF.api('POST', `applications/${appId}/status`, {
                status: targetStatus,
                note: note || 'Please re-upload the required documents.',
                lock_version: Number(currentApp?.lock_version || 1)
            }).done(res => {
                PF.toast('Agent notified to re-upload required documents.', 'warning', 'Documents Requested');
                if (res.application) renderSession(res.application);
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Status update failed.', 'error'));
        });
    });

    $(document).on('click', '.sess-final-act', function (e) {
        e.preventDefault();
        if (!appId) return;
        const action = $(this).data('action');
        const mapCfg = {
            push_admin_review: { title: 'Push for Admin Review', msg: 'Send this lead to Super Admin final review?', tone: 'primary', req: false },
            direct_approve: { title: 'Direct Approve', msg: 'Directly approve this lead without wallet credit?', tone: 'emerald', req: false },
            approve_with_credit: { title: 'Approve + Credit Balance', msg: 'Approve lead and credit commission to agent wallet?', tone: 'emerald', req: false },
            hold: { title: 'Put Lead On Hold', msg: 'Put this lead on hold?', tone: 'primary', req: false },
            reject: { title: 'Reject Lead', msg: 'Are you sure you want to reject this lead?', tone: 'danger', req: true }
        }[action];
        if (!mapCfg) return;

        PF.confirmDialog({
            title: mapCfg.title,
            message: mapCfg.msg,
            tone: mapCfg.tone,
            showInput: true,
            requireInput: mapCfg.req,
            inputLabel: mapCfg.req ? 'Rejection Reason' : 'Remark (optional)',
            confirmText: mapCfg.title
        }).done(note => {
            PF.api('POST', `applications/${appId}/final-action`, {
                action,
                note: note || '',
                lock_version: Number(currentApp?.lock_version || 1)
            }).done(res => {
                PF.toast('Action completed successfully.', 'success');
                if (res.application) renderSession(res.application);
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
        });
    });

    initAuth();
});
