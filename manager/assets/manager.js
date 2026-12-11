$(function () {
    'use strict';
    const PF = window.PulseFlow;

    let currentTab = 'queue';
    let currentUser = null;
    let pollTimer = null;
    let heartbeatTimer = null;
    let pollMs = 3000;
    let lastSyncToken = '';
    let activeAppId = 0;
    let activeLockVersion = 0;

    const processModal = new bootstrap.Modal('#processModal');

    function checkAuth() {
        PF.api('GET', 'auth/me').done(res => {
            if (!['backend_manager', 'super_admin'].includes(res.user.role)) {
                PF.toast('Manager or Super Admin access required.', 'error');
                $('#authGate').removeClass('d-none');
                return;
            }
            currentUser = res.user;
            PF.setCsrf(res.csrf_token);
            $('#managerUserName').text(res.user.full_name);
            $('#managerAvailabilitySelect').val(res.user.availability_status || 'online');
            $('#authGate').addClass('d-none');
            $('#portalShell').removeClass('d-none');
            sendHeartbeat('online');
            startHeartbeatTimer();
            loadCampaigns();
            loadAll();
            startPolling();
        }).fail(() => {
            $('#portalShell').addClass('d-none');
            $('#authGate').removeClass('d-none');
        });
    }

    $('#managerLoginForm').on('submit', function (e) {
        e.preventDefault();
        PF.api('POST', 'auth/login', {
            identifier: $('#loginIdentifier').val().trim(),
            password: $('#loginPassword').val(),
            device_type: 'web'
        }).done(res => {
            PF.setCsrf(res.csrf_token);
            checkAuth();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Sign in failed.', 'error'));
    });

    $('#managerLogoutBtn').on('click', () => PF.api('POST', 'auth/logout', {}).always(() => location.reload()));
    $('#mobileSidebarBtn').on('click', () => $('#managerSidebar').toggleClass('open'));

    $('#managerNav a').on('click', function (e) {
        e.preventDefault();
        currentTab = $(this).data('tab');
        $('#managerNav a').removeClass('active');
        $(this).addClass('active');
        $('.mgr-tab').addClass('d-none');
        $(`#tab-${currentTab}`).removeClass('d-none');
        $('#pageHeading').text($(this).text().trim());
        $('#managerSidebar').removeClass('open');
        loadAll();
    });

    function loadAll() {
        loadDashboard();
        if (currentTab === 'queue') loadQueue();
        if (currentTab === 'mine') loadMyApplications();
        if (currentTab === 'campaigns') loadCampaigns();
        if (currentTab === 'notifications') loadNotifications();
    }

    $('#refreshBtn').on('click', loadAll);

    function sendHeartbeat(explicitAvailability) {
        const status = explicitAvailability || $('#managerAvailabilitySelect').val() || 'online';
        PF.api('POST', 'manager/heartbeat', { availability_status: status }).done(res => {
            if (res.availability_status) {
                $('#managerAvailabilitySelect').val(res.availability_status);
            }
        });
    }

    function startHeartbeatTimer() {
        if (heartbeatTimer) clearInterval(heartbeatTimer);
        heartbeatTimer = setInterval(() => sendHeartbeat(), 30000);
    }

    $('#managerAvailabilitySelect').on('change', function () {
        const val = $(this).val();
        sendHeartbeat(val);
        PF.toast('Availability set to ' + val + (val === 'offline' ? ' (pending Assigned locks released)' : ''));
        setTimeout(() => { lastSyncToken = ''; loadAll(); }, 300);
    });

    function scheduleNextPoll() {
        if (pollTimer) clearTimeout(pollTimer);
        pollTimer = setTimeout(() => {
            loadDashboard();
            if (currentTab === 'queue') loadQueue(true);
            if (currentTab === 'mine') loadMyApplications();
            scheduleNextPoll();
        }, pollMs);
    }

    function startPolling() {
        pollMs = 3000;
        scheduleNextPoll();
    }

    function loadDashboard() {
        PF.api('GET', 'dashboard').done(res => {
            const cards = [
                ['Assigned Active', res.assigned_active, 'bi-briefcase', 'kpi-blue'],
                ['Pending Queue', res.pending_queue, 'bi-layers', 'kpi-amber'],
                ['Completed', res.completed_total, 'bi-check2-circle', 'kpi-emerald'],
                ['Live Campaigns', res.live_campaigns, 'bi-megaphone', 'kpi-violet']
            ];
            $('#managerKpiRow').html(cards.map(([label, val, icon, cls]) => `
                <div class="col-6 col-lg-3">
                    <div class="glass-card p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="small text-muted fw-semibold">${PF.esc(label)}</span>
                            <span class="kpi-icon ${cls}"><i class="bi ${icon}"></i></span>
                        </div>
                        <div class="fs-4 fw-bold">${val ?? 0}</div>
                    </div>
                </div>`).join(''));
        });
    }

    function loadCampaigns() {
        PF.api('GET', 'campaigns').done(res => {
            const list = res.campaigns || [];
            const prev = $('#queueCampaignFilter').val();
            const opts = ['<option value="">All Campaigns</option>'];
            list.forEach(c => opts.push(`<option value="${c.id}">${PF.esc(c.title)}</option>`));
            $('#queueCampaignFilter').html(opts.join('')).val(prev);

            $('#mgrCampaignsGrid').html(list.map(c => `
                <div class="col-md-6 col-xl-4">
                    <div class="glass-card p-3 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h3 class="h6 fw-bold mb-0">${PF.esc(c.title)}</h3>
                            ${PF.statusBadge(c.status)}
                        </div>
                        <div class="small text-muted mb-2">${PF.esc(c.category)} • ${c.fields.length} fields</div>
                        <div class="d-flex justify-content-between small">
                            <span>Queued: <strong>${c.queued_count}</strong></span>
                            <span>OTP: <strong>${c.provider_otp_enabled ? 'Provider API' : 'No'}</strong></span>
                        </div>
                    </div>
                </div>`).join('') || '<div class="col-12 text-center text-muted py-4">No campaigns assigned.</div>');
        });
    }

    function loadQueue(fromPoll = false) {
        const campaignId = $('#queueCampaignFilter').val();
        PF.api('GET', 'queue', campaignId ? { campaign_id: campaignId } : {}).done(res => {
            const nextSec = Number(res.poll_interval || 3);
            pollMs = Math.max(3000, nextSec * 1000);
            $('#mgrPollBadge').html(`<i class="bi bi-broadcast text-success me-1"></i>${nextSec}s Poll`);
            if (fromPoll && res.sync_token && res.sync_token === lastSyncToken) {
                return;
            }
            if (res.sync_token) lastSyncToken = res.sync_token;

            const list = res.queue || [];
            $('#mgrQueueBody').html(list.map(q => {
                const isMine = currentUser && Number(q.assigned_manager_id) === Number(currentUser.id);
                const canClaim = q.status === 'Queued';
                let btn = '';
                if (canClaim) {
                    btn = `<button class="btn btn-sm btn-gradient-primary btn-claim-row" data-id="${q.id}" data-ver="${q.lock_version || 1}">Claim</button>`;
                } else if (isMine || (currentUser && currentUser.role === 'super_admin')) {
                    btn = `<button class="btn btn-sm btn-outline-primary btn-open-proc" data-id="${q.id}">Process</button>`;
                } else {
                    btn = `<span class="badge text-bg-light border">Locked</span>`;
                }
                return `
                    <tr>
                        <td class="fw-bold">#${q.queue_position || '-'}</td>
                        <td><span class="badge text-bg-light border">P${q.priority || 1}</span></td>
                        <td class="mono fw-semibold">${PF.esc(q.app_uid)}</td>
                        <td>${PF.esc(q.campaign_title)}</td>
                        <td><div>${PF.esc(q.customer_name)}</div><div class="text-muted">${PF.esc(q.customer_mobile)}</div></td>
                        <td>${PF.esc(q.agent_name)}</td>
                        <td>${PF.esc(q.manager_name || '-')}</td>
                        <td>${q.lock_remaining_sec > 0 ? q.lock_remaining_sec + 's' : '-'}</td>
                        <td>${PF.statusBadge(q.status)}</td>
                        <td class="text-end">${btn}</td>
                    </tr>`;
            }).join('') || '<tr><td colspan="10" class="text-center text-muted py-4">Queue is empty.</td></tr>');
        });
    }

    $('#queueCampaignFilter').on('change', () => { lastSyncToken = ''; loadQueue(false); });

    function loadMyApplications() {
        PF.api('GET', 'applications', {
            mine: 1,
            search: $('#mgrAppSearch').val().trim(),
            status: $('#mgrAppStatus').val()
        }).done(res => {
            const list = res.applications || [];
            $('#mgrAppsBody').html(list.map(a => `
                <tr>
                    <td class="mono fw-semibold">${PF.esc(a.app_uid)}</td>
                    <td>${PF.esc(a.campaign_title)}</td>
                    <td><div>${PF.esc(a.customer_name)}</div><div class="text-muted">${PF.esc(a.customer_mobile)}</div></td>
                    <td>${PF.esc(a.agent_name)}</td>
                    <td>${PF.statusBadge(a.verification_status)}</td>
                    <td>${PF.statusBadge(a.status)}</td>
                    <td class="text-end"><button class="btn btn-sm btn-outline-primary btn-open-proc" data-id="${a.id}">Open</button></td>
                </tr>`).join('') || '<tr><td colspan="7" class="text-center text-muted py-4">No assigned applications.</td></tr>');
        });
    }

    $('#mgrAppSearch').on('input', loadMyApplications);
    $('#mgrAppStatus').on('change', loadMyApplications);

    $('#claimNextBtn').on('click', function () {
        const campaignId = $('#queueCampaignFilter').val();
        PF.api('POST', 'queue/claim', campaignId ? { campaign_id: Number(campaignId) } : {})
            .done(res => {
                PF.toast('Application claimed.');
                loadAll();
                if (res.application) openWorkspace(res.application.id, res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'No queued applications available.', 'warning'));
    });

    $(document).on('click', '.btn-claim-row', function () {
        const id = Number($(this).data('id'));
        const ver = Number($(this).data('ver') || 1);
        PF.api('POST', 'queue/claim', { application_id: id, lock_version: ver })
            .done(res => {
                PF.toast('Application locked and assigned to you.');
                loadAll();
                if (res.application) openWorkspace(id, res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to claim.', 'error'));
    });

    $(document).on('click', '.btn-open-proc', function () {
        openWorkspace(Number($(this).data('id')));
    });

    function renderWorkspace(a) {
        activeAppId = a.id;
        activeLockVersion = Number(a.lock_version || 1);
        $('#procTitle').text(`${a.app_uid} • ${a.campaign_title}`);
        $('#procSub').text(`Agent: ${a.agent_name} (${a.agent_mobile})`);
        $('#procCustomerName').text(a.customer_name);
        $('#procCustomerMeta').text(`${a.customer_mobile}${a.customer_email ? ' • ' + a.customer_email : ''}`);
        $('#procStatusBadge').html(PF.statusBadge(a.status));
        $('#procDynamicFields').html(PF.renderDynamicFormValues(a.fields, a.form_data, a.documents, PF.apiBase + '/documents'));

        if (a.provider_otp_enabled) {
            $('#procOtpCard').removeClass('d-none');
            $('#procOtpStatusBadge').html(PF.statusBadge(a.verification_status));
            if (a.sandbox_provider_otp) {
                $('#sandboxOtpAlert').removeClass('d-none').text('Sandbox Provider OTP: ' + a.sandbox_provider_otp);
            } else {
                $('#sandboxOtpAlert').addClass('d-none').text('');
            }
        } else {
            $('#procOtpCard').addClass('d-none');
        }

        $('#procNotesList').html((a.notes || []).map(n => {
            const isPub = Number(n.is_internal) === 0;
            const badge = isPub
                ? '<span class="badge text-bg-info ms-1">Agent Chat</span>'
                : '<span class="badge text-bg-secondary ms-1">Internal</span>';
            return `
            <li class="list-group-item px-1 ${isPub ? 'bg-info bg-opacity-10 rounded mb-1' : ''}">
                <div class="d-flex justify-content-between"><strong>${PF.esc(n.author_name)} ${badge}</strong><span class="text-muted">${PF.esc(n.created_at)}</span></div>
                <div>${PF.esc(n.note)}</div>
            </li>`;
        }).join('') || '<li class="list-group-item px-0 text-muted">No messages yet.</li>');

        $('#procHistoryList').html((a.history || []).map(h => `
            <li class="list-group-item px-0">
                <div><strong>${PF.esc(h.to_status)}</strong> <span class="text-muted">${PF.esc(h.actor_name || 'System')}</span></div>
                <div class="text-muted">${PF.esc(h.note || '')} • ${PF.esc(h.created_at)}</div>
            </li>`).join(''));
    }

    function openWorkspace(id, preloaded) {
        if (preloaded) {
            renderWorkspace(preloaded);
            processModal.show();
            return;
        }
        PF.api('GET', 'applications/' + id).done(res => {
            renderWorkspace(res.application);
            processModal.show();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to load application.', 'error'));
    }

    $(document).on('click', '.btn-proc-status', function () {
        if (!activeAppId) return;
        const status = $(this).data('status');
        PF.api('POST', `applications/${activeAppId}/status`, {
            status,
            note: $('#procNoteInput').val().trim(),
            lock_version: activeLockVersion
        }).done(res => {
            $('#procNoteInput').val('');
            PF.toast(`Status updated to ${status}.`);
            if (status === 'Queued') {
                processModal.hide();
            } else {
                renderWorkspace(res.application);
            }
            loadAll();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Status update failed.', 'error'));
    });

    $('#procNoteForm').on('submit', function (e) {
        e.preventDefault();
        if (!activeAppId) return;
        const isInternal = $('#procNoteVisibility').val() === '1' ? 1 : 0;
        PF.api('POST', `applications/${activeAppId}/notes`, {
            note: $('#procNoteInput').val().trim(),
            is_internal: isInternal
        })
            .done(res => {
                $('#procNoteInput').val('');
                renderWorkspace(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to add note.', 'error'));
    });

    $('#btnInitiateOtp').on('click', function () {
        if (!activeAppId) return;
        PF.api('POST', `applications/${activeAppId}/otp/initiate`, {})
            .done(res => {
                PF.toast('Official provider OTP initiated.');
                renderWorkspace(res.application);
                loadAll();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Provider OTP failed.', 'error'));
    });

    $('#btnConfirmOtp').on('click', function () {
        if (!activeAppId) return;
        const otp = $('#providerOtpInput').val().trim();
        PF.api('POST', `applications/${activeAppId}/otp/confirm`, { otp })
            .done(res => {
                $('#providerOtpInput').val('');
                PF.toast('Provider verification updated.');
                renderWorkspace(res.application);
                loadAll();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'OTP verification failed.', 'error'));
    });

    function loadNotifications() {
        PF.api('GET', 'notifications').done(res => {
            $('#mgrNotifsList').html((res.notifications || []).map(n => `
                <li class="list-group-item d-flex justify-content-between">
                    <div><div class="fw-semibold">${PF.esc(n.title)}</div><div class="text-muted">${PF.esc(n.body)}</div></div>
                    <small class="text-muted">${PF.esc(n.created_at)}</small>
                </li>`).join('') || '<li class="list-group-item text-center text-muted py-3">No notifications.</li>');
        });
    }

    $('#mgrMarkReadBtn').on('click', () => PF.api('POST', 'notifications/read-all', {}).done(loadNotifications));

    checkAuth();
});
