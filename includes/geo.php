<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

function getIsoCountries(): array
{
    return [
        'AF' => 'Afghanistan', 'AL' => 'Albania', 'DZ' => 'Algeria', 'AS' => 'American Samoa',
        'AD' => 'Andorra', 'AO' => 'Angola', 'AI' => 'Anguilla', 'AQ' => 'Antarctica',
        'AG' => 'Antigua and Barbuda', 'AR' => 'Argentina', 'AM' => 'Armenia', 'AW' => 'Aruba',
        'AU' => 'Australia', 'AT' => 'Austria', 'AZ' => 'Azerbaijan', 'BS' => 'Bahamas',
        'BH' => 'Bahrain', 'BD' => 'Bangladesh', 'BB' => 'Barbados', 'BY' => 'Belarus',
        'BE' => 'Belgium', 'BZ' => 'Belize', 'BJ' => 'Benin', 'BM' => 'Bermuda',
        'BT' => 'Bhutan', 'BO' => 'Bolivia', 'BA' => 'Bosnia and Herzegovina', 'BW' => 'Botswana',
        'BR' => 'Brazil', 'IO' => 'British Indian Ocean Territory', 'BN' => 'Brunei', 'BG' => 'Bulgaria',
        'BF' => 'Burkina Faso', 'BI' => 'Burundi', 'KH' => 'Cambodia', 'CM' => 'Cameroon',
        'CA' => 'Canada', 'CV' => 'Cape Verde', 'KY' => 'Cayman Islands', 'CF' => 'Central African Republic',
        'TD' => 'Chad', 'CL' => 'Chile', 'CN' => 'China', 'CO' => 'Colombia',
        'KM' => 'Comoros', 'CG' => 'Congo', 'CD' => 'Congo (DRC)', 'CR' => 'Costa Rica',
        'CI' => "Cote d'Ivoire", 'HR' => 'Croatia', 'CU' => 'Cuba', 'CY' => 'Cyprus',
        'CZ' => 'Czechia', 'DK' => 'Denmark', 'DJ' => 'Djibouti', 'DM' => 'Dominica',
        'DO' => 'Dominican Republic', 'EC' => 'Ecuador', 'EG' => 'Egypt', 'SV' => 'El Salvador',
        'GQ' => 'Equatorial Guinea', 'ER' => 'Eritrea', 'EE' => 'Estonia', 'SZ' => 'Eswatini',
        'ET' => 'Ethiopia', 'FJ' => 'Fiji', 'FI' => 'Finland', 'FR' => 'France',
        'GA' => 'Gabon', 'GM' => 'Gambia', 'GE' => 'Georgia', 'DE' => 'Germany',
        'GH' => 'Ghana', 'GI' => 'Gibraltar', 'GR' => 'Greece', 'GL' => 'Greenland',
        'GD' => 'Grenada', 'GU' => 'Guam', 'GT' => 'Guatemala', 'GN' => 'Guinea',
        'GW' => 'Guinea-Bissau', 'GY' => 'Guyana', 'HT' => 'Haiti', 'HN' => 'Honduras',
        'HK' => 'Hong Kong', 'HU' => 'Hungary', 'IS' => 'Iceland', 'IN' => 'India',
        'ID' => 'Indonesia', 'IR' => 'Iran', 'IQ' => 'Iraq', 'IE' => 'Ireland',
        'IL' => 'Israel', 'IT' => 'Italy', 'JM' => 'Jamaica', 'JP' => 'Japan',
        'JO' => 'Jordan', 'KZ' => 'Kazakhstan', 'KE' => 'Kenya', 'KI' => 'Kiribati',
        'KP' => 'North Korea', 'KR' => 'South Korea', 'KW' => 'Kuwait', 'KG' => 'Kyrgyzstan',
        'LA' => 'Laos', 'LV' => 'Latvia', 'LB' => 'Lebanon', 'LS' => 'Lesotho',
        'LR' => 'Liberia', 'LY' => 'Libya', 'LI' => 'Liechtenstein', 'LT' => 'Lithuania',
        'LU' => 'Luxembourg', 'MO' => 'Macao', 'MG' => 'Madagascar', 'MW' => 'Malawi',
        'MY' => 'Malaysia', 'MV' => 'Maldives', 'ML' => 'Mali', 'MT' => 'Malta',
        'MH' => 'Marshall Islands', 'MR' => 'Mauritania', 'MU' => 'Mauritius', 'MX' => 'Mexico',
        'FM' => 'Micronesia', 'MD' => 'Moldova', 'MC' => 'Monaco', 'MN' => 'Mongolia',
        'ME' => 'Montenegro', 'MA' => 'Morocco', 'MZ' => 'Mozambique', 'MM' => 'Myanmar',
        'NA' => 'Namibia', 'NR' => 'Nauru', 'NP' => 'Nepal', 'NL' => 'Netherlands',
        'NZ' => 'New Zealand', 'NI' => 'Nicaragua', 'NE' => 'Niger', 'NG' => 'Nigeria',
        'MK' => 'North Macedonia', 'NO' => 'Norway', 'OM' => 'Oman', 'PK' => 'Pakistan',
        'PW' => 'Palau', 'PS' => 'Palestine', 'PA' => 'Panama', 'PG' => 'Papua New Guinea',
        'PY' => 'Paraguay', 'PE' => 'Peru', 'PH' => 'Philippines', 'PL' => 'Poland',
        'PT' => 'Portugal', 'PR' => 'Puerto Rico', 'QA' => 'Qatar', 'RO' => 'Romania',
        'RU' => 'Russia', 'RW' => 'Rwanda', 'KN' => 'Saint Kitts and Nevis', 'LC' => 'Saint Lucia',
        'VC' => 'Saint Vincent and the Grenadines', 'WS' => 'Samoa', 'SM' => 'San Marino',
        'ST' => 'Sao Tome and Principe', 'SA' => 'Saudi Arabia', 'SN' => 'Senegal', 'RS' => 'Serbia',
        'SC' => 'Seychelles', 'SL' => 'Sierra Leone', 'SG' => 'Singapore', 'SK' => 'Slovakia',
        'SI' => 'Slovenia', 'SB' => 'Solomon Islands', 'SO' => 'Somalia', 'ZA' => 'South Africa',
        'SS' => 'South Sudan', 'ES' => 'Spain', 'LK' => 'Sri Lanka', 'SD' => 'Sudan',
        'SR' => 'Suriname', 'SE' => 'Sweden', 'CH' => 'Switzerland', 'SY' => 'Syria',
        'TW' => 'Taiwan', 'TJ' => 'Tajikistan', 'TZ' => 'Tanzania', 'TH' => 'Thailand',
        'TL' => 'Timor-Leste', 'TG' => 'Togo', 'TO' => 'Tonga', 'TT' => 'Trinidad and Tobago',
        'TN' => 'Tunisia', 'TR' => 'Turkey', 'TM' => 'Turkmenistan', 'TV' => 'Tuvalu',
        'UG' => 'Uganda', 'UA' => 'Ukraine', 'AE' => 'United Arab Emirates', 'GB' => 'United Kingdom',
        'US' => 'United States', 'UY' => 'Uruguay', 'UZ' => 'Uzbekistan', 'VU' => 'Vanuatu',
        'VA' => 'Vatican City', 'VE' => 'Venezuela', 'VN' => 'Vietnam', 'YE' => 'Yemen',
        'ZM' => 'Zambia', 'ZW' => 'Zimbabwe',
    ];
}

