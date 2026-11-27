<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));

if ($action === '') {
    jsonResponse(['ok' => false, 'message' => 'Missing API action.'], 400);
}

// Enforce CSRF on all state-changing POST requests
if ($method === 'POST') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? null);
    if (!verifyCsrfToken(is_string($token) ? $token : null)) {
        jsonResponse(['ok' => false, 'message' => 'Invalid or expired CSRF token. Refresh the page and try again.'], 403);
    }
}

/**
 * Helper to require an active DB connection for data endpoints.
 */
function requireDb(): PDO
{
    $pdo = getDbConnection();
    if ($pdo === null) {
        jsonResponse([
            'ok' => false,
            'needs_db' => true,
            'message' => 'Database is not configured or cannot connect. Please configure Database Connection first.',
        ], 400);
    }
    return $pdo;
}

/**
 * Resolve DB payload from POST while preserving existing password if omitted for same saved connection.
 */
function extractDbPayload(): array
{
    $host = trim((string) ($_POST['host'] ?? '127.0.0.1'));
    $port = (int) ($_POST['port'] ?? 3306);
    $dbname = trim((string) ($_POST['dbname'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    $existing = loadDatabaseConfig();
    if ($password === '' && $existing !== null) {
        if (
            $existing['host'] === $host
            && $existing['dbname'] === $dbname
            && $existing['username'] === $username
        ) {
            $password = $existing['password'];
        }
    }

    return [
        'host'     => $host,
        'port'     => $port > 0 ? $port : 3306,
        'dbname'   => $dbname,
        'username' => $username,
        'password' => $password,
        'charset'  => 'utf8mb4',
    ];
}

function buildDateFilterSql(string $range, string $dateFrom, string $dateTo, array &$params): string
{
    switch ($range) {
        case 'today':
            return ' AND DATE(c.clicked_at) = CURDATE()';
        case 'yesterday':
            return ' AND DATE(c.clicked_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)';
        case '7d':
            return ' AND c.clicked_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
        case '30d':
            return ' AND c.clicked_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)';
        case 'custom':
            $clauses = '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
                $clauses .= ' AND c.clicked_at >= ?';
                $params[] = $dateFrom . ' 00:00:00';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                $clauses .= ' AND c.clicked_at <= ?';
                $params[] = $dateTo . ' 23:59:59';
            }
            return $clauses;
        case 'all':
        default:
            return '';
    }
}

try {
    switch ($action) {
        // ------------------------------------------------------------------
        // Database Configuration
        // ------------------------------------------------------------------
        case 'db_status':
            $cfg = loadDatabaseConfig();
            if ($cfg === null) {
                jsonResponse([
                    'ok'         => true,
                    'configured' => false,
                    'connected'  => false,
                    'config'     => [
                        'host'     => '127.0.0.1',
                        'port'     => 3306,
                        'dbname'   => 'affiliate_tracker',
                        'username' => '',
                        'has_password' => false,
                    ],
                    'message'    => 'Database connection not configured yet.',
                ]);
            }
            $pdo = getDbConnection();
            $connected = $pdo !== null;
            jsonResponse([
                'ok'         => true,
                'configured' => true,
                'connected'  => $connected,
                'config'     => [
                    'host'         => $cfg['host'],
                    'port'         => $cfg['port'],
                    'dbname'       => $cfg['dbname'],
                    'username'     => $cfg['username'],
                    'has_password' => $cfg['password'] !== '',
                ],
                'message'    => $connected ? 'Database connected.' : 'Saved configuration could not connect.',
            ]);

        case 'db_test':
            if ($method !== 'POST') {
                jsonResponse(['ok' => false, 'message' => 'POST required.'], 405);
            }
            $payload = extractDbPayload();
            $res = testDatabaseConnection($payload, false);
            jsonResponse(['ok' => $res['ok'], 'message' => $res['message']], $res['ok'] ? 200 : 400);

        case 'db_save':
            if ($method !== 'POST') {
                jsonResponse(['ok' => false, 'message' => 'POST required.'], 405);
            }
            $payload = extractDbPayload();
            $res = testDatabaseConnection($payload, true);
            if (!$res['ok']) {
                jsonResponse(['ok' => false, 'message' => $res['message']], 400);
            }
            /** @var PDO $pdo */
            $pdo = $res['pdo'];
            ensureDatabaseSchema($pdo);

            if (!writeProtectedPhpConfig(DB_CONFIG_FILE, $payload)) {
                jsonResponse(['ok' => false, 'message' => 'Failed to write server-side configuration file. Check directory permissions.'], 500);
            }
            if (!is_file(RULES_CONFIG_FILE)) {
                writeProtectedPhpConfig(RULES_CONFIG_FILE, getDefaultTrafficRules());
            }

            jsonResponse([
                'ok'      => true,
                'message' => 'Database connected, schema initialized, and credentials saved securely on server.',
                'config'  => [
                    'host'         => $payload['host'],
                    'port'         => $payload['port'],
                    'dbname'       => $payload['dbname'],
                    'username'     => $payload['username'],
                    'has_password' => $payload['password'] !== '',
                ],
            ]);

        // ------------------------------------------------------------------
        // Short Links Management
        // ------------------------------------------------------------------
        case 'links_list':
            $pdo = requireDb();
            $rules = loadTrafficRules();
            $baseUrl = getAppBaseUrl();
            $defaultOrigin = $rules['default_tracking_domain'] !== '' ? $rules['default_tracking_domain'] : $baseUrl;

            $sql = 'SELECT l.id, l.campaign_name, l.original_url, l.short_code,
                           l.utm_source, l.utm_medium, l.utm_campaign, l.status, l.created_at,
                           COUNT(c.id) AS total_clicks,
                           SUM(CASE WHEN c.click_status = "Valid" THEN 1 ELSE 0 END) AS valid_clicks,
                           SUM(CASE WHEN c.click_status = "Blocked" THEN 1 ELSE 0 END) AS blocked_clicks,
                           COUNT(DISTINCT c.ip_address_hash) AS unique_visitors
                    FROM ' . TBL_LINKS . ' l
                    LEFT JOIN ' . TBL_CLICKS . ' c ON c.tracking_link_id = l.id
                    GROUP BY l.id
                    ORDER BY l.created_at DESC, l.id DESC';
            $rows = $pdo->query($sql)->fetchAll();

            $links = [];
            foreach ($rows as $row) {
                $code = (string) $row['short_code'];
                $domain = (string) ($rules['link_domains'][$code] ?? $defaultOrigin);
                $links[] = [
                    'id'              => (int) $row['id'],
                    'campaign_name'   => (string) $row['campaign_name'],
                    'original_url'    => (string) $row['original_url'],
                    'short_code'      => $code,
                    'short_url'       => rtrim($domain, '/') . '/go/' . $code,
                    'local_test_url'  => rtrim($baseUrl, '/') . '/go/' . $code,
                    'utm_source'      => (string) ($row['utm_source'] ?? ''),
                    'utm_medium'      => (string) ($row['utm_medium'] ?? ''),
                    'utm_campaign'    => (string) ($row['utm_campaign'] ?? ''),
                    'append_utm'      => !empty($rules['append_utm_links'][$code]),
                    'status'          => (string) $row['status'],
                    'created_at'      => (string) $row['created_at'],
                    'total_clicks'    => (int) $row['total_clicks'],
                    'valid_clicks'    => (int) ($row['valid_clicks'] ?? 0),
                    'blocked_clicks'  => (int) ($row['blocked_clicks'] ?? 0),
                    'unique_visitors' => (int) ($row['unique_visitors'] ?? 0),
                ];
            }

            jsonResponse(['ok' => true, 'links' => $links]);

        case 'link_create':
            if ($method !== 'POST') {
                jsonResponse(['ok' => false, 'message' => 'POST required.'], 405);
            }
            $pdo = requireDb();

            $originalUrlRaw = (string) ($_POST['original_url'] ?? '');
            $urlCheck = validateAffiliateUrl($originalUrlRaw);
            if (!$urlCheck['ok']) {
                jsonResponse(['ok' => false, 'message' => $urlCheck['error']], 422);
            }

            $campaignName = sanitizeShortText($_POST['campaign_name'] ?? '', 150);
            if ($campaignName === '') {
                jsonResponse(['ok' => false, 'message' => 'Campaign Name is required.'], 422);
            }

            $utmSource = sanitizeShortText($_POST['utm_source'] ?? '', 100);
            $utmMedium = sanitizeShortText($_POST['utm_medium'] ?? '', 100);
            $utmCampaign = sanitizeShortText($_POST['utm_campaign'] ?? '', 150);
            $trackingDomain = normalizeTrackingDomain($_POST['tracking_domain'] ?? '');
            $appendUtm = !empty($_POST['append_utm']) && $_POST['append_utm'] !== '0' && $_POST['append_utm'] !== 'false';

            $shortCode = generateUniqueShortCode($pdo, 6);

            $stmt = $pdo->prepare(
                'INSERT INTO ' . TBL_LINKS . ' (campaign_name, original_url, short_code, utm_source, utm_medium, utm_campaign, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $campaignName,
                $urlCheck['url'],
                $shortCode,
                $utmSource !== '' ? $utmSource : null,
                $utmMedium !== '' ? $utmMedium : null,
                $utmCampaign !== '' ? $utmCampaign : null,
                'active',
            ]);

            $linkId = (int) $pdo->lastInsertId();

            $rules = loadTrafficRules();
            $rules['default_tracking_domain'] = $trackingDomain;
            $rules['link_domains'][$shortCode] = $trackingDomain;
            $rules['append_utm_links'][$shortCode] = $appendUtm;
            writeProtectedPhpConfig(RULES_CONFIG_FILE, $rules);

            jsonResponse([
                'ok'      => true,
                'message' => 'Short tracking link generated successfully.',
                'link'    => [
                    'id'             => $linkId,
                    'campaign_name'  => $campaignName,
                    'original_url'   => $urlCheck['url'],
                    'short_code'     => $shortCode,
                    'short_url'      => rtrim($trackingDomain, '/') . '/go/' . $shortCode,
                    'local_test_url' => rtrim(getAppBaseUrl(), '/') . '/go/' . $shortCode,
                    'utm_source'     => $utmSource,
                    'utm_medium'     => $utmMedium,
                    'utm_campaign'   => $utmCampaign,
                    'append_utm'     => $appendUtm,
                    'status'         => 'active',
                ],
            ], 201);

        case 'link_toggle':
            if ($method !== 'POST') {
                jsonResponse(['ok' => false, 'message' => 'POST required.'], 405);
            }
            $pdo = requireDb();
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                jsonResponse(['ok' => false, 'message' => 'Invalid link ID.'], 422);
            }

            $stmt = $pdo->prepare('SELECT id, status FROM ' . TBL_LINKS . ' WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonResponse(['ok' => false, 'message' => 'Link not found.'], 404);
            }

            $newStatus = $row['status'] === 'active' ? 'disabled' : 'active';
            $upd = $pdo->prepare('UPDATE ' . TBL_LINKS . ' SET status = ? WHERE id = ?');
            $upd->execute([$newStatus, $id]);

            jsonResponse([
                'ok'      => true,
                'status'  => $newStatus,
                'message' => $newStatus === 'active' ? 'Tracking link enabled.' : 'Tracking link disabled.',
            ]);

        case 'link_delete':
            if ($method !== 'POST') {
                jsonResponse(['ok' => false, 'message' => 'POST required.'], 405);
            }
            $pdo = requireDb();
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                jsonResponse(['ok' => false, 'message' => 'Invalid link ID.'], 422);
            }

            $stmt = $pdo->prepare('SELECT short_code FROM ' . TBL_LINKS . ' WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $shortCode = $stmt->fetchColumn();
            if ($shortCode === false) {
                jsonResponse(['ok' => false, 'message' => 'Link not found.'], 404);
            }

            $del = $pdo->prepare('DELETE FROM ' . TBL_LINKS . ' WHERE id = ?');
            $del->execute([$id]);

            $rules = loadTrafficRules();
            unset($rules['link_domains'][(string) $shortCode], $rules['append_utm_links'][(string) $shortCode]);
            writeProtectedPhpConfig(RULES_CONFIG_FILE, $rules);

            jsonResponse(['ok' => true, 'message' => 'Tracking link and its click history deleted.']);

        case 'link_analytics':
            $pdo = requireDb();
            $id = (int) ($_GET['id'] ?? 0);
            if ($id <= 0) {
                jsonResponse(['ok' => false, 'message' => 'Invalid link ID.'], 422);
            }

            $stmt = $pdo->prepare('SELECT * FROM ' . TBL_LINKS . ' WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $link = $stmt->fetch();
            if (!$link) {
                jsonResponse(['ok' => false, 'message' => 'Link not found.'], 404);
            }

            $sumStmt = $pdo->prepare(
                'SELECT COUNT(*) AS total_clicks,
                        COUNT(DISTINCT ip_address_hash) AS unique_visitors,
                        SUM(CASE WHEN click_status = "Valid" THEN 1 ELSE 0 END) AS valid_clicks,
                        SUM(CASE WHEN click_status = "Blocked" THEN 1 ELSE 0 END) AS blocked_clicks,
                        SUM(CASE WHEN traffic_source = "Google" THEN 1 ELSE 0 END) AS google_referrals,
                        SUM(CASE WHEN traffic_source = "Direct" THEN 1 ELSE 0 END) AS direct_traffic,
                        SUM(CASE WHEN traffic_source IN ("Facebook","Bing","Other") THEN 1 ELSE 0 END) AS other_referrals
                 FROM ' . TBL_CLICKS . '
                 WHERE tracking_link_id = ?'
            );
            $sumStmt->execute([$id]);
            $summary = $sumStmt->fetch() ?: [];

            $countriesStmt = $pdo->prepare(
                'SELECT country, COUNT(*) AS clicks
                 FROM ' . TBL_CLICKS . ' WHERE tracking_link_id = ?
                 GROUP BY country ORDER BY clicks DESC LIMIT 10'
            );
            $countriesStmt->execute([$id]);
            $countries = array_map(static function (array $r): array {
                return [
                    'code'   => (string) $r['country'],
                    'name'   => getCountryName((string) $r['country']),
                    'clicks' => (int) $r['clicks'],
                ];
            }, $countriesStmt->fetchAll());

            $sourcesStmt = $pdo->prepare(
                'SELECT traffic_source AS label, COUNT(*) AS clicks
                 FROM ' . TBL_CLICKS . ' WHERE tracking_link_id = ?
                 GROUP BY traffic_source ORDER BY clicks DESC'
            );
            $sourcesStmt->execute([$id]);

            $browsersStmt = $pdo->prepare(
                'SELECT browser AS label, COUNT(*) AS clicks
                 FROM ' . TBL_CLICKS . ' WHERE tracking_link_id = ?
                 GROUP BY browser ORDER BY clicks DESC LIMIT 8'
            );
            $browsersStmt->execute([$id]);

            $devicesStmt = $pdo->prepare(
                'SELECT device AS label, COUNT(*) AS clicks
                 FROM ' . TBL_CLICKS . ' WHERE tracking_link_id = ?
                 GROUP BY device ORDER BY clicks DESC'
            );
            $devicesStmt->execute([$id]);

            $osStmt = $pdo->prepare(
                'SELECT operating_system AS label, COUNT(*) AS clicks
                 FROM ' . TBL_CLICKS . ' WHERE tracking_link_id = ?
                 GROUP BY operating_system ORDER BY clicks DESC LIMIT 8'
            );
            $osStmt->execute([$id]);

            $rules = loadTrafficRules();
            $code = (string) $link['short_code'];
            $domain = (string) ($rules['link_domains'][$code] ?? ($rules['default_tracking_domain'] ?: getAppBaseUrl()));

            jsonResponse([
                'ok'   => true,
                'link' => [
                    'id'            => (int) $link['id'],
                    'campaign_name' => (string) $link['campaign_name'],
                    'original_url'  => (string) $link['original_url'],
                    'short_code'    => $code,
                    'short_url'     => rtrim($domain, '/') . '/go/' . $code,
                    'utm_source'    => (string) ($link['utm_source'] ?? ''),
                    'utm_medium'    => (string) ($link['utm_medium'] ?? ''),
                    'utm_campaign'  => (string) ($link['utm_campaign'] ?? ''),
                    'status'        => (string) $link['status'],
                    'created_at'    => (string) $link['created_at'],
                ],
                'summary' => [
                    'total_clicks'     => (int) ($summary['total_clicks'] ?? 0),
                    'unique_visitors'  => (int) ($summary['unique_visitors'] ?? 0),
                    'valid_clicks'     => (int) ($summary['valid_clicks'] ?? 0),
                    'blocked_clicks'   => (int) ($summary['blocked_clicks'] ?? 0),
                    'google_referrals' => (int) ($summary['google_referrals'] ?? 0),
                    'direct_traffic'   => (int) ($summary['direct_traffic'] ?? 0),
                    'other_referrals'  => (int) ($summary['other_referrals'] ?? 0),
                ],
                'breakdowns' => [
                    'countries' => $countries,
                    'sources'   => $sourcesStmt->fetchAll(),
                    'browsers'  => $browsersStmt->fetchAll(),
                    'devices'   => $devicesStmt->fetchAll(),
                    'os'        => $osStmt->fetchAll(),
                ],
            ]);

        // ------------------------------------------------------------------
        // Traffic Rules
        // ------------------------------------------------------------------
        case 'rules_get':
            $rules = loadTrafficRules();
            jsonResponse([
                'ok'        => true,
                'rules'     => [
                    'country_mode'          => $rules['country_mode'],
                    'source_mode'           => $rules['source_mode'],
                    'country_allowlist'     => $rules['country_allowlist'],
                    'country_blocklist'     => $rules['country_blocklist'],
                    'ip_whitelist'          => $rules['ip_whitelist'],
                    'ip_blacklist'          => $rules['ip_blacklist'],
                    'bot_filtering'         => (bool) $rules['bot_filtering'],
                    'duplicate_filtering'   => (bool) $rules['duplicate_filtering'],
                    'duplicate_window_sec'  => (int) $rules['duplicate_window_sec'],
                    'rate_limiting'         => (bool) $rules['rate_limiting'],
                    'rate_limit_max_clicks' => (int) $rules['rate_limit_max_clicks'],
                    'rate_limit_window_min' => (int) $rules['rate_limit_window_min'],
                    'trusted_proxies'       => $rules['trusted_proxies'],
                ],
                'countries' => getIsoCountries(),
            ]);

        case 'rules_save':
            if ($method !== 'POST') {
                jsonResponse(['ok' => false, 'message' => 'POST required.'], 405);
            }

            $countryMode = (string) ($_POST['country_mode'] ?? 'allow_all');
            if (!in_array($countryMode, ['allow_all', 'allowlist', 'blocklist'], true)) {
                $countryMode = 'allow_all';
            }

            $sourceMode = (string) ($_POST['source_mode'] ?? 'allow_all');
            if (!in_array($sourceMode, ['allow_all', 'google_or_gclid', 'google_only'], true)) {
                $sourceMode = 'allow_all';
            }

            $validCodes = getIsoCountries();
            $normalizeCountries = static function ($raw) use ($validCodes): array {
                $items = parseListInput($raw);
                $out = [];
                foreach ($items as $c) {
                    $code = strtoupper($c);
                    if (isset($validCodes[$code]) || $code === 'LOCAL' || $code === 'UNKNOWN') {
                        $out[] = $code;
                    }
                }
                return array_values(array_unique($out));
            };

            $normalizeIps = static function ($raw, string $label): array {
                $items = parseListInput($raw);
                foreach ($items as $ip) {
                    if (!validateIpOrCidr($ip)) {
                        jsonResponse(['ok' => false, 'message' => "Invalid {$label} entry: {$ip}"], 422);
                    }
                }
                return $items;
            };

            $rules = loadTrafficRules();
            $rules['country_mode'] = $countryMode;
            $rules['source_mode'] = $sourceMode;
            $rules['country_allowlist'] = $normalizeCountries($_POST['country_allowlist'] ?? []);
            $rules['country_blocklist'] = $normalizeCountries($_POST['country_blocklist'] ?? []);
            $rules['ip_whitelist'] = $normalizeIps($_POST['ip_whitelist'] ?? '', 'IP Whitelist');
            $rules['ip_blacklist'] = $normalizeIps($_POST['ip_blacklist'] ?? '', 'IP Blacklist');
            $rules['trusted_proxies'] = $normalizeIps($_POST['trusted_proxies'] ?? '', 'Trusted Proxy');

            $rules['bot_filtering'] = !empty($_POST['bot_filtering']) && $_POST['bot_filtering'] !== '0' && $_POST['bot_filtering'] !== 'false';
            $rules['duplicate_filtering'] = !empty($_POST['duplicate_filtering']) && $_POST['duplicate_filtering'] !== '0' && $_POST['duplicate_filtering'] !== 'false';
            $rules['duplicate_window_sec'] = max(5, min(86400, (int) ($_POST['duplicate_window_sec'] ?? 60)));
            $rules['rate_limiting'] = !empty($_POST['rate_limiting']) && $_POST['rate_limiting'] !== '0' && $_POST['rate_limiting'] !== 'false';
            $rules['rate_limit_max_clicks'] = max(1, min(10000, (int) ($_POST['rate_limit_max_clicks'] ?? 30)));
            $rules['rate_limit_window_min'] = max(1, min(1440, (int) ($_POST['rate_limit_window_min'] ?? 60)));

            if (!writeProtectedPhpConfig(RULES_CONFIG_FILE, $rules)) {
                jsonResponse(['ok' => false, 'message' => 'Unable to save traffic rules configuration.'], 500);
            }

            jsonResponse(['ok' => true, 'message' => 'Traffic rules saved successfully.']);

        // ------------------------------------------------------------------
        // Dashboard Summary & Live Click History Table
        // ------------------------------------------------------------------
        case 'dashboard_data':
            $pdo = requireDb();

            $linkId = (int) ($_GET['link_id'] ?? 0);
            $dateRange = (string) ($_GET['date_range'] ?? 'all');
            $dateFrom = trim((string) ($_GET['date_from'] ?? ''));
            $dateTo = trim((string) ($_GET['date_to'] ?? ''));
            $search = trim((string) ($_GET['search'] ?? ''));
            $sortBy = (string) ($_GET['sort_by'] ?? 'clicked_at');
            $sortDir = strtoupper((string) ($_GET['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $perPage = max(5, min(100, (int) ($_GET['per_page'] ?? 15)));
            $offset = ($page - 1) * $perPage;

            $sortMap = [
                'click_id'       => 'c.click_id',
                'ip_address'     => 'c.ip_address_hash',
                'country'        => 'c.country',
                'referer'        => 'c.referer',
                'traffic_source' => 'c.traffic_source',
                'browser'        => 'c.browser',
                'device'         => 'c.device',
                'clicked_at'     => 'c.clicked_at',
                'click_status'   => 'c.click_status',
            ];
            $orderExpr = $sortMap[$sortBy] ?? 'c.clicked_at';

            $baseWhere = ' WHERE 1=1';
            $baseParams = [];
            if ($linkId > 0) {
                $baseWhere .= ' AND c.tracking_link_id = ?';
                $baseParams[] = $linkId;
            }
            $baseWhere .= buildDateFilterSql($dateRange, $dateFrom, $dateTo, $baseParams);

            // Summary cards query
            $summarySql = 'SELECT COUNT(*) AS total_clicks,
                                  COUNT(DISTINCT c.ip_address_hash) AS unique_visitors,
                                  SUM(CASE WHEN c.traffic_source = "Google" THEN 1 ELSE 0 END) AS google_referrals,
                                  SUM(CASE WHEN c.traffic_source IN ("Facebook", "Bing", "Other") THEN 1 ELSE 0 END) AS other_referrals,
                                  SUM(CASE WHEN c.traffic_source = "Direct" THEN 1 ELSE 0 END) AS direct_traffic,
                                  SUM(CASE WHEN c.click_status = "Blocked" THEN 1 ELSE 0 END) AS blocked_clicks
                           FROM ' . TBL_CLICKS . ' c' . $baseWhere;
            $sumStmt = $pdo->prepare($summarySql);
            $sumStmt->execute($baseParams);
            $sumRow = $sumStmt->fetch() ?: [];

            // Search filter for table
            $tableWhere = $baseWhere;
            $tableParams = $baseParams;
            if ($search !== '') {
                $like = '%' . $search . '%';
                $tableWhere .= ' AND (
                    c.click_id LIKE ?
                    OR c.ip_address_hash LIKE ?
                    OR c.country LIKE ?
                    OR c.city LIKE ?
                    OR c.referer LIKE ?
                    OR c.traffic_source LIKE ?
                    OR c.browser LIKE ?
                    OR c.device LIKE ?
                    OR c.click_status LIKE ?
                    OR l.campaign_name LIKE ?
                    OR l.short_code LIKE ?
                )';
                for ($i = 0; $i < 11; $i++) {
                    $tableParams[] = $like;
                }
            }

            $countSql = 'SELECT COUNT(*)
                         FROM ' . TBL_CLICKS . ' c
                         INNER JOIN ' . TBL_LINKS . ' l ON l.id = c.tracking_link_id' . $tableWhere;
            $cntStmt = $pdo->prepare($countSql);
            $cntStmt->execute($tableParams);
            $totalRows = (int) $cntStmt->fetchColumn();

            $rowsSql = "SELECT c.id, c.tracking_link_id, c.click_id, c.ip_address_hash,
                               c.country, c.city, c.referer, c.traffic_source,
                               c.browser, c.operating_system, c.device, c.click_status, c.clicked_at,
                               l.campaign_name, l.short_code, l.utm_source, l.utm_medium, l.utm_campaign
                        FROM " . TBL_CLICKS . " c
                        INNER JOIN " . TBL_LINKS . " l ON l.id = c.tracking_link_id
                        {$tableWhere}
                        ORDER BY {$orderExpr} {$sortDir}, c.id {$sortDir}
                        LIMIT {$perPage} OFFSET {$offset}";
            $rowStmt = $pdo->prepare($rowsSql);
            $rowStmt->execute($tableParams);

            $clicks = [];
            foreach ($rowStmt->fetchAll() as $r) {
                $refRaw = (string) ($r['referer'] ?? 'Unknown');
                $refHost = 'Unknown';
                if ($refRaw !== '' && strtolower($refRaw) !== 'unknown') {
                    $parsedHost = parse_url($refRaw, PHP_URL_HOST);
                    $refHost = is_string($parsedHost) && $parsedHost !== '' ? strtolower($parsedHost) : $refRaw;
                }
                $hash = (string) $r['ip_address_hash'];
                $clicks[] = [
                    'id'               => (int) $r['id'],
                    'tracking_link_id' => (int) $r['tracking_link_id'],
                    'click_id'         => (string) $r['click_id'],
                    'ip_hash_short'    => substr($hash, 0, 12),
                    'ip_address_hash'  => $hash,
                    'country'          => (string) $r['country'],
                    'country_name'     => getCountryName((string) $r['country']),
                    'city'             => (string) $r['city'],
                    'referer'          => $refRaw,
                    'referring_host'   => $refHost,
                    'traffic_source'   => (string) $r['traffic_source'],
                    'browser'          => (string) $r['browser'],
                    'operating_system' => (string) $r['operating_system'],
                    'device'           => (string) $r['device'],
                    'click_status'     => (string) $r['click_status'],
                    'clicked_at'       => (string) $r['clicked_at'],
                    'campaign_name'    => (string) $r['campaign_name'],
                    'short_code'       => (string) $r['short_code'],
                    'utm_source'       => (string) ($r['utm_source'] ?? ''),
                    'utm_medium'       => (string) ($r['utm_medium'] ?? ''),
                    'utm_campaign'     => (string) ($r['utm_campaign'] ?? ''),
                ];
            }

            jsonResponse([
                'ok'      => true,
                'summary' => [
                    'total_clicks'     => (int) ($sumRow['total_clicks'] ?? 0),
                    'unique_visitors'  => (int) ($sumRow['unique_visitors'] ?? 0),
                    'google_referrals' => (int) ($sumRow['google_referrals'] ?? 0),
                    'other_referrals'  => (int) ($sumRow['other_referrals'] ?? 0),
                    'direct_traffic'   => (int) ($sumRow['direct_traffic'] ?? 0),
                    'blocked_clicks'   => (int) ($sumRow['blocked_clicks'] ?? 0),
                ],
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total_rows'  => $totalRows,
                    'total_pages' => max(1, (int) ceil($totalRows / $perPage)),
                ],
                'clicks' => $clicks,
            ]);

        default:
            jsonResponse(['ok' => false, 'message' => 'Unknown API action.'], 404);
    }
} catch (Throwable $e) {
    error_log('[AffiliateTracker] API Error: ' . $e->getMessage());
    jsonResponse(['ok' => false, 'message' => 'Server error occurred while processing request.'], 500);
}
