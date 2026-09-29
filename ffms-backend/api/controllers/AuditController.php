<?php
/**
 * FFMS Forensic Audit Log Controller
 * Database: MySQL 'ffms' (table: audit_logs)
 */

require_once __DIR__ . '/BaseController.php';

class AuditController extends BaseController {

    public function listAuditLogs(): void {
        $user = Middleware::authorize('audit_logs', 'list');

        $where = [];
        $params = [];

        if (!empty($_GET['user_id'])) {
            $where[] = "a.user_id = ?";
            $params[] = (int)$_GET['user_id'];
        }
        if (!empty($_GET['action'])) {
            // Matches the action code or the human-readable detail text
            $where[] = "(a.action LIKE ? OR a.details LIKE ?)";
            $params[] = '%' . trim($_GET['action']) . '%';
            $params[] = '%' . trim($_GET['action']) . '%';
        }
        if (!empty($_GET['from'])) {
            $where[] = "a.timestamp >= ?";
            $params[] = $_GET['from'];
        }
        if (!empty($_GET['to'])) {
            $where[] = "a.timestamp <= ?";
            $params[] = $_GET['to'] . ' 23:59:59';
        }

        $sql = "
            SELECT a.*, u.name as user_name, u.email as user_email, u.role as user_role
            FROM audit_logs a
            LEFT JOIN users u ON a.user_id = u.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY a.id DESC LIMIT 200";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    /**
     * GET /admin/backup — streams a full SQL dump (schema + data) for disaster recovery.
     * Admin only, and every download is written to the audit log. Generated columns are skipped
     * so the file restores cleanly with `mysql ffms < backup.sql`.
     */
    public function backup(): void {
        $user = Middleware::authorize('backup', 'download');
        Middleware::logAudit($user['id'], 'BACKUP_DOWNLOAD', null, 'Downloaded a full database backup');

        while (ob_get_level()) { ob_end_clean(); }
        $name = 'ffms-backup-' . date('Ymd-His') . '.sql';
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        echo "-- FFMS database backup
-- Generated " . date('c') . " by user #{$user['id']}
";
        echo "-- Restore with: mysql -u root ffms < {$name}

";
        echo "SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

";

        $tables = $this->db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $t) {
            $table = $t[0];
            $create = $this->db->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
            echo "DROP TABLE IF EXISTS `{$table}`;
{$create};

";

            $skip = [];
            foreach ($this->db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (stripos($c['Extra'], 'GENERATED') !== false) $skip[$c['Field']] = true;
            }

            $stmt = $this->db->query("SELECT * FROM `{$table}`");
            $cols = null;
            $batch = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $row = array_diff_key($row, $skip);
                if ($cols === null) $cols = '`' . implode('`,`', array_keys($row)) . '`';
                $vals = [];
                foreach ($row as $v) $vals[] = $v === null ? 'NULL' : $this->db->quote((string)$v);
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= 200) {
                    echo "INSERT INTO `{$table}` ({$cols}) VALUES
" . implode(",
", $batch) . ";
";
                    $batch = [];
                }
            }
            if ($batch) {
                echo "INSERT INTO `{$table}` ({$cols}) VALUES
" . implode(",
", $batch) . ";
";
            }
            echo "
";
        }
        echo "SET FOREIGN_KEY_CHECKS=1;
";
        exit;
    }

    /** The live RBAC matrix (rbac.php): admins get every role, others just their own. */
    public function getSecurityMatrix(): void {
        $user = Middleware::authorize('security_matrix', 'view');

        $perRole = [];
        foreach (RBAC::ROLES as $role) {
            if ($user['role'] === 'admin' || $role === $user['role']) {
                $perRole[$role] = RBAC::forRole($role);
            }
        }
        $this->sendSuccess([
            'roles'        => RBAC::ROLES,
            'role_labels'  => RBAC::ROLE_LABELS,
            'permissions'  => $perRole,
            'current_user' => ['id' => $user['id'], 'name' => $user['name'], 'role' => $user['role']],
        ]);
    }

    /** Router alias */
    public function listLogs(): void {
        $this->listAuditLogs();
    }
}
?>