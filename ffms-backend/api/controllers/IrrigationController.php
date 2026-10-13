<?php
/**
 * FFMS Irrigation Management Controller
 * Database: MySQL 'ffms' (tables: irrigation_systems, irrigation_schedules, fields)
 */

require_once __DIR__ . '/BaseController.php';

class IrrigationController extends BaseController {

    public function listSystems(): void {
        $user = Middleware::authorize('irrigation_systems', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'f.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "f.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['status'])) {
            $where[] = "i.status = ?";
            $params[] = $_GET['status'];
        }

        $sql = "
            SELECT i.*, f.name as field_name, f.size_hectares, fm.name as farm_name,
            (SELECT COUNT(*) FROM irrigation_schedules WHERE system_id = i.id) as schedules_count,
            (SELECT COALESCE(SUM(water_used_liters), 0) FROM irrigation_schedules WHERE system_id = i.id) as total_water_used_liters
            FROM irrigation_systems i
            JOIN fields f ON i.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY i.id ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getSystem(int $id): void {
        $user = Middleware::authorize('irrigation_systems', 'get');
        $this->guard($user, 'system', $id);
        $stmt = $this->db->prepare("
            SELECT i.*, f.name as field_name, f.size_hectares, fm.name as farm_name
            FROM irrigation_systems i
            JOIN fields f ON i.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
            WHERE i.id = ?
        ");
        $stmt->execute([$id]);
        $sys = $stmt->fetch();
        if (!$sys) {
            $this->sendError('NOT_FOUND', 'Irrigation system not found in database.', 404);
        }

        $sStmt = $this->db->prepare("SELECT * FROM irrigation_schedules WHERE system_id = ? ORDER BY scheduled_date DESC");
        $sStmt->execute([$id]);
        $sys['schedules'] = $sStmt->fetchAll();

        $this->sendSuccess($sys);
    }

    public function createSystem(): void {
        $user = Middleware::authorize('irrigation_systems', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['field_id', 'type']);

        $fieldId = (int)$body['field_id'];
        $this->guard($user, 'field', $fieldId);
        $type = $this->listValue($user, 'irrigation_type', $body, 'type', 'drip');
        $waterSource = !empty($body['water_source']) ? trim($body['water_source']) : 'Borehole';
        $status = in_array($body['status'] ?? '', ['active', 'inactive', 'maintenance']) ? $body['status'] : 'active';

        $stmt = $this->db->prepare("
            INSERT INTO irrigation_systems (field_id, type, water_source, status, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$fieldId, $type, $waterSource, $status]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM irrigation_systems WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function listSchedules(): void {
        $user = Middleware::authorize('irrigation_schedules', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'f.farm_id');
        if (!empty($_GET['system_id'])) {
            $where[] = "s.system_id = ?";
            $params[] = (int)$_GET['system_id'];
        }
        if (!empty($_GET['farm_id'])) {
            $where[] = "f.farm_id = ?";
            $params[] = (int)$_GET['farm_id'];
        }

        $sql = "
            SELECT s.*, i.type as system_type, f.name as field_name, fm.name as farm_name
            FROM irrigation_schedules s
            JOIN irrigation_systems i ON s.system_id = i.id
            JOIN fields f ON i.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY s.scheduled_date DESC, s.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    /** Router entry for POST /irrigation-schedules (system_id in body) */
    public function createSchedule(): void {
        $body = $this->getJsonBody();
        if (empty($body['system_id'])) {
            $this->sendError('VALIDATION_ERROR', 'system_id is required.', 400);
        }
        $this->createScheduleForSystem((int)$body['system_id']);
    }

    public function createScheduleForSystem(int $systemId): void {
        $user = Middleware::authorize('irrigation_schedules', 'create');
        $this->guard($user, 'system', $systemId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['scheduled_date']);

        $date = $body['scheduled_date'];
        $duration = isset($body['duration_minutes']) ? (int)$body['duration_minutes'] : null;
        $water = isset($body['water_used_liters']) ? (float)$body['water_used_liters'] : null;
        $cost = isset($body['cost']) ? (float)$body['cost'] : null;

        $stmt = $this->db->prepare("
            INSERT INTO irrigation_schedules (system_id, scheduled_date, duration_minutes, water_used_liters, cost, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$systemId, $date, $duration, $water, $cost]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM irrigation_schedules WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateSystem(int $id): void {
        $user = Middleware::authorize('irrigation_systems', 'update');
        $this->guard($user, 'system', $id);
        $body = $this->getJsonBody();
        if (!empty($body['field_id'])) { $this->guard($user, 'field', (int)$body['field_id']); }

        $stmt = $this->db->prepare("SELECT id FROM irrigation_systems WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            $this->sendError('NOT_FOUND', 'Irrigation system not found.', 404);
        }

        if (array_key_exists('type', $body) || array_key_exists('type_other', $body)) $body['type'] = $this->listValue($user, 'irrigation_type', $body, 'type', 'drip');
        $fields = [];
        $params = [];
        foreach (['field_id', 'type', 'water_source', 'status'] as $field) {
            if (array_key_exists($field, $body)) {
                $fields[] = "{$field} = ?";
                $params[] = $body[$field];
            }
        }
        if (empty($fields)) {
            $this->sendError('VALIDATION_ERROR', 'No fields to update.', 400);
        }
        $params[] = $id;
        $stmt = $this->db->prepare("UPDATE irrigation_systems SET " . implode(', ', $fields) . " WHERE id = ?");
        $stmt->execute($params);

        $this->getSystem($id);
    }

    public function deleteSystem(int $id): void {
        $user = Middleware::authorize('irrigation_systems', 'delete');
        $this->guard($user, 'system', $id);
        $stmt = $this->db->prepare("DELETE FROM irrigation_systems WHERE id = ?");
        $stmt->execute([$id]);
        Middleware::logAudit($user['id'], 'IRRIGATION_SYSTEM_DELETE', $id, "Deleted irrigation system ID {$id}");
        $this->sendSuccess(['message' => "Irrigation system {$id} deleted."]);
    }

    public function deleteSchedule(int $id): void {
        $user = Middleware::authorize('irrigation_schedules', 'delete');
        $this->guard($user, 'schedule', $id);
        $stmt = $this->db->prepare("DELETE FROM irrigation_schedules WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess(['message' => "Irrigation schedule {$id} deleted."]);
    }
}
?>