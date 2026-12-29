<?php
declare(strict_types=1);

class Response
{
    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = '{"ok":false,"message":"JSON serialization error."}';
        }
        if (ob_get_level() === 0 && !headers_sent()) {
            header('Content-Length: ' . strlen($json));
        }
        echo $json;
        exit;
    }

    public static function success(array $data = [], string $message = 'OK', int $status = 200): never
    {
        self::json(array_merge(['ok' => true, 'message' => $message], $data), $status);
    }

    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::json(array_merge(['ok' => false, 'message' => $message], $extra), $status);
    }
}
