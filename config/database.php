<?php
if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

return [
    'host'     => getenv('DB_HOST') ?: 'localhost',
    'port'     => (int) (getenv('DB_PORT') ?: 3306),
    'dbname'   => getenv('DB_NAME') ?: 'helnovexaa_leadtriangle',
    'username' => getenv('DB_USER') ?: 'helnovexaa_leadtriangle',
    'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : 'Soumojit1234@',
    'charset'  => 'utf8mb4',
];
