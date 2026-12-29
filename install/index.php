<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backend/config/env.php';
require_once dirname(__DIR__) . '/backend/core/Database.php';
require_once dirname(__DIR__) . '/backend/core/Security.php';
require_once dirname(__DIR__) . '/backend/core/Validator.php';
require_once dirname(__DIR__) . '/database/migrate.php';

$lockFile = __DIR__ . '/.installed';
if (is_file($lockFile)) {
    http_response_code(403);
    exit('Installer is locked. Remove install/.installed on the server only if re-installing.');
}

$existingDb = getDbEnvConfig();
$csrf = Security::getCsrfToken();
$message = '';
$error = '';
$requirements = [
    'PHP 8.2+'         => version_compare(PHP_VERSION, '8.2.0', '>='),
    'PDO MySQL'        => extension_loaded('pdo_mysql'),
    'Fileinfo'         => extension_loaded('fileinfo'),
    'OpenSSL'          => extension_loaded('openssl'),
    'Mbstring'         => extension_loaded('mbstring'),
    'cURL'             => extension_loaded('curl'),
    'JSON'             => extension_loaded('json'),
    'Storage Writable' => is_writable(STORAGE_DOCS_DIR) || is_writable(dirname(STORAGE_DOCS_DIR)),
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf($_POST['_csrf'] ?? null)) {
        $error = 'Invalid CSRF token.';
    } else {
        $host = trim((string) ($_POST['db_host'] ?? $existingDb['host']));
        $port = (int) ($_POST['db_port'] ?? $existingDb['port']);
        $name = trim((string) ($_POST['db_name'] ?? $existingDb['dbname']));
        $user = trim((string) ($_POST['db_user'] ?? $existingDb['username']));
        $pass = (string) ($_POST['db_pass'] ?? '');
        if ($pass === '' && $existingDb['dbname'] === $name && $existingDb['username'] === $user) {
            $pass = (string) $existingDb['password'];
        }
        $appUrl = rtrim(trim((string) ($_POST['app_url'] ?? getPlatformBaseUrl())), '/');

        $adminName = Validator::cleanString($_POST['admin_name'] ?? '', 120);
        $adminEmail = Validator::validateEmail($_POST['admin_email'] ?? '');
        $adminMobile = Validator::normalizeMobile((string) ($_POST['admin_mobile'] ?? ''));
        $adminPass = (string) ($_POST['admin_pass'] ?? '');

        if ($name === '' || $user === '' || $adminName === '' || $adminEmail === null || $adminMobile === null || strlen($adminPass) < 8) {
            $error = 'All database fields and Super Admin details (password min 8 chars) are required.';
        } else {
            try {
                $pdo = Database::connect([
                    'host'     => $host,
                    'port'     => $port,
                    'dbname'   => $name,
                    'username' => $user,
                    'password' => $pass,
                    'charset'  => 'utf8mb4',
                ]);
                runDatabaseMigrations($pdo);

                $appSecret = trim((string) env('APP_SECRET', ''));
                if (strlen($appSecret) < 32) {
                    $appSecret = bin2hex(random_bytes(32));
                }
                $appEnv = env('APP_ENV', 'production') ?: 'production';
                $sandbox = envBool('PROVIDER_SANDBOX_MODE', false) ? 'true' : 'false';
                $tz = env('APP_TIMEZONE', 'Asia/Kolkata') ?: 'Asia/Kolkata';

                $envBody = "APP_ENV=" . $appEnv . "\n"
                    . "APP_URL=" . $appUrl . "\n"
                    . "APP_SECRET=" . $appSecret . "\n"
                    . "APP_TIMEZONE=" . $tz . "\n\n"
                    . "DB_HOST=" . $host . "\n"
                    . "DB_PORT=" . $port . "\n"
                    . "DB_NAME=" . $name . "\n"
                    . "DB_USER=" . $user . "\n"
                    . "DB_PASS=" . $pass . "\n"
                    . "DB_CHARSET=utf8mb4\n\n"
                    . "DEFAULT_LOCK_TTL_SECONDS=300\n"
                    . "POLL_INTERVAL_SECONDS=3\n"
                    . "PROVIDER_API_BASE_URL=\n"
                    . "PROVIDER_API_KEY=\n"
                    . "PROVIDER_SANDBOX_MODE=" . $sandbox . "\n"
                    . "MAX_UPLOAD_MB=5\n";

                if (file_put_contents(ENV_FILE_PATH, $envBody, LOCK_EX) === false) {
                    throw new RuntimeException('Unable to write .env file in project root.');
                }
                @chmod(ENV_FILE_PATH, 0600);

                $hash = password_hash($adminPass, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    'INSERT INTO users (role_id, full_name, email, mobile, password_hash, status)
                     VALUES (1, ?, ?, ?, ?, "active")
                     ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), password_hash = VALUES(password_hash), role_id = 1, status = "active"'
                );
                $stmt->execute([$adminName, $adminEmail, $adminMobile, $hash]);

                file_put_contents($lockFile, 'Installed on ' . gmdate('c'));
                $message = 'Installation completed! Database migrated, .env saved, and installer locked.';
            } catch (Throwable $e) {
                $error = 'Installation failed: ' . $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PulseFlow Platform Installer</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="../shared/css/saas.css">
</head>
<body class="saas-bg py-5">
<div class="container" style="max-width:780px;">
    <div class="card card-outline card-primary">
        <div class="card-header">
            <h1 class="card-title"><i class="fas fa-cogs text-primary mr-1"></i>PulseFlow Platform Installer</h1>
        </div>
        <div class="card-body p-4">
            <p class="text-muted small mb-4">Configure database credentials in <code>.env</code>, migrate MySQL schema, and create the Super Admin account.</p>

            <div class="row mb-3">
                <?php foreach ($requirements as $label => $ok): ?>
                    <div class="col-6 col-md-4 mb-2">
                        <div class="pf-inset-card p-2 d-flex justify-content-between align-items-center small">
                            <span><?= Security::e($label) ?></span>
                            <span class="badge <?= $ok ? 'badge-success' : 'badge-danger' ?>"><?= $ok ? 'OK' : 'Missing' ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger small"><?= Security::e($error) ?></div>
            <?php endif; ?>
            <?php if ($message !== ''): ?>
                <div class="alert alert-success small">
                    <?= Security::e($message) ?>
                    <div class="mt-2 d-flex flex-wrap gap-2">
                        <a href="../admin/" class="btn btn-sm btn-gradient-primary">Open Super Admin Portal</a>
                        <a href="../manager/" class="btn btn-sm btn-outline-primary">Open Manager Portal</a>
                    </div>
                </div>
            <?php else: ?>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?= Security::e($csrf) ?>">
                    <h2 class="h6 font-weight-bold mb-3">Database Configuration</h2>
                    <div class="row mb-3">
                        <div class="col-md-4 mb-2"><label class="small font-weight-bold">DB Host</label><input class="form-control form-control-sm" name="db_host" value="<?= Security::e($existingDb['host']) ?>" required></div>
                        <div class="col-md-2 mb-2"><label class="small font-weight-bold">Port</label><input class="form-control form-control-sm" type="number" name="db_port" value="<?= (int) $existingDb['port'] ?>" required></div>
                        <div class="col-md-6 mb-2"><label class="small font-weight-bold">App URL</label><input class="form-control form-control-sm" name="app_url" value="<?= Security::e(getPlatformBaseUrl()) ?>" required></div>
                        <div class="col-md-4 mb-2"><label class="small font-weight-bold">Database Name</label><input class="form-control form-control-sm" name="db_name" value="<?= Security::e($existingDb['dbname']) ?>" required></div>
                        <div class="col-md-4 mb-2"><label class="small font-weight-bold">DB Username</label><input class="form-control form-control-sm" name="db_user" value="<?= Security::e($existingDb['username']) ?>" required></div>
                        <div class="col-md-4 mb-2"><label class="small font-weight-bold">DB Password</label><input class="form-control form-control-sm" type="password" name="db_pass" placeholder="<?= $existingDb['password'] !== '' ? '•••••••• (saved)' : '' ?>"></div>
                    </div>
                    <h2 class="h6 font-weight-bold mb-3">Super Admin Account</h2>
                    <div class="row mb-4">
                        <div class="col-md-6 mb-2"><label class="small font-weight-bold">Full Name</label><input class="form-control form-control-sm" name="admin_name" required></div>
                        <div class="col-md-6 mb-2"><label class="small font-weight-bold">Mobile Number</label><input class="form-control form-control-sm" name="admin_mobile" placeholder="10-15 digits" required></div>
                        <div class="col-md-6 mb-2"><label class="small font-weight-bold">Email</label><input class="form-control form-control-sm" type="email" name="admin_email" required></div>
                        <div class="col-md-6 mb-2"><label class="small font-weight-bold">Password (min 8 chars)</label><input class="form-control form-control-sm" type="password" name="admin_pass" minlength="8" required></div>
                    </div>
                    <button class="btn btn-gradient-primary btn-block py-2" type="submit">Run Migration &amp; Complete Setup</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js" crossorigin="anonymous"></script>
</body>
</html>
