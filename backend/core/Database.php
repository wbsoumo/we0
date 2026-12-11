<?php
declare(strict_types=1);

class Database
{
    private static ?PDO $pdo = null;
    private static bool $schemaChecked = false;

    public static function connect(array $cfg): PDO
    {
        $host = trim((string) ($cfg['host'] ?? 'localhost'));
        $port = (int) ($cfg['port'] ?? 3306);
        $dbname = trim((string) ($cfg['dbname'] ?? ''));
        $username = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');
        $charset = (string) ($cfg['charset'] ?? 'utf8mb4');

        if ($dbname === '' || $username === '') {
            throw new RuntimeException('Database credentials are not configured in environment.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port > 0 ? $port : 3306, $dbname, $charset);
        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        self::$pdo = self::connect(getDbEnvConfig());

        if (!self::$schemaChecked) {
            self::$schemaChecked = true;
            $hasMigTable = self::$pdo->query("SHOW TABLES LIKE 'schema_migrations'")->fetchColumn();
            $needsMigration = $hasMigTable === false;
            if (!$needsMigration) {
                $chk = self::$pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
                $chk->execute(['003_campaign_visibility_chat']);
                $needsMigration = $chk->fetchColumn() === false;
            }
            if ($needsMigration) {
                require_once PLATFORM_ROOT . '/database/migrate.php';
                runDatabaseMigrations(self::$pdo);
            }
        }

        return self::$pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
        self::$schemaChecked = false;
    }

    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            $result = $callback($pdo);
            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
