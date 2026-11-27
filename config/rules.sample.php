<?php
if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

return [
    'mode'                   => 'allow_all', // 'allow_all' or 'enforce_rules'
    'country_allowlist'      => [],
    'country_blocklist'      => [],
    'ip_whitelist'           => [],
    'ip_blacklist'           => [],
    'bot_filtering'          => true,
    'duplicate_filtering'    => true,
    'duplicate_window_sec'   => 60,
    'rate_limiting'          => true,
    'rate_limit_max_clicks'  => 30,
    'rate_limit_window_min'  => 60,
    'trusted_proxies'        => [],
    'default_tracking_domain'=> '',
    'link_domains'           => [],
    'append_utm_links'       => [],
];
