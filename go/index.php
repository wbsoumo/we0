<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

function renderErrorCode(int $statusCode): never
{
    http_response_code($statusCode);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo (string) $statusCode;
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
    renderErrorCode(404);
}

$pdo = getDbConnection();
if ($pdo === null) {
    renderErrorCode(503);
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
    renderErrorCode(404);
}

if (($link['status'] ?? '') !== 'active') {
    renderErrorCode(410);
}

// Validate destination URL before doing anything
$urlCheck = validateAffiliateUrl((string) $link['original_url']);
if (!$urlCheck['ok']) {
    renderErrorCode(400);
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
    renderErrorCode(403);
}

$appendUtms = !empty($rules['append_utm_links'][$shortCode]);
$destinationUrl = buildDestinationUrl($link, $appendUtms);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Location: ' . $destinationUrl, true, 302);
exit;
