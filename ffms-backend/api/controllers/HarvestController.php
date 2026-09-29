<?php
/**
 * FFMS Crop Harvest Management Controller
 * Database: MySQL 'ffms' (tables: harvests, crops, fields)
 */

require_once __DIR__ . '/BaseController.php';

class HarvestController extends BaseController {

    public function listHarvests(): void {
        $user = Middleware::authorize('harvests', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'f.farm_id');

        if (!empty($_GET['crop_id'])) {
            $where[] = "h.crop_id = ?";
            $params[] = $_GET['crop_id'];
        }
        if (!empty($_GET['farm_id'])) {
            $where[] = "f.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }

        $sql = "
            SELECT h.*, c.crop_name, c.variety, f.name as field_name, fm.name as farm_name
            FROM harvests h
            JOIN crops c ON h.crop_id = c.id
            JOIN fields f ON c.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY h.harvest_date DESC, h.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getHarvest(int $id): void {
        $user = Middleware::authorize('harvests', 'get');
        $this->guard($user, 'harvest', $id);
        $stmt = $this->db->prepare("
            SELECT h.*, c.crop_name, c.variety, f.name as field_name, fm.name as farm_name
            FROM harvests h
            JOIN crops c ON h.crop_id = c.id
            JOIN fields f ON c.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
            WHERE h.id = ?
        ");
        $stmt->execute([$id]);
        $h = $stmt->fetch();
        if (!$h) {
            $this->sendError('NOT_FOUND', 'Harvest record not found.', 404);
        }
        $this->sendSuccess($h);
    }

    public function createHarvest(): void {
        $user = Middleware::authorize('harvests', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['crop_id', 'harvest_date', 'quantity_kg']);

        $cropId = (int)$body['crop_id'];
        $this->guard($user, 'crop', $cropId);
        $harvestDate = $body['harvest_date'];
        $qty = (float)$body['quantity_kg'];
        $grade = !empty($body['grade']) ? trim($body['grade']) : 'Grade A';
        $losses = isset($body['losses_kg']) ? (float)$body['losses_kg'] : 0.0;
        $storage = !empty($body['storage_location']) ? trim($body['storage_location']) : 'Warehouse';

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                INSERT INTO harvests (crop_id, harvest_date, quantity_kg, grade, losses_kg, storage_location)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$cropId, $harvestDate, $qty, $grade, $losses, $storage]);
            $harvestId = (int)$this->db->lastInsertId();

            // Automatically update crop status and recorded yield
            $cUpdate = $this->db->prepare("
                UPDATE crops SET 
                    status = 'harvested', 
                    actual_harvest_date = ?, 
                    yield_kg = (SELECT COALESCE(SUM(quantity_kg), 0) FROM harvests WHERE crop_id = ?)
                WHERE id = ?
            ");
            $cUpdate->execute([$harvestDate, $cropId, $cropId]);

            $this->db->commit();

            Middleware::logAudit($user['id'], 'HARVEST_CREATE', $harvestId, "Logged harvest of {$qty} kg for Crop ID {$cropId}");

            $stmt = $this->db->prepare("SELECT * FROM harvests WHERE id = ?");
            $stmt->execute([$harvestId]);
            $this->sendSuccess($stmt->fetch(), 201);

        } catch (Exception $e) {
            $this->db->rollBack();
            $this->sendError('HARVEST_FAILED', "Failed to record harvest: " . $e->getMessage(), 500);
        }
    }

    public function updateHarvest(int $id): void {
        $user = Middleware::authorize('harvests', 'update');
        $this->guard($user, 'harvest', $id);
        $body = $this->getJsonBody();
        if (!empty($body['crop_id'])) { $this->guard($user, 'crop', (int)$body['crop_id']); }

        $stmt = $this->db->prepare("SELECT * FROM harvests WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            $this->sendError('NOT_FOUND', 'Harvest record not found.', 404);
        }

        $fields = [];
        $params = [];
        foreach (['crop_id', 'harvest_date', 'quantity_kg', 'grade', 'losses_kg', 'storage_location'] as $field) {
            if (array_key_exists($field, $body)) {
                $fields[] = "{$field} = ?";
                $params[] = $body[$field];
            }
        }
        if (empty($fields)) {
            $this->sendError('VALIDATION_ERROR', 'No fields to update.', 400);
        }
        $params[] = $id;
        $stmt = $this->db->prepare("UPDATE harvests SET " . implode(', ', $fields) . " WHERE id = ?");
        $stmt->execute($params);

        $stmt = $this->db->prepare("SELECT * FROM harvests WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteHarvest(int $id): void {
        $user = Middleware::authorize('harvests', 'delete');
        $this->guard($user, 'harvest', $id);
        $stmt = $this->db->prepare("DELETE FROM harvests WHERE id = ?");
        $stmt->execute([$id]);
        Middleware::logAudit($user['id'], 'HARVEST_DELETE', $id, "Deleted harvest ID {$id}");
        $this->sendSuccess(['message' => "Harvest {$id} deleted."]);
    }
}
?>