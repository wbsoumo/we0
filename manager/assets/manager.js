$(function () {
    'use strict';
    const PF = window.PulseFlow;

    let currentTab = 'dashboard';
    let currentUser = null;
    let pollTimer = null;
    let heartbeatTimer = null;
    let pollMs = 6000;
    let lastSyncToken = '';
    let lastQueueRowsSig = '';
    let lastChatSyncToken = '';
    let lastMyAppsSig = '';
    let lastDashSig = '';
    let lastTrendChartSig = '';
    let activeAppId = 0;
    let activeLockVersion = 0;
    let activeAppDetail = null;
    let mgrTrendChart = null;

    window.addEventListener('pf:unauthorized', () => {
        if (pollTimer) clearTimeout(pollTimer);
        if (heartbeatTimer) clearInterval(heartbeatTimer);
        if ($('#portalShell').is(':visible')) {
            $('#portalShell').addClass('d-none');
            $('#authGate').removeClass('d-none');
            PF.toast('Session expired. Please sign in again.', 'warning');
        }
    });

    const docPreviewModal = {
        show: () => $('#docPreviewModal').modal('show'),
        hide: () => $('#docPreviewModal').modal('hide')
    };
    const mgrInspectModal = {
        show: () => $('#mgrInspectModal').modal('show'),
        hide: () => $('#mgrInspectModal').modal('hide')
    };
    let inspectAppId = 0;
    let todayAttendance = null;
    let checkInPromptShown = false;
    const acknowledgedLeadIds = new Set();
    let hbNotifInitialized = false;
    let lastHbNotifId = 0;
    const seenNotifIds = new Set();
    let incomingLeadObj = null;
    let claimWaitTimer = null;
    let claimWaitIntervalSec = null;
    let claimWaitElapsed = 0;

    function playLeadAlertChime() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const beep = (freq, startOffset, dur) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.value = freq;
                gain.gain.setValueAtTime(0.14, ctx.currentTime + startOffset);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + startOffset + dur);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(ctx.currentTime + startOffset);
                osc.stop(ctx.currentTime + startOffset + dur);
            };
            beep(880, 0, 0.16);
            beep(1174.66, 0.18, 0.24);
        } catch (_) {}
    }

    function syncAttendanceUi(att, avail) {
        if (att) todayAttendance = att;
        const a = todayAttendance || {};
        const checkedIn = Boolean(a.checked_in_today);
        const $btn = $('#mgrAttendanceBtn');
        if (checkedIn) {
            const tStr = (a.checked_in_at || '').slice(11, 16) || 'Today';
            $btn.removeClass('btn-success').addClass('btn-outline-danger')
                .html(`<i class="fas fa-sign-out-alt mr-1"></i><span>Checked In ${PF.esc(tStr)} &bull; Check Out</span>`);
        } else {
            $btn.removeClass('btn-outline-danger').addClass('btn-success')
                .html('<i class="fas fa-user-check mr-1"></i><span>Mark Checked In</span>');
        }
        if (avail) {
            $('#managerAvailabilitySelect').val(checkedIn ? avail : 'offline');
        }
        if (currentUser && currentUser.role === 'backend_manager' && !checkedIn && !checkInPromptShown) {
            checkInPromptShown = true;
            $('#mgrCheckInDateLbl').text(`Date: ${a.work_date || new Date().toISOString().slice(0, 10)}`);
            $('#mgrCheckInModal').modal('show');
        }
    }

    function showIncomingLeadPopup(lead) {
        if (!lead || !lead.id) return;
        incomingLeadObj = lead;
        acknowledgedLeadIds.add(Number(lead.id));
        const isReverify = lead.status === 'Re-Verify' || lead.dispute_status === 'reverify';
        $('#incLeadModalTitle').text(isReverify ? 'Re-Verify Lead Assigned!' : 'New Incoming Lead Assigned!');
        $('#incLeadUid').text(lead.app_uid || ('#' + lead.id));
        $('#incLeadReverifyBadge').toggleClass('d-none', !isReverify);
        $('#incLeadComm').text(PF.money(lead.commission_snapshot || 0));
        $('#incLeadCamp').text(lead.campaign_title || 'Campaign Lead');
        $('#incLeadCustomer').text(lead.customer_name || '-');
        $('#incLeadMobile').text(lead.customer_mobile || '-');
        $('#incLeadReverifyNote').toggleClass('d-none', !isReverify || !lead.dispute_reason)
            .text(lead.dispute_reason ? ('Re-Verify Note: ' + lead.dispute_reason) : '');
        $('#incLeadAgent').text('Field Agent: ' + (lead.agent_name || '-'));
        $('#btnIncomingStartApp').find('span').text(isReverify ? 'Re-Verify & Start' : 'Start Application');
        playLeadAlertChime();
        $('#mgrIncomingLeadModal').modal('show');
    }

    function handleIncomingAssignedLeads(leads) {
        const curAvail = $('#managerAvailabilitySelect').val() || 'offline';
        if (curAvail !== 'online' || !todayAttendance?.checked_in_today) return;
        for (const lead of (leads || [])) {
            const lid = Number(lead.id);
            if (lid > 0 && !acknowledgedLeadIds.has(lid) && Number(activeAppId) !== lid) {
                showIncomingLeadPopup(lead);
                break;
            }
        }
    }

    function stopClaimWaitRadar() {
        if (claimWaitTimer) { clearTimeout(claimWaitTimer); claimWaitTimer = null; }
        if (claimWaitIntervalSec) { clearInterval(claimWaitIntervalSec); claimWaitIntervalSec = null; }
        $('#mgrClaimWaitModal').modal('hide');
    }

    function startClaimWaitRadar(campaignId) {
        stopClaimWaitRadar();
        claimWaitElapsed = 0;
        $('#mgrWaitElapsedTxt').text('00:00');
        $('#mgrClaimWaitModal').modal('show');
        claimWaitIntervalSec = setInterval(() => {
            claimWaitElapsed++;
            const mm = String(Math.floor(claimWaitElapsed / 60)).padStart(2, '0');
            const ss = String(claimWaitElapsed % 60).padStart(2, '0');
            $('#mgrWaitElapsedTxt').text(`${mm}:${ss}`);
        }, 1000);

        const tickClaim = () => {
            if (!$('#mgrClaimWaitModal').is(':visible')) return;
            PF.api('POST', 'queue/claim', campaignId ? { campaign_id: Number(campaignId) } : {})
                .done(res => {
                    stopClaimWaitRadar();
                    loadAll();
                    if (res.application) {
                        showIncomingLeadPopup(res.application);
                    }
                })
                .fail(() => {
                    if ($('#mgrClaimWaitModal').is(':visible')) {
                        claimWaitTimer = setTimeout(tickClaim, 2500);
                    }
                });
        };
        claimWaitTimer = setTimeout(tickClaim, 2200);
    }

    function checkAuth(forceFetch = false) {
        if (!forceFetch && $('meta[name="pf-has-session"]').attr('content') !== '1') {
            $('#portalShell').addClass('d-none');
            $('#authGate').removeClass('d-none');
            return;
        }
        PF.api('GET', 'auth/me').done(res => {
            if (!['backend_manager', 'super_admin'].includes(res.user.role)) {
                PF.toast('Manager or Super Admin access required.', 'error');
                $('#authGate').removeClass('d-none');
                return;
            }
            currentUser = res.user;
            PF.setCsrf(res.csrf_token);
            $('#managerUserName').text(res.user.full_name);
            $('#authGate').addClass('d-none');
            $('#portalShell').removeClass('d-none');
            if (window.PulseFlowPush) window.PulseFlowPush.init();
            syncAttendanceUi(res.user.today_attendance, res.user.availability_status);
            sendHeartbeat(res.user.today_attendance?.checked_in_today ? (res.user.availability_status || 'online') : 'offline');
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
            PF.toast('Signed in to Manager Desk.', 'success', 'Welcome Back');
            checkAuth(true);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Sign in failed.', 'error'));
    });

    $('#managerLogoutBtn').on('click', () => {
        const devUuid = window.PulseFlowPush ? window.PulseFlowPush.getDeviceUuid() : '';
        PF.api('POST', 'auth/logout', devUuid ? { device_uuid: devUuid } : {}).always(() => location.reload());
    });
    $('#mobileSidebarBtn').on('click', () => {
        $('#managerSidebar').toggleClass('open');
        $('#managerSidebarBackdrop').toggleClass('show', $('#managerSidebar').hasClass('open'));
    });
    $('#managerSidebarBackdrop').on('click', () => {
        $('#managerSidebar').removeClass('open');
        $('#managerSidebarBackdrop').removeClass('show');
    });

    function switchManagerTab(tab) {
        currentTab = tab;
        $('#managerNav a').removeClass('active');
        $(`#managerNav a[data-tab="${tab}"]`).addClass('active');
        $('.mgr-tab').addClass('d-none');
        $(`#tab-${tab}`).removeClass('d-none');
        $('#managerKpiRow').toggleClass('d-none', tab !== 'dashboard');
        const $navLink = $(`#managerNav a[data-tab="${tab}"]`);
        const navLabel = $navLink.find('p').clone().children().remove().end().text().trim() || $navLink.text().trim() || 'Workspace';
        $('#pageHeading').text(navLabel);
        if ($(window).width() < 992) {
            $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        }
        if (tab === 'workspace') {
            scheduleNextPoll();
        } else {
            loadAll();
            scheduleNextPoll();
        }
    }

    $('#managerNav a').on('click', function (e) {
        e.preventDefault();
        switchManagerTab($(this).data('tab'));
    });

    $('#wsBackBtn').on('click', () => switchManagerTab('queue'));

    function loadAll() {
        loadDashboard();
        if (currentTab === 'queue') loadQueue();
        if (currentTab === 'mine') loadMyApplications();
        if (currentTab === 'campaigns') loadCampaigns();
        if (currentTab === 'notifications') loadNotifications();
        if (currentTab === 'workspace' && activeAppId > 0) refreshWorkspace();
    }

    $('#refreshBtn').on('click', function () {
        loadAll();
        PF.toast('Manager workspace refreshed.', 'info', 'Synced');
    });

    function handleHeartbeatNotification(n) {
        if (!n || !n.id) {
            hbNotifInitialized = true;
            return;
        }
        const nid = Number(n.id);
        if (!hbNotifInitialized) {
            hbNotifInitialized = true;
            lastHbNotifId = nid;
            seenNotifIds.add(nid);
            return;
        }
        if (nid <= lastHbNotifId || seenNotifIds.has(nid)) {
            return;
        }
        lastHbNotifId = nid;
        seenNotifIds.add(nid);
        playLeadAlertChime();
        PF.toast(n.body || n.title, 'info', n.title || 'New Notification');
        if ('Notification' in window && Notification.permission === 'granted') {
            try {
                const icon = n.icon_url || ((PF.baseUrl || '') + '/assets/img/logo-pulseflow.png');
                const bn = new Notification(n.title || 'PulseFlow Alert', {
                    body: n.body || '',
                    icon,
                    tag: 'pf_notif_' + nid
                });
                bn.onclick = () => {
                    window.focus();
                    if (n.event_type === 'application_chat' && n.entity_type === 'application' && n.entity_id) {
                        window.open((PF.baseUrl || '') + '/session.php?app_id=' + n.entity_id, '_blank');
                    } else {
                        switchManagerTab('notifications');
                    }
                    bn.close();
                };
            } catch (_) {}
        }
        loadDashboard();
        if (currentTab === 'notifications') loadNotifications();
    }

    function sendHeartbeat(explicitAvailability) {
        const status = explicitAvailability || $('#managerAvailabilitySelect').val() || 'offline';
        PF.api('POST', 'manager/heartbeat', { availability_status: status }).done(res => {
            syncAttendanceUi(res.today_attendance, res.availability_status);
            if (Array.isArray(res.assigned_leads) && res.assigned_leads.length) {
                handleIncomingAssignedLeads(res.assigned_leads);
            }
            handleHeartbeatNotification(res.latest_unread_notification);
        });
    }

    function startHeartbeatTimer() {
        if (heartbeatTimer) clearInterval(heartbeatTimer);
        heartbeatTimer = setInterval(() => sendHeartbeat(), 15000);
    }

    function performCheckIn() {
        if (window.PulseFlowPush) {
            window.PulseFlowPush.requestAndSync(true);
        }
        PF.api('POST', 'manager/check-in', {}).done(res => {
            $('#mgrCheckInModal').modal('hide');
            syncAttendanceUi(res.today_attendance, res.availability_status || 'online');
            PF.toast('Checked in for today! You are now Online and ready for leads.', 'success', 'Checked In');
            if (Array.isArray(res.assigned_leads) && res.assigned_leads.length) {
                handleIncomingAssignedLeads(res.assigned_leads);
            }
            loadAll();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Check-in failed.', 'error'));
    }

    function performCheckOut() {
        PF.confirmDialog({
            title: 'Check Out for Today?',
            message: 'Checking out will set your status to Offline and stop incoming lead assignments & notifications.',
            tone: 'primary',
            confirmText: 'Check Out'
        }).done(() => {
            stopClaimWaitRadar();
            PF.api('POST', 'manager/check-out', {}).done(res => {
                syncAttendanceUi(res.today_attendance, 'offline');
                PF.toast('Checked out! Availability set Offline.', 'info', 'Checked Out');
                loadAll();
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Check-out failed.', 'error'));
        });
    }

    $('#btnConfirmCheckIn').on('click', performCheckIn);
    $('#mgrAttendanceBtn').on('click', () => {
        if (todayAttendance?.checked_in_today) performCheckOut();
        else performCheckIn();
    });

    $('#managerAvailabilitySelect').on('change', function () {
        const val = $(this).val();
        if (val !== 'offline' && currentUser?.role === 'backend_manager' && !todayAttendance?.checked_in_today) {
            $(this).val('offline');
            $('#mgrCheckInModal').modal('show');
            PF.toast('Please Mark Checked In first before going Online.', 'warning');
            return;
        }
        sendHeartbeat(val);
        const labels = {
            online: 'Online (ready for leads)',
            busy: 'Busy (paused new auto-assign)',
            take_break: 'Take Break (pending assignments returned to queue)',
            offline: 'Offline (locks released)'
        };
        PF.toast('Status: ' + (labels[val] || val), 'info');
        setTimeout(() => { lastSyncToken = ''; loadAll(); }, 300);
    });

    function getMgrPollInterval() {
        if (currentTab === 'workspace' && activeAppId > 0) return 2000;
        if (currentTab === 'queue') return Math.max(5000, pollMs);
        if (currentTab === 'mine') return 10000;
        return 30000; // Dashboard refreshes every 30s without resetting Chart.js
    }

    function scheduleNextPoll() {
        if (pollTimer) clearTimeout(pollTimer);
        pollTimer = setTimeout(() => {
            if (!document.hidden) {
                if (currentTab === 'workspace' && activeAppId > 0) {
                    refreshWorkspace(true);
                } else {
                    if (currentTab === 'dashboard') loadDashboard();
                    if (currentTab === 'queue') loadQueue(true);
                    if (currentTab === 'mine') loadMyApplications(true);
                }
            }
            scheduleNextPoll();
        }, getMgrPollInterval());
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && $('#portalShell').is(':visible')) {
            sendHeartbeat();
            if (currentTab === 'workspace' && activeAppId > 0) refreshWorkspace(true);
            else if (currentTab === 'queue') loadQueue(true);
            else if (currentTab === 'mine') loadMyApplications(true);
            else if (currentTab === 'dashboard') loadDashboard();
            scheduleNextPoll();
        }
    });

    function startPolling() {
        pollMs = 6000;
        scheduleNextPoll();
    }

    function updateMgrSidebarCounters(c, activeAssigned, maxLeads) {
        $('#mgrLoadBadge').text(`Load: ${activeAssigned ?? 0}/${maxLeads ?? 5}`);
        if (!c) return;
        const setBadge = (sel, count) => {
            const n = Number(count || 0);
            $(sel).text(n).toggleClass('d-none', n <= 0);
        };
        setBadge('#mgrNavQueueBadge', c.pending_queue);
        setBadge('#mgrNavMineBadge', c.assigned_active);
        setBadge('#mgrNavNotifBadge', c.unread_notifications);
    }

    function loadDashboard(force = false) {
        PF.api('GET', 'dashboard').done(res => {
            const m = res.metrics || {};
            const p = res.profile || {};
            updateMgrSidebarCounters(res.sidebar_counts, res.assigned_active, p.max_active_leads);
            const sig = JSON.stringify([res.assigned_active, res.pending_queue, m, res.daily_trend, res.assigned_campaigns, res.recent_applications]);
            if (!force && sig === lastDashSig) {
                return;
            }
            lastDashSig = sig;
            const cards = [
                ['Assigned Active', `${res.assigned_active ?? 0} / ${p.max_active_leads ?? 5}`, 'fas fa-briefcase', 'kpi-blue'],
                ['Pending Queue', res.pending_queue, 'fas fa-layer-group', 'kpi-amber'],
                ['Today / Target', `${m.today_completed ?? 0} / ${m.daily_target ?? 10}`, 'fas fa-check-circle', 'kpi-emerald'],
                ['Month / Target', `${m.month_completed ?? 0} / ${m.monthly_target ?? 200}`, 'fas fa-chart-line', 'kpi-violet']
            ];
            $('#managerKpiRow').html(cards.map(([label, val, icon, cls]) => `
                <div class="col-6 col-lg-3 mb-3">
                    <div class="pf-kpi-card">
                        <div class="pf-kpi-head">
                            <span class="pf-kpi-label">${PF.esc(label)}</span>
                            <span class="kpi-icon ${cls}"><i class="${icon}"></i></span>
                        </div>
                        <div class="pf-kpi-val">${PF.esc(val ?? 0)}</div>
                    </div>
                </div>`).join(''));

            const dPct = Number(m.daily_progress_pct ?? 0);
            const mPct = Number(m.monthly_progress_pct ?? 0);
            $('#mgrDailyTargetText').text(`${m.today_completed ?? 0} / ${m.daily_target ?? 10} (${dPct}%)`);
            $('#mgrDailyTargetBar').css('width', `${dPct}%`);
            $('#mgrMonthlyTargetText').text(`${m.month_completed ?? 0} / ${m.monthly_target ?? 200} (${mPct}%)`);
            $('#mgrMonthlyTargetBar').css('width', `${mPct}%`);

            const outcomes = [
                ['Approved', m.approved_count ?? 0, 'text-success'],
                ['Pending Review', m.pending_review_count ?? 0, 'text-warning'],
                ['On Hold', m.on_hold_count ?? 0, 'text-secondary'],
                ['Rejected', m.rejected_count ?? 0, 'text-danger'],
                ['OTPs Handled', m.otp_requests_handled ?? 0, 'text-primary'],
                ['Completion Rate', (m.completion_rate_pct ?? 0) + '%', 'text-success']
            ];
            $('#mgrOutcomeMiniRow').html(outcomes.map(([lbl, v, cls]) => `
                <div class="col-4 mb-2">
                    <div class="pf-inset-card p-2">
                        <div class="text-muted" style="font-size:0.72rem;">${PF.esc(lbl)}</div>
                        <div class="font-weight-bold ${cls}">${PF.esc(v)}</div>
                    </div>
                </div>`).join(''));

            renderTrendChart(res.daily_trend || []);

            const permLabels = [
                ['can_view_leads', 'Leads'], ['can_view_customer', 'Customer'], ['can_view_docs', 'Docs'],
                ['can_chat', 'Chat'], ['can_request_otp', 'Req OTP'], ['can_mark_wrong_otp', 'Wrong OTP'],
                ['can_update_status', 'Status'], ['can_complete', 'Complete'], ['can_push_admin_review', 'Review'],
                ['can_direct_approve', 'Direct Appr'], ['can_approve_with_credit', 'Appr+Credit'],
                ['can_reject', 'Reject'], ['can_hold', 'Hold']
            ];
            $('#mgrDashCampaignsBody').html((res.assigned_campaigns || []).map(c => {
                const badges = permLabels
                    .filter(([k]) => Number(c[k]) === 1)
                    .map(([, l]) => `<span class="badge badge-light border mr-1 mb-1">${PF.esc(l)}</span>`)
                    .join('');
                return `
                    <tr>
                        <td><div class="font-weight-bold">${PF.esc(c.title)}</div><div class="mt-1">${PF.statusBadge(c.status)}</div></td>
                        <td class="text-nowrap">${c.total_assigned || 0} / <strong>${c.total_completed || 0}</strong></td>
                        <td>${badges || '<span class="text-muted">None</span>'}</td>
                    </tr>`;
            }).join('') || '<tr><td colspan="3" class="text-center text-muted py-3">Default access to live campaigns.</td></tr>');

            $('#mgrDashRecentBody').html((res.recent_applications || []).slice(0, 8).map(a => `
                <tr>
                    <td><div class="mono font-weight-bold">${PF.esc(a.app_uid)}</div><div class="text-muted">${PF.esc(a.customer_name)}</div></td>
                    <td>${PF.esc(a.campaign_title)}</td>
                    <td>${renderMgrStatusCell(a)}</td>
                    <td class="text-right">${renderMgrRowButtons(a)}</td>
                </tr>`).join('') || '<tr><td colspan="4" class="text-center text-muted py-3">No leads handled yet.</td></tr>');
        });
    }

    function renderTrendChart(rows) {
        const ctx = document.getElementById('mgrTrendChart');
        if (!ctx || typeof Chart === 'undefined') return;
        const labels = rows.map(r => r.label);
        const completed = rows.map(r => Number(r.completed || 0));
        const target = rows.map(r => Number(r.target || 0));
        const chartSig = JSON.stringify([labels, completed, target]);
        if (mgrTrendChart && chartSig === lastTrendChartSig) {
            return;
        }
        lastTrendChartSig = chartSig;
        if (mgrTrendChart) {
            mgrTrendChart.data.labels = labels;
            mgrTrendChart.data.datasets[0].data = completed;
            mgrTrendChart.data.datasets[1].data = target;
            mgrTrendChart.update('none');
            return;
        }
        mgrTrendChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels,
                datasets: [
                    { label: 'Completed', data: completed, backgroundColor: 'rgba(16, 185, 129, 0.84)', borderRadius: 6, barPercentage: 0.56 },
                    { label: 'Daily Target', data: target, type: 'line', borderColor: '#4f46e5', borderDash: [5, 4], pointRadius: 2.5, tension: 0.25 }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                animation: { duration: 280 },
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8 } } },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: 'rgba(15, 23, 42, 0.05)' } }
                }
            }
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
                <div class="col-md-6 col-xl-4 mb-3">
                    <div class="card card-outline card-primary h-100 mb-0">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <h3 class="h6 font-weight-bold mb-0 mr-2">${PF.esc(c.title)}</h3>
                                ${PF.statusBadge(c.status)}
                            </div>
                            <div class="small text-muted mb-3">${PF.esc(c.category)} &bull; ${c.fields.length} fields</div>
                            <div class="d-flex justify-content-between small pt-2 border-top">
                                <span>Queued: <strong>${c.queued_count}</strong></span>
                                <span>OTP: <strong>${c.provider_otp_enabled ? 'Provider API' : 'No'}</strong></span>
                            </div>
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
            $('#mgrPollBadge').html(`<span class="pf-live-dot"></span><span>${nextSec}s Poll</span>`);
            if (fromPoll && res.sync_token && res.sync_token === lastSyncToken) {
                return;
            }
            if (res.sync_token) lastSyncToken = res.sync_token;

            const list = res.queue || [];
            const rowSig = JSON.stringify(list.map(q => [q.id, q.queue_position, q.priority, q.assigned_manager_id, q.status, q.lock_version]));
            if (fromPoll && rowSig === lastQueueRowsSig) {
                list.forEach(q => {
                    $(`#mgrQueueBody tr[data-app-id="${q.id}"] .pf-lock-ttl`).text(q.lock_remaining_sec > 0 ? q.lock_remaining_sec + 's' : '-');
                });
                return;
            }
            lastQueueRowsSig = rowSig;
            $('#mgrQueueBody').html(list.map(q => {
                const isMine = currentUser && Number(q.assigned_manager_id) === Number(currentUser.id);
                const isReverify = q.status === 'Re-Verify' || q.dispute_status === 'reverify';
                const canClaim = (q.status === 'Queued' || q.status === 'Re-Verify') && !q.assigned_manager_id;
                let btn = '';
                if (canClaim) {
                    btn = `<button class="btn btn-sm btn-outline-secondary btn-mgr-inspect" data-id="${q.id}">Inspect</button><button class="btn btn-sm btn-gradient-primary btn-claim-row" data-id="${q.id}" data-ver="${q.lock_version || 1}">${isReverify ? 'Claim Re-Verify' : 'Claim'}</button>`;
                } else if (isMine || (currentUser && currentUser.role === 'super_admin')) {
                    const startBtn = isReverify
                        ? `<button class="btn btn-sm btn-gradient-emerald btn-mgr-row-start" data-id="${q.id}" data-label="${PF.esc(q.app_uid + ' • ' + q.campaign_title)}"><i class="fas fa-play-circle mr-1"></i><span>Re-Verify &amp; Start</span></button>`
                        : '';
                    btn = `${startBtn}<button class="btn btn-sm btn-outline-secondary btn-mgr-inspect" data-id="${q.id}">Inspect</button><button class="btn btn-sm btn-outline-primary btn-open-proc" data-id="${q.id}">${isReverify ? 'Open' : 'Process'}</button>`;
                } else {
                    btn = `<span class="badge badge-light border">Locked</span>`;
                }
                return `
                    <tr data-app-id="${q.id}">
                        <td class="font-weight-bold">${q.queue_position ? ('#' + q.queue_position) : (isReverify ? '<span class="badge badge-warning">Re-Verify</span>' : '<span class="badge badge-status pf-pill-indigo">Active</span>')}</td>
                        <td><span class="badge badge-light border">P${q.priority || 1}</span></td>
                        <td class="mono font-weight-bold">${PF.esc(q.app_uid)}</td>
                        <td><div>${PF.esc(q.campaign_title)}</div>${isReverify && q.dispute_reason ? `<div class="text-warning small">${PF.esc(q.dispute_reason)}</div>` : ''}</td>
                        <td><div>${PF.esc(q.customer_name)}</div><div class="text-muted">${PF.esc(q.customer_mobile)}</div></td>
                        <td>${PF.esc(q.agent_name)}</td>
                        <td>${PF.esc(q.manager_name || (canClaim ? 'Open to Claim' : '-'))}</td>
                        <td class="pf-lock-ttl">${q.lock_remaining_sec > 0 ? q.lock_remaining_sec + 's' : '-'}</td>
                        <td>${PF.statusBadge(q.status)}</td>
                        <td class="text-right"><div class="pf-actions">${btn}</div></td>
                    </tr>`;
            }).join('') || '<tr><td colspan="10" class="text-center text-muted py-4">Queue is empty.</td></tr>');
        });
    }

    $('#queueCampaignFilter').on('change', () => { lastSyncToken = ''; lastQueueRowsSig = ''; loadQueue(false); });

    function renderMgrStatusCell(a) {
        const isApproved = a.status === 'Approved';
        const isDisputeOpen = a.dispute_status === 'open';
        let menu = '';
        if (isApproved) {
            menu = `
                <div class="btn-group ml-1">
                    <button type="button" class="btn btn-xs btn-outline-secondary border-0" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="Approved Lead Actions">
                        <i class="fas fa-ellipsis-v"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-right">
                        ${isDisputeOpen
                            ? '<span class="dropdown-item-text text-danger small font-weight-bold"><i class="fas fa-exclamation-triangle mr-1"></i>Dispute Raised</span>'
                            : `<a class="dropdown-item text-danger btn-raise-dispute" href="#" data-id="${a.id}" data-uid="${PF.esc(a.app_uid)}"><i class="fas fa-exclamation-triangle mr-2"></i>Raise Dispute</a>`}
                    </div>
                </div>`;
        }
        return `<div class="d-inline-flex align-items-center">${PF.statusBadge(a.status)}${isDisputeOpen ? ' <span class="badge badge-danger ml-1">Dispute</span>' : ''}${menu}</div>`;
    }

    function renderMgrRowButtons(a) {
        const isCompleted = Boolean(a.is_session_completed || a.completed_at || a.agent_completed_at);
        const canStart = a.status !== 'Approved' && a.status !== 'Rejected' && !isCompleted;
        const startBtn = canStart
            ? `<button class="btn btn-sm btn-gradient-emerald btn-mgr-row-start" data-id="${a.id}" data-label="${PF.esc(a.app_uid + ' • ' + a.campaign_title)}"><i class="fas fa-play-circle mr-1"></i><span>${a.status === 'Re-Verify' ? 'Re-Verify &amp; Start' : 'Start Application'}</span></button>`
            : '';
        return `<div class="pf-actions">${startBtn}<button class="btn btn-sm btn-outline-secondary btn-mgr-inspect" data-id="${a.id}">Inspect</button><button class="btn btn-sm btn-outline-primary btn-open-proc" data-id="${a.id}">Open</button></div>`;
    }

    function loadMyApplications(fromPoll = false) {
        PF.api('GET', 'applications', {
            mine: 1,
            search: $('#mgrAppSearch').val().trim(),
            status: $('#mgrAppStatus').val()
        }).done(res => {
            const list = res.applications || [];
            const sig = JSON.stringify(list.map(a => [a.id, a.status, a.dispute_status, a.verification_status, a.lock_version, a.completed_at]));
            if (fromPoll && sig === lastMyAppsSig) {
                return;
            }
            lastMyAppsSig = sig;
            $('#mgrAppsBody').html(list.map(a => `
                <tr>
                    <td class="mono font-weight-bold">${PF.esc(a.app_uid)}</td>
                    <td>${PF.esc(a.campaign_title)}</td>
                    <td><div>${PF.esc(a.customer_name)}</div><div class="text-muted">${PF.esc(a.customer_mobile)}</div></td>
                    <td>${PF.esc(a.agent_name)}</td>
                    <td>${PF.statusBadge(a.verification_status)}</td>
                    <td>${renderMgrStatusCell(a)}</td>
                    <td class="text-right">${renderMgrRowButtons(a)}</td>
                </tr>`).join('') || '<tr><td colspan="7" class="text-center text-muted py-4">No assigned applications.</td></tr>');
        });
    }

    $('#mgrAppSearch').on('input', loadMyApplications);
    $('#mgrAppStatus').on('change', loadMyApplications);

    $('#claimNextBtn').on('click', function () {
        if (currentUser?.role === 'backend_manager' && !todayAttendance?.checked_in_today) {
            $('#mgrCheckInModal').modal('show');
            PF.toast('Mark Checked In first before claiming leads.', 'warning');
            return;
        }
        const curAvail = $('#managerAvailabilitySelect').val() || 'offline';
        if (curAvail !== 'online') {
            $('#managerAvailabilitySelect').val('online');
            sendHeartbeat('online');
        }
        const campaignId = $('#queueCampaignFilter').val();
        PF.api('POST', 'queue/claim', campaignId ? { campaign_id: Number(campaignId) } : {})
            .done(res => {
                loadAll();
                if (res.application) {
                    showIncomingLeadPopup(res.application);
                }
            })
            .fail(xhr => {
                const msg = xhr.responseJSON?.message || '';
                if (msg.toLowerCase().includes('maximum active workload')) {
                    PF.toast(msg, 'warning');
                } else {
                    startClaimWaitRadar(campaignId);
                }
            });
    });

    $('#btnStopClaimWait').on('click', stopClaimWaitRadar);

    $('#btnIncomingStartApp').on('click', function () {
        if (!incomingLeadObj) return;
        const l = incomingLeadObj;
        $('#mgrIncomingLeadModal').modal('hide');
        PF.startApplicationSessionFlow(l.id, `${l.app_uid} • ${l.campaign_title}`, () => loadAll());
    });

    $('#btnIncomingInspect').on('click', function () {
        if (!incomingLeadObj) return;
        const id = Number(incomingLeadObj.id);
        $('#mgrIncomingLeadModal').modal('hide');
        openWorkspace(id);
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
        activeAppDetail = a;
        activeLockVersion = Number(a.lock_version || 1);
        lastChatSyncToken = a.chat_sync_token || '';
        $('#mgrWorkspaceNavItem').removeClass('d-none');
        $('#procTitle').text(`${a.app_uid} • ${a.campaign_title}`);
        $('#procSub').text(`Agent: ${a.agent_name} (${a.agent_mobile})`);
        $('#wsChatAgentName').text(a.agent_name || 'Field Agent');
        $('#wsChatAgentMeta').text(`${a.agent_mobile || ''} • Live Chat (2s Sync)`);
        $('#wsLockBadge').text(a.lock_remaining_sec > 0 ? `Lock: ${a.lock_remaining_sec}s` : (a.manager_name ? `Mgr: ${a.manager_name}` : 'Unlocked'));
        $('#procCustomerName').text(a.customer_name);
        $('#procCustomerMeta').text(`${a.customer_mobile}${a.customer_email ? ' • ' + a.customer_email : ''}`);
        $('#procStatusBadge').html(PF.statusBadge(a.status));

        const isCompleted = Boolean(a.is_session_completed || a.completed_at || a.agent_completed_at);
        const isApproved = a.status === 'Approved';
        const canStart = !isApproved && a.status !== 'Rejected' && !isCompleted;
        $('#wsStartSessionBtn')
            .toggleClass('d-none', !canStart)
            .find('span').text(a.status === 'Re-Verify' ? 'Re-Verify & Start Application' : 'Start Application');
        $('#wsApprovedMenuWrap').toggleClass('d-none', !isApproved);
        $('#wsRaiseDisputeMenuItem')
            .data('id', a.id)
            .data('uid', a.app_uid)
            .toggleClass('disabled', a.dispute_status === 'open')
            .html(a.dispute_status === 'open'
                ? '<i class="fas fa-exclamation-triangle mr-2"></i>Dispute Already Raised'
                : '<i class="fas fa-exclamation-triangle mr-2"></i>Raise Dispute');

        $('#wsDisputeStatusCard').toggleClass('d-none', a.dispute_status !== 'open' && a.dispute_status !== 'reverify' && a.status !== 'Re-Verify');
        if (a.dispute_status === 'open' || a.dispute_status === 'reverify' || a.status === 'Re-Verify') {
            const prefix = (a.status === 'Re-Verify' || a.dispute_status === 'reverify') ? 'Re-Verify Required — Click "Re-Verify & Start Application" to reopen session. ' : '';
            $('#wsDisputeStatusText').text(prefix + (a.dispute_reason || 'Admin reopened this application for re-verification.'));
        }

        const nonFileFields = (a.fields || []).filter(f => f.field_type !== 'file');
        $('#procDynamicFields').html(nonFileFields.length
            ? nonFileFields.map(f => `
                <div class="col-12 mb-2">
                    <div class="pf-inset-card p-2 small d-flex justify-content-between align-items-center">
                        <span class="text-muted mr-2">${PF.esc(f.label)}</span>
                        <span class="font-weight-bold text-right">${PF.esc((a.form_data || {})[f.field_key] ?? '-')}</span>
                    </div>
                </div>`).join('')
            : '<div class="col-12 small text-muted">No extra text fields.</div>');

        const canViewDocs = !a.manager_permissions || a.manager_permissions.can_view_docs;
        const docs = a.documents || [];
        $('#wsDocsSidebar').html(!canViewDocs
            ? '<div class="col-12 small text-danger">Document viewing restricted by Admin.</div>'
            : (docs.length
                ? docs.map(d => {
                    const url = `${PF.apiBase}/documents/${d.id}`;
                    const isImg = (d.mime_type || '').startsWith('image/');
                    return `
                        <div class="col-6 mb-2">
                            <div class="doc-preview-tile text-center">
                                <a href="#" class="btn-doc-preview text-decoration-none d-block" data-url="${PF.esc(url)}" data-name="${PF.esc(d.original_name)}" data-img="${isImg ? '1' : '0'}">
                                    ${isImg
                            ? `<img src="${PF.esc(url)}" class="img-fluid rounded mb-1" style="height:78px;width:100%;object-fit:cover;">`
                            : `<div class="py-3 text-primary"><i class="fas fa-file-pdf fa-2x"></i></div>`}
                                    <div class="small font-weight-bold text-truncate text-dark">${PF.esc(d.field_key)}</div>
                                    <div class="text-muted text-truncate" style="font-size:0.7rem;">${PF.esc(d.original_name)}</div>
                                </a>
                            </div>
                        </div>`;
                }).join('')
                : '<div class="col-12 small text-muted">No documents uploaded.</div>'));

        // OTP History (read-only view; live OTP request is in /session.php after Start Application)
        const otpReqs = a.otp_requests || [];
        $('#wsOtpCountBadge').text(`${otpReqs.length}`);
        $('#wsOtpRequestsList').html(otpReqs.length
            ? otpReqs.map(o => `
                <div class="pf-inset-card p-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="mono font-weight-bold">#${o.sequence_no} ${PF.esc(o.request_uid)}</span>
                        ${PF.statusBadge(o.status)}
                    </div>
                    <div class="text-muted mb-1">${PF.esc(o.purpose_label)}</div>
                    ${o.wrong_reason ? `<div class="text-danger mb-1">Reason: ${PF.esc(o.wrong_reason)}</div>` : ''}
                </div>`).join('')
            : '<div class="text-muted">No OTP requests logged.</div>');

        const latestHist = (a.history || [])[0] || null;
        $('#wsLatestActivityBox').html(latestHist
            ? `<div class="d-flex justify-content-between align-items-center">
                    <span class="font-weight-bold text-primary">${PF.esc(latestHist.to_status)}${latestHist.actor_name ? ' • ' + PF.esc(latestHist.actor_name) : ''}</span>
                    <span class="text-muted">${PF.esc(latestHist.created_at || '')}</span>
               </div>
               <div class="text-muted mt-1">${PF.esc(latestHist.note || 'Status updated')}</div>`
            : '<span class="text-muted">No activity recorded yet.</span>');

        const allNotes = a.notes || [];
        const internalNotes = allNotes.filter(n => Number(n.is_internal) === 1);

        $('#wsInternalNotesList').html(internalNotes.map(n => `
            <li class="list-group-item px-0">
                <div class="d-flex justify-content-between"><strong>${PF.esc(n.author_name)}</strong><span class="text-muted">${PF.esc(n.created_at)}</span></div>
                <div>${PF.esc(n.note)}</div>
            </li>`).join('') || '<li class="list-group-item px-0 text-muted">No internal remarks.</li>');

        $('#procHistoryList').html((a.history || []).map(h => `
            <li class="list-group-item px-0">
                <div><strong>${PF.esc(h.to_status)}</strong> <span class="text-muted">${PF.esc(h.actor_name || 'System')}</span></div>
                <div class="text-muted">${PF.esc(h.note || '')} • ${PF.esc(h.created_at)}</div>
            </li>`).join(''));
    }

    $(document).on('click', '.btn-mgr-inspect', function () {
        const id = Number($(this).data('id'));
        inspectAppId = id;
        PF.api('GET', `applications/${id}`, { _t: Date.now() }).done(res => {
            const a = res.application;
            if (!a) return;
            $('#mgrInspectTitle').text(`${a.app_uid} • ${a.campaign_title}`);
            $('#mgrInspectSub').text(`Status: ${a.status} • Agent: ${a.agent_name || '-'} (${a.agent_mobile || '-'})`);
            const fieldsHtml = PF.renderDynamicFormValues(a.fields || [], a.form_data || {}, a.documents || [], `${PF.apiBase}/documents`);
            $('#mgrInspectBody').html(`
                <div class="pf-inset-card p-3 mb-3">
                    <div class="row small">
                        <div class="col-md-4"><div class="text-muted">Customer Name</div><div class="font-weight-bold">${PF.esc(a.customer_name)}</div></div>
                        <div class="col-md-4"><div class="text-muted">Customer Mobile</div><div class="font-weight-bold mono">${PF.esc(a.customer_mobile)}</div></div>
                        <div class="col-md-4"><div class="text-muted">Status</div><div>${PF.statusBadge(a.status)}</div></div>
                    </div>
                </div>
                <div class="row">${fieldsHtml}</div>
            `);
            const isCompleted = Boolean(a.is_session_completed || a.completed_at || a.agent_completed_at);
            const canStart = a.status !== 'Approved' && a.status !== 'Rejected' && !isCompleted;
            $('#mgrInspectStartBtn')
                .toggleClass('d-none', !canStart)
                .find('span').text(a.status === 'Re-Verify' ? 'Re-Verify & Start Application' : 'Start Application');
            $('#mgrInspectDisputeBtn')
                .toggleClass('d-none', a.status !== 'Approved' || a.dispute_status === 'open')
                .data('id', a.id)
                .data('uid', a.app_uid);
            mgrInspectModal.show();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to load lead details.', 'error'));
    });

    $(document).on('click', '.btn-mgr-row-start', function () {
        const id = Number($(this).data('id'));
        const label = $(this).data('label') || ('Application #' + id);
        PF.startApplicationSessionFlow(id, label, () => loadAll());
    });

    $(document).on('click', '.btn-raise-dispute, #mgrInspectDisputeBtn', function (e) {
        e.preventDefault();
        if ($(this).hasClass('disabled')) return;
        const id = Number($(this).data('id') || activeAppId || inspectAppId);
        const uid = $(this).data('uid') || '';
        if (!id) return;
        mgrInspectModal.hide();
        PF.confirmDialog({
            title: `Raise Dispute ${uid ? '(' + uid + ')' : ''}`,
            message: 'Raise a dispute on this approved application? Admin will review and can open Re-Verify.',
            tone: 'danger',
            showInput: true,
            requireInput: true,
            inputLabel: 'Dispute Reason',
            placeholder: 'Explain why this approved application needs re-verification...',
            confirmText: 'Raise Dispute'
        }).done(reason => {
            PF.api('POST', `applications/${id}/dispute`, { reason }).done(res => {
                PF.toast('Dispute raised and sent directly to Admin panel.', 'warning', 'Dispute Raised');
                if (activeAppId === id && res.application) renderWorkspace(res.application);
                loadAll();
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to raise dispute.', 'error'));
        });
    });

    $('#mgrInspectOpenWsBtn').on('click', function () {
        mgrInspectModal.hide();
        if (inspectAppId > 0) openWorkspace(inspectAppId);
    });

    $('#mgrInspectStartBtn').on('click', function () {
        if (!inspectAppId) return;
        const label = $('#mgrInspectTitle').text();
        mgrInspectModal.hide();
        PF.startApplicationSessionFlow(inspectAppId, label, () => loadAll());
    });

    $('#wsStartSessionBtn').on('click', function () {
        if (!activeAppId) return;
        PF.startApplicationSessionFlow(activeAppId, $('#procTitle').text(), a => {
            if (a) renderWorkspace(a);
            loadAll();
        });
    });

    function refreshWorkspace(fromPoll = false) {
        if (!activeAppId) return;
        PF.api('GET', `applications/${activeAppId}`, { mark_read: 1, _t: Date.now() }).done(res => {
            const a = res.application;
            if (fromPoll && a.chat_sync_token && a.chat_sync_token === lastChatSyncToken) {
                return;
            }
            renderWorkspace(a);
        });
    }

    function openWorkspace(id, preloaded) {
        activeAppId = id;
        lastChatSyncToken = '';
        switchManagerTab('workspace');
        if (preloaded) {
            renderWorkspace(preloaded);
            PF.api('POST', `applications/${id}/chat/read`, {}).done(r => {
                if (r.application && activeAppId === id) renderWorkspace(r.application);
            });
            return;
        }
        refreshWorkspace(false);
    }

    $(document).on('click', '.btn-doc-preview', function (e) {
        e.preventDefault();
        const url = $(this).data('url');
        const name = $(this).data('name');
        const isImg = $(this).data('img') === '1' || $(this).data('img') === 1;
        $('#docModalTitle').text(name);
        $('#docModalDownloadBtn').attr('href', url).attr('download', name);
        if (isImg) {
            $('#docModalPdfNotice').addClass('d-none');
            $('#docModalImg').attr('src', url).removeClass('d-none');
        } else {
            $('#docModalImg').addClass('d-none');
            $('#docModalOpenLink').attr('href', url);
            $('#docModalPdfNotice').removeClass('d-none');
        }
        docPreviewModal.show();
    });

    $(document).on('click', '.btn-final-action', function () {
        if (!activeAppId) return;
        const action = $(this).data('action');
        const initialNote = $('#wsInternalNoteInput').val().trim();

        const runFinal = (finalNote) => {
            PF.api('POST', `applications/${activeAppId}/final-action`, {
                action,
                note: finalNote,
                lock_version: activeLockVersion
            }).done(res => {
                $('#wsInternalNoteInput').val('');
                PF.toast('Lead final action recorded.');
                renderWorkspace(res.application);
                loadDashboard(true);
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
        };

        if (action === 'reject') {
            PF.confirmDialog({
                title: 'Reject Application',
                message: 'Are you sure you want to reject this lead?',
                tone: 'danger',
                showInput: !initialNote,
                requireInput: !initialNote,
                inputLabel: 'Rejection Reason',
                placeholder: 'Enter clear rejection reason...',
                confirmText: 'Reject Lead'
            }).done(val => runFinal(initialNote || val));
            return;
        }
        if (action === 'hold' && !initialNote) {
            PF.confirmDialog({
                title: 'Put Lead On Hold',
                message: 'Place this lead on hold?',
                showInput: true,
                requireInput: false,
                inputLabel: 'Hold Reason (optional)',
                placeholder: 'Optional note...',
                confirmText: 'Put On Hold'
            }).done(val => runFinal(val));
            return;
        }
        if (action === 'approve_with_credit') {
            PF.confirmDialog({
                title: 'Approve & Credit Commission',
                message: 'Approve this lead and credit the campaign commission to the agent wallet?',
                tone: 'emerald',
                confirmText: 'Approve & Credit'
            }).done(() => runFinal(initialNote));
            return;
        }
        if (action === 'direct_approve') {
            PF.confirmDialog({
                title: 'Direct Approve Lead',
                message: 'Directly approve this lead without wallet credit?',
                confirmText: 'Direct Approve'
            }).done(() => runFinal(initialNote));
            return;
        }
        runFinal(initialNote);
    });

    $('#btnRequestCustomerOtp').on('click', function () {
        if (!activeAppId) return;
        const purpose = $('#wsOtpPurposeInput').val().trim() || 'Customer Verification OTP';
        PF.api('POST', `applications/${activeAppId}/otp-requests`, { purpose_label: purpose })
            .done(res => {
                PF.toast('OTP request sent to Agent App.');
                renderWorkspace(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to request OTP.', 'error'));
    });

    $(document).on('click', '.btn-otp-wrong', function () {
        if (!activeAppId) return;
        const reqId = Number($(this).data('req-id'));
        PF.confirmDialog({
            title: 'Mark OTP Incorrect',
            message: 'Notify the agent and automatically issue a fresh OTP retry request?',
            tone: 'danger',
            showInput: true,
            requireInput: false,
            defaultValue: 'Incorrect OTP',
            inputLabel: 'Reason',
            placeholder: 'e.g. OTP expired or mismatch',
            confirmText: 'Flag & Reissue'
        }).done(val => {
            PF.api('POST', `applications/${activeAppId}/otp-requests/${reqId}/wrong`, { reason: val || 'Incorrect OTP', auto_reissue: true })
                .done(res => {
                    PF.toast('Wrong OTP alert + retry request sent to Agent.');
                    renderWorkspace(res.application);
                })
                .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
        });
    });

    $(document).on('click', '.btn-otp-verify', function () {
        if (!activeAppId) return;
        const reqId = Number($(this).data('req-id'));
        PF.api('POST', `applications/${activeAppId}/otp-requests/${reqId}/verify`, {})
            .done(res => {
                PF.toast('OTP marked verified.');
                renderWorkspace(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
    });

    $(document).on('click', '.btn-otp-cancel', function () {
        if (!activeAppId) return;
        const reqId = Number($(this).data('req-id'));
        PF.api('POST', `applications/${activeAppId}/otp-requests/${reqId}/cancel`, {})
            .done(res => {
                PF.toast('OTP request cancelled.');
                renderWorkspace(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Cancel failed.', 'error'));
    });

    $(document).on('click', '.btn-proc-status', function () {
        if (!activeAppId) return;
        const status = $(this).data('status');
        if (status === 'Processing Completed') {
            const a = activeAppDetail || {};
            const perms = a.manager_permissions || {};
            const isAdmin = currentUser && currentUser.role === 'super_admin';
            PF.openCompletionOutcomeDialog({
                appId: activeAppId,
                appUid: a.app_uid || `#${activeAppId}`,
                campaignTitle: a.campaign_title || '',
                customerName: a.customer_name || '',
                commission: a.commission_snapshot || 0,
                completionMode: a.completion_payout_mode || 'verify_and_credit',
                lockVersion: activeLockVersion,
                canVerified: isAdmin || !a.manager_permissions || Boolean(perms.can_complete),
                canCredited: isAdmin || !a.manager_permissions || Boolean(perms.can_approve_with_credit),
                onDone: (updated) => {
                    if (updated) renderWorkspace(updated);
                    loadDashboard(true);
                }
            });
            return;
        }
        PF.api('POST', `applications/${activeAppId}/status`, {
            status,
            note: $('#wsInternalNoteInput').val().trim(),
            lock_version: activeLockVersion
        }).done(res => {
            $('#wsInternalNoteInput').val('');
            PF.toast(`Status updated to ${status}.`);
            if (status === 'Queued') {
                activeAppId = 0;
                $('#mgrWorkspaceNavItem').addClass('d-none');
                switchManagerTab('queue');
            } else {
                renderWorkspace(res.application);
            }
            loadDashboard();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Status update failed.', 'error'));
    });

    $('#wsChatAttachBtn').on('click', () => $('#wsChatFileInput').click());
    $('#wsChatFileInput').on('change', function () {
        const f = this.files && this.files[0];
        if (f) {
            $('#wsChatFileName').text(f.name);
            $('#wsChatFilePreview').removeClass('d-none').addClass('d-flex');
        } else {
            $('#wsChatFilePreview').removeClass('d-flex').addClass('d-none');
        }
    });
    $('#wsChatFileClear').on('click', function () {
        $('#wsChatFileInput').val('');
        $('#wsChatFilePreview').removeClass('d-flex').addClass('d-none');
    });

    $('#procNoteInput').on('input', function () {
        this.style.height = 'auto';
        this.style.height = Math.min(132, Math.max(46, this.scrollHeight)) + 'px';
    }).on('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            $('#procNoteForm').trigger('submit');
        }
    });

    $('#procNoteForm').on('submit', function (e) {
        e.preventDefault();
        if (!activeAppId) return;
        const msg = $('#procNoteInput').val().trim();
        const fileInput = document.getElementById('wsChatFileInput');
        const file = fileInput && fileInput.files ? fileInput.files[0] : null;
        if (!msg && !file) return;

        let req;
        if (file) {
            const fd = new FormData();
            fd.append('note', msg);
            fd.append('is_internal', '0');
            fd.append('attachment', file);
            req = PF.api('POST', `applications/${activeAppId}/notes`, fd);
        } else {
            req = PF.api('POST', `applications/${activeAppId}/notes`, {
                note: msg,
                is_internal: 0
            });
        }
        req.done(res => {
            $('#procNoteInput').val('').css('height', '46px');
            $('#wsChatFileInput').val('');
            $('#wsChatFilePreview').removeClass('d-flex').addClass('d-none');
            renderWorkspace(res.application);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to send message.', 'error'));
    });

    $('#wsInternalNoteForm').on('submit', function (e) {
        e.preventDefault();
        if (!activeAppId) return;
        const msg = $('#wsInternalNoteInput').val().trim();
        if (!msg) return;
        PF.api('POST', `applications/${activeAppId}/notes`, {
            note: msg,
            is_internal: 1
        })
            .done(res => {
                $('#wsInternalNoteInput').val('');
                renderWorkspace(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to add remark.', 'error'));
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
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <div class="mr-2"><div class="font-weight-bold">${PF.esc(n.title)}</div><div class="text-muted">${PF.esc(n.body)}</div></div>
                    <small class="text-muted text-nowrap">${PF.esc(n.created_at)}</small>
                </li>`).join('') || '<li class="list-group-item text-center text-muted py-3">No notifications.</li>');
        });
    }

    $('#mgrMarkReadBtn').on('click', () => PF.api('POST', 'notifications/read-all', {}).done(() => {
        loadNotifications();
        loadDashboard();
    }));

    window.addEventListener('pf:webpush', (e) => {
        const nid = Number(e?.detail?.data?.notification_id || 0);
        if (nid > 0) {
            seenNotifIds.add(nid);
            if (nid > lastHbNotifId) lastHbNotifId = nid;
        }
        if ($('#portalShell').is(':visible')) {
            sendHeartbeat();
            loadAll();
        }
    });

    checkAuth();
});
