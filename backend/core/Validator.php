<?php
declare(strict_types=1);

class Validator
{
    private const FORBIDDEN_FIELD_KEYS = [
        'upi_pin', 'card_pin', 'atm_pin', 'pin', 'cvv', 'cvc',
        'bank_password', 'netbanking_password', 'mpin', 'tpin',
        'card_number', 'debit_card_pin', 'credit_card_pin', 'otp_secret',
    ];

    public static function cleanString(?string $value, int $maxLength = 255): string
    {
        $str = trim((string) $value);
        $str = preg_replace('/[\x00-\x1F\x7F]/u', '', $str) ?? '';
        if (mb_strlen($str, 'UTF-8') > $maxLength) {
            $str = mb_substr($str, 0, $maxLength, 'UTF-8');
        }
        return $str;
    }

    public static function normalizeMobile(string $mobile): ?string
    {
        $cleaned = preg_replace('/[\s\-().]/', '', trim($mobile)) ?? '';
        if (!preg_match('/^\+?[0-9]{10,15}$/', $cleaned)) {
            return null;
        }
        return $cleaned;
    }

    public static function validateEmail(?string $email): ?string
    {
        $email = trim((string) $email);
        if ($email === '') {
            return null;
        }
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? strtolower($email) : null;
    }

    public static function isSafeFieldKey(string $key): bool
    {
        $lower = strtolower(trim($key));
        if (!preg_match('/^[a-z][a-z0-9_]{1,60}$/', $lower)) {
            return false;
        }
        foreach (self::FORBIDDEN_FIELD_KEYS as $forbidden) {
            if ($lower === $forbidden || str_contains($lower, $forbidden)) {
                return false;
            }
        }
        return true;
    }

    public static function slugify(string $text): string
    {
        $slug = strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        return $slug !== '' ? substr($slug, 0, 120) : 'campaign';
    }
}
