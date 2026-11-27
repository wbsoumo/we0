# Single-Page Affiliate Link Tracker

A lightweight, production-ready Core PHP 8+ and MySQL affiliate link tracking and traffic analytics application where every configuration, link management, traffic rule, and live analytics feature operates on **one single page** via AJAX.

## Features

- **Single-Page Bootstrap 5 + jQuery AJAX Dashboard** (`index.php`)
- **Secure Server-Side Database Setup**: Test and save MySQL credentials into a protected PHP config file (`config/database.php`) with automatic 2-table schema initialization (`we0_tracking_links`, `we0_tracking_clicks`) and zero credential exposure back to the browser.
- **Affiliate Link Generator**: Generates unique 6-character short codes (`/go/A8X92K`), preserves all original affiliate tracking parameters (`irclickid`, `irgwc`, `afsrc`, `PID`, etc.) verbatim, and optionally appends UTM parameters when supported by the affiliate program.
- **Server-Side Traffic Tracking** (`go/index.php`):
  - Unique `click_id`
  - HMAC-SHA256 privacy-conscious `ip_address_hash`
  - Geolocation (`country`, `city`) with optional local MaxMind GeoLite2 `.mmdb` support and cached lookup fallback
  - `HTTP_REFERER` capture (`Unknown` when missing) & classification (`Google`, `Facebook`, `Bing`, `Direct`, `Other`) without assuming Google Referer proves Google Ads
  - Browser, Operating System, and Device Type parsing
  - Uniform destination behavior for all eligible visitors
- **Traffic Rules & Protection** (`config/rules.php`):
  - Allow All Traffic / Country Allowlist / Country Blocklist
  - IP Whitelist & IP Blacklist (IPv4, IPv6, CIDR ranges)
  - Bot Filtering, Duplicate Click Filtering, and Rate Limiting
  - Trusted reverse-proxy handling (arbitrary `X-Forwarded-For` headers are never trusted)
- **Live-Updating Analytics**: Summary cards, short link management (copy, test, individual analytics modal, enable/disable, delete), and searchable, sortable, paginated click history table with date filters.

## Requirements

- PHP 8.2+ (with `pdo_mysql`, `json`, `mbstring`, `curl`, `openssl`)
- MySQL 8.0+ or MariaDB 10.6+
- Apache (with `mod_rewrite`) or Nginx, or PHP built-in server for local testing

## Directory Structure

```text
/
├── index.php                  # Single-page Bootstrap 5 + jQuery dashboard
├── api.php                    # CSRF-protected AJAX JSON endpoint
├── router.php                 # Router for `php -S` local development
├── .htaccess                  # Apache rewrite (/go/{code}) & directory protection
├── go/
│   └── index.php              # Redirect & click tracking endpoint
├── config/
│   ├── .htaccess              # Deny HTTP access
│   ├── index.php              # 403 guard
│   ├── database.sample.php    # Database config template
│   └── rules.sample.php       # Default traffic rules template
├── includes/
│   ├── bootstrap.php          # Session, CSRF, config loader, HMAC secret
│   ├── db.php                 # PDO factory & schema auto-initializer
│   ├── geo.php                # Trusted IP extraction, GeoIP, ISO country list
│   ├── traffic.php            # Referer classifier, UA parser, IP/CIDR & rule engine
│   └── validator.php          # URL validation, short-code generator, param preservation
├── database/
│   └── schema.sql             # Two-table MySQL schema (we0_tracking_links, we0_tracking_clicks)
├── data/                      # GeoIP cache & optional GeoLite2-*.mmdb files
└── assets/
    ├── css/app.css
    └── js/app.js
```

## Quick Start (Local Development)

1. Start PHP's built-in server from the project root:
   ```bash
   php -S 127.0.0.1:8080 router.php
   ```
2. Open `http://127.0.0.1:8080` in your browser.
3. Expand **Database Configuration**, enter your MySQL host, database name, username, and password, click **Test Connection**, then click **Save Connection**. The `tracking_links` and `tracking_clicks` tables will be created automatically.
4. Generate a short affiliate link, copy or test it, and watch the **Summary Cards** and **Live Click History** update in real time.

## Production Deployment

### Apache
Ensure `mod_rewrite` and `mod_headers` are enabled and `AllowOverride All` is set for the site's `DocumentRoot` so `.htaccess` routes `/go/{code}` to `go/index.php` and blocks direct access to `/config`, `/includes`, `/database`, and `/data`.

### Nginx
```nginx
location ~ ^/(config|includes|database|data)/ {
    deny all;
    return 403;
}

location ~ ^/go/([A-Za-z0-9_-]+)/?$ {
    rewrite ^/go/([A-Za-z0-9_-]+)/?$ /go/index.php?code=$1 last;
}
```

### Optional MaxMind GeoLite2
To use offline MaxMind geolocation instead of the cached IP lookup fallback:
1. Run `composer require geoip2/geoip2`
2. Place `GeoLite2-City.mmdb` or `GeoLite2-Country.mmdb` inside `data/`.
