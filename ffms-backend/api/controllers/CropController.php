<?php
require_once __DIR__ . '/../services/CropCycles.php';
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
            SELECT c.*, f.name as field_name, f.size_hectares, f.soil_type, fm.name as farm_name, fm.id as farm_id,
                   (SELECT COUNT(*) FROM harvests h WHERE h.crop_id = c.id) AS harvest_count,
                   (SELECT COALESCE(SUM(h.quantity_kg), 0) FROM harvests h WHERE h.crop_id = c.id) AS harvested_kg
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
        $density = !empty($body['planting_density']) ? $body['planting_density'] : null;
        $areaHa = $this->cropArea($body['area_ha'] ?? null, $fieldId);
        $c = ['status' => $body['status'] ?? 'planned'];
        foreach (self::LIFECYCLE_FIELDS as $f) $c[$f] = $body[$f] ?? null;
        $c = $this->lifecycle($user, $c, $body, 0, 0.0);

        $stmt = $this->db->prepare("
            INSERT INTO crops (field_id, crop_name, variety, planting_date, season, planting_density, area_ha, expected_harvest_date, status,
                               actual_harvest_date, yield_kg, failed_date, failure_reason, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$fieldId, $cropName, $variety, $c['planting_date'], CropCycles::season($c['planting_date']), $density, $areaHa, $c['expected_harvest_date'], $c['status'],
                        $c['actual_harvest_date'], $c['yield_kg'], $c['failed_date'], $c['failure_reason']]);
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
        $density = array_key_exists('planting_density', $body) ? $body['planting_density'] : $existing['planting_density'];
        $areaHa = array_key_exists('area_ha', $body) ? $this->cropArea($body['area_ha'], (int)$fieldId) : $existing['area_ha'];

        // The crop as it will be after this change, checked against what its status allows
        $c = ['status' => $body['status'] ?? $existing['status']];
        foreach (self::LIFECYCLE_FIELDS as $f) $c[$f] = array_key_exists($f, $body) ? $body[$f] : $existing[$f];
        $h = $this->db->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(quantity_kg), 0) AS kg FROM harvests WHERE crop_id = ?');
        $h->execute([$id]);
        $picked = $h->fetch();
        $c = $this->lifecycle($user, $c, $body, (int)$picked['n'], (float)$picked['kg']);

        $stmt = $this->db->prepare("
            UPDATE crops SET
                field_id = ?, crop_name = ?, variety = ?, planting_date = ?, season = ?,
                planting_density = ?, area_ha = ?, expected_harvest_date = ?, status = ?,
                actual_harvest_date = ?, yield_kg = ?, failed_date = ?, failure_reason = ?
            WHERE id = ?
        ");
        $stmt->execute([$fieldId, $cropName, $variety, $c['planting_date'], CropCycles::season($c['planting_date']), $density, $areaHa, $c['expected_harvest_date'], $c['status'],
                        $c['actual_harvest_date'], $c['yield_kg'], $c['failed_date'], $c['failure_reason'], $id]);
        if ($c['status'] !== $existing['status']) {
            Middleware::logAudit($user['id'], 'CROP_STATUS', $id, "{$cropName}: {$existing['status']} -> {$c['status']}" . ($c['status'] === 'failed' ? " ({$c['failure_reason']})" : ''));
        }

        $stmt = $this->db->prepare("SELECT * FROM crops WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    /** The details whose meaning depends on the crop's status. */
    private const LIFECYCLE_FIELDS = ['planting_date', 'expected_harvest_date', 'actual_harvest_date', 'yield_kg', 'failed_date', 'failure_reason'];
    private const STATUS_LABEL = ['planned' => 'Planned', 'growing' => 'Growing', 'harvested' => 'Harvested', 'failed' => 'Failed'];

    /**
     * A crop's status decides which of its details apply. The form (js/crops.js) shows only those, but the rules are
     * enforced here, so a request that skips the form cannot store a contradiction:
     *   Planned    not planted yet: the planting date is the plan (any date); no harvest, yield or failure.
     *   Growing    planted (date required, not in the future); no harvest date or failure. The yield is not typed in:
     *              it is the sum of any picks recorded under Harvest (a crop picked weekly stays Growing until the last pick).
     *   Harvested  planted; harvest date and yield required (the yield is the sum of the harvest records when there are any).
     *   Failed     planted; the date it failed and why are required; no harvest date, no yield, and no harvest records.
     * A detail that does not apply to the status is refused when the request sends it, and cleared when it is only left
     * over from the crop's earlier status. Returns the crop as it may be saved.
     *   $c  status + LIFECYCLE_FIELDS as they will be;  $sent  the request body;  $harvests, $kg  its harvest records
     */
    private function lifecycle(array $user, array $c, array $sent, int $harvests, float $kg): array {
        $status = $c['status'];
        if (!isset(self::STATUS_LABEL[$status])) $this->sendError('VALIDATION_ERROR', 'Status must be Planned, Growing, Harvested or Failed.', 400, ['field' => 'status']);
        $label = self::STATUS_LABEL[$status];
        $today = date('Y-m-d');
        $given = function (string $f) use ($sent): bool { return array_key_exists($f, $sent) && $sent[$f] !== null && trim((string)$sent[$f]) !== ''; };
        $refuse = function (string $msg, string $field): void { $this->sendError('VALIDATION_ERROR', $msg, 400, ['field' => $field]); };
        foreach (['planting_date', 'expected_harvest_date', 'actual_harvest_date', 'failed_date'] as $f) {
            $v = $c[$f] === null ? '' : trim((string)$c[$f]);
            if ($v === '') { $c[$f] = null; continue; }
            $d = DateTime::createFromFormat('Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) $refuse('Dates must be written as YYYY-MM-DD.', $f);
            $c[$f] = $v;
        }

        // What each status leaves out
        $applies = ['planned' => [], 'growing' => ['yield_kg'], 'harvested' => ['actual_harvest_date', 'yield_kg'], 'failed' => ['failed_date', 'failure_reason']][$status];
        $why = [
            'planned'   => 'it has not been planted yet',
            'growing'   => 'it is still growing; mark it Harvested to record the harvest',
            'harvested' => 'it was harvested, not lost',
            'failed'    => 'a failed crop has no harvest',
        ][$status];
        $names = ['actual_harvest_date' => 'A harvest date', 'yield_kg' => 'A yield', 'failed_date' => 'A date it failed', 'failure_reason' => 'A reason it failed'];
        foreach ($names as $f => $name) {
            if (in_array($f, $applies, true)) continue;
            if ($given($f) || ($f === 'failure_reason' && $given('failure_reason_other'))) $refuse("{$name} cannot be recorded for a {$label} crop: {$why}.", $f);
            $c[$f] = null;
        }
        if ($harvests > 0 && in_array($status, ['planned', 'failed'], true)) {
            $refuse("This crop already has {$harvests} harvest record" . ($harvests === 1 ? '' : 's') . ' (' . number_format($kg) . " kg), so it cannot be {$label}. Mark it Harvested, or Growing if more picks are coming.", 'status');
        }

        // Planted: a real date, not in the future
        if ($status !== 'planned') {
            if ($c['planting_date'] === null) $refuse("Enter the planting date: a {$label} crop has been planted.", 'planting_date');
            if ($c['planting_date'] > $today) $refuse("The planting date is in the future, so the crop cannot be {$label} yet. Mark it Planned.", 'planting_date');
        }
        if ($c['planting_date'] && $c['expected_harvest_date'] && $c['expected_harvest_date'] < $c['planting_date']) {
            $refuse('The expected harvest date is before the planting date.', 'expected_harvest_date');
        }

        $yield = null;
        if ($given('yield_kg')) {
            if (!is_numeric($sent['yield_kg']) || (float)$sent['yield_kg'] < 0) $refuse('The yield must be a number of kilograms.', 'yield_kg');
            $yield = round((float)$sent['yield_kg'], 2);
        }
        if ($status === 'growing') {
            if ($yield !== null && abs($yield - $kg) > 0.005) {
                $refuse($harvests ? 'While the crop is growing, its yield is the ' . number_format($kg) . ' kg picked so far (from Harvest). Record further picks there.'
                                  : "A yield cannot be recorded for a Growing crop: {$why}.", 'yield_kg');
            }
            $c['yield_kg'] = $harvests ? round($kg, 2) : null;
        }
        if ($status === 'harvested') {
            if ($c['actual_harvest_date'] === null) $refuse('Enter the date the crop was harvested.', 'actual_harvest_date');
            if ($c['actual_harvest_date'] < $c['planting_date']) $refuse('The harvest date is before the planting date.', 'actual_harvest_date');
            if ($c['actual_harvest_date'] > $today) $refuse('The harvest date is in the future.', 'actual_harvest_date');
            if ($harvests) {
                if ($yield !== null && abs($yield - $kg) > 0.005) {
                    $refuse("The yield comes from the crop's {$harvests} harvest record" . ($harvests === 1 ? '' : 's') . ' (' . number_format($kg) . ' kg). Change those under Harvest instead.', 'yield_kg');
                }
                $c['yield_kg'] = round($kg, 2);
            } else {
                $y = $yield ?? (is_numeric($c['yield_kg']) ? (float)$c['yield_kg'] : 0.0);
                if ($y <= 0) $refuse('Enter the yield (kg): a Harvested crop produced something. If nothing was harvested, mark it Failed.', 'yield_kg');
                $c['yield_kg'] = $y;
            }
        }
        if ($status === 'failed') {
            if ($c['failed_date'] === null) $refuse('Enter the date the crop failed.', 'failed_date');
            if ($c['failed_date'] < $c['planting_date']) $refuse('The crop cannot fail before it was planted.', 'failed_date');
            if ($c['failed_date'] > $today) $refuse('The date it failed is in the future.', 'failed_date');
            $reason = $this->listValue($user, 'crop_failure_reason', array_merge($sent, ['failure_reason' => $c['failure_reason']]), 'failure_reason', null);
            if ($reason === null || ($reason === OptionLists::OTHER && !$given('failure_reason_other') && !$given('failure_reason'))) $refuse('Say why the crop failed.', 'failure_reason');
            $c['failure_reason'] = $reason;
        }
        return $c;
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

    /** An activity belongs to its crop's growing cycle: from 60 days before planting (soil preparation) to 30 days after it ended, and not in the future. */
    private function activityInCycle(array $crop, string $date): void {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) $this->sendError('VALIDATION_ERROR', 'The date must be written as YYYY-MM-DD.', 400, ['field' => 'date']);
        if ($date > date('Y-m-d')) $this->sendError('VALIDATION_ERROR', 'The date is in the future. Record work once it is done (plan it as a reminder).', 400, ['field' => 'date']);
        if ($crop['planting_date'] && $date < date('Y-m-d', strtotime($crop['planting_date'] . ' -60 days'))) {
            $this->sendError('VALIDATION_ERROR', "That is more than 60 days before {$crop['crop_name']} was planted ({$crop['planting_date']}), so it belongs to an earlier cycle.", 400, ['field' => 'date']);
        }
        $end = $crop['actual_harvest_date'] ?? null ?: ($crop['failed_date'] ?? null);
        if ($end && $date > date('Y-m-d', strtotime($end . ' +30 days'))) {
            $this->sendError('VALIDATION_ERROR', "This cycle of {$crop['crop_name']} ended on {$end}. Record the work on the crop that is in the field now.", 400, ['field' => 'date']);
        }
    }

    /**
     * The details of a spray or fertiliser application: what it was aimed at, the rate (dosage), the planned interval
     * between applications, and the result seen afterwards (often filled in later). $old is the stored activity.
     */
    private function activityDetails(array $body, ?array $old, string $type): array {
        $out = [];
        foreach (['target' => 150, 'rate' => 80] as $f => $max) {
            $v = array_key_exists($f, $body) ? $body[$f] : ($old[$f] ?? null);
            $v = $v === null ? '' : trim((string)$v);
            $out[$f] = $v === '' ? null : mb_substr($v, 0, $max);
        }
        $iv = array_key_exists('interval_days', $body) ? $body['interval_days'] : ($old['interval_days'] ?? null);
        if ($iv === '' || $iv === null) $out['interval_days'] = null;
        elseif (!is_numeric($iv) || (int)$iv < 1 || (int)$iv > 120) $this->sendError('VALIDATION_ERROR', 'The interval is a number of days between applications (1 to 120).', 400, ['field' => 'interval_days']);
        else $out['interval_days'] = (int)$iv;
        $oc = array_key_exists('outcome', $body) ? $body['outcome'] : ($old['outcome'] ?? null);
        if ($oc === '' || $oc === null) $out['outcome'] = null;
        elseif (!in_array($oc, self::OUTCOMES, true)) $this->sendError('VALIDATION_ERROR', 'The result must be effective, partly effective, not effective or too early to tell.', 400, ['field' => 'outcome']);
        else $out['outcome'] = $oc;
        // A target and a result only make sense for crop protection
        if ($type !== 'spray') {
            foreach (['target', 'outcome'] as $f) if ($out[$f] !== null && (array_key_exists($f, $body))) $this->sendError('VALIDATION_ERROR', ucfirst($f === 'target' ? 'a target pest or disease' : 'a spray result') . ' only applies to spraying.', 400, ['field' => $f]);
            $out['target'] = null; $out['outcome'] = null;
        }
        if (!in_array($type, ['spray', 'fertilizer'], true)) {
            if (array_key_exists('rate', $body) && $out['rate'] !== null) $this->sendError('VALIDATION_ERROR', 'A rate only applies to spraying and fertiliser.', 400, ['field' => 'rate']);
            if (array_key_exists('interval_days', $body) && $out['interval_days'] !== null) $this->sendError('VALIDATION_ERROR', 'An interval only applies to spraying and fertiliser.', 400, ['field' => 'interval_days']);
            $out['rate'] = null; $out['interval_days'] = null;
        }
        return $out;
    }

    private const OUTCOMES = ['effective', 'partial', 'ineffective', 'too_early'];

    /**
     * PUT /crop-activities/{id}: add what was learnt after the work (the spray's result), or correct its details and notes.
     * The type, date, crop and any stock taken are not changed here: stock that came out of the store stays a stock movement.
     */
    public function updateActivity(int $id): void {
        $user = Middleware::authorize('crop_activities', 'create');
        $this->guard($user, 'activity', $id);
        $s = $this->db->prepare('SELECT * FROM crop_activities WHERE id = ?');
        $s->execute([$id]);
        $old = $s->fetch();
        $body = $this->getJsonBody();
        foreach (['crop_id', 'type', 'date', 'item_id', 'quantity'] as $f) {
            if (array_key_exists($f, $body) && (string)$body[$f] !== (string)$old[$f]) $this->sendError('VALIDATION_ERROR', 'Only the target, rate, interval, result and notes can be changed. To change anything else, record the activity again.', 400, ['field' => $f]);
        }
        $d = $this->activityDetails($body, $old, $old['type']);
        $notes = array_key_exists('notes', $body) ? (trim((string)$body['notes']) !== '' ? mb_substr(trim((string)$body['notes']), 0, 2000) : null) : $old['notes'];
        $this->db->prepare('UPDATE crop_activities SET target = ?, rate = ?, interval_days = ?, outcome = ?, notes = ?, updated_by = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$d['target'], $d['rate'], $d['interval_days'], $d['outcome'], $notes, $user['id'], $id]);
        $changes = [];
        foreach (['target', 'rate', 'interval_days', 'outcome'] as $f) if ((string)$old[$f] !== (string)$d[$f]) $changes[] = "{$f}: \"{$old[$f]}\" -> \"{$d[$f]}\"";
        if ((string)$old['notes'] !== (string)$notes) $changes[] = 'notes changed';
        Middleware::logAudit($user['id'], 'CROP_ACTIVITY_UPDATE', $id, $changes ? implode('; ', $changes) : 'No change');
        $s = $this->db->prepare('SELECT a.*, i.item_name FROM crop_activities a LEFT JOIN inventory_items i ON i.id = a.item_id WHERE a.id = ?');
        $s->execute([$id]);
        $this->sendSuccess($s->fetch());
    }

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

        $type = $this->listValue($user, 'crop_activity_type', $body, 'type', 'other');
        $date = $body['date'];
        $notes = isset($body['notes']) && trim((string)$body['notes']) !== '' ? mb_substr(trim((string)$body['notes']), 0, 2000) : null;
        $itemId = !empty($body['item_id']) ? (int)$body['item_id'] : null;
        $qty = isset($body['quantity']) && $body['quantity'] !== '' && $body['quantity'] !== null ? (float)$body['quantity'] : null;
        if ($itemId && !RBAC::allows($user['role'], 'inventory', 'stock_movement')) {
            $this->sendError('FORBIDDEN', 'Your role cannot take stock out of inventory. Record the activity without a product, or ask a manager.', 403);
        }
        if ($itemId && ($qty === null || $qty <= 0)) $this->sendError('VALIDATION_ERROR', 'How much of the product was used? Enter a quantity.', 400);

        $crop = $this->db->prepare('SELECT * FROM crops WHERE id = ?');
        $crop->execute([$cropId]);
        $cropRow = $crop->fetch();
        $cropName = (string)$cropRow['crop_name'];
        $this->activityInCycle($cropRow, (string)$date);
        $d = $this->activityDetails($body, null, $type);

        $item = null; $newQty = null; $unit = null; $cost = null;
        $this->db->beginTransaction();
        try {
            if ($itemId) {
                [$item, $newQty, $unitCost] = $this->takeStock($user, $farmId, $itemId, $qty, $date, "Used on {$cropName} ({$type})");
                $unit = $item['unit'];
                $cost = $unitCost !== null ? round($unitCost * $qty, 2) : null;
            }
            $stmt = $this->db->prepare("
                INSERT INTO crop_activities (crop_id, type, date, notes, item_id, quantity, unit, cost, target, rate, interval_days, outcome, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$cropId, $type, $date, $notes, $itemId, $itemId ? $qty : null, $unit, $cost, $d['target'], $d['rate'], $d['interval_days'], $d['outcome']]);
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