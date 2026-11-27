<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

function ipInCidr(string $ip, string $cidr): bool
{
    if (!str_contains($cidr, '/')) {
        $ipBin = @inet_pton($ip);
        $ruleBin = @inet_pton($cidr);
        return $ipBin !== false && $ruleBin !== false && $ipBin === $ruleBin;
    }

    [$subnet, $prefixRaw] = explode('/', $cidr, 2);
    if (!ctype_digit($prefixRaw)) {
        return false;
    }
    $prefix = (int) $prefixRaw;

    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $maxBits = strlen($ipBin) * 8;
    if ($prefix < 0 || $prefix > $maxBits) {
        return false;
    }

    $fullBytes = intdiv($prefix, 8);
    $remBits = $prefix % 8;

    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
        return false;
    }

    if ($remBits > 0) {
        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        $ipByte = ord($ipBin[$fullBytes]);
        $subnetByte = ord($subnetBin[$fullBytes]);
        if (($ipByte & $mask) !== ($subnetByte & $mask)) {
            return false;
        }
    }

    return true;
}

function ipMatchesAnyRule(string $ip, array $rules): bool
{
    foreach ($rules as $rule) {
        $rule = trim((string) $rule);
        if ($rule !== '' && ipInCidr($ip, $rule)) {
            return true;
        }
    }
    return false;
}

/**
 * Classifies HTTP Referer server-side for analytics only.
 * Missing Referer is recorded as 'Unknown' and classified as 'Direct'.
 * Google Referer does not prove a Google Ads click and must never alter destination behavior.
 */
function analyzeReferer(?string $rawReferer): array
{
    $raw = trim((string) $rawReferer);
    if ($raw === '') {
        return [
            'referer'        => 'Unknown',
            'referring_host' => 'Unknown',
            'traffic_source' => 'Direct',
        ];
    }

    $raw = mb_substr($raw, 0, 2000, 'UTF-8');
    $host = parse_url($raw, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return [
            'referer'        => $raw,
            'referring_host' => 'Unknown',
            'traffic_source' => 'Other',
        ];
    }

    $hostLower = strtolower($host);
    $source = 'Other';

    if (
        preg_match('/(^|\.)google\.[a-z.]{2,}$/i', $hostLower)
        || str_ends_with($hostLower, 'googleadservices.com')
        || str_ends_with($hostLower, 'googlesyndication.com')
        || str_ends_with($hostLower, 'doubleclick.net')
        || $hostLower === 'syndicatedsearch.goog'
    ) {
        $source = 'Google';
    } elseif (
        $hostLower === 'facebook.com'
        || str_ends_with($hostLower, '.facebook.com')
        || $hostLower === 'fb.com'
        || str_ends_with($hostLower, '.fb.com')
        || $hostLower === 'instagram.com'
        || str_ends_with($hostLower, '.instagram.com')
    ) {
        $source = 'Facebook';
    } elseif (
        $hostLower === 'bing.com'
        || str_ends_with($hostLower, '.bing.com')
    ) {
        $source = 'Bing';
    }

    return [
        'referer'        => $raw,
        'referring_host' => $hostLower,
        'traffic_source' => $source,
    ];
}

function parseUserAgent(?string $ua): array
{
    $ua = trim((string) $ua);
    if ($ua === '') {
        return [
            'browser'          => 'Unknown',
            'operating_system' => 'Unknown',
            'device'           => 'Desktop',
            'is_bot'           => false,
        ];
    }

    $uaLower = strtolower($ua);

    // Detect automated crawlers / CLI scrapers (not ad verification bots like AdsBot-Google)
    $isAdVerifier = str_contains($uaLower, 'adsbot-google') || str_contains($uaLower, 'mediapartners-google');
    $isBot = !$isAdVerifier && (bool) preg_match(
        '/(bot\b|crawler|spider|slurp|scrapy|curl\/|wget\/|python-requests|python-urllib|go-http-client|httpclient|headlesschrome|phantomjs|selenium|puppeteer|playwright)/i',
        $ua
    );

    // Browser
    $browser = 'Other';
    if ($isBot) {
        $browser = 'Bot';
    } elseif (str_contains($uaLower, 'edg/') || str_contains($uaLower, 'edge/')) {
        $browser = 'Edge';
    } elseif (str_contains($uaLower, 'opr/') || str_contains($uaLower, 'opera')) {
        $browser = 'Opera';
    } elseif (str_contains($uaLower, 'chrome/') || str_contains($uaLower, 'crios/')) {
        $browser = 'Chrome';
    } elseif (str_contains($uaLower, 'firefox/') || str_contains($uaLower, 'fxios/')) {
        $browser = 'Firefox';
    } elseif (str_contains($uaLower, 'safari/')) {
        $browser = 'Safari';
    }

    // Operating System
    $os = 'Other';
    if (str_contains($uaLower, 'iphone') || str_contains($uaLower, 'ipad') || str_contains($uaLower, 'ipod')) {
        $os = 'iOS';
    } elseif (str_contains($uaLower, 'android')) {
        $os = 'Android';
    } elseif (str_contains($uaLower, 'windows')) {
        $os = 'Windows';
    } elseif (str_contains($uaLower, 'mac os x') || str_contains($uaLower, 'macintosh')) {
        $os = 'macOS';
    } elseif (str_contains($uaLower, 'linux') || str_contains($uaLower, 'x11')) {
        $os = 'Linux';
    }

    // Device
    $device = 'Desktop';
    if ($isBot) {
        $device = 'Bot';
    } elseif (preg_match('/(ipad|tablet|playbook|silk)|(android(?!.*mobi))/i', $ua)) {
        $device = 'Tablet';
    } elseif (preg_match('/(mobi|iphone|ipod|android.*mobile|windows phone|blackberry)/i', $ua)) {
        $device = 'Mobile';
    }

    return [
        'browser'          => $browser,
        'operating_system' => $os,
        'device'           => $device,
        'is_bot'           => $isBot,
    ];
}

