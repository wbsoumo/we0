<?php
declare(strict_types=1);

class Database
{
    private const CURRENT_MIGRATION = '013_manager_attendance_and_break';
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
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);

        // Align MySQL session time_zone with PHP APP_TIMEZONE so NOW(), CURDATE(), and strtotime() match
        try {
            $offset = (new DateTimeImmutable('now'))->format('P');
            if (preg_match('/^[+-]\d{2}:\d{2}$/', $offset)) {
                $pdo->exec("SET time_zone = '{$offset}'");
            }
        } catch (Throwable) {
        }

        return $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        self::$pdo = self::connect(getDbEnvConfig());

        if (!self::$schemaChecked) {
            self::$schemaChecked = true;
            $sentinel = STORAGE_LOGS_DIR . '/.schema_' . self::CURRENT_MIGRATION . '.ok';
            if (!is_file($sentinel)) {
                try {
                    self::$pdo->query("SELECT GET_LOCK('pf_schema_migrate', 15)")->fetchColumn();
                    if (!is_file($sentinel)) {
                        $hasMigTable = self::$pdo->query("SHOW TABLES LIKE 'schema_migrations'")->fetchColumn();
                        $needsMigration = $hasMigTable === false;
                        if (!$needsMigration) {
                            $chk = self::$pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = ? LIMIT 1');
                            $chk->execute([self::CURRENT_MIGRATION]);
                            $needsMigration = $chk->fetchColumn() === false;
                        }
                        if ($needsMigration) {
                            require_once PLATFORM_ROOT . '/database/migrate.php';
                            runDatabaseMigrations(self::$pdo);
                        }
                        if (is_dir(STORAGE_LOGS_DIR) || @mkdir(STORAGE_LOGS_DIR, 0750, true)) {
                            @file_put_contents($sentinel, date('c'));
                        }
                    }
                } finally {
                    try {
                        self::$pdo->query("SELECT RELEASE_LOCK('pf_schema_migrate')")->fetchColumn();
                    } catch (Throwable) {
                    }
                }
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
        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }

        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $callback($pdo);
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                return $result;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                $isTransientRace = in_array($driverCode, [1020, 1213], true) || $sqlState === '40001';
                if ($isTransientRace && $attempt < $maxAttempts) {
                    usleep(random_int(15000, 45000));
                    continue;
                }
                throw $e;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        throw new RuntimeException('Transaction retry exhausted.');
    }
}
