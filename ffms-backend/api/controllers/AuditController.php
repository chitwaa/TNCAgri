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

    // ── Tamper evidence ──────────────────────────────────────────────────────

    /** GET /audit-logs/verify: is every entry exactly as it was written, and is none missing? */
    public function verify(): void {
        Middleware::authorize('audit_logs', 'list');
        $this->sendSuccess(self::verifyChain($this->db));
    }

    /**
     * Walk the chain in order. Each entry's hash must match its content and its "previous" link must match the entry
     * before it. The anchor (the newest hash, written down every day by the Autopilot) must still be in the chain, so even
     * cutting entries off the end is noticed. Returns ['intact', 'checked', 'unsealed', 'problem', ...].
     */
    public static function verifyChain(PDO $db): array {
        $rows = $db->query('SELECT id, user_id, action, resource_id, ip_address, details, timestamp, prev_hash, row_hash FROM audit_logs ORDER BY id ASC');
        $prev = null; $n = 0; $unsealed = 0; $problem = null; $lastId = null; $hashes = [];
        while ($r = $rows->fetch()) {
            if ($r['row_hash'] === null) { $unsealed++; continue; }        // written before the chain existed
            if ($prev !== null && $r['prev_hash'] !== $prev) {
                $problem = ['id' => (int)$r['id'], 'kind' => 'removed', 'message' => 'One or more entries just before #' . $r['id'] . ' were removed or reordered.'];
                break;
            }
            $calc = Middleware::auditHash((string)$r['prev_hash'], $r['user_id'] !== null ? (int)$r['user_id'] : null, (string)$r['action'],
                $r['resource_id'] !== null ? (int)$r['resource_id'] : null, $r['ip_address'], (string)$r['timestamp'], $r['details']);
            if (!hash_equals((string)$r['row_hash'], $calc)) {
                $problem = ['id' => (int)$r['id'], 'kind' => 'changed', 'message' => 'Entry #' . $r['id'] . ' was changed after it was written.'];
                break;
            }
            $prev = $r['row_hash']; $lastId = (int)$r['id']; $n++;
            $hashes[$r['row_hash']] = (int)$r['id'];
        }
        $anchor = null;
        try {
            $a = $db->query("SELECT v FROM app_settings WHERE k = 'audit_anchor'")->fetchColumn();
            $anchor = $a ? json_decode($a, true) : null;
        } catch (Throwable $e) {}
        if (!$problem && $anchor && !empty($anchor['hash']) && !isset($hashes[$anchor['hash']])) {
            $problem = ['id' => (int)($anchor['id'] ?? 0), 'kind' => 'truncated', 'message' => 'Entries up to #' . (int)($anchor['id'] ?? 0) . ' that were recorded on ' . ($anchor['at'] ?? 'an earlier day') . ' are no longer in the log.'];
        }
        return ['intact' => $problem === null, 'checked' => $n, 'unsealed' => $unsealed, 'problem' => $problem, 'last_id' => $lastId,
                'last_hash' => $prev, 'anchor' => $anchor, 'checked_at' => date('Y-m-d H:i:s')];
    }

    /** Write down the newest hash (done daily by the Autopilot), so removing entries from the end is noticed too. */
    public static function anchor(PDO $db): ?array {
        $r = $db->query('SELECT id, row_hash FROM audit_logs WHERE row_hash IS NOT NULL ORDER BY id DESC LIMIT 1')->fetch();
        if (!$r) return null;
        $a = ['id' => (int)$r['id'], 'hash' => $r['row_hash'], 'at' => date('Y-m-d H:i')];
        $db->prepare("INSERT INTO app_settings (k, v) VALUES ('audit_anchor', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([json_encode($a)]);
        return $a;
    }

    /**
     * Seal entries written before the chain existed (run once after migration v14: php database/seal_audit_chain.php).
     * Only the unbroken run of unsealed entries at the start is sealed; anything after the first sealed entry is left alone.
     */
    public static function sealExisting(PDO $db): int {
        if ((int)$db->query('SELECT COUNT(*) FROM audit_logs WHERE row_hash IS NOT NULL')->fetchColumn() > 0
            && (int)$db->query('SELECT COUNT(*) FROM audit_logs WHERE row_hash IS NULL AND id < (SELECT MIN(id) FROM audit_logs WHERE row_hash IS NOT NULL)')->fetchColumn() === 0) return 0;
        $first = $db->query('SELECT MIN(id) FROM audit_logs WHERE row_hash IS NOT NULL')->fetchColumn();
        $sql = 'SELECT id, user_id, action, resource_id, ip_address, details, timestamp FROM audit_logs WHERE row_hash IS NULL' . ($first ? ' AND id < ' . (int)$first : '') . ' ORDER BY id ASC';
        $rows = $db->query($sql)->fetchAll();
        $prev = Middleware::AUDIT_GENESIS; $n = 0;
        $up = $db->prepare('UPDATE audit_logs SET prev_hash = ?, row_hash = ? WHERE id = ?');
        $db->beginTransaction();
        foreach ($rows as $r) {
            $h = Middleware::auditHash($prev, $r['user_id'] !== null ? (int)$r['user_id'] : null, (string)$r['action'], $r['resource_id'] !== null ? (int)$r['resource_id'] : null,
                $r['ip_address'], (string)$r['timestamp'], $r['details']);
            $up->execute([$prev, $h, $r['id']]);
            $prev = $h; $n++;
        }
        // The first entry written after the chain began must point at the last sealed one
        if ($first && $n) {
            $f = $db->prepare('SELECT id, user_id, action, resource_id, ip_address, details, timestamp FROM audit_logs WHERE id = ?');
            $f->execute([(int)$first]);
            $r = $f->fetch();
            $h = Middleware::auditHash($prev, $r['user_id'] !== null ? (int)$r['user_id'] : null, (string)$r['action'], $r['resource_id'] !== null ? (int)$r['resource_id'] : null,
                $r['ip_address'], (string)$r['timestamp'], $r['details']);
            $up->execute([$prev, $h, $r['id']]);
            // and every later entry follows on from it
            $later = $db->prepare('SELECT id, user_id, action, resource_id, ip_address, details, timestamp FROM audit_logs WHERE id > ? AND row_hash IS NOT NULL ORDER BY id ASC');
            $later->execute([(int)$first]);
            $prev = $h;
            foreach ($later->fetchAll() as $r) {
                $h = Middleware::auditHash($prev, $r['user_id'] !== null ? (int)$r['user_id'] : null, (string)$r['action'], $r['resource_id'] !== null ? (int)$r['resource_id'] : null,
                    $r['ip_address'], (string)$r['timestamp'], $r['details']);
                $up->execute([$prev, $h, $r['id']]);
                $prev = $h;
            }
        }
        $db->commit();
        return $n;
    }
}
?>