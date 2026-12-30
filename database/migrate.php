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
        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) {
                throw $e;
            }
        }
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
        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD {$definition}");
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1061) {
                throw $e;
            }
        }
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

    // Migration 005: Complete Workflow, Agent IDs, Granular Manager Permissions, Chat Attachments & Multi-OTP Requests
    $check005 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check005->execute(['005_complete_workflow']);
    if ($check005->fetchColumn() === false) {
        $m5File = __DIR__ . '/migrations/005_complete_workflow.sql';
        if (is_file($m5File)) {
            $m5Sql = file_get_contents($m5File);
            if ($m5Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m5Sql);
            }
        }

        ensureColumnExists($pdo, 'users', 'agent_code', 'VARCHAR(32) NULL DEFAULT NULL AFTER `role_id`');
        ensureIndexExists($pdo, 'users', 'uk_users_agent_code', 'UNIQUE KEY `uk_users_agent_code` (`agent_code`)');
        ensureColumnExists($pdo, 'users', 'max_active_leads', 'INT UNSIGNED NOT NULL DEFAULT 5 AFTER `availability_status`');
        ensureColumnExists($pdo, 'users', 'last_assigned_at', 'DATETIME NULL DEFAULT NULL AFTER `max_active_leads`');

        // Backfill deterministic Agent IDs (AGxxxx) for existing field agents missing agent_code
        $pdo->exec(
            "UPDATE users u
             INNER JOIN roles r ON r.id = u.role_id AND r.slug = 'field_agent'
             SET u.agent_code = CONCAT('AG', LPAD(u.id, 4, '0'))
             WHERE u.agent_code IS NULL OR u.agent_code = ''"
        );

        ensureColumnExists($pdo, 'campaigns', 'allow_direct_public', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `visibility`');

        $permCols = [
            'can_view_leads'          => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_verify_otp`',
            'can_view_customer'       => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_view_leads`',
            'can_view_docs'           => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_view_customer`',
            'can_chat'                => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_view_docs`',
            'can_request_otp'         => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_chat`',
            'can_mark_wrong_otp'      => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_request_otp`',
            'can_update_status'       => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_mark_wrong_otp`',
            'can_complete'            => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_update_status`',
            'can_push_admin_review'   => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_complete`',
            'can_direct_approve'      => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_push_admin_review`',
            'can_approve_with_credit' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_direct_approve`',
            'can_reject'              => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_approve_with_credit`',
            'can_hold'                => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `can_reject`',
        ];
        foreach ($permCols as $col => $def) {
            ensureColumnExists($pdo, 'campaign_managers', $col, $def);
        }

        // Convert applications.status to flexible VARCHAR(40) preserving all existing statuses
        $pdo->exec("ALTER TABLE `applications` MODIFY COLUMN `status` VARCHAR(40) NOT NULL DEFAULT 'New'");

        ensureColumnExists($pdo, 'application_notes', 'message_type', "ENUM('text','document','system','otp_event') NOT NULL DEFAULT 'text' AFTER `is_internal`");
        ensureColumnExists($pdo, 'application_notes', 'document_id', 'BIGINT UNSIGNED NULL DEFAULT NULL AFTER `note`');
        ensureColumnExists($pdo, 'application_notes', 'attachment_name', 'VARCHAR(255) NULL DEFAULT NULL AFTER `document_id`');
        ensureColumnExists($pdo, 'application_notes', 'attachment_mime', 'VARCHAR(100) NULL DEFAULT NULL AFTER `attachment_name`');
        ensureIndexExists($pdo, 'application_notes', 'idx_notes_doc', 'KEY `idx_notes_doc` (`document_id`)');

        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['005_complete_workflow']);
    }

    // Migration 006: Manager Expected Daily & Monthly Targets
    $check006 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check006->execute(['006_manager_targets']);
    if ($check006->fetchColumn() === false) {
        $m6File = __DIR__ . '/migrations/006_manager_targets.sql';
        if (is_file($m6File)) {
            $m6Sql = file_get_contents($m6File);
            if ($m6Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m6Sql);
            }
        }
        ensureColumnExists($pdo, 'users', 'daily_target', 'INT UNSIGNED NOT NULL DEFAULT 10 AFTER `max_active_leads`');
        ensureColumnExists($pdo, 'users', 'monthly_target', 'INT UNSIGNED NOT NULL DEFAULT 200 AFTER `daily_target`');
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['006_manager_targets']);
    }

    // Migration 007: Production Hardening (Per-User Notification Reads, Atomic Queue Seq, Payout Profiles)
    $check007 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check007->execute(['007_production_hardening']);
    if ($check007->fetchColumn() === false) {
        $m7File = __DIR__ . '/migrations/007_production_hardening.sql';
        if (is_file($m7File)) {
            $m7Sql = file_get_contents($m7File);
            if ($m7Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m7Sql);
            }
        }
        ensureColumnExists($pdo, 'campaigns', 'next_queue_seq', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `lock_ttl_seconds`');
        $pdo->exec(
            'UPDATE campaigns c
             LEFT JOIN (SELECT campaign_id, COALESCE(MAX(queue_number), 0) AS max_q FROM applications GROUP BY campaign_id) a
               ON a.campaign_id = c.id
             SET c.next_queue_seq = GREATEST(c.next_queue_seq, COALESCE(a.max_q, 0))'
        );
        // Ensure existing field_agent role includes campaigns.request_access cleanly
        $faStmt = $pdo->query('SELECT id, permissions_json FROM roles WHERE slug = "field_agent" LIMIT 1')->fetch();
        if ($faStmt) {
            $faPerms = json_decode((string) ($faStmt['permissions_json'] ?? '[]'), true) ?: [];
            if (in_array('campaigns.view_live', $faPerms, true) && !in_array('campaigns.request_access', $faPerms, true)) {
                $faPerms[] = 'campaigns.request_access';
                $pdo->prepare('UPDATE roles SET permissions_json = ? WHERE id = ?')
                    ->execute([json_encode(array_values($faPerms)), (int) $faStmt['id']]);
            }
        }
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['007_production_hardening']);
    }

    // Migration 008: Custom Notification Groups for Segmented FCM Messaging
    $check008 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check008->execute(['008_notification_groups']);
    if ($check008->fetchColumn() === false) {
        $m8File = __DIR__ . '/migrations/008_notification_groups.sql';
        if (is_file($m8File)) {
            $m8Sql = file_get_contents($m8File);
            if ($m8Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m8Sql);
            }
        }
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['008_notification_groups']);
    }

    // Migration 009: Rich Icon & Banner Images for Notifications
    $check009 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check009->execute(['009_notification_media']);
    if ($check009->fetchColumn() === false) {
        ensureColumnExists($pdo, 'notifications', 'icon_url', 'VARCHAR(512) NULL DEFAULT NULL AFTER `deep_link`');
        ensureColumnExists($pdo, 'notifications', 'image_url', 'VARCHAR(512) NULL DEFAULT NULL AFTER `icon_url`');
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['009_notification_media']);
    }

    // Migration 010: Admin Sent Notification Dispatches Log
    $check010 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check010->execute(['010_notification_dispatches']);
    if ($check010->fetchColumn() === false) {
        $m10File = __DIR__ . '/migrations/010_notification_dispatches.sql';
        if (is_file($m10File)) {
            $m10Sql = file_get_contents($m10File);
            if ($m10Sql !== false) {
                $totalExecuted += executeSqlStatements($pdo, $m10Sql);
            }
        }
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['010_notification_dispatches']);
    }

    // Migration 011: Session Actions, Agent Completion, Review Links & Structured 1-5 Survey Ratings
    $check011 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check011->execute(['011_application_reviews']);
    if ($check011->fetchColumn() === false) {
        ensureColumnExists($pdo, 'applications', 'session_action', 'VARCHAR(40) NULL DEFAULT NULL AFTER `status`');
        ensureColumnExists($pdo, 'applications', 'session_action_by', 'BIGINT UNSIGNED NULL DEFAULT NULL AFTER `session_action`');
        ensureColumnExists($pdo, 'applications', 'session_action_at', 'DATETIME NULL DEFAULT NULL AFTER `session_action_by`');
        ensureColumnExists($pdo, 'applications', 'agent_completed_at', 'DATETIME NULL DEFAULT NULL AFTER `completed_at`');
        ensureColumnExists($pdo, 'applications', 'review_token', 'VARCHAR(64) NULL DEFAULT NULL AFTER `agent_completed_at`');
        ensureIndexExists($pdo, 'applications', 'uk_app_review_token', 'UNIQUE KEY `uk_app_review_token` (`review_token`)');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `application_reviews` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `application_id` BIGINT UNSIGNED NOT NULL,
                `campaign_id` BIGINT UNSIGNED NOT NULL,
                `reviewer_id` BIGINT UNSIGNED NOT NULL,
                `reviewer_role` VARCHAR(32) NOT NULL DEFAULT \'field_agent\',
                `reviewee_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `overall_rating` TINYINT UNSIGNED NOT NULL,
                `q_behavior` TINYINT UNSIGNED NOT NULL,
                `q_professionalism` TINYINT UNSIGNED NOT NULL,
                `q_communication` TINYINT UNSIGNED NOT NULL,
                `q_speed` TINYINT UNSIGNED NOT NULL,
                `admin_message` TEXT NULL DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_review_app_reviewer` (`application_id`, `reviewer_id`),
                KEY `idx_reviews_reviewee` (`reviewee_id`, `overall_rating`),
                KEY `idx_reviews_campaign` (`campaign_id`, `created_at`),
                CONSTRAINT `fk_reviews_app` FOREIGN KEY (`application_id`) REFERENCES `applications` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_reviews_camp` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_reviews_reviewer` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_reviews_reviewee` FOREIGN KEY (`reviewee_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['011_application_reviews']);
    }

    // Migration 012: Manager Dispute Raising & Admin Re-Verify Workflow
    $check012 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check012->execute(['012_disputes_and_reverify']);
    if ($check012->fetchColumn() === false) {
        ensureColumnExists($pdo, 'applications', 'dispute_status', "ENUM('none','open','reverify','resolved') NOT NULL DEFAULT 'none' AFTER `review_token`");
        ensureColumnExists($pdo, 'applications', 'dispute_reason', 'VARCHAR(500) NULL DEFAULT NULL AFTER `dispute_status`');
        ensureColumnExists($pdo, 'applications', 'dispute_raised_by', 'BIGINT UNSIGNED NULL DEFAULT NULL AFTER `dispute_reason`');
        ensureColumnExists($pdo, 'applications', 'dispute_raised_at', 'DATETIME NULL DEFAULT NULL AFTER `dispute_raised_by`');
        ensureIndexExists($pdo, 'applications', 'idx_app_dispute', 'KEY `idx_app_dispute` (`dispute_status`, `updated_at`)');
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['012_disputes_and_reverify']);
    }

    // Migration 013: Manager Take Break Status & Daily Attendance Check-In / Check-Out
    $check013 = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
    $check013->execute(['013_manager_attendance_and_break']);
    if ($check013->fetchColumn() === false) {
        $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `availability_status` ENUM('online','busy','take_break','offline') NOT NULL DEFAULT 'offline'");
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `manager_attendance` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `work_date` DATE NOT NULL,
                `checked_in_at` DATETIME NOT NULL,
                `checked_out_at` DATETIME NULL DEFAULT NULL,
                `last_heartbeat_at` DATETIME NULL DEFAULT NULL,
                `total_active_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
                `check_in_ip` VARCHAR(45) NULL DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_mgr_att_user_date` (`user_id`, `work_date`),
                KEY `idx_mgr_att_date` (`work_date`, `checked_in_at`),
                CONSTRAINT `fk_mgr_att_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['013_manager_attendance_and_break']);
    }

    return ['executed_statements' => $totalExecuted, 'version' => '013_manager_attendance_and_break'];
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
