# PulseFlow — Campaign Management & Agent Processing Platform

A production-ready Campaign Management & Agent Processing Platform with three interconnected applications sharing one centralized PHP 8.2+ REST backend and MySQL/MariaDB database:

1. **Super Admin Portal** (`/admin/`) — Glassmorphism SaaS web portal for campaign creation, dynamic form builder, RBAC, user management, live queue monitoring, application approvals, wallet ledger, withdrawal payouts, reports, and notifications.
2. **Backend Manager Portal** (`/manager/`) — Dedicated processing interface with real-time 3-second queue polling, atomic application claiming & lock protection, dynamic document/form viewer, official provider OTP verification workflow, internal notes, and activity timeline.
3. **Field Agent Android App** (`/android-app/`) — Native Kotlin + Jetpack Compose Material 3 mobile application with OTP login, live campaigns, dynamic customer registration forms, camera/gallery document uploads, live queue position tracking, provider OTP confirmation, wallet & withdrawals, and notification centre.

---

## Architecture Overview

```text
/
├── .env.example                    # Environment variables template (no hardcoded secrets)
├── .htaccess                       # cPanel Apache routing (/api/v1/*) & directory protection
├── router.php                      # Local PHP built-in server router
├── index.php                       # Platform entry page
├── admin/                          # Super Admin Web Portal
├── manager/                        # Backend Manager Web Portal
├── shared/                         # Shared Glassmorphism SaaS CSS & JS core
├── backend/
│   ├── config/env.php              # .env & getenv() loader
│   ├── core/                       # Database, Security (CSRF/Session/Bearer/RBAC), Validator, FileStorage
│   ├── engines/                    # Auth, Campaign, Form, Queue, Processing, Wallet, Notification, Report
│   └── api/v1/index.php            # Unified RESTful JSON API
├── database/
│   ├── schema.sql                  # Complete MySQL/MariaDB schema
│   ├── migrations/001_initial_schema.sql
│   └── migrate.php                 # Idempotent migration runner
├── install/index.php               # Web installer (DB setup, migration, Super Admin creation, auto-locks)
├── cron/release_expired_locks.php  # Optional cPanel cron for expired lock cleanup
├── storage/                        # Private document uploads & logs (HTTP access denied)
└── android-app/                    # Android Studio Kotlin + Material 3 project
```

---

## Local Development Setup

1. Copy `.env.example` to `.env` and fill in your local MySQL credentials and a random 64-char hex `APP_SECRET`:
   ```bash
   cp .env.example .env
   ```
   For local sandbox OTP testing without an external SMS/provider endpoint, set:
   ```ini
   APP_ENV=local
   PROVIDER_SANDBOX_MODE=true
   ```
2. Create the database and run migrations:
   ```bash
   php database/migrate.php
   ```
3. Start the local PHP server:
   ```bash
   php -S 127.0.0.1:8080 router.php
   ```
4. Visit `http://127.0.0.1:8080/install/` once (if `.env` wasn't created manually) to migrate and create the initial **Super Admin** account, then sign in at `/admin/`.

---

## cPanel Shared Hosting Deployment

1. **Pull Code via Git™ Version Control**:
   - In cPanel, clone/pull your repository into `public_html` (or addon domain document root).
   - Ensure `.htaccess` is present in the root directory and Apache `mod_rewrite` + `mod_headers` are enabled.
2. **PHP Version & Extensions**:
   - In **MultiPHP Manager**, select **PHP 8.2+** with `pdo_mysql`, `fileinfo`, `openssl`, `mbstring`, `curl`, and `json`.
3. **Database & Installer**:
   - Create a MySQL database and user in **MySQL® Databases**.
   - Visit `https://your-domain.com/install/` to configure `.env`, apply `database/schema.sql`, and create your initial Super Admin user. Once completed, `install/.installed` automatically locks the installer.
4. **Permissions**:
   - Ensure `storage/documents` and `storage/logs` are writable (`0750`). Direct HTTP access to `storage/`, `backend/`, `database/`, `cron/`, and `.env` is blocked by `.htaccess`.
5. **Cron Jobs (cPanel Shared Hosting)**:
   - Add two 1-minute cPanel cron jobs (expired/disconnected locks are also auto-released on queue reads):
     ```bash
     * * * * * /usr/local/bin/php /home/YOUR_CPANEL_USER/public_html/cron/release_expired_locks.php >/dev/null 2>&1
     * * * * * /usr/local/bin/php /home/YOUR_CPANEL_USER/public_html/cron/process_notification_outbox.php >/dev/null 2>&1
     ```
6. **Official Provider Verification & FCM HTTP v1**:
   - Set `PROVIDER_API_BASE_URL` and `PROVIDER_API_KEY` in `.env`, with `APP_ENV=production` and `PROVIDER_SANDBOX_MODE=false`.
   - For Firebase Cloud Messaging (HTTP v1), configure `FCM_SERVICE_ACCOUNT_JSON` (path to Firebase service account JSON outside webroot) or `FCM_PROJECT_ID`, `FCM_CLIENT_EMAIL`, and `FCM_PRIVATE_KEY` in `.env`.
   - Set `MANAGER_HEARTBEAT_TTL_SECONDS=90` to automatically release queue locks if a manager goes offline.

---

## Flutter Field Agent App (`/flutter-app`, Package ID: `com.pulseflow.in`)

1. **Dependencies & Security**:
   - Uses `flutter_secure_storage` for hardware-backed bearer token persistence, `http.MultipartRequest` for document uploads, adaptive live queue polling (`3s` active / `10s` idle with `sync_token` diffing), and `firebase_messaging` + `flutter_local_notifications` with deep-linking (`pulseflow://...`).
2. **Firebase Native Setup**:
   - Download `google-services.json` from Firebase Console for Android package `com.pulseflow.in` and place it at `flutter-app/android/app/google-services.json` (the Gradle build automatically applies `com.google.gms.google-services` when present).
3. **Build & Export Release APK**:
   ```bash
   cd flutter-app
   flutter pub get
   flutter analyze
   flutter test
   flutter build apk --release
   mkdir -p ../build-output
   cp build/app/outputs/flutter-apk/app-release.apk ../build-output/pulseflow-agent-release.apk
   ```
