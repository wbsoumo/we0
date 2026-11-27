<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

function validateAffiliateUrl(string $url): array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 4096) {
        return ['ok' => false, 'error' => 'Original Affiliate URL is required (max 4096 chars).'];
    }

    if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return ['ok' => false, 'error' => 'URL contains invalid control characters.'];
    }

    $parts = parse_url($url);
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        return ['ok' => false, 'error' => 'Please enter a valid http:// or https:// URL.'];
    }

    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return ['ok' => false, 'error' => 'Only http:// and https:// affiliate URLs are allowed.'];
    }

    $host = (string) $parts['host'];
    if (filter_var($host, FILTER_VALIDATE_IP) === false && !preg_match('/^(?:[a-zA-Z0-9-]+\.)+[a-zA-Z]{2,}$/', $host) && $host !== 'localhost') {
        return ['ok' => false, 'error' => 'Destination URL must contain a valid hostname.'];
    }

    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return ['ok' => false, 'error' => 'Invalid URL format.'];
    }

    return ['ok' => true, 'url' => $url];
}

function normalizeTrackingDomain(?string $domain): string
{
    $domain = trim((string) $domain);
    if ($domain === '') {
        return getAppBaseUrl();
    }
    if (!preg_match('#^https?://#i', $domain)) {
        $domain = 'https://' . $domain;
    }
    $parts = parse_url($domain);
    if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
        return getAppBaseUrl();
    }
    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return getAppBaseUrl();
    }
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
    return $scheme . '://' . $parts['host'] . $port . $path;
}

function sanitizeShortText(?string $value, int $maxLength = 150): string
{
    $value = trim((string) $value);
    $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
    if (mb_strlen($value, 'UTF-8') > $maxLength) {
        $value = mb_substr($value, 0, $maxLength, 'UTF-8');
    }
    return $value;
}

function generateUniqueShortCode(PDO $pdo, int $length = 6): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $maxIdx = strlen($alphabet) - 1;
    $stmt = $pdo->prepare('SELECT 1 FROM ' . TBL_LINKS . ' WHERE short_code = ? LIMIT 1');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $maxIdx)];
        }
        $stmt->execute([$code]);
        if ($stmt->fetchColumn() === false) {
            return $code;
        }
    }

    return strtoupper(bin2hex(random_bytes(5)));
}

/**
 * Preserves ALL original affiliate tracking parameters verbatim.
 * Appends UTM parameters only when enabled for the link and not already present in the destination URL.
 */
function buildDestinationUrl(array $link, bool $appendUtms = false): string
{
    $originalUrl = (string) ($link['original_url'] ?? '');
    if (!$appendUtms) {
        return $originalUrl;
    }

    $utms = [
        'utm_source'   => trim((string) ($link['utm_source'] ?? '')),
        'utm_medium'   => trim((string) ($link['utm_medium'] ?? '')),
        'utm_campaign' => trim((string) ($link['utm_campaign'] ?? '')),
    ];

    $utms = array_filter($utms, static fn(string $v): bool => $v !== '');
    if ($utms === []) {
        return $originalUrl;
    }

    $fragment = '';
    $hashPos = strpos($originalUrl, '#');
    $baseAndQuery = $originalUrl;
    if ($hashPos !== false) {
        $fragment = substr($originalUrl, $hashPos);
        $baseAndQuery = substr($originalUrl, 0, $hashPos);
    }

    $qPos = strpos($baseAndQuery, '?');
    $existingKeys = [];
    if ($qPos !== false) {
        $rawQuery = substr($baseAndQuery, $qPos + 1);
        parse_str($rawQuery, $parsed);
        foreach (array_keys($parsed) as $k) {
            $existingKeys[strtolower((string) $k)] = true;
        }
    }

    $toAppend = [];
    foreach ($utms as $key => $val) {
        if (!isset($existingKeys[strtolower($key)])) {
            $toAppend[$key] = $val;
        }
    }

    if ($toAppend === []) {
        return $originalUrl;
    }

    $extraQuery = http_build_query($toAppend, '', '&', PHP_QUERY_RFC3986);
    if ($qPos === false) {
        return $baseAndQuery . '?' . $extraQuery . $fragment;
    }

    $separator = str_ends_with($baseAndQuery, '?') || str_ends_with($baseAndQuery, '&') ? '' : '&';
    return $baseAndQuery . $separator . $extraQuery . $fragment;
}

function parseListInput($raw): array
{
    if (is_array($raw)) {
        $items = $raw;
    } else {
        $items = preg_split('/[\r\n,;]+/', (string) $raw) ?: [];
    }
    $clean = [];
    foreach ($items as $item) {
        $v = trim((string) $item);
        if ($v !== '') {
            $clean[] = $v;
        }
    }
    return array_values(array_unique($clean));
}

function validateIpOrCidr(string $entry): bool
{
    if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
        return true;
    }
    if (!str_contains($entry, '/')) {
        return false;
    }
    [$ip, $prefix] = explode('/', $entry, 2);
    if (!ctype_digit($prefix)) {
        return false;
    }
    $prefixInt = (int) $prefix;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        return $prefixInt >= 0 && $prefixInt <= 32;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        return $prefixInt >= 0 && $prefixInt <= 128;
    }
    return false;
}
