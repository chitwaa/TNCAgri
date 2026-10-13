<?php
/**
 * FFMS Crop Harvest Management Controller
 * Database: MySQL 'ffms' (tables: harvests, crops, fields)
 */

require_once __DIR__ . '/BaseController.php';

class HarvestController extends BaseController {

    /**
     * Where each harvest went: still in store, already sold, and what is left to sell. Sales count every order;
     * what is left is the net harvest (after losses) minus what has been sold.
     */
    private const FLOW = "
        COALESCE((SELECT SUM(ws.quantity_kg) FROM warehouse_stock ws WHERE ws.harvest_id = h.id AND ws.date_out IS NULL), 0) AS in_store_kg,
        (SELECT w.name FROM warehouse_stock ws JOIN warehouses w ON w.id = ws.warehouse_id WHERE ws.harvest_id = h.id ORDER BY ws.id DESC LIMIT 1) AS store_name,
        COALESCE((SELECT SUM(so.quantity_kg) FROM sales_orders so WHERE so.harvest_id = h.id), 0) AS sold_kg,
        GREATEST(h.quantity_kg - COALESCE(h.losses_kg, 0) - COALESCE((SELECT SUM(so.quantity_kg) FROM sales_orders so WHERE so.harvest_id = h.id), 0), 0) AS available_kg";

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
            SELECT h.*, c.crop_name, c.variety, c.status AS crop_status, f.name as field_name, fm.name as farm_name, f.farm_id, " . self::FLOW . "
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
            SELECT h.*, c.crop_name, c.variety, f.name as field_name, fm.name as farm_name, " . self::FLOW . "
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

