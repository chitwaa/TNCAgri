<?php
/**
 * FFMS User Management Controller
 * Database: MySQL 'ffms' (table: users)
 */

require_once __DIR__ . '/BaseController.php';

class UserController extends BaseController {

    public function listUsers(): void {
        $user = Middleware::authorize('users', 'list');

        $where = [];
        $params = [];

        if (!empty($_GET['role'])) {
            $where[] = "role = ?";
            $params[] = $_GET['role'];
        }
        if (!empty($_GET['search'])) {
            $where[] = "(name LIKE ? OR email LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "SELECT id, name, email, phone, role, active, created_at,
            (SELECT GROUP_CONCAT(DISTINCT fm.name ORDER BY fm.name SEPARATOR ', ')
               FROM farms fm
               WHERE fm.owner_id = users.id OR fm.id IN (SELECT farm_id FROM farm_members WHERE user_id = users.id)) AS farm_names
            FROM users";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY id ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getUser(int $id): void {
        $user = Middleware::authorize('users', 'get');
        $stmt = $this->db->prepare("SELECT id, name, email, role, active, created_at FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $targetUser = $stmt->fetch();
        if (!$targetUser) {
            $this->sendError('NOT_FOUND', 'User not found in database.', 404);
        }
        $this->sendSuccess($targetUser);
    }

    public function createUser(): void {
        $user = Middleware::authorize('users', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name', 'email', 'password', 'role']);

        $name = trim($body['name']);
        $email = strtolower(trim($body['email']));
        $password = $body['password'];
        $role = $body['role'];

        $allowedRoles = ['admin', 'farm_owner', 'manager', 'agronomist', 'worker', 'accountant'];
        if (!in_array($role, $allowedRoles)) {
            $this->sendError('VALIDATION_ERROR', "Invalid role. Allowed roles: " . implode(', ', $allowedRoles), 400);
        }

        if (strlen($password) < 8 || !preg_match('/\d/', $password)) {
            $this->sendError('VALIDATION_ERROR', "Password must be at least 8 characters and include a number.", 400);
        }

        // Duplicate check
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $this->sendError('DUPLICATE_EMAIL', "User with email {$email} already exists.", 400);
        }

        // Hash password using bcrypt with cost 10
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
        $stmt = $this->db->prepare("
            INSERT INTO users (name, email, password_hash, role, active, created_at)
            VALUES (?, ?, ?, ?, 1, NOW())
        ");
        $stmt->execute([$name, $email, $hash, $role]);
        $newId = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'USER_CREATE', $newId, "Admin created user {$email} ({$role})");

        $stmt = $this->db->prepare("SELECT id, name, email, role, active, created_at FROM users WHERE id = ?");
        $stmt->execute([$newId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateUser(int $id): void {
        $user = Middleware::authorize('users', 'update');
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT id, name, email, role, active FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'User not found.', 404);
        }

        $name = $body['name'] ?? $existing['name'];
        $role = $body['role'] ?? $existing['role'];
        $active = isset($body['active']) ? (int)$body['active'] : $existing['active'];
        // An admin must not be able to lock themselves out or strip their own admin role
        if ((int)$id === (int)$user['id'] && ($role !== 'admin' || (int)$active !== 1)) {
            $this->sendError('CANNOT_MODIFY_SELF', 'You cannot deactivate your own account or remove your own administrator role.', 400);
        }
        if ($existing['role'] === 'admin' && ($role !== 'admin' || (int)$active !== 1)) {
            $admins = (int)$this->db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1")->fetchColumn();
            if ($admins <= 1) {
                $this->sendError('LAST_ADMIN', 'The system must keep at least one active administrator.', 400);
            }
        }

        $allowedRoles = ['admin', 'farm_owner', 'manager', 'agronomist', 'worker', 'accountant'];
        if (!in_array($role, $allowedRoles)) {
            $this->sendError('VALIDATION_ERROR', "Invalid role. Allowed roles: " . implode(', ', $allowedRoles), 400);
        }

        $stmt = $this->db->prepare("
            UPDATE users SET name = ?, role = ?, active = ?
            WHERE id = ?
        ");
        $stmt->execute([$name, $role, $active, $id]);

        // If password update provided
        if (!empty($body['password'])) {
            if (strlen($body['password']) < 8 || !preg_match('/\d/', $body['password'])) {
                $this->sendError('VALIDATION_ERROR', 'Password must be at least 8 characters and include a number.', 400);
            }
            // Hash password using bcrypt with cost 10
            $hash = password_hash($body['password'], PASSWORD_BCRYPT, ['cost' => 10]);
            $pStmt = $this->db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $pStmt->execute([$hash, $id]);
        }

        Middleware::logAudit($user['id'], 'USER_UPDATE', $id, "Admin updated user ID {$id}");
        Scope::flush($id);

        $stmt = $this->db->prepare("SELECT id, name, email, role, active, created_at FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteUser(int $id): void {
        $user = Middleware::authorize('users', 'delete');

        if ((int)$user['id'] === (int)$id) {
            $this->sendError('CANNOT_DELETE_SELF', 'You cannot delete your own administrative account.', 400);
        }

        $stmt = $this->db->prepare("DELETE FROM users WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'USER_DELETE', $id, "Admin deleted user ID {$id}");
        $this->sendSuccess(['message' => "User {$id} deleted successfully."]);
    }

    // ── Account Request Management ─────────────────────────────────────────

    /** List pending (active=0) account requests */
    public function listAccountRequests(): void {
        $admin = Middleware::authorize('account_requests', 'list');

        $statusFilter = $_GET['status'] ?? 'pending';

        if ($statusFilter === 'pending') {
            $stmt = $this->db->query("
                SELECT id, name, email, role, phone, active, created_at
                FROM users
                WHERE active = 0
                ORDER BY created_at DESC
            ");
        } else {
            // active = 1 means approved; active = -1 if you add a rejected flag, otherwise skip
            $stmt = $this->db->query("
                SELECT id, name, email, role, phone, active, created_at
                FROM users
                WHERE active = 1
                ORDER BY created_at DESC
                LIMIT 100
            ");
        }

        $this->sendSuccess($stmt->fetchAll());
    }

    /** Approve a pending account request — sets active=1 */
    public function approveRequest(int $id): void {
        $admin = Middleware::authorize('account_requests', 'approve');
        $body  = $this->getJsonBody() ?: [];

        $stmt = $this->db->prepare("SELECT id, name, email, role, active FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $target = $stmt->fetch();

        if (!$target) {
            $this->sendError('NOT_FOUND', 'User not found.', 404);
        }
        if ((int)$target['active'] === 1) {
            $this->sendError('ALREADY_ACTIVE', 'This account is already active.', 409);
        }

        // Optionally change the assigned role during approval
        $finalRole = isset($body['role']) && in_array($body['role'], ['admin','farm_owner','manager','agronomist','worker','accountant'])
                     ? $body['role']
                     : $target['role'];

        $stmt = $this->db->prepare("UPDATE users SET active = 1, role = ? WHERE id = ?");
        $stmt->execute([$finalRole, $id]);
        // Staff roles need at least one farm to see anything: assign the farms chosen at approval
        if (!empty($body['farm_ids']) && is_array($body['farm_ids']) && in_array($finalRole, ['manager', 'agronomist', 'worker', 'accountant'], true)) {
            $ins = $this->db->prepare("INSERT IGNORE INTO farm_members (farm_id, user_id, added_by) SELECT id, ?, ? FROM farms WHERE id = ?");
            foreach ($body['farm_ids'] as $fid) {
                $ins->execute([$id, $admin['id'], (int)$fid]);
            }
            Scope::flush($id);
        }

        Middleware::logAudit($admin['id'], 'ACCOUNT_APPROVED', $id, "Approved user {$target['email']} as {$finalRole}");

        $stmt = $this->db->prepare("SELECT id, name, email, role, active, created_at FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    /** Reject a pending account request — deletes the user record */
    public function rejectRequest(int $id): void {
        $admin = Middleware::authorize('account_requests', 'reject');

        $stmt = $this->db->prepare("SELECT id, name, email, active FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $target = $stmt->fetch();

        if (!$target) {
            $this->sendError('NOT_FOUND', 'User not found.', 404);
        }
        if ((int)$target['active'] === 1) {
            $this->sendError('ALREADY_ACTIVE', 'Cannot reject an already-active account. Use delete instead.', 409);
        }

        $stmt = $this->db->prepare("DELETE FROM users WHERE id = ? AND active = 0");
        $stmt->execute([$id]);

        Middleware::logAudit($admin['id'], 'ACCOUNT_REJECTED', $id, "Rejected request from {$target['email']}");
        $this->sendSuccess(['message' => "Account request from {$target['email']} has been rejected and removed."]);
    }
}
?>