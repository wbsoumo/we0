<?php
declare(strict_types=1);

class AuthEngine
{
    public static function ensureWallet(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare('SELECT id FROM wallets WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $ins = $pdo->prepare('INSERT INTO wallets (user_id, currency) VALUES (?, ?)');
        $ins->execute([$userId, env('CURRENCY_CODE', 'INR') ?: 'INR']);
        return (int) $pdo->lastInsertId();
    }

    public static function loginWithPassword(string $identifier, string $password, string $deviceType = 'web'): array
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $password === '') {
            Response::error('Email/mobile and password are required.', 422);
        }

        Security::checkRateLimit('login', $identifier . '|' . Security::getClientIp(), 15, 300);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT u.*, r.slug AS role_slug, r.name AS role_name, r.permissions_json
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.email = ? OR u.mobile = ?
             LIMIT 1'
        );
        $stmt->execute([strtolower($identifier), $identifier]);
        $user = $stmt->fetch();

        if (!$user || empty($user['password_hash']) || !password_verify($password, (string) $user['password_hash'])) {
            Security::auditLog(null, 'auth.login_failed', 'user', null, ['identifier' => $identifier]);
            Response::error('Invalid credentials.', 401);
        }

        if ($user['status'] !== 'active') {
            Response::error('Your account is currently ' . $user['status'] . '.', 403);
        }

        $avail = ($user['availability_status'] ?? 'offline');
        if ($user['role_slug'] === 'backend_manager') {
            $att = self::getTodayAttendance($pdo, (int) $user['id']);
            // Require daily Check-In before going online and receiving leads
            $avail = ($att !== null && empty($att['checked_out_at'])) ? 'online' : 'offline';
        }
        $pdo->prepare('UPDATE users SET last_login_at = NOW(), availability_status = ?, last_heartbeat_at = NOW() WHERE id = ?')
            ->execute([$avail, (int) $user['id']]);
        $user['availability_status'] = $avail;

        $token = self::createSession($pdo, (int) $user['id'], $deviceType);

        if ($deviceType === 'web') {
            Security::startSession();
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['id'];
        }

        Security::auditLog((int) $user['id'], 'auth.login_success', 'user', (int) $user['id'], ['device' => $deviceType]);

        return [
            'token'      => $token,
            'csrf_token' => Security::getCsrfToken(),
            'user'       => self::sanitizeUser($user),
        ];
    }

    public static function requestAgentOtp(string $identifierRaw): array
    {
        $raw = trim($identifierRaw);
        $mobile = Validator::normalizeMobile($raw);
        $agentCode = strtoupper($raw);
        if ($raw === '') {
            Response::error('Please enter your registered Agent ID or mobile number.', 422);
        }

        Security::checkRateLimit('otp_request', ($mobile ?? $agentCode) . '|' . Security::getClientIp(), 8, 900);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT u.*, r.slug AS role_slug
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE r.slug = "field_agent"
               AND ((? IS NOT NULL AND u.mobile = ?) OR UPPER(COALESCE(u.agent_code, "")) = ?)
             LIMIT 1'
        );
        $stmt->execute([$mobile, $mobile, $agentCode]);
        $user = $stmt->fetch();

        if (!$user || $user['role_slug'] !== 'field_agent') {
            Response::error('No active field agent account found for this Agent ID / mobile.', 404);
        }
        if ($user['status'] !== 'active') {
            Response::error('Agent account is ' . $user['status'] . '.', 403);
        }
        if (empty($user['agent_code'])) {
            $genCode = 'AG' . str_pad((string) $user['id'], 4, '0', STR_PAD_LEFT);
            $pdo->prepare('UPDATE users SET agent_code = ? WHERE id = ?')->execute([$genCode, (int) $user['id']]);
            $user['agent_code'] = $genCode;
        }

        $targetMobile = (string) $user['mobile'];
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = Security::hashToken($targetMobile . ':' . $otp);

        $ins = $pdo->prepare(
            'INSERT INTO otp_challenges (mobile, purpose, otp_hash, expires_at)
             VALUES (?, "agent_login", ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE))'
        );
        $ins->execute([$targetMobile, $otpHash]);

        Security::auditLog((int) $user['id'], 'auth.otp_requested', 'user', (int) $user['id']);

        $maskedMobile = strlen($targetMobile) > 4
            ? str_repeat('*', strlen($targetMobile) - 4) . substr($targetMobile, -4)
            : $targetMobile;

        $payload = [
            'agent_code'    => (string) $user['agent_code'],
            'mobile'        => $targetMobile,
            'masked_mobile' => $maskedMobile,
            'expires_in'    => 300,
        ];

        // Strict guard: never expose sandbox OTP in production
        if (env('APP_ENV', 'production') === 'local' && envBool('PROVIDER_SANDBOX_MODE', false)) {
            $payload['sandbox_otp'] = $otp;
        }

        return $payload;
    }

    public static function verifyAgentOtp(
        string $identifierRaw,
        string $otp,
        ?string $fcmToken = null,
        ?string $deviceUuid = null,
        string $platform = 'android',
        ?string $appVersion = null
    ): array {
        $raw = trim($identifierRaw);
        $mobileCandidate = Validator::normalizeMobile($raw);
        $agentCodeCandidate = strtoupper($raw);
        $otp = trim($otp);
        if ($raw === '' || !preg_match('/^\d{6}$/', $otp)) {
            Response::error('Valid Agent ID / mobile number and 6-digit OTP are required.', 422);
        }

        $pdo = Database::pdo();
        $uLookup = $pdo->prepare(
            'SELECT u.*, r.slug AS role_slug, r.name AS role_name, r.permissions_json
             FROM users u INNER JOIN roles r ON r.id = u.role_id
             WHERE r.slug = "field_agent"
               AND ((? IS NOT NULL AND u.mobile = ?) OR UPPER(COALESCE(u.agent_code, "")) = ?)
             LIMIT 1'
        );
        $uLookup->execute([$mobileCandidate, $mobileCandidate, $agentCodeCandidate]);
        $user = $uLookup->fetch();
        if (!$user || $user['status'] !== 'active') {
            Response::error('Agent account unavailable.', 403);
        }

        $mobile = (string) $user['mobile'];
        Security::checkRateLimit('otp_verify', $mobile . '|' . Security::getClientIp(), 15, 300);

        $stmt = $pdo->prepare(
            'SELECT * FROM otp_challenges
             WHERE mobile = ? AND purpose = "agent_login" AND verified_at IS NULL AND expires_at > NOW()
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$mobile]);
        $challenge = $stmt->fetch();

        if (!$challenge) {
            Response::error('OTP expired or not found. Please request a new OTP.', 401);
        }

        if ((int) $challenge['attempts'] >= 5) {
            Response::error('Maximum OTP attempts exceeded. Request a new OTP.', 429);
        }

        $expectedHash = Security::hashToken($mobile . ':' . $otp);
        if (!hash_equals((string) $challenge['otp_hash'], $expectedHash)) {
            $pdo->prepare('UPDATE otp_challenges SET attempts = attempts + 1 WHERE id = ?')->execute([(int) $challenge['id']]);
            Response::error('Incorrect OTP.', 401);
        }

        $pdo->prepare('UPDATE otp_challenges SET verified_at = NOW() WHERE id = ?')->execute([(int) $challenge['id']]);

        $pdo->prepare('UPDATE users SET last_login_at = NOW(), availability_status = "online", last_heartbeat_at = NOW() WHERE id = ?')
            ->execute([(int) $user['id']]);

        if ($fcmToken !== null && trim($fcmToken) !== '') {
            self::registerDeviceToken((int) $user['id'], $deviceUuid ?: ('mobile_' . $user['id']), $platform, $fcmToken, $appVersion);
        }

        self::ensureWallet($pdo, (int) $user['id']);
        $token = self::createSession($pdo, (int) $user['id'], 'android');
        Security::auditLog((int) $user['id'], 'auth.otp_login_success', 'user', (int) $user['id']);

        return [
            'token' => $token,
            'user'  => self::sanitizeUser($user),
        ];
    }

    public static function registerDeviceToken(
        int $userId,
        string $deviceUuid,
        string $platform,
        string $fcmToken,
        ?string $appVersion = null
    ): void {
        $fcmToken = Validator::cleanString($fcmToken, 512);
        $deviceUuid = Validator::cleanString($deviceUuid, 120) ?: ('dev_' . bin2hex(random_bytes(6)));
        if ($fcmToken === '') {
            Response::error('FCM token cannot be empty.', 422);
        }
        $plat = in_array($platform, ['android', 'ios', 'web'], true) ? $platform : 'android';

        $pdo = Database::pdo();
        $pdo->prepare('UPDATE users SET fcm_token = ? WHERE id = ?')->execute([$fcmToken, $userId]);
        $pdo->prepare(
            'INSERT INTO user_devices (user_id, device_uuid, platform, fcm_token, app_version, is_active, last_seen_at)
             VALUES (?, ?, ?, ?, ?, 1, NOW())
             ON DUPLICATE KEY UPDATE
               platform = VALUES(platform),
               fcm_token = VALUES(fcm_token),
               app_version = VALUES(app_version),
               is_active = 1,
               last_seen_at = NOW()'
        )->execute([$userId, $deviceUuid, $plat, $fcmToken, $appVersion ? Validator::cleanString($appVersion, 40) : null]);

        Security::auditLog($userId, 'device.token_registered', 'user_device', $userId, ['platform' => $plat]);
    }

    public static function getTodayAttendance(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT id, user_id, work_date, checked_in_at, checked_out_at, last_heartbeat_at, total_active_seconds, check_in_ip
             FROM manager_attendance
             WHERE user_id = ? AND work_date = CURDATE()
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['total_active_seconds'] = (int) ($row['total_active_seconds'] ?? 0);
        return $row;
    }

    public static function formatAttendancePayload(?array $att): array
    {
        return [
            'checked_in_today'     => $att !== null && empty($att['checked_out_at']),
            'checked_out_today'    => $att !== null && !empty($att['checked_out_at']),
            'has_attendance_row'   => $att !== null,
            'work_date'            => $att['work_date'] ?? date('Y-m-d'),
            'checked_in_at'        => $att['checked_in_at'] ?? null,
            'checked_out_at'       => $att['checked_out_at'] ?? null,
            'total_active_seconds' => (int) ($att['total_active_seconds'] ?? 0),
        ];
    }

    public static function checkInManager(array $user): array
    {
        $pdo = Database::pdo();
        $userId = (int) $user['id'];
        $ip = Security::getClientIp();

        $pdo->prepare(
            'INSERT INTO manager_attendance (user_id, work_date, checked_in_at, checked_out_at, last_heartbeat_at, check_in_ip)
             VALUES (?, CURDATE(), NOW(), NULL, NOW(), ?)
             ON DUPLICATE KEY UPDATE
               checked_in_at = COALESCE(checked_in_at, NOW()),
               checked_out_at = NULL,
               last_heartbeat_at = NOW(),
               check_in_ip = COALESCE(check_in_ip, VALUES(check_in_ip))'
        )->execute([$userId, $ip]);

        $pdo->prepare('UPDATE users SET availability_status = "online", last_heartbeat_at = NOW() WHERE id = ?')
            ->execute([$userId]);

        Security::auditLog($userId, 'manager.checked_in', 'manager_attendance', $userId, ['ip' => $ip]);
        return self::heartbeat($user, 'online');
    }

    public static function checkOutManager(array $user): array
    {
        $pdo = Database::pdo();
        $userId = (int) $user['id'];

        $att = self::getTodayAttendance($pdo, $userId);
        if ($att !== null && empty($att['checked_out_at'])) {
            $pdo->prepare(
                'UPDATE manager_attendance
                 SET checked_out_at = NOW(), last_heartbeat_at = NOW()
                 WHERE id = ?'
            )->execute([(int) $att['id']]);
        }

        Security::auditLog($userId, 'manager.checked_out', 'manager_attendance', $userId);
        return self::heartbeat($user, 'offline');
    }

    public static function heartbeat(array $user, ?string $availability = null): array
    {
        $pdo = Database::pdo();
        $userId = (int) $user['id'];
        $rawAvail = strtolower(trim((string) ($availability ?? '')));
        $avail = in_array($rawAvail, ['online', 'busy', 'take_break', 'offline'], true) ? $rawAvail : null;

        $att = $user['role_slug'] === 'backend_manager' ? self::getTodayAttendance($pdo, $userId) : null;
        $isCheckedIn = $user['role_slug'] !== 'backend_manager' || ($att !== null && empty($att['checked_out_at']));

        if (!$isCheckedIn) {
            // Manager must mark Checked In today before going online or receiving assigned leads
            $avail = 'offline';
        }

        if ($avail !== null) {
            $pdo->prepare('UPDATE users SET availability_status = ?, last_heartbeat_at = NOW() WHERE id = ?')
                ->execute([$avail, $userId]);
        } else {
            $pdo->prepare('UPDATE users SET last_heartbeat_at = NOW() WHERE id = ?')->execute([$userId]);
        }

        if ($user['role_slug'] === 'backend_manager' && $isCheckedIn && $att !== null && $avail !== 'offline') {
            $pdo->prepare(
                'UPDATE manager_attendance
                 SET total_active_seconds = total_active_seconds + CASE
                     WHEN last_heartbeat_at IS NULL THEN 0
                     ELSE LEAST(30, GREATEST(0, TIMESTAMPDIFF(SECOND, last_heartbeat_at, NOW())))
                 END,
                 last_heartbeat_at = NOW()
                 WHERE id = ?'
            )->execute([(int) $att['id']]);
        }

        // Renew active processing locks held by this manager when online/busy/take_break
        $renewedLocks = 0;
        if ($user['role_slug'] === 'backend_manager' && !in_array($avail, ['offline'], true)) {
            $stmt = $pdo->prepare(
                'UPDATE applications a
                 INNER JOIN campaigns c ON c.id = a.campaign_id
                 SET a.lock_expires_at = DATE_ADD(NOW(), INTERVAL GREATEST(60, c.lock_ttl_seconds) SECOND)
                 WHERE a.assigned_manager_id = ?
                   AND a.status IN ("Assigned", "Processing", "Verification Pending")'
            );
            $stmt->execute([$userId]);
            $renewedLocks = $stmt->rowCount();
        }

        $releasedLocks = 0;
        if (in_array($avail, ['offline', 'take_break'], true) && $user['role_slug'] === 'backend_manager') {
            $relIdsStmt = $pdo->prepare('SELECT id FROM applications WHERE assigned_manager_id = ? AND status = "Assigned"');
            $relIdsStmt->execute([$userId]);
            $relIds = $relIdsStmt->fetchAll(PDO::FETCH_COLUMN);

            if ($relIds !== []) {
                $noteTxt = $avail === 'take_break'
                    ? 'Manager is on break; lock released to queue'
                    : 'Manager went offline; lock released to queue';
                $rel = $pdo->prepare(
                    'UPDATE applications
                     SET status = "Queued", assigned_manager_id = NULL, assigned_at = NULL, lock_expires_at = NULL, lock_version = lock_version + 1
                     WHERE id = ? AND assigned_manager_id = ? AND status = "Assigned"'
                );
                $hist = $pdo->prepare(
                    'INSERT INTO application_status_history (application_id, from_status, to_status, changed_by, note)
                     VALUES (?, "Assigned", "Queued", ?, ?)'
                );
                foreach ($relIds as $aid) {
                    $rel->execute([(int) $aid, $userId]);
                    if ($rel->rowCount() > 0) {
                        $hist->execute([(int) $aid, $userId, $noteTxt]);
                        $releasedLocks++;
                    }
                }
            }
        }

        $uStmt = $pdo->prepare('SELECT availability_status, last_heartbeat_at FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $row = $uStmt->fetch() ?: [];

        // Auto-assign queued leads ONLY when checked in AND online
        $autoAssigned = 0;
        if ($user['role_slug'] === 'backend_manager' && $isCheckedIn && ($row['availability_status'] ?? 'offline') === 'online') {
            $autoAssigned = QueueEngine::autoAssignQueuedApplications();
        }

        $freshAtt = $user['role_slug'] === 'backend_manager' ? self::getTodayAttendance($pdo, $userId) : null;
        $assignedLeads = [];
        if ($user['role_slug'] === 'backend_manager' && $isCheckedIn && ($row['availability_status'] ?? 'offline') === 'online') {
            $aStmt = $pdo->prepare(
                'SELECT a.id, a.app_uid, a.customer_name, a.customer_mobile, a.commission_snapshot, a.assigned_at,
                        a.status, a.dispute_status, a.dispute_reason,
                        c.title AS campaign_title, ag.full_name AS agent_name
                 FROM applications a
                 INNER JOIN campaigns c ON c.id = a.campaign_id
                 INNER JOIN users ag ON ag.id = a.agent_id
                 WHERE a.assigned_manager_id = ? AND a.status IN ("Assigned", "Re-Verify")
                 ORDER BY (a.status = "Re-Verify") DESC, a.assigned_at DESC, a.id DESC
                 LIMIT 10'
            );
            $aStmt->execute([$userId]);
            $assignedLeads = $aStmt->fetchAll();
            foreach ($assignedLeads as &$al) {
                $al['id'] = (int) $al['id'];
                $al['commission_snapshot'] = (float) $al['commission_snapshot'];
            }
            unset($al);
        }

        // Schedule queued push flush strictly post-response so heartbeat returns immediately
        if ($user['role_slug'] === 'backend_manager') {
            NotificationEngine::scheduleOutboxFlushIfPending(10);
        }

        $latestNotif = null;
        if ($user['role_slug'] === 'backend_manager') {
            $nStmt = $pdo->prepare(
                'SELECT n.id, n.event_type, n.title, n.body, n.entity_type, n.entity_id, n.icon_url, n.created_at
                 FROM notifications n
                 LEFT JOIN notification_reads nr ON nr.notification_id = n.id AND nr.user_id = ?
                 WHERE (n.user_id = ? AND n.is_read = 0)
                    OR (n.role_target = "backend_manager" AND nr.id IS NULL)
                 ORDER BY n.id DESC
                 LIMIT 1'
            );
            $nStmt->execute([$userId, $userId]);
            $nRow = $nStmt->fetch();
            if ($nRow) {
                $nRow['id'] = (int) $nRow['id'];
                $nRow['entity_id'] = $nRow['entity_id'] !== null ? (int) $nRow['entity_id'] : null;
                $latestNotif = $nRow;
            }
        }

        return [
            'availability_status'        => (string) ($row['availability_status'] ?? 'offline'),
            'last_heartbeat_at'          => $row['last_heartbeat_at'] ?? null,
            'renewed_locks'              => $renewedLocks,
            'released_locks'             => $releasedLocks,
            'auto_assigned'              => $autoAssigned,
            'today_attendance'           => self::formatAttendancePayload($freshAtt),
            'assigned_leads'             => $assignedLeads,
            'latest_unread_notification' => $latestNotif,
        ];
    }

    public static function logout(array $user, ?string $deviceUuid = null): void
    {
        $pdo = Database::pdo();
        $uid = (int) $user['id'];
        $pdo->prepare('UPDATE users SET availability_status = "offline" WHERE id = ?')->execute([$uid]);
        if ($user['role_slug'] === 'backend_manager') {
            $pdo->prepare(
                'UPDATE manager_attendance
                 SET checked_out_at = COALESCE(checked_out_at, NOW()), last_heartbeat_at = NOW()
                 WHERE user_id = ? AND work_date = CURDATE()'
            )->execute([$uid]);
            $pdo->prepare(
                'UPDATE applications
                 SET status = "Queued", assigned_manager_id = NULL, assigned_at = NULL, lock_expires_at = NULL, lock_version = lock_version + 1
                 WHERE assigned_manager_id = ? AND status = "Assigned"'
            )->execute([$uid]);
        }

        $bearer = Security::getBearerToken();
        if ($bearer !== null) {
            $pdo->prepare('DELETE FROM user_sessions WHERE token_hash = ?')->execute([Security::hashToken($bearer)]);
            if ($deviceUuid !== null && trim($deviceUuid) !== '') {
                $pdo->prepare('UPDATE user_devices SET is_active = 0 WHERE user_id = ? AND device_uuid = ?')
                    ->execute([$uid, Validator::cleanString($deviceUuid, 120)]);
            } else {
                $pdo->prepare('UPDATE user_devices SET is_active = 0 WHERE user_id = ? AND platform != "web"')
                    ->execute([$uid]);
            }
            $remStmt = $pdo->prepare('SELECT fcm_token FROM user_devices WHERE user_id = ? AND is_active = 1 ORDER BY last_seen_at DESC LIMIT 1');
            $remStmt->execute([$uid]);
            $nextTok = $remStmt->fetchColumn();
            $pdo->prepare('UPDATE users SET fcm_token = ? WHERE id = ?')->execute([$nextTok !== false ? $nextTok : null, $uid]);
        }
        if (($user['auth_via'] ?? '') === 'session') {
            Security::startSession();
            $_SESSION = [];
            session_destroy();
        }
        Security::auditLog($uid, 'auth.logout', 'user', $uid);
    }

    public static function createSession(PDO $pdo, int $userId, string $deviceType): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $hash = Security::hashToken($rawToken);
        $days = $deviceType === 'android' ? 3650 : 30;

        $stmt = $pdo->prepare(
            'INSERT INTO user_sessions (user_id, token_hash, device_type, ip_address, user_agent, expires_at)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))'
        );
        $stmt->execute([
            $userId,
            $hash,
            $deviceType === 'android' ? 'android' : 'web',
            Security::getClientIp(),
            mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255, 'UTF-8'),
            $days,
        ]);

        return $rawToken;
    }

    public static function sanitizeUser(array $user): array
    {
        $out = [
            'id'                  => (int) $user['id'],
            'agent_code'          => $user['agent_code'] ?? null,
            'full_name'           => (string) $user['full_name'],
            'email'               => $user['email'],
            'mobile'              => (string) $user['mobile'],
            'role'                => (string) ($user['role_slug'] ?? ''),
            'role_name'           => (string) ($user['role_name'] ?? ''),
            'status'              => (string) $user['status'],
            'availability_status' => (string) ($user['availability_status'] ?? 'offline'),
            'max_active_leads'    => (int) ($user['max_active_leads'] ?? 5),
            'daily_target'        => (int) ($user['daily_target'] ?? 10),
            'monthly_target'      => (int) ($user['monthly_target'] ?? 200),
            'permissions'         => isset($user['permissions_json'])
                ? (json_decode((string) $user['permissions_json'], true) ?: [])
                : ($user['permissions'] ?? []),
        ];
        if (($user['role_slug'] ?? '') === 'backend_manager') {
            $att = self::getTodayAttendance(Database::pdo(), (int) $user['id']);
            $out['today_attendance'] = self::formatAttendancePayload($att);
            if ($att === null || !empty($att['checked_out_at'])) {
                $out['availability_status'] = 'offline';
            }
        }
        return $out;
    }

    public static function listUsers(?string $roleSlug = null, int $limit = 300, int $offset = 0): array
    {
        $pdo = Database::pdo();
        $hbTtl = max(30, (int) (env('MANAGER_HEARTBEAT_TTL_SECONDS', '90') ?: 90));
        $limit = max(1, min(1000, $limit));
        $offset = max(0, $offset);
        $sql = "SELECT u.id, u.agent_code, u.full_name, u.email, u.mobile, u.status,
                       u.max_active_leads, u.daily_target, u.monthly_target,
                       CASE
                           WHEN u.availability_status IN ('online','busy','take_break') AND u.last_heartbeat_at IS NOT NULL AND u.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL {$hbTtl} SECOND)
                           THEN u.availability_status
                           ELSE 'offline'
                       END AS availability_status,
                       (SELECT ma.checked_in_at FROM manager_attendance ma WHERE ma.user_id = u.id AND ma.work_date = CURDATE() LIMIT 1) AS today_checked_in_at,
                       (SELECT ma.checked_out_at FROM manager_attendance ma WHERE ma.user_id = u.id AND ma.work_date = CURDATE() LIMIT 1) AS today_checked_out_at,
                       u.last_heartbeat_at, u.last_login_at, u.created_at,
                       r.slug AS role_slug, r.name AS role_name,
                       (SELECT COUNT(*) FROM applications a WHERE a.agent_id = u.id) AS submitted_apps,
                       (SELECT COUNT(*) FROM applications a WHERE a.assigned_manager_id = u.id AND a.status IN ('Assigned','Processing','OTP Required','Documents Required','Verification Pending')) AS active_leads,
                       (SELECT COUNT(*) FROM applications a WHERE a.assigned_manager_id = u.id AND a.status IN ('Processing Completed','Completed','Approved','Pending Admin Review')) AS processed_apps,
                       (SELECT COUNT(*) FROM applications a WHERE a.assigned_manager_id = u.id AND a.status IN ('Processing Completed','Completed','Approved','Pending Admin Review','Rejected') AND DATE(COALESCE(a.approved_at, a.completed_at, a.updated_at)) = CURDATE()) AS today_completed,
                       (SELECT COUNT(*) FROM applications a WHERE a.assigned_manager_id = u.id AND a.status IN ('Processing Completed','Completed','Approved','Pending Admin Review','Rejected') AND DATE_FORMAT(COALESCE(a.approved_at, a.completed_at, a.updated_at), '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m')) AS month_completed
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id";
        $params = [];
        if ($roleSlug !== null && $roleSlug !== '') {
            $sql .= ' WHERE r.slug = ?';
            $params[] = $roleSlug;
        }
        $sql .= ' ORDER BY u.created_at DESC, u.id DESC LIMIT ? OFFSET ?';
        $params[] = $limit;
        $params[] = $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['max_active_leads'] = (int) ($r['max_active_leads'] ?? 5);
            $r['daily_target'] = (int) ($r['daily_target'] ?? 10);
            $r['monthly_target'] = (int) ($r['monthly_target'] ?? 200);
            $r['submitted_apps'] = (int) ($r['submitted_apps'] ?? 0);
            $r['active_leads'] = (int) ($r['active_leads'] ?? 0);
            $r['processed_apps'] = (int) ($r['processed_apps'] ?? 0);
            $r['today_completed'] = (int) ($r['today_completed'] ?? 0);
            $r['month_completed'] = (int) ($r['month_completed'] ?? 0);
        }
        return $rows;
    }

    public static function createOrUpdateUser(array $input, int $actorId): array
    {
        $pdo = Database::pdo();
        $id = (int) ($input['id'] ?? 0);
        $fullName = Validator::cleanString($input['full_name'] ?? '', 120);
        $mobile = Validator::normalizeMobile((string) ($input['mobile'] ?? ''));
        $email = Validator::validateEmail($input['email'] ?? null);
        $roleSlug = trim((string) ($input['role'] ?? 'field_agent'));
        $rawStatus = (string) ($input['status'] ?? 'active');
        $status = in_array($rawStatus, ['active', 'inactive', 'suspended'], true) ? $rawStatus : 'active';
        $password = (string) ($input['password'] ?? '');
        $agentCodeRaw = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($input['agent_code'] ?? '')));
        $agentCode = $agentCodeRaw !== '' ? mb_substr($agentCodeRaw, 0, 32, 'UTF-8') : null;
        $maxActiveLeads = max(1, min(100, (int) ($input['max_active_leads'] ?? 5)));
        $dailyTarget = max(0, min(10000, (int) ($input['daily_target'] ?? 10)));
        $monthlyTarget = max(0, min(100000, (int) ($input['monthly_target'] ?? 200)));

        if ($fullName === '' || $mobile === null) {
            Response::error('Full name and valid 10-15 digit mobile number are required.', 422);
        }

        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $roleStmt->execute([$roleSlug]);
        $roleId = $roleStmt->fetchColumn();
        if ($roleId === false) {
            Response::error('Invalid role selected.', 422);
        }

        if ($agentCode !== null) {
            $acDup = $pdo->prepare('SELECT id FROM users WHERE agent_code = ? AND id != ? LIMIT 1');
            $acDup->execute([$agentCode, $id]);
            if ($acDup->fetchColumn() !== false) {
                Response::error('Agent ID is already assigned to another user.', 409);
            }
        }

        if ($id > 0) {
            $dupStmt = $pdo->prepare('SELECT id FROM users WHERE (mobile = ? OR (email IS NOT NULL AND email = ?)) AND id != ? LIMIT 1');
            $dupStmt->execute([$mobile, $email, $id]);
            if ($dupStmt->fetchColumn() !== false) {
                Response::error('Mobile number or email already belongs to another user.', 409);
            }

            if ($roleSlug === 'field_agent' && $agentCode === null) {
                $curCodeStmt = $pdo->prepare('SELECT agent_code FROM users WHERE id = ? LIMIT 1');
                $curCodeStmt->execute([$id]);
                $existingCode = $curCodeStmt->fetchColumn();
                $agentCode = ($existingCode && $existingCode !== '') ? (string) $existingCode : ('AG' . str_pad((string) $id, 4, '0', STR_PAD_LEFT));
            }

            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $pdo->prepare('UPDATE users SET role_id = ?, agent_code = ?, full_name = ?, email = ?, mobile = ?, password_hash = ?, status = ?, max_active_leads = ?, daily_target = ?, monthly_target = ? WHERE id = ?');
                $upd->execute([(int) $roleId, $agentCode, $fullName, $email, $mobile, $hash, $status, $maxActiveLeads, $dailyTarget, $monthlyTarget, $id]);
            } else {
                $upd = $pdo->prepare('UPDATE users SET role_id = ?, agent_code = ?, full_name = ?, email = ?, mobile = ?, status = ?, max_active_leads = ?, daily_target = ?, monthly_target = ? WHERE id = ?');
                $upd->execute([(int) $roleId, $agentCode, $fullName, $email, $mobile, $status, $maxActiveLeads, $dailyTarget, $monthlyTarget, $id]);
            }
            if ($roleSlug === 'field_agent') {
                self::ensureWallet($pdo, $id);
            }
            Security::auditLog($actorId, 'user.updated', 'user', $id, ['role' => $roleSlug, 'status' => $status, 'max_active_leads' => $maxActiveLeads, 'daily_target' => $dailyTarget, 'monthly_target' => $monthlyTarget]);
            return ['id' => $id, 'agent_code' => $agentCode];
        }

        if (in_array($roleSlug, ['super_admin', 'backend_manager'], true) && strlen($password) < 8) {
            Response::error('Password (minimum 8 characters) is required for Admin and Manager accounts.', 422);
        }

        $dupStmt = $pdo->prepare('SELECT id FROM users WHERE mobile = ? OR (? IS NOT NULL AND email = ?) LIMIT 1');
        $dupStmt->execute([$mobile, $email, $email]);
        if ($dupStmt->fetchColumn() !== false) {
            Response::error('A user with this mobile number or email already exists.', 409);
        }

        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null;
        $ins = $pdo->prepare('INSERT INTO users (role_id, agent_code, full_name, email, mobile, password_hash, status, max_active_leads, daily_target, monthly_target) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([(int) $roleId, $agentCode, $fullName, $email, $mobile, $hash, $status, $maxActiveLeads, $dailyTarget, $monthlyTarget]);
        $newId = (int) $pdo->lastInsertId();

        if ($roleSlug === 'field_agent') {
            if ($agentCode === null) {
                $agentCode = 'AG' . str_pad((string) $newId, 4, '0', STR_PAD_LEFT);
                $pdo->prepare('UPDATE users SET agent_code = ? WHERE id = ?')->execute([$agentCode, $newId]);
            }
            self::ensureWallet($pdo, $newId);
        }
        Security::auditLog($actorId, 'user.created', 'user', $newId, ['role' => $roleSlug, 'agent_code' => $agentCode]);
        return ['id' => $newId, 'agent_code' => $agentCode];
    }
}
