# PulseFlow Platform — Complete System Architecture & End-to-End Flow

Yeh document poore **Campaign Management & Agent Processing Platform** (`PulseFlow`) ke har module, screen, API, database table aur real-time workflow ko step-by-step explain karta hai.

---

## 1. System Overview (3 Interconnected Applications)

Teeno applications **ek hi centralized PHP 8.2+ REST API (`/api/v1/*`)** aur **ek hi MySQL/MariaDB database** share karti hain:

| Application | Path / Deliverable | Auth Method | Primary Users |
|---|---|---|---|
| **1. Super Admin Portal** | `/admin/index.php` (`admin/assets/admin.js`) | Email/Mobile + Password (Session + CSRF) | `super_admin` |
| **2. Backend Manager Portal** | `/manager/index.php` (`manager/assets/manager.js`) | Email/Mobile + Password (Session + CSRF) | `backend_manager` |
| **3. Field Agent App (Flutter)** | `/flutter-app/` (`build-output/pulseflow-agent-release.apk`) | Mobile Number + OTP (Bearer Token) | `field_agent` |

```mermaid
flowchart LR
    Admin["Super Admin Web Portal (/admin)"] --> API["REST API v1 (/backend/api/v1/index.php)"]
    Manager["Backend Manager Web Portal (/manager)"] --> API
    Flutter["Field Agent Flutter APK (/flutter-app)"] --> API

    API --> Auth["AuthEngine & Security (RBAC/CSRF/Bearer)"]
    API --> Camp["CampaignEngine & FormEngine"]
    API --> Queue["QueueEngine (Atomic Locks)"]
    API --> Proc["ProcessingEngine (Status + Provider OTP)"]
    API --> Wallet["WalletEngine (Ledger & Withdrawals)"]
    API --> Notif["NotificationEngine & ReportEngine"]

    Auth --> DB[("MySQL / MariaDB")]
    Camp --> DB
    Queue --> DB
    Proc --> DB
    Wallet --> DB
    Notif --> DB
    Proc --> Docs["Private Storage (storage/documents/)"]
```

---

## 2. Entry, Routing & Security Layer

### Request Routing (`.htaccess` & `router.php`)
- **Apache / LiteSpeed (cPanel)** uses `.htaccess`:
  - `HTTP_AUTHORIZATION` header pass-through (`RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`) taaki Flutter app ka `Authorization: Bearer <token>` header cPanel PHP-FPM/FCGI par strip na ho.
  - Direct client requests to `/.env`, `/backend/*`, `/database/*`, `/storage/*`, aur `/cron/*` ko `403 Forbidden` se block karta hai (`%{THE_REQUEST}` check).
  - `/api/v1/<route>` ko internally `backend/api/v1/index.php?route=<route>` par route karta hai.
- **Local Dev (`php -S`)** uses `router.php` with matching routes.

### Security Controls (`backend/core/Security.php` & `Validator.php`)
- **Passwords**: `password_hash()` / `password_verify()` (bcrypt/argon default).
- **Sessions & Tokens**:
  - Web portals: HttpOnly `SameSite=Lax` PHP session + `X-CSRF-Token` validation on every `POST`.
  - Mobile app: Cryptographic 64-char random Bearer token, HMAC-SHA256 hashed (`user_sessions.token_hash`), 30-day expiry.
- **RBAC**: Every endpoint calls `Security::requireAuth(['role_slug'])`.
- **Rate Limiting**: Sliding window check via `audit_logs` (`login` and `otp_request`).
- **Sensitive Data Guard**: `Validator::isSafeFieldKey()` blocks prohibited keys (`upi_pin`, `card_pin`, `atm_pin`, `pin`, `cvv`, `bank_password`, `mpin`, etc.) so banking secrets kabhi collect ya store nahi ho sakte.
- **Private Documents**: Uploaded files `storage/documents/YYYY/MM/<random>.<ext>` me save hote hain (MIME checked via `finfo_file`), aur sirf authenticated authorized users ko `GET /api/v1/documents/{id}` ke through stream hote hain.

---

## 3. Database Auto-Migration & Installer Flow

