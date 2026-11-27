<?php
if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

return [
    'host'     => '127.0.0.1',
    'port'     => 3306,
    'dbname'   => 'affiliate_tracker',
    'username' => 'root',
    'password' => '',
    'charset'  => 'utf8mb4',
];
