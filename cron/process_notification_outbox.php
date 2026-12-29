<?php
declare(strict_types=1);

/**
 * cPanel Cron Worker for FCM HTTP v1 Notification Outbox:
 *   * * * * * /usr/local/bin/php /home/USER/public_html/cron/process_notification_outbox.php >/dev/null 2>&1
 */

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Database.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';
require_once dirname(__DIR__) . '/backend/engines/NotificationEngine.php';

try {
    if (!is_dir(STORAGE_LOGS_DIR)) {
        @mkdir(STORAGE_LOGS_DIR, 0750, true);
    }
    $lockFp = @fopen(STORAGE_LOGS_DIR . '/.cron_outbox.lock', 'c');
    if ($lockFp !== false && !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        @fclose($lockFp);
        echo "Skipped: previous outbox cron still running.\n";
        exit(0);
    }
    $result = NotificationEngine::processOutbox(250);
    if ($lockFp !== false) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    echo sprintf(
        "Outbox processed=%d sent=%d retried=%d failed=%d\n",
        $result['processed'],
        $result['sent'],
        $result['retried'],
        $result['failed']
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'Outbox cron error: ' . $e->getMessage() . "\n");
    exit(1);
}
