<?php
/**
 * FFMS Machinery & Equipment Controller
 * Database: MySQL 'ffms' (tables: equipment, equipment_maintenance, equipment_usage_logs)
 */

require_once __DIR__ . '/BaseController.php';

class EquipmentController extends BaseController {

    /**
     * Servicing by use, not only by date: hours run since the last service (all hours when it was never serviced),
     * against the machine's service interval. 90% of the interval is "soon", 100% is "due".
     */
    private const SERVICE = "
        (SELECT MAX(m.date) FROM equipment_maintenance m WHERE m.equipment_id = e.id) AS last_service_date,
        (SELECT COALESCE(SUM(u.hours_used), 0) FROM equipment_usage_logs u WHERE u.equipment_id = e.id
            AND u.date > COALESCE((SELECT MAX(m.date) FROM equipment_maintenance m WHERE m.equipment_id = e.id), '1000-01-01')) AS hours_since_service";

    private static function serviceState(array &$e): void {
        $iv = (float)($e['service_interval_hours'] ?? 0);
        $h = (float)($e['hours_since_service'] ?? 0);
        $e['service_due_pct'] = $iv > 0 ? (int)round($h / $iv * 100) : null;
        $e['service_state'] = $iv > 0 ? ($h >= $iv ? 'due' : ($h >= 0.9 * $iv ? 'soon' : 'ok')) : null;
        $e['hours_to_service'] = $iv > 0 ? round($iv - $h, 1) : null;
    }

    private function interval($v): ?float {
        if ($v === null || $v === '') return null;
        if (!is_numeric($v) || (float)$v < 1 || (float)$v > 100000) $this->sendError('VALIDATION_ERROR', 'The service interval must be between 1 and 100,000 hours.', 400);
        return round((float)$v, 1);
    }

