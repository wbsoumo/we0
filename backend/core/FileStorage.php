<?php
declare(strict_types=1);

class FileStorage
{
    private const ALLOWED_MIME = [
        'image/jpeg'      => 'jpg',
        'image/jpg'       => 'jpg',
        'image/pjpeg'     => 'jpg',
        'image/png'       => 'png',
        'image/x-png'     => 'png',
        'image/webp'      => 'webp',
        'image/heic'      => 'heic',
        'image/heif'      => 'heif',
        'application/pdf' => 'pdf',
        'application/x-pdf' => 'pdf',
    ];

    public static function storeUploadedDocument(array $file): array
    {
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            $errMsg = match ($errCode) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds server size limit.',
                UPLOAD_ERR_PARTIAL => 'File upload was interrupted before finishing. Please retry.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                UPLOAD_ERR_NO_TMP_DIR => 'Server missing temporary upload directory.',
                UPLOAD_ERR_CANT_WRITE => 'Server failed to save uploaded file.',
                default => 'File upload failed with code ' . $errCode,
            };
            throw new InvalidArgumentException($errMsg);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && !is_file($tmpPath))) {
            throw new InvalidArgumentException('Invalid uploaded file source.');
        }

        $maxMb = max(1, min(20, (int) (env('MAX_UPLOAD_MB', '10') ?: 10)));
        $maxBytes = $maxMb * 1024 * 1024;
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 && is_file($tmpPath)) {
            $size = (int) filesize($tmpPath);
        }
        if ($size <= 0 || $size > $maxBytes) {
            throw new InvalidArgumentException("File size must be between 1 byte and {$maxMb} MB.");
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = strtolower(trim((string) $finfo->file($tmpPath)));
        if (!isset(self::ALLOWED_MIME[$mime])) {
            // Android content providers sometimes upload valid JPG/PNG/WEBP/PDF as application/octet-stream
            $imgType = function_exists('exif_imagetype') ? @exif_imagetype($tmpPath) : false;
            if ($imgType === IMAGETYPE_JPEG) {
                $mime = 'image/jpeg';
            } elseif ($imgType === IMAGETYPE_PNG) {
                $mime = 'image/png';
            } elseif (defined('IMAGETYPE_WEBP') && $imgType === IMAGETYPE_WEBP) {
                $mime = 'image/webp';
            } else {
                $head = @file_get_contents($tmpPath, false, null, 0, 8);
                if (is_string($head) && str_starts_with($head, '%PDF-')) {
                    $mime = 'application/pdf';
                }
            }
        }
        if (!isset(self::ALLOWED_MIME[$mime])) {
            throw new InvalidArgumentException('Unsupported file type (' . ($mime ?: 'unknown') . '). Allowed: JPG, PNG, WEBP, PDF.');
        }
        if ($mime === 'image/jpg' || $mime === 'image/pjpeg') {
            $mime = 'image/jpeg';
        } elseif ($mime === 'image/x-png') {
            $mime = 'image/png';
        } elseif ($mime === 'application/x-pdf') {
            $mime = 'application/pdf';
        }

        $ext = self::ALLOWED_MIME[$mime];
        $subDir = date('Y/m');
        $targetDir = STORAGE_DOCS_DIR . '/' . $subDir;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0750, true);
        }

        $fileName = bin2hex(random_bytes(16)) . '.' . $ext;
        $relPath = $subDir . '/' . $fileName;
        $absPath = STORAGE_DOCS_DIR . '/' . $relPath;

        if (is_uploaded_file($tmpPath)) {
            if (!move_uploaded_file($tmpPath, $absPath)) {
                throw new RuntimeException('Failed to store uploaded document.');
            }
        } elseif (!rename($tmpPath, $absPath)) {
            throw new RuntimeException('Failed to move uploaded document.');
        }

        @chmod($absPath, 0640);

        return [
            'original_name' => Validator::cleanString((string) ($file['name'] ?? ('document.' . $ext)), 255),
            'stored_path'   => $relPath,
            'mime_type'     => $mime,
            'file_size'     => $size,
        ];
    }

    public static function stageUploadedDocument(int $userId, string $fieldKey, array $file): array
    {
        $stored = self::storeUploadedDocument($file);
        $stageDir = STORAGE_DOCS_DIR . '/.staged';
        if (!is_dir($stageDir)) {
            @mkdir($stageDir, 0750, true);
        }

        // Opportunistic cleanup of abandoned staged files older than 24 hours
        if (mt_rand(1, 20) === 1 && is_dir($stageDir)) {
            $cutoff = time() - 86400;
            foreach (glob($stageDir . '/*.json') ?: [] as $metaPath) {
                $mtime = @filemtime($metaPath);
                if ($mtime !== false && $mtime < $cutoff) {
                    $old = @json_decode((string) @file_get_contents($metaPath), true);
                    if (is_array($old) && !empty($old['stored_path'])) {
                        $oldAbs = STORAGE_DOCS_DIR . '/' . ltrim((string) $old['stored_path'], '/');
                        if (is_file($oldAbs)) {
                            @unlink($oldAbs);
                        }
                    }
                    @unlink($metaPath);
                }
            }
        }

        $token = bin2hex(random_bytes(24));
        $cleanKey = Validator::cleanString($fieldKey, 80);
        $meta = [
            'user_id'       => $userId,
            'field_key'     => $cleanKey,
            'original_name' => $stored['original_name'],
            'stored_path'   => $stored['stored_path'],
            'mime_type'     => $stored['mime_type'],
            'file_size'     => $stored['file_size'],
            'created_at'    => time(),
        ];
        @file_put_contents($stageDir . '/' . $token . '.json', json_encode($meta, JSON_UNESCAPED_UNICODE), LOCK_EX);

        return $stored + [
            'staged_token' => $token,
            'field_key'    => $cleanKey,
        ];
    }

    public static function resolveStagedDocument(int $userId, string $fieldKey, string $token): ?array
    {
        $cleanTok = strtolower(trim($token));
        if (!preg_match('/^[a-f0-9]{48}$/', $cleanTok)) {
            return null;
        }
        $metaPath = STORAGE_DOCS_DIR . '/.staged/' . $cleanTok . '.json';
        if (!is_file($metaPath)) {
            return null;
        }
        $meta = json_decode((string) @file_get_contents($metaPath), true);
        if (!is_array($meta)) {
            return null;
        }
        if ((int) ($meta['user_id'] ?? 0) !== $userId) {
            return null;
        }
        if ((time() - (int) ($meta['created_at'] ?? 0)) > 86400) {
            return null;
        }
        $metaField = (string) ($meta['field_key'] ?? '');
        if ($metaField !== '' && $metaField !== $fieldKey) {
            return null;
        }
        $rel = ltrim((string) ($meta['stored_path'] ?? ''), '/');
        if ($rel === '' || str_contains($rel, '..') || !is_file(STORAGE_DOCS_DIR . '/' . $rel)) {
            return null;
        }
        return [
            'original_name' => (string) ($meta['original_name'] ?? 'document'),
            'stored_path'   => $rel,
            'mime_type'     => (string) ($meta['mime_type'] ?? 'application/octet-stream'),
            'file_size'     => (int) ($meta['file_size'] ?? 0),
        ];
    }

    public static function releaseStagedTokens(array $tokens): void
    {
        foreach ($tokens as $tok) {
            $cleanTok = strtolower(trim((string) $tok));
            if (preg_match('/^[a-f0-9]{48}$/', $cleanTok)) {
                $metaPath = STORAGE_DOCS_DIR . '/.staged/' . $cleanTok . '.json';
                if (is_file($metaPath)) {
                    @unlink($metaPath);
                }
            }
        }
    }

    public static function storeBase64Document(string $base64Data, string $originalName = 'upload.jpg'): array
    {
        if (str_contains($base64Data, ',')) {
            [, $base64Data] = explode(',', $base64Data, 2);
        }
        $raw = base64_decode($base64Data, true);
        if ($raw === false || $raw === '') {
            throw new InvalidArgumentException('Invalid base64 document payload.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pf_doc_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to allocate temporary upload storage.');
        }
        file_put_contents($tmp, $raw);

        try {
            return self::storeUploadedDocument([
                'name'     => $originalName,
                'tmp_name' => $tmp,
                'size'     => strlen($raw),
                'error'    => UPLOAD_ERR_OK,
            ]);
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    private const ALLOWED_IMAGE_MIME = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    public static function storePublicNotificationImage(array $file): array
    {
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Image upload failed with code ' . $errCode);
        }

        $maxMb = max(1, min(10, (int) (env('MAX_UPLOAD_MB', '5') ?: 5)));
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxMb * 1024 * 1024) {
            throw new InvalidArgumentException("Notification image must be between 1 byte and {$maxMb} MB.");
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new InvalidArgumentException('Invalid uploaded image file.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        if (!isset(self::ALLOWED_IMAGE_MIME[$mime])) {
            throw new InvalidArgumentException('Unsupported image format. Allowed: JPG, PNG, WEBP.');
        }

        $ext = self::ALLOWED_IMAGE_MIME[$mime];
        $subDir = date('Y/m');
        $baseDir = PLATFORM_ROOT . '/assets/uploads/notifications/' . $subDir;
        if (!is_dir($baseDir)) {
            mkdir($baseDir, 0755, true);
        }

        $fileName = bin2hex(random_bytes(16)) . '.' . $ext;
        $relUrlPath = '/assets/uploads/notifications/' . $subDir . '/' . $fileName;
        $absPath = $baseDir . '/' . $fileName;

        if (is_uploaded_file($tmpPath)) {
            if (!move_uploaded_file($tmpPath, $absPath)) {
                throw new RuntimeException('Failed to store notification image.');
            }
        } elseif (!rename($tmpPath, $absPath)) {
            throw new RuntimeException('Failed to move notification image.');
        }
        @chmod($absPath, 0644);

        return [
            'original_name' => Validator::cleanString((string) ($file['name'] ?? ('notif.' . $ext)), 255),
            'url'           => getPlatformBaseUrl() . $relUrlPath,
            'relative_path' => $relUrlPath,
            'mime_type'     => $mime,
            'file_size'     => $size,
        ];
    }

    public static function streamDocument(array $doc): never
    {
        Security::closeSessionIfOpen();
        $rel = ltrim((string) ($doc['stored_path'] ?? ''), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            Response::error('Invalid document path.', 400);
        }
        $abs = STORAGE_DOCS_DIR . '/' . $rel;
        if (!is_file($abs)) {
            Response::error('Document file not found.', 404);
        }

        header('Content-Type: ' . (string) $doc['mime_type']);
        header('Content-Length: ' . (string) filesize($abs));
        header('Content-Disposition: inline; filename="' . str_replace('"', '', (string) $doc['original_name']) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=300');
        readfile($abs);
        exit;
    }
}
