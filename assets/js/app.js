$(function () {
    'use strict';

    const csrfToken = $('meta[name="csrf-token"]').attr('content') || '';

    const state = {
        dbConnected: false,
        autoRefresh: true,
        refreshTimer: null,
        selectedLinkId: 0,
        selectedLinkMeta: null,
        modalLinkId: 0,
        deleteTargetId: 0,
        sortBy: 'clicked_at',
        sortDir: 'DESC',
        page: 1,
        perPage: 15,
        search: '',
        dateRange: 'all',
        dateFrom: '',
        dateTo: '',
        countries: {}
    };

    const deleteModal = new bootstrap.Modal(document.getElementById('deleteConfirmModal'));
    const analyticsModal = new bootstrap.Modal(document.getElementById('linkAnalyticsModal'));

    $.ajaxSetup({
        headers: { 'X-CSRF-Token': csrfToken }
    });

    function esc(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

    function showToast(message, type) {
        const bgClass = type === 'error' ? 'text-bg-danger' : (type === 'warning' ? 'text-bg-warning' : 'text-bg-success');
        const id = 'toast_' + Date.now() + '_' + Math.floor(Math.random() * 1000);
        const html = `
            <div id="${id}" class="toast align-items-center ${bgClass} border-0" role="alert" aria-live="assertive" aria-atomic="true">
                <div class="d-flex">
                    <div class="toast-body small">${esc(message)}</div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            </div>`;
        $('#toastContainer').append(html);
        const el = document.getElementById(id);
        const toast = new bootstrap.Toast(el, { delay: 3200 });
        el.addEventListener('hidden.bs.toast', () => el.remove());
        toast.show();
    }

    function copyText(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(
                () => showToast('Copied to clipboard: ' + text, 'success'),
                () => fallbackCopy(text)
            );
        } else {
            fallbackCopy(text);
        }
    }

    function fallbackCopy(text) {
        const $temp = $('<input>').val(text).appendTo('body').select();
        document.execCommand('copy');
        $temp.remove();
        showToast('Copied to clipboard: ' + text, 'success');
    }

    function setDbFeedback(ok, message) {
        const $box = $('#dbFeedback');
        $box.removeClass('d-none alert-success alert-danger')
            .addClass(ok ? 'alert-success' : 'alert-danger')
            .text(message);
    }

    function updateDbBadge(connected, configured) {
        state.dbConnected = connected;
        const $badge = $('#dbStatusBadge');
        $badge.removeClass('text-bg-secondary text-bg-success text-bg-danger text-bg-warning');
        if (connected) {
            $badge.addClass('text-bg-success').html('<i class="bi bi-database-check me-1"></i>DB Connected');
        } else if (configured) {
            $badge.addClass('text-bg-danger').html('<i class="bi bi-database-x me-1"></i>DB Error');
        } else {
            $badge.addClass('text-bg-warning').html('<i class="bi bi-database-exclamation me-1"></i>Setup Required');
        }
    }

    // ------------------------------------------------------------------
    // Database Configuration
    // ------------------------------------------------------------------
    function loadDbStatus() {
        return $.getJSON('api.php', { action: 'db_status' }).done(function (res) {
            if (!res.ok) return;
            const cfg = res.config || {};
            $('#dbHost').val(cfg.host || '127.0.0.1');
            $('#dbPort').val(cfg.port || 3306);
            $('#dbName').val(cfg.dbname || 'affiliate_tracker');
            $('#dbUser').val(cfg.username || '');
            $('#dbPass').val('').attr('placeholder', cfg.has_password ? '•••••••• (saved)' : 'Leave blank if none');

            updateDbBadge(Boolean(res.connected), Boolean(res.configured));

            if (res.connected) {
                const collapseEl = document.getElementById('dbConfigCollapse');
                const bsCollapse = bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false });
                bsCollapse.hide();
                loadLinks();
                loadDashboardData();
            } else {
                $('#linksTableBody').html('<tr><td colspan="6" class="text-center text-muted py-4">Configure and save Database Connection above to manage short links.</td></tr>');
                $('#clicksTableBody').html('<tr><td colspan="9" class="text-center text-muted py-4">Configure Database Connection above to view live click analytics.</td></tr>');
            }
        });
    }

    $('#dbConfigCollapse').on('shown.bs.collapse', function () {
        $('#dbCollapseBtn i').removeClass('bi-chevron-down').addClass('bi-chevron-up');
    }).on('hidden.bs.collapse', function () {
        $('#dbCollapseBtn i').removeClass('bi-chevron-up').addClass('bi-chevron-down');
    });

    $('#testDbBtn').on('click', function () {
        const $btn = $(this).prop('disabled', true);
        $.post('api.php?action=db_test', $('#dbConfigForm').serialize())
            .done(function (res) {
                setDbFeedback(Boolean(res.ok), res.message || 'Connection successful.');
                showToast(res.message || 'Connection successful.', 'success');
            })
            .fail(function (xhr) {
                const msg = xhr.responseJSON?.message || 'Database connection failed.';
                setDbFeedback(false, msg);
                showToast(msg, 'error');
            })
            .always(() => $btn.prop('disabled', false));
    });

    $('#dbConfigForm').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#saveDbBtn').prop('disabled', true);
        $.post('api.php?action=db_save', $(this).serialize())
            .done(function (res) {
                setDbFeedback(true, res.message);
                showToast(res.message, 'success');
                $('#dbPass').val('').attr('placeholder', res.config?.has_password ? '•••••••• (saved)' : 'Leave blank if none');
                updateDbBadge(true, true);
                loadLinks();
                loadDashboardData();
            })
            .fail(function (xhr) {
                const msg = xhr.responseJSON?.message || 'Failed to save database configuration.';
                setDbFeedback(false, msg);
                showToast(msg, 'error');
                updateDbBadge(false, true);
            })
            .always(() => $btn.prop('disabled', false));
    });

    // ------------------------------------------------------------------
    // Traffic Rules
    // ------------------------------------------------------------------
    function populateCountryDropdowns(countries) {
        state.countries = countries || {};
        const options = ['<option value="">Select country...</option>'];
        Object.entries(state.countries).forEach(([code, name]) => {
            options.push(`<option value="${esc(code)}">${esc(name)} (${esc(code)})</option>`);
        });
        options.push('<option value="LOCAL">Local / Private (LOCAL)</option>');
        options.push('<option value="UNKNOWN">Unknown (UNKNOWN)</option>');
        const html = options.join('');
        $('#countryAllowSelect, #countryBlockSelect').html(html);
    }

    function updateCountryModeUI() {
        const mode = $('#countryMode').val();
        if (mode === 'allowlist') {
            $('#countryListsRow').show();
            $('#countryAllowWrap').show();
            $('#countryBlockWrap').hide();
        } else if (mode === 'blocklist') {
            $('#countryListsRow').show();
            $('#countryAllowWrap').hide();
            $('#countryBlockWrap').show();
        } else {
            $('#countryListsRow').hide();
        }
    }

    function updateRulesBadge(r) {
        const tags = [];
        if (r.country_mode === 'allowlist') tags.push('Allowlist');
        else if (r.country_mode === 'blocklist') tags.push('Blocklist');
        else tags.push('All Countries');

        if (r.source_mode === 'google_or_gclid') tags.push('Google/gclid');
        else if (r.source_mode === 'google_only') tags.push('Google Referer Only');

        if (r.bot_filtering) tags.push('Bot Filter');
        if (r.duplicate_filtering) tags.push('Dup Filter');
        if (r.rate_limiting) tags.push('Rate Limit');
        $('#rulesActiveSummary').text(tags.join(' • '));
    }

    function loadRules() {
        $.getJSON('api.php', { action: 'rules_get' }).done(function (res) {
            if (!res.ok) return;
            populateCountryDropdowns(res.countries || {});
            const r = res.rules || {};
            $('#countryMode').val(r.country_mode || 'allow_all');
            $('#sourceMode').val(r.source_mode || 'allow_all');
            $('#countryAllowlist').val((r.country_allowlist || []).join(', '));
            $('#countryBlocklist').val((r.country_blocklist || []).join(', '));
            $('#ipWhitelist').val((r.ip_whitelist || []).join('\n'));
            $('#ipBlacklist').val((r.ip_blacklist || []).join('\n'));
            $('#botFiltering').prop('checked', Boolean(r.bot_filtering));
            $('#duplicateFiltering').prop('checked', Boolean(r.duplicate_filtering));
            $('#duplicateWindowSec').val(r.duplicate_window_sec || 60);
            $('#rateLimiting').prop('checked', Boolean(r.rate_limiting));
            $('#rateLimitMaxClicks').val(r.rate_limit_max_clicks || 30);
            $('#rateLimitWindowMin').val(r.rate_limit_window_min || 60);
            $('#trustedProxies').val((r.trusted_proxies || []).join(', '));
            updateCountryModeUI();
            updateRulesBadge(r);
        });
    }

    function appendCountryCode($select, $input) {
        const code = ($select.val() || '').trim().toUpperCase();
        if (!code) return;
        const current = $input.val().split(/[,\s]+/).map(s => s.trim().toUpperCase()).filter(Boolean);
        if (!current.includes(code)) {
            current.push(code);
        }
        $input.val(current.join(', '));
        $select.val('');
    }

    $('#countryMode').on('change', updateCountryModeUI);
    $('#addAllowCountryBtn').on('click', () => appendCountryCode($('#countryAllowSelect'), $('#countryAllowlist')));
    $('#addBlockCountryBtn').on('click', () => appendCountryCode($('#countryBlockSelect'), $('#countryBlocklist')));

    $('#allowAllPresetBtn').on('click', function () {
        $('#countryMode').val('allow_all');
        $('#sourceMode').val('allow_all');
        $('#countryAllowlist').val('');
        $('#countryBlocklist').val('');
        $('#ipBlacklist').val('');
        $('#botFiltering').prop('checked', false);
        $('#duplicateFiltering').prop('checked', false);
        $('#rateLimiting').prop('checked', false);
        updateCountryModeUI();
        $('#trafficRulesForm').trigger('submit');
    });

    $('#trafficRulesForm').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#saveRulesBtn').prop('disabled', true);
        const payload = {
            action: 'rules_save',
            country_mode: $('#countryMode').val(),
            source_mode: $('#sourceMode').val(),
            country_allowlist: $('#countryAllowlist').val(),
            country_blocklist: $('#countryBlocklist').val(),
            ip_whitelist: $('#ipWhitelist').val(),
            ip_blacklist: $('#ipBlacklist').val(),
            bot_filtering: $('#botFiltering').is(':checked') ? 1 : 0,
            duplicate_filtering: $('#duplicateFiltering').is(':checked') ? 1 : 0,
            duplicate_window_sec: $('#duplicateWindowSec').val(),
            rate_limiting: $('#rateLimiting').is(':checked') ? 1 : 0,
            rate_limit_max_clicks: $('#rateLimitMaxClicks').val(),
            rate_limit_window_min: $('#rateLimitWindowMin').val(),
            trusted_proxies: $('#trustedProxies').val()
        };

        $.post('api.php?action=rules_save', payload)
            .done(function (res) {
                showToast(res.message || 'Traffic rules saved.', 'success');
                updateRulesBadge({
                    country_mode: payload.country_mode,
                    source_mode: payload.source_mode,
                    bot_filtering: Boolean(payload.bot_filtering),
                    duplicate_filtering: Boolean(payload.duplicate_filtering),
                    rate_limiting: Boolean(payload.rate_limiting)
                });
            })
            .fail(function (xhr) {
                showToast(xhr.responseJSON?.message || 'Failed to save traffic rules.', 'error');
            })
            .always(() => $btn.prop('disabled', false));
    });

    // ------------------------------------------------------------------
    // Affiliate Link Generator & Short Link Management
    // ------------------------------------------------------------------
    $('#linkGeneratorForm').on('submit', function (e) {
        e.preventDefault();
        if (!state.dbConnected) {
            showToast('Please configure and save Database Connection first.', 'warning');
            return;
        }
        const $btn = $('#generateLinkBtn').prop('disabled', true);
        const payload = {
            original_url: $('#originalUrl').val().trim(),
            campaign_name: $('#campaignName').val().trim(),
            tracking_domain: $('#trackingDomain').val().trim(),
            utm_source: $('#utmSource').val().trim(),
            utm_medium: $('#utmMedium').val().trim(),
            utm_campaign: $('#utmCampaign').val().trim(),
            append_utm: $('#appendUtmCheck').is(':checked') ? 1 : 0
        };

        $.post('api.php?action=link_create', payload)
            .done(function (res) {
                const link = res.link;
                $('#generatedShortCodeBadge').text(link.short_code);
                $('#generatedShortUrlInput').val(link.short_url);
                $('#testGeneratedBtn').attr('href', link.local_test_url || link.short_url);
                $('#generatedLinkBox').removeClass('d-none');
                showToast(res.message || 'Short link generated!', 'success');
                $('#originalUrl, #campaignName, #utmSource, #utmMedium, #utmCampaign').val('');
                loadLinks();
            })
            .fail(function (xhr) {
                showToast(xhr.responseJSON?.message || 'Failed to generate short link.', 'error');
            })
            .always(() => $btn.prop('disabled', false));
    });

    $('#copyGeneratedBtn').on('click', function () {
        const url = $('#generatedShortUrlInput').val();
        if (url) copyText(url);
    });

    $('#testGeneratedBtn').on('click', function () {
        setTimeout(() => {
            loadLinks();
            loadDashboardData();
        }, 1200);
    });

    function loadLinks() {
        if (!state.dbConnected) return;
        $.getJSON('api.php', { action: 'links_list' }).done(function (res) {
            if (!res.ok) return;
            const links = res.links || [];
            $('#linksCountBadge').text(links.length);

            if (links.length === 0) {
                $('#linksTableBody').html('<tr><td colspan="6" class="text-center text-muted py-4">No short links yet. Generate your first affiliate link above!</td></tr>');
                return;
            }

            const rowsHtml = links.map(function (l) {
                const statusBadge = l.status === 'active'
                    ? '<span class="badge text-bg-success">Active</span>'
                    : '<span class="badge text-bg-secondary">Disabled</span>';
                const toggleLabel = l.status === 'active' ? 'Disable' : 'Enable';
                const toggleIcon = l.status === 'active' ? 'bi-pause-circle' : 'bi-play-circle';
                const utmParts = [l.utm_source, l.utm_medium, l.utm_campaign].filter(Boolean);
                const utmHtml = utmParts.length
                    ? `<div class="text-muted" style="font-size:0.75rem;">UTM: ${esc(utmParts.join(' / '))}</div>`
                    : '';

                return `
                    <tr data-link-id="${l.id}">
                        <td>
                            <div class="fw-semibold">${esc(l.campaign_name)}</div>
                            ${utmHtml}
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-1">
                                <a href="${esc(l.local_test_url)}" target="_blank" rel="noopener" class="mono-code text-decoration-none link-test-trigger">${esc(l.short_url)}</a>
                            </div>
                        </td>
                        <td>
                            <span class="url-truncate text-muted" title="${esc(l.original_url)}">${esc(l.original_url)}</span>
                        </td>
                        <td class="text-center">
                            <span class="fw-bold">${l.total_clicks}</span>
                            <div class="text-muted" style="font-size:0.72rem;">${l.valid_clicks} valid / ${l.blocked_clicks} blocked</div>
                        </td>
                        <td class="text-center">${statusBadge}</td>
                        <td class="text-end text-nowrap">
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-secondary btn-copy-link" data-url="${esc(l.short_url)}" title="Copy Short URL">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                                <a href="${esc(l.local_test_url)}" target="_blank" rel="noopener" class="btn btn-outline-primary link-test-trigger" title="Test Short URL">
                                    <i class="bi bi-box-arrow-up-right"></i>
                                </a>
                                <button type="button" class="btn btn-outline-info btn-link-analytics" data-id="${l.id}" title="View Link Analytics">
                                    <i class="bi bi-bar-chart"></i>
                                </button>
                                <button type="button" class="btn btn-outline-warning btn-toggle-link" data-id="${l.id}" title="${toggleLabel}">
                                    <i class="bi ${toggleIcon}"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-delete-link" data-id="${l.id}" data-name="${esc(l.campaign_name)}" title="Delete">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </td>
                    </tr>`;
            }).join('');

            $('#linksTableBody').html(rowsHtml);
        });
    }

    $(document).on('click', '.btn-copy-link', function () {
        copyText($(this).data('url'));
    });

    $(document).on('click', '.link-test-trigger', function () {
        setTimeout(() => {
            loadLinks();
            loadDashboardData();
        }, 1200);
    });

    $(document).on('click', '.btn-toggle-link', function () {
        const id = $(this).data('id');
        $.post('api.php?action=link_toggle', { id })
            .done(function (res) {
                showToast(res.message, 'success');
                loadLinks();
            })
            .fail(function (xhr) {
                showToast(xhr.responseJSON?.message || 'Failed to update link status.', 'error');
            });
    });

    $(document).on('click', '.btn-delete-link', function () {
        state.deleteTargetId = Number($(this).data('id'));
        $('#deleteLinkName').text($(this).data('name'));
        deleteModal.show();
    });

    $('#confirmDeleteLinkBtn').on('click', function () {
        if (!state.deleteTargetId) return;
        const $btn = $(this).prop('disabled', true);
        $.post('api.php?action=link_delete', { id: state.deleteTargetId })
            .done(function (res) {
                deleteModal.hide();
                showToast(res.message, 'success');
                if (state.selectedLinkId === state.deleteTargetId) {
                    clearLinkFilter();
                }
                loadLinks();
                loadDashboardData();
            })
            .fail(function (xhr) {
                showToast(xhr.responseJSON?.message || 'Failed to delete link.', 'error');
            })
            .always(() => $btn.prop('disabled', false));
    });

    function renderBreakdownList(title, items) {
        if (!items || items.length === 0) {
            return `<div class="col-md-6"><h6 class="small fw-bold text-uppercase text-muted">${esc(title)}</h6><p class="small text-muted">No data yet.</p></div>`;
        }
        const rows = items.map(it => {
            const label = it.name ? `${it.name} (${it.code})` : (it.label || 'Unknown');
            return `<li class="list-group-item d-flex justify-content-between align-items-center py-1 px-2 small">
                <span>${esc(label)}</span>
                <span class="badge text-bg-primary rounded-pill">${it.clicks}</span>
            </li>`;
        }).join('');
        return `<div class="col-md-6"><h6 class="small fw-bold text-uppercase text-muted mb-2">${esc(title)}</h6><ul class="list-group">${rows}</ul></div>`;
    }

    function openLinkAnalytics(id) {
        state.modalLinkId = id;
        $('#linkAnalyticsModalBody').html('<div class="text-center py-4 text-muted">Loading analytics...</div>');
        analyticsModal.show();

        $.getJSON('api.php', { action: 'link_analytics', id })
            .done(function (res) {
                if (!res.ok) return;
                const l = res.link;
                const s = res.summary;
                const b = res.breakdowns;
                state.selectedLinkMeta = l;

                $('#modalCampaignTitle').text(l.campaign_name);
                $('#modalShortUrl').text(l.short_url);

                const html = `
                    <div class="row g-2 mb-3 text-center">
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Total</div><div class="fw-bold fs-5">${s.total_clicks}</div></div></div>
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Unique</div><div class="fw-bold fs-5">${s.unique_visitors}</div></div></div>
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Valid</div><div class="fw-bold fs-5 text-success">${s.valid_clicks}</div></div></div>
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Blocked</div><div class="fw-bold fs-5 text-danger">${s.blocked_clicks}</div></div></div>
                    </div>
                    <div class="small mb-3">
                        <div><strong>Destination:</strong> <span class="text-break text-muted">${esc(l.original_url)}</span></div>
                        <div><strong>UTMs:</strong> Source=<code>${esc(l.utm_source || '-')}</code> | Medium=<code>${esc(l.utm_medium || '-')}</code> | Campaign=<code>${esc(l.utm_campaign || '-')}</code></div>
                    </div>
                    <div class="row g-3">
                        ${renderBreakdownList('Countries', b.countries)}
                        ${renderBreakdownList('Traffic Sources', b.sources)}
                        ${renderBreakdownList('Browsers', b.browsers)}
                        ${renderBreakdownList('Devices', b.devices)}
                        ${renderBreakdownList('Operating Systems', b.os)}
                    </div>`;
                $('#linkAnalyticsModalBody').html(html);
            })
            .fail(function (xhr) {
                $('#linkAnalyticsModalBody').html(`<div class="alert alert-danger">${esc(xhr.responseJSON?.message || 'Failed to load analytics.')}</div>`);
            });
    }

    $(document).on('click', '.btn-link-analytics', function () {
        openLinkAnalytics(Number($(this).data('id')));
    });

    $('#modalFilterTableBtn').on('click', function () {
        if (!state.modalLinkId || !state.selectedLinkMeta) return;
        state.selectedLinkId = state.modalLinkId;
        state.page = 1;
        $('#activeFilterCampaignName').text(state.selectedLinkMeta.campaign_name);
        $('#activeFilterShortCode').text('/go/' + state.selectedLinkMeta.short_code);
        $('#activeLinkFilterBanner').removeClass('d-none').addClass('d-flex');
        analyticsModal.hide();
        loadDashboardData();
    });

    $('#openLinkModalFromBannerBtn').on('click', function () {
        if (state.selectedLinkId) openLinkAnalytics(state.selectedLinkId);
    });

    function clearLinkFilter() {
        state.selectedLinkId = 0;
        state.selectedLinkMeta = null;
        state.page = 1;
        $('#activeLinkFilterBanner').removeClass('d-flex').addClass('d-none');
        loadDashboardData();
    }

    $('#clearLinkFilterBtn').on('click', clearLinkFilter);

    // ------------------------------------------------------------------
    // Dashboard Summary & Click History Table
    // ------------------------------------------------------------------
    function sourceBadge(source) {
        const map = {
            Google: 'text-bg-success',
            Facebook: 'text-bg-primary',
            Bing: 'text-bg-info',
            Direct: 'text-bg-secondary',
            Other: 'text-bg-warning'
        };
        const cls = map[source] || 'text-bg-light';
        return `<span class="badge ${cls}">${esc(source)}</span>`;
    }

    function statusBadge(status) {
        return status === 'Valid'
            ? '<span class="badge text-bg-success">Valid</span>'
            : '<span class="badge text-bg-danger">Blocked</span>';
    }

    function renderPagination(pag) {
        const page = pag.page || 1;
        const totalPages = pag.total_pages || 1;
        const totalRows = pag.total_rows || 0;
        $('#paginationInfo').text(`Showing page ${page} of ${totalPages} (${totalRows} total records)`);

        const $ul = $('#paginationControls').empty();
        const addItem = (label, targetPage, disabled, active) => {
            const cls = ['page-item', disabled ? 'disabled' : '', active ? 'active' : ''].join(' ').trim();
            $ul.append(`<li class="${cls}"><a class="page-link" href="#" data-page="${targetPage}">${label}</a></li>`);
        };

        addItem('&laquo;', page - 1, page <= 1, false);
        const start = Math.max(1, page - 2);
        const end = Math.min(totalPages, page + 2);
        for (let p = start; p <= end; p++) {
            addItem(String(p), p, false, p === page);
        }
        addItem('&raquo;', page + 1, page >= totalPages, false);
    }

    function loadDashboardData() {
        if (!state.dbConnected) return;
        const params = {
            action: 'dashboard_data',
            link_id: state.selectedLinkId,
            date_range: state.dateRange,
            date_from: state.dateFrom,
            date_to: state.dateTo,
            search: state.search,
            sort_by: state.sortBy,
            sort_dir: state.sortDir,
            page: state.page,
            per_page: state.perPage
        };

        $.getJSON('api.php', params).done(function (res) {
            if (!res.ok) return;
            const s = res.summary || {};
            $('#statTotalClicks').text(s.total_clicks || 0);
            $('#statUniqueVisitors').text(s.unique_visitors || 0);
            $('#statGoogleReferrals').text(s.google_referrals || 0);
            $('#statOtherReferrals').text(s.other_referrals || 0);
            $('#statDirectTraffic').text(s.direct_traffic || 0);
            $('#statBlockedClicks').text(s.blocked_clicks || 0);

            const pag = res.pagination || {};
            $('#clicksTotalBadge').text(pag.total_rows || 0);
            renderPagination(pag);

            const clicks = res.clicks || [];
            if (clicks.length === 0) {
                $('#clicksTableBody').html('<tr><td colspan="9" class="text-center text-muted py-4">No clicks recorded for the selected filters.</td></tr>');
                return;
            }

            const html = clicks.map(function (c) {
                const countryDisplay = c.country_name === c.country
                    ? esc(c.country)
                    : `${esc(c.country_name)} <span class="text-muted">(${esc(c.country)})</span>`;
                const citySub = c.city && c.city !== 'Unknown'
                    ? `<div class="text-muted" style="font-size:0.74rem;">${esc(c.city)}</div>`
                    : '';

                return `
                    <tr>
                        <td>
                            <span class="mono-code">${esc(c.click_id)}</span>
                            <div class="text-muted" style="font-size:0.74rem;">${esc(c.campaign_name)}</div>
                        </td>
                        <td><span class="mono-code" title="HMAC-SHA256 IP Hash: ${esc(c.ip_address_hash)}">${esc(c.ip_hash_short)}…</span></td>
                        <td>${countryDisplay}${citySub}</td>
                        <td><span class="url-truncate" title="${esc(c.referer)}">${esc(c.referring_host)}</span></td>
                        <td>${sourceBadge(c.traffic_source)}</td>
                        <td>
                            <span>${esc(c.browser)}</span>
                            <div class="text-muted" style="font-size:0.74rem;">${esc(c.operating_system)}</div>
                        </td>
                        <td>${esc(c.device)}</td>
                        <td class="text-nowrap">${esc(c.clicked_at)}</td>
                        <td>${statusBadge(c.click_status)}</td>
                    </tr>`;
            }).join('');

            $('#clicksTableBody').html(html);
        });
    }

    // Search, filters, sorting, pagination
    let searchTimer = null;
    $('#clickSearchInput').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            state.search = $(this).val().trim();
            state.page = 1;
            loadDashboardData();
        }, 300);
    });

    $('#dateRangeSelect').on('change', function () {
        state.dateRange = $(this).val();
        state.page = 1;
        if (state.dateRange === 'custom') {
            $('#customDateInputs').removeClass('d-none');
        } else {
            $('#customDateInputs').addClass('d-none');
            loadDashboardData();
        }
    });

    $('#dateFromInput, #dateToInput').on('change', function () {
        state.dateFrom = $('#dateFromInput').val();
        state.dateTo = $('#dateToInput').val();
        state.page = 1;
        loadDashboardData();
    });

    $('#perPageSelect').on('change', function () {
        state.perPage = Number($(this).val()) || 15;
        state.page = 1;
        loadDashboardData();
    });

    $(document).on('click', '.sortable', function () {
        const col = $(this).data('sort');
        if (state.sortBy === col) {
            state.sortDir = state.sortDir === 'DESC' ? 'ASC' : 'DESC';
        } else {
            state.sortBy = col;
            state.sortDir = 'DESC';
        }
        $('.sortable').removeClass('active-sort');
        $(this).addClass('active-sort');
        state.page = 1;
        loadDashboardData();
    });

    $(document).on('click', '#paginationControls a.page-link', function (e) {
        e.preventDefault();
        const $li = $(this).closest('li');
        if ($li.hasClass('disabled') || $li.hasClass('active')) return;
        state.page = Number($(this).data('page')) || 1;
        loadDashboardData();
    });

    // Live auto-refresh
    function startAutoRefresh() {
        stopAutoRefresh();
        state.refreshTimer = setInterval(() => {
            if (state.autoRefresh && state.dbConnected) {
                loadLinks();
                loadDashboardData();
            }
        }, 10000);
    }

    function stopAutoRefresh() {
        if (state.refreshTimer) {
            clearInterval(state.refreshTimer);
            state.refreshTimer = null;
        }
    }

    $('#toggleAutoRefreshBtn').on('click', function () {
        state.autoRefresh = !state.autoRefresh;
        $('#autoRefreshState').text(state.autoRefresh ? 'ON' : 'OFF');
        showToast('Live auto-refresh ' + (state.autoRefresh ? 'enabled (10s)' : 'paused'), 'success');
    });

    $('#manualRefreshBtn').on('click', function () {
        if (!state.dbConnected) {
            loadDbStatus();
        } else {
            loadLinks();
            loadDashboardData();
            showToast('Dashboard refreshed.', 'success');
        }
    });

    // Initialize
    loadRules();
    loadDbStatus();
    startAutoRefresh();
});
