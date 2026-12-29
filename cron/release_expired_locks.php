<?php
declare(strict_types=1);

/**
 * Optional cPanel cron script:
 *   * * * * * /usr/local/bin/php /home/USER/public_html/cron/release_expired_locks.php >/dev/null 2>&1
 */

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Database.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';
require_once dirname(__DIR__) . '/backend/core/Validator.php';
require_once dirname(__DIR__) . '/backend/core/Response.php';
require_once dirname(__DIR__) . '/backend/engines/NotificationEngine.php';
require_once dirname(__DIR__) . '/backend/engines/QueueEngine.php';

try {
    if (!is_dir(STORAGE_LOGS_DIR)) {
        @mkdir(STORAGE_LOGS_DIR, 0750, true);
    }
    $lockFp = @fopen(STORAGE_LOGS_DIR . '/.cron_locks.lock', 'c');
    if ($lockFp !== false && !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        @fclose($lockFp);
        echo "Skipped: previous lock cron still running.\n";
        exit(0);
    }
    $pdo = Database::pdo();
    $released = QueueEngine::releaseExpiredLocks($pdo);
    $assigned = QueueEngine::autoAssignQueuedApplications();
    $closed = $pdo->exec('UPDATE campaigns SET status = "closed" WHERE status = "published" AND ends_at IS NOT NULL AND ends_at < NOW()');
    if ($lockFp !== false) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    echo sprintf("Released %d expired/disconnected locks; auto-assigned %d queued leads; closed %d ended campaigns.\n", $released, $assigned, (int) $closed);
} catch (Throwable $e) {
    fwrite(STDERR, 'Cron error: ' . $e->getMessage() . "\n");
    exit(1);
}