    public function listEquipment(): void {
        $user = Middleware::authorize('equipment', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'e.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "e.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['type'])) {
            $where[] = "e.type = ?";
            $params[] = $_GET['type'];
        }

        $sql = "
            SELECT e.*, fm.name as farm_name,
            (SELECT COALESCE(SUM(hours_used), 0) FROM equipment_usage_logs WHERE equipment_id = e.id) as total_hours_used,
            (SELECT COALESCE(SUM(fuel_consumed_liters), 0) FROM equipment_usage_logs WHERE equipment_id = e.id) as total_fuel_consumed,
            (SELECT next_due_date FROM equipment_maintenance WHERE equipment_id = e.id ORDER BY date DESC LIMIT 1) as next_maintenance_date,
            " . self::SERVICE . "
            FROM equipment e
            JOIN farms fm ON e.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY e.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) self::serviceState($r);
        unset($r);
        $this->sendSuccess($rows);
    }

    public function getEquipment(int $id): void {
        $user = Middleware::authorize('equipment', 'get');
        $this->guard($user, 'equipment', $id);
        $stmt = $this->db->prepare("
            SELECT e.*, fm.name as farm_name, " . self::SERVICE . "
            FROM equipment e
            JOIN farms fm ON e.farm_id = fm.id
            WHERE e.id = ?
        ");
        $stmt->execute([$id]);
        $eq = $stmt->fetch();
        if (!$eq) {
            $this->sendError('NOT_FOUND', 'Equipment record not found in database.', 404);
        }
        self::serviceState($eq);

        $mStmt = $this->db->prepare("SELECT * FROM equipment_maintenance WHERE equipment_id = ? ORDER BY date DESC");
        $mStmt->execute([$id]);
        $eq['maintenance_logs'] = $mStmt->fetchAll();

        $uStmt = $this->db->prepare("
            SELECT ul.*, u.name as operator_name
            FROM equipment_usage_logs ul
            LEFT JOIN users u ON ul.operator_id = u.id
            WHERE ul.equipment_id = ?
            ORDER BY ul.date DESC
        ");
        $uStmt->execute([$id]);
        $eq['usage_logs'] = $uStmt->fetchAll();

        $this->sendSuccess($eq);
    }

    public function createEquipment(): void {
        $user = Middleware::authorize('equipment', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'name']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $name = trim($body['name']);
        $type = !empty($body['type']) ? trim($body['type']) : 'Machinery';
        $purchaseDate = !empty($body['purchase_date']) ? $body['purchase_date'] : null;
        $fuelType = !empty($body['fuel_type']) ? trim($body['fuel_type']) : 'Diesel';
        $interval = $this->interval($body['service_interval_hours'] ?? null);

        $stmt = $this->db->prepare("
            INSERT INTO equipment (farm_id, name, type, purchase_date, fuel_type, service_interval_hours, created_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$farmId, $name, $type, $purchaseDate, $fuelType, $interval]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'EQUIPMENT_CREATE', $id, "Added equipment: {$name}");

        $stmt = $this->db->prepare("SELECT * FROM equipment WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateEquipment(int $id): void {
        $user = Middleware::authorize('equipment', 'update');
        $this->guard($user, 'equipment', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM equipment WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Equipment not found.', 404);
        }

        $farmId = $body['farm_id'] ?? $existing['farm_id'];
        if ((int)$farmId !== (int)$existing['farm_id']) { $this->guardFarm($user, (int)$farmId); }
        $name = $body['name'] ?? $existing['name'];
        $type = $body['type'] ?? $existing['type'];
        $purchaseDate = array_key_exists('purchase_date', $body) ? (!empty($body['purchase_date']) ? $body['purchase_date'] : null) : $existing['purchase_date'];
        $fuelType = $body['fuel_type'] ?? $existing['fuel_type'];
        $interval = array_key_exists('service_interval_hours', $body) ? $this->interval($body['service_interval_hours']) : $existing['service_interval_hours'];

        $stmt = $this->db->prepare("
            UPDATE equipment SET farm_id = ?, name = ?, type = ?, purchase_date = ?, fuel_type = ?, service_interval_hours = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $name, $type, $purchaseDate, $fuelType, $interval, $id]);

        $stmt = $this->db->prepare("SELECT * FROM equipment WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteEquipment(int $id): void {
        $user = Middleware::authorize('equipment', 'delete');
        $this->guard($user, 'equipment', $id);
        $stmt = $this->db->prepare("DELETE FROM equipment WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'EQUIPMENT_DELETE', $id, "Deleted equipment ID {$id}");
        $this->sendSuccess(['message' => "Equipment {$id} deleted successfully."]);
    }

    public function logMaintenance(int $equipmentId): void {
        $user = Middleware::authorize('equipment_maintenance', 'create');
        $this->guard($user, 'equipment', $equipmentId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['date']);

        $date = $body['date'];
        $desc = $body['description'] ?? null;
        $cost = isset($body['cost']) ? (float)$body['cost'] : 0.0;
        $nextDue = !empty($body['next_due_date']) ? $body['next_due_date'] : null;

        $stmt = $this->db->prepare("
            INSERT INTO equipment_maintenance (equipment_id, date, description, cost, next_due_date)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$equipmentId, $date, $desc, $cost, $nextDue]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM equipment_maintenance WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function logUsage(int $equipmentId): void {
        $user = Middleware::authorize('equipment_usage_logs', 'create');
        $this->guard($user, 'equipment', $equipmentId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['date']);

        $date = $body['date'];
        $hours = isset($body['hours_used']) ? (float)$body['hours_used'] : 0.0;
        $fuel = isset($body['fuel_consumed_liters']) ? (float)$body['fuel_consumed_liters'] : 0.0;
        $operatorId = (!empty($body['operator_id']) && $user['role'] !== 'worker') ? (int)$body['operator_id'] : (int)$user['id'];

        $before = $this->serviceOf($equipmentId);
        $stmt = $this->db->prepare("
            INSERT INTO equipment_usage_logs (equipment_id, date, hours_used, fuel_consumed_liters, operator_id)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$equipmentId, $date, $hours, $fuel, $operatorId]);
        $id = (int)$this->db->lastInsertId();

        // The moment a machine reaches its service interval, the people who arrange servicing hear about it
        $after = $this->serviceOf($equipmentId);
        if ($after['service_state'] && $after['service_state'] !== 'ok' && $after['service_state'] !== $before['service_state']) {
            $this->notifyFarm((int)$after['farm_id'], 'maintenance', ($after['service_state'] === 'due' ? 'Service Due: ' : 'Service Soon: ') . "'{$after['name']}' has run "
                . round((float)$after['hours_since_service']) . " h since its last service (interval {$after['service_interval_hours']} h)", ['farm_owner', 'manager']);
        }

        $stmt = $this->db->prepare("SELECT * FROM equipment_usage_logs WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        $row['service'] = ['state' => $after['service_state'], 'hours_since_service' => (float)$after['hours_since_service'], 'interval' => $after['service_interval_hours'] !== null ? (float)$after['service_interval_hours'] : null];
        $this->sendSuccess($row, 201);
    }

    private function serviceOf(int $equipmentId): array {
        $st = $this->db->prepare("SELECT e.id, e.farm_id, e.name, e.service_interval_hours, " . self::SERVICE . " FROM equipment e WHERE e.id = ?");
        $st->execute([$equipmentId]);
        $e = $st->fetch() ?: [];
        self::serviceState($e);
        return $e;
    }

    /** Router alias */
    public function addMaintenance(int $equipmentId): void {
        $this->logMaintenance($equipmentId);
    }

    /** Router alias */
    public function addUsageLog(int $equipmentId): void {
        $this->logUsage($equipmentId);
    }
}
?>