    /**
     * Record a harvest. Two things happen with it, so nobody has to enter them twice:
     *   - the crop's yield is updated, and the crop is marked harvested unless this was only one pick of several
     *     ("final": false, e.g. tomatoes picked weekly);
     *   - when a store is chosen, the net harvest (after losses) goes straight into it as stock, provided it fits.
     */
    public function createHarvest(): void {
        $user = Middleware::authorize('harvests', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['crop_id', 'harvest_date', 'quantity_kg']);

        $cropId = (int)$body['crop_id'];
        $farmId = $this->guard($user, 'crop', $cropId);
        $harvestDate = $body['harvest_date'];
        $qty = (float)$body['quantity_kg'];
        if ($qty <= 0) $this->sendError('VALIDATION_ERROR', 'The harvested quantity must be more than zero.', 400);
        $grade = !empty($body['grade']) ? trim($body['grade']) : 'Grade A';
        $losses = isset($body['losses_kg']) && $body['losses_kg'] !== '' ? max(0.0, (float)$body['losses_kg']) : 0.0;
        if ($losses > $qty) $this->sendError('VALIDATION_ERROR', 'Losses cannot be more than the quantity harvested.', 400);
        $final = !array_key_exists('final', $body) || !empty($body['final']);
        $this->harvestable($cropId, (string)$harvestDate);
        $storage = !empty($body['storage_location']) ? trim($body['storage_location']) : 'Warehouse';

        // Straight into a store?
        $warehouseId = !empty($body['warehouse_id']) ? (int)$body['warehouse_id'] : null;
        $store = null; $net = round($qty - $losses, 2);
        if ($warehouseId) {
            if (!RBAC::allows($user['role'], 'warehouse_stock', 'create')) $this->sendError('FORBIDDEN', 'Your role cannot put produce into a store. Record the harvest without choosing a store.', 403);
            if ($this->guard($user, 'warehouse', $warehouseId) !== $farmId) $this->sendError('VALIDATION_ERROR', 'That store belongs to a different farm than the crop.', 400);
            $st = $this->db->prepare('SELECT w.name, w.capacity_kg, w.type, COALESCE((SELECT SUM(ws.quantity_kg) FROM warehouse_stock ws WHERE ws.warehouse_id = w.id AND ws.date_out IS NULL), 0) AS stored FROM warehouses w WHERE w.id = ?');
            $st->execute([$warehouseId]);
            $store = $st->fetch();
            if ($store['capacity_kg'] !== null && (float)$store['capacity_kg'] > 0) {
                $free = (float)$store['capacity_kg'] - (float)$store['stored'];
                if ($net > $free + 0.001) {
                    $this->sendError('STORE_FULL', $store['name'] . ' has room for ' . number_format(max(0, $free)) . ' kg, but this harvest is ' . number_format($net) . ' kg after losses. Choose another store, or record the harvest without storing it.', 400);
                }
            }
            $storage = $store['name'];
        }

        $harvestId = 0;
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                INSERT INTO harvests (crop_id, harvest_date, quantity_kg, grade, losses_kg, storage_location)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$cropId, $harvestDate, $qty, $grade, $losses, $storage]);
            $harvestId = (int)$this->db->lastInsertId();

            // The crop's recorded yield always follows its harvests; its status only changes on the last pick
            $cUpdate = $this->db->prepare("
                UPDATE crops SET
                    status = IF(?, 'harvested', status),
                    actual_harvest_date = IF(?, ?, actual_harvest_date),
                    yield_kg = (SELECT COALESCE(SUM(quantity_kg), 0) FROM harvests WHERE crop_id = ?)
                WHERE id = ?
            ");
            $cUpdate->execute([$final ? 1 : 0, $final ? 1 : 0, $harvestDate, $cropId, $cropId]);

            if ($warehouseId && $net > 0) {
                $this->db->prepare('INSERT INTO warehouse_stock (warehouse_id, harvest_id, quantity_kg, date_in, spoilage_kg) VALUES (?, ?, ?, ?, 0)')
                    ->execute([$warehouseId, $harvestId, $net, $harvestDate]);
            }
            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->sendError('HARVEST_FAILED', "Failed to record harvest: " . $e->getMessage(), 500);
        }

        Middleware::logAudit($user['id'], 'HARVEST_CREATE', $harvestId, "Logged harvest of {$qty} kg for Crop ID {$cropId}" . ($store ? ", {$net} kg into {$store['name']}" : '') . ($final ? '' : ' (one pick of several)'));

        $stmt = $this->db->prepare("SELECT h.*, " . self::FLOW . " FROM harvests h WHERE h.id = ?");
        $stmt->execute([$harvestId]);
        $row = $stmt->fetch();
        $row['crop_closed'] = $final;
        if ($store) $row['stored'] = ['warehouse' => $store['name'], 'kg' => $net,
            'free_after_kg' => $store['capacity_kg'] !== null ? round((float)$store['capacity_kg'] - (float)$store['stored'] - $net, 2) : null];
        $this->sendSuccess($row, 201);
    }

    public function updateHarvest(int $id): void {
        $user = Middleware::authorize('harvests', 'update');
        $this->guard($user, 'harvest', $id);
        $body = $this->getJsonBody();
        if (!empty($body['crop_id'])) { $this->guard($user, 'crop', (int)$body['crop_id']); }

        $stmt = $this->db->prepare("SELECT * FROM harvests WHERE id = ?");
        $stmt->execute([$id]);
        $old = $stmt->fetch();
        if (!$old) {
            $this->sendError('NOT_FOUND', 'Harvest record not found.', 404);
        }
        if (array_key_exists('crop_id', $body) || array_key_exists('harvest_date', $body)) {
            $this->harvestable((int)($body['crop_id'] ?? $old['crop_id']), (string)($body['harvest_date'] ?? $old['harvest_date']));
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
        $this->syncCropYield($id);

        $stmt = $this->db->prepare("SELECT * FROM harvests WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    /**
     * Only a crop that was planted and is growing (or already harvested, for a late pick) can have a harvest, and not
     * before it was planted or in the future: a Planned or Failed crop has no harvest (CropController::lifecycle).
     */
    private function harvestable(int $cropId, string $date): void {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) $this->sendError('VALIDATION_ERROR', 'The harvest date must be written as YYYY-MM-DD.', 400);
        $c = $this->db->prepare('SELECT crop_name, status, planting_date FROM crops WHERE id = ?');
        $c->execute([$cropId]);
        $crop = $c->fetch();
        if (!$crop) $this->sendError('NOT_FOUND', 'Crop not found.', 404);
        if ($crop['status'] === 'planned') $this->sendError('VALIDATION_ERROR', "{$crop['crop_name']} is still Planned, so it cannot have a harvest. Mark it Growing once it is planted.", 400, ['field' => 'crop_id']);
        if ($crop['status'] === 'failed') $this->sendError('VALIDATION_ERROR', "{$crop['crop_name']} is marked Failed, so it has no harvest. If part of it was harvested, change its status first.", 400, ['field' => 'crop_id']);
        if ($date > date('Y-m-d')) $this->sendError('VALIDATION_ERROR', 'The harvest date is in the future.', 400, ['field' => 'harvest_date']);
        if ($crop['planting_date'] && $date < $crop['planting_date']) {
            $this->sendError('VALIDATION_ERROR', "The harvest date is before {$crop['crop_name']} was planted ({$crop['planting_date']}).", 400, ['field' => 'harvest_date']);
        }
    }

    /** The crop's recorded yield is the sum of its harvests: keep it that way after an edit. */
    private function syncCropYield(int $harvestId): void {
        $c = $this->db->prepare('SELECT crop_id FROM harvests WHERE id = ?');
        $c->execute([$harvestId]);
        $cropId = (int)$c->fetchColumn();
        if ($cropId) $this->db->prepare('UPDATE crops SET yield_kg = (SELECT COALESCE(SUM(quantity_kg), 0) FROM harvests WHERE crop_id = ?) WHERE id = ?')->execute([$cropId, $cropId]);
    }

    public function deleteHarvest(int $id): void {
        $user = Middleware::authorize('harvests', 'delete');
        $this->guard($user, 'harvest', $id);
        $c = $this->db->prepare('SELECT crop_id FROM harvests WHERE id = ?');
        $c->execute([$id]);
        $cropId = (int)$c->fetchColumn();
        $stmt = $this->db->prepare("DELETE FROM harvests WHERE id = ?");
        $stmt->execute([$id]);
        if ($cropId) $this->db->prepare('UPDATE crops SET yield_kg = (SELECT COALESCE(SUM(quantity_kg), 0) FROM harvests WHERE crop_id = ?) WHERE id = ?')->execute([$cropId, $cropId]);
        Middleware::logAudit($user['id'], 'HARVEST_DELETE', $id, "Deleted harvest ID {$id}");
        $this->sendSuccess(['message' => "Harvest {$id} deleted."]);
    }
}
?>