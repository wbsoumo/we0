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
    <title>PulseFlow Campaign &amp; Processing Platform</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css">
</head>
<body class="saas-bg d-flex align-items-center py-5">
<div class="container" style="max-width: 960px;">
    <div class="text-center mb-4">
        <span class="badge rounded-pill text-bg-light border px-3 py-2 mb-3">Campaign Management &amp; Processing Suite</span>
        <h1 class="h2 fw-bold brand-gradient mb-2">PulseFlow Platform</h1>
    </div>

    <?php if (!$installed): ?>
        <div class="glass-card p-4 text-center mb-4">
            <h2 class="h6 fw-semibold mb-2">Initial Setup Required</h2>
            <a href="<?= Security::e($basePath) ?>/install/" class="btn btn-gradient-primary px-4">Open Platform Installer</a>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-md-4">
            <div class="glass-card glass-card-hover p-4 h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="kpi-icon kpi-blue mb-3"><i class="bi bi-shield-check"></i></div>
                    <h2 class="h5 fw-bold mb-2">Super Admin Portal</h2>
                    <ul class="list-unstyled small text-muted mb-4">
                        <li class="mb-1"><i class="bi bi-check2 text-primary me-1"></i>Dynamic Campaign Builder</li>
                        <li class="mb-1"><i class="bi bi-check2 text-primary me-1"></i>Agent &amp; Manager RBAC</li>
                        <li class="mb-1"><i class="bi bi-check2 text-primary me-1"></i>Approvals &amp; Wallet Ledger</li>
                    </ul>
                </div>
                <a href="<?= Security::e($basePath) ?>/admin/" class="btn btn-gradient-primary w-100">Open Admin Portal</a>
            </div>
        </div>
        <div class="col-md-4">
            <div class="glass-card glass-card-hover p-4 h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="kpi-icon kpi-violet mb-3"><i class="bi bi-inboxes"></i></div>
                    <h2 class="h5 fw-bold mb-2">Backend Manager Portal</h2>
                    <ul class="list-unstyled small text-muted mb-4">
                        <li class="mb-1"><i class="bi bi-check2 text-primary me-1"></i>Real-Time Atomic Queue</li>
                        <li class="mb-1"><i class="bi bi-check2 text-primary me-1"></i>Document &amp; Form Review</li>
                        <li class="mb-1"><i class="bi bi-check2 text-primary me-1"></i>Provider OTP Workflow</li>
                    </ul>
                </div>
                <a href="<?= Security::e($basePath) ?>/manager/" class="btn btn-gradient-primary w-100">Open Manager Portal</a>
            </div>
        </div>
        <div class="col-md-4">
            <div class="glass-card glass-card-hover p-4 h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="kpi-icon kpi-emerald mb-3"><i class="bi bi-phone"></i></div>
                    <h2 class="h5 fw-bold mb-2">Field Agent App</h2>
                    <ul class="list-unstyled small text-muted mb-4">
                        <li class="mb-1"><i class="bi bi-check2 text-success me-1"></i>Flutter Material 3 App</li>
                        <li class="mb-1"><i class="bi bi-check2 text-success me-1"></i>OTP Login &amp; Live Queue</li>
                        <li class="mb-1"><i class="bi bi-check2 text-success me-1"></i>Camera Docs &amp; Wallet</li>
                    </ul>
                </div>
                <?php if ($apkExists): ?>
                    <a href="<?= Security::e($basePath . $apkRelPath) ?>" download="pulseflow-agent-release.apk" class="btn btn-gradient-emerald w-100">
                        <i class="bi bi-android2 me-1"></i>Download Agent APK (<?= Security::e($apkSizeMb) ?> MB)
                    </a>
                <?php else: ?>
                    <button type="button" class="btn btn-gradient-emerald w-100 disabled opacity-75" disabled>
                        <i class="bi bi-android2 me-1"></i>APK Not Built Yet
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</body>
</html>
