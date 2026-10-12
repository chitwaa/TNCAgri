<?php
/**
 * FFMS Crop Management & Prediction Controller
 * Database: MySQL 'ffms' (tables: crops, crop_activities, fields, farms)
 */

require_once __DIR__ . '/BaseController.php';

class CropController extends BaseController {

    public function listCrops(): void {
        $user = Middleware::authorize('crops', 'list');
        
        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'f.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "f.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['field_id'])) {
            $where[] = "c.field_id = ?";
            $params[] = $_GET['field_id'];
        }
        if (!empty($_GET['status'])) {
            $where[] = "c.status = ?";
            $params[] = $_GET['status'];
        }
        if (!empty($_GET['search'])) {
            $where[] = "(c.crop_name LIKE ? OR c.variety LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT c.*, f.name as field_name, f.size_hectares, f.soil_type, fm.name as farm_name, fm.id as farm_id
            FROM crops c
            JOIN fields f ON c.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY c.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $crops = $stmt->fetchAll();
        // The predicted harvest of each crop (same method as GET /crops/{id}/prediction)
        foreach ($crops as &$c) $c['expected_yield_kg'] = $this->expectedYieldKg($user, $c);
        unset($c);
        $this->sendSuccess($crops);
    }

    public function getCrop(int $id): void {
        $user = Middleware::authorize('crops', 'get');
        $this->guard($user, 'crop', $id);
        $stmt = $this->db->prepare("
            SELECT c.*, f.name as field_name, f.size_hectares, f.soil_type, fm.name as farm_name, fm.id as farm_id
            FROM crops c
            JOIN fields f ON c.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
            WHERE c.id = ?
        ");
        $stmt->execute([$id]);
        $crop = $stmt->fetch();
        if (!$crop) {
            $this->sendError('NOT_FOUND', 'Crop record not found in database.', 404);
        }
        $crop['expected_yield_kg'] = $this->expectedYieldKg($user, $crop);

        // Get activities from database
        $actStmt = $this->db->prepare("SELECT * FROM crop_activities WHERE crop_id = ? ORDER BY date DESC");
        $actStmt->execute([$id]);
        $crop['activities'] = $actStmt->fetchAll();

        // Get harvests if any
        $hStmt = $this->db->prepare("SELECT * FROM harvests WHERE crop_id = ? ORDER BY harvest_date DESC");
        $hStmt->execute([$id]);
        $crop['harvests'] = $hStmt->fetchAll();

        $this->sendSuccess($crop);
    }

    public function createCrop(): void {
        $user = Middleware::authorize('crops', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['field_id', 'crop_name']);

        $fieldId = (int)$body['field_id'];
        $this->guard($user, 'field', $fieldId);
        $cropName = trim($body['crop_name']);
        $variety = !empty($body['variety']) ? trim($body['variety']) : null;
        $plantingDate = !empty($body['planting_date']) ? $body['planting_date'] : null;
        $density = !empty($body['planting_density']) ? $body['planting_density'] : null;
        $areaHa = $this->cropArea($body['area_ha'] ?? null, $fieldId);
        $expectedHarvest = !empty($body['expected_harvest_date']) ? $body['expected_harvest_date'] : null;
        $status = in_array($body['status'] ?? '', ['planned', 'growing', 'harvested', 'failed']) ? $body['status'] : 'planned';

        $stmt = $this->db->prepare("
            INSERT INTO crops (field_id, crop_name, variety, planting_date, planting_density, area_ha, expected_harvest_date, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$fieldId, $cropName, $variety, $plantingDate, $density, $areaHa, $expectedHarvest, $status]);
        $cropId = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'CROP_CREATE', $cropId, "Planted crop {$cropName} on Field ID {$fieldId}");

        $stmt = $this->db->prepare("SELECT * FROM crops WHERE id = ?");
        $stmt->execute([$cropId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    /** Area planted, in hectares: blank means the whole field; it cannot be more than the field itself. */
    private function cropArea($value, int $fieldId): ?float {
        if ($value === null || $value === '') return null;
        if (!is_numeric($value) || (float)$value <= 0) $this->sendError('VALIDATION_ERROR', 'Area planted must be a number above zero (or left blank for the whole field).', 400);
        $size = $this->db->prepare('SELECT size_hectares FROM fields WHERE id = ?');
        $size->execute([$fieldId]);
        $max = (float)$size->fetchColumn();
        if ($max > 0 && (float)$value > $max + 0.005) $this->sendError('VALIDATION_ERROR', 'The area planted (' . $value . ' ha) is more than the field (' . $max . ' ha).', 400);
        return round((float)$value, 2);
    }

    public function updateCrop(int $id): void {
        $user = Middleware::authorize('crops', 'update');
        $this->guard($user, 'crop', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM crops WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Crop not found in database.', 404);
        }

        $fieldId = $body['field_id'] ?? $existing['field_id'];
        if ((int)$fieldId !== (int)$existing['field_id']) { $this->guard($user, 'field', (int)$fieldId); }
        $cropName = $body['crop_name'] ?? $existing['crop_name'];
        $variety = array_key_exists('variety', $body) ? (!empty($body['variety']) ? $body['variety'] : null) : $existing['variety'];
        $plantingDate = array_key_exists('planting_date', $body) ? $body['planting_date'] : $existing['planting_date'];
        $density = array_key_exists('planting_density', $body) ? $body['planting_density'] : $existing['planting_density'];
        $areaHa = array_key_exists('area_ha', $body) ? $this->cropArea($body['area_ha'], (int)$fieldId) : $existing['area_ha'];
        $expectedHarvest = array_key_exists('expected_harvest_date', $body) ? $body['expected_harvest_date'] : $existing['expected_harvest_date'];
        $status = isset($body['status']) && in_array($body['status'], ['planned', 'growing', 'harvested', 'failed']) ? $body['status'] : $existing['status'];
        $actualHarvest = array_key_exists('actual_harvest_date', $body) ? (!empty($body['actual_harvest_date']) ? $body['actual_harvest_date'] : null) : $existing['actual_harvest_date'];
        $yieldKg = isset($body['yield_kg']) ? (float)$body['yield_kg'] : $existing['yield_kg'];

        $stmt = $this->db->prepare("
            UPDATE crops SET 
                field_id = ?, crop_name = ?, variety = ?, planting_date = ?, 
                planting_density = ?, area_ha = ?, expected_harvest_date = ?, status = ?, 
                actual_harvest_date = ?, yield_kg = ?
            WHERE id = ?
        ");
        $stmt->execute([$fieldId, $cropName, $variety, $plantingDate, $density, $areaHa, $expectedHarvest, $status, $actualHarvest, $yieldKg, $id]);

        $stmt = $this->db->prepare("SELECT * FROM crops WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteCrop(int $id): void {
        $user = Middleware::authorize('crops', 'delete');
        $this->guard($user, 'crop', $id);
        $stmt = $this->db->prepare("DELETE FROM crops WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'CROP_DELETE', $id, "Deleted crop record ID {$id}");
        $this->sendSuccess(['message' => "Crop {$id} deleted successfully."]);
    }

    // --- Activities ---

    public function listActivities(int $cropId): void {
        $user = Middleware::authorize('crop_activities', 'list');
        $this->guard($user, 'crop', $cropId);
        $stmt = $this->db->prepare("SELECT a.*, i.item_name FROM crop_activities a LEFT JOIN inventory_items i ON i.id = a.item_id WHERE a.crop_id = ? ORDER BY a.date DESC, a.id DESC");
        $stmt->execute([$cropId]);
        $this->sendSuccess($stmt->fetchAll());
    }

    /**
     * Record work done on a crop. When a product from stock was used (a spray, fertiliser), it comes out of inventory in
     * the same transaction, with a stock movement, and its value is kept on the activity so the crop's real input cost
     * is known (Reports > Profitability). Nothing is half-saved: not enough stock means nothing is recorded.
     */
    public function createActivity(int $cropId): void {
        $user = Middleware::authorize('crop_activities', 'create');
        $farmId = $this->guard($user, 'crop', $cropId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['type', 'date']);

        $type = in_array($body['type'], ['fertilizer', 'spray', 'weeding', 'other']) ? $body['type'] : 'other';
        $date = $body['date'];
        $notes = isset($body['notes']) && trim((string)$body['notes']) !== '' ? mb_substr(trim((string)$body['notes']), 0, 2000) : null;
        $itemId = !empty($body['item_id']) ? (int)$body['item_id'] : null;
        $qty = isset($body['quantity']) && $body['quantity'] !== '' && $body['quantity'] !== null ? (float)$body['quantity'] : null;
        if ($itemId && !RBAC::allows($user['role'], 'inventory', 'stock_movement')) {
            $this->sendError('FORBIDDEN', 'Your role cannot take stock out of inventory. Record the activity without a product, or ask a manager.', 403);
        }
        if ($itemId && ($qty === null || $qty <= 0)) $this->sendError('VALIDATION_ERROR', 'How much of the product was used? Enter a quantity.', 400);

        $crop = $this->db->prepare('SELECT crop_name FROM crops WHERE id = ?');
        $crop->execute([$cropId]);
        $cropName = (string)$crop->fetchColumn();

        $item = null; $newQty = null; $unit = null; $cost = null;
        $this->db->beginTransaction();
        try {
            if ($itemId) {
                [$item, $newQty, $unitCost] = $this->takeStock($user, $farmId, $itemId, $qty, $date, "Used on {$cropName} ({$type})");
                $unit = $item['unit'];
                $cost = $unitCost !== null ? round($unitCost * $qty, 2) : null;
            }
            $stmt = $this->db->prepare("
                INSERT INTO crop_activities (crop_id, type, date, notes, item_id, quantity, unit, cost, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$cropId, $type, $date, $notes, $itemId, $itemId ? $qty : null, $unit, $cost]);
            $actId = (int)$this->db->lastInsertId();
            $this->db->commit();
        } catch (FarmRuleError $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->sendError('INSUFFICIENT_STOCK', $e->getMessage(), 400);
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->sendError('ACTIVITY_FAILED', 'The activity could not be recorded: ' . $e->getMessage(), 500);
        }
        if ($item) $this->lowStockCheck($farmId, $item, $newQty);
        Middleware::logAudit($user['id'], 'CROP_ACTIVITY_CREATE', $actId, ucfirst($type) . " on {$cropName}" . ($item ? ", used {$qty} {$unit} of {$item['item_name']}" : ''));

        $stmt = $this->db->prepare("SELECT a.*, i.item_name FROM crop_activities a LEFT JOIN inventory_items i ON i.id = a.item_id WHERE a.id = ?");
        $stmt->execute([$actId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    // --- Prediction (calculated from real historical yields in DB) ---

    public function getPrediction(int $cropId): void {
        $user = Middleware::authorize('predictions', 'get');
        $this->guard($user, 'crop', $cropId);

        $stmt = $this->db->prepare("
            SELECT c.*, f.name as field_name, f.size_hectares, f.soil_type, f.farm_id
            FROM crops c
            JOIN fields f ON c.field_id = f.id
            WHERE c.id = ?
        ");
        $stmt->execute([$cropId]);
        $crop = $stmt->fetch();
        if (!$crop) {
            $this->sendError('NOT_FOUND', 'Crop record not found in database.', 404);
        }

        $cropName = $crop['crop_name'];
        $fieldSize = (float)$crop['size_hectares'];

        // Yield per hectare from this farm's own past seasons of the crop (benchmark when there are none),
        // times the area planted (the whole field when the area was not recorded)
        [$avgYieldPerHa, $sampleCount] = $this->yieldPerHa($user, $cropName);
        if ((float)($crop['area_ha'] ?? 0) > 0) $fieldSize = (float)$crop['area_ha'];
        $expectedYieldKg = $this->expectedYieldKg($user, $crop);

        // Average unit price from real sales orders in DB
        $priceStmt = $this->db->query("SELECT AVG(unit_price) as avg_price FROM sales_orders WHERE unit_price > 0 AND " . $this->scopeWhere($user, 'farm_id'));
        $priceRow = $priceStmt->fetch();
        $unitPrice = !empty($priceRow['avg_price']) ? (float)$priceRow['avg_price'] : 1.10;
        $expectedRevenue = round($expectedYieldKg * $unitPrice, 2);

        $this->sendSuccess([
            'crop_id' => $cropId,
            'crop_name' => $cropName,
            'field_name' => $crop['field_name'],
            'field_size_hectares' => $fieldSize,
            'expected_yield_kg' => $expectedYieldKg,
            'yield_per_hectare_kg' => round($avgYieldPerHa, 2),
            'estimated_unit_price' => $unitPrice,
            'expected_revenue' => $expectedRevenue,
            'based_on' => $sampleCount > 0 
                ? "{$sampleCount} completed season(s) recorded in database for this crop"
                : "Standard agronomic soil benchmark for {$cropName} on {$crop['soil_type']} soil"
        ]);
    }
}
?>