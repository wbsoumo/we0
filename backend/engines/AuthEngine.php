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

        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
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

    public static function requestAgentOtp(string $mobileRaw): array
    {
        $mobile = Validator::normalizeMobile($mobileRaw);
        if ($mobile === null) {
            Response::error('Please enter a valid 10-15 digit mobile number.', 422);
        }

        Security::checkRateLimit('otp_request', $mobile . '|' . Security::getClientIp(), 5, 900);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT u.*, r.slug AS role_slug
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.mobile = ?
             LIMIT 1'
        );
        $stmt->execute([$mobile]);
        $user = $stmt->fetch();

        if (!$user || $user['role_slug'] !== 'field_agent') {
            Response::error('No active field agent account found for this mobile number.', 404);
        }
        if ($user['status'] !== 'active') {
            Response::error('Agent account is ' . $user['status'] . '.', 403);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = Security::hashToken($mobile . ':' . $otp);

        $ins = $pdo->prepare(
            'INSERT INTO otp_challenges (mobile, purpose, otp_hash, expires_at)
             VALUES (?, "agent_login", ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE))'
        );
        $ins->execute([$mobile, $otpHash]);

        Security::auditLog((int) $user['id'], 'auth.otp_requested', 'user', (int) $user['id']);

        $payload = [
            'mobile'     => $mobile,
            'expires_in' => 300,
        ];

        // Expose sandbox OTP ONLY when explicitly enabled in local dev/testing
        if (env('APP_ENV', 'production') === 'local' && envBool('PROVIDER_SANDBOX_MODE', false)) {
            $payload['sandbox_otp'] = $otp;
        }

        return $payload;
    }

    public static function verifyAgentOtp(string $mobileRaw, string $otp, ?string $fcmToken = null): array
    {
        $mobile = Validator::normalizeMobile($mobileRaw);
        $otp = trim($otp);
        if ($mobile === null || !preg_match('/^\d{6}$/', $otp)) {
            Response::error('Valid mobile number and 6-digit OTP are required.', 422);
        }

        $pdo = Database::pdo();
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

        $uStmt = $pdo->prepare(
            'SELECT u.*, r.slug AS role_slug, r.name AS role_name, r.permissions_json
             FROM users u INNER JOIN roles r ON r.id = u.role_id
             WHERE u.mobile = ? LIMIT 1'
        );
        $uStmt->execute([$mobile]);
        $user = $uStmt->fetch();
        if (!$user || $user['status'] !== 'active') {
            Response::error('Agent account unavailable.', 403);
        }

        if ($fcmToken !== null && trim($fcmToken) !== '') {
            $pdo->prepare('UPDATE users SET fcm_token = ?, last_login_at = NOW() WHERE id = ?')
                ->execute([Validator::cleanString($fcmToken, 255), (int) $user['id']]);
        } else {
            $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
        }

        self::ensureWallet($pdo, (int) $user['id']);
        $token = self::createSession($pdo, (int) $user['id'], 'android');
        Security::auditLog((int) $user['id'], 'auth.otp_login_success', 'user', (int) $user['id']);

        return [
            'token' => $token,
            'user'  => self::sanitizeUser($user),
        ];
    }

    public static function logout(array $user): void
    {
        $pdo = Database::pdo();
        $bearer = Security::getBearerToken();
        if ($bearer !== null) {
            $pdo->prepare('DELETE FROM user_sessions WHERE token_hash = ?')->execute([Security::hashToken($bearer)]);
        }
        if (($user['auth_via'] ?? '') === 'session') {
            Security::startSession();
            $_SESSION = [];
            session_destroy();
        }
        Security::auditLog((int) $user['id'], 'auth.logout', 'user', (int) $user['id']);
    }

    public static function createSession(PDO $pdo, int $userId, string $deviceType): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $hash = Security::hashToken($rawToken);
        $days = $deviceType === 'android' ? 30 : 7;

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
        return [
            'id'          => (int) $user['id'],
            'full_name'   => (string) $user['full_name'],
            'email'       => $user['email'],
            'mobile'      => (string) $user['mobile'],
            'role'        => (string) ($user['role_slug'] ?? ''),
            'role_name'   => (string) ($user['role_name'] ?? ''),
            'status'      => (string) $user['status'],
            'permissions' => isset($user['permissions_json'])
                ? (json_decode((string) $user['permissions_json'], true) ?: [])
                : ($user['permissions'] ?? []),
        ];
    }

    public static function listUsers(?string $roleSlug = null): array
    {
        $pdo = Database::pdo();
        $sql = 'SELECT u.id, u.full_name, u.email, u.mobile, u.status, u.last_login_at, u.created_at,
                       r.slug AS role_slug, r.name AS role_name,
                       (SELECT COUNT(*) FROM applications a WHERE a.agent_id = u.id) AS submitted_apps,
                       (SELECT COUNT(*) FROM applications a WHERE a.assigned_manager_id = u.id AND a.status IN ("Completed","Approved")) AS processed_apps
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id';
        $params = [];
        if ($roleSlug !== null && $roleSlug !== '') {
            $sql .= ' WHERE r.slug = ?';
            $params[] = $roleSlug;
        }
        $sql .= ' ORDER BY u.created_at DESC, u.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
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

        if ($fullName === '' || $mobile === null) {
            Response::error('Full name and valid 10-15 digit mobile number are required.', 422);
        }

        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $roleStmt->execute([$roleSlug]);
        $roleId = $roleStmt->fetchColumn();
        if ($roleId === false) {
            Response::error('Invalid role selected.', 422);
        }

        if ($id > 0) {
            $dupStmt = $pdo->prepare('SELECT id FROM users WHERE (mobile = ? OR (email IS NOT NULL AND email = ?)) AND id != ? LIMIT 1');
            $dupStmt->execute([$mobile, $email, $id]);
            if ($dupStmt->fetchColumn() !== false) {
                Response::error('Mobile number or email already belongs to another user.', 409);
            }

            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $pdo->prepare('UPDATE users SET role_id = ?, full_name = ?, email = ?, mobile = ?, password_hash = ?, status = ? WHERE id = ?');
                $upd->execute([(int) $roleId, $fullName, $email, $mobile, $hash, $status, $id]);
            } else {
                $upd = $pdo->prepare('UPDATE users SET role_id = ?, full_name = ?, email = ?, mobile = ?, status = ? WHERE id = ?');
                $upd->execute([(int) $roleId, $fullName, $email, $mobile, $status, $id]);
            }
            if ($roleSlug === 'field_agent') {
                self::ensureWallet($pdo, $id);
            }
            Security::auditLog($actorId, 'user.updated', 'user', $id, ['role' => $roleSlug, 'status' => $status]);
            return ['id' => $id];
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
        $ins = $pdo->prepare('INSERT INTO users (role_id, full_name, email, mobile, password_hash, status) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([(int) $roleId, $fullName, $email, $mobile, $hash, $status]);
        $newId = (int) $pdo->lastInsertId();

        if ($roleSlug === 'field_agent') {
            self::ensureWallet($pdo, $newId);
        }
        Security::auditLog($actorId, 'user.created', 'user', $newId, ['role' => $roleSlug]);
        return ['id' => $newId];
    }
}
