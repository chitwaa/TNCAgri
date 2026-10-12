<?php
/**
 * FFMS Security Middleware & RBAC Enforcement
 * Database Source of Truth: MySQL 'ffms'
 */

require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/scope.php';

class Middleware {
    /** The raw bearer token of the current request (used to revoke it on logout). */
    public static ?string $token = null;

    /**
     * Server code that works on a person's behalf without an HTTP request (the Autopilot confirming nothing but
     * preparing work, the scheduler, the tests) runs "as" that person. Nothing a request sends can set this. Every check
     * still applies: the live role and active flag are read from the database, the RBAC matrix decides, and the
     * controllers apply the person's farm scope. A refusal throws instead of answering over HTTP.
     */
    private static ?array $actingAs = null;

    public static function actAs(?array $user): void {
        self::$actingAs = $user ? ['id' => (int)$user['id'], 'role' => (string)($user['role'] ?? 'worker'), 'iat' => time()] : null;
    }

    public static function actingAs(): ?array { return self::$actingAs; }

    /** Refuse: as an HTTP answer for a request, or as an exception for code acting on someone's behalf. */
    private static function deny(int $http, string $code, string $message): void {
        if (self::$actingAs !== null) throw new RuntimeException($message);
        http_response_code($http);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => ['code' => $code, 'message' => $message]]);
        exit;
    }

    /**
     * Authenticates the user from the Authorization Bearer header.
     */
    public static function getAuthenticatedUser(): ?array {
        if (self::$actingAs !== null) return self::$actingAs;
        $authHeader = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        } elseif (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
        }

        if (!$authHeader || !preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            return null;
        }

        $token = trim($matches[1]);
        self::$token = $token;
        $payload = JWT::verify($token);
        return $payload;
    }

    /**
     * Authenticate and authorize against the central RBAC matrix (rbac.php).
     * Prefer this over requireAuth([...roles]): the role lists live in ONE place.
     */
    public static function authorize(string $resource, string $action): array {
        $roles = RBAC::rolesFor($resource, $action);
        if (!$roles) {
            // Unknown resource/action is a programming error — fail closed.
            $roles = ['admin'];
        }
        return self::requireAuth($roles, $resource, $action);
    }

    /**
     * Enforces authentication and RBAC roles.
     * Re-verifies the user's current role and active status from the database
     * to catch role changes made after token issuance.
     */
    public static function requireAuth(array $allowedRoles = ['*'], string $resource = '', string $action = ''): array {
        $user = self::getAuthenticatedUser();

        if (!$user) {
            self::deny(401, 'UNAUTHENTICATED', 'Missing or invalid authentication token. Please log in.');
        }

        // Re-verify role and active status from DB (catch post-issuance role changes)
        try {
            $pdo = getDbConnection();
            $stmt = $pdo->prepare("SELECT role, active, UNIX_TIMESTAMP(token_epoch) AS epoch FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$user['id']]);
            $dbUser = $stmt->fetch();
            // A token for a deleted user is no longer valid.
            if (!$dbUser || !(bool)$dbUser['active']) {
                self::deny(401, 'ACCOUNT_DISABLED', 'Your account is deactivated or no longer exists.');
            }
            // A token that was logged out, or issued before the password last changed, is dead
            if (self::$actingAs === null) {
                $rv = $pdo->prepare("SELECT 1 FROM revoked_tokens WHERE token_hash = ?");
                $rv->execute([hash('sha256', (string)self::$token)]);
                $issued = (int)($user['iat'] ?? 0);
                if ($rv->fetchColumn() || ($dbUser['epoch'] !== null && $issued < (int)$dbUser['epoch'])) {
                    self::deny(401, 'SESSION_ENDED', 'Your session has ended. Please log in again.');
                }
            }
            // Use the live DB role, not the potentially stale JWT role
            $user['role'] = $dbUser['role'];
        } catch (Exception $e) {
            if (self::$actingAs !== null) throw $e;        // acting for someone: the caller sees the refusal or the failure
            // Fail closed: never trust the JWT role if the live check can't run.
            error_log("Middleware DB role check failed: " . $e->getMessage());
            self::deny(503, 'SERVICE_UNAVAILABLE', 'Service temporarily unavailable.');
        }

        $userRole = $user['role'] ?? 'worker';

        // Check RBAC permission matrix
        if ($allowedRoles !== ['*'] && !in_array($userRole, $allowedRoles)) {
            self::logAudit($user['id'] ?? null, 'RBAC_DENIED', null, "Role '{$userRole}' denied for {$resource}:{$action}");
            self::deny(403, 'FORBIDDEN', "Access denied. Role '{$userRole}' is not authorized to perform {$action} on {$resource}.");
        }

        return $user;
    }

    /**
     * Verifies if user has permission to access a specific farm.
     * Admin has global access.
     * Farm Owner must own the farm.
     * Managers, Agronomists, Workers, Accountants have access to operational farms.
     */
    public static function checkFarmAccess(array $user, int $farmId, PDO $db): bool {
        return Scope::hasFarm($user, $farmId);
    }

    /**
     * Records security and activity audit logs in MySQL audit_logs table.
     */
    /**
     * The visitor's address. Behind a trusted reverse proxy (TRUST_PROXY=true, e.g. Render) REMOTE_ADDR is the proxy
     * itself, so the first X-Forwarded-For entry is used instead; otherwise that header is ignored (anyone can send it).
     */
    public static function clientIp(): string {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (defined('APP_TRUST_PROXY') && APP_TRUST_PROXY && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $first = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) return $first;
        }
        return $ip;
    }

    /**
     * The audit trail is a hash chain: every entry stores the hash of the entry before it and a hash of its own content
     * plus that link. Changing an old entry breaks its own hash; deleting one breaks the next entry's link. Nothing can
     * be quietly rewritten, which GET /audit-logs/verify (and the Audit Log page) checks end to end.
     */
    public static function auditHash(string $prev, ?int $userId, string $action, ?int $resourceId, ?string $ip, string $ts, ?string $details): string {
        return hash('sha256', implode("\x1f", [$prev, (string)$userId, $action, (string)$resourceId, (string)$ip, $ts, (string)$details]));
    }

    public const AUDIT_GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public static function logAudit(?int $userId, string $action, ?int $resourceId = null, ?string $details = null): void {
        try {
            $pdo = getDbConnection();
            $ip = PHP_SAPI === 'cli' && empty($_SERVER['REMOTE_ADDR']) ? 'server' : self::clientIp();

            $det = $details !== null ? mb_substr($details, 0, 255) : null;
            $action = mb_substr($action, 0, 100);
            try {
                // One writer at a time, so two entries never claim the same predecessor
                $locked = false;
                try { $locked = (int)$pdo->query("SELECT GET_LOCK('ffms_audit_chain', 5)")->fetchColumn() === 1; } catch (Throwable $e) {}
                try {
                    $prev = $pdo->query('SELECT row_hash FROM audit_logs ORDER BY id DESC LIMIT 1 LOCK IN SHARE MODE')->fetchColumn() ?: self::AUDIT_GENESIS;
                    $ts = date('Y-m-d H:i:s');
                    $stmt = $pdo->prepare("
                        INSERT INTO audit_logs (user_id, action, resource_id, ip_address, details, timestamp, prev_hash, row_hash)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$userId, $action, $resourceId, $ip, $det, $ts, $prev, self::auditHash($prev, $userId, $action, $resourceId, $ip, $ts, $det)]);
                } finally {
                    if ($locked) { try { $pdo->query("SELECT RELEASE_LOCK('ffms_audit_chain')"); } catch (Throwable $e) {} }
                }
            } catch (Exception $inner) {
                // Older schema without the details column
                $stmt = $pdo->prepare("
                    INSERT INTO audit_logs (user_id, action, resource_id, ip_address, timestamp)
                    VALUES (?, ?, ?, ?, NOW())
                ");
                $stmt->execute([$userId, $action, $resourceId, $ip]);
            }
        } catch (Exception $e) {
            error_log("Audit log failed: " . $e->getMessage());
        }
    }
}
?>