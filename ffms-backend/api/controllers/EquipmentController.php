<?php
/**
 * FFMS Machinery & Equipment Controller
 * Database: MySQL 'ffms' (tables: equipment, equipment_maintenance, equipment_usage_logs)
 */

require_once __DIR__ . '/BaseController.php';

class EquipmentController extends BaseController {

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
            (SELECT next_due_date FROM equipment_maintenance WHERE equipment_id = e.id ORDER BY date DESC LIMIT 1) as next_maintenance_date
            FROM equipment e
            JOIN farms fm ON e.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY e.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getEquipment(int $id): void {
        $user = Middleware::authorize('equipment', 'get');
        $this->guard($user, 'equipment', $id);
        $stmt = $this->db->prepare("
            SELECT e.*, fm.name as farm_name
            FROM equipment e
            JOIN farms fm ON e.farm_id = fm.id
            WHERE e.id = ?
        ");
        $stmt->execute([$id]);
        $eq = $stmt->fetch();
        if (!$eq) {
            $this->sendError('NOT_FOUND', 'Equipment record not found in database.', 404);
        }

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

        $stmt = $this->db->prepare("
            INSERT INTO equipment (farm_id, name, type, purchase_date, fuel_type, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$farmId, $name, $type, $purchaseDate, $fuelType]);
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

        $stmt = $this->db->prepare("
            UPDATE equipment SET farm_id = ?, name = ?, type = ?, purchase_date = ?, fuel_type = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $name, $type, $purchaseDate, $fuelType, $id]);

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

        $stmt = $this->db->prepare("
            INSERT INTO equipment_usage_logs (equipment_id, date, hours_used, fuel_consumed_liters, operator_id)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$equipmentId, $date, $hours, $fuel, $operatorId]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM equipment_usage_logs WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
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