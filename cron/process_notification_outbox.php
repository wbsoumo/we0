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
    $result = NotificationEngine::processOutbox(100);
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
