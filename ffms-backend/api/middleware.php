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
     * Authenticates the user from the Authorization Bearer header.
     */
    public static function getAuthenticatedUser(): ?array {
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
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Missing or invalid authentication token. Please log in.'
                ]
            ]);
            exit;
        }

        // Re-verify role and active status from DB (catch post-issuance role changes)
        try {
            $pdo = getDbConnection();
            $stmt = $pdo->prepare("SELECT role, active, UNIX_TIMESTAMP(token_epoch) AS epoch FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$user['id']]);
            $dbUser = $stmt->fetch();
            // A token for a deleted user is no longer valid.
            if (!$dbUser || !(bool)$dbUser['active']) {
                http_response_code(401);
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => false,
                    'error' => ['code' => 'ACCOUNT_DISABLED', 'message' => 'Your account is deactivated or no longer exists.']
                ]);
                exit;
            }
            // A token that was logged out, or issued before the password last changed, is dead
            $rv = $pdo->prepare("SELECT 1 FROM revoked_tokens WHERE token_hash = ?");
            $rv->execute([hash('sha256', (string)self::$token)]);
            $issued = (int)($user['iat'] ?? 0);
            if ($rv->fetchColumn() || ($dbUser['epoch'] !== null && $issued < (int)$dbUser['epoch'])) {
                http_response_code(401);
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => false,
                    'error' => ['code' => 'SESSION_ENDED', 'message' => 'Your session has ended. Please log in again.']
                ]);
                exit;
            }
            // Use the live DB role, not the potentially stale JWT role
            $user['role'] = $dbUser['role'];
        } catch (Exception $e) {
            // Fail closed: never trust the JWT role if the live check can't run.
            error_log("Middleware DB role check failed: " . $e->getMessage());
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'Service temporarily unavailable.']
            ]);
            exit;
        }

        $userRole = $user['role'] ?? 'worker';

        // Check RBAC permission matrix
        if ($allowedRoles !== ['*'] && !in_array($userRole, $allowedRoles)) {
            self::logAudit($user['id'] ?? null, 'RBAC_DENIED', null, "Role '{$userRole}' denied for {$resource}:{$action}");

            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => "Access denied. Role '{$userRole}' is not authorized to perform {$action} on {$resource}."
                ]
            ]);
            exit;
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

    public static function logAudit(?int $userId, string $action, ?int $resourceId = null, ?string $details = null): void {
        try {
            $pdo = getDbConnection();
            $ip = self::clientIp();
            
            $det = $details !== null ? mb_substr($details, 0, 255) : null;
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO audit_logs (user_id, action, resource_id, ip_address, details, timestamp)
                    VALUES (?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([$userId, $action, $resourceId, $ip, $det]);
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