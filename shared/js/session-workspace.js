$(function () {
    'use strict';
    const PF = window.PulseFlow;

    const appId = Number($('meta[name="pf-app-id"]').attr('content') || 0);
    let currentUser = null;
    let currentApp = null;
    let lastChatSignature = '';
    let hasInitializedSessionNotes = false;
    let lastSeenAgentNoteId = 0;
    let hiddenPollTicks = 0;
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
            if (appId <= 0) return;
            if (!document.hidden) {
                hiddenPollTicks = 0;
                fetchSessionState(true);
            } else {
                hiddenPollTicks++;
                if (hiddenPollTicks % 3 === 0) {
                    fetchSessionState(true);
                }
            }
        }, 2000);
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && appId > 0) {
            fetchSessionState(true);
        }
    });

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
            if (window.PulseFlowPush) window.PulseFlowPush.init();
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
        $('#sessAgentMeta').text(`${a.agent_mobile || ''} • Live Chat (2s Sync)`);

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
            $('#sessChatInput').prop('disabled', false).attr('placeholder', 'Write a message, press Ctrl+V to paste a screenshot, or drag & drop an image...');
            if (!uploadingChatFile) {
                $('#sessChatAttachBtn, #sessChatSendBtn').prop('disabled', false);
            }
        }
        // Step 1: Show Session Actions until submitted; Step 2: Then show ONLY Mark as Completed
        $('#sessSideActionsBox').toggleClass('d-none', hasSessionAction || isCompleted);
        $('#sessSideCompleteBtn').toggleClass('d-none', !hasSessionAction || isCompleted);
        $('#sessSideCompletedBadge').toggleClass('d-none', !isCompleted);

        // Chat Rendering (left-right: Field Agent LEFT, Manager RIGHT)
        const publicChat = (a.notes || []).filter(n => Number(n.is_internal) === 0).slice().reverse();
        const agentMsgs = publicChat.filter(n => n.author_role === 'field_agent');
        const maxAgentMsgId = agentMsgs.reduce((mx, n) => Math.max(mx, Number(n.id || 0)), 0);
        if (!hasInitializedSessionNotes) {
            hasInitializedSessionNotes = true;
            lastSeenAgentNoteId = maxAgentMsgId;
        } else if (maxAgentMsgId > lastSeenAgentNoteId) {
            const newMsgs = agentMsgs.filter(n => Number(n.id || 0) > lastSeenAgentNoteId);
            lastSeenAgentNoteId = maxAgentMsgId;
            const latestMsg = newMsgs[newMsgs.length - 1];
            if (latestMsg) {
                const pushJustFired = window.__pfLastPushAt && (Date.now() - window.__pfLastPushAt) < 4000;
                if (!pushJustFired) {
                    if (window.PulseFlowPush && typeof window.PulseFlowPush.playChime === 'function') {
                        window.PulseFlowPush.playChime();
                    }
                    const alertTitle = `Agent Message: ${a.app_uid || ('#' + appId)}`;
                    const alertBody = `${latestMsg.author_name || 'Agent'}: ${latestMsg.note || latestMsg.attachment_name || 'Sent an attachment'}`;
                    PF.toast(alertBody, 'info', alertTitle);
                    if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
                        try {
                            const n = new Notification(alertTitle, {
                                body: alertBody,
                                icon: (PF.baseUrl || '') + '/assets/img/logo-pulseflow.png',
                                tag: `pf_sess_msg_${latestMsg.id}`
                            });
                            n.onclick = () => { window.focus(); n.close(); };
                        } catch (_) {}
                    }
                }
            }
        }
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
                        <span class="font-weight-bold text-primary">#${o.sequence_no} ${PF.esc(o.purpose_label)}</span>
                        ${PF.statusBadge(o.status)}
                    </div>
                    <div class="text-muted mono mb-1" style="font-size:0.72rem;">${PF.esc(o.request_uid)}</div>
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
                            ${canWrongOtp ? `<button type="button" class="btn btn-xs btn-outline-danger flex-fill btn-sess-otp-wrong" data-req-id="${o.id}" data-purpose="${PF.esc(o.purpose_label)}" data-seq="${o.sequence_no}">Wrong OTP</button>` : ''}
                        </div>` : ''}
                    ${o.status === 'verified' && canWrongOtp ? `
                        <div class="d-flex justify-content-end">
                            <button type="button" class="btn btn-xs btn-outline-danger btn-sess-otp-wrong" data-req-id="${o.id}" data-purpose="${PF.esc(o.purpose_label)}" data-seq="${o.sequence_no}">Flag Wrong &amp; Re-enter Same</button>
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

    // Smooth auto-growing textarea, Enter-to-send, Ctrl+V screenshot paste & Drag-Drop upload
    let pendingChatFile = null;
    let pendingUploadedDoc = null;
    let uploadingChatFile = false;
    let previewObjectUrl = null;

    function clearPendingChatAttachment() {
        pendingChatFile = null;
        pendingUploadedDoc = null;
        uploadingChatFile = false;
        if (previewObjectUrl) {
            URL.revokeObjectURL(previewObjectUrl);
            previewObjectUrl = null;
        }
        $('#sessChatFileInput').val('');
        $('#sessChatThumb').attr('src', '').addClass('d-none');
        $('#sessChatDocIcon').addClass('d-none');
        $('#sessChatFilePreview').removeClass('d-flex').addClass('d-none');
        $('#sessChatSendBtn').prop('disabled', $('#sessChatInput').prop('disabled'));
    }

    function stageAndUploadChatFile(file) {
        if (!file || !appId) return;
        const isClosed = Boolean(
            currentApp && (currentApp.completed_at || currentApp.agent_completed_at || currentApp.is_session_completed || currentApp.status === 'Approved' || currentApp.status === 'Rejected')
        );
        if (isClosed || $('#sessChatInput').prop('disabled')) {
            PF.toast('Chat is currently disabled for this session.', 'warning');
            return;
        }
        const mime = (file.type || '').toLowerCase();
        const nameLower = (file.name || '').toLowerCase();
        const isImg = mime.startsWith('image/') || /\.(png|jpe?g|webp|gif)$/i.test(nameLower);
        const isPdf = mime === 'application/pdf' || /\.pdf$/i.test(nameLower);
        if (!isImg && !isPdf) {
            PF.toast('Only images (PNG/JPG/WebP) or PDF files can be uploaded.', 'error');
            return;
        }
        if (file.size > 10 * 1024 * 1024) {
            PF.toast('File exceeds 10 MB limit.', 'error');
            return;
        }

        clearPendingChatAttachment();
        pendingChatFile = file;
        uploadingChatFile = true;
        $('#sessChatSendBtn').prop('disabled', true);
        $('#sessChatFileName').text(file.name || 'screenshot.png');
        $('#sessChatUploadStatus').text('Uploading attachment...').removeClass('text-success text-danger').addClass('text-primary');
        if (isImg) {
            previewObjectUrl = URL.createObjectURL(file);
            $('#sessChatThumb').attr('src', previewObjectUrl).removeClass('d-none');
            $('#sessChatDocIcon').addClass('d-none');
        } else {
            $('#sessChatThumb').addClass('d-none');
            $('#sessChatDocIcon').removeClass('d-none');
        }
        $('#sessChatFilePreview').removeClass('d-none').addClass('d-flex');

        const fd = new FormData();
        fd.append('attachment', file, file.name || 'screenshot.png');
        PF.api('POST', `applications/${appId}/chat/upload`, fd).done(res => {
            if (pendingChatFile !== file) return;
            uploadingChatFile = false;
            pendingUploadedDoc = res.document || null;
            $('#sessChatUploadStatus')
                .text('Uploaded ✓ Ready to send')
                .removeClass('text-primary text-danger')
                .addClass('text-success font-weight-bold');
            $('#sessChatSendBtn').prop('disabled', false);
            $('#sessChatInput').focus();
        }).fail(xhr => {
            if (pendingChatFile !== file) return;
            uploadingChatFile = false;
            pendingUploadedDoc = null;
            $('#sessChatUploadStatus')
                .text(xhr.responseJSON?.message || 'Pre-upload failed — click Send to retry.')
                .removeClass('text-primary text-success')
                .addClass('text-danger');
            $('#sessChatSendBtn').prop('disabled', false);
        });
    }

    $('#sessChatInput').on('input', function () {
        this.style.height = 'auto';
        this.style.height = Math.min(132, Math.max(46, this.scrollHeight)) + 'px';
    }).on('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            if (!uploadingChatFile) {
                $('#sessChatForm').trigger('submit');
            }
        }
    }).on('paste', function (e) {
        const cd = (e.originalEvent || e).clipboardData;
        if (!cd) return;
        let imgFile = null;
        if (cd.items && cd.items.length) {
            for (let i = 0; i < cd.items.length; i++) {
                const it = cd.items[i];
                if (it.kind === 'file' && it.type && it.type.startsWith('image/')) {
                    const blob = it.getAsFile();
                    if (blob) {
                        const ext = (it.type.split('/')[1] || 'png').replace(/[^a-z0-9]/gi, '') || 'png';
                        imgFile = new File([blob], `screenshot-${Date.now()}.${ext}`, { type: it.type });
                        break;
                    }
                }
            }
        }
        if (!imgFile && cd.files && cd.files.length) {
            for (let i = 0; i < cd.files.length; i++) {
                if ((cd.files[i].type || '').startsWith('image/')) {
                    imgFile = cd.files[i];
                    break;
                }
            }
        }
        if (imgFile) {
            e.preventDefault();
            stageAndUploadChatFile(imgFile);
        }
        // If clipboard has only text, allow normal text paste to proceed untouched!
    });

    const $dropZone = $('#sessChatDropZone');
    let dragDepth = 0;
    $dropZone.on('dragenter', function (e) {
        if (e.originalEvent && e.originalEvent.dataTransfer && Array.from(e.originalEvent.dataTransfer.types || []).includes('Files')) {
            e.preventDefault();
            dragDepth++;
            $dropZone.addClass('pf-chat-drop-active');
        }
    }).on('dragover', function (e) {
        if (e.originalEvent && e.originalEvent.dataTransfer && Array.from(e.originalEvent.dataTransfer.types || []).includes('Files')) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'copy';
            $dropZone.addClass('pf-chat-drop-active');
        }
    }).on('dragleave', function () {
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) $dropZone.removeClass('pf-chat-drop-active');
    }).on('drop', function (e) {
        dragDepth = 0;
        $dropZone.removeClass('pf-chat-drop-active');
        const files = e.originalEvent && e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer.files : null;
        if (files && files.length > 0) {
            e.preventDefault();
            e.stopPropagation();
            stageAndUploadChatFile(files[0]);
        }
    });

    $('#sessChatAttachBtn').on('click', () => $('#sessChatFileInput').click());
    $('#sessChatFileInput').on('change', function () {
        const f = this.files && this.files[0];
        if (f) {
            stageAndUploadChatFile(f);
        }
    });
    $('#sessChatFileClear').on('click', clearPendingChatAttachment);

    $('#sessChatForm').on('submit', function (e) {
        e.preventDefault();
        if (!appId || uploadingChatFile) return;
        const msg = $('#sessChatInput').val().trim();
        const file = pendingChatFile;
        const doc = pendingUploadedDoc;
        if (!msg && !file && !doc) return;

        let req;
        if (doc && doc.id) {
            req = PF.api('POST', `applications/${appId}/notes`, {
                note: msg,
                is_internal: 0,
                document_id: doc.id
            });
        } else if (file) {
            const fd = new FormData();
            fd.append('note', msg);
            fd.append('is_internal', '0');
            fd.append('attachment', file, file.name || 'attachment.png');
            req = PF.api('POST', `applications/${appId}/notes`, fd);
        } else {
            req = PF.api('POST', `applications/${appId}/notes`, { note: msg, is_internal: 0 });
        }
        req.done(res => {
            $('#sessChatInput').val('').css('height', '46px');
            clearPendingChatAttachment();
            if (res.application) renderSession(res.application);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to send message.', 'error'));
    });

    // Request OTP actions
    $('.sess-otp-preset').on('click', function () {
        $('#sessOtpPurposeInput').val($(this).data('label'));
    });

    function sendNewOtpRequest(headerLabel) {
        const purpose = String(headerLabel || '').trim() || 'Customer Verification OTP';
        PF.api('POST', `applications/${appId}/otp-requests`, { purpose_label: purpose })
            .done(res => {
                $('#sessOtpChoiceModal').modal('hide');
                PF.toast(`OTP request (${purpose}) pushed to Agent App.`, 'success', 'OTP Requested');
                if (res.application) renderSession(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to request OTP.', 'error'));
    }

    function sendWrongOtpRetry(reqId, reasonText) {
        PF.api('POST', `applications/${appId}/otp-requests/${reqId}/wrong`, {
            reason: reasonText || 'Incorrect OTP',
            auto_reissue: true
        }).done(res => {
            $('#sessOtpChoiceModal').modal('hide');
            PF.toast('Incorrect OTP flagged — agent asked to re-enter same OTP.', 'warning', 'OTP Retry');
            if (res.application) renderSession(res.application);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
    }

    $(document).on('click', '.sess-otp-modal-preset', function () {
        $('#sessOtpNewHeaderInput').val($(this).data('label'));
    });

    $(document).on('change', 'input[name="sessOtpActionMode"]', function () {
        const isWrong = $(this).val() === 'wrong';
        $('#sessOtpNewFieldsWrap').toggleClass('d-none', isWrong);
        $('#sessOtpWrongFieldsWrap').toggleClass('d-none', !isWrong);
        $('#sessOtpChoiceSubmitBtn')
            .toggleClass('btn-gradient-primary', !isWrong)
            .toggleClass('btn-danger', isWrong)
            .find('span').text(isWrong ? 'Flag Wrong & Re-enter Same OTP' : 'Send New OTP Request');
    });

    $('#sessRequestOtpBtn').on('click', function () {
        if (!appId) return;
        const collected = (currentApp?.otp_requests || []).filter(o => o.status === 'submitted' || o.status === 'verified');
        const canWrong = !currentUser || currentUser.role === 'super_admin' || !currentApp?.manager_permissions || currentApp.manager_permissions.can_mark_wrong_otp;

        if (!collected.length || !canWrong) {
            sendNewOtpRequest($('#sessOtpPurposeInput').val());
            return;
        }

        const latest = collected[0];
        $('#sessOtpChoicePrevMeta').text(`#${latest.sequence_no} ${latest.purpose_label} (${latest.request_uid})${latest.otp_value ? ' • Code: ' + latest.otp_value : ''}`);
        const $sel = $('#sessOtpWrongTargetSelect').empty();
        collected.forEach(o => {
            $sel.append(`<option value="${o.id}">#${o.sequence_no} ${PF.esc(o.purpose_label)} (${PF.esc(o.request_uid)})</option>`);
        });
        const curHeader = $('#sessOtpPurposeInput').val().trim();
        $('#sessOtpNewHeaderInput').val(
            curHeader && curHeader !== latest.purpose_label ? curHeader : 'Bank Login / Mandate OTP'
        );
        $('#sessOtpWrongReasonInput').val('Incorrect OTP');
        $('#sessOtpModeNew').prop('checked', true).trigger('change');
        $('#sessOtpChoiceModal').modal('show');
    });

    $('#sessOtpChoiceSubmitBtn').on('click', function () {
        const mode = $('input[name="sessOtpActionMode"]:checked').val() || 'new';
        if (mode === 'wrong') {
            const reqId = Number($('#sessOtpWrongTargetSelect').val() || 0);
            if (!reqId) return;
            sendWrongOtpRetry(reqId, $('#sessOtpWrongReasonInput').val().trim());
        } else {
            sendNewOtpRequest($('#sessOtpNewHeaderInput').val());
        }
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
        const purpose = $(this).data('purpose') || 'Customer OTP';
        const seq = $(this).data('seq') || '';
        PF.confirmDialog({
            title: 'Incorrect OTP — Re-enter Same OTP',
            message: `Flag OTP #${seq} (${purpose}) as incorrect and ask the agent to re-enter the same "${purpose}"?`,
            tone: 'danger',
            showInput: true,
            defaultValue: 'Incorrect OTP',
            inputLabel: 'Reason',
            confirmText: 'Flag Wrong & Re-enter Same'
        }).done(val => sendWrongOtpRetry(reqId, val));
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

    window.addEventListener('pf:webpush', () => {
        if (appId > 0) fetchSessionState(true);
    });

    initAuth();
});
