<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$csrfToken = getCsrfToken();
$appOrigin = getAppBaseUrl();
$rules = loadTrafficRules();
$defaultDomain = $rules['default_tracking_domain'] !== '' ? $rules['default_tracking_domain'] : $appOrigin;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <title>Affiliate Link Tracker &amp; Traffic Analytics</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="bg-light">

<nav class="navbar navbar-expand-lg navbar-dark bg-dark sticky-top shadow-sm">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand fw-semibold d-flex align-items-center gap-2" href="./">
            <i class="bi bi-link-45deg text-primary fs-4"></i>
            <span>Affiliate Link Tracker</span>
        </a>
        <div class="d-flex align-items-center gap-2 ms-auto">
            <span id="dbStatusBadge" class="badge rounded-pill text-bg-secondary">
                <i class="bi bi-database me-1"></i>Checking DB...
            </span>
            <button id="toggleAutoRefreshBtn" type="button" class="btn btn-sm btn-outline-light" title="Toggle 10-second live refresh">
                <i class="bi bi-arrow-repeat me-1"></i>Live: <span id="autoRefreshState">ON</span>
            </button>
            <button id="manualRefreshBtn" type="button" class="btn btn-sm btn-primary">
                <i class="bi bi-arrow-clockwise me-1"></i>Refresh
            </button>
        </div>
    </div>
</nav>