function evaluateTrafficRules(
    PDO $pdo,
    int $linkId,
    string $visitorIp,
    string $ipHash,
    string $countryCode,
    array $uaInfo,
    array $rules,
    array $refInfo = []
): array {
    // 1. IP Whitelist always overrides blocks/filters
    if (!empty($rules['ip_whitelist']) && ipMatchesAnyRule($visitorIp, $rules['ip_whitelist'])) {
        return ['allowed' => true, 'reason' => 'IP Whitelisted'];
    }

    // 2. IP Blacklist
    if (!empty($rules['ip_blacklist']) && ipMatchesAnyRule($visitorIp, $rules['ip_blacklist'])) {
        return ['allowed' => false, 'reason' => 'IP Blacklisted'];
    }

    // 3. Bot Filtering
    if (!empty($rules['bot_filtering']) && !empty($uaInfo['is_bot'])) {
        return ['allowed' => false, 'reason' => 'Bot Traffic Filtered'];
    }

    // 4. Referrer / Source Policy
    $sourceMode = (string) ($rules['source_mode'] ?? 'allow_all');
    $trafficSource = (string) ($refInfo['traffic_source'] ?? 'Direct');
    if ($sourceMode === 'google_only' && $trafficSource !== 'Google') {
        return ['allowed' => false, 'reason' => 'Non-Google Referrer Blocked'];
    }
    if ($sourceMode === 'google_or_gclid') {
        $hasGoogleClickId = !empty($_GET['gclid']) || !empty($_GET['wbraid']) || !empty($_GET['gbraid']);
        if ($trafficSource !== 'Google' && !$hasGoogleClickId) {
            return ['allowed' => false, 'reason' => 'Non-Google Source Blocked'];
        }
    }

    // 4. Country Rules
    $countryMode = (string) ($rules['country_mode'] ?? 'allow_all');
    $countryUpper = strtoupper(trim($countryCode));

    if ($countryMode === 'allowlist') {
        $allowlist = array_map('strtoupper', (array) ($rules['country_allowlist'] ?? []));
        if ($allowlist !== [] && !in_array($countryUpper, $allowlist, true)) {
            return ['allowed' => false, 'reason' => 'Country Not in Allowlist'];
        }
    } elseif ($countryMode === 'blocklist') {
        $blocklist = array_map('strtoupper', (array) ($rules['country_blocklist'] ?? []));
        if ($blocklist !== [] && in_array($countryUpper, $blocklist, true)) {
            return ['allowed' => false, 'reason' => 'Country Blocked'];
        }
    }

    // 5. Duplicate Click Filtering
    if (!empty($rules['duplicate_filtering'])) {
        $windowSec = max(5, min(86400, (int) ($rules['duplicate_window_sec'] ?? 60)));
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM ' . TBL_CLICKS . '
             WHERE tracking_link_id = ? AND ip_address_hash = ?
             AND clicked_at >= (NOW() - INTERVAL ? SECOND)'
        );
        $stmt->execute([$linkId, $ipHash, $windowSec]);
        if ((int) $stmt->fetchColumn() > 0) {
            return ['allowed' => false, 'reason' => 'Duplicate Click Filtered'];
        }
    }

    // 6. Basic Rate Limiting
    if (!empty($rules['rate_limiting'])) {
        $maxClicks = max(1, min(10000, (int) ($rules['rate_limit_max_clicks'] ?? 30)));
        $windowMin = max(1, min(1440, (int) ($rules['rate_limit_window_min'] ?? 60)));
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM ' . TBL_CLICKS . '
             WHERE ip_address_hash = ?
             AND clicked_at >= (NOW() - INTERVAL ? MINUTE)'
        );
        $stmt->execute([$ipHash, $windowMin]);
        if ((int) $stmt->fetchColumn() >= $maxClicks) {
            return ['allowed' => false, 'reason' => 'Rate Limit Exceeded'];
        }
    }

    return ['allowed' => true, 'reason' => 'Valid'];
}
