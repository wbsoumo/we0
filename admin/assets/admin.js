$(function () {
    'use strict';
    const PF = window.PulseFlow;

    let currentTab = 'overview';
    let pollTimer = null;
    let pollMs = 6000;
    let lastQueueSyncToken = '';
    let lastQueueRowsSig = '';
    let lastAdminChatSyncToken = '';
    let lastDashSig = '';
    let lastCampaignChartSig = '';
    let campaignChart = null;
    let activeAppId = 0;
    let activeAgentDetailId = 0;
    let activeAgentProfile = null;
    let cachedManagers = [];
    let cachedAgents = [];
    let cachedCampaigns = [];
    let cachedAppsPage = [];
    let cachedWithdrawals = [];
    let appsPage = 1;
    const appsPageSize = 50;

    window.addEventListener('pf:unauthorized', () => {
        if (pollTimer) clearTimeout(pollTimer);
        if ($('#portalShell').is(':visible')) {
            $('#portalShell').addClass('d-none');
            $('#authGate').removeClass('d-none');
            PF.toast('Session expired. Please sign in again.', 'warning');
        }
    });

    const makeModal = (sel) => ({
        show: () => $(sel).modal('show'),
        hide: () => $(sel).modal('hide')
    });
    const userModal = makeModal('#userModal');
    const adminDocModal = makeModal('#adminDocPreviewModal');
    const assignModal = makeModal('#assignModal');
    const mgrDetailModal = makeModal('#managerDetailModal');
    const rbacModal = makeModal('#rbacPermModal');
    const notifPreviewModal = makeModal('#notifMobilePreviewModal');
    let cachedRoles = [];
    let cachedNotifGroups = [];
    let selectedNotifUserIds = new Set();
    let uploadedNotifIconUrl = '';
    let uploadedNotifBannerUrl = '';
    let pendingNotifUploads = 0;
    let isSendingNotif = false;
    let lastNotifRes = { notifications: [], dispatches: [] };
    const notifSendingModal = makeModal('#notifSendingModal');
    const reportFiltersModal = makeModal('#reportFiltersModal');
    const reportColumnsModal = makeModal('#reportColumnsModal');
    const reportAgentDetailModal = makeModal('#reportAgentDetailModal');
    const adminReverifyModal = makeModal('#adminReverifyModal');
    let currentReportType = 'agents';
    let currentSubReportKey = 'agent_campaigns';
    let colPickerTarget = 'main';
    let lastReportRes = null;
    let lastSubReportRes = null;
    const selectedSubReportColumns = {};
    let repFilters = {
        preset: 'all',
        date_from: '',
        date_to: '',
        time_from: '',
        time_to: '',
        group_by: 'daily',
        campaign_id: '',
        status: '',
        search: '',
        sub_search: ''
    };

    function checkAuth(forceFetch = false) {
        if (!forceFetch && $('meta[name="pf-has-session"]').attr('content') !== '1') {
            $('#portalShell').addClass('d-none');
            $('#authGate').removeClass('d-none');
            return;
        }
        PF.api('GET', 'auth/me').done(res => {
            if (res.user.role !== 'super_admin') {
                PF.toast('Super Admin role required.', 'error');
                $('#authGate').removeClass('d-none');
                return;
            }
            PF.setCsrf(res.csrf_token);
            $('#adminUserName').text(res.user.full_name);
            $('#authGate').addClass('d-none');
            $('#portalShell').removeClass('d-none');
            if (window.PulseFlowPush) window.PulseFlowPush.init();
            loadAll();
            startQueuePolling();
        }).fail(() => {
            $('#portalShell').addClass('d-none');
            $('#authGate').removeClass('d-none');
        });
    }

    $('#adminLoginForm').on('submit', function (e) {
        e.preventDefault();
        PF.api('POST', 'auth/login', {
            identifier: $('#loginIdentifier').val().trim(),
            password: $('#loginPassword').val(),
            device_type: 'web'
        }).done(res => {
            PF.setCsrf(res.csrf_token);
            PF.toast('Signed in to Super Admin Control Plane.', 'success', 'Welcome Back');
            checkAuth(true);
        }).fail(xhr => {
            PF.toast(xhr.responseJSON?.message || 'Sign in failed.', 'error');
        });
    });

    $('#adminLogoutBtn').on('click', function () {
        const devUuid = window.PulseFlowPush ? window.PulseFlowPush.getDeviceUuid() : '';
        PF.api('POST', 'auth/logout', devUuid ? { device_uuid: devUuid } : {}).always(() => location.reload());
    });

    $('#adminNav a[data-tab]').on('click', function (e) {
        e.preventDefault();
        const tab = $(this).data('tab');
        const repType = $(this).data('report-type');
        if (tab === 'reports' && repType) {
            currentReportType = String(repType);
            currentSubReportKey = '';
            repFilters.status = '';
        }
        switchTab(tab);
        if ($(window).width() < 992) {
            $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        }
    });

    $(document).on('click', '[data-jump]', function () {
        switchTab($(this).data('jump'));
    });

    const REPORT_TITLES = {
        agents: 'Field Agent Report',
        managers: "Manager's Report",
        overall: 'Overall Website Report',
        campaigns: 'Campaign-wise Report'
    };

    function switchTab(tab) {
        currentTab = tab;
        $('#adminNav a').removeClass('active');
        let $navLink;
        if (tab === 'reports') {
            $('#admReportsNavGroup').addClass('menu-open');
            $('#admReportsParentLink').addClass('active');
            $navLink = $(`#adminNav a[data-tab="reports"][data-report-type="${currentReportType}"]`);
            $navLink.addClass('active');
        } else {
            $navLink = $(`#adminNav a[data-tab="${tab}"]`).first();
            $navLink.addClass('active');
        }
        $('.admin-tab').addClass('d-none');
        $(`#tab-${tab}`).removeClass('d-none');
        const navLabel = tab === 'reports'
            ? (REPORT_TITLES[currentReportType] || 'Reports')
            : ($navLink.find('p').clone().children().remove().end().text().trim() || $navLink.text().trim() || tab);
        $('#pageHeading').text(navLabel);
        loadTabData(tab);
        scheduleNextPoll();
    }

    function loadAll() {
        loadManagersCache();
        loadDashboard();
        if (currentTab !== 'overview' && currentTab !== 'reports') {
            loadTabData(currentTab);
        } else if (currentTab === 'reports') {
            loadAuditLogs();
        }
    }

    $('#refreshAllBtn').on('click', function () {
        loadAll();
        PF.toast('Workspace data refreshed.', 'info', 'Synced');
    });

    function loadManagersCache() {
        PF.api('GET', 'users', { role: 'backend_manager' }).done(res => {
            cachedManagers = res.users || [];
        });
        PF.api('GET', 'users', { role: 'field_agent' }).done(res => {
            cachedAgents = res.users || [];
        });
    }

    function loadTabData(tab) {
        if (tab === 'overview') loadDashboard();
        if (tab === 'reports') { loadReports(); loadAuditLogs(); }
        if (tab === 'campaigns') { loadCampaigns(); loadAccessRequests(); }
        if (tab === 'campaign-access') loadCampaignAccessWorkspace();
        if (tab === 'applications' || tab === 'overview') loadApplications();
        if (tab === 'application-workspace' && activeAppId > 0) refreshAdminAppWorkspace(false);
        if (tab === 'queue') loadQueue();
        if (tab === 'agents') loadUsers('field_agent', '#agentsTableBody');
        if (tab === 'agent-detail' && activeAgentDetailId > 0) loadAgentDetail(activeAgentDetailId);
        if (tab === 'managers') loadUsers('backend_manager', '#managersTableBody');
        if (tab === 'wallet') loadWalletAndWithdrawals();
        if (tab === 'notifications') loadNotifications();
        if (tab === 'settings') loadSettingsAndRbac();
    }

    function loadAuditLogs() {
        PF.api('GET', 'audit-logs', { limit: 100 }).done(res => {
            $('#auditLogsBody').html((res.logs || []).map(l => `
                <tr>
                    <td class="text-muted text-nowrap">${PF.esc(l.created_at)}</td>
                    <td>${PF.esc(l.actor_name || 'System')}</td>
                    <td class="mono fw-semibold">${PF.esc(l.action)}</td>
                    <td class="mono">${PF.esc(l.entity_type || '')}${l.entity_id ? '#' + l.entity_id : ''}</td>
                    <td class="small text-muted text-truncate" style="max-width:260px;">${PF.esc(l.details_json || '')}</td>
                </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted py-3">No audit events yet.</td></tr>');
        });
    }

    $('#refreshAuditLogsBtn').on('click', loadAuditLogs);

    function updateSidebarCounters(c) {
        if (!c) return;
        const setBadge = (sel, count) => {
            const n = Number(count || 0);
            $(sel).text(n).toggleClass('d-none', n <= 0);
        };
        setBadge('#admNavCampBadge', c.pending_offer_requests);
        setBadge('#admNavAppsBadge', c.pending_approvals);
        setBadge('#admNavQueueBadge', c.queued_applications);
        setBadge('#admNavWalletBadge', c.pending_withdrawals);
        setBadge('#admNavNotifBadge', c.unread_notifications);
    }

    function getAdminPollInterval() {
        if (currentTab === 'application-workspace' && activeAppId > 0) return 2000;
        if (currentTab === 'queue') return Math.max(5000, pollMs);
        return 30000; // Dashboard & background refresh every 30s (never spam every 1-3s)
    }

    function scheduleNextPoll() {
        if (pollTimer) clearTimeout(pollTimer);
        pollTimer = setTimeout(() => {
            if (!document.hidden) {
                if (currentTab === 'queue') loadQueue(true);
                else if (currentTab === 'application-workspace' && activeAppId > 0) refreshAdminAppWorkspace(true);
                else if (currentTab === 'overview') loadDashboard();
            }
            scheduleNextPoll();
        }, getAdminPollInterval());
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && $('#portalShell').is(':visible')) {
            if (currentTab === 'queue') loadQueue(true);
            else if (currentTab === 'application-workspace' && activeAppId > 0) refreshAdminAppWorkspace(true);
            else if (currentTab === 'overview') loadDashboard();
            scheduleNextPoll();
        }
    });

    function startQueuePolling() {
        pollMs = 6000;
        scheduleNextPoll();
    }

    // ------------------------------------------------------------------
    // Dashboard & Reports
    // ------------------------------------------------------------------
    function loadDashboard(force = false) {
        PF.api('GET', 'dashboard').done(res => {
            updateSidebarCounters(res.sidebar_counts);
            const sig = JSON.stringify([res.kpis, res.campaign_report, res.agent_report, res.manager_report]);
            if (!force && sig === lastDashSig) {
                return;
            }
            lastDashSig = sig;
            const k = res.kpis || {};
            const cards = [
                ['Total Campaigns', k.total_campaigns, 'fas fa-bullhorn', 'kpi-blue'],
                ['Active Agents', k.active_agents, 'fas fa-users', 'kpi-emerald'],
                ['Managers', k.active_managers, 'fas fa-user-tie', 'kpi-violet'],
                ['Applications', k.total_applications, 'fas fa-file-alt', 'kpi-blue'],
                ['Successful', k.successful_applications, 'fas fa-check-circle', 'kpi-emerald'],
                ['Pending Approval', k.pending_approvals, 'fas fa-hourglass-half', 'kpi-amber']
            ];
            $('#adminKpiRow').html(cards.map(([label, val, icon, cls]) => `
                <div class="col-6 col-md-4 col-xl-2 mb-3">
                    <div class="pf-kpi-card">
                        <div class="pf-kpi-head">
                            <span class="pf-kpi-label">${PF.esc(label)}</span>
                            <span class="kpi-icon ${cls}"><i class="${icon}"></i></span>
                        </div>
                        <div class="pf-kpi-val">${val ?? 0}</div>
                    </div>
                </div>`).join(''));

            const campRep = res.campaign_report || [];
            renderCampaignChart(campRep);
        });
    }

    function renderCampaignChart(rows) {
        const ctx = document.getElementById('campaignChart');
        if (!ctx || typeof Chart === 'undefined') return;
        const slice = rows.slice(0, 8);
        const labels = slice.map(r => r.title);
        const total = slice.map(r => Number(r.total_apps || 0));
        const approved = slice.map(r => Number(r.approved_apps || 0));
        const chartSig = JSON.stringify([labels, total, approved]);
        if (campaignChart && chartSig === lastCampaignChartSig) {
            return;
        }
        lastCampaignChartSig = chartSig;
        if (campaignChart) {
            campaignChart.data.labels = labels;
            campaignChart.data.datasets[0].data = total;
            campaignChart.data.datasets[1].data = approved;
            campaignChart.update('none');
            return;
        }
        campaignChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels,
                datasets: [
                    { label: 'Submitted', data: total, backgroundColor: 'rgba(79, 70, 229, 0.82)', borderRadius: 6, barPercentage: 0.56 },
                    { label: 'Approved', data: approved, backgroundColor: 'rgba(16, 185, 129, 0.85)', borderRadius: 6, barPercentage: 0.56 }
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

    // ------------------------------------------------------------------
    // Campaigns & Dynamic Builder
    // ------------------------------------------------------------------
    function renderCampaignsTable() {
        const q = ($('#campSearchInput').val() || '').trim().toLowerCase();
        const sortBy = $('#campSortSelect').val() || 'priority';
        const filtered = cachedCampaigns.filter(c =>
            !q || c.title.toLowerCase().includes(q) || (c.category || '').toLowerCase().includes(q)
        );
        filtered.sort((a, b) => {
            if (sortBy === 'apps') return Number(b.total_applications || 0) - Number(a.total_applications || 0);
            if (sortBy === 'commission') return Number(b.commission_amount || 0) - Number(a.commission_amount || 0);
            return Number(b.priority_weight || 1) - Number(a.priority_weight || 1);
        });

        $('#campaignsTableBody').html(filtered.map(c => {
            const mgrs = c.assigned_managers || [];
            const mgrSummary = mgrs.length
                ? mgrs.map(m => `<span class="badge badge-light border mr-1 mb-1">${PF.esc(m.full_name)}</span>`).join('')
                : '<span class="text-muted">All Managers</span>';
            return `
                <tr>
                    <td><div class="font-weight-bold">${PF.esc(c.title)} <span class="badge badge-light border ml-1">P${c.priority_weight || 1}</span></div><div class="text-muted">${c.fields.length} fields</div></td>
                    <td>${PF.statusBadge(c.visibility || 'public')}${c.pending_access_count > 0 ? ` <span class="badge badge-danger ml-1">${c.pending_access_count} req</span>` : ''}</td>
                    <td>${PF.esc(c.category)}</td>
                    <td class="font-weight-bold">${PF.money(c.commission_amount)}</td>
                    <td><span class="badge badge-light border">${PF.esc(c.duplicate_mobile_scope)}</span></td>
                    <td>${mgrSummary}</td>
                    <td class="text-nowrap">${c.total_applications} (${c.queued_count} queued)</td>
                    <td>${PF.statusBadge(c.status)}</td>
                    <td class="text-right">
                        <div class="pf-actions">
                            <button class="btn btn-xs btn-outline-primary btn-edit-camp" data-id="${c.id}">Edit</button>
                            <div class="dropdown">
                                <button class="btn btn-xs btn-outline-secondary" type="button" data-toggle="dropdown" aria-expanded="false" title="More actions"><i class="fas fa-ellipsis-h"></i></button>
                                <div class="dropdown-menu dropdown-menu-right shadow-sm small">
                                    <button type="button" class="dropdown-item btn-dup-camp" data-id="${c.id}"><i class="fas fa-copy mr-2"></i>Duplicate</button>
                                    ${c.status !== 'published' ? `<button type="button" class="dropdown-item text-success btn-status-camp" data-id="${c.id}" data-status="published"><i class="fas fa-play-circle mr-2"></i>Publish Live</button>` : ''}
                                    ${c.status === 'published' ? `<button type="button" class="dropdown-item text-warning btn-status-camp" data-id="${c.id}" data-status="paused"><i class="fas fa-pause-circle mr-2"></i>Pause</button>` : ''}
                                    ${c.status !== 'closed' ? `<div class="dropdown-divider"></div><button type="button" class="dropdown-item text-danger btn-status-camp" data-id="${c.id}" data-status="closed"><i class="fas fa-times-circle mr-2"></i>Close</button>` : ''}
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>`;
        }).join('') || '<tr><td colspan="9" class="text-center text-muted py-4">No matching campaigns.</td></tr>');
    }

    function loadCampaigns() {
        PF.api('GET', 'campaigns').done(res => {
            cachedCampaigns = res.campaigns || [];
            const prevF = $('#adminQueueCampaignFilter').val();
            const qOpts = ['<option value="">All Campaigns</option>'];
            cachedCampaigns.forEach(c => qOpts.push(`<option value="${c.id}">${PF.esc(c.title)}</option>`));
            $('#adminQueueCampaignFilter').html(qOpts.join('')).val(prevF);
            renderCampaignsTable();
        });
    }

    $('#campSearchInput').on('input', renderCampaignsTable);
    $('#campSortSelect').on('change', renderCampaignsTable);

    function loadAccessRequests() {
        const status = $('#accessStatusFilter').val();
        PF.api('GET', 'campaign-access', status ? { status } : {}).done(res => {
            const list = res.requests || [];
            $('#accessRequestsTableBody').html(list.map(r => `
                <tr>
                    <td><div class="font-weight-bold">${PF.esc(r.campaign_title)}</div><div class="mt-1">${PF.statusBadge(r.campaign_visibility)}</div></td>
                    <td><div>${PF.esc(r.agent_name)}</div><div class="text-muted mono">${PF.esc(r.agent_mobile)}</div></td>
                    <td>${PF.esc(r.request_note || '-')}</td>
                    <td>${PF.statusBadge(r.status)}</td>
                    <td class="text-muted text-nowrap">${PF.esc(r.updated_at || r.created_at)}</td>
                    <td class="text-right">
                        <div class="pf-actions">
                            ${r.status !== 'approved' ? `<button class="btn btn-sm btn-gradient-emerald btn-rev-access" data-cid="${r.campaign_id}" data-aid="${r.agent_id}" data-dec="approved">Approve</button>` : ''}
                            ${r.status !== 'rejected' ? `<button class="btn btn-sm btn-outline-danger btn-rev-access" data-cid="${r.campaign_id}" data-aid="${r.agent_id}" data-dec="rejected">Reject</button>` : ''}
                        </div>
                    </td>
                </tr>`).join('') || '<tr><td colspan="6" class="text-center text-muted py-3">No campaign access requests.</td></tr>');
        });
    }

    $('#accessStatusFilter').on('change', loadAccessRequests);

    $(document).on('click', '.btn-rev-access', function () {
        const cid = $(this).data('cid');
        const aid = $(this).data('aid');
        const decision = $(this).data('dec');
        PF.api('POST', `campaigns/${cid}/access`, { agent_id: aid, decision })
            .done(() => {
                PF.toast(`Agent access ${decision}.`);
                loadAccessRequests();
                loadCampaigns();
                loadDashboard();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
    });

    function addFieldRow(f) {
        const field = f || { field_key: '', label: '', field_type: 'text', is_required: true, options: [], validation_rules: {} };
        const optsText = (field.options || []).join(', ');
        const rules = field.validation_rules || {};
        const minLen = rules.min_length ?? '';
        const maxLen = rules.max_length ?? '';
        const preset = rules.preset || 'none';
        const uploadSrc = rules.upload_source || 'both';
        const html = `
            <div class="pf-inset-card p-2 dyn-field-row mb-2">
                <div class="row align-items-center">
                    <div class="col-md-2 mb-1 mb-md-0"><input class="form-control form-control-sm f-label" placeholder="Field Label" value="${PF.esc(field.label)}" required></div>
                    <div class="col-md-2 mb-1 mb-md-0"><input class="form-control form-control-sm f-key mono" placeholder="field_key" value="${PF.esc(field.field_key)}"></div>
                    <div class="col-md-2 mb-1 mb-md-0">
                        <select class="custom-select custom-select-sm f-type">
                            <option value="text" ${field.field_type === 'text' ? 'selected' : ''}>Text</option>
                            <option value="number" ${field.field_type === 'number' ? 'selected' : ''}>Number</option>
                            <option value="email" ${field.field_type === 'email' ? 'selected' : ''}>Email</option>
                            <option value="date" ${field.field_type === 'date' ? 'selected' : ''}>Date</option>
                            <option value="dropdown" ${field.field_type === 'dropdown' ? 'selected' : ''}>Dropdown</option>
                            <option value="file" ${field.field_type === 'file' ? 'selected' : ''}>File Upload</option>
                        </select>
                    </div>
                    <div class="col-md-2 mb-1 mb-md-0">
                        <select class="custom-select custom-select-sm f-preset" title="Validation Preset">
                            <option value="none" ${preset === 'none' ? 'selected' : ''}>Standard Format</option>
                            <option value="aadhaar" ${preset === 'aadhaar' ? 'selected' : ''}>Aadhaar (12 Digits)</option>
                            <option value="pan" ${preset === 'pan' ? 'selected' : ''}>PAN (ABCDE1234F)</option>
                            <option value="name" ${preset === 'name' ? 'selected' : ''}>Person Name Only</option>
                            <option value="mobile" ${preset === 'mobile' ? 'selected' : ''}>Mobile (10 Digits)</option>
                        </select>
                    </div>
                    <div class="col-md-2 mb-1 mb-md-0">
                        <select class="custom-select custom-select-sm f-upload-src ${field.field_type === 'file' ? '' : 'd-none'}" title="Upload Source">
                            <option value="both" ${uploadSrc === 'both' ? 'selected' : ''}>Camera &amp; Gallery</option>
                            <option value="camera" ${uploadSrc === 'camera' ? 'selected' : ''}>Camera Only</option>
                            <option value="gallery" ${uploadSrc === 'gallery' ? 'selected' : ''}>Gallery Only</option>
                            <option value="scanner" ${uploadSrc === 'scanner' ? 'selected' : ''}>Document Scanner Only</option>
                            <option value="scanner_gallery" ${uploadSrc === 'scanner_gallery' ? 'selected' : ''}>Scanner &amp; Gallery</option>
                        </select>
                        <input class="form-control form-control-sm f-opts ${field.field_type === 'file' ? 'd-none' : ''}" placeholder="Dropdown opts (comma)" value="${PF.esc(optsText)}">
                    </div>
                    <div class="col-md-1 mb-1 mb-md-0 d-flex gap-1">
                        <input type="number" class="form-control form-control-sm f-min" placeholder="Min" value="${PF.esc(minLen)}">
                        <input type="number" class="form-control form-control-sm f-max" placeholder="Max" value="${PF.esc(maxLen)}">
                    </div>
                    <div class="col-md-1 d-flex align-items-center justify-content-end gap-2">
                        <div class="form-check m-0">
                            <input type="checkbox" class="form-check-input position-static f-req" title="Required" ${field.is_required ? 'checked' : ''}>
                        </div>
                        <button type="button" class="btn btn-xs btn-outline-danger btn-rem-field" title="Remove"><i class="fas fa-times"></i></button>
                    </div>
                </div>
            </div>`;
        $('#dynamicFieldsContainer').append(html);
    }

    $(document).on('change', '.f-type', function () {
        const $r = $(this).closest('.dyn-field-row');
        const isFile = $(this).val() === 'file';
        $r.find('.f-upload-src').toggleClass('d-none', !isFile);
        $r.find('.f-opts').toggleClass('d-none', isFile);
    });

    const MGR_PERM_KEYS = [
        'can_view_leads', 'can_view_customer', 'can_view_docs', 'can_chat',
        'can_request_otp', 'can_mark_wrong_otp', 'can_update_status', 'can_complete',
        'can_push_admin_review', 'can_direct_approve', 'can_approve_with_credit',
        'can_reject', 'can_hold'
    ];

    const MGR_PRESETS = {
        all: Object.fromEntries(MGR_PERM_KEYS.map(k => [k, true])),
        processing: {
            can_view_leads: true, can_view_customer: true, can_view_docs: true, can_chat: true,
            can_request_otp: true, can_mark_wrong_otp: true, can_update_status: true, can_complete: true,
            can_push_admin_review: true, can_direct_approve: false, can_approve_with_credit: false,
            can_reject: true, can_hold: true
        },
        review: {
            can_view_leads: true, can_view_customer: true, can_view_docs: true, can_chat: false,
            can_request_otp: false, can_mark_wrong_otp: false, can_update_status: false, can_complete: false,
            can_push_admin_review: true, can_direct_approve: false, can_approve_with_credit: false,
            can_reject: true, can_hold: true
        },
        approval: {
            can_view_leads: true, can_view_customer: true, can_view_docs: true, can_chat: true,
            can_request_otp: true, can_mark_wrong_otp: true, can_update_status: true, can_complete: true,
            can_push_admin_review: true, can_direct_approve: true, can_approve_with_credit: true,
            can_reject: true, can_hold: true
        }
    };

    function applyRowPreset($row, presetName) {
        const cfg = MGR_PRESETS[presetName];
        if (!cfg) return;
        $row.find('.camp-mgr-perm').each(function () {
            const pk = $(this).data('perm');
            $(this).prop('checked', Boolean(cfg[pk]));
        });
    }

    function populateManagerSelect(assignedManagers) {
        const assignedMap = {};
        (assignedManagers || []).forEach(m => {
            assignedMap[Number(m.manager_id)] = m;
        });
        const $tb = $('#campManagersPermTable').empty();
        if (!cachedManagers.length) {
            $tb.html('<tr><td colspan="16" class="text-center text-muted py-2">No active managers created yet.</td></tr>');
            return;
        }
        cachedManagers.forEach(m => {
            const mId = Number(m.id);
            const cur = assignedMap[mId] || null;
            const isAssigned = Boolean(cur);
            const defaults = MGR_PRESETS.processing;
            const permCells = MGR_PERM_KEYS.map(pk => {
                const checked = cur ? Boolean(cur[pk]) : defaults[pk];
                return `<td class="text-center"><input type="checkbox" class="camp-mgr-perm" data-perm="${pk}" ${checked ? 'checked' : ''} ${isAssigned ? '' : 'disabled'}></td>`;
            }).join('');
            $tb.append(`
                <tr class="camp-mgr-row" data-mgr-id="${mId}">
                    <td class="text-center"><input type="checkbox" class="camp-mgr-assign" ${isAssigned ? 'checked' : ''}></td>
                    <td class="text-nowrap font-weight-bold">${PF.esc(m.full_name)}</td>
                    <td>
                        <select class="custom-select custom-select-sm camp-mgr-preset" style="width:125px;" ${isAssigned ? '' : 'disabled'}>
                            <option value="custom">Custom</option>
                            <option value="all">All Perms</option>
                            <option value="processing">Processing</option>
                            <option value="review">Review Only</option>
                            <option value="approval">Approval+Credit</option>
                        </select>
                    </td>
                    ${permCells}
                </tr>`);
        });
    }

    function initPfSelect2($el, placeholder) {
        if (!$el || !$el.length || typeof $el.select2 !== 'function') return;
        if ($el.hasClass('select2-hidden-accessible')) {
            try { $el.select2('destroy'); } catch (_) { }
        }
        $el.select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: placeholder || 'Search & choose...',
            allowClear: $el.prop('multiple')
        });
    }

    function renderDualBoxes(cfg) {
        const $sel = $(cfg.selectSel);
        const $selBox = $(cfg.selectedBoxSel);
        const $unselBox = $(cfg.unselectedBoxSel);
        const items = cfg.getItems() || [];
        const chosenSet = new Set(($sel.val() || []).map(v => String(v)));

        const chosenItems = items.filter(it => chosenSet.has(String(it.id)));
        const otherItems = items.filter(it => !chosenSet.has(String(it.id)));

        $(cfg.selectedCountSel).text(chosenItems.length);
        $(cfg.unselectedCountSel).text(otherItems.length);

        $selBox.html(chosenItems.length
            ? chosenItems.map(it => `
                <div class="pf-dual-item">
                    <div class="pf-dual-item-meta">
                        <div class="font-weight-bold small text-dark text-truncate">${PF.esc(it.title)}</div>
                        ${it.subtitle ? `<div class="text-muted text-truncate" style="font-size:0.74rem;">${PF.esc(it.subtitle)}</div>` : ''}
                    </div>
                    <button type="button" class="btn btn-outline-danger pf-dual-btn btn-dual-remove" data-target="${PF.esc(cfg.selectSel)}" data-val="${PF.esc(it.id)}" title="Remove">
                        <i class="fas fa-times"></i>
                    </button>
                </div>`).join('')
            : `<div class="text-muted small py-3 text-center">${PF.esc(cfg.emptySelectedText || 'None selected.')}</div>`);

        $unselBox.html(otherItems.length
            ? otherItems.map(it => `
                <div class="pf-dual-item">
                    <div class="pf-dual-item-meta">
                        <div class="font-weight-semibold small text-dark text-truncate">${PF.esc(it.title)}</div>
                        ${it.subtitle ? `<div class="text-muted text-truncate" style="font-size:0.74rem;">${PF.esc(it.subtitle)}</div>` : ''}
                    </div>
                    <button type="button" class="btn btn-outline-success pf-dual-btn btn-dual-add" data-target="${PF.esc(cfg.selectSel)}" data-val="${PF.esc(it.id)}" title="Add">
                        <i class="fas fa-plus"></i>
                    </button>
                </div>`).join('')
            : `<div class="text-muted small py-3 text-center">${PF.esc(cfg.emptyUnselectedText || 'All selected.')}</div>`);
    }

    function wireDualSelectBox(cfg) {
        $(document).off('change.pfdual', cfg.selectSel).on('change.pfdual', cfg.selectSel, () => {
            renderDualBoxes(cfg);
        });
    }

    function populateDualSelectBox(cfg, selectedIds) {
        const $sel = $(cfg.selectSel).empty();
        const chosenSet = new Set((selectedIds || []).map(v => String(v)));
        (cfg.getItems() || []).forEach(it => {
            const selAttr = chosenSet.has(String(it.id)) ? 'selected' : '';
            const label = it.subtitle ? `${it.title} (${it.subtitle})` : it.title;
            $sel.append(`<option value="${PF.esc(it.id)}" ${selAttr}>${PF.esc(label)}</option>`);
        });
        initPfSelect2($sel, cfg.placeholder);
        wireDualSelectBox(cfg);
        renderDualBoxes(cfg);
    }

    $(document).on('click', '.btn-dual-add', function () {
        const target = $(this).data('target');
        const val = String($(this).data('val'));
        const $sel = $(target);
        const cur = ($sel.val() || []).map(String);
        if (!cur.includes(val)) cur.push(val);
        $sel.val(cur).trigger('change');
    });

    $(document).on('click', '.btn-dual-remove', function () {
        const target = $(this).data('target');
        const val = String($(this).data('val'));
        const $sel = $(target);
        const next = ($sel.val() || []).map(String).filter(v => v !== val);
        $sel.val(next).trigger('change');
    });

    const builderAgentsDualCfg = {
        selectSel: '#campAgentsSelect',
        selectedBoxSel: '#campAgentsSelectedBox',
        unselectedBoxSel: '#campAgentsUnselectedBox',
        selectedCountSel: '#campAgentsSelectedCount',
        unselectedCountSel: '#campAgentsUnselectedCount',
        placeholder: 'Search agent by name, ID or mobile...',
        emptySelectedText: 'No approved agents selected.',
        emptyUnselectedText: 'All field agents selected.',
        getItems: () => cachedAgents.map(a => ({
            id: a.id,
            title: a.full_name,
            subtitle: `${a.agent_code ? a.agent_code + ' • ' : ''}${a.mobile}`
        }))
    };

    $(document).on('change', '.camp-mgr-assign', function () {
        const checked = $(this).is(':checked');
        const $row = $(this).closest('.camp-mgr-row');
        $row.find('.camp-mgr-perm, .camp-mgr-preset').prop('disabled', !checked);
        if (checked) {
            $('#campRestrictManagers').prop('checked', true);
        }
    });

    $(document).on('change', '.camp-mgr-preset', function () {
        const val = $(this).val();
        if (val !== 'custom') {
            applyRowPreset($(this).closest('.camp-mgr-row'), val);
        }
    });

    $(document).on('change', '.camp-mgr-perm', function () {
        $(this).closest('.camp-mgr-row').find('.camp-mgr-preset').val('custom');
    });

    $(document).on('click', '.btn-global-preset', function () {
        const preset = $(this).data('preset');
        $('.camp-mgr-row').each(function () {
            const $row = $(this);
            if ($row.find('.camp-mgr-assign').is(':checked')) {
                $row.find('.camp-mgr-preset').val(preset);
                applyRowPreset($row, preset);
            }
        });
        PF.toast(`Applied '${preset}' preset to assigned managers.`);
    });

    function populateAgentSelect(selectedIds) {
        populateDualSelectBox(builderAgentsDualCfg, selectedIds || []);
    }

    $('#campAgentsSelectAllBtn').on('click', () => {
        const allIds = cachedAgents.map(a => String(a.id));
        $('#campAgentsSelect').val(allIds).trigger('change');
    });
    $('#campAgentsClearBtn').on('click', () => {
        $('#campAgentsSelect').val([]).trigger('change');
    });

    function showCampaignBuilderPage(title) {
        currentTab = 'campaign-builder';
        $('#adminNav a').removeClass('active');
        $('#adminNav a[data-tab="campaigns"]').addClass('active');
        $('.admin-tab').addClass('d-none');
        $('#tab-campaign-builder').removeClass('d-none');
        $('#pageHeading').text(title);
        $('#campaignBuilderTitle').text(title);
    }

    $('#backToCampaignsBtn').on('click', () => switchTab('campaigns'));

    $('#newCampaignBtn').on('click', function () {
        $('#campaignForm')[0].reset();
        $('#campId').val(0);
        $('#campStatus').val('published');
        $('#campVisibility').val('public');
        $('#campCompletionMode').val('verify_and_credit');
        $('#campAllowDirectPublic').prop('checked', false);
        $('#campRestrictManagers').prop('checked', false);
        $('#campReqApproval').prop('checked', true);
        $('#campEnforceName').prop('checked', true);
        $('#campEnforceMobile').prop('checked', true);
        $('#campShowEmail').prop('checked', true);
        $('#campRequireEmail').prop('checked', false);
        $('#campSubmitLabel').val('Submit to Queue');
        $('#dynamicFieldsContainer').empty();
        addFieldRow({ label: 'PAN Card', field_key: 'pan_number', field_type: 'text', is_required: true, validation_rules: { preset: 'pan' } });
        addFieldRow({ label: 'ID Document Photo', field_key: 'id_document', field_type: 'file', is_required: true, validation_rules: { upload_source: 'both' } });
        populateManagerSelect([]);
        populateAgentSelect([]);
        showCampaignBuilderPage('Create Campaign');
    });

    $('#addDynamicFieldBtn').on('click', () => addFieldRow(null));
    $('#presetAadhaarBtn').on('click', () => addFieldRow({ label: 'Aadhaar Number', field_key: 'aadhaar_number', field_type: 'number', is_required: true, validation_rules: { preset: 'aadhaar' } }));
    $('#presetPanBtn').on('click', () => addFieldRow({ label: 'PAN Number', field_key: 'pan_number', field_type: 'text', is_required: true, validation_rules: { preset: 'pan' } }));
    $('#presetPhotoBtn').on('click', () => addFieldRow({ label: 'Document Photo', field_key: 'doc_photo', field_type: 'file', is_required: true, validation_rules: { upload_source: 'camera' } }));
    $('#presetScanBtn').on('click', () => addFieldRow({ label: 'Scanned Document', field_key: 'scanned_doc', field_type: 'file', is_required: true, validation_rules: { upload_source: 'scanner' } }));
    $(document).on('click', '.btn-rem-field', function () { $(this).closest('.dyn-field-row').remove(); });

    $(document).on('click', '.btn-edit-camp', function () {
        const id = $(this).data('id');
        PF.api('GET', 'campaigns/' + id).done(res => {
            const c = res.campaign;
            const s = c.settings || {};
            const core = s.core_fields || {};
            $('#campId').val(c.id);
            $('#campTitle').val(c.title);
            $('#campCategory').val(c.category);
            $('#campCommission').val(c.commission_amount);
            $('#campStatus').val(c.status);
            $('#campVisibility').val(c.visibility || 'public');
            $('#campAllowDirectPublic').prop('checked', Boolean(c.allow_direct_public));
            $('#campLogoUrl').val(c.logo_url || '');
            $('#campDupScope').val(c.duplicate_mobile_scope);
            $('#campPriorityWeight').val(c.priority_weight || 1);
            $('#campLockTtl').val(c.lock_ttl_seconds);
            $('#campDescription').val(c.description || '');
            $('#campStartsAt').val(c.starts_at ? c.starts_at.replace(' ', 'T').slice(0, 16) : '');
            $('#campEndsAt').val(c.ends_at ? c.ends_at.replace(' ', 'T').slice(0, 16) : '');
            $('#campProviderCode').val(c.provider_code || '');
            $('#campReqApproval').prop('checked', Boolean(c.requires_admin_approval));
            $('#campProviderOtp').prop('checked', Boolean(c.provider_otp_enabled));
            $('#campRestrictManagers').prop('checked', Boolean(s.restrict_managers) || (c.assigned_managers || []).length > 0);
            $('#campCompletionMode').val(c.completion_payout_mode || s.completion_payout_mode || 'verify_and_credit');

            $('#campBrandBadge').val(s.branding_badge || '');
            $('#campBrandSubtitle').val(s.branding_subtitle || '');
            $('#campSubmitLabel').val(s.submit_button_label || 'Submit to Queue');
            $('#campCoreNameLabel').val(core.name_label || 'Customer Name');
            $('#campEnforceName').prop('checked', core.enforce_name_format !== false);
            $('#campCoreMobileLabel').val(core.mobile_label || 'Customer Mobile');
            $('#campEnforceMobile').prop('checked', core.enforce_indian_mobile !== false);
            $('#campCoreEmailLabel').val(core.email_label || 'Customer Email');
            $('#campShowEmail').prop('checked', core.show_email !== false);
            $('#campRequireEmail').prop('checked', Boolean(core.require_email));

            $('#dynamicFieldsContainer').empty();
            (c.fields || []).forEach(f => addFieldRow(f));
            populateManagerSelect(c.assigned_managers || []);
            populateAgentSelect((c.approved_agents || []).map(a => Number(a.agent_id)));
            showCampaignBuilderPage('Edit Campaign: ' + c.title);
        });
    });

    $('#campaignForm').on('submit', function (e) {
        e.preventDefault();
        const fields = [];
        $('.dyn-field-row').each(function (idx) {
            const $r = $(this);
            const fType = $r.find('.f-type').val();
            const min = $r.find('.f-min').val();
            const max = $r.find('.f-max').val();
            const preset = $r.find('.f-preset').val();
            const uploadSrc = $r.find('.f-upload-src').val();
            const rules = {};
            if (min !== '') rules.min_length = Number(min);
            if (max !== '') rules.max_length = Number(max);
            if (preset && preset !== 'none') rules.preset = preset;
            if (fType === 'file') rules.upload_source = uploadSrc || 'both';
            fields.push({
                label: $r.find('.f-label').val().trim(),
                field_key: $r.find('.f-key').val().trim(),
                field_type: fType,
                options: $r.find('.f-opts').val().split(',').map(s => s.trim()).filter(Boolean),
                validation_rules: rules,
                is_required: $r.find('.f-req').is(':checked'),
                sort_order: idx
            });
        });

        const managerAssignments = [];
        $('.camp-mgr-row').each(function () {
            const $row = $(this);
            if ($row.find('.camp-mgr-assign').is(':checked')) {
                const entry = { manager_id: Number($row.data('mgr-id')) };
                $row.find('.camp-mgr-perm').each(function () {
                    entry[$(this).data('perm')] = $(this).is(':checked');
                });
                managerAssignments.push(entry);
            }
        });

        const payload = {
            id: Number($('#campId').val()) || 0,
            title: $('#campTitle').val().trim(),
            category: $('#campCategory').val().trim(),
            commission_amount: Number($('#campCommission').val() || 0),
            status: $('#campStatus').val(),
            visibility: $('#campVisibility').val(),
            allow_direct_public: $('#campAllowDirectPublic').is(':checked'),
            logo_url: $('#campLogoUrl').val().trim(),
            duplicate_mobile_scope: $('#campDupScope').val(),
            priority_weight: Number($('#campPriorityWeight').val() || 1),
            lock_ttl_seconds: Number($('#campLockTtl').val() || 300),
            description: $('#campDescription').val().trim(),
            starts_at: $('#campStartsAt').val() || null,
            ends_at: $('#campEndsAt').val() || null,
            provider_code: $('#campProviderCode').val().trim(),
            requires_admin_approval: $('#campReqApproval').is(':checked'),
            provider_otp_enabled: $('#campProviderOtp').is(':checked'),
            restrict_managers: $('#campRestrictManagers').is(':checked') || managerAssignments.length > 0,
            manager_assignments: managerAssignments,
            approved_agent_ids: ($('#campAgentsSelect').val() || []).map(Number),
            settings: {
                restrict_managers: $('#campRestrictManagers').is(':checked') || managerAssignments.length > 0,
                completion_payout_mode: $('#campCompletionMode').val() || 'verify_and_credit',
                branding_badge: $('#campBrandBadge').val().trim(),
                branding_subtitle: $('#campBrandSubtitle').val().trim(),
                submit_button_label: $('#campSubmitLabel').val().trim() || 'Submit to Queue',
                core_fields: {
                    name_label: $('#campCoreNameLabel').val().trim() || 'Customer Name',
                    enforce_name_format: $('#campEnforceName').is(':checked'),
                    mobile_label: $('#campCoreMobileLabel').val().trim() || 'Customer Mobile',
                    enforce_indian_mobile: $('#campEnforceMobile').is(':checked'),
                    email_label: $('#campCoreEmailLabel').val().trim() || 'Customer Email',
                    show_email: $('#campShowEmail').is(':checked'),
                    require_email: $('#campRequireEmail').is(':checked')
                }
            },
            fields
        };

        PF.api('POST', 'campaigns', payload).done(() => {
            PF.toast('Campaign saved.');
            switchTab('campaigns');
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to save campaign.', 'error'));
    });

    $(document).on('click', '.btn-status-camp', function () {
        PF.api('POST', `campaigns/${$(this).data('id')}/status`, { status: $(this).data('status') })
            .done(() => { PF.toast('Campaign status updated.'); loadCampaigns(); })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Update failed.', 'error'));
    });

    $(document).on('click', '.btn-dup-camp', function () {
        PF.api('POST', `campaigns/${$(this).data('id')}/duplicate`, {})
            .done(() => { PF.toast('Campaign duplicated.'); loadCampaigns(); })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Duplicate failed.', 'error'));
    });

    // ------------------------------------------------------------------
    // Applications, Approvals & Full-Page Lead Review Workspace
    // ------------------------------------------------------------------
    function loadApplications() {
        const statusSel = $('#appStatusFilter').val();
        PF.api('GET', 'applications', {
            search: $('#appSearchInput').val().trim(),
            status: statusSel === '__disputed__' ? '' : statusSel,
            dispute_status: statusSel === '__disputed__' ? 'open' : '',
            page: appsPage,
            limit: appsPageSize
        }).done(res => {
            const apps = res.applications || [];
            cachedAppsPage = apps;
            $('#appsPageInfo').text(`Page ${appsPage} (${apps.length} rows)`);
            $('#appsPrevBtn').prop('disabled', appsPage <= 1);
            $('#appsNextBtn').prop('disabled', apps.length < appsPageSize);
            $('#applicationsTableBody').html(apps.map(a => {
                const isDisputed = a.dispute_status === 'open';
                const disputeBadge = isDisputed
                    ? ' <span class="badge badge-danger ml-1">Dispute</span>'
                    : '';
                const reverifyBtn = (isDisputed || a.status === 'Approved')
                    ? `<button class="btn btn-sm btn-outline-warning btn-app-reverify" data-id="${a.id}" title="Open Re-Verify">Re-Verify</button>`
                    : '';
                return `
                <tr>
                    <td class="mono font-weight-bold">${PF.esc(a.app_uid)}</td>
                    <td>${PF.esc(a.campaign_title)}</td>
                    <td><div>${PF.esc(a.customer_name)}</div><div class="text-muted">${PF.esc(a.customer_mobile)}</div></td>
                    <td>${PF.esc(a.agent_name)}</td>
                    <td>${PF.esc(a.manager_name || '-')}</td>
                    <td class="font-weight-bold">${PF.money(a.commission_snapshot)}</td>
                    <td>${PF.statusBadge(a.status)}${disputeBadge}</td>
                    <td class="text-right"><div class="pf-actions">${reverifyBtn}<button class="btn btn-sm btn-outline-primary btn-view-app" data-id="${a.id}">Inspect</button></div></td>
                </tr>`;
            }).join('') || '<tr><td colspan="8" class="text-center text-muted py-4">No applications found.</td></tr>');

            const pending = apps.filter(a => [
                'Pending Admin Review',
                'Processing Completed',
                'Completed',
                'In Review',
                'Verification Successful'
            ].includes(a.status) || a.dispute_status === 'open').slice(0, 6);
            $('#overviewPendingBody').html(pending.map(a => `
                <tr>
                    <td class="mono font-weight-bold">${PF.esc(a.app_uid)}</td>
                    <td>${PF.esc(a.campaign_title)}</td>
                    <td>${PF.statusBadge(a.status)}${a.dispute_status === 'open' ? ' <span class="badge badge-danger">Dispute</span>' : ''}</td>
                    <td class="text-right"><div class="pf-actions"><button class="btn btn-sm btn-outline-primary btn-view-app" data-id="${a.id}">Review</button></div></td>
                </tr>`).join('') || '<tr><td colspan="4" class="text-center text-muted py-3">No approvals pending.</td></tr>');
        });
    }

    $('#appSearchInput').on('input', () => { appsPage = 1; loadApplications(); });
    $('#appStatusFilter').on('change', () => { appsPage = 1; loadApplications(); });
    $('#appsPrevBtn').on('click', () => { if (appsPage > 1) { appsPage--; loadApplications(); } });
    $('#appsNextBtn').on('click', () => { appsPage++; loadApplications(); });
    $('#exportAppsCsvBtn').on('click', () => {
        if (!cachedAppsPage.length) { PF.toast('No applications to export.', 'warning'); return; }
        PF.exportCsv(
            `pulseflow-applications-p${appsPage}.csv`,
            ['App ID', 'Campaign', 'Customer', 'Mobile', 'Agent', 'Manager', 'Commission', 'Status', 'Created At'],
            cachedAppsPage.map(a => [a.app_uid, a.campaign_title, a.customer_name, a.customer_mobile, a.agent_name, a.manager_name || '', a.commission_snapshot, a.status, a.created_at])
        );
    });

    function renderAdminAppWorkspace(a) {
        activeAppId = Number(a.id);
        lastAdminChatSyncToken = a.chat_sync_token || '';
        $('#admAppWsNavItem').removeClass('d-none');

        $('#admWsTitle').text(`${a.app_uid} • ${a.campaign_title}`);
        $('#admWsSub').text(`Submitted: ${a.submitted_at || a.created_at || '-'} • Updated: ${a.updated_at || '-'}`);
        const creditedAmt = Number(a.credited_commission || 0);
        $('#admWsCommissionBadge').text(`Commission: ${PF.money(a.commission_snapshot)} (${creditedAmt > 0 ? 'Credited' : 'Uncredited'})`);
        $('#admWsStatusBadge').html(PF.statusBadge(a.status));

        $('#admWsCustomerName').text(a.customer_name || '-');
        $('#admWsCustomerContact').text(`${a.customer_mobile || '-'}${a.customer_email ? ' • ' + a.customer_email : ''}`);
        $('#admWsAgentInfo').text(`${a.agent_name || '-'} (${a.agent_mobile || '-'})`);
        $('#admWsCampInfo').text(`${a.campaign_title || '-'} / ${a.manager_name || 'Unassigned'}`);

        const nonFileFields = (a.fields || []).filter(f => f.field_type !== 'file');
        $('#admWsDynamicFields').html(nonFileFields.length
            ? nonFileFields.map(f => `
                <div class="col-12 mb-2">
                    <div class="pf-inset-card p-2 small d-flex justify-content-between align-items-center">
                        <span class="text-muted mr-2">${PF.esc(f.label)}</span>
                        <span class="font-weight-bold text-right">${PF.esc((a.form_data || {})[f.field_key] ?? '-')}</span>
                    </div>
                </div>`).join('')
            : '<div class="col-12 small text-muted">No custom text fields.</div>');

        const docs = a.documents || [];
        $('#admWsDocsGrid').html(docs.length
            ? docs.map(d => {
                const url = `${PF.apiBase}/documents/${d.id}`;
                const isImg = (d.mime_type || '').startsWith('image/');
                return `
                    <div class="col-6 mb-2">
                        <div class="doc-preview-tile text-center">
                            <a href="#" class="btn-adm-doc-preview text-decoration-none d-block" data-url="${PF.esc(url)}" data-name="${PF.esc(d.original_name)}" data-img="${isImg ? '1' : '0'}">
                                ${isImg
                        ? `<img src="${PF.esc(url)}" class="img-fluid rounded mb-1" style="height:78px;width:100%;object-fit:cover;">`
                        : `<div class="py-3 text-primary"><i class="fas fa-file-pdf fa-2x"></i></div>`}
                                <div class="small font-weight-bold text-truncate text-dark">${PF.esc(d.field_key)}</div>
                                <div class="text-muted text-truncate" style="font-size:0.7rem;">${PF.esc(d.original_name)}</div>
                            </a>
                        </div>
                    </div>`;
            }).join('')
            : '<div class="col-12 small text-muted">No documents uploaded.</div>');

        const allNotes = a.notes || [];
        const internalNotes = allNotes.filter(n => Number(n.is_internal) === 1);
        const isDisputed = a.dispute_status === 'open';
        const showReverify = isDisputed || a.status === 'Approved';

        $('#admWsDisputeBadge')
            .toggleClass('d-none', !isDisputed)
            .html(isDisputed ? '<span class="badge badge-danger px-2 py-1">Disputed</span>' : '');
        $('#admWsReverifyBtn').toggleClass('d-none', !showReverify);

        $('#admWsDisputeCard').toggleClass('d-none', !isDisputed && a.dispute_status !== 'reverify');
        if (isDisputed || a.dispute_status === 'reverify') {
            $('#admWsDisputeReason').text(a.dispute_reason || 'Manager raised a dispute for re-verification.');
            $('#admWsDisputeMeta').text(`Raised by: ${a.dispute_raised_by_name || 'Manager'} • ${a.dispute_raised_at || '-'}`);
            $('#admWsDisputeReverifyBtn').toggleClass('d-none', a.status === 'Re-Verify');
        }

        const latestHist = (a.history || [])[0] || null;
        $('#admWsLatestActivityBox').html(latestHist
            ? `<div class="d-flex justify-content-between align-items-center">
                    <span class="font-weight-bold text-primary">${PF.esc(latestHist.to_status)}${latestHist.actor_name ? ' • ' + PF.esc(latestHist.actor_name) : ''}</span>
                    <span class="text-muted">${PF.esc(latestHist.created_at || '')}</span>
               </div>
               <div class="text-muted mt-1">${PF.esc(latestHist.note || 'Status updated')}</div>`
            : '<span class="text-muted">No agent activity recorded yet.</span>');

        const otpReqs = a.otp_requests || [];
        $('#admWsOtpCount').text(otpReqs.length);
        $('#admWsOtpList').html(otpReqs.length
            ? otpReqs.map(o => `
                <div class="pf-inset-card p-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="mono font-weight-bold">#${o.sequence_no} ${PF.esc(o.request_uid)}</span>
                        ${PF.statusBadge(o.status)}
                    </div>
                    <div class="text-muted">${PF.esc(o.purpose_label)} &bull; Req: ${PF.esc(o.requested_by_name || '-')}</div>
                    ${o.otp_value ? `<div class="mono font-weight-bold text-success">OTP: ${PF.esc(o.otp_value)}</div>` : (o.otp_masked ? `<div class="mono text-muted">OTP: ${PF.esc(o.otp_masked)}</div>` : '')}
                    ${o.wrong_reason ? `<div class="text-danger">Wrong reason: ${PF.esc(o.wrong_reason)}</div>` : ''}
                </div>`).join('')
            : '<div class="text-muted">No OTP requests logged.</div>');

        const reviews = a.reviews || [];
        $('#admWsReviewCount').text(reviews.length);
        $('#admWsReviewsList').html(reviews.length
            ? reviews.map(rv => `
                <div class="pf-inset-card p-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="font-weight-bold">${PF.esc(rv.reviewer_name || 'User')}</span>
                        <span class="badge badge-warning text-dark font-weight-bold"><i class="fas fa-star mr-1"></i>${rv.overall_rating}/5</span>
                    </div>
                    <div class="text-muted">Behavior: <strong>${rv.q_behavior}/5</strong> &bull; Comm: <strong>${rv.q_communication}/5</strong></div>
                    ${rv.admin_message ? `<div class="mt-1 text-dark">${PF.esc(rv.admin_message)}</div>` : ''}
                </div>`).join('')
            : '<div class="text-muted">No behavior reviews submitted yet.</div>');

        $('#admWsHistoryList').html((a.history || []).map(h => `
            <li class="list-group-item">
                <div><strong>${h.from_status ? PF.esc(h.from_status) + ' &rarr; ' : ''}${PF.esc(h.to_status)}</strong> <span class="text-muted">${PF.esc(h.actor_name || 'System')}</span></div>
                <div class="text-muted">${PF.esc(h.note || '')} &bull; ${PF.esc(h.created_at)}</div>
            </li>`).join('') || '<li class="list-group-item text-muted">No history.</li>');

        $('#admWsInternalList').html(internalNotes.map(n => `
            <li class="list-group-item px-0">
                <div class="d-flex justify-content-between"><strong>${PF.esc(n.author_name)}</strong><span class="text-muted">${PF.esc(n.created_at)}</span></div>
                <div>${PF.esc(n.note)}</div>
            </li>`).join('') || '<li class="list-group-item px-0 text-muted">No internal remarks.</li>');

        // Show Admin approval / credit actions for Re-Verify, Pending Review, or Approved leads not yet credited
        const isUncreditedApproved = a.status === 'Approved' && Number(a.credited_commission || 0) <= 0;
        const needsAdminDecision = ['Pending Admin Review', 'Processing Completed', 'Verification Successful', 'In Review', 'Re-Verify', 'Processing'].includes(a.status) || isUncreditedApproved;
        $('#admWsPendingActionsFooter').toggleClass('d-none', !needsAdminDecision);
        $('#admWsPendingActionsFooter .btn-adm-ws-decision[data-decision="Approved"][data-credit="0"]').toggleClass('d-none', a.status === 'Approved');
    }

    let lastAdminAppDetail = null;
    function refreshAdminAppWorkspace(fromPoll = false) {
        if (!activeAppId) return;
        PF.api('GET', 'applications/' + activeAppId, { mark_read: 1, _t: Date.now() }).done(res => {
            const a = res.application;
            if (!a) return;
            lastAdminAppDetail = a;
            if (fromPoll && a.chat_sync_token && a.chat_sync_token === lastAdminChatSyncToken) {
                return;
            }
            renderAdminAppWorkspace(a);
        });
    }

    function openAdminAppWorkspace(id) {
        activeAppId = Number(id);
        lastAdminChatSyncToken = '';
        $('#admAppWsNavItem').removeClass('d-none');
        $('#admWsDecisionNote').val('');
        switchTab('application-workspace');
    }

    $(document).on('click', '.btn-view-app', function () {
        openAdminAppWorkspace($(this).data('id'));
    });

    function triggerReverifyFlow(targetId) {
        if (!targetId) return;
        const rowApp = (lastAdminAppDetail && Number(lastAdminAppDetail.id) === Number(targetId))
            ? lastAdminAppDetail
            : ((cachedAppsPage || []).find(x => Number(x.id) === Number(targetId)) || null);

        const openModalWithApp = (a) => {
            $('#revAppId').val(a.id);
            $('#revLeadMeta').text(`${a.app_uid} • ${a.campaign_title} • ${a.customer_name} (${a.customer_mobile})`);
            const hasCurMgr = Boolean(a.assigned_manager_id);
            $('#revCurMgrMeta').text(hasCurMgr ? `Current Manager: ${a.manager_name || ('Manager #' + a.assigned_manager_id)}` : 'Current Manager: Unassigned');
            $('#revModeSame').prop('disabled', !hasCurMgr);
            $('#revModeSameHint').text(hasCurMgr
                ? `Keep assigned to ${a.manager_name || ('Manager #' + a.assigned_manager_id)} so they can reopen & re-verify.`
                : 'No manager currently assigned — choose Specific Manager or Re-Verify Queue.');
            $(`input[name="revAssignMode"][value="${hasCurMgr ? 'same' : 'queue'}"]`).prop('checked', true);
            $('#revSpecificMgrWrap').addClass('d-none');
            $('#revNoteInput').val(a.dispute_reason || '');

            // Populate eligible managers for this campaign
            const fillRevManagers = (mgrList) => {
                const $sel = $('#revManagerSelect').empty();
                (mgrList || []).forEach(m => {
                    const id = m.manager_id ?? m.id;
                    const name = m.full_name || ('Manager #' + id);
                    $sel.append(`<option value="${id}">${PF.esc(name)}${m.mobile ? ' (' + PF.esc(m.mobile) + ')' : ''}</option>`);
                });
                if ($sel.hasClass('select2-hidden-accessible')) {
                    try { $sel.select2('destroy'); } catch (_) { }
                }
                if (typeof $sel.select2 === 'function') {
                    $sel.select2({
                        theme: 'bootstrap4',
                        width: '100%',
                        dropdownParent: $('#adminReverifyModal'),
                        placeholder: 'Search manager...'
                    });
                }
                if (a.assigned_manager_id && $sel.find(`option[value="${a.assigned_manager_id}"]`).length) {
                    $sel.val(String(a.assigned_manager_id)).trigger('change');
                }
            };

            PF.api('GET', `campaigns/${a.campaign_id}`).done(cRes => {
                const c = cRes.campaign || {};
                const restricted = Boolean(c.settings && c.settings.restrict_managers);
                const explicit = (c.assigned_managers || []).filter(m => m.can_view_leads !== false);
                fillRevManagers((explicit.length || restricted) ? explicit : cachedManagers);
            }).fail(() => fillRevManagers(cachedManagers));

            adminReverifyModal.show();
        };

        if (rowApp) {
            openModalWithApp(rowApp);
        } else {
            PF.api('GET', `applications/${targetId}`).done(res => {
                if (res.application) openModalWithApp(res.application);
            });
        }
    }

    $(document).on('change', 'input[name="revAssignMode"]', function () {
        $('#revSpecificMgrWrap').toggleClass('d-none', $(this).val() !== 'specific');
    });

    $('#adminReverifyForm').on('submit', function (e) {
        e.preventDefault();
        const targetId = Number($('#revAppId').val() || 0);
        if (!targetId) return;
        const mode = $('input[name="revAssignMode"]:checked').val() || 'same';
        const targetMgrId = mode === 'specific' ? Number($('#revManagerSelect').val() || 0) : 0;
        const note = $('#revNoteInput').val().trim();
        if (mode === 'specific' && !targetMgrId) {
            PF.toast('Please select a manager for Re-Verify.', 'warning');
            return;
        }
        $('#revSubmitBtn').prop('disabled', true);
        PF.api('POST', `applications/${targetId}/reverify`, {
            note,
            assign_mode: mode,
            target_manager_id: targetMgrId || null
        }).done(res => {
            adminReverifyModal.hide();
            PF.toast('Application set to Re-Verify. Manager can open & process it again.', 'success', 'Re-Verify Enabled');
            if (activeAppId === targetId && res.application) {
                lastAdminAppDetail = res.application;
                renderAdminAppWorkspace(res.application);
            }
            loadDashboard(true);
            loadApplications();
            loadQueue();
        }).fail(xhr => {
            PF.toast(xhr.responseJSON?.message || 'Unable to enable Re-Verify.', 'error');
        }).always(() => {
            $('#revSubmitBtn').prop('disabled', false);
        });
    });

    $('#admWsReverifyBtn, #admWsDisputeReverifyBtn').on('click', () => triggerReverifyFlow(activeAppId));
    $(document).on('click', '.btn-app-reverify', function () {
        triggerReverifyFlow(Number($(this).data('id')));
    });

    $('#admWsBackBtn').on('click', () => switchTab('applications'));

    $(document).on('click', '.btn-adm-doc-preview', function (e) {
        e.preventDefault();
        const url = $(this).data('url');
        const name = $(this).data('name');
        const isImg = $(this).data('img') === '1' || $(this).data('img') === 1;
        $('#admDocModalTitle').text(name);
        $('#admDocModalDownload').attr('href', url).attr('download', name);
        if (isImg) {
            $('#admDocModalPdf').addClass('d-none');
            $('#admDocModalImg').attr('src', url).removeClass('d-none');
        } else {
            $('#admDocModalImg').addClass('d-none');
            $('#admDocModalOpen').attr('href', url);
            $('#admDocModalPdf').removeClass('d-none');
        }
        adminDocModal.show();
    });

    $('#admWsInternalForm').on('submit', function (e) {
        e.preventDefault();
        if (!activeAppId) return;
        const msg = $('#admWsInternalInput').val().trim();
        if (!msg) return;
        PF.api('POST', `applications/${activeAppId}/notes`, { note: msg, is_internal: 1 })
            .done(res => {
                $('#admWsInternalInput').val('');
                renderAdminAppWorkspace(res.application);
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to save remark.', 'error'));
    });

    $(document).on('click', '.btn-adm-ws-decision', function () {
        if (!activeAppId) return;
        const decision = $(this).data('decision');
        const creditAttr = $(this).attr('data-credit');
        const creditBalance = creditAttr !== '0';
        const initialNote = $('#admWsDecisionNote').val().trim();

        const runDecision = (finalNote, reverseCredit = false) => {
            PF.api('POST', `applications/${activeAppId}/decision`, {
                decision,
                note: finalNote,
                credit_balance: decision === 'Approved' ? creditBalance : false,
                reverse_credit: reverseCredit
            }).done(res => {
                $('#admWsDecisionNote').val('');
                PF.toast(`Application marked ${decision}${decision === 'Approved' && creditBalance ? ' & credited' : ''}.`);
                if (res.application) renderAdminAppWorkspace(res.application);
                loadDashboard(true);
                loadApplications();
            }).fail(xhr => {
                if (xhr.status === 409 && xhr.responseJSON?.requires_clawback) {
                    const amt = PF.money(xhr.responseJSON.credited_amount || 0);
                    PF.confirmDialog({
                        title: 'Reverse Credited Commission?',
                        message: `INR ${amt} commission is already credited. Confirm moving to ${decision} AND clawing back INR ${amt} from agent wallet?`,
                        tone: 'danger',
                        confirmText: 'Reverse & Update'
                    }).done(() => runDecision(finalNote, true));
                    return;
                }
                PF.toast(xhr.responseJSON?.message || 'Decision action failed.', 'error');
            });
        };

        if (decision === 'Rejected') {
            PF.confirmDialog({
                title: 'Reject Application',
                message: 'Are you sure you want to reject this lead?',
                tone: 'danger',
                showInput: !initialNote,
                requireInput: !initialNote,
                inputLabel: 'Rejection Reason',
                placeholder: 'Enter clear rejection reason...',
                confirmText: 'Reject Lead'
            }).done(val => runDecision(initialNote || val));
            return;
        }
        if (['On Hold', 'Documents Required'].includes(decision) && !initialNote) {
            PF.confirmDialog({
                title: decision,
                message: `Move lead to "${decision}"?`,
                showInput: true,
                requireInput: false,
                inputLabel: 'Reason / Note (optional)',
                placeholder: 'Optional guidance...',
                confirmText: 'Update Status'
            }).done(val => runDecision(val));
            return;
        }
        if (decision === 'Approved' && creditBalance) {
            PF.confirmDialog({
                title: 'Approve & Credit Commission',
                message: 'Approve this lead and credit the campaign commission to the agent wallet?',
                tone: 'emerald',
                confirmText: 'Approve & Credit'
            }).done(() => runDecision(initialNote));
            return;
        }
        runDecision(initialNote);
    });

    // ------------------------------------------------------------------
    // Queue, Auto-Assign & Manual Assignment
    // ------------------------------------------------------------------
    function loadQueue(fromPoll = false) {
        if (fromPoll && $('#assignModal').hasClass('show')) {
            return;
        }
        const campaignId = $('#adminQueueCampaignFilter').val();
        PF.api('GET', 'queue', campaignId ? { campaign_id: campaignId } : {}).done(res => {
            pollMs = Math.max(3000, Number(res.poll_interval || 3) * 1000);
            if (fromPoll && res.sync_token && res.sync_token === lastQueueSyncToken) {
                return;
            }
            if (res.sync_token) lastQueueSyncToken = res.sync_token;

            const a = res.analytics;
            if (a && a.counts) {
                const mgrs = a.managers || [];
                const liveMgrs = mgrs.filter(m => Number(m.is_live) === 1).length;
                const qCards = [
                    ['Queued', a.counts.queued, 'text-info'],
                    ['Assigned', a.counts.assigned, 'text-primary'],
                    ['Processing', a.counts.processing, 'text-primary'],
                    ['OTP Pending', a.counts.verification_pending, 'text-warning'],
                    ['Avg Wait', PF.formatDuration(a.counts.avg_wait_seconds || 0), 'text-secondary'],
                    ['Online Managers', liveMgrs, 'text-success']
                ];
                $('#adminQueueAnalyticsRow').html(qCards.map(([lbl, val, cls]) => `
                    <div class="col-6 col-md-4 col-xl-2 mb-3">
                        <div class="pf-kpi-card text-center">
                            <div class="pf-kpi-label">${PF.esc(lbl)}</div>
                            <div class="pf-kpi-val ${cls}" style="font-size:1.25rem;">${val ?? 0}</div>
                        </div>
                    </div>`).join(''));

                $('#adminQueueManagersStrip').html(mgrs.map(m => {
                    const live = Number(m.is_live) === 1;
                    return `
                        <div class="col-6 col-md-4 col-xl-3 mb-2">
                            <div class="pf-inset-card p-2 d-flex justify-content-between align-items-center small">
                                <div class="text-truncate mr-2">
                                    <span class="d-inline-block rounded-circle mr-1 ${live ? 'bg-success' : 'bg-secondary'}" style="width:8px;height:8px;"></span>
                                    <span class="font-weight-bold">${PF.esc(m.full_name)}</span>
                                </div>
                                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                    ${PF.statusBadge(m.availability_status || 'offline')}
                                    <span class="badge badge-light border mono">${m.active_locks ?? 0}/${m.max_active_leads ?? 5}</span>
                                </div>
                            </div>
                        </div>`;
                }).join('') || '<div class="col-12 small text-muted">No active backend managers configured.</div>');
            }

            const q = res.queue || [];
            $('#queueCountBadge').text(`${q.length} active`);
            const rowSig = JSON.stringify(q.map(item => [item.id, item.queue_position, item.priority, item.assigned_manager_id, item.status]));
            if (rowSig === lastQueueRowsSig) {
                q.forEach(item => {
                    $(`#queueTableBody tr[data-app-id="${item.id}"] .pf-lock-ttl`).text(item.lock_remaining_sec > 0 ? item.lock_remaining_sec + 's' : '-');
                });
                return;
            }
            lastQueueRowsSig = rowSig;
            $('#queueTableBody').html(q.map(item => `
                <tr data-app-id="${item.id}">
                    <td class="font-weight-bold">${item.queue_position ? ('#' + item.queue_position) : '<span class="badge badge-status pf-pill-indigo">Active</span>'}</td>
                    <td><span class="badge badge-light border">P${item.priority || 1}</span></td>
                    <td class="mono font-weight-bold"><a href="#" class="text-decoration-none btn-view-app" data-id="${item.id}">${PF.esc(item.app_uid)}</a></td>
                    <td>${PF.esc(item.campaign_title)}</td>
                    <td>${PF.esc(item.customer_name)}</td>
                    <td>${PF.esc(item.agent_name)}</td>
                    <td>${PF.esc(item.manager_name || 'Unassigned')}${item.manager_availability ? ' ' + PF.statusBadge(item.manager_availability) : ''}</td>
                    <td class="pf-lock-ttl">${item.lock_remaining_sec > 0 ? item.lock_remaining_sec + 's' : '-'}</td>
                    <td>${PF.statusBadge(item.status)}</td>
                    <td class="text-right"><div class="pf-actions"><button class="btn btn-sm btn-outline-secondary btn-view-app" data-id="${item.id}">Inspect</button><button class="btn btn-sm btn-outline-primary btn-open-assign" data-id="${item.id}" data-uid="${PF.esc(item.app_uid)}">${item.assigned_manager_id ? 'Reassign' : 'Assign'}</button></div></td>
                </tr>`).join('') || '<tr><td colspan="10" class="text-center text-muted py-4">Queue is empty.</td></tr>');
        });
    }

    $('#adminQueueCampaignFilter').on('change', () => { lastQueueSyncToken = ''; lastQueueRowsSig = ''; loadQueue(false); });

    $('#btnQueueAutoAssign').on('click', function () {
        const cid = $('#adminQueueCampaignFilter').val();
        PF.api('POST', 'queue/auto-assign', cid ? { campaign_id: Number(cid) } : {})
            .done(res => {
                PF.toast(`Auto-assigned ${res.assigned_count || 0} queued lead(s).`);
                lastQueueSyncToken = '';
                lastQueueRowsSig = '';
                loadQueue(false);
                loadDashboard();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Auto-assign failed.', 'error'));
    });

    $('#btnQueueReleaseExpired').on('click', function () {
        PF.api('POST', 'queue/release-expired', {})
            .done(res => {
                PF.toast(`Released ${res.released_count || 0} expired lock(s).`);
                lastQueueSyncToken = '';
                lastQueueRowsSig = '';
                loadQueue(false);
                loadDashboard();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to release expired locks.', 'error'));
    });

    $('#btnQueueRefresh').on('click', () => { lastQueueSyncToken = ''; lastQueueRowsSig = ''; loadQueue(false); });

    $(document).on('click', '.btn-open-assign', function () {
        const appId = Number($(this).data('id'));
        const appUid = $(this).data('uid');
        $('#assignAppId').val(appId);
        $('#assignAppLabel').text(`Application: ${appUid}`);
        const $sel = $('#assignManagerId').empty();
        cachedManagers.filter(m => m.status === 'active').forEach(m => {
            const avail = m.availability_status || 'offline';
            $sel.append(`<option value="${m.id}">${PF.esc(m.full_name)} (${avail})</option>`);
        });
        assignModal.show();
    });

    $('#assignForm').on('submit', function (e) {
        e.preventDefault();
        PF.api('POST', 'queue/assign', {
            application_id: Number($('#assignAppId').val()),
            manager_id: Number($('#assignManagerId').val())
        }).done(() => {
            assignModal.hide();
            lastQueueSyncToken = '';
            PF.toast('Application assigned.');
            loadQueue(false);
            loadDashboard();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Assignment failed.', 'error'));
    });

    $('#processOutboxBtn').on('click', function () {
        PF.api('POST', 'notifications/process-outbox', { limit: 50 }).done(res => {
            const o = res.outbox || {};
            PF.toast(`Outbox: ${o.sent || 0} sent, ${o.retried || 0} retried, ${o.failed || 0} failed.`);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to process outbox.', 'error'));
    });

    $('#exportWithdrawalsCsvBtn').on('click', function () {
        if (!cachedWithdrawals.length) { PF.toast('No withdrawals to export.', 'warning'); return; }
        PF.exportCsv(
            'pulseflow-withdrawals.csv',
            ['Request ID', 'Agent', 'Mobile', 'Method', 'Amount', 'Status', 'Reference', 'Requested At'],
            cachedWithdrawals.map(w => [w.request_uid, w.agent_name, w.agent_mobile, w.payout_method, w.amount, w.status, w.payment_reference || '', w.created_at])
        );
    });

    // ------------------------------------------------------------------
    // Users (Agents & Managers) & Agent Details Workspace
    // ------------------------------------------------------------------
    function renderAgentsTable() {
        const q = ($('#agentSearchInput').val() || '').trim().toLowerCase();
        const filtered = cachedAgents.filter(u =>
            !q ||
            (u.agent_code || '').toLowerCase().includes(q) ||
            (u.full_name || '').toLowerCase().includes(q) ||
            (u.mobile || '').toLowerCase().includes(q) ||
            (u.email || '').toLowerCase().includes(q)
        );
        $('#agentsTableBody').html(filtered.map(u => `
            <tr>
                <td class="mono font-weight-bold text-primary">${PF.esc(u.agent_code || ('AG' + String(u.id).padStart(4, '0')))}</td>
                <td><div class="d-flex align-items-center gap-2">${PF.avatar(u.full_name, 'field_agent')}<span class="font-weight-bold">${PF.esc(u.full_name)}</span></div></td>
                <td class="mono">${PF.esc(u.mobile)}</td>
                <td>${PF.esc(u.email || '-')}</td>
                <td>${u.submitted_apps}</td>
                <td>${PF.statusBadge(u.status)}</td>
                <td class="text-right">
                    <div class="pf-actions">
                        <button class="btn btn-sm btn-outline-info btn-view-agent" data-id="${u.id}">Details</button>
                        <button class="btn btn-sm btn-outline-primary btn-edit-user" data-user='${PF.esc(JSON.stringify(u))}'>Edit</button>
                        <div class="btn-group">
                            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Status</button>
                            <div class="dropdown-menu dropdown-menu-right">
                                ${u.status !== 'active' ? `<button type="button" class="dropdown-item text-success font-weight-bold btn-ag-row-status" data-id="${u.id}" data-status="active"><i class="fas fa-check-circle mr-2"></i>Activate Account</button>` : ''}
                                ${u.status !== 'inactive' ? `<button type="button" class="dropdown-item text-warning font-weight-bold btn-ag-row-status" data-id="${u.id}" data-status="inactive"><i class="fas fa-pause-circle mr-2"></i>Deactivate Account</button>` : ''}
                                ${u.status !== 'suspended' ? `<button type="button" class="dropdown-item text-danger font-weight-bold btn-ag-row-status" data-id="${u.id}" data-status="suspended"><i class="fas fa-ban mr-2"></i>Suspend Account</button>` : ''}
                            </div>
                        </div>
                    </div>
                </td>
            </tr>`).join('') || '<tr><td colspan="7" class="text-center text-muted py-4">No agents found.</td></tr>');
    }

    $('#agentSearchInput').on('input', renderAgentsTable);

    function loadUsers(role, targetSelector) {
        PF.api('GET', 'users', { role }).done(res => {
            const list = res.users || [];
            if (role === 'field_agent') {
                cachedAgents = list;
                renderAgentsTable();
            } else {
                $(targetSelector).html(list.map(u => `
                    <tr>
                        <td><div class="d-flex align-items-center gap-2">${PF.avatar(u.full_name, 'backend_manager')}<span class="font-weight-bold">${PF.esc(u.full_name)}</span></div></td>
                        <td class="mono">${PF.esc(u.mobile)}</td>
                        <td>${PF.esc(u.email || '-')}</td>
                        <td><span class="badge badge-light border">${u.active_leads ?? 0} / ${u.max_active_leads ?? 5}</span></td>
                        <td><span class="badge badge-light border mr-1">Day: ${u.today_completed ?? 0}/${u.daily_target ?? 10}</span><span class="badge badge-light border">Mo: ${u.month_completed ?? 0}/${u.monthly_target ?? 200}</span></td>
                        <td>${u.processed_apps}</td>
                        <td><div class="d-inline-flex align-items-center gap-1">${PF.statusBadge(u.status)}${u.availability_status ? PF.statusBadge(u.availability_status) : ''}</div></td>
                        <td class="text-right">
                            <div class="pf-actions">
                                <button class="btn btn-sm btn-outline-info btn-view-mgr" data-id="${u.id}">Details</button>
                                <button class="btn btn-sm btn-outline-primary btn-edit-user" data-user='${PF.esc(JSON.stringify(u))}'>Edit</button>
                            </div>
                        </td>
                    </tr>`).join('') || '<tr><td colspan="8" class="text-center text-muted py-4">No managers found.</td></tr>');
            }
        });
    }

    function renderAgentDetail(rep) {
        const p = rep.profile || {};
        const s = rep.summary || {};
        const w = rep.wallet || {};
        activeAgentDetailId = Number(p.id || 0);
        activeAgentProfile = p;
        $('#admAgentWsNavItem').removeClass('d-none');

        $('#admAgName').text(`${p.full_name || 'Agent'} (${p.agent_code || 'AG' + String(p.id || 0).padStart(4, '0')})`);
        $('#admAgMeta').text(`${p.mobile || '-'} • ${p.email || 'No email'} • Last Login: ${p.last_login_at || 'Never'}`);

        const curStatus = String(p.status || 'active').toLowerCase();
        const statusTextMap = {
            active: { text: 'Account is Active', cls: 'pf-pill-green' },
            inactive: { text: 'Account is Inactive', cls: 'pf-pill-amber' },
            suspended: { text: 'Account is Suspended', cls: 'pf-pill-red' }
        };
        const stInfo = statusTextMap[curStatus] || statusTextMap.active;
        $('#admAgStatusBadge').html(`<span class="badge badge-status ${stInfo.cls}">${PF.esc(stInfo.text)}</span>`);

        const menuItems = [];
        if (curStatus !== 'active') {
            menuItems.push(`<button type="button" class="dropdown-item text-success font-weight-bold btn-ag-quick-status" data-status="active"><i class="fas fa-check-circle mr-2"></i>Activate Account</button>`);
        }
        if (curStatus !== 'inactive') {
            menuItems.push(`<button type="button" class="dropdown-item text-warning font-weight-bold btn-ag-quick-status" data-status="inactive"><i class="fas fa-pause-circle mr-2"></i>Deactivate Account</button>`);
        }
        if (curStatus !== 'suspended') {
            menuItems.push(`<button type="button" class="dropdown-item text-danger font-weight-bold btn-ag-quick-status" data-status="suspended"><i class="fas fa-ban mr-2"></i>Suspend Account</button>`);
        }
        $('#admAgStatusDropdownMenu').html(menuItems.join(''));

        const kpis = [
            ['Available Balance', PF.money(w.available_balance || 0), 'text-success'],
            ['Total Earned', PF.money(w.total_credits || 0), 'text-primary'],
            ['Submitted Leads', s.total_submitted ?? 0, 'text-dark'],
            ['Approved Leads', s.approved_count ?? 0, 'text-success'],
            ['Rejected / Hold', `${s.rejected_count ?? 0} / ${s.on_hold_count ?? 0}`, 'text-danger'],
            ['Pending Queue/Rev', s.pending_count ?? 0, 'text-warning']
        ];
        $('#admAgKpiRow').html(kpis.map(([lbl, val, cls]) => `
            <div class="col-6 col-md-4 col-xl-2 mb-3">
                <div class="pf-kpi-card text-center">
                    <div class="pf-kpi-label">${PF.esc(lbl)}</div>
                    <div class="pf-kpi-val ${cls}" style="font-size:1.25rem;">${PF.esc(val)}</div>
                </div>
            </div>`).join(''));

        $('#admAgOffersBody').html((rep.offer_access || []).map(o => `
            <tr>
                <td class="font-weight-bold">${PF.esc(o.campaign_title)}</td>
                <td>${PF.statusBadge(o.visibility || 'public')}</td>
                <td>${PF.statusBadge(o.access_status)}</td>
                <td class="text-right">
                    <div class="pf-actions">
                        ${o.access_status !== 'approved' ? `<button class="btn btn-xs btn-outline-success btn-ag-offer-act" data-cid="${o.campaign_id}" data-aid="${p.id}" data-dec="approved">Approve</button>` : ''}
                        ${o.access_status !== 'rejected' ? `<button class="btn btn-xs btn-outline-danger btn-ag-offer-act" data-cid="${o.campaign_id}" data-aid="${p.id}" data-dec="rejected">Reject</button>` : ''}
                    </div>
                </td>
            </tr>`).join('') || '<tr><td colspan="4" class="text-center text-muted py-2">No campaign offer entries yet.</td></tr>');

        $('#admAgLeadsBody').html((rep.applications || []).map(a => `
            <tr>
                <td class="mono font-weight-bold">${PF.esc(a.app_uid)}</td>
                <td>${PF.esc(a.campaign_title)}</td>
                <td>${PF.esc(a.customer_name)}</td>
                <td>${PF.statusBadge(a.status)}</td>
                <td class="text-right"><div class="pf-actions"><button class="btn btn-xs btn-outline-primary btn-view-app" data-id="${a.id}">Inspect</button></div></td>
            </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted py-2">No leads submitted.</td></tr>');

        $('#admAgTxBody').html((rep.transactions || []).map(t => `
            <tr>
                <td class="mono">${PF.esc(t.reference_id)}</td>
                <td><span class="badge ${t.tx_type === 'credit' ? 'badge-success' : 'badge-danger'}">${PF.esc(t.tx_type)}</span></td>
                <td class="font-weight-bold">${PF.money(t.amount)}</td>
                <td class="text-muted">${PF.esc(t.created_at)}</td>
            </tr>`).join('') || '<tr><td colspan="4" class="text-center text-muted py-2">No transactions.</td></tr>');

        $('#admAgWdrBody').html((rep.withdrawals || []).map(x => `
            <tr>
                <td class="mono">${PF.esc(x.request_uid)}</td>
                <td class="font-weight-bold">${PF.money(x.amount)}</td>
                <td>${PF.statusBadge(x.status)}</td>
            </tr>`).join('') || '<tr><td colspan="3" class="text-center text-muted py-2">No withdrawals.</td></tr>');

        $('#admAgAuditList').html((rep.audit_logs || []).map(l => `
            <li class="list-group-item d-flex justify-content-between align-items-center">
                <span class="mono font-weight-bold mr-2">${PF.esc(l.action)}</span>
                <span class="text-muted text-nowrap">${PF.esc(l.created_at)}</span>
            </li>`).join('') || '<li class="list-group-item text-muted">No recent activity.</li>');
    }

    function loadAgentDetail(agentId) {
        activeAgentDetailId = Number(agentId);
        PF.api('GET', `agents/${activeAgentDetailId}/report`).done(res => {
            renderAgentDetail(res.report);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to load agent profile.', 'error'));
    }

    $(document).on('click', '.btn-view-agent', function () {
        activeAgentDetailId = Number($(this).data('id'));
        $('#admAgentWsNavItem').removeClass('d-none');
        switchTab('agent-detail');
    });

    $('#admAgBackBtn').on('click', () => switchTab('agents'));

    $('#admAgEditBtn').on('click', function () {
        if (!activeAgentProfile) return;
        const u = activeAgentProfile;
        $('#usrId').val(u.id);
        $('#usrRole').val('field_agent');
        $('#usrAgentCode').val(u.agent_code || '');
        $('#usrName').val(u.full_name || '');
        $('#usrMobile').val(u.mobile || '');
        $('#usrEmail').val(u.email || '');
        $('#usrPassword').val('');
        $('#usrStatus').val(u.status || 'active');
        syncUserRoleFields();
        $('#userModalTitle').text('Edit Agent');
        userModal.show();
    });

    function updateAgentAccountStatus(u, nextStatus) {
        const label = nextStatus === 'active'
            ? 'Activate'
            : (nextStatus === 'inactive' ? 'Deactivate' : 'Suspend');
        PF.confirmDialog({
            title: `${label} Agent Account`,
            message: `Set ${u.full_name}'s account status to "${nextStatus}"?`,
            tone: nextStatus === 'suspended' ? 'danger' : 'primary',
            confirmText: `${label} Account`
        }).done(() => {
            PF.api('POST', 'users', {
                id: Number(u.id),
                role: 'field_agent',
                agent_code: u.agent_code || '',
                full_name: u.full_name,
                mobile: u.mobile,
                email: u.email || '',
                status: nextStatus
            }).done(() => {
                PF.toast(`Account is now ${nextStatus}.`);
                if (activeAgentDetailId === Number(u.id)) {
                    loadAgentDetail(u.id);
                }
                loadUsers('field_agent', '#agentsTableBody');
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to update status.', 'error'));
        });
    }

    $(document).on('click', '.btn-ag-quick-status', function () {
        if (!activeAgentProfile) return;
        updateAgentAccountStatus(activeAgentProfile, $(this).data('status'));
    });

    $(document).on('click', '.btn-ag-row-status', function () {
        const id = Number($(this).data('id'));
        const nextStatus = $(this).data('status');
        const u = (cachedAgents || []).find(a => Number(a.id) === id);
        if (u) updateAgentAccountStatus(u, nextStatus);
    });

    $(document).on('click', '.btn-ag-offer-act', function () {
        const cid = $(this).data('cid');
        const aid = $(this).data('aid');
        const dec = $(this).data('dec');
        PF.api('POST', `campaigns/${cid}/access`, { agent_id: aid, decision: dec })
            .done(() => {
                PF.toast(`Offer request ${dec}.`);
                loadAgentDetail(aid);
                loadDashboard();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
    });

    function renderManagerDetailModal(rep) {
        const p = rep.profile || {};
        const m = rep.metrics || {};
        $('#mgrDetailTitle').text(`${p.full_name || 'Manager'} • Performance & Details`);
        $('#mgrDetailMeta').text(`${p.mobile || ''} • ${p.email || 'No email'} • Availability: ${p.availability_status || 'offline'} • Last Login: ${p.last_login_at || 'Never'}`);

        const permCols = [
            ['can_view_leads', 'Leads'], ['can_view_customer', 'Customer'], ['can_view_docs', 'Docs'],
            ['can_chat', 'Chat'], ['can_request_otp', 'Req OTP'], ['can_mark_wrong_otp', 'Wrong OTP'],
            ['can_update_status', 'Status'], ['can_complete', 'Complete'], ['can_push_admin_review', 'Push Review'],
            ['can_direct_approve', 'Direct Appr'], ['can_approve_with_credit', 'Appr+Credit'],
            ['can_reject', 'Reject'], ['can_hold', 'Hold']
        ];

        const campsHtml = (rep.assigned_campaigns || []).map(c => {
            const badges = permCols
                .filter(([k]) => Number(c[k]) === 1)
                .map(([, lbl]) => `<span class="badge badge-light border mr-1 mb-1">${PF.esc(lbl)}</span>`)
                .join('');
            return `<tr><td class="font-weight-bold">${PF.esc(c.title)}</td><td>${PF.statusBadge(c.status)}</td><td>${c.total_assigned || 0} / <strong>${c.total_completed || 0}</strong></td><td>${badges || '-'}</td></tr>`;
        }).join('') || '<tr><td colspan="4" class="text-center text-muted py-2">No campaign-specific restriction (uses default queue access).</td></tr>';

        const recentAppsHtml = (rep.recent_applications || []).map(a => `
            <tr>
                <td class="mono font-weight-bold">${PF.esc(a.app_uid)}</td>
                <td>${PF.esc(a.campaign_title)}</td>
                <td>${PF.esc(a.customer_name)}</td>
                <td>${PF.statusBadge(a.status)}</td>
                <td class="text-muted">${PF.esc(a.updated_at)}</td>
            </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted py-2">No leads assigned yet.</td></tr>';

        const auditHtml = (rep.recent_audit || []).map(l => `
            <li class="list-group-item py-1 d-flex justify-content-between align-items-center small">
                <span class="mono font-weight-bold mr-2">${PF.esc(l.action)}</span>
                <span class="text-muted text-nowrap">${PF.esc(l.created_at)}</span>
            </li>`).join('') || '<li class="list-group-item text-muted small">No recent activity.</li>';

        const attRowsHtml = (rep.attendance_history || []).map(at => {
            const mins = Math.round((Number(at.total_active_seconds || 0)) / 60);
            return `
                <tr>
                    <td class="mono">${PF.esc(at.work_date)}</td>
                    <td class="mono text-success">${PF.esc((at.checked_in_at || '-').slice(11, 19) || at.checked_in_at || '-')}</td>
                    <td class="mono text-danger">${PF.esc(at.checked_out_at ? ((at.checked_out_at || '').slice(11, 19) || at.checked_out_at) : 'Active')}</td>
                    <td>${mins} min</td>
                </tr>`;
        }).join('') || '<tr><td colspan="4" class="text-center text-muted py-2">No attendance logged yet.</td></tr>';
        const todayAtt = rep.today_attendance || {};

        $('#mgrDetailBody').html(`
            <div class="pf-inset-card p-2 mb-3 small d-flex flex-wrap justify-content-between align-items-center">
                <span><strong>Today Attendance:</strong> ${todayAtt.checked_in_at ? `Checked In <span class="mono text-success">${PF.esc(todayAtt.checked_in_at)}</span>` : '<span class="text-muted">Not Checked In</span>'}${todayAtt.checked_out_at ? ` &bull; Checked Out <span class="mono text-danger">${PF.esc(todayAtt.checked_out_at)}</span>` : ''}</span>
                <span class="badge badge-light border">Active Time: ${Math.round((Number(todayAtt.total_active_seconds || 0)) / 60)} min</span>
            </div>
            <div class="row mb-3">
                <div class="col-md-5 mb-2 mb-md-0">
                    <div class="pf-inset-card p-3 h-100">
                        <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Expected Targets &amp; Workload Cap</h6>
                        <form id="mgrTargetForm" data-id="${p.id}" class="row align-items-end">
                            <div class="col-4 mb-2"><label class="small mb-1 font-weight-bold">Daily Target</label><input type="number" min="0" max="10000" class="form-control form-control-sm" id="detDailyTarget" value="${m.daily_target ?? 10}"></div>
                            <div class="col-4 mb-2"><label class="small mb-1 font-weight-bold">Monthly Target</label><input type="number" min="0" max="100000" class="form-control form-control-sm" id="detMonthlyTarget" value="${m.monthly_target ?? 200}"></div>
                            <div class="col-4 mb-2"><label class="small mb-1 font-weight-bold">Max Active</label><input type="number" min="1" max="100" class="form-control form-control-sm" id="detMaxActive" value="${p.max_active_leads ?? 5}"></div>
                            <div class="col-12 mt-1"><button type="submit" class="btn btn-sm btn-gradient-primary btn-block">Update Expected Report Targets</button></div>
                        </form>
                    </div>
                </div>
                <div class="col-md-7">
                    <div class="pf-inset-card p-3 h-100">
                        <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Target Achievement &amp; Lead Metrics</h6>
                        <div class="row small mb-2">
                            <div class="col-6">
                                <div class="d-flex justify-content-between font-weight-bold mb-1"><span>Daily Progress</span><span>${m.today_completed ?? 0} / ${m.daily_target ?? 10} (${m.daily_progress_pct ?? 0}%)</span></div>
                                <div class="progress progress-sm rounded"><div class="progress-bar bg-primary" style="width:${m.daily_progress_pct ?? 0}%"></div></div>
                            </div>
                            <div class="col-6">
                                <div class="d-flex justify-content-between font-weight-bold mb-1"><span>Monthly Progress</span><span>${m.month_completed ?? 0} / ${m.monthly_target ?? 200} (${m.monthly_progress_pct ?? 0}%)</span></div>
                                <div class="progress progress-sm rounded"><div class="progress-bar bg-success" style="width:${m.monthly_progress_pct ?? 0}%"></div></div>
                            </div>
                        </div>
                        <div class="row text-center small mt-2">
                            <div class="col-3"><div class="p-2 bg-white rounded border"><div class="text-muted">Active</div><strong>${m.active_assigned ?? 0}</strong></div></div>
                            <div class="col-3"><div class="p-2 bg-white rounded border"><div class="text-muted">Approved</div><strong class="text-success">${m.approved_count ?? 0}</strong></div></div>
                            <div class="col-3"><div class="p-2 bg-white rounded border"><div class="text-muted">Hold / Rej</div><strong>${m.on_hold_count ?? 0} / <span class="text-danger">${m.rejected_count ?? 0}</span></strong></div></div>
                            <div class="col-3"><div class="p-2 bg-white rounded border"><div class="text-muted">OTPs</div><strong class="text-primary">${m.otp_requests_handled ?? 0}</strong></div></div>
                        </div>
                    </div>
                </div>
            </div>
            <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Assigned Campaigns &amp; Project Permissions</h6>
            <div class="table-responsive mb-3">
                <table class="table table-sm table-bordered small mb-0">
                    <thead><tr><th>Campaign</th><th>Status</th><th>Handled / Done</th><th>Permissions</th></tr></thead>
                    <tbody>${campsHtml}</tbody>
                </table>
            </div>
            <div class="row">
                <div class="col-lg-8 mb-2 mb-lg-0">
                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Recent Leads Handled</h6>
                    <div class="table-responsive" style="max-height:220px;">
                        <table class="table table-sm small mb-0">
                            <thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Status</th><th>Updated</th></tr></thead>
                            <tbody>${recentAppsHtml}</tbody>
                        </table>
                    </div>
                </div>
                <div class="col-lg-4">
                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Daily Check-In / Out History</h6>
                    <div class="table-responsive mb-2" style="max-height:130px;">
                        <table class="table table-sm small mb-0">
                            <thead><tr><th>Date</th><th>In</th><th>Out</th><th>Active</th></tr></thead>
                            <tbody>${attRowsHtml}</tbody>
                        </table>
                    </div>
                    <h6 class="small font-weight-bold text-uppercase text-muted mb-2">Recent Activity Log</h6>
                    <ul class="list-group list-group-flush" style="max-height:150px;overflow-y:auto;">${auditHtml}</ul>
                </div>
            </div>
        `);
    }

    $(document).on('click', '.btn-view-mgr', function () {
        const id = Number($(this).data('id'));
        PF.api('GET', `managers/${id}/report`).done(res => {
            renderManagerDetailModal(res.report);
            mgrDetailModal.show();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to load manager report.', 'error'));
    });

    $(document).on('submit', '#mgrTargetForm', function (e) {
        e.preventDefault();
        const id = Number($(this).data('id'));
        PF.api('POST', `managers/${id}/targets`, {
            daily_target: Number($('#detDailyTarget').val() || 0),
            monthly_target: Number($('#detMonthlyTarget').val() || 0),
            max_active_leads: Number($('#detMaxActive').val() || 5)
        }).done(res => {
            PF.toast('Manager expected targets updated.');
            renderManagerDetailModal(res.report);
            loadDashboard();
            loadUsers('backend_manager', '#managersTableBody');
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to update targets.', 'error'));
    });

    function syncUserRoleFields() {
        const role = $('#usrRole').val();
        $('#usrAgentCodeWrap').toggleClass('d-none', role !== 'field_agent');
        $('#usrMaxLeadsWrap').toggleClass('d-none', role !== 'backend_manager');
    }

    $('#usrRole').on('change', syncUserRoleFields);

    $('.btn-new-user').on('click', function () {
        $('#userForm')[0].reset();
        $('#usrId').val(0);
        $('#usrRole').val($(this).data('role'));
        $('#usrMaxLeads').val(5);
        $('#usrDailyTarget').val(10);
        $('#usrMonthlyTarget').val(200);
        syncUserRoleFields();
        $('#userModalTitle').text('Create User');
        userModal.show();
    });

    $(document).on('click', '.btn-edit-user', function () {
        const u = JSON.parse($(this).attr('data-user'));
        $('#usrId').val(u.id);
        $('#usrRole').val(u.role_slug);
        $('#usrAgentCode').val(u.agent_code || '');
        $('#usrMaxLeads').val(u.max_active_leads || 5);
        $('#usrDailyTarget').val(u.daily_target ?? 10);
        $('#usrMonthlyTarget').val(u.monthly_target ?? 200);
        $('#usrName').val(u.full_name);
        $('#usrMobile').val(u.mobile);
        $('#usrEmail').val(u.email || '');
        $('#usrPassword').val('');
        $('#usrStatus').val(u.status);
        syncUserRoleFields();
        $('#userModalTitle').text('Edit User');
        userModal.show();
    });

    $('#userForm').on('submit', function (e) {
        e.preventDefault();
        PF.api('POST', 'users', {
            id: Number($('#usrId').val()) || 0,
            role: $('#usrRole').val(),
            agent_code: $('#usrAgentCode').val().trim(),
            max_active_leads: Number($('#usrMaxLeads').val() || 5),
            daily_target: Number($('#usrDailyTarget').val() ?? 10),
            monthly_target: Number($('#usrMonthlyTarget').val() ?? 200),
            full_name: $('#usrName').val().trim(),
            mobile: $('#usrMobile').val().trim(),
            email: $('#usrEmail').val().trim(),
            password: $('#usrPassword').val(),
            status: $('#usrStatus').val()
        }).done(() => {
            userModal.hide();
            PF.toast('User saved.');
            loadManagersCache();
            loadTabData(currentTab);
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to save user.', 'error'));
    });

    // ------------------------------------------------------------------
    // Wallets & Withdrawals
    // ------------------------------------------------------------------
    function loadWalletAndWithdrawals() {
        PF.api('GET', 'wallet').done(res => {
            $('#walletsTableBody').html((res.wallets || []).map(w => `
                <tr>
                    <td class="font-weight-bold">${PF.esc(w.full_name)}</td>
                    <td>${PF.money(w.total_credits)}</td>
                    <td>${PF.money(w.total_debits)}</td>
                    <td>${PF.money(w.pending_withdrawals)}</td>
                    <td class="font-weight-bold text-success">${PF.money(w.available_balance)}</td>
                </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted py-3">No wallets.</td></tr>');

            $('#transactionsTableBody').html((res.transactions || []).map(t => `
                <tr>
                    <td class="mono">${PF.esc(t.reference_id)}</td>
                    <td>${PF.esc(t.user_name)}</td>
                    <td><span class="badge ${t.tx_type === 'credit' ? 'badge-success' : 'badge-danger'}">${PF.esc(t.tx_type)}</span></td>
                    <td class="font-weight-bold">${PF.money(t.amount)}</td>
                    <td>${PF.esc(t.created_at)}</td>
                </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted py-3">No transactions.</td></tr>');
        });

        PF.api('GET', 'withdrawals').done(res => {
            cachedWithdrawals = res.withdrawals || [];
            $('#withdrawalsTableBody').html(cachedWithdrawals.map(w => `
                <tr>
                    <td class="mono font-weight-bold">${PF.esc(w.request_uid)}</td>
                    <td>${PF.esc(w.agent_name)}</td>
                    <td>${PF.esc(w.payout_method)}</td>
                    <td class="font-weight-bold">${PF.money(w.amount)}</td>
                    <td>${PF.statusBadge(w.status)}</td>
                    <td class="mono">${PF.esc(w.payment_reference || '-')}</td>
                    <td class="text-right">
                        <div class="pf-actions">
                            ${w.status === 'pending' ? `<button class="btn btn-sm btn-outline-primary btn-wdr-act" data-id="${w.id}" data-act="approve">Approve</button>` : ''}
                            ${['pending', 'approved'].includes(w.status) ? `<button class="btn btn-sm btn-gradient-emerald btn-wdr-act" data-id="${w.id}" data-act="mark_paid">Mark Paid</button><button class="btn btn-sm btn-outline-danger btn-wdr-act" data-id="${w.id}" data-act="reject">Reject</button>` : ''}
                        </div>
                    </td>
                </tr>`).join('') || '<tr><td colspan="7" class="text-center text-muted py-4">No withdrawal requests.</td></tr>');
        });
    }

    $(document).on('click', '.btn-wdr-act', function () {
        const id = $(this).data('id');
        const action = $(this).data('act');
        const submitWdr = (paymentRef) => {
            PF.api('POST', `withdrawals/${id}/process`, { action, payment_reference: paymentRef || '' })
                .done(() => { PF.toast('Withdrawal updated.'); loadWalletAndWithdrawals(); loadDashboard(true); })
                .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Action failed.', 'error'));
        };
        if (action === 'mark_paid') {
            PF.confirmDialog({
                title: 'Mark Withdrawal Paid',
                message: 'Record payment reference / UTR to debit agent wallet:',
                tone: 'emerald',
                showInput: true,
                requireInput: false,
                inputLabel: 'Payment Reference (optional)',
                placeholder: 'e.g. UTR123456789',
                confirmText: 'Mark Paid'
            }).done(val => submitWdr(val));
        } else if (action === 'reject') {
            PF.confirmDialog({
                title: 'Reject Withdrawal',
                message: 'Reject this payout request and release reserved balance back to agent wallet?',
                tone: 'danger',
                confirmText: 'Reject'
            }).done(() => submitWdr(''));
        } else {
            submitWdr('');
        }
    });

    // ------------------------------------------------------------------
    // Notifications, Custom Recipient Groups & Targeted FCM
    // ------------------------------------------------------------------
    function syncNotifModePanels() {
        const mode = $('#notifTargetMode').val() || 'users';
        $('#notifPanelUsers').toggleClass('d-none', mode !== 'users');
        $('#notifPanelRole').toggleClass('d-none', mode !== 'role');
        $('#notifPanelGroup').toggleClass('d-none', mode !== 'group');
        $('#notifPanelCampaign').toggleClass('d-none', mode !== 'campaign_segment');
        const seg = $('#notifCampSegment').val() || '';
        $('#notifBeforeDateWrap').toggleClass('d-none', mode !== 'campaign_segment' || seg !== 'submitted_before');
    }

    function renderNotifUsersChecklist() {
        const q = ($('#notifUserSearch').val() || '').trim().toLowerCase();
        const combined = [...cachedAgents, ...cachedManagers].filter(u => u.status === 'active');
        const filtered = combined.filter(u =>
            !q ||
            (u.full_name || '').toLowerCase().includes(q) ||
            (u.mobile || '').toLowerCase().includes(q) ||
            (u.agent_code || '').toLowerCase().includes(q) ||
            (u.role_slug || '').toLowerCase().includes(q)
        );
        $('#notifUsersChecklist').html(filtered.map(u => {
            const uid = Number(u.id);
            const checked = selectedNotifUserIds.has(uid) ? 'checked' : '';
            const roleLbl = u.role_slug === 'backend_manager' ? 'Manager' : (u.agent_code || 'Agent');
            return `
                <label class="d-flex align-items-center justify-content-between py-1 px-2 border-bottom mb-0" style="cursor:pointer;">
                    <div class="d-flex align-items-center min-width-0 mr-2">
                        <input type="checkbox" class="mr-2 notif-user-chk" value="${uid}" ${checked}>
                        <div class="min-width-0">
                            <div class="small font-weight-bold text-truncate">${PF.esc(u.full_name)}</div>
                            <div class="text-muted mono" style="font-size:0.72rem;">${PF.esc(u.mobile || '')}</div>
                        </div>
                    </div>
                    <span class="badge badge-light border flex-shrink-0">${PF.esc(roleLbl)}</span>
                </label>`;
        }).join('') || '<div class="text-center text-muted small py-3">No matching active users.</div>');
    }

    function renderNotifCampaignDropdown() {
        const cur = $('#notifCampSelect').val();
        const opts = '<option value="">-- Select campaign --</option>' + (cachedCampaigns || []).map(c =>
            `<option value="${c.id}">${PF.esc(c.title)} (${PF.esc(c.status)})</option>`
        ).join('');
        $('#notifCampSelect').html(opts);
        if (cur) $('#notifCampSelect').val(cur);
    }

    function renderCustomGroups() {
        const selCur = $('#notifGroupSelect').val();
        $('#notifGroupSelect').html(
            '<option value="">-- Choose a custom recipient list --</option>' +
            (cachedNotifGroups || []).map(g => `<option value="${g.id}">${PF.esc(g.name)} (${g.member_count} users)</option>`).join('')
        );
        if (selCur) $('#notifGroupSelect').val(selCur);

        $('#customGroupsList').html((cachedNotifGroups || []).map(g => `
            <li class="list-group-item d-flex justify-content-between align-items-center py-2">
                <div class="min-width-0 mr-2">
                    <div class="font-weight-bold text-truncate">${PF.esc(g.name)}</div>
                    <div class="text-muted" style="font-size:0.74rem;">${g.member_count} member(s)${g.description ? ' &bull; ' + PF.esc(g.description) : ''}</div>
                </div>
                <div class="pf-actions flex-shrink-0">
                    <button type="button" class="btn btn-xs btn-outline-primary btn-use-group" data-id="${g.id}">Select</button>
                    <button type="button" class="btn btn-xs btn-outline-danger btn-del-group" data-id="${g.id}">Delete</button>
                </div>
            </li>`).join('') || '<li class="list-group-item text-center text-muted py-3">No custom lists saved yet. Select users or a campaign segment and click "Save as Custom List".</li>');
    }

    function buildTargetPayload() {
        const mode = $('#notifTargetMode').val() || 'users';
        const payload = { mode };
        if (mode === 'users') {
            payload.user_ids = Array.from(selectedNotifUserIds);
        } else if (mode === 'role') {
            payload.role_target = $('#broadcastRole').val();
        } else if (mode === 'group') {
            payload.group_id = Number($('#notifGroupSelect').val() || 0);
        } else if (mode === 'campaign_segment') {
            payload.campaign_id = Number($('#notifCampSelect').val() || 0);
            payload.segment = $('#notifCampSegment').val() || 'has_access';
            payload.before_date = $('#notifBeforeDate').val() || '';
        }
        return payload;
    }

    $('#notifTargetMode, #notifCampSegment').on('change', function () {
        syncNotifModePanels();
        $('#notifPreviewResult').addClass('d-none').empty();
        $('#notifPreviewCountBadge').text('Not previewed');
    });
    $('#notifUserSearch').on('input', renderNotifUsersChecklist);

    $(document).on('change', '.notif-user-chk', function () {
        const uid = Number($(this).val());
        if ($(this).is(':checked')) selectedNotifUserIds.add(uid);
        else selectedNotifUserIds.delete(uid);
        $('#notifPreviewCountBadge').text(`${selectedNotifUserIds.size} selected`);
    });

    $('#notifSelectAllUsersBtn').on('click', function () {
        $('#notifUsersChecklist .notif-user-chk').each(function () {
            $(this).prop('checked', true);
            selectedNotifUserIds.add(Number($(this).val()));
        });
        $('#notifPreviewCountBadge').text(`${selectedNotifUserIds.size} selected`);
    });

    $('#notifClearUsersBtn').on('click', function () {
        selectedNotifUserIds.clear();
        $('#notifUsersChecklist .notif-user-chk').prop('checked', false);
        $('#notifPreviewCountBadge').text('0 selected');
    });

    $('#btnPreviewNotifTargets').on('click', function () {
        const payload = buildTargetPayload();
        PF.api('POST', 'notifications/preview-targets', payload)
            .done(res => {
                const cnt = Number(res.recipient_count || 0);
                const devs = Number(res.fcm_devices || 0);
                $('#notifPreviewCountBadge').text(`${cnt} user(s) • ${devs} FCM device(s)`);
                const chips = (res.users || []).map(u => `
                    <span class="badge badge-light border mr-1 mb-1">
                        ${PF.esc(u.full_name)} ${u.fcm_ready ? '<i class="fas fa-bell text-success ml-1" title="FCM active"></i>' : '<i class="fas fa-bell-slash text-muted ml-1" title="No FCM token"></i>'}
                    </span>`).join('');
                $('#notifPreviewResult').removeClass('d-none').html(
                    cnt > 0
                        ? `<div class="mb-1 font-weight-bold text-primary">${cnt} matched recipient(s) (${devs} push-ready):</div><div>${chips}${cnt > 100 ? '<span class="text-muted small ml-1">...</span>' : ''}</div>`
                        : '<span class="text-warning font-weight-bold">No active users matched this criteria.</span>'
                );
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to preview audience.', 'error'));
    });

    function saveCurrentTargetsAsGroup() {
        const payload = buildTargetPayload();
        PF.api('POST', 'notifications/preview-targets', payload).done(res => {
            const ids = (res.users || []).map(u => u.id);
            if (!ids.length) {
                PF.toast('Select or match at least one active user first.', 'warning');
                return;
            }
            PF.confirmDialog({
                title: 'Save Custom Recipient List',
                message: `Save ${res.recipient_count} matched user(s) into a reusable custom list:`,
                showInput: true,
                requireInput: true,
                inputLabel: 'Custom List Name',
                placeholder: 'e.g. Priority KYC Agents / Campaign Leads Team',
                confirmText: 'Save List'
            }).done(name => {
                PF.api('POST', 'notification-groups', { name, member_user_ids: ids })
                    .done(gRes => {
                        PF.toast(`Custom list "${name}" saved.`);
                        loadCustomGroups();
                        if (gRes.group && gRes.group.id) {
                            $('#notifTargetMode').val('group');
                            syncNotifModePanels();
                            setTimeout(() => $('#notifGroupSelect').val(String(gRes.group.id)), 250);
                        }
                    })
                    .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to save list.', 'error'));
            });
        });
    }

    $('#btnSaveCustomListFromTargets, #btnNewCustomGroup').on('click', saveCurrentTargetsAsGroup);

    $(document).on('click', '.btn-use-group', function () {
        const gid = String($(this).data('id'));
        $('#notifTargetMode').val('group');
        syncNotifModePanels();
        $('#notifGroupSelect').val(gid);
        $('#btnPreviewNotifTargets').trigger('click');
    });

    $(document).on('click', '.btn-del-group', function () {
        const gid = $(this).data('id');
        PF.confirmDialog({
            title: 'Delete Custom List',
            message: 'Remove this custom recipient list?',
            tone: 'danger',
            confirmText: 'Delete'
        }).done(() => {
            PF.api('DELETE', 'notification-groups/' + gid, {})
                .done(() => { PF.toast('Custom list removed.'); loadCustomGroups(); })
                .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to delete list.', 'error'));
        });
    });

    $(document).on('click', '.btn-jump-notif', function () {
        const mode = $(this).data('mode') || 'users';
        switchTab('notifications');
        $('#notifTargetMode').val(mode);
        syncNotifModePanels();
    });

    function loadCustomGroups() {
        PF.api('GET', 'notification-groups').done(res => {
            cachedNotifGroups = res.groups || [];
            renderCustomGroups();
        });
    }

    function loadNotifications() {
        syncNotifModePanels();
        if (!cachedAgents.length && !cachedManagers.length) {
            PF.api('GET', 'users', { limit: 500 }).done(res => {
                const all = res.users || [];
                cachedAgents = all.filter(u => u.role_slug === 'field_agent');
                cachedManagers = all.filter(u => u.role_slug === 'backend_manager');
                renderNotifUsersChecklist();
            });
        } else {
            renderNotifUsersChecklist();
        }
        if (!cachedCampaigns.length) {
            PF.api('GET', 'campaigns').done(res => {
                cachedCampaigns = res.campaigns || [];
                renderNotifCampaignDropdown();
            });
        } else {
            renderNotifCampaignDropdown();
        }
        loadCustomGroups();

        PF.api('GET', 'notifications', { search: ($('#notifSearchInput').val() || '').trim() }).done(res => {
            lastNotifRes = {
                notifications: res.notifications || [],
                dispatches: res.dispatches || []
            };
            renderNotificationsFeed();
        });
    }

    function renderNotificationsFeed() {
        const q = ($('#notifSearchInput').val() || '').trim().toLowerCase();
        const scope = $('#notifHistoryScope').val() || 'sent';
        const dispatches = (lastNotifRes.dispatches || []).map(d => ({
            kind: 'sent',
            title: d.title,
            body: d.body,
            icon_url: d.icon_url,
            image_url: d.image_url,
            created_at: d.created_at,
            meta: `${d.target_summary || d.target_mode} • ${d.recipient_count} user(s) • ${d.queued_devices} FCM device(s)${d.sender_name ? ' • By ' + d.sender_name : ''}`,
            is_read: true
        }));
        const inbox = (lastNotifRes.notifications || []).map(n => ({
            kind: 'inbox',
            title: n.title,
            body: n.body,
            icon_url: n.icon_url,
            image_url: n.image_url,
            created_at: n.created_at,
            meta: `Inbox • ${n.event_type || 'system'}`,
            is_read: Boolean(n.is_read)
        }));

        let items = [];
        if (scope === 'sent') items = dispatches;
        else if (scope === 'inbox') items = inbox;
        else items = [...dispatches, ...inbox].sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)));

        if (q) {
            items = items.filter(it =>
                (it.title || '').toLowerCase().includes(q) ||
                (it.body || '').toLowerCase().includes(q) ||
                (it.meta || '').toLowerCase().includes(q)
            );
        }

        $('#notificationsList').html(items.map(it => `
            <li class="list-group-item d-flex justify-content-between align-items-start gap-2 ${it.is_read ? '' : 'bg-light'}">
                ${it.icon_url ? `<img src="${PF.esc(it.icon_url)}" alt="Icon" width="36" height="36" class="rounded border flex-shrink-0" style="object-fit:cover;">` : ''}
                <div class="min-width-0 flex-fill">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="badge ${it.kind === 'sent' ? 'pf-pill-indigo' : 'pf-pill-sky'} badge-status">${it.kind === 'sent' ? 'Sent' : 'Inbox'}</span>
                        <span class="fw-semibold">${PF.esc(it.title)}</span>
                    </div>
                    <div class="text-muted mt-1">${PF.esc(it.body)}</div>
                    <div class="text-muted mt-1" style="font-size:0.72rem;">${PF.esc(it.meta)}</div>
                    ${it.image_url ? `<img src="${PF.esc(it.image_url)}" alt="Banner" class="img-fluid rounded border mt-2" style="max-height:95px;">` : ''}
                </div>
                <small class="text-muted flex-shrink-0">${PF.esc(it.created_at)}</small>
            </li>`).join('') || '<li class="list-group-item text-center text-muted py-4">No matching notifications found.</li>');
    }

    let notifSearchDebounce = null;
    $('#notifSearchInput').on('input', function () {
        renderNotificationsFeed();
        clearTimeout(notifSearchDebounce);
        notifSearchDebounce = setTimeout(() => {
            PF.api('GET', 'notifications', { search: ($('#notifSearchInput').val() || '').trim() }).done(res => {
                lastNotifRes = { notifications: res.notifications || [], dispatches: res.dispatches || [] };
                renderNotificationsFeed();
            });
        }, 280);
    });
    $('#notifHistoryScope').on('change', renderNotificationsFeed);

    function syncNotifUploadSendState() {
        const busy = pendingNotifUploads > 0 || isSendingNotif;
        const $btn = $('#sendNotifBtn');
        $btn.prop('disabled', busy);
        if (isSendingNotif) {
            $btn.html('<i class="fas fa-spinner fa-spin"></i><span>Sending...</span>');
        } else if (pendingNotifUploads > 0) {
            $btn.html('<i class="fas fa-spinner fa-spin"></i><span>Uploading image... Please wait</span>');
        } else {
            $btn.html('<i class="fas fa-paper-plane"></i><span>Send Notification</span>');
        }
    }

    function uploadNotifMedia(kind, file) {
        if (!file) return;
        const isIcon = kind === 'icon';
        const $badge = $(isIcon ? '#notifIconStateBadge' : '#notifBannerStateBadge');
        $badge.attr('class', 'badge badge-warning').text('Uploading...');
        pendingNotifUploads++;
        syncNotifUploadSendState();

        const fd = new FormData();
        fd.append('kind', kind);
        fd.append('file', file);

        PF.api('POST', 'notifications/upload-media', fd)
            .done(res => {
                if (isIcon) {
                    uploadedNotifIconUrl = res.url || '';
                    $('#notifIconThumb').attr('src', uploadedNotifIconUrl);
                    $('#notifIconPreviewBox').removeClass('d-none');
                } else {
                    uploadedNotifBannerUrl = res.url || '';
                    $('#notifBannerThumb').attr('src', uploadedNotifBannerUrl);
                    $('#notifBannerPreviewBox').removeClass('d-none');
                }
                $badge.attr('class', 'badge badge-success').text('Uploaded');
                PF.toast(`${isIcon ? 'Short icon' : 'Banner image'} uploaded.`);
            })
            .fail(xhr => {
                $badge.attr('class', 'badge badge-danger').text('Failed');
                if (isIcon) {
                    $('#notifIconFile').val('');
                } else {
                    $('#notifBannerFile').val('');
                }
                PF.toast(xhr.responseJSON?.message || 'Image upload failed.', 'error');
            })
            .always(() => {
                pendingNotifUploads = Math.max(0, pendingNotifUploads - 1);
                syncNotifUploadSendState();
            });
    }

    $('#notifIconFile').on('change', function () {
        if (this.files && this.files[0]) uploadNotifMedia('icon', this.files[0]);
    });
    $('#notifBannerFile').on('change', function () {
        if (this.files && this.files[0]) uploadNotifMedia('banner', this.files[0]);
    });

    $('#btnRemoveNotifIcon').on('click', () => {
        uploadedNotifIconUrl = '';
        $('#notifIconFile').val('');
        $('#notifIconPreviewBox').addClass('d-none');
        $('#notifIconStateBadge').attr('class', 'badge badge-light border').text('Optional');
    });
    $('#btnRemoveNotifBanner').on('click', () => {
        uploadedNotifBannerUrl = '';
        $('#notifBannerFile').val('');
        $('#notifBannerPreviewBox').addClass('d-none');
        $('#notifBannerStateBadge').attr('class', 'badge badge-light border').text('Optional');
    });

    $('#btnPreviewNotifMobile').on('click', function () {
        const title = $('#broadcastTitle').val().trim() || 'PulseFlow Notification Title';
        const body = $('#broadcastBody').val().trim() || 'This is how your push notification message and photos appear on an agent phone.';
        const isUrgent = $('#notifAlertStyle').val() === 'high_bell';
        const defaultLogo = ($('meta[name="pf-base"]').attr('content') || '') + '/assets/img/logo-pulseflow.png';
        const defaultPush = ($('meta[name="pf-base"]').attr('content') || '') + '/assets/img/icon-fcm-push.png';

        $('#mobPrevTitle, #mobPrevAppTitle').text(title);
        $('#mobPrevBody, #mobPrevAppBody').text(body);
        $('#mobPrevIcon').attr('src', uploadedNotifIconUrl || defaultLogo);
        $('#mobPrevAppIcon').attr('src', uploadedNotifIconUrl || defaultPush);

        if (uploadedNotifBannerUrl) {
            $('#mobPrevBanner, #mobPrevAppBanner').attr('src', uploadedNotifBannerUrl).removeClass('d-none');
        } else {
            $('#mobPrevBanner, #mobPrevAppBanner').addClass('d-none').attr('src', '');
        }

        if (isUrgent) {
            $('#mobPrevModeLabel').text('IN-APP URGENT LIVE BANNER');
            $('#mobPrevInAppCard').css({ background: '#1e293b', color: '#ffffff', borderColor: '#334155' });
            $('#mobPrevAppTitle').css('color', '#ffffff');
            $('#mobPrevAppBody').css('color', '#cbd5e1');
            $('#mobPrevUrgentBtns').removeClass('d-none');
        } else {
            $('#mobPrevModeLabel').text('IN-APP NOTIFICATION CENTER');
            $('#mobPrevInAppCard').css({ background: '#ffffff', color: '#0f172a', borderColor: '#e2e8f0' });
            $('#mobPrevAppTitle').css('color', '#0f172a');
            $('#mobPrevAppBody').css('color', '#475569');
            $('#mobPrevUrgentBtns').addClass('d-none');
        }
        notifPreviewModal.show();
    });

    $('#broadcastForm').on('submit', function (e) {
        e.preventDefault();
        if (isSendingNotif) {
            return;
        }
        if (pendingNotifUploads > 0) {
            PF.toast('Please wait until image upload finishes before sending.', 'warning');
            return;
        }

        const payload = buildTargetPayload();
        const linkSel = $('#notifDeepLink').val();
        const campId = payload.mode === 'campaign_segment' ? payload.campaign_id : ($('#notifCampSelect').val() ? Number($('#notifCampSelect').val()) : null);
        payload.title = $('#broadcastTitle').val().trim();
        payload.body = $('#broadcastBody').val().trim();
        payload.alert_style = $('#notifAlertStyle').val() || 'standard';
        payload.campaign_id = campId || null;
        payload.icon_url = uploadedNotifIconUrl || '';
        payload.image_url = uploadedNotifBannerUrl || '';
        payload.deep_link = linkSel === 'campaign'
            ? (campId ? `pulseflow://campaign/${campId}/form` : 'pulseflow://notifications')
            : linkSel;
        payload.dispatch_now = $('#notifDispatchNow').is(':checked');

        if (!payload.title || !payload.body) {
            PF.toast('Title and message are required.', 'warning');
            return;
        }

        isSendingNotif = true;
        syncNotifUploadSendState();

        $('#notifSendingIconWrap').html('<div class="spinner-border text-primary" role="status" style="width:2.6rem;height:2.6rem;"></div>');
        $('#notifSendingTitle').text('Preparing for Sending...');
        $('#notifSendingDetail').text('Validating recipients and preparing notification message...');
        $('#notifSendingProgressWrap').removeClass('d-none');
        $('#notifSendingDoneBtn').addClass('d-none');
        notifSendingModal.show();

        setTimeout(() => {
            if (isSendingNotif) {
                $('#notifSendingTitle').text('Sending Notification...');
                $('#notifSendingDetail').text('Saving to inbox & dispatching FCM push messages. Do not close this window.');
            }
        }, 350);

        PF.api('POST', 'notifications/send-targeted', payload).done(res => {
            $('#broadcastTitle').val('');
            $('#broadcastBody').val('');
            $('#btnRemoveNotifIcon').trigger('click');
            $('#btnRemoveNotifBanner').trigger('click');
            $('#notifSendingProgressWrap').addClass('d-none');
            $('#notifSendingIconWrap').html('<i class="fas fa-check-circle text-success" style="font-size:2.8rem;"></i>');
            $('#notifSendingTitle').text('Notification Sent Successfully!');
            $('#notifSendingDetail').text(res.message || `Sent to ${res.notified_users || 0} user(s) (${res.queued_devices || 0} FCM device(s)).`);
            $('#notifSendingDoneBtn').removeClass('d-none');
            $('#notifHistoryScope').val('sent');
            loadNotifications();
        }).fail(xhr => {
            $('#notifSendingProgressWrap').addClass('d-none');
            $('#notifSendingIconWrap').html('<i class="fas fa-exclamation-circle text-danger" style="font-size:2.8rem;"></i>');
            $('#notifSendingTitle').text('Failed to Send');
            $('#notifSendingDetail').text(xhr.responseJSON?.message || 'Unable to dispatch notification. Please retry.');
            $('#notifSendingDoneBtn').removeClass('d-none');
        }).always(() => {
            isSendingNotif = false;
            syncNotifUploadSendState();
        });
    });

    $('#markNotifsReadBtn').on('click', () => {
        PF.api('POST', 'notifications/read-all', {}).done(() => {
            loadNotifications();
            loadDashboard();
        });
    });

    function renderFcmStatus(fcm) {
        if (fcm && fcm.configured) {
            $('#fcmStatusBadge').attr('class', 'badge badge-success').text('Configured');
            $('#fcmMetaLine').text(`${fcm.project_id || ''} • ${fcm.client_email || ''}`);
        } else {
            $('#fcmStatusBadge').attr('class', 'badge badge-secondary').text('Not Configured');
            $('#fcmMetaLine').text('Paste Firebase Admin SDK service-account JSON below.');
        }
        if (fcm && typeof fcm.active_users !== 'undefined') {
            $('#fcmActiveUsersLine').text(`Active FCM Registered Users: ${fcm.active_users}`);
        }
    }

    function loadSettingsAndRbac() {
        PF.api('GET', 'settings').done(res => {
            const s = res.settings || {};
            $('#setPlatformName').val(s.platform_name || '');
            $('#setCurrency').val(s.currency_symbol || 'INR');
            $('#setLockTtl').val(s.default_lock_ttl_seconds || 300);
            $('#setMinWithdrawal').val(s.min_withdrawal_amount || 100);
            $('#setPollInterval').val(s.queue_poll_interval_seconds || 5);
            $('#setMaxActiveLeads').val(s.default_max_active_leads || 5);
            $('#setAutoAssign').prop('checked', String(s.auto_assign_enabled ?? '1') !== '0');
            renderFcmStatus(res.fcm);
        });

        PF.api('GET', 'roles').done(res => {
            cachedRoles = res.roles || [];
            renderRbacRoles();
        });
    }

    const RBAC_LABELS = {
        'campaigns.view': 'View Assigned Campaigns',
        'queue.claim': 'Claim Leads from Queue',
        'applications.process': 'Process Assigned Leads & Documents',
        'otp.initiate': 'Request & Verify Customer OTPs',
        'notes.create': 'Chat with Agents & Internal Remarks',
        'reports.own': 'View Own Processing Reports',
        'applications.direct_approve': 'Direct Lead Approval (If Campaign Allows)',
        'applications.reject_hold': 'Reject or Hold Assigned Leads',
        'campaigns.view_live': 'Browse Live & Approved Campaigns',
        'campaigns.request_access': 'Request Access to Approval Offers',
        'applications.submit': 'Submit Customer Leads & Drafts',
        'applications.view_own': 'View Own Lead History & Chat',
        'wallet.view_own': 'View Wallet Balance & Transactions',
        'withdrawals.request': 'Request Wallet Withdrawals',
        'notifications.view_own': 'Receive Live Notifications & Alerts'
    };

    function renderRbacRoles() {
        $('#rbacRolesWrap').html((cachedRoles || []).map(r => {
            const isLocked = Boolean(r.locked || r.slug === 'super_admin');
            const catalog = r.available_permissions || {};
            const activeList = r.permissions || [];
            let badgesHtml = '';
            if (isLocked) {
                badgesHtml = '<span class="badge badge-primary px-2 py-1"><i class="fas fa-lock mr-1"></i>Full System Access (Protected)</span>';
            } else {
                const readable = activeList
                    .map(k => catalog[k] || RBAC_LABELS[k] || '')
                    .filter(Boolean);
                badgesHtml = readable.length
                    ? readable.map(lbl => `<span class="badge badge-light border mr-1 mb-1 px-2 py-1">${PF.esc(lbl)}</span>`).join('')
                    : '<span class="text-muted small">No access permissions enabled yet.</span>';
            }
            const actionBtn = isLocked
                ? '<span class="badge badge-light border text-muted"><i class="fas fa-shield-alt mr-1"></i>Locked</span>'
                : `<button type="button" class="btn btn-sm btn-outline-primary btn-open-rbac" data-id="${r.id}"><i class="fas fa-sliders-h mr-1"></i>Configure Access</button>`;
            return `
                <div class="pf-inset-card p-3 mb-2">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div>
                            <strong class="d-block">${PF.esc(r.name)}</strong>
                            <small class="text-muted">${isLocked ? 'Core administrator role cannot be altered.' : (r.slug === 'backend_manager' ? 'Scoped to lead processing & manager actions only.' : 'Scoped to field agent mobile actions only.')}</small>
                        </div>
                        ${actionBtn}
                    </div>
                    <div class="d-flex flex-wrap">${badgesHtml}</div>
                </div>`;
        }).join(''));
    }

    $(document).on('click', '.btn-open-rbac', function () {
        const id = Number($(this).data('id'));
        const role = (cachedRoles || []).find(r => Number(r.id) === id);
        if (!role || role.locked || role.slug === 'super_admin') {
            PF.toast('Super Admin permissions cannot be modified.', 'warning');
            return;
        }
        const catalog = role.available_permissions || {};
        const curSet = new Set(role.permissions || []);
        $('#rbacRoleId').val(role.id);
        $('#rbacModalTitle').text(`${role.name} Access`);
        $('#rbacModalSubtitle').text(
            role.slug === 'backend_manager'
                ? 'Choose which Manager capabilities to allow (Super Admin rights excluded).'
                : 'Choose which Field Agent app capabilities to allow.'
        );
        $('#rbacModalCheckboxes').html(Object.entries(catalog).map(([key, label]) => `
            <label class="pf-inset-card p-2 px-3 d-flex align-items-center justify-content-between mb-0" style="cursor:pointer;">
                <span class="small font-weight-bold mr-2">${PF.esc(label)}</span>
                <div class="custom-control custom-switch m-0">
                    <input type="checkbox" class="custom-control-input rbac-perm-chk" id="rbacChk_${PF.esc(key).replace(/[^a-zA-Z0-9]/g, '_')}" value="${PF.esc(key)}" ${curSet.has(key) ? 'checked' : ''}>
                    <label class="custom-control-label" for="rbacChk_${PF.esc(key).replace(/[^a-zA-Z0-9]/g, '_')}"></label>
                </div>
            </label>`).join(''));
        rbacModal.show();
    });

    $('#rbacSelectAllBtn').on('click', function () {
        const $checks = $('.rbac-perm-chk');
        const allChecked = $checks.length > 0 && $checks.filter(':checked').length === $checks.length;
        $checks.prop('checked', !allChecked);
    });

    $('#rbacPermForm').on('submit', function (e) {
        e.preventDefault();
        const id = Number($('#rbacRoleId').val());
        const perms = $('.rbac-perm-chk:checked').map(function () { return $(this).val(); }).get();
        PF.api('POST', 'roles/' + id, { permissions: perms })
            .done(res => {
                const saved = res.permissions || perms;
                const target = (cachedRoles || []).find(r => Number(r.id) === id);
                if (target) target.permissions = saved;
                renderRbacRoles();
                rbacModal.hide();
                PF.toast('Role permissions updated.');
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to update role permissions.', 'error'));
    });

    $('#settingsForm').on('submit', function (e) {
        e.preventDefault();
        PF.api('POST', 'settings', {
            platform_name: $('#setPlatformName').val().trim(),
            currency_symbol: $('#setCurrency').val().trim(),
            default_lock_ttl_seconds: $('#setLockTtl').val(),
            min_withdrawal_amount: $('#setMinWithdrawal').val(),
            queue_poll_interval_seconds: $('#setPollInterval').val(),
            default_max_active_leads: $('#setMaxActiveLeads').val(),
            auto_assign_enabled: $('#setAutoAssign').is(':checked') ? '1' : '0'
        }).done(() => PF.toast('Settings & queue config updated.'));
    });

    $('#fcmForm').on('submit', function (e) {
        e.preventDefault();
        const jsonVal = $('#fcmJsonInput').val().trim();
        if (!jsonVal) {
            PF.toast('Paste valid service account JSON.', 'warning');
            return;
        }
        PF.api('POST', 'settings', { fcm_service_account_json: jsonVal })
            .done(res => {
                $('#fcmJsonInput').val('');
                renderFcmStatus(res.fcm);
                PF.toast('Firebase FCM HTTP v1 credentials saved securely.');
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Invalid Firebase JSON.', 'error'));
    });

    $('#clearFcmBtn').on('click', function () {
        PF.api('POST', 'settings', { clear_fcm_service_account: true })
            .done(res => {
                renderFcmStatus(res.fcm);
                PF.toast('Firebase credentials removed from server.');
            });
    });

    // ------------------------------------------------------------------
    // Unified 4-Type Reports Center (Field Agent, Manager, Overall, Campaign)
    // ------------------------------------------------------------------
    const REPORT_COLUMN_CATALOG = {
        agents: [
            { key: 'agent_code', label: 'Agent Code', def: true, fmt: r => `<span class="mono font-weight-bold text-primary">${PF.esc(r.agent_code)}</span>`, raw: r => r.agent_code },
            { key: 'id', label: 'Agent ID', def: true, fmt: r => `<span class="mono">#${r.id}</span>`, raw: r => r.id },
            { key: 'full_name', label: 'Agent Name', def: true, fmt: r => `<div class="d-flex align-items-center gap-2">${PF.avatar(r.full_name, 'field_agent')}<span class="font-weight-bold">${PF.esc(r.full_name)}</span></div>`, raw: r => r.full_name },
            { key: 'mobile', label: 'Mobile', def: false, fmt: r => `<span class="mono">${PF.esc(r.mobile)}</span>`, raw: r => r.mobile },
            { key: 'email', label: 'Email', def: false, fmt: r => PF.esc(r.email || '-'), raw: r => r.email || '' },
            { key: 'status', label: 'Account Status', def: true, fmt: r => PF.statusBadge(r.status), raw: r => r.status },
            { key: 'total_done', label: 'Total Done', def: true, fmt: r => `<strong>${r.total_done}</strong>`, raw: r => r.total_done },
            { key: 'in_progress_count', label: 'In Progress', def: true, fmt: r => Number(r.in_progress_count || 0) > 0 ? `<span class="badge pf-pill-teal font-weight-bold"><i class="fas fa-spinner fa-spin mr-1"></i>${r.in_progress_count}</span>` : '<span class="text-muted">0</span>', raw: r => r.in_progress_count || 0 },
            { key: 'queued_count', label: 'Queued', def: true, fmt: r => `<span class="text-info font-weight-bold">${r.queued_count || 0}</span>`, raw: r => r.queued_count || 0 },
            { key: 'approved_done', label: 'Approved Done', def: true, fmt: r => `<span class="text-success font-weight-bold">${r.approved_done}</span>`, raw: r => r.approved_done },
            { key: 'pending_done', label: 'Pending Done', def: true, fmt: r => `<span class="text-warning font-weight-bold">${r.pending_done}</span>`, raw: r => r.pending_done },
            { key: 'rejected_count', label: 'Rejected', def: true, fmt: r => `<span class="text-danger font-weight-bold">${r.rejected_count}</span>`, raw: r => r.rejected_count },
            { key: 'hold_count', label: 'On Hold', def: false, fmt: r => r.hold_count, raw: r => r.hold_count },
            { key: 'drafts_count', label: 'Drafts Saved', def: false, fmt: r => r.drafts_count, raw: r => r.drafts_count },
            { key: 'otp_pending_count', label: 'OTP Pending', def: false, fmt: r => r.otp_pending_count, raw: r => r.otp_pending_count },
            { key: 'approval_rate', label: 'Approval Rate %', def: false, fmt: r => `<span class="badge badge-light border">${r.approval_rate}%</span>`, raw: r => r.approval_rate + '%' },
            { key: 'filtered_commission', label: 'Filtered Earned', def: false, fmt: r => PF.money(r.filtered_commission), raw: r => r.filtered_commission },
            { key: 'total_earned', label: 'Total Commission', def: false, fmt: r => `<strong>${PF.money(r.total_earned)}</strong>`, raw: r => r.total_earned },
            { key: 'available_balance', label: 'Available Balance', def: false, fmt: r => `<span class="text-success font-weight-bold">${PF.money(r.available_balance)}</span>`, raw: r => r.available_balance },
            { key: 'paid_withdrawals', label: 'Withdrawn Paid', def: false, fmt: r => PF.money(r.paid_withdrawals), raw: r => r.paid_withdrawals },
            { key: 'avg_rating', label: 'Avg Rating', def: true, fmt: r => Number(r.reviews_count || 0) > 0 ? `<span class="badge badge-warning text-dark font-weight-bold"><i class="fas fa-star mr-1"></i>${Number(r.avg_rating || 0).toFixed(1)}</span>` : '<span class="text-muted">-</span>', raw: r => r.avg_rating || 0 },
            { key: 'reviews_count', label: 'Reviews', def: true, fmt: r => r.reviews_count || 0, raw: r => r.reviews_count || 0 },
            { key: 'avg_behavior', label: 'Behavior Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_behavior || 0).toFixed(1)}/5` : '-', raw: r => r.avg_behavior || 0 },
            { key: 'avg_professionalism', label: 'Professional Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_professionalism || 0).toFixed(1)}/5` : '-', raw: r => r.avg_professionalism || 0 },
            { key: 'avg_communication', label: 'Comm. Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_communication || 0).toFixed(1)}/5` : '-', raw: r => r.avg_communication || 0 },
            { key: 'avg_speed', label: 'Speed Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_speed || 0).toFixed(1)}/5` : '-', raw: r => r.avg_speed || 0 },
            { key: 'last_login_at', label: 'Last Login', def: false, fmt: r => `<small class="text-muted">${PF.esc(r.last_login_at || 'Never')}</small>`, raw: r => r.last_login_at || '' },
            { key: 'created_at', label: 'Joined Date', def: false, fmt: r => `<small class="text-muted">${PF.esc(r.created_at)}</small>`, raw: r => r.created_at }
        ],
        managers: [
            { key: 'id', label: 'Manager ID', def: false, fmt: r => `<span class="mono">#${r.id}</span>`, raw: r => r.id },
            { key: 'full_name', label: 'Manager Name', def: true, fmt: r => `<div class="d-flex align-items-center gap-2">${PF.avatar(r.full_name, 'backend_manager')}<span class="font-weight-bold">${PF.esc(r.full_name)}</span></div>`, raw: r => r.full_name },
            { key: 'mobile', label: 'Mobile', def: false, fmt: r => `<span class="mono">${PF.esc(r.mobile)}</span>`, raw: r => r.mobile },
            { key: 'email', label: 'Email', def: false, fmt: r => PF.esc(r.email || '-'), raw: r => r.email || '' },
            { key: 'availability_status', label: 'Availability', def: true, fmt: r => PF.statusBadge(r.availability_status || 'offline'), raw: r => r.availability_status },
            { key: 'in_progress_count', label: 'In Progress', def: true, fmt: r => Number(r.in_progress_count || 0) > 0 ? `<span class="badge pf-pill-teal font-weight-bold"><i class="fas fa-spinner fa-spin mr-1"></i>${r.in_progress_count}</span>` : '<span class="text-muted">0</span>', raw: r => r.in_progress_count || 0 },
            { key: 'active_assigned', label: 'Active Assigned', def: true, fmt: r => `${r.active_assigned} / ${r.max_active_leads}`, raw: r => r.active_assigned },
            { key: 'total_handled', label: 'Total Handled', def: true, fmt: r => `<strong>${r.total_handled}</strong>`, raw: r => r.total_handled },
            { key: 'completed_done', label: 'Completed Done', def: true, fmt: r => `<span class="text-primary font-weight-bold">${r.completed_done}</span>`, raw: r => r.completed_done },
            { key: 'approved_done', label: 'Approved Done', def: true, fmt: r => `<span class="text-success font-weight-bold">${r.approved_done}</span>`, raw: r => r.approved_done },
            { key: 'pending_review', label: 'Pending Review', def: true, fmt: r => `<span class="text-warning font-weight-bold">${r.pending_review}</span>`, raw: r => r.pending_review },
            { key: 'rejected_count', label: 'Rejected', def: true, fmt: r => `<span class="text-danger font-weight-bold">${r.rejected_count}</span>`, raw: r => r.rejected_count },
            { key: 'hold_count', label: 'On Hold', def: false, fmt: r => r.hold_count, raw: r => r.hold_count },
            { key: 'today_completed', label: 'Daily Done / Target', def: false, fmt: r => `${r.today_completed} / ${r.daily_target} (${r.daily_progress_pct}%)`, raw: r => `${r.today_completed}/${r.daily_target}` },
            { key: 'month_completed', label: 'Monthly Done / Target', def: false, fmt: r => `${r.month_completed} / ${r.monthly_target} (${r.monthly_progress_pct}%)`, raw: r => `${r.month_completed}/${r.monthly_target}` },
            { key: 'completion_rate', label: 'Completion Rate %', def: false, fmt: r => `${r.completion_rate}%`, raw: r => r.completion_rate + '%' },
            { key: 'otp_requests_handled', label: 'OTP Requests Handled', def: false, fmt: r => r.otp_requests_handled, raw: r => r.otp_requests_handled },
            { key: 'avg_rating', label: 'Avg Rating', def: true, fmt: r => Number(r.reviews_count || 0) > 0 ? `<span class="badge badge-warning text-dark font-weight-bold"><i class="fas fa-star mr-1"></i>${Number(r.avg_rating || 0).toFixed(1)}</span>` : '<span class="text-muted">-</span>', raw: r => r.avg_rating || 0 },
            { key: 'reviews_count', label: 'Reviews', def: true, fmt: r => r.reviews_count || 0, raw: r => r.reviews_count || 0 },
            { key: 'avg_behavior', label: 'Behavior Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_behavior || 0).toFixed(1)}/5` : '-', raw: r => r.avg_behavior || 0 },
            { key: 'avg_professionalism', label: 'Professional Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_professionalism || 0).toFixed(1)}/5` : '-', raw: r => r.avg_professionalism || 0 },
            { key: 'avg_communication', label: 'Comm. Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_communication || 0).toFixed(1)}/5` : '-', raw: r => r.avg_communication || 0 },
            { key: 'avg_speed', label: 'Speed Avg', def: false, fmt: r => Number(r.reviews_count || 0) > 0 ? `${Number(r.avg_speed || 0).toFixed(1)}/5` : '-', raw: r => r.avg_speed || 0 },
            { key: 'today_checked_in_at', label: 'Today Check-In', def: true, fmt: r => `<small class="mono text-success">${PF.esc(r.today_checked_in_at || 'Not In')}</small>`, raw: r => r.today_checked_in_at || '' },
            { key: 'today_checked_out_at', label: 'Today Check-Out', def: true, fmt: r => `<small class="mono text-muted">${PF.esc(r.today_checked_out_at || '-')}</small>`, raw: r => r.today_checked_out_at || '' },
            { key: 'last_heartbeat_at', label: 'Last Heartbeat', def: false, fmt: r => `<small class="text-muted">${PF.esc(r.last_heartbeat_at || '-')}</small>`, raw: r => r.last_heartbeat_at || '' }
        ],
        overall: [
            { key: 'period_label', label: 'Date / Time Period', def: true, fmt: r => `<span class="mono font-weight-bold">${PF.esc(r.period_label || '-')}</span>`, raw: r => r.period_label },
            { key: 'total_done', label: 'Total Done', def: true, fmt: r => `<strong>${r.total_done}</strong>`, raw: r => r.total_done },
            { key: 'in_progress_count', label: 'In Progress', def: true, fmt: r => Number(r.in_progress_count || 0) > 0 ? `<span class="badge pf-pill-teal font-weight-bold"><i class="fas fa-spinner fa-spin mr-1"></i>${r.in_progress_count}</span>` : '<span class="text-muted">0</span>', raw: r => r.in_progress_count || 0 },
            { key: 'queued_count', label: 'Queued', def: true, fmt: r => r.queued_count, raw: r => r.queued_count },
            { key: 'approved_done', label: 'Approved Done', def: true, fmt: r => `<span class="text-success font-weight-bold">${r.approved_done}</span>`, raw: r => r.approved_done },
            { key: 'pending_done', label: 'Pending Done', def: true, fmt: r => `<span class="text-warning font-weight-bold">${r.pending_done}</span>`, raw: r => r.pending_done },
            { key: 'rejected_count', label: 'Rejected', def: true, fmt: r => `<span class="text-danger font-weight-bold">${r.rejected_count}</span>`, raw: r => r.rejected_count },
            { key: 'commission_credited', label: 'Commission Earned', def: true, fmt: r => `<strong>${PF.money(r.commission_credited)}</strong>`, raw: r => r.commission_credited },
            { key: 'approval_rate', label: 'Approval Rate %', def: false, fmt: r => `${r.approval_rate}%`, raw: r => r.approval_rate + '%' },
            { key: 'hold_count', label: 'On Hold', def: false, fmt: r => r.hold_count, raw: r => r.hold_count },
            { key: 'drafts_count', label: 'Drafts Saved', def: false, fmt: r => r.drafts_count, raw: r => r.drafts_count },
            { key: 'active_agents', label: 'Active Agents', def: false, fmt: r => r.active_agents, raw: r => r.active_agents },
            { key: 'active_managers', label: 'Active Managers', def: false, fmt: r => r.active_managers, raw: r => r.active_managers }
        ],
        campaigns: [
            { key: 'id', label: 'Campaign ID', def: true, fmt: r => `<span class="mono">#${r.id}</span>`, raw: r => r.id },
            { key: 'title', label: 'Campaign Name', def: true, fmt: r => `<span class="font-weight-bold">${PF.esc(r.title)}</span>`, raw: r => r.title },
            { key: 'category', label: 'Category', def: true, fmt: r => PF.esc(r.category), raw: r => r.category },
            { key: 'status', label: 'Status', def: true, fmt: r => PF.statusBadge(r.status), raw: r => r.status },
            { key: 'total_done', label: 'Total Done', def: true, fmt: r => `<strong>${r.total_done}</strong>`, raw: r => r.total_done },
            { key: 'in_progress_count', label: 'In Progress', def: true, fmt: r => Number(r.in_progress_count || 0) > 0 ? `<span class="badge pf-pill-teal font-weight-bold"><i class="fas fa-spinner fa-spin mr-1"></i>${r.in_progress_count}</span>` : '<span class="text-muted">0</span>', raw: r => r.in_progress_count || 0 },
            { key: 'queued_count', label: 'Queued', def: true, fmt: r => r.queued_count, raw: r => r.queued_count },
            { key: 'approved_done', label: 'Approved Done', def: true, fmt: r => `<span class="text-success font-weight-bold">${r.approved_done}</span>`, raw: r => r.approved_done },
            { key: 'pending_done', label: 'Pending Done', def: true, fmt: r => `<span class="text-warning font-weight-bold">${r.pending_done}</span>`, raw: r => r.pending_done },
            { key: 'rejected_count', label: 'Rejected', def: true, fmt: r => `<span class="text-danger font-weight-bold">${r.rejected_count}</span>`, raw: r => r.rejected_count },
            { key: 'visibility', label: 'Visibility', def: false, fmt: r => PF.statusBadge(r.visibility), raw: r => r.visibility },
            { key: 'commission_amount', label: 'Commission / Lead', def: false, fmt: r => PF.money(r.commission_amount), raw: r => r.commission_amount },
            { key: 'total_payout', label: 'Total Payout', def: false, fmt: r => `<strong>${PF.money(r.total_payout)}</strong>`, raw: r => r.total_payout },
            { key: 'approval_rate', label: 'Approval Rate %', def: false, fmt: r => `${r.approval_rate}%`, raw: r => r.approval_rate + '%' },
            { key: 'hold_count', label: 'On Hold', def: false, fmt: r => r.hold_count, raw: r => r.hold_count },
            { key: 'drafts_count', label: 'Drafts', def: false, fmt: r => r.drafts_count, raw: r => r.drafts_count },
            { key: 'approved_agents', label: 'Approved Agents', def: false, fmt: r => r.approved_agents, raw: r => r.approved_agents },
            { key: 'pending_access', label: 'Pending Access Req', def: false, fmt: r => r.pending_access, raw: r => r.pending_access },
            { key: 'avg_rating', label: 'Avg Rating', def: true, fmt: r => Number(r.reviews_count || 0) > 0 ? `<span class="badge badge-warning text-dark font-weight-bold"><i class="fas fa-star mr-1"></i>${Number(r.avg_rating || 0).toFixed(1)}</span>` : '<span class="text-muted">-</span>', raw: r => r.avg_rating || 0 },
            { key: 'reviews_count', label: 'Reviews', def: true, fmt: r => r.reviews_count || 0, raw: r => r.reviews_count || 0 }
        ]
    };

    const selectedReportColumns = {
        agents: new Set(REPORT_COLUMN_CATALOG.agents.filter(c => c.def).map(c => c.key)),
        managers: new Set(REPORT_COLUMN_CATALOG.managers.filter(c => c.def).map(c => c.key)),
        overall: new Set(REPORT_COLUMN_CATALOG.overall.filter(c => c.def).map(c => c.key)),
        campaigns: new Set(REPORT_COLUMN_CATALOG.campaigns.filter(c => c.def).map(c => c.key))
    };

    function syncReportStatusDropdown() {
        const $sel = $('#repQuickStatusFilter');
        const cur = repFilters.status || '';
        let opts = '<option value="">All Statuses</option>';
        if (currentReportType === 'agents') {
            opts += '<option value="active">Active Accounts</option><option value="inactive">Inactive Accounts</option><option value="suspended">Suspended Accounts</option>';
        } else if (currentReportType === 'managers') {
            opts += '<option value="online">Online Managers</option><option value="busy">Busy Managers</option><option value="take_break">Take Break</option><option value="offline">Offline Managers</option><option value="active">Active Accounts</option>';
        } else if (currentReportType === 'campaigns') {
            opts += '<option value="published">Published</option><option value="paused">Paused</option><option value="draft">Draft</option><option value="closed">Closed</option>';
        }
        $sel.html(opts).prop('disabled', currentReportType === 'overall');
        if ($sel.find(`option[value="${cur}"]`).length) $sel.val(cur);
        else { $sel.val(''); repFilters.status = ''; }
    }

    function updateReportFilterBadge() {
        const parts = [];
        if (repFilters.date_from || repFilters.date_to) {
            parts.push(`${repFilters.date_from || '...'} to ${repFilters.date_to || '...'}`);
        } else {
            parts.push('All Time');
        }
        if (repFilters.time_from || repFilters.time_to) {
            parts.push(`Time ${repFilters.time_from || '00:00'}-${repFilters.time_to || '23:59'}`);
        }
        if (repFilters.campaign_id) {
            const c = (cachedCampaigns || []).find(x => String(x.id) === String(repFilters.campaign_id));
            parts.push(c ? c.title : `Campaign #${repFilters.campaign_id}`);
        } else {
            parts.push('All Campaigns');
        }
        if (currentReportType === 'overall') {
            parts.push(repFilters.group_by.toUpperCase());
        }
        $('#repActiveFiltersBadge').text(`Filters: ${parts.join(' • ')}`);
    }

    const SUB_REPORT_CATALOG = {
        agents: [
            { key: 'in_progress_leads', label: 'Live In-Progress Leads', icon: 'fas fa-spinner' },
            { key: 'agent_campaigns', label: 'Campaign-wise Breakdown', icon: 'fas fa-bullhorn' },
            { key: 'agent_timeline', label: 'Date / Time-wise Activity', icon: 'fas fa-calendar-alt' },
            { key: 'agent_leads', label: 'Lead Submissions Log', icon: 'fas fa-list-alt' },
            { key: 'agent_wallet', label: 'Wallet & Payout Summary', icon: 'fas fa-wallet' },
            { key: 'reviews_log', label: 'Ratings & Survey Feedback', icon: 'fas fa-star' }
        ],
        managers: [
            { key: 'in_progress_leads', label: 'Live In-Progress Leads', icon: 'fas fa-spinner' },
            { key: 'manager_campaigns', label: 'Campaign-wise Workload', icon: 'fas fa-bullhorn' },
            { key: 'manager_targets', label: 'Daily & Monthly Targets', icon: 'fas fa-bullseye' },
            { key: 'manager_otp', label: 'OTP Verification Activity', icon: 'fas fa-key' },
            { key: 'manager_leads', label: 'Processed Leads Log', icon: 'fas fa-tasks' },
            { key: 'reviews_log', label: 'Ratings & Survey Feedback', icon: 'fas fa-star' }
        ],
        overall: [
            { key: 'in_progress_leads', label: 'Live In-Progress Leads', icon: 'fas fa-spinner' },
            { key: 'overall_status', label: 'Status Funnel Breakdown', icon: 'fas fa-filter' },
            { key: 'overall_hourly', label: 'Hourly Time-Slot Traffic', icon: 'fas fa-clock' },
            { key: 'overall_campaigns', label: 'Campaign Performance Summary', icon: 'fas fa-chart-line' },
            { key: 'overall_audit', label: 'Platform Audit & Activity Logs', icon: 'fas fa-history' },
            { key: 'reviews_log', label: 'Ratings & Survey Feedback', icon: 'fas fa-star' }
        ],
        campaigns: [
            { key: 'in_progress_leads', label: 'Live In-Progress Leads', icon: 'fas fa-spinner' },
            { key: 'campaign_agents', label: 'Agent-wise Breakdown', icon: 'fas fa-users' },
            { key: 'campaign_timeline', label: 'Date & Time-wise Trend', icon: 'fas fa-calendar-alt' },
            { key: 'campaign_access', label: 'Access & Offer Requests', icon: 'fas fa-user-check' },
            { key: 'campaign_leads', label: 'Campaign Leads Log', icon: 'fas fa-list-alt' },
            { key: 'reviews_log', label: 'Ratings & Survey Feedback', icon: 'fas fa-star' }
        ]
    };

    function populateReportCampaignFilter() {
        const cur = repFilters.campaign_id || '';
        $('#repFilterCampaignId').html(
            '<option value="">All Campaigns</option>' +
            (cachedCampaigns || []).map(c => `<option value="${c.id}">${PF.esc(c.title)}</option>`).join('')
        ).val(cur);
    }

    function renderSubReportTabs() {
        const opts = SUB_REPORT_CATALOG[currentReportType] || [];
        if (!opts.some(o => o.key === currentSubReportKey)) {
            currentSubReportKey = opts[0] ? opts[0].key : '';
        }
        $('#repSubReportTabs').html(opts.map(o => `
            <li class="nav-item">
                <a class="nav-link ${o.key === currentSubReportKey ? 'active' : ''}" href="#" data-sub-report="${PF.esc(o.key)}">
                    <i class="${o.icon} mr-1"></i>${PF.esc(o.label)}
                </a>
            </li>`).join(''));
        const activeObj = opts.find(o => o.key === currentSubReportKey);
        $('#repSubCardTitle').text(activeObj ? activeObj.label : 'Detailed Sub-Reports');
    }

    function loadReports() {
        $('#repMainCardTitle').text(REPORT_TITLES[currentReportType] || 'Main Report');
        syncReportStatusDropdown();
        updateReportFilterBadge();
        renderSubReportTabs();

        if (!cachedCampaigns.length) {
            PF.api('GET', 'campaigns').done(res => {
                cachedCampaigns = res.campaigns || [];
                populateReportCampaignFilter();
            });
        } else {
            populateReportCampaignFilter();
        }

        const params = {
            type: currentReportType,
            search: repFilters.search,
            status: repFilters.status,
            campaign_id: repFilters.campaign_id,
            date_from: repFilters.date_from,
            date_to: repFilters.date_to,
            time_from: repFilters.time_from,
            time_to: repFilters.time_to,
            group_by: repFilters.group_by
        };

        PF.api('GET', 'reports', params).done(res => {
            lastReportRes = res.report || { type: currentReportType, summary: {}, rows: [] };
            renderReportsView();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to load report.', 'error'));

        loadSubReport();
    }

    function loadSubReport() {
        if (!currentSubReportKey) {
            renderSubReportTabs();
        }
        const params = {
            type: currentReportType,
            sub_type: currentSubReportKey,
            campaign_id: repFilters.campaign_id,
            date_from: repFilters.date_from,
            date_to: repFilters.date_to,
            time_from: repFilters.time_from,
            time_to: repFilters.time_to,
            group_by: repFilters.group_by,
            sub_search: repFilters.sub_search
        };
        PF.api('GET', 'reports/sub', params).done(res => {
            lastSubReportRes = res.sub_report || { sub_type: currentSubReportKey, columns: [], rows: [] };
            renderSubReportView();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Failed to load sub-report.', 'error'));
    }

    function formatSubCell(col, row) {
        const val = row[col.key];
        if (col.key === 'status' || col.key === 'access_status' || col.key === 'availability_status' || col.key === 'progress_state') {
            return PF.statusBadge(val || '-');
        }
        if (col.key === 'in_progress_count') {
            return Number(val || 0) > 0
                ? `<span class="badge pf-pill-teal font-weight-bold"><i class="fas fa-spinner fa-spin mr-1"></i>${PF.esc(val)}</span>`
                : '<span class="text-muted">0</span>';
        }
        if (col.key === 'chat_count') {
            return Number(val || 0) > 0
                ? `<span class="badge pf-pill-indigo"><i class="fas fa-comments mr-1"></i>${PF.esc(val)}</span>`
                : '<span class="text-muted">0</span>';
        }
        if (col.type === 'money') {
            return `<span class="font-weight-bold">${PF.money(val)}</span>`;
        }
        if (col.type === 'percent') {
            return `<span class="badge badge-light border">${PF.esc(val ?? 0)}%</span>`;
        }
        if (col.key === 'agent_id' || col.key === 'manager_id') {
            return `<span class="mono">#${PF.esc(val)}</span>`;
        }
        if (col.key === 'agent_code' || col.key === 'app_uid' || col.key === 'request_uid') {
            return `<span class="mono font-weight-bold text-primary">${PF.esc(val || '-')}</span>`;
        }
        if (col.key === 'details_json' || col.key === 'admin_message') {
            return `<span class="text-muted d-inline-block" style="max-width:280px;white-space:normal;">${PF.esc(val || '-')}</span>`;
        }
        if (['overall_rating', 'q_behavior', 'q_professionalism', 'q_communication', 'q_speed'].includes(col.key)) {
            const n = Number(val || 0);
            return n > 0
                ? `<span class="badge badge-warning text-dark font-weight-bold"><i class="fas fa-star mr-1"></i>${n}/5</span>`
                : '<span class="text-muted">-</span>';
        }
        return PF.esc(val == null || val === '' ? '-' : val);
    }

    function renderSubReportView() {
        const sub = lastSubReportRes || { sub_type: currentSubReportKey, columns: [], rows: [] };
        const cols = sub.columns || [];
        const rows = sub.rows || [];
        if (!selectedSubReportColumns[sub.sub_type]) {
            selectedSubReportColumns[sub.sub_type] = new Set(cols.map(c => c.key));
        }
        const activeCols = cols.filter(c => selectedSubReportColumns[sub.sub_type].has(c.key));
        $('#repSubRowCount').text(`${rows.length} record${rows.length === 1 ? '' : 's'}`);
        $('#repSubTableHead').html(`<tr>${activeCols.map(c => `<th>${PF.esc(c.label)}</th>`).join('')}</tr>`);
        $('#repSubTableBody').html(rows.map(r => `
            <tr>${activeCols.map(c => `<td>${formatSubCell(c, r)}</td>`).join('')}</tr>`
        ).join('') || `<tr><td colspan="${Math.max(1, activeCols.length)}" class="text-center text-muted py-4">No matching sub-report records found.</td></tr>`);
    }

    function renderReportsView() {
        const rep = lastReportRes || { summary: {}, rows: [] };
        const s = rep.summary || {};
        const rows = rep.rows || [];
        const hasActionCol = currentReportType === 'agents' || currentReportType === 'managers';

        $('#repMainRowCount').text(`${rows.length} record${rows.length === 1 ? '' : 's'}`);

        const entityLabel = {
            agents: 'Agents Listed',
            managers: 'Managers Listed',
            overall: 'Time Periods',
            campaigns: 'Campaigns Listed'
        }[currentReportType] || 'Records';

        const cards = [
            [entityLabel, s.entities ?? rows.length, 'text-dark'],
            ['Total Done', s.total_done ?? 0, 'text-primary'],
            ['In Progress', s.in_progress_count ?? 0, 'text-info'],
            ['Queued', s.queued_count ?? 0, 'text-secondary'],
            ['Approved Done', s.approved_done ?? 0, 'text-success'],
            ['Rejected', s.rejected_count ?? 0, 'text-danger']
        ];
        $('#repSummaryRow').html(cards.map(([lbl, val, cls]) => `
            <div class="col-6 col-md-4 col-lg mb-2">
                <div class="pf-kpi-card text-center py-2">
                    <div class="pf-kpi-label">${PF.esc(lbl)}</div>
                    <div class="pf-kpi-val ${cls}" style="font-size:1.25rem;">${val}</div>
                </div>
            </div>`).join(''));

        const activeCols = REPORT_COLUMN_CATALOG[currentReportType].filter(c => selectedReportColumns[currentReportType].has(c.key));
        $('#repTableHead').html(
            `<tr>${activeCols.map(c => `<th>${PF.esc(c.label)}</th>`).join('')}${hasActionCol ? '<th class="text-right">In-Detail</th>' : ''}</tr>`
        );

        $('#repTableBody').html(rows.map(r => {
            const cells = activeCols.map(c => `<td>${c.fmt(r)}</td>`).join('');
            let actCell = '';
            if (currentReportType === 'agents') {
                actCell = `<td class="text-right"><div class="pf-actions"><button type="button" class="btn btn-xs btn-outline-primary btn-rep-agent-detail" data-id="${r.id}"><i class="fas fa-chart-bar"></i><span>In-Detail</span></button></div></td>`;
            } else if (currentReportType === 'managers') {
                actCell = `<td class="text-right"><div class="pf-actions"><button type="button" class="btn btn-xs btn-outline-info btn-view-mgr" data-id="${r.id}"><i class="fas fa-chart-bar"></i><span>Details</span></button></div></td>`;
            }
            return `<tr>${cells}${actCell}</tr>`;
        }).join('') || `<tr><td colspan="${activeCols.length + (hasActionCol ? 1 : 0)}" class="text-center text-muted py-4">No matching report data found for these filters.</td></tr>`);
    }

    $(document).on('click', '#repSubReportTabs a[data-sub-report]', function (e) {
        e.preventDefault();
        currentSubReportKey = String($(this).data('sub-report') || '');
        renderSubReportTabs();
        loadSubReport();
    });

    let repSearchTimer = null;
    $('#repSearchInput').on('input', function () {
        repFilters.search = $(this).val().trim();
        clearTimeout(repSearchTimer);
        repSearchTimer = setTimeout(loadReports, 280);
    });

    let repSubSearchTimer = null;
    $('#repSubSearchInput').on('input', function () {
        repFilters.sub_search = $(this).val().trim();
        clearTimeout(repSubSearchTimer);
        repSubSearchTimer = setTimeout(loadSubReport, 280);
    });

    $('#repQuickStatusFilter').on('change', function () {
        repFilters.status = $(this).val() || '';
        loadReports();
    });
    $('#btnRefreshReport').on('click', function () {
        loadReports();
        PF.toast('Report data refreshed.', 'info', 'Updated');
    });

    $('#btnOpenReportFilters').on('click', function () {
        populateReportCampaignFilter();
        $('#repFilterPreset').val(repFilters.preset || 'all');
        $('#repFilterDateFrom').val(repFilters.date_from || '');
        $('#repFilterDateTo').val(repFilters.date_to || '');
        $('#repFilterTimeFrom').val(repFilters.time_from || '');
        $('#repFilterTimeTo').val(repFilters.time_to || '');
        $('#repFilterGroupBy').val(repFilters.group_by || 'daily');
        reportFiltersModal.show();
    });

    $('#repFilterPreset').on('change', function () {
        const p = $(this).val();
        const fmt = d => d.toISOString().slice(0, 10);
        const now = new Date();
        if (p === 'all') {
            $('#repFilterDateFrom, #repFilterDateTo').val('');
        } else if (p === 'today') {
            $('#repFilterDateFrom, #repFilterDateTo').val(fmt(now));
        } else if (p === 'yesterday') {
            const y = new Date(now);
            y.setDate(y.getDate() - 1);
            $('#repFilterDateFrom, #repFilterDateTo').val(fmt(y));
        } else if (p === 'last7') {
            const s = new Date(now);
            s.setDate(s.getDate() - 6);
            $('#repFilterDateFrom').val(fmt(s));
            $('#repFilterDateTo').val(fmt(now));
        } else if (p === 'last30') {
            const s = new Date(now);
            s.setDate(s.getDate() - 29);
            $('#repFilterDateFrom').val(fmt(s));
            $('#repFilterDateTo').val(fmt(now));
        } else if (p === 'this_month') {
            const s = new Date(now.getFullYear(), now.getMonth(), 1);
            $('#repFilterDateFrom').val(fmt(s));
            $('#repFilterDateTo').val(fmt(now));
        }
    });

    $('#reportFiltersForm').on('submit', function (e) {
        e.preventDefault();
        repFilters.preset = $('#repFilterPreset').val() || 'custom';
        repFilters.date_from = $('#repFilterDateFrom').val() || '';
        repFilters.date_to = $('#repFilterDateTo').val() || '';
        repFilters.time_from = $('#repFilterTimeFrom').val() || '';
        repFilters.time_to = $('#repFilterTimeTo').val() || '';
        repFilters.group_by = $('#repFilterGroupBy').val() || 'daily';
        repFilters.campaign_id = $('#repFilterCampaignId').val() || '';
        reportFiltersModal.hide();
        loadReports();
        PF.toast('Analytics filters applied.', 'success', 'Filters Updated');
    });

    $('#btnResetReportFilters').on('click', function () {
        repFilters = {
            preset: 'all', date_from: '', date_to: '', time_from: '', time_to: '',
            group_by: 'daily', campaign_id: '', status: '', search: '', sub_search: ''
        };
        $('#repSearchInput').val('');
        $('#repSubSearchInput').val('');
        $('#repQuickStatusFilter').val('');
        reportFiltersModal.hide();
        loadReports();
        PF.toast('All report filters reset.', 'info', 'Filters Cleared');
    });

    function renderColumnsModalCheckboxes() {
        let cols = [];
        let curSet;
        if (colPickerTarget === 'sub' && lastSubReportRes) {
            cols = lastSubReportRes.columns || [];
            if (!selectedSubReportColumns[lastSubReportRes.sub_type]) {
                selectedSubReportColumns[lastSubReportRes.sub_type] = new Set(cols.map(c => c.key));
            }
            curSet = selectedSubReportColumns[lastSubReportRes.sub_type];
            $('#repColsModalSub').text(`Select visible columns/parameters for Sub-Report: ${lastSubReportRes.title || currentSubReportKey}.`);
        } else {
            cols = REPORT_COLUMN_CATALOG[currentReportType] || [];
            curSet = selectedReportColumns[currentReportType];
            $('#repColsModalSub').text(`Select visible columns/parameters for ${REPORT_TITLES[currentReportType] || currentReportType} (Main Report).`);
        }
        $('#repColumnsCheckboxes').html(cols.map(c => `
            <label class="pf-inset-card p-2 px-3 d-flex align-items-center justify-content-between mb-0" style="cursor:pointer;">
                <span class="small font-weight-bold">${PF.esc(c.label)}</span>
                <input type="checkbox" class="rep-col-chk" value="${PF.esc(c.key)}" ${curSet.has(c.key) ? 'checked' : ''}>
            </label>`).join(''));
    }

    $('#btnOpenReportColumns').on('click', function () {
        colPickerTarget = 'main';
        renderColumnsModalCheckboxes();
        reportColumnsModal.show();
    });

    $('#btnOpenSubReportColumns').on('click', function () {
        colPickerTarget = 'sub';
        renderColumnsModalCheckboxes();
        reportColumnsModal.show();
    });

    $('#btnSelectAllReportCols').on('click', () => $('.rep-col-chk').prop('checked', true));
    $('#btnDefaultReportCols').on('click', function () {
        if (colPickerTarget === 'sub' && lastSubReportRes) {
            const cols = lastSubReportRes.columns || [];
            selectedSubReportColumns[lastSubReportRes.sub_type] = new Set(cols.map(c => c.key));
        } else {
            const cols = REPORT_COLUMN_CATALOG[currentReportType] || [];
            selectedReportColumns[currentReportType] = new Set(cols.filter(c => c.def).map(c => c.key));
        }
        renderColumnsModalCheckboxes();
    });

    $('#reportColumnsForm').on('submit', function (e) {
        e.preventDefault();
        const picked = $('.rep-col-chk:checked').map(function () { return $(this).val(); }).get();
        if (!picked.length) {
            PF.toast('Select at least one parameter to display.', 'warning');
            return;
        }
        if (colPickerTarget === 'sub' && lastSubReportRes) {
            selectedSubReportColumns[lastSubReportRes.sub_type] = new Set(picked);
            reportColumnsModal.hide();
            renderSubReportView();
        } else {
            selectedReportColumns[currentReportType] = new Set(picked);
            reportColumnsModal.hide();
            renderReportsView();
        }
        PF.toast('Report parameters updated.', 'success', 'Columns Saved');
    });

    async function downloadBackendReport(format, scope) {
        const basePath = $('meta[name="pf-base"]').attr('content') || '';
        const csrf = $('meta[name="csrf-token"]').attr('content') || '';
        let cols = [];
        if (scope === 'sub' && lastSubReportRes && selectedSubReportColumns[lastSubReportRes.sub_type]) {
            cols = Array.from(selectedSubReportColumns[lastSubReportRes.sub_type]);
        } else if (scope !== 'sub' && selectedReportColumns[currentReportType]) {
            cols = Array.from(selectedReportColumns[currentReportType]);
        }

        PF.toast(`Preparing ${format.toUpperCase()} download...`, 'info', 'Exporting');
        try {
            const resp = await fetch(`${basePath}/api/v1/reports/export`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json; charset=utf-8',
                    'X-CSRF-Token': csrf
                },
                body: JSON.stringify({
                    format,
                    scope,
                    type: currentReportType,
                    sub_type: currentSubReportKey,
                    columns: cols,
                    filters: repFilters
                })
            });
            if (!resp.ok) {
                let errMsg = 'Download failed.';
                try {
                    const errJson = await resp.json();
                    errMsg = errJson.message || errMsg;
                } catch (_) { }
                PF.toast(errMsg, 'error');
                return;
            }
            const blob = await resp.blob();
            const disp = resp.headers.get('Content-Disposition') || '';
            const m = disp.match(/filename="?([^"]+)"?/i);
            const filename = m ? m[1] : `pulseflow-${currentReportType}-${scope}.${format}`;
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            setTimeout(() => URL.revokeObjectURL(url), 1500);
            PF.toast(`Downloaded ${filename}`, 'success', 'Export Complete');
        } catch (err) {
            PF.toast('Network error while generating file.', 'error');
        }
    }

    $('#btnExportReportCsv').on('click', function (e) {
        e.preventDefault();
        downloadBackendReport('csv', 'main');
    });
    $('#btnExportReportXlsx').on('click', function (e) {
        e.preventDefault();
        downloadBackendReport('xlsx', 'main');
    });
    $('#btnExportWorkbookXlsx').on('click', function (e) {
        e.preventDefault();
        downloadBackendReport('xlsx', 'workbook');
    });
    $('#btnExportSubCsv').on('click', function (e) {
        e.preventDefault();
        downloadBackendReport('csv', 'sub');
    });
    $('#btnExportSubXlsx').on('click', function (e) {
        e.preventDefault();
        downloadBackendReport('xlsx', 'sub');
    });

    $(document).on('click', '.btn-rep-agent-detail', function () {
        const agentId = Number($(this).data('id'));
        PF.api('GET', `reports/agent/${agentId}`, {
            campaign_id: repFilters.campaign_id,
            date_from: repFilters.date_from,
            date_to: repFilters.date_to,
            time_from: repFilters.time_from,
            time_to: repFilters.time_to,
            group_by: repFilters.group_by
        }).done(res => {
            const rep = res.report || {};
            const p = rep.profile || {};
            const f = rep.filtered || {};
            const w = rep.wallet || {};
            const leads = f.applications || [];
            const byCamp = f.by_campaign || [];
            const byPeriod = f.by_period || [];

            $('#repAgDetTitle').text(`${p.full_name || 'Agent'} (${p.agent_code || 'AG' + String(p.id || 0).padStart(4, '0')}) — In-Detail Report`);
            $('#repAgDetMeta').text(`ID #${p.id || '-'} • ${p.mobile || '-'} • Status: ${p.status || 'active'} • Balance: ${PF.money(w.available_balance || 0)}`);
            $('#repAgDetOpenProfileBtn').data('id', p.id);

            const campRows = byCamp.map(c => `
                <tr>
                    <td class="font-weight-bold">${PF.esc(c.campaign_title)}</td>
                    <td>${c.total_done}</td>
                    <td class="text-success font-weight-bold">${c.approved_done}</td>
                    <td class="text-warning">${c.pending_done}</td>
                    <td class="text-danger">${c.rejected_count}</td>
                    <td>${PF.money(c.earned_commission)}</td>
                </tr>`).join('') || '<tr><td colspan="6" class="text-center text-muted py-2">No campaign activity in selected range.</td></tr>';

            const periodRows = byPeriod.map(pr => `
                <tr>
                    <td class="mono font-weight-bold">${PF.esc(pr.period_label)}</td>
                    <td>${pr.total_done}</td>
                    <td class="text-success font-weight-bold">${pr.approved_done}</td>
                    <td class="text-warning">${pr.pending_done}</td>
                    <td class="text-danger">${pr.rejected_count}</td>
                </tr>`).join('') || '<tr><td colspan="5" class="text-center text-muted py-2">No period activity in selected range.</td></tr>';

            const leadRows = leads.map(l => `
                <tr>
                    <td class="mono font-weight-bold">${PF.esc(l.app_uid)}</td>
                    <td>${PF.esc(l.campaign_title)}</td>
                    <td>${PF.esc(l.customer_name)} (${PF.esc(l.customer_mobile)})</td>
                    <td>${PF.esc(l.manager_name || 'Unassigned')}</td>
                    <td>${PF.statusBadge(l.progress_state || l.status)} <small class="text-muted ml-1">(${PF.esc(l.status)})</small></td>
                    <td class="text-muted">${PF.esc(l.created_at)}</td>
                </tr>`).join('') || '<tr><td colspan="6" class="text-center text-muted py-2">No leads found for active filters.</td></tr>';

            $('#repAgDetBody').html(`
                <div class="row mb-3">
                    <div class="col-md-6 mb-2 mb-md-0">
                        <div class="card h-100 mb-0">
                            <div class="card-header py-2"><h6 class="card-title mb-0">Campaign-wise Breakdown</h6></div>
                            <div class="card-body p-0"><div class="table-responsive" style="max-height:220px;"><table class="table table-sm small mb-0"><thead><tr><th>Campaign</th><th>Done</th><th>Appr</th><th>Pend</th><th>Rej</th><th>Earned</th></tr></thead><tbody>${campRows}</tbody></table></div></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card h-100 mb-0">
                            <div class="card-header py-2"><h6 class="card-title mb-0">${repFilters.group_by === 'hourly' ? 'Time-wise (Hourly)' : 'Date-wise'} Breakdown</h6></div>
                            <div class="card-body p-0"><div class="table-responsive" style="max-height:220px;"><table class="table table-sm small mb-0"><thead><tr><th>Period</th><th>Done</th><th>Appr</th><th>Pend</th><th>Rej</th></tr></thead><tbody>${periodRows}</tbody></table></div></div>
                        </div>
                    </div>
                </div>
                <div class="card mb-0">
                    <div class="card-header py-2"><h6 class="card-title mb-0">Filtered Lead Submissions (${leads.length})</h6></div>
                    <div class="card-body p-0"><div class="table-responsive" style="max-height:260px;"><table class="table table-sm small mb-0"><thead><tr><th>App ID</th><th>Campaign</th><th>Customer</th><th>Manager</th><th>Status</th><th>Submitted At</th></tr></thead><tbody>${leadRows}</tbody></table></div></div>
                </div>
            `);
            reportAgentDetailModal.show();
        }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Unable to load agent report.', 'error'));
    });

    $('#repAgDetOpenProfileBtn').on('click', function () {
        const aid = Number($(this).data('id'));
        reportAgentDetailModal.hide();
        if (aid > 0) {
            activeAgentDetailId = aid;
            $('#admAgentWsNavItem').removeClass('d-none');
            switchTab('agent-detail');
        }
    });

    // =========================================================================
    // ASSIGN CAMPAIGNS WORKSPACE (UNIFIED SINGLE VIEW FOR AGENTS & MANAGERS)
    // =========================================================================
    let caRole = 'agent'; // 'agent' | 'manager'
    let caMode = 'by_campaign'; // 'by_campaign' | 'by_user'
    let caLoadedCampMgrRows = {};

    const caDualCfg = {
        selectSel: '#caMultiSelect',
        selectedBoxSel: '#caSelectedBox',
        unselectedBoxSel: '#caUnselectedBox',
        selectedCountSel: '#caSelectedCount',
        unselectedCountSel: '#caUnselectedCount',
        placeholder: 'Search & select...',
        emptySelectedText: 'None selected.',
        emptyUnselectedText: 'All selected.',
        getItems: () => {
            if (caMode === 'by_campaign') {
                return caRole === 'agent'
                    ? cachedAgents.map(a => ({
                        id: a.id,
                        title: a.full_name,
                        subtitle: `${a.agent_code ? a.agent_code + ' • ' : ''}${a.mobile}`
                    }))
                    : cachedManagers.map(m => ({
                        id: m.id,
                        title: m.full_name,
                        subtitle: m.mobile || m.email || ''
                    }));
            }
            return cachedCampaigns.map(c => ({
                id: c.id,
                title: c.title,
                subtitle: `${c.visibility} • ${c.status}`
            }));
        }
    };

    function syncCaLabelsAndButtons() {
        $('.ca-role-btn').each(function () {
            const active = $(this).data('role') === caRole;
            $(this).toggleClass('btn-primary', active).toggleClass('btn-outline-primary', !active);
        });
        $('.ca-mode-btn').each(function () {
            const active = $(this).data('mode') === caMode;
            $(this).toggleClass('btn-info', active).toggleClass('btn-outline-info', !active);
        });
        $('#caPresetWrap').toggleClass('d-none', caRole !== 'manager');

        if (caMode === 'by_campaign') {
            $('#caPrimaryLabel').text('Select Campaign');
            $('#caMultiLabel').text(caRole === 'agent' ? 'Search & Pick Approved Field Agents' : 'Search & Pick Assigned Managers');
            $('#caSelectedTitle').text(caRole === 'agent' ? 'Selected / Approved Agents' : 'Assigned Managers');
            $('#caUnselectedTitle').text(caRole === 'agent' ? 'Not Selected Agents' : 'Not Assigned Managers (Blocked)');
        } else {
            $('#caPrimaryLabel').text(caRole === 'agent' ? 'Select Field Agent' : 'Select Backend Manager');
            $('#caMultiLabel').text('Search & Pick Permitted Campaigns');
            $('#caSelectedTitle').text('Assigned / Permitted Campaigns');
            $('#caUnselectedTitle').text('Not Assigned Campaigns (Hidden / Blocked)');
        }
        $('#caRuleHint').text(caRole === 'agent'
            ? 'Unselected agents will not see Private campaigns in the Agent app.'
            : 'Unassigned managers will never receive leads, queue requests, or notifications for that campaign.');
    }

    function loadCaSelectionsForPrimary(primaryId) {
        if (!primaryId) {
            $('#caPrimaryBadge').html('');
            populateDualSelectBox(caDualCfg, []);
            return;
        }
        if (caMode === 'by_campaign') {
            PF.api('GET', `campaigns/${primaryId}`).done(res => {
                const c = res.campaign;
                if (!c) return;
                $('#caPrimaryBadge').html(PF.statusBadge(c.visibility || 'public') + ' ' + PF.statusBadge(c.status));
                if (caRole === 'agent') {
                    populateDualSelectBox(caDualCfg, (c.approved_agents || []).map(a => Number(a.agent_id)));
                } else {
                    caLoadedCampMgrRows = {};
                    const ids = [];
                    (c.assigned_managers || []).forEach(m => {
                        const mid = Number(m.manager_id);
                        caLoadedCampMgrRows[mid] = m;
                        if (m.can_view_leads !== false) ids.push(mid);
                    });
                    populateDualSelectBox(caDualCfg, ids);
                }
            });
        } else {
            PF.api('GET', `users/${primaryId}/campaign-access`).done(res => {
                const u = res.user || {};
                $('#caPrimaryBadge').html(`<span class="badge badge-light border mono">${PF.esc(u.agent_code || u.mobile || u.role_slug || '')}</span>`);
                const ids = (res.campaigns || [])
                    .filter(c => caRole === 'agent' ? c.is_assigned : c.can_view_leads)
                    .map(c => Number(c.campaign_id));
                populateDualSelectBox(caDualCfg, ids);
            });
        }
    }

    function populateCaPrimaryDropdown() {
        syncCaLabelsAndButtons();
        const items = caMode === 'by_campaign'
            ? cachedCampaigns.map(c => ({ id: c.id, label: `${c.title} [${c.visibility} • ${c.status}]` }))
            : (caRole === 'agent'
                ? cachedAgents.map(a => ({ id: a.id, label: `${a.full_name} (${a.agent_code ? a.agent_code + ' • ' : ''}${a.mobile})` }))
                : cachedManagers.map(m => ({ id: m.id, label: `${m.full_name} (${m.mobile || m.email || ''})` })));

        const $el = $('#caPrimarySelect').empty();
        items.forEach(it => $el.append(`<option value="${it.id}">${PF.esc(it.label)}</option>`));
        initPfSelect2($el, 'Select...');
        loadCaSelectionsForPrimary(Number($el.val() || 0));
    }

    function loadCampaignAccessWorkspace() {
        $.when(
            PF.api('GET', 'campaigns'),
            PF.api('GET', 'users', { role: 'field_agent' }),
            PF.api('GET', 'users', { role: 'backend_manager' })
        ).done((cRes, aRes, mRes) => {
            cachedCampaigns = (cRes[0] && cRes[0].campaigns) || [];
            cachedAgents = (aRes[0] && aRes[0].users) || [];
            cachedManagers = (mRes[0] && mRes[0].users) || [];
            populateCaPrimaryDropdown();
        });
    }

    $(document).on('click', '.ca-role-btn', function () {
        const nextRole = $(this).data('role');
        if (nextRole && nextRole !== caRole) {
            caRole = nextRole;
            populateCaPrimaryDropdown();
        }
    });

    $(document).on('click', '.ca-mode-btn', function () {
        const nextMode = $(this).data('mode');
        if (nextMode && nextMode !== caMode) {
            caMode = nextMode;
            populateCaPrimaryDropdown();
        }
    });

    $('#caPrimarySelect').on('change', function () {
        loadCaSelectionsForPrimary(Number($(this).val() || 0));
    });

    $('#caSelectAllBtn').on('click', () => {
        const allIds = (caDualCfg.getItems() || []).map(it => String(it.id));
        $('#caMultiSelect').val(allIds).trigger('change');
    });
    $('#caClearAllBtn').on('click', () => {
        $('#caMultiSelect').val([]).trigger('change');
    });

    $('#caSaveBtn').on('click', function () {
        const primaryId = Number($('#caPrimarySelect').val() || 0);
        if (!primaryId) return;
        const selectedIds = ($('#caMultiSelect').val() || []).map(Number);

        if (caMode === 'by_campaign' && caRole === 'agent') {
            PF.api('POST', `campaigns/${primaryId}/agents`, { approved_agent_ids: selectedIds, replace_all: true })
                .done(() => {
                    PF.toast(`Updated ${selectedIds.length} approved agent(s).`, 'success');
                    loadCaSelectionsForPrimary(primaryId);
                    loadCampaigns();
                })
                .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Save failed.', 'error'));
            return;
        }

        if (caMode === 'by_campaign' && caRole === 'manager') {
            const presetName = $('#caMgrPresetSelect').val() || 'processing';
            const presetPerms = MGR_PRESETS[presetName] || MGR_PRESETS.processing;
            const assignments = selectedIds.map(mid => {
                const existing = caLoadedCampMgrRows[mid];
                if (existing) {
                    const copy = { manager_id: mid };
                    MGR_PERM_KEYS.forEach(pk => { copy[pk] = pk === 'can_view_leads' ? true : Boolean(existing[pk]); });
                    return copy;
                }
                return Object.assign({ manager_id: mid }, presetPerms);
            });
            PF.api('POST', `campaigns/${primaryId}/managers`, {
                manager_assignments: assignments,
                restrict_managers: true
            }).done(() => {
                PF.toast(`Updated ${selectedIds.length} assigned manager(s).`, 'success');
                loadCaSelectionsForPrimary(primaryId);
                loadCampaigns();
            }).fail(xhr => PF.toast(xhr.responseJSON?.message || 'Save failed.', 'error'));
            return;
        }

        // by_user (Field Agent OR Backend Manager)
        const payload = { campaign_ids: selectedIds };
        if (caRole === 'manager') {
            payload.manager_preset = $('#caMgrPresetSelect').val() || 'processing';
        }
        PF.api('POST', `users/${primaryId}/campaign-access`, payload)
            .done(() => {
                PF.toast(`Assigned ${selectedIds.length} campaign(s) successfully.`, 'success');
                loadCaSelectionsForPrimary(primaryId);
                loadCampaigns();
            })
            .fail(xhr => PF.toast(xhr.responseJSON?.message || 'Save failed.', 'error'));
    });

    checkAuth();
});
