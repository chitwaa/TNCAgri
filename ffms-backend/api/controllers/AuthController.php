<?php
/**
 * FFMS Authentication Controller
 * Source of truth: MySQL users table
 */

require_once __DIR__ . '/BaseController.php';

class AuthController extends BaseController {

    /** Same rule the sign-up form enforces client-side: 8+ chars with at least one digit. */
    private function assertPasswordPolicy(string $password, int $httpCode = 400): void {
        if (strlen($password) < 8 || !preg_match('/\d/', $password)) {
            $this->sendError('VALIDATION_ERROR', 'Password must be at least 8 characters and include a number.', $httpCode);
        }
    }

    /** Block an IP after too many failed logins in a short window (uses audit_logs). */
    private function assertNotRateLimited(): void {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        try {
            $stmt = $this->db->prepare("
                SELECT COUNT(*) FROM audit_logs
                WHERE action = 'LOGIN_FAILED' AND ip_address = ? AND timestamp > (NOW() - INTERVAL 15 MINUTE)
            ");
            $stmt->execute([$ip]);
            if ((int)$stmt->fetchColumn() >= 10) {
                header('Retry-After: 900');
                $this->sendError('RATE_LIMITED', 'Too many failed login attempts. Try again in 15 minutes.', 429);
            }
        } catch (PDOException $e) {
            error_log('Login rate-limit check failed: ' . $e->getMessage());
        }
    }

    public function login(): void {
        $this->assertNotRateLimited();
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['email', 'password']);

        $email = strtolower(trim($body['email']));
        $password = $body['password'];
        $requestedRole = !empty($body['requested_role']) ? trim($body['requested_role']) : null;

        // Query user from real MySQL database
        $stmt = $this->db->prepare("SELECT id, name, email, password_hash, role, active FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            Middleware::logAudit(null, 'LOGIN_FAILED', null, "Failed login attempt for: {$email} (user not found)");
            $this->sendError('INVALID_CREDENTIALS', 'Invalid email or password.', 401);
        }

        // Verify password using bcrypt
        if (!password_verify($password, $user['password_hash'])) {
            Middleware::logAudit(null, 'LOGIN_FAILED', null, "Failed login attempt for: {$email} (wrong password)");
            $this->sendError('INVALID_CREDENTIALS', 'Invalid email or password.', 401);
        }

        // Check if account is active (must be approved by admin)
        if ((int)$user['active'] !== 1) {
            Middleware::logAudit((int)$user['id'], 'LOGIN_BLOCKED_DISABLED', null, "Disabled/pending account attempted login: {$email}");
            $this->sendError('ACCOUNT_DISABLED', 'Your account has not been approved yet or has been deactivated. Please contact an administrator.', 403);
        }

        // Enforce Server-Side Role Verification:
        // If the user selected a role on the login portal, verify it matches their actual database permission.
        if ($requestedRole !== null && $requestedRole !== '' && $user['role'] !== $requestedRole) {
            Middleware::logAudit((int)$user['id'], 'ROLE_MISMATCH_DENIED', null, "User {$email} attempted to log in as '{$requestedRole}' but database role is '{$user['role']}'");
            $this->sendError('ROLE_MISMATCH', "Access denied. Your account is registered as '{$user['role']}', not '{$requestedRole}'. Please select your authorized role.", 403);
        }

        $userPayload = [
            'id' => (int)$user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'active' => (int)$user['active']
        ];

        $token = JWT::generate($userPayload);
        Middleware::logAudit((int)$user['id'], 'LOGIN_SUCCESS', null, "User logged in with role: {$user['role']}");
        $this->setPageCookie($token, !empty($body['remember']));

        $this->sendSuccess([
            'token' => $token,
            'user' => $userPayload + ['role_label' => RBAC::ROLE_LABELS[$user['role']] ?? $user['role']],
            'permissions' => RBAC::forRole($user['role']),
        ]);
    }

