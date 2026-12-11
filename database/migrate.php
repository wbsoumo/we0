<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Database.php';

function runDatabaseMigrations(PDO $pdo): array
{
    $schemaFile = __DIR__ . '/schema.sql';
    if (!is_file($schemaFile)) {
        throw new RuntimeException('Missing database/schema.sql');
    }

    $sql = file_get_contents($schemaFile);
    if ($sql === false) {
        throw new RuntimeException('Unable to read database/schema.sql');
    }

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

    $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['001_initial_schema']);
    return ['executed_statements' => $executed, 'version' => '001_initial_schema'];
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