1. **Configuration**: `backend/config/env.php` `.env` file aur OS environment variables load karta hai (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `APP_SECRET`, `PROVIDER_SANDBOX_MODE`, etc.).
2. **Auto-Migration (`backend/core/Database.php`)**: Pehli baar `Database::pdo()` run hone par check karta hai ki `users` table exist karti hai ya nahi; agar missing hai to `database/migrate.php` (`database/schema.sql`) automatically run kar deta hai.
3. **Web Installer (`/install/index.php`)**: Requirements check karta hai, `.env` save/update karta hai, migrations run karta hai, initial Super Admin account banata hai, aur `install/.installed` lock file create karke future access (`HTTP 403`) lock kar deta hai.

---

## 4. Step-by-Step End-to-End Business Flow

### Step 1: Super Admin Campaign Creation & Dynamic Form Builder
- **Files**: `admin/index.php`, `admin/assets/admin.js`, `backend/engines/CampaignEngine.php`, `backend/engines/FormEngine.php`
1. Super Admin `/admin/` par login karta hai (`POST /api/v1/auth/login`).
2. **Campaigns -> New Campaign** modal me admin configure karta hai:
   - Basic info: Title, Category, Description, Logo URL, Commission Amount, Start/End dates, Lock TTL (seconds).
   - Duplicate mobile rule: `campaign` (same campaign me duplicate block), `global` (pure platform me block), ya `none`.
   - Verification toggle: `provider_otp_enabled` & `provider_code`, aur `requires_admin_approval`.
   - Assigned Managers (`campaign_managers`): Specific managers ko restrict karne ke liye (khali chhodein to sabhi active managers claim kar sakte hain).
   - **Dynamic Form Fields** (`campaign_fields`): `text`, `number`, `email`, `date`, `dropdown` (options list), `file` (camera/gallery upload), `is_required`, aur validation rules (`min_length`, `max_length`, etc.).
3. Jab status `published` hota hai:
   - `NotificationEngine::notifyRole('field_agent', 'campaign_published', ...)` sabhi active agents ke liye notification record create karta hai (aur agar `FCM_SERVER_KEY` configured ho to Android push bhi bhejta hai).

### Step 2: Field Agent Login & Dynamic Application Submission (Flutter App)
- **Files**: `flutter-app/lib/features/auth/*`, `flutter-app/lib/features/campaigns/*`, `backend/engines/AuthEngine.php`, `backend/engines/QueueEngine.php`
1. **Splash -> Onboarding -> Mobile OTP Login**:
   - Agent apna mobile number daalta hai -> `POST /api/v1/auth/otp/request` (`otp_challenges` me 5-minute HMAC-hashed 6-digit OTP save hota hai; local/sandbox mode me testing ke liye `sandbox_otp` screen par dikhta hai).
   - Agent OTP verify karta hai -> `POST /api/v1/auth/otp/verify` -> Bearer token milta hai aur `SharedPreferences` me save hota hai.
2. **Home Dashboard & Live Campaigns**:
   - Agent `GET /api/v1/campaigns?live=1` se published campaigns fetch karta hai.
   - Kisi bhi campaign par tap karne par **Campaign Details** aur **Register Customer** screen khulti hai.
3. **Dynamic Form & Document Upload**:
   - `DynamicRegistrationScreen` campaign ke `fields` array ke hisaab se automatically `TextFormField`, `DatePicker`, `DropdownButtonFormField`, aur `Camera / Gallery` (`image_picker`) buttons render karta hai.
   - Submit par images base64 encode hokar `POST /api/v1/applications` par jaati hain.
4. **Backend Queue Entry (`QueueEngine::submitApplication`)**:
   - `FormEngine::validateSubmission()` har field aur file ko server-side validate karta hai.
   - DB transaction (`FOR UPDATE`) ke andar duplicate mobile rule check hota hai (duplicate par `409 Conflict`).
   - Campaign ka next `queue_number` generate hota hai, application `Queued` status ke saath save hoti hai, `application_status_history` log hoti hai, aur Backend Managers ko `application_submitted` notification jaata hai.
   - Agent ko **Application Queued** success screen aur live Queue Position (`#1`, `#2`, ...) dikhti hai.

