<?php
/**
 * FFMS Storage Warehouses & Silos Controller
 * Database: MySQL 'ffms' (tables: warehouses, warehouse_stock, harvests)
 */

require_once __DIR__ . '/BaseController.php';

class WarehouseController extends BaseController {

    public function listWarehouses(): void {
        $user = Middleware::authorize('warehouses', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'w.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "w.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }

        $sql = "
            SELECT w.*, fm.name as farm_name,
            (SELECT COALESCE(SUM(quantity_kg), 0) FROM warehouse_stock WHERE warehouse_id = w.id AND date_out IS NULL) as current_stored_kg,
            (SELECT COALESCE(SUM(spoilage_kg), 0) FROM warehouse_stock WHERE warehouse_id = w.id) as total_spoilage_kg
            FROM warehouses w
            JOIN farms fm ON w.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY w.id ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $warehouses = $stmt->fetchAll();

        // Calculate utilization % dynamically
        foreach ($warehouses as &$wh) {
            $cap = (float)$wh['capacity_kg'];
            $stored = (float)$wh['current_stored_kg'];
            $wh['utilization_pct'] = $cap > 0 ? min(100, round(($stored / $cap) * 100, 1)) : 0;
        }

        $this->sendSuccess($warehouses);
    }

    public function getWarehouse(int $id): void {
        $user = Middleware::authorize('warehouses', 'get');
        $this->guard($user, 'warehouse', $id);
        $stmt = $this->db->prepare("
            SELECT w.*, fm.name as farm_name,
            (SELECT COALESCE(SUM(quantity_kg), 0) FROM warehouse_stock WHERE warehouse_id = w.id AND date_out IS NULL) as current_stored_kg
            FROM warehouses w
            JOIN farms fm ON w.farm_id = fm.id
            WHERE w.id = ?
        ");
        $stmt->execute([$id]);
        $wh = $stmt->fetch();
        if (!$wh) {
            $this->sendError('NOT_FOUND', 'Warehouse not found in database.', 404);
        }

        $sStmt = $this->db->prepare("
            SELECT ws.*, c.crop_name, h.grade, h.harvest_date
            FROM warehouse_stock ws
            JOIN harvests h ON ws.harvest_id = h.id
            JOIN crops c ON h.crop_id = c.id
            WHERE ws.warehouse_id = ?
            ORDER BY ws.date_in DESC
        ");
        $sStmt->execute([$id]);
        $wh['stock_entries'] = $sStmt->fetchAll();

        $this->sendSuccess($wh);
    }

    public function createWarehouse(): void {
        $user = Middleware::authorize('warehouses', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'name', 'capacity_kg']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $name = trim($body['name']);
        $cap = (float)$body['capacity_kg'];
        $type = in_array($body['type'] ?? '', ['dry', 'cold']) ? $body['type'] : 'dry';

        $stmt = $this->db->prepare("
            INSERT INTO warehouses (farm_id, name, capacity_kg, type)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$farmId, $name, $cap, $type]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'WAREHOUSE_CREATE', $id, "Added warehouse: {$name} ({$cap} kg)");

        $stmt = $this->db->prepare("SELECT * FROM warehouses WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateWarehouse(int $id): void {
        $user = Middleware::authorize('warehouses', 'update');
        $this->guard($user, 'warehouse', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM warehouses WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Warehouse not found in database.', 404);
        }

        $farmId = $body['farm_id'] ?? $existing['farm_id'];
        if ((int)$farmId !== (int)$existing['farm_id']) { $this->guardFarm($user, (int)$farmId); }
        $name = $body['name'] ?? $existing['name'];
        $cap = isset($body['capacity_kg']) ? (float)$body['capacity_kg'] : $existing['capacity_kg'];
        $type = isset($body['type']) && in_array($body['type'], ['dry', 'cold']) ? $body['type'] : $existing['type'];

        $stmt = $this->db->prepare("
            UPDATE warehouses SET farm_id = ?, name = ?, capacity_kg = ?, type = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $name, $cap, $type, $id]);

        $stmt = $this->db->prepare("SELECT * FROM warehouses WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteWarehouse(int $id): void {
        $user = Middleware::authorize('warehouses', 'delete');
        $this->guard($user, 'warehouse', $id);
        $stmt = $this->db->prepare("DELETE FROM warehouses WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'WAREHOUSE_DELETE', $id, "Deleted warehouse ID {$id}");
        $this->sendSuccess(['message' => "Warehouse {$id} deleted successfully."]);
    }

    public function addStock(int $warehouseId): void {
        $user = Middleware::authorize('warehouse_stock', 'create');
        $whFarm = $this->guard($user, 'warehouse', $warehouseId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['harvest_id', 'quantity_kg', 'date_in']);

        $harvestId = (int)$body['harvest_id'];
        if (Scope::farmOf('harvest', $harvestId) !== $whFarm) {
            $this->sendError('VALIDATION_ERROR', 'That harvest belongs to a different farm than this warehouse.', 400);
        }
        $qty = (float)$body['quantity_kg'];
        $dateIn = $body['date_in'];
        $spoilage = isset($body['spoilage_kg']) ? (float)$body['spoilage_kg'] : 0.0;

        $stmt = $this->db->prepare("
            INSERT INTO warehouse_stock (warehouse_id, harvest_id, quantity_kg, date_in, spoilage_kg)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$warehouseId, $harvestId, $qty, $dateIn, $spoilage]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM warehouse_stock WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function listStock(int $warehouseId): void {
        $user = Middleware::authorize('warehouse_stock', 'list');
        $this->guard($user, 'warehouse', $warehouseId);
        $stmt = $this->db->prepare("
            SELECT ws.*, c.crop_name, h.grade, h.harvest_date
            FROM warehouse_stock ws
            JOIN harvests h ON ws.harvest_id = h.id
            JOIN crops c ON h.crop_id = c.id
            WHERE ws.warehouse_id = ?
            ORDER BY ws.date_in DESC
        ");
        $stmt->execute([$warehouseId]);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function updateStock(int $id): void {
        $user = Middleware::authorize('warehouse_stock', 'update');
        $this->guard($user, 'wstock', $id);
        $body = $this->getJsonBody();

        $fields = [];
        $params = [];
        foreach (['quantity_kg', 'date_in', 'date_out', 'spoilage_kg'] as $field) {
            if (array_key_exists($field, $body)) {
                $fields[] = "{$field} = ?";
                $params[] = $body[$field];
            }
        }
        if (empty($fields)) {
            $this->sendError('VALIDATION_ERROR', 'No fields to update.', 400);
        }
        $params[] = $id;
        $stmt = $this->db->prepare("UPDATE warehouse_stock SET " . implode(', ', $fields) . " WHERE id = ?");
        $stmt->execute($params);

        $stmt = $this->db->prepare("SELECT * FROM warehouse_stock WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteStock(int $id): void {
        $user = Middleware::authorize('warehouse_stock', 'delete');
        $this->guard($user, 'wstock', $id);
        $stmt = $this->db->prepare("DELETE FROM warehouse_stock WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess(['message' => "Warehouse stock entry {$id} deleted."]);
    }
}
?>