    /**
     * What the signed-in user may do, and on which farms. The UI builds its menu, page guards and
     * buttons from this — the same matrix the API enforces.
     */
    public function permissions(): void {
        $user = Middleware::authorize('auth', 'view_profile');
        $farms = $this->db->prepare("
            SELECT f.id, f.name, IF(f.owner_id = ?, 'owner', 'member') AS relation
            FROM farms f WHERE " . $this->scopeWhere($user, 'f.id') . " ORDER BY f.name
        ");
        $farms->execute([(int)$user['id']]);
        $this->sendSuccess([
            'user' => [
                'id' => (int)$user['id'], 'name' => $user['name'], 'email' => $user['email'],
                'role' => $user['role'], 'role_label' => RBAC::ROLE_LABELS[$user['role']] ?? $user['role'],
            ],
            'permissions' => RBAC::forRole($user['role']),
            'farms' => $farms->fetchAll(),
            'linked_employee' => (bool)Scope::employeeIds($user),
        ]);
    }

    /**
     * Admin-only account creation. Public sign-up goes through registerRequest()
     * (pending, needs approval) — this endpoint must never be open to anonymous callers,
     * otherwise anyone could mint an admin account.
     */
    public function register(): void {
        $admin = Middleware::authorize('users', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name', 'email', 'password']);

        $name = trim($body['name']);
        $email = strtolower(trim($body['email']));
        $password = $body['password'];
        $role = $body['role'] ?? 'worker';

        $allowedRoles = ['admin', 'farm_owner', 'manager', 'agronomist', 'worker', 'accountant'];
        if (!in_array($role, $allowedRoles)) {
            $role = 'worker';
        }

        $this->assertPasswordPolicy($password);

        // Check if user exists in database
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $this->sendError('DUPLICATE_EMAIL', 'A user with this email already exists in the database.', 400);
        }

        // Hash password using bcrypt with cost 10
        $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
        $stmt = $this->db->prepare("
            INSERT INTO users (name, email, password_hash, role, active, created_at)
            VALUES (?, ?, ?, ?, 1, NOW())
        ");
        $stmt->execute([$name, $email, $passwordHash, $role]);
        $userId = (int)$this->db->lastInsertId();

        Middleware::logAudit((int)$admin['id'], 'REGISTER', $userId, "Admin created user: {$email} with role {$role}");

        $userPayload = [
            'id' => $userId,
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'active' => 1
        ];

        $token = JWT::generate($userPayload);

        $this->sendSuccess([
            'token' => $token,
            'user' => $userPayload
        ], 201);
    }

    public function me(): void {
        $user = Middleware::authorize('auth', 'view_profile');
        
        $stmt = $this->db->prepare("SELECT id, name, email, role, active, created_at FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $userData = $stmt->fetch();

        if (!$userData) {
            $this->sendError('NOT_FOUND', 'User profile not found in database.', 404);
        }

        $this->sendSuccess($userData);
    }

    public function logout(): void {
        $user = Middleware::getAuthenticatedUser();
        if ($user) {
            // Revoke this exact token so it cannot be used again, even before its expiry
            if (Middleware::$token !== null && !empty($user['exp'])) {
                $this->db->prepare("INSERT IGNORE INTO revoked_tokens (token_hash, expires_at) VALUES (?, FROM_UNIXTIME(?))")
                    ->execute([hash('sha256', Middleware::$token), (int)$user['exp']]);
                $this->db->exec("DELETE FROM revoked_tokens WHERE expires_at < NOW()");
            }
            Middleware::logAudit($user['id'] ?? null, 'LOGOUT', null, "User logged out (session revoked)");
        }
        $this->setPageCookie(null);
        $this->sendSuccess(['message' => 'Logged out successfully.']);
    }

    /**
     * The app's pages check the session on the server before they render (ffms-frontend/includes/auth_guard.php),
     * so the token also travels as an HttpOnly cookie. The API itself still only trusts the Bearer header.
     * Remember me keeps the cookie for the token's lifetime; otherwise it ends with the browser session.
     */
    private function setPageCookie(?string $token, bool $remember = false): void {
        if (PHP_SAPI === 'cli' || headers_sent()) return;
        setcookie('ffms_auth_token', $token ?? '', [
            'expires'  => $token === null ? time() - 3600 : ($remember ? time() + JWT_EXPIRY : 0),
            'path'     => '/',
            'secure'   => ffms_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Public: ask for a password-reset link. The answer is always the same, so the form can't be used to
     * find out which emails have accounts. At most 3 links per person per hour.
     */
    public function forgotPassword(): void {
        $body = $this->getJsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $stmt = $this->db->prepare("SELECT id, name, email, active FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $u = $stmt->fetch();
            if ($u && (int)$u['active']) {
                $recent = $this->db->prepare("SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
                $recent->execute([$u['id']]);
                if ((int)$recent->fetchColumn() < 3) {
                    $token = bin2hex(random_bytes(32));
                    $this->db->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))")
                        ->execute([$u['id'], hash('sha256', $token)]);
                    require_once __DIR__ . '/../services/MessageService.php';
                    $link = APP_FRONTEND_URL . '/reset.php?token=' . $token;
                    MessageService::send((int)$u['id'], 'email', $u['email'], 'Reset your FFMS password',
                        "Hello {$u['name']},\n\nSomeone asked to reset the password for this account. To choose a new one, open this link within the next hour:\n\n{$link}\n\nIf you did not ask for this, ignore this message: your password has not changed.");
                    Middleware::logAudit((int)$u['id'], 'PASSWORD_RESET_REQUEST', null, 'Password reset link requested');
                }
            }
        }
        $this->sendSuccess(['message' => 'If that email belongs to an account, a reset link has been sent. It works for one hour.']);
    }

    /** Public: set a new password with a valid reset token. Ends every existing session for that user. */
    public function resetPassword(): void {
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['token', 'password']);
        $this->assertPasswordPolicy((string)$body['password']);
        $hash = hash('sha256', (string)$body['token']);
        $stmt = $this->db->prepare("SELECT id, user_id FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->sendError('INVALID_TOKEN', 'This reset link is invalid or has expired. Ask for a new one.', 400);
        }
        $this->db->beginTransaction();
        $this->db->prepare("UPDATE users SET password_hash = ?, token_epoch = NOW() WHERE id = ?")
            ->execute([password_hash((string)$body['password'], PASSWORD_BCRYPT, ['cost' => 10]), $row['user_id']]);
        $this->db->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")->execute([$row['user_id']]);
        $this->db->commit();
        Middleware::logAudit((int)$row['user_id'], 'PASSWORD_RESET', null, 'Password changed with a reset link; all sessions ended');
        $this->sendSuccess(['message' => 'Your password has been changed. Please log in.']);
    }

    /**
     * Public endpoint: submit an account access request.
     * Creates a user with active=0 — requires admin approval before the account is usable.
     */
    public function registerRequest(): void {
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name', 'email', 'password']);

        $name    = trim($body['name']);
        $email   = strtolower(trim($body['email']));
        $phone   = !empty($body['phone']) ? trim($body['phone']) : null;
        $password= $body['password'];
        $reqRole = in_array($body['requested_role'] ?? '', ['farm_owner','manager','agronomist','worker','accountant'])
                   ? $body['requested_role'] : 'worker';

        $this->assertPasswordPolicy($password, 422);

        // Check for duplicate
        $stmt = $this->db->prepare("SELECT id, active FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $existing = $stmt->fetch();
        if ($existing) {
            if ((int)$existing['active'] === 0) {
                $this->sendError('PENDING', 'An account request with this email is already pending.', 409);
            }
            $this->sendError('DUPLICATE_EMAIL', 'This email address is already registered.', 409);
        }

        // Hash password using bcrypt with cost 10
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);

        // Try insert with extra columns first; fall back to minimal schema if they don't exist
        try {
            $stmt = $this->db->prepare("
                INSERT INTO users (name, email, password_hash, role, active, phone, created_at)
                VALUES (?, ?, ?, ?, 0, ?, NOW())
            ");
            $stmt->execute([$name, $email, $hash, $reqRole, $phone]);
        } catch (\PDOException $e) {
            // Minimal fallback — no phone column
            $stmt2 = $this->db->prepare("
                INSERT INTO users (name, email, password_hash, role, active, created_at)
                VALUES (?, ?, ?, ?, 0, NOW())
            ");
            $stmt2->execute([$name, $email, $hash, $reqRole]);
        }

        $userId = (int)$this->db->lastInsertId();
        Middleware::logAudit(null, 'ACCESS_REQUEST_SUBMITTED', $userId, "New request from {$email} for role {$reqRole}");

        $this->sendSuccess([
            'message' => 'Your access request has been submitted and is awaiting administrator approval.',
            'status'  => 'pending',
        ], 201);
    }
}
?>