### Step 3: Real-Time Queue & Atomic Manager Claiming
- **Files**: `manager/index.php`, `manager/assets/manager.js`, `backend/engines/QueueEngine.php`, `cron/release_expired_locks.php`
1. Manager Portal (`/manager/`) har **3 seconds** aur Flutter App har **4 seconds** me `GET /api/v1/queue` poll karta hai.
2. Har queue read par `QueueEngine::releaseExpiredLocks()` check karta hai ki kya kisi `Assigned` application ka `lock_expires_at` expire ho gaya hai (agar manager disconnect ho jaye). Expired lock automatically wapas `Queued` me release ho jaata hai (optional `cron/release_expired_locks.php` bhi same kaam karta hai).
3. Manager **Claim** ya **Claim Next** click karta hai -> `POST /api/v1/queue/claim`:
   - `Database::transaction()` me `SELECT ... FOR UPDATE` se row lock hoti hai.
   - Conditional `UPDATE ... WHERE status = "Queued" AND assigned_manager_id IS NULL` se application atomically us manager ko assign hoti hai (`status = "Assigned"`, `lock_expires_at = NOW() + lock_ttl_seconds`).
   - Agar do managers ek hi millisecond me click karein, ek ko `200` milta hai aur doosre ko `409 Conflict`.
   - Agent ko `application_assigned` notification milta hai.

### Step 4: Application Processing & Official Provider OTP Verification
- **Files**: `manager/assets/manager.js`, `flutter-app/lib/features/queue/provider_otp_dialog.dart`, `backend/engines/ProcessingEngine.php`
1. Manager **Processing Workspace** open karta hai:
   - Customer details, dynamic form fields, aur private uploaded documents (`/api/v1/documents/{id}`) dikhte hain.
   - Manager status `Processing` mark kar sakta hai (`POST /api/v1/applications/{id}/status`) aur internal notes (`POST /api/v1/applications/{id}/notes`) add kar sakta hai.
2. **Provider OTP Flow** (agar campaign me `provider_otp_enabled = true` hai):
   - Manager **Initiate Provider OTP** click karta hai -> `POST /api/v1/applications/{id}/otp/initiate`.
   - `ProcessingEngine::callProviderApi('/verify/initiate')` configured official `PROVIDER_API_BASE_URL` ko call karta hai (ya jab `APP_ENV=local` aur `PROVIDER_SANDBOX_MODE=true` ho to local sandbox challenge create karta hai).
   - `provider_verifications` me `pending` record insert hota hai, application status `Verification Pending` hota hai, aur Agent ko notification milta hai.
   - Flutter App me `LiveQueueScreen` / `ApplicationDetailScreen` par **Verify Provider OTP** button active hota hai -> Agent/Manager OTP enter karta hai -> `POST /api/v1/applications/{id}/otp/confirm`.
   - Backend strictly provider ke verified response ke basis par status `Verification Successful` ya `Verification Failed` update karta hai (client click ko kabhi verification proof nahi maanta).
3. Verification ke baad Manager application ko `Completed` (ya `In Review` / `Rejected`) mark karta hai.

### Step 5: Super Admin Approval, Wallet Ledger & Withdrawals
- **Files**: `admin/assets/admin.js`, `flutter-app/lib/features/wallet/*`, `backend/engines/WalletEngine.php`
1. Super Admin `/admin/` -> **Applications** tab me `Completed` / `In Review` application inspect karta hai aur **Approve & Credit** (`POST /api/v1/applications/{id}/decision`) click karta hai.
2. `ProcessingEngine::adminDecision()` transaction ke andar:
   - Status ko `Approved` update karta hai.
   - `WalletEngine::creditCommissionForApplication()` call karta hai, jo `wallets` row lock (`FOR UPDATE`) karke `wallet_transactions` ledger me `credit` entry daalta hai.
   - `UNIQUE KEY uk_wt_app_commission (application_id, tx_type, category)` guarantee karta hai ki ek application par commission kabhi **double credit nahi ho sakta**.
   - Agent ko `application_approved` & `commission_credited` notifications milte hain.
