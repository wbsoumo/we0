<?php
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

function createPdoConnection(array $cfg): PDO
{
    $host = trim((string) ($cfg['host'] ?? '127.0.0.1'));
    $port = (int) ($cfg['port'] ?? 3306);
    if ($port <= 0 || $port > 65535) {
        $port = 3306;
    }
    $dbname = trim((string) ($cfg['dbname'] ?? ''));
    $username = (string) ($cfg['username'] ?? '');
    $password = (string) ($cfg['password'] ?? '');
    $charset = (string) ($cfg['charset'] ?? 'utf8mb4');

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbname, $charset);

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
}

function getDbConnection(): ?PDO
{
    static $pdo = null;
    static $attempted = false;

    if ($attempted) {
        return $pdo;
    }
    $attempted = true;

    $cfg = loadDatabaseConfig();
    if ($cfg === null) {
        return null;
    }

    try {
        $pdo = createPdoConnection($cfg);
        $hasTable = $pdo->query("SHOW TABLES LIKE '" . TBL_LINKS . "'")->fetchColumn();
        if ($hasTable === false) {
            ensureDatabaseSchema($pdo);
        }
        return $pdo;
    } catch (Throwable $e) {
        error_log('[AffiliateTracker] DB connection error: ' . $e->getMessage());
        $pdo = null;
        return null;
    }
}

function testDatabaseConnection(array $cfg, bool $createDbIfMissing = false): array
{
    $host = trim((string) ($cfg['host'] ?? ''));
    $port = (int) ($cfg['port'] ?? 3306);
    $dbname = trim((string) ($cfg['dbname'] ?? ''));
    $username = (string) ($cfg['username'] ?? '');
    $password = (string) ($cfg['password'] ?? '');

    if ($host === '' || $dbname === '' || $username === '') {
        return ['ok' => false, 'message' => 'Host, database name, and username are required.'];
    }

    if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $dbname)) {
        return ['ok' => false, 'message' => 'Invalid database name format.'];
    }

    $connCfg = [
        'host'     => $host,
        'port'     => $port > 0 ? $port : 3306,
        'dbname'   => $dbname,
        'username' => $username,
        'password' => $password,
        'charset'  => 'utf8mb4',
    ];

    try {
        // Connect directly to target DB first (required on cPanel where CREATE DATABASE is restricted)
        $pdo = createPdoConnection($connCfg);
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        return ['ok' => true, 'message' => 'Connected successfully (' . $version . ').', 'pdo' => $pdo];
    } catch (PDOException $e) {
        $driverErrCode = (int) ($e->errorInfo[1] ?? 0);
        if ($createDbIfMissing && $driverErrCode === 1049) {
            try {
                $serverDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port > 0 ? $port : 3306);
                $serverPdo = new PDO($serverDsn, $username, $password, [
                    PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT          => 5,
                ]);
                $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $pdo = createPdoConnection($connCfg);
                $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
                return ['ok' => true, 'message' => 'Connected successfully (' . $version . ').', 'pdo' => $pdo];
            } catch (Throwable $createErr) {
                error_log('[AffiliateTracker] DB create/connect failed: ' . $createErr->getMessage());
                return ['ok' => false, 'message' => 'Connection failed: ' . $createErr->getMessage()];
            }
        }
        error_log('[AffiliateTracker] DB test failed: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Connection failed: ' . $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[AffiliateTracker] DB test failed: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Connection failed: ' . $e->getMessage()];
    }
}

function ensureDatabaseSchema(PDO $pdo): void
{
    $schemaPath = APP_ROOT . '/database/schema.sql';
    if (!is_file($schemaPath)) {
        throw new RuntimeException('Schema file missing.');
    }
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        throw new RuntimeException('Unable to read schema file.');
    }

    // Strip SQL comments and run each statement safely
    $lines = preg_split('/\R/', $sql) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $cleanSql = implode("\n", $cleanLines);
    $statements = array_filter(array_map('trim', explode(';', $cleanSql)));

    foreach ($statements as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}
