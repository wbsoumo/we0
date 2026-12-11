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
5. **Optional Cron Job**:
   - Add a 1-minute cPanel cron job (expired locks are also auto-released on queue reads):
     ```bash
     * * * * * /usr/local/bin/php /home/YOUR_CPANEL_USER/public_html/cron/release_expired_locks.php >/dev/null 2>&1
     ```
6. **Official Provider Verification & Push**:
   - Set `PROVIDER_API_BASE_URL`, `PROVIDER_API_KEY`, and optionally `FCM_SERVER_KEY` in `.env`. Keep `PROVIDER_SANDBOX_MODE=false` in production.

---

## Android App Build & Deployment (`/android-app`)

1. Open `/android-app` in **Android Studio** (JDK 17, Android SDK 35).
2. In `android-app/app/build.gradle.kts`, update `API_BASE_URL` for production:
   ```kotlin
   buildConfigField("String", "API_BASE_URL", "\"https://your-domain.com/api/v1/\"")
   ```
   *(For Android Emulator testing against local `php -S 127.0.0.1:8080 router.php`, `http://10.0.2.2:8080/api/v1/` is pre-configured.)*
3. Sync Gradle and run on an emulator/device, or build a signed release APK/AAB via **Build → Generate Signed Bundle / APK**.
4. *(Optional FCM)*: To enable background Firebase push notifications even when the app is closed, add `google-services.json` under `android-app/app/` and configure `FCM_SERVER_KEY` in `.env`.
