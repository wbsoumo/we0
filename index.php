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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= Security::e($basePath) ?>/shared/css/saas.css">
</head>
<body class="saas-bg d-flex align-items-center py-5">
<div class="container" style="max-width: 1020px;">
    <div class="text-center mb-5">
        <div class="d-inline-flex align-items-center gap-2 pf-live-pill mb-3">
            <span class="pf-live-dot"></span>
            <span>PulseFlow Operations Suite</span>
        </div>
        <h1 class="display-6 fw-bold brand-gradient mb-2">Unified Campaign &amp; Lead Processing</h1>
        <p class="text-secondary small mx-auto mb-0" style="max-width: 520px;">
            Real-time queue routing, verified KYC &amp; OTP workflows, and atomic commission payouts across Admin, Manager, and Field Agent apps.
        </p>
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
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div class="kpi-icon kpi-blue"><i class="bi bi-shield-check"></i></div>
                        <span class="badge badge-status pf-pill-indigo">Web Console</span>
                    </div>
                    <h2 class="h5 fw-bold mb-2">Super Admin Portal</h2>
                    <ul class="list-unstyled small text-secondary vstack gap-2 mb-4">
                        <li><i class="bi bi-check-circle-fill text-primary me-2"></i>Dynamic Campaign Builder</li>
                        <li><i class="bi bi-check-circle-fill text-primary me-2"></i>13-Permission Manager RBAC</li>
                        <li><i class="bi bi-check-circle-fill text-primary me-2"></i>Approvals &amp; Wallet Ledger</li>
                    </ul>
                </div>
                <a href="<?= Security::e($basePath) ?>/admin/" class="btn btn-gradient-primary w-100 py-2">
                    Open Admin Portal <i class="bi bi-arrow-right ms-1"></i>
                </a>
            </div>
        </div>

        <div class="col-md-4">
            <div class="glass-card glass-card-hover p-4 h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div class="kpi-icon kpi-violet"><i class="bi bi-inboxes"></i></div>
                        <span class="badge badge-status pf-pill-sky">Live Queue</span>
                    </div>
                    <h2 class="h5 fw-bold mb-2">Backend Manager Portal</h2>
                    <ul class="list-unstyled small text-secondary vstack gap-2 mb-4">
                        <li><i class="bi bi-check-circle-fill text-primary me-2"></i>Atomic Least-Loaded Queue</li>
                        <li><i class="bi bi-check-circle-fill text-primary me-2"></i>Live Agent Chat &amp; Docs</li>
                        <li><i class="bi bi-check-circle-fill text-primary me-2"></i>Restricted OTP Console</li>
                    </ul>
                </div>
                <a href="<?= Security::e($basePath) ?>/manager/" class="btn btn-gradient-primary w-100 py-2">
                    Open Manager Portal <i class="bi bi-arrow-right ms-1"></i>
                </a>
            </div>
        </div>

        <div class="col-md-4">
            <div class="glass-card glass-card-hover p-4 h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div class="kpi-icon kpi-emerald"><i class="bi bi-phone"></i></div>
                        <span class="badge badge-status pf-pill-green">Android App</span>
                    </div>
                    <h2 class="h5 fw-bold mb-2">Field Agent App</h2>
                    <ul class="list-unstyled small text-secondary vstack gap-2 mb-4">
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>OTP Login via Agent ID</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Live Queue &amp; Agent Chat</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>KYC Uploads &amp; Wallet</li>
                    </ul>
                </div>
                <?php if ($apkExists): ?>
                    <a href="<?= Security::e($basePath . $apkRelPath) ?>" download="pulseflow-agent-release.apk" class="btn btn-gradient-emerald w-100 py-2">
                        <i class="bi bi-android2 me-1"></i>Download Agent APK (<?= Security::e($apkSizeMb) ?> MB)
                    </a>
                <?php else: ?>
                    <button type="button" class="btn btn-gradient-emerald w-100 py-2 disabled opacity-75" disabled>
                        <i class="bi bi-android2 me-1"></i>APK Not Built Yet
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</body>
</html>