3. **Withdrawal Flow**:
   - Wallet balance directly column me store nahi hota—hamesha immutable ledger se compute hota hai:
     `available_balance = total_credits - total_debits - pending_or_approved_withdrawals`.
   - Agent Flutter app ke **Wallet** tab se **Withdraw Funds** request submit karta hai (`POST /api/v1/withdrawals`).
   - Super Admin `/admin/` -> **Wallets & Payouts** me request ko **Approve**, **Reject**, ya **Mark Paid** (`POST /api/v1/withdrawals/{id}/process`) karta hai.
   - **Mark Paid** hone par `payment_reference` save hota hai aur `wallet_transactions` me immutable `debit` entry record hoti hai.

---

## 5. Standardized 12 Application Statuses

```mermaid
flowchart TD
    S["Submitted"] --> Q["Queued"]
    Q -->|"Manager Claims (Atomic Lock)"| A["Assigned"]
    A -->|"Lock Expires"| Q
    A --> P["Processing"]
    P -->|"Provider OTP Enabled"| VP["Verification Pending"]
    VP -->|"Provider Confirms"| VS["Verification Successful"]
    VP -->|"Wrong/Expired OTP"| VF["Verification Failed"]
    VF -->|"Re-initiate OTP"| VP
    P --> C["Completed"]
    VS --> C
    C --> IR["In Review"]
    P --> IR
    C -->|"Super Admin Approves (+Wallet Credit)"| AP["Approved"]
    IR -->|"Super Admin Approves (+Wallet Credit)"| AP
    P -->|"Manager/Admin Rejects"| RJ["Rejected"]
    IR -->|"Admin Rejects"| RJ
```

*(Har status change `application_status_history` table me `from_status`, `to_status`, `changed_by`, `note`, aur `created_at` ke saath record hota hai.)*

---

## 6. REST API v1 Endpoints Summary (`/backend/api/v1/index.php`)

| Method & Route | Role | Purpose |
|---|---|---|
| `GET /api/v1/health` | Public | DB connectivity & service health check |
| `POST /api/v1/auth/login` | Admin / Manager | Email/mobile + password sign-in |
| `POST /api/v1/auth/otp/request` | Field Agent | Request 6-digit login OTP |
| `POST /api/v1/auth/otp/verify` | Field Agent | Verify OTP & issue Bearer token |
| `GET /api/v1/auth/me` | Authenticated | Current user + CSRF token |
| `POST /api/v1/auth/profile` | Authenticated | Update name, email, FCM token |
| `GET /api/v1/dashboard` | Authenticated | Role-specific KPIs & reports |
| `GET /api/v1/campaigns` | Authenticated | List campaigns (`?live=1` for agents) |
| `POST /api/v1/campaigns` | Super Admin | Create/update campaign + dynamic fields |
| `POST /api/v1/campaigns/{id}/status` | Super Admin | `draft` / `published` / `paused` / `closed` |
| `POST /api/v1/campaigns/{id}/duplicate` | Super Admin | Clone campaign & field schema |
| `GET / POST /api/v1/users` | Super Admin | List, create, edit, activate/deactivate users |
| `GET / POST /api/v1/roles` | Super Admin | View & update RBAC permissions |
| `GET /api/v1/queue` | Authenticated | Adaptive live queue (`sync_token`, `poll_interval`, priority + FIFO ordering) |
| `GET /api/v1/queue/analytics` | Manager / Admin | Live queue counts, avg wait, campaign breakdown & online manager heartbeats |
| `POST /api/v1/queue/claim` | Manager / Admin | Atomically lock & assign priority/FIFO queued app (`lock_version` check) |
| `POST /api/v1/queue/assign` | Super Admin | Manually assign or reassign queued/active application to a Manager |
| `POST /api/v1/manager/heartbeat` | Manager / Admin | Update `online`/`busy`/`offline` status, renew active locks, release on `offline` |
| `POST /api/v1/devices/register` | Authenticated | Register or refresh Android/Web FCM device token per `device_uuid` |
| `GET / POST /api/v1/applications` | Agent / Manager / Admin | List/filter or submit dynamic application (`multipart/form-data` or JSON) |
| `GET /api/v1/applications/{id}` | Authenticated | Full details, docs, notes, timeline, OTP logs |
| `POST /api/v1/applications/{id}/status` | Manager / Admin | Update status with optimistic `lock_version` validation |
| `POST /api/v1/applications/{id}/notes` | Authenticated | Add processing notes |
| `POST /api/v1/applications/{id}/otp/initiate` | Manager / Admin | Start official provider OTP verification |
| `POST /api/v1/applications/{id}/otp/confirm` | Agent / Manager / Admin | Verify OTP with official provider response |
| `POST /api/v1/applications/{id}/decision` | Super Admin | `Approved` (+credit), `Rejected`, `In Review` |
| `GET /api/v1/documents/{id}` | Authenticated | Authorized private document streaming |
| `GET /api/v1/wallet` | Agent / Admin | Wallet summary, balances & ledger |
| `GET / POST /api/v1/withdrawals` | Agent / Admin | List or submit withdrawal request (with 60s duplicate guard) |
| `POST /api/v1/withdrawals/{id}/process` | Super Admin | `approve`, `reject`, `mark_paid` |
| `GET /api/v1/notifications` | Authenticated | Fetch user/role notifications + deep links |
| `POST /api/v1/notifications/read-all` | Authenticated | Mark notifications read |
| `POST /api/v1/notifications/broadcast` | Super Admin | Broadcast alert to Agents or Managers |
| `POST /api/v1/notifications/process-outbox` | Super Admin | Manually flush pending FCM HTTP v1 outbox batch |
| `GET / POST /api/v1/settings` | Super Admin | Manage system settings |

