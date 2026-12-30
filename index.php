<?php
declare(strict_types=1);

require_once __DIR__ . '/backend/config/env.php';
require_once __DIR__ . '/backend/core/Security.php';

$installed = is_file(__DIR__ . '/install/.installed') || is_file(ENV_FILE_PATH);
$apkRelPath = '/build-output/pulseflow-agent-release.apk';
$apkAbsPath = __DIR__ . $apkRelPath;
$apkExists = is_file($apkAbsPath);
$apkSizeMb = $apkExists ? number_format(filesize($apkAbsPath) / (1024 * 1024), 1) : null;
$basePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
if ($basePath === '.' || $basePath === '/') {
    $basePath = '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PulseFlow • Campaign Operations Platform</title>
    <link rel="icon" type="image/png" href="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css?v=<?= (int) @filemtime(__DIR__ . '/shared/css/saas.css') ?>">
</head>
<body class="saas-bg d-flex align-items-center py-5" style="min-height:100vh;">
<div class="container" style="max-width: 1020px;">
    <div class="text-center mb-5">
        <div class="mb-3">
            <img src="<?= Security::e($basePath) ?>/assets/img/logo-pulseflow.png" alt="PulseFlow Logo" width="52" height="52" class="rounded mb-2">
        </div>
        <div class="pf-live-pill mb-3">
            <span class="pf-live-dot"></span>
            <span>PulseFlow Operations Suite</span>
        </div>
        <h1 class="font-weight-bold mb-2" style="font-size:2rem;letter-spacing:-0.03em;color:#0f172a;">Unified Campaign &amp; Lead Processing</h1>
        <p class="text-secondary small mx-auto mb-0" style="max-width: 520px;">
            Real-time queue routing, verified KYC &amp; OTP workflows, and atomic commission payouts across Admin, Manager, and Field Agent apps.
        </p>
    </div>

    <?php if (!$installed): ?>
        <div class="card card-outline card-primary mb-4">
            <div class="card-body text-center p-4">
                <h2 class="h6 font-weight-bold mb-2">Initial Setup Required</h2>
                <a href="<?= Security::e($basePath) ?>/install/" class="btn btn-gradient-primary px-4">Open Platform Installer</a>
            </div>
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-4 mb-3">
            <div class="card card-outline card-primary h-100 mb-0">
                <div class="card-body d-flex flex-column justify-content-between p-4">
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <img src="<?= Security::e($basePath) ?>/assets/img/icon-admin-portal.png" alt="Super Admin" width="42" height="42">
                            <span class="badge badge-status pf-pill-indigo">Web Console</span>
                        </div>
                        <h2 class="h5 font-weight-bold mb-3">Super Admin Portal</h2>
                        <ul class="list-unstyled small text-secondary mb-4">
                            <li class="mb-2"><i class="fas fa-check-circle text-primary mr-2"></i>Dynamic Campaign Builder</li>
                            <li class="mb-2"><i class="fas fa-check-circle text-primary mr-2"></i>13-Permission Manager RBAC</li>
                            <li><i class="fas fa-check-circle text-primary mr-2"></i>Approvals &amp; Wallet Ledger</li>
                        </ul>
                    </div>
                    <a href="<?= Security::e($basePath) ?>/admin/" class="btn btn-gradient-primary btn-block py-2">
                        Open Admin Portal <i class="fas fa-arrow-right ml-1"></i>
                    </a>
                </div>
            </div>
        </div>

        <div class="col-md-4 mb-3">
            <div class="card card-outline card-info h-100 mb-0">
                <div class="card-body d-flex flex-column justify-content-between p-4">
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <img src="<?= Security::e($basePath) ?>/assets/img/icon-manager-portal.png" alt="Backend Manager" width="42" height="42">
                            <span class="badge badge-status pf-pill-sky">Live Queue</span>
                        </div>
                        <h2 class="h5 font-weight-bold mb-3">Backend Manager Portal</h2>
                        <ul class="list-unstyled small text-secondary mb-4">
                            <li class="mb-2"><i class="fas fa-check-circle text-primary mr-2"></i>Atomic Least-Loaded Queue</li>
                            <li class="mb-2"><i class="fas fa-check-circle text-primary mr-2"></i>Live Agent Chat &amp; Docs</li>
                            <li><i class="fas fa-check-circle text-primary mr-2"></i>Restricted OTP Console</li>
                        </ul>
                    </div>
                    <a href="<?= Security::e($basePath) ?>/manager/" class="btn btn-gradient-primary btn-block py-2">
                        Open Manager Portal <i class="fas fa-arrow-right ml-1"></i>
                    </a>
                </div>
            </div>
        </div>

        <div class="col-md-4 mb-3">
            <div class="card card-outline card-success h-100 mb-0">
                <div class="card-body d-flex flex-column justify-content-between p-4">
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <img src="<?= Security::e($basePath) ?>/assets/img/icon-android-app.png" alt="Field Agent Android App" width="42" height="42">
                            <span class="badge badge-status pf-pill-green">Android App</span>
                        </div>
                        <h2 class="h5 font-weight-bold mb-3">Field Agent App</h2>
                        <ul class="list-unstyled small text-secondary mb-4">
                            <li class="mb-2"><i class="fas fa-check-circle text-success mr-2"></i>OTP Login via Agent ID</li>
                            <li class="mb-2"><i class="fas fa-check-circle text-success mr-2"></i>Live Queue &amp; Agent Chat</li>
                            <li><i class="fas fa-check-circle text-success mr-2"></i>KYC Uploads &amp; Wallet</li>
                        </ul>
                    </div>
                    <?php if ($apkExists): ?>
                        <a href="<?= Security::e($basePath . $apkRelPath) ?>" download="pulseflow-agent-release.apk" class="btn btn-gradient-emerald btn-block py-2">
                            <i class="fab fa-android mr-1"></i>Download APK (<?= Security::e($apkSizeMb) ?> MB)
                        </a>
                    <?php else: ?>
                        <button type="button" class="btn btn-gradient-emerald btn-block py-2 disabled" disabled>
                            <i class="fab fa-android mr-1"></i>APK Not Built Yet
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://code.jquery.com/jquery-3.7.1.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/js/adminlte.min.js" crossorigin="anonymous"></script>
</body>
</html>
