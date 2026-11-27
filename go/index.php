<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

function renderNeutralPage(int $statusCode, string $title, string $message): never
{
    http_response_code($statusCode);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title>'
        . '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f8fafc;color:#1e293b;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;}'
        . '.card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;max-width:440px;width:100%;padding:32px;text-align:center;box-shadow:0 4px 20px rgba(15,23,42,.06);}'
        . 'h1{font-size:1.25rem;margin:0 0 8px;}p{color:#64748b;font-size:.95rem;margin:0;line-height:1.5;}</style>'
        . '</head><body><div class="card"><h1>' . e($title) . '</h1><p>' . e($message) . '</p></div></body></html>';
    exit;
}

// Extract short code from query param or /go/{code} path
$shortCode = trim((string) ($_GET['code'] ?? ''));
if ($shortCode === '') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    if (preg_match('#/go/([A-Za-z0-9_-]+)/?$#', $path, $m)) {
        $shortCode = $m[1];
    }
}

if ($shortCode === '' || !preg_match('/^[A-Za-z0-9_-]{2,32}$/', $shortCode)) {
    renderNeutralPage(404, 'Link Not Found', 'The requested tracking link is invalid or unavailable.');
}

$pdo = getDbConnection();
if ($pdo === null) {
    renderNeutralPage(503, 'Service Unavailable', 'Tracking service is not configured yet.');
}

$stmt = $pdo->prepare(
    'SELECT id, campaign_name, original_url, short_code, utm_source, utm_medium, utm_campaign, status
     FROM ' . TBL_LINKS . '
     WHERE short_code = ?
     LIMIT 1'
);
$stmt->execute([$shortCode]);
$link = $stmt->fetch();

if (!$link) {
    renderNeutralPage(404, 'Link Not Found', 'The requested tracking link does not exist.');
}

if (($link['status'] ?? '') !== 'active') {
    renderNeutralPage(410, 'Link Unavailable', 'This tracking link is currently paused or inactive.');
}

// Validate destination URL before doing anything
$urlCheck = validateAffiliateUrl((string) $link['original_url']);
if (!$urlCheck['ok']) {
    renderNeutralPage(400, 'Invalid Destination', 'The destination URL for this link is invalid.');
}

$rules = loadTrafficRules();
$trustedProxies = (array) ($rules['trusted_proxies'] ?? []);

$visitorIp = getVisitorIp($trustedProxies);
$ipHash = hashVisitorIp($visitorIp);
$geo = lookupGeoLocation($visitorIp, $trustedProxies);
$refInfo = analyzeReferer($_SERVER['HTTP_REFERER'] ?? null);
$uaInfo = parseUserAgent($_SERVER['HTTP_USER_AGENT'] ?? null);

$decision = evaluateTrafficRules(
    $pdo,
    (int) $link['id'],
    $visitorIp,
    $ipHash,
    $geo['country'],
    $uaInfo,
    $rules,
    $refInfo
);

$clickStatus = $decision['allowed'] ? 'Valid' : 'Blocked';
$clickId = 'clk_' . bin2hex(random_bytes(8));

try {
    $insert = $pdo->prepare(
        'INSERT INTO ' . TBL_CLICKS . '
         (tracking_link_id, click_id, ip_address_hash, country, city, referer, traffic_source, browser, operating_system, device, click_status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insert->execute([
        (int) $link['id'],
        $clickId,
        $ipHash,
        mb_substr((string) $geo['country'], 0, 100, 'UTF-8'),
        mb_substr((string) $geo['city'], 0, 100, 'UTF-8'),
        $refInfo['referer'],
        $refInfo['traffic_source'],
        $uaInfo['browser'],
        $uaInfo['operating_system'],
        $uaInfo['device'],
        $clickStatus,
    ]);
} catch (Throwable $e) {
    error_log('[AffiliateTracker] Failed to insert click: ' . $e->getMessage());
}

if (!$decision['allowed']) {
    renderNeutralPage(403, 'Access Restricted', 'Access to this link is restricted by the traffic policy.');
}

$appendUtms = !empty($rules['append_utm_links'][$shortCode]);
$destinationUrl = buildDestinationUrl($link, $appendUtms);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Location: ' . $destinationUrl, true, 302);
exit;