<main class="container-fluid px-3 px-lg-4 py-4">

    <!-- Toast Container -->
    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="toastContainer"></div>

    <!-- 1. Database Configuration -->
    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-database-gear text-primary fs-5"></i>
                <div>
                    <h2 class="h6 mb-0 fw-semibold">Database Configuration</h2>
                    <small class="text-muted">Credentials are stored securely server-side and never exposed back to the browser.</small>
                </div>
            </div>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#dbConfigCollapse" aria-expanded="true" id="dbCollapseBtn">
                <i class="bi bi-chevron-up"></i>
            </button>
        </div>
        <div class="collapse show" id="dbConfigCollapse">
            <div class="card-body">
                <form id="dbConfigForm" autocomplete="off">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-3 col-lg-2">
                            <label for="dbHost" class="form-label small fw-semibold">Database Host</label>
                            <input type="text" class="form-control form-control-sm" id="dbHost" name="host" value="127.0.0.1" required>
                        </div>
                        <div class="col-md-2 col-lg-1">
                            <label for="dbPort" class="form-label small fw-semibold">Port</label>
                            <input type="number" class="form-control form-control-sm" id="dbPort" name="port" value="3306" min="1" max="65535">
                        </div>
                        <div class="col-md-3 col-lg-2">
                            <label for="dbName" class="form-label small fw-semibold">Database Name</label>
                            <input type="text" class="form-control form-control-sm" id="dbName" name="dbname" value="affiliate_tracker" required>
                        </div>
                        <div class="col-md-2 col-lg-2">
                            <label for="dbUser" class="form-label small fw-semibold">Database Username</label>
                            <input type="text" class="form-control form-control-sm" id="dbUser" name="username" placeholder="e.g. root" required>
                        </div>
                        <div class="col-md-2 col-lg-2">
                            <label for="dbPass" class="form-label small fw-semibold">Database Password</label>
                            <input type="password" class="form-control form-control-sm" id="dbPass" name="password" placeholder="Enter password" autocomplete="new-password">
                        </div>
                        <div class="col-12 col-lg-3 d-flex gap-2">
                            <button type="button" id="testDbBtn" class="btn btn-sm btn-outline-primary flex-fill">
                                <i class="bi bi-plug me-1"></i>Test Connection
                            </button>
                            <button type="submit" id="saveDbBtn" class="btn btn-sm btn-primary flex-fill">
                                <i class="bi bi-save me-1"></i>Save Connection
                            </button>
                        </div>
                    </div>
                </form>
                <div id="dbFeedback" class="alert mt-3 mb-0 py-2 small d-none" role="alert"></div>
            </div>
        </div>
    </section>

    <!-- 2. Generator + Traffic Rules -->
    <div class="row g-4 mb-4">
        <!-- Affiliate Link Generator -->
        <div class="col-lg-6">
            <section class="card shadow-sm border-0 h-100">
                <div class="card-header bg-white py-3 d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-magic text-primary fs-5"></i>
                        <h2 class="h6 mb-0 fw-semibold">Affiliate Link Generator</h2>
                    </div>
                    <span class="badge text-bg-light border">Preserves All Params</span>
                </div>
                <div class="card-body">
                    <form id="linkGeneratorForm">
                        <div class="mb-3">
                            <label for="originalUrl" class="form-label small fw-semibold">Original Affiliate URL <span class="text-danger">*</span></label>
                            <input type="url" class="form-control" id="originalUrl" name="original_url" placeholder="https://www.hostinger.com/in/web-hosting?irclickid=...&irgwc=1&afsrc=1&PID=3522191" required>
                            <div class="form-text">All original query parameters (e.g. <code>irclickid</code>, <code>PID</code>, <code>afsrc</code>) are preserved verbatim on redirect.</div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="campaignName" class="form-label small fw-semibold">Campaign Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="campaignName" name="campaign_name" placeholder="Hostinger IN Hosting Promo" maxlength="150" required>
                            </div>
                            <div class="col-md-6">
                                <label for="trackingDomain" class="form-label small fw-semibold">Tracking Domain</label>
                                <input type="url" class="form-control" id="trackingDomain" name="tracking_domain" value="<?= e($defaultDomain) ?>" placeholder="<?= e($appOrigin) ?>">
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label for="utmSource" class="form-label small fw-semibold">UTM Source</label>
                                <input type="text" class="form-control form-control-sm" id="utmSource" name="utm_source" placeholder="google" maxlength="100">
                            </div>
                            <div class="col-md-4">
                                <label for="utmMedium" class="form-label small fw-semibold">UTM Medium</label>
                                <input type="text" class="form-control form-control-sm" id="utmMedium" name="utm_medium" placeholder="cpc" maxlength="100">
                            </div>
                            <div class="col-md-4">
                                <label for="utmCampaign" class="form-label small fw-semibold">UTM Campaign</label>
                                <input type="text" class="form-control form-control-sm" id="utmCampaign" name="utm_campaign" placeholder="hosting_q4" maxlength="150">
                            </div>
                        </div>

                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="appendUtmCheck" name="append_utm" value="1">
                            <label class="form-check-label small" for="appendUtmCheck">
                                Append UTM parameters to destination URL on redirect (enable only if supported by the affiliate program)
                            </label>
                        </div>

                        <button type="submit" id="generateLinkBtn" class="btn btn-primary w-100">
                            <i class="bi bi-lightning-charge me-1"></i>Generate Short Link
                        </button>
                    </form>

                    <div id="generatedLinkBox" class="alert alert-success mt-3 mb-0 d-none">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong class="small"><i class="bi bi-check-circle me-1"></i>Short Link Ready</strong>
                            <span class="badge text-bg-success" id="generatedShortCodeBadge"></span>
                        </div>
                        <div class="input-group input-group-sm mt-2">
                            <input type="text" class="form-control fw-semibold" id="generatedShortUrlInput" readonly>
                            <button class="btn btn-outline-success" type="button" id="copyGeneratedBtn">
                                <i class="bi bi-clipboard me-1"></i>Copy
                            </button>
                            <a class="btn btn-success" href="#" target="_blank" rel="noopener" id="testGeneratedBtn">
                                <i class="bi bi-box-arrow-up-right me-1"></i>Test
                            </a>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <!-- Traffic Rules -->
        <div class="col-lg-6">
            <section class="card shadow-sm border-0 h-100">
                <div class="card-header bg-white py-3 d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-shield-check text-primary fs-5"></i>
                        <h2 class="h6 mb-0 fw-semibold">Traffic Rules &amp; Protection</h2>
                    </div>
                    <span id="rulesActiveSummary" class="badge text-bg-light border">Allow All</span>
                </div>
                <div class="card-body">
                    <form id="trafficRulesForm">
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label for="countryMode" class="form-label small fw-semibold">Country Traffic Policy</label>
                                <select class="form-select form-select-sm" id="countryMode" name="country_mode">
                                    <option value="allow_all">Allow All Countries</option>
                                    <option value="allowlist">Country Allowlist (Selected Only)</option>
                                    <option value="blocklist">Country Blocklist (Block Selected)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="sourceMode" class="form-label small fw-semibold">Referrer / Source Policy</label>
                                <select class="form-select form-select-sm" id="sourceMode" name="source_mode">
                                    <option value="allow_all">Allow All Referral Sources</option>
                                    <option value="google_or_gclid">Only Google Referer or gclid/wbraid/gbraid</option>
                                    <option value="google_only">Only Google Referer (Strict)</option>
                                </select>
                            </div>
                        </div>

                        <div class="row g-2 mb-3" id="countryListsRow">
                            <div class="col-md-6" id="countryAllowWrap">
                                <label for="countryAllowSelect" class="form-label small fw-semibold">Country Allowlist</label>
                                <div class="input-group input-group-sm mb-1">
                                    <select class="form-select form-select-sm" id="countryAllowSelect"></select>
                                    <button type="button" class="btn btn-outline-primary" id="addAllowCountryBtn">Add</button>
                                </div>
                                <input type="text" class="form-control form-control-sm" id="countryAllowlist" name="country_allowlist" placeholder="e.g. US, IN, GB">
                            </div>
                            <div class="col-md-6" id="countryBlockWrap">
                                <label for="countryBlockSelect" class="form-label small fw-semibold">Country Blocklist</label>
                                <div class="input-group input-group-sm mb-1">
                                    <select class="form-select form-select-sm" id="countryBlockSelect"></select>
                                    <button type="button" class="btn btn-outline-danger" id="addBlockCountryBtn">Add</button>
                                </div>
                                <input type="text" class="form-control form-control-sm" id="countryBlocklist" name="country_blocklist" placeholder="e.g. RU, CN">
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label for="ipWhitelist" class="form-label small fw-semibold">IP Whitelist (IPv4 / IPv6 / CIDR)</label>
                                <textarea class="form-control form-control-sm" id="ipWhitelist" name="ip_whitelist" rows="2" placeholder="One per line or comma-separated"></textarea>
                            </div>
                            <div class="col-md-6">
                                <label for="ipBlacklist" class="form-label small fw-semibold">IP Blacklist (IPv4 / IPv6 / CIDR)</label>
                                <textarea class="form-control form-control-sm" id="ipBlacklist" name="ip_blacklist" rows="2" placeholder="One per line or comma-separated"></textarea>
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-md-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="botFiltering" name="bot_filtering" value="1" checked>
                                    <label class="form-check-label small fw-semibold" for="botFiltering">Bot Filtering</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="duplicateFiltering" name="duplicate_filtering" value="1">
                                    <label class="form-check-label small fw-semibold" for="duplicateFiltering">Duplicate Filter</label>
                                </div>
                                <div class="input-group input-group-sm mt-1">
                                    <input type="number" class="form-control" id="duplicateWindowSec" name="duplicate_window_sec" value="60" min="5" max="86400">
                                    <span class="input-group-text">sec</span>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="rateLimiting" name="rate_limiting" value="1">
                                    <label class="form-check-label small fw-semibold" for="rateLimiting">Rate Limiting</label>
                                </div>
                                <div class="input-group input-group-sm mt-1">
                                    <input type="number" class="form-control" id="rateLimitMaxClicks" name="rate_limit_max_clicks" value="30" min="1" max="10000" title="Max clicks">
                                    <span class="input-group-text">/</span>
                                    <input type="number" class="form-control" id="rateLimitWindowMin" name="rate_limit_window_min" value="60" min="1" max="1440" title="Window minutes">
                                    <span class="input-group-text">m</span>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="trustedProxies" class="form-label small fw-semibold">Trusted Reverse Proxies (optional)</label>
                            <input type="text" class="form-control form-control-sm" id="trustedProxies" name="trusted_proxies" placeholder="Leave empty unless behind Cloudflare/Nginx proxy (e.g. 127.0.0.1)">
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" id="saveRulesBtn" class="btn btn-primary btn-sm flex-fill">
                                <i class="bi bi-shield-check me-1"></i>Save Traffic Rules
                            </button>
                            <button type="button" id="allowAllPresetBtn" class="btn btn-outline-secondary btn-sm">
                                Allow All Traffic
                            </button>
                        </div>
                        <div class="form-text mt-2">
                            Referrer detection is used strictly for analytics (missing Referer = <code>Unknown</code>). Eligible visitors always receive the same destination URL.
                        </div>
                    </form>
                </div>
            </section>
        </div>
    </div>

    <!-- Active Link Filter Banner (shown when inspecting a single link) -->
    <div id="activeLinkFilterBanner" class="alert alert-primary d-none align-items-center justify-content-between mb-4 shadow-sm">
        <div>
            <i class="bi bi-funnel-fill me-2"></i>
            Showing analytics for <strong id="activeFilterCampaignName"></strong>
            (<code id="activeFilterShortCode"></code>)
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-primary" id="openLinkModalFromBannerBtn">View Breakdown</button>
            <button type="button" class="btn btn-sm btn-primary" id="clearLinkFilterBtn">Show All Links</button>
        </div>
    </div>

    <!-- 3. Dashboard Summary Cards -->
    <section class="row g-3 mb-4" aria-label="Analytics Summary">
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card stat-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">Total Clicks</span>
                        <i class="bi bi-cursor-fill text-primary"></i>
                    </div>
                    <div class="fs-3 fw-bold" id="statTotalClicks">0</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card stat-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">Unique Visitors</span>
                        <i class="bi bi-people-fill text-info"></i>
                    </div>
                    <div class="fs-3 fw-bold" id="statUniqueVisitors">0</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card stat-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">Google Referrals</span>
                        <i class="bi bi-google text-success"></i>
                    </div>
                    <div class="fs-3 fw-bold text-success" id="statGoogleReferrals">0</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card stat-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">Other Referrals</span>
                        <i class="bi bi-share-fill text-warning"></i>
                    </div>
                    <div class="fs-3 fw-bold text-warning" id="statOtherReferrals">0</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card stat-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">Direct Traffic</span>
                        <i class="bi bi-arrow-right-circle-fill text-secondary"></i>
                    </div>
                    <div class="fs-3 fw-bold text-secondary" id="statDirectTraffic">0</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card stat-card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">Blocked Clicks</span>
                        <i class="bi bi-shield-x text-danger"></i>
                    </div>
                    <div class="fs-3 fw-bold text-danger" id="statBlockedClicks">0</div>
                </div>
            </div>
        </div>
    </section>

    <!-- 4. Short Link Management -->
    <section class="card shadow-sm border-0 mb-4">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-list-ul text-primary fs-5"></i>
                <h2 class="h6 mb-0 fw-semibold">Short Link Management</h2>
            </div>
            <span class="badge text-bg-light border"><span id="linksCountBadge">0</span> links</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small" id="linksTable">
                <thead class="table-light">
                    <tr>
                        <th>Campaign</th>
                        <th>Short URL</th>
                        <th>Destination URL</th>
                        <th class="text-center">Clicks</th>
                        <th class="text-center">Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody id="linksTableBody">
                    <tr><td colspan="6" class="text-center text-muted py-4">Loading short links...</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 5. Live-Updating Click History Table -->
    <section class="card shadow-sm border-0">
        <div class="card-header bg-white py-3">
            <div class="row g-2 align-items-center">
                <div class="col-lg-3 d-flex align-items-center gap-2">
                    <i class="bi bi-activity text-primary fs-5"></i>
                    <h2 class="h6 mb-0 fw-semibold">Live Click History</h2>
                    <span class="badge text-bg-light border" id="clicksTotalBadge">0</span>
                </div>
                <div class="col-lg-9">
                    <div class="row g-2 justify-content-lg-end">
                        <div class="col-sm-4 col-md-3">
                            <input type="search" class="form-control form-control-sm" id="clickSearchInput" placeholder="Search ID, IP hash, country, ref...">
                        </div>
                        <div class="col-sm-3 col-md-2">
                            <select class="form-select form-select-sm" id="dateRangeSelect">
                                <option value="all">All Time</option>
                                <option value="today">Today</option>
                                <option value="yesterday">Yesterday</option>
                                <option value="7d">Last 7 Days</option>
                                <option value="30d">Last 30 Days</option>
                                <option value="custom">Custom Range</option>
                            </select>
                        </div>
                        <div class="col-sm-5 col-md-4 d-none" id="customDateInputs">
                            <div class="input-group input-group-sm">
                                <input type="date" class="form-control" id="dateFromInput">
                                <span class="input-group-text">to</span>
                                <input type="date" class="form-control" id="dateToInput">
                            </div>
                        </div>
                        <div class="col-sm-2 col-md-2">
                            <select class="form-select form-select-sm" id="perPageSelect">
                                <option value="15" selected>15 / page</option>
                                <option value="25">25 / page</option>
                                <option value="50">50 / page</option>
                                <option value="100">100 / page</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small" id="clicksTable">
                <thead class="table-light">
                    <tr>
                        <th class="sortable" data-sort="click_id">Click ID <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="ip_address">IP Address <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="country">Country <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="referer">Referrer <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="traffic_source">Source <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="browser">Browser <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="device">Device <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="clicked_at">Timestamp <i class="bi bi-arrow-down-up text-muted"></i></th>
                        <th class="sortable" data-sort="click_status">Status <i class="bi bi-arrow-down-up text-muted"></i></th>
                    </tr>
                </thead>
                <tbody id="clicksTableBody">
                    <tr><td colspan="9" class="text-center text-muted py-4">Waiting for click data...</td></tr>
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
            <div class="small text-muted" id="paginationInfo">Page 1 of 1</div>
            <nav aria-label="Click history pagination">
                <ul class="pagination pagination-sm mb-0" id="paginationControls"></ul>
            </nav>
        </div>
    </section>

</main>

<!-- Individual Link Analytics Modal -->
<div class="modal fade" id="linkAnalyticsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="modalCampaignTitle">Link Analytics</h5>
                    <small class="text-muted" id="modalShortUrl"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="linkAnalyticsModalBody">
                <div class="text-center py-4 text-muted">Loading analytics...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-primary" id="modalFilterTableBtn">Filter Click History by This Link</button>
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Delete Short Link?</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small">
                Delete <strong id="deleteLinkName"></strong> and all recorded click history? This cannot be undone.
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-danger" id="confirmDeleteLinkBtn">Delete</button>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="assets/js/app.js"></script>
</body>
</html>