function getCountryName(string $code): string
{
    $code = strtoupper(trim($code));
    if ($code === '' || $code === 'UNKNOWN' || $code === 'XX') {
        return 'Unknown';
    }
    if ($code === 'LOCAL') {
        return 'Local / Private';
    }
    $countries = getIsoCountries();
    return $countries[$code] ?? $code;
}

/**
 * Extracts real visitor IP using REMOTE_ADDR.
 * Only inspects forwarding headers when REMOTE_ADDR matches a configured trusted proxy.
 */
function getVisitorIp(array $trustedProxies = []): string
{
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
        return '127.0.0.1';
    }

    if ($trustedProxies !== [] && ipMatchesAnyRule($remoteAddr, $trustedProxies)) {
        $candidates = [
            $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
            $_SERVER['HTTP_X_REAL_IP'] ?? '',
        ];
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
            // Walk backwards skipping trusted proxies
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                $candidate = $parts[$i];
                if (filter_var($candidate, FILTER_VALIDATE_IP) !== false && !ipMatchesAnyRule($candidate, $trustedProxies)) {
                    return $candidate;
                }
            }
        }
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }
    }

    return $remoteAddr;
}

function isPrivateOrReservedIp(string $ip): bool
{
    return filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === false;
}

function lookupGeoLocation(string $ip, array $trustedProxies = []): array
{
    $fallback = ['country' => 'Unknown', 'city' => 'Unknown'];

    if (isPrivateOrReservedIp($ip)) {
        return ['country' => 'Local', 'city' => 'Localhost'];
    }

    // Check trusted proxy country header if behind Cloudflare / trusted proxy
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($trustedProxies !== [] && ipMatchesAnyRule($remoteAddr, $trustedProxies)) {
        $cfCountry = strtoupper(trim((string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $cfCountry) && $cfCountry !== 'XX' && $cfCountry !== 'T1') {
            return ['country' => $cfCountry, 'city' => 'Unknown'];
        }
    }

    // Optional MaxMind GeoLite2 DB if user installed GeoIp2 Reader + MMDB file
    $mmdbCity = DATA_DIR . '/GeoLite2-City.mmdb';
    $mmdbCountry = DATA_DIR . '/GeoLite2-Country.mmdb';
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
        if (class_exists('GeoIp2\\Database\\Reader')) {
            try {
                if (is_file($mmdbCity)) {
                    $reader = new \GeoIp2\Database\Reader($mmdbCity);
                    $record = $reader->city($ip);
                    return [
                        'country' => $record->country->isoCode ?: 'Unknown',
                        'city'    => $record->city->name ?: 'Unknown',
                    ];
                }
                if (is_file($mmdbCountry)) {
                    $reader = new \GeoIp2\Database\Reader($mmdbCountry);
                    $record = $reader->country($ip);
                    return [
                        'country' => $record->country->isoCode ?: 'Unknown',
                        'city'    => 'Unknown',
                    ];
                }
            } catch (Throwable $e) {
                // Fall through to cached lookup
            }
        }
    }

    // Local JSON cache for fast repeat lookups
    ensureDirectory(DATA_DIR);
    $cacheFile = DATA_DIR . '/geo_cache.json';
    $cache = [];
    if (is_file($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        $decoded = $raw !== false ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $cache = $decoded;
        }
    }

    $cacheKey = hash('sha256', $ip);
    $now = time();
    if (isset($cache[$cacheKey]) && ($now - (int) ($cache[$cacheKey]['ts'] ?? 0)) < 86400) {
        return [
            'country' => (string) ($cache[$cacheKey]['country'] ?? 'Unknown'),
            'city'    => (string) ($cache[$cacheKey]['city'] ?? 'Unknown'),
        ];
    }

    // Lightweight public GeoIP lookup with strict short timeout (never blocks redirect long)
    $result = $fallback;
    if (function_exists('curl_init')) {
        $ch = curl_init('https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country_code,city');
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS     => 1200,
                CURLOPT_CONNECTTIMEOUT_MS => 800,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_USERAGENT      => 'AffiliateLinkTracker/1.0',
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($code === 200 && is_string($body)) {
                $data = json_decode($body, true);
                if (is_array($data) && !empty($data['success'])) {
                    $countryCode = strtoupper(trim((string) ($data['country_code'] ?? '')));
                    $cityName = trim((string) ($data['city'] ?? ''));
                    $result = [
                        'country' => preg_match('/^[A-Z]{2}$/', $countryCode) ? $countryCode : 'Unknown',
                        'city'    => $cityName !== '' ? mb_substr($cityName, 0, 90, 'UTF-8') : 'Unknown',
                    ];
                }
            }
        }
    }

    // Cap cache size to 2000 entries
    if (count($cache) > 2000) {
        $cache = array_slice($cache, -1000, null, true);
    }
    $cache[$cacheKey] = [
        'country' => $result['country'],
        'city'    => $result['city'],
        'ts'      => $now,
    ];
    @file_put_contents($cacheFile, json_encode($cache), LOCK_EX);

    return $result;
}
