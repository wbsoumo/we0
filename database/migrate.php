<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Database.php';

function executeSqlStatements(PDO $pdo, string $sql): int
{
    $lines = preg_split('/\R/', $sql) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        $trim = trim($line);
        if ($trim === '' || str_starts_with($trim, '--')) {
            continue;
        }
        $clean[] = $line;
    }

    $statements = array_filter(array_map('trim', explode(';', implode("\n", $clean))));
    $executed = 0;
    foreach ($statements as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
            $executed++;
        }
    }
    return $executed;
}

function ensureColumnExists(PDO $pdo, string $table, string $column, string $definition): void
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $stmt->execute([$table, $column]);
    if ($stmt->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function ensureIndexExists(PDO $pdo, string $table, string $indexName, string $definition): void
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1'
    );
    $stmt->execute([$table, $indexName]);
    if ($stmt->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE `{$table}` ADD {$definition}");
    }
}

function runDatabaseMigrations(PDO $pdo): array
{
    $totalExecuted = 0;

    // Migration 001: Base Schema
    $schemaFile = __DIR__ . '/schema.sql';
    if (!is_file($schemaFile)) {
        throw new RuntimeException('Missing database/schema.sql');
    }
    $hasUsers = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
    if ($hasUsers === false) {
        $sql = file_get_contents($schemaFile);
        if ($sql === false) {
            throw new RuntimeException('Unable to read database/schema.sql');
        }
        $totalExecuted += executeSqlStatements($pdo, $sql);
    }
    $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['001_initial_schema']);

    // Migration 002: Queue Priority, Manager Presence/Heartbeat, Lock Versioning, FCM v1 Outbox & Rate Limits
    $check002 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check002->execute(['002_queue_fcm_security']);
    if ($check002->fetchColumn() === false) {
        $m2File = __DIR__ . '/migrations/002_queue_fcm_security.sql';
        if (is_file($m2File)) {
            $m2Sql = file_get_contents($m2File);
            if ($m2Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m2Sql);
            }
        }

        ensureColumnExists($pdo, 'users', 'availability_status', "ENUM('online','busy','offline') NOT NULL DEFAULT 'offline' AFTER `status`");
        ensureColumnExists($pdo, 'users', 'last_heartbeat_at', "DATETIME NULL DEFAULT NULL AFTER `availability_status`");

        ensureColumnExists($pdo, 'campaigns', 'priority_weight', "TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `lock_ttl_seconds`");

        ensureColumnExists($pdo, 'applications', 'priority', "TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `queue_number`");
        ensureColumnExists($pdo, 'applications', 'lock_version', "INT UNSIGNED NOT NULL DEFAULT 0 AFTER `lock_expires_at`");
        ensureColumnExists($pdo, 'applications', 'assigned_at', "DATETIME NULL DEFAULT NULL AFTER `lock_version`");

        ensureColumnExists($pdo, 'notifications', 'deep_link', "VARCHAR(160) NULL DEFAULT NULL AFTER `entity_id`");

        ensureIndexExists($pdo, 'applications', 'idx_app_priority_fifo', 'KEY `idx_app_priority_fifo` (`status`, `priority`, `queue_number`, `id`)');
        ensureIndexExists($pdo, 'users', 'idx_users_availability', 'KEY `idx_users_availability` (`role_id`, `availability_status`, `last_heartbeat_at`)');

        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['002_queue_fcm_security']);
    }

    // Migration 003: Campaign Visibility (public/need_approval/private) & Agent Access Requests
    $check003 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check003->execute(['003_campaign_visibility_chat']);
    if ($check003->fetchColumn() === false) {
        $m3File = __DIR__ . '/migrations/003_campaign_visibility_chat.sql';
        if (is_file($m3File)) {
            $m3Sql = file_get_contents($m3File);
            if ($m3Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m3Sql);
            }
        }
        ensureColumnExists($pdo, 'campaigns', 'visibility', "ENUM('public','need_approval','private') NOT NULL DEFAULT 'public' AFTER `status`");
        ensureIndexExists($pdo, 'campaigns', 'idx_campaigns_visibility', 'KEY `idx_campaigns_visibility` (`visibility`, `status`)');
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['003_campaign_visibility_chat']);
    }

    // Migration 004: WhatsApp-style Chat Read Receipts (delivered_at, read_at, read_by)
    $check004 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check004->execute(['004_chat_read_receipts']);
    if ($check004->fetchColumn() === false) {
        ensureColumnExists($pdo, 'application_notes', 'delivered_at', 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP AFTER `note`');
        ensureColumnExists($pdo, 'application_notes', 'read_at', 'DATETIME NULL DEFAULT NULL AFTER `delivered_at`');
        ensureColumnExists($pdo, 'application_notes', 'read_by', 'BIGINT UNSIGNED NULL DEFAULT NULL AFTER `read_at`');
        ensureIndexExists($pdo, 'application_notes', 'idx_notes_unread', 'KEY `idx_notes_unread` (`application_id`, `is_internal`, `read_at`)');
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['004_chat_read_receipts']);
    }

    return ['executed_statements' => $totalExecuted, 'version' => '004_chat_read_receipts'];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $pdo = Database::pdo();
        $res = runDatabaseMigrations($pdo);
        echo "Migrations applied cleanly ({$res['executed_statements']} statements, version {$res['version']}).\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "Migration error: " . $e->getMessage() . "\n");
        exit(1);
    }
}