---

## 7. Database Tables (`database/schema.sql`)

1. `roles` — Role slugs (`super_admin`, `backend_manager`, `field_agent`) & `permissions_json`
2. `users` — All users across portals & mobile app (`mobile`, `email`, `password_hash`, `fcm_token`, `status`)
3. `user_sessions` — Hashed Bearer tokens for mobile/API sessions
4. `otp_challenges` — Expiring hashed OTP challenges for agent login
5. `campaigns` — Campaign metadata, commission, duplicate mobile scope, OTP config, dates
6. `campaign_fields` — Dynamic form field definitions (`text`, `number`, `email`, `date`, `dropdown`, `file`)
7. `campaign_managers` — Campaign-to-manager access permissions
8. `applications` — Customer submissions, `form_data_json`, `status`, `queue_number`, `lock_expires_at`, `provider_ref`
9. `application_documents` — Private uploaded file metadata
10. `application_status_history` — Complete audit trail of status transitions
11. `application_notes` — Internal manager/admin remarks
12. `provider_verifications` — Official provider OTP session logs & responses
13. `wallets` — Agent wallet containers
14. `wallet_transactions` — Immutable credit/debit ledger (`uk_wt_app_commission` prevents duplicate credits)
15. `withdrawal_requests` — Agent payout requests & admin payment references
16. `notifications` — Web & mobile notifications + `deep_link` + push status
17. `user_devices` — Multi-device FCM registration (`device_uuid`, `fcm_token`, `platform`, `is_active`)
18. `notification_outbox` — Reliable FCM HTTP v1 delivery queue with retry backoff (`next_retry_at`, `attempts`)
19. `rate_limits` & `audit_logs` & `system_settings` & `schema_migrations` — Rate-limiting buckets, audit trail, platform settings, migration tracking

---

## 8. Production Checklist (cPanel + Flutter)

- **cPanel Sync**: `git fetch origin main && git reset --hard origin/main` in `~/we0.site`.
- **Cron Jobs (1-min cPanel)**:
  - `* * * * * /usr/local/bin/php /home/helnovexaa/we0.site/cron/release_expired_locks.php >/dev/null 2>&1`
  - `* * * * * /usr/local/bin/php /home/helnovexaa/we0.site/cron/process_notification_outbox.php >/dev/null 2>&1`
- **Flutter Release APK**: `build-output/pulseflow-agent-release.apk` (`applicationId: com.pulseflow.in`, configured for `https://we0.site/api/v1`).
- **Production Hardening**:
  - Change initial test passwords (`admin@we0.site`, `manager@we0.site`) in `/admin/`.
  - Rotate MySQL password if needed and update `.env` directly on server (then remove `.env` from public Git history).
  - Official SMS/Provider API connect karne par `.env` me `APP_ENV=production` aur `PROVIDER_SANDBOX_MODE=false` set karein.
