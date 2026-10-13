<?php
require_once __DIR__ . '/../services/CropCycles.php';
/**
 * FFMS Pest & Disease Management Controller
 * Tables: pest_disease_reports, pest_knowledge_base, pest_treatments
 *
 * Beyond logging outbreaks this controller:
 *  - tracks the treatment applied, its cost, follow-up date and outcome
 *  - serves a knowledge base with severity-aware treatment advice
 *  - computes trends, recurrence predictions and cost insights from the farm's own history
 */

require_once __DIR__ . '/BaseController.php';

class PestDiseaseController extends BaseController {

    private const TREATMENT_TYPES  = ['chemical', 'organic', 'manual', 'biological', 'none'];
    private const OUTCOMES         = ['pending', 'effective', 'partial', 'ineffective'];
    private const SEVERITY_RANK    = ['low' => 1, 'medium' => 2, 'high' => 3];

    /** Reports hang off a field or an animal; narrow them to the user's farms. */
    private function pestScope(array $user, string $alias = ''): string {
        $ids = Scope::farmIds($user);
        if ($ids === null) return '1=1';
        if (!$ids) return '1=0';
        $in = implode(',', $ids);
        $a = $alias !== '' ? $alias . '.' : '';
        return "({$a}field_id IN (SELECT id FROM fields WHERE farm_id IN ({$in})) OR {$a}animal_id IN (SELECT id FROM animals WHERE farm_id IN ({$in})))";
    }

    /** Restrict reports to one farm (used with the global farm switcher). */
    private function pestFarm(int $farmId, string $alias = ''): string {
        $a = $alias !== '' ? $alias . '.' : '';
        return "({$a}field_id IN (SELECT id FROM fields WHERE farm_id = {$farmId}) OR {$a}animal_id IN (SELECT id FROM animals WHERE farm_id = {$farmId}))";
    }

    /** A report is about plants (a field and its crop) or about animals (an animal), never both. */
    private const HOSTS = ['plant', 'animal'];
    /** Stock that does not fit: veterinary products are not for crops; crop chemicals, seed and fertiliser are not for animals. */
    private const NOT_FOR = ['plant' => ['veterinary'], 'animal' => ['chemical', 'seed', 'fertilizer', 'feed', 'fuel', 'tool']];

    /**
     * Keep plant and animal reports apart, whatever sent the request:
     *   - a plant report names a field (and may name its crop) and no animal; an animal report names an animal and no field;
     *   - a target of the wrong kind is refused when sent, and cleared when it is left over from before the side changed;
     *   - a name that the guide knows only on the other side ("Ticks" on a field, "Aphids" on a goat) is refused.
     * $f holds the normalised fields being saved (including 'host' on create); $row is the stored report on an update.
     */
    private function separateHosts(array &$f, array $body, ?array $row): void {
        $host = $f['host'] ?? $row['host'];
        $sent = function (string $k) use ($body): bool { return !empty($body[$k]); };
        if ($host === 'plant') {
            if ($sent('animal_id')) $this->sendError('VALIDATION_ERROR', 'This report is about plants, so it is recorded against a field, not an animal.', 400, ['field' => 'animal_id']);
            if ($row && $row['animal_id']) $f['animal_id'] = null;
            $field = array_key_exists('field_id', $f) ? $f['field_id'] : ($row['field_id'] ?? null);
            if (!$field) $this->sendError('VALIDATION_ERROR', 'Choose the field where the plants are affected.', 400, ['field' => 'field_id']);
        } else {
            if ($sent('field_id')) $this->sendError('VALIDATION_ERROR', 'This report is about animals, so it is recorded against an animal, not a field.', 400, ['field' => 'field_id']);
            if ($sent('crop_id')) $this->sendError('VALIDATION_ERROR', 'A crop only applies to a report about plants.', 400, ['field' => 'crop_id']);
            if ($row && $row['field_id']) $f['field_id'] = null;
            if ($row && !empty($row['crop_id'])) $f['crop_id'] = null;
            $animal = array_key_exists('animal_id', $f) ? $f['animal_id'] : ($row['animal_id'] ?? null);
            if (!$animal) $this->sendError('VALIDATION_ERROR', 'Choose the animal that is affected.', 400, ['field' => 'animal_id']);
        }
        // The name must not belong only to the other side of the guide
        $name = $f['name'] ?? ($row['name'] ?? '');
        if ($name !== '' && !$this->matchKnowledge($name, null, $host)) {
            $other = $host === 'plant' ? 'animal' : 'plant';
            $q = $this->db->prepare("SELECT name FROM pest_knowledge_base WHERE host = ? AND (LOWER(name) = LOWER(?) OR FIND_IN_SET(LOWER(?), REPLACE(LOWER(COALESCE(aliases, '')), ', ', ',')) > 0) LIMIT 1");
            $q->execute([$other, $name, $name]);
            $hit = $q->fetchColumn();
            if ($hit) {
                $this->sendError('VALIDATION_ERROR', "{$hit} affects " . ($other === 'animal' ? 'animals' : 'plants') . ', not ' . ($host === 'animal' ? 'animals' : 'plants') . '. Choose ' . ($other === 'animal' ? 'Animals' : 'Plants') . ' and record it against ' . ($other === 'animal' ? 'the animal' : 'the field') . '.', 400, ['field' => 'name']);
            }
        }
    }

    /**
     * A plant report belongs to a crop's growing cycle: the crop chosen (it must be on the report's field), or else the
     * crop growing on that field on the report's date. Each cycle thus keeps its own pest history.
     */
    private function linkCycle(array &$f, ?array $row): void {
        if (($f['host'] ?? $row['host'] ?? 'plant') !== 'plant') return;
        $field = array_key_exists('field_id', $f) ? $f['field_id'] : ($row['field_id'] ?? null);
        $date = $f['date'] ?? ($row['date'] ?? date('Y-m-d'));
        if (!empty($f['crop_id'])) {
            $s = $this->db->prepare('SELECT field_id FROM crops WHERE id = ?'); $s->execute([$f['crop_id']]);
            if ((int)$s->fetchColumn() !== (int)$field) $this->sendError('VALIDATION_ERROR', 'That crop is not on the field of this report.', 400, ['field' => 'crop_id']);
            return;
        }
        if ($field && (array_key_exists('field_id', $f) || array_key_exists('date', $f) || empty($row['crop_id']))) {
            $f['crop_id'] = CropCycles::cropOnField($this->db, (int)$field, $date);
        }
    }

    // ── Reports ──────────────────────────────────────────────────────────────

    private function reportSelect(): string {
        return "
            SELECT p.*, f.name as field_name, f.size_hectares, fm.name as farm_name, a.tag_number as animal_tag,
                   (SELECT ph.id FROM photos ph WHERE ph.report_id = p.id ORDER BY ph.id DESC LIMIT 1) AS photo_id,
                   ii.item_name AS product_name, ii.unit AS product_unit
            FROM pest_disease_reports p
            LEFT JOIN inventory_items ii ON ii.id = p.item_id
            LEFT JOIN fields f ON p.field_id = f.id
            LEFT JOIN farms fm ON f.farm_id = fm.id
            LEFT JOIN animals a ON p.animal_id = a.id
        ";
    }

    public function listReports(): void {
        $user = Middleware::authorize('pest_disease_reports', 'list');

        $where = [];
        $params = [];
        $where[] = $this->pestScope($user, 'p');
        if (!empty($_GET['farm_id'])) { $where[] = $this->pestFarm((int)$_GET['farm_id'], 'p'); }

        if (isset($_GET['resolved'])) {
            $where[] = "p.resolved = ?";
            $params[] = (int)$_GET['resolved'];
        }
        if (!empty($_GET['severity'])) {
            $where[] = "p.severity = ?";
            $params[] = $_GET['severity'];
        }
        if (!empty($_GET['type'])) {
            $where[] = "p.type = ?";
            $params[] = $_GET['type'];
        }
        if (!empty($_GET['field_id'])) {
            $where[] = "p.field_id = ?";
            $params[] = (int)$_GET['field_id'];
        }
        if (in_array($_GET['host'] ?? '', self::HOSTS, true)) {
            $where[] = "p.host = ?";
            $params[] = $_GET['host'];
        }

        $sql = $this->reportSelect();
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY p.resolved ASC, p.date DESC, p.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getReport(int $id): void {
        $user = Middleware::authorize('pest_disease_reports', 'get');
        $this->guard($user, 'pest', $id);
        $report = $this->fetchReport($id);
        if (!$report) {
            $this->sendError('NOT_FOUND', 'Outbreak report not found.', 404);
        }
        $this->sendSuccess($report);
    }

    private function fetchReport(int $id) {
        $stmt = $this->db->prepare($this->reportSelect() . " WHERE p.id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    /** Validate + normalise the fields shared by create and update. Only keys present in $body are returned. */
    private function normaliseFields(array $body): array {
        $out = [];

        if (array_key_exists('type', $body)) {
            $out['type'] = in_array($body['type'], ['pest', 'disease'], true) ? $body['type'] : 'pest';
        }
        if (array_key_exists('host', $body) && $body['host'] !== null && $body['host'] !== '') {
            if (!in_array($body['host'], self::HOSTS, true)) $this->sendError('VALIDATION_ERROR', 'Say whether it affects plants or animals.', 400, ['field' => 'host']);
            $out['host'] = $body['host'];
        }
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '') {
                $this->sendError('VALIDATION_ERROR', 'Name cannot be empty.', 400);
            }
            $out['name'] = mb_substr($name, 0, 150);
        }
        if (array_key_exists('severity', $body)) {
            $out['severity'] = in_array($body['severity'], ['low', 'medium', 'high'], true) ? $body['severity'] : 'medium';
        }
        foreach (['date', 'treatment_date', 'followup_date'] as $dateKey) {
            if (array_key_exists($dateKey, $body)) {
                $v = trim((string)($body[$dateKey] ?? ''));
                if ($v === '') {
                    if ($dateKey === 'date') $this->sendError('VALIDATION_ERROR', 'Date is required.', 400);
                    $out[$dateKey] = null;
                } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) {
                    $this->sendError('VALIDATION_ERROR', "Invalid date for {$dateKey}.", 400);
                } else {
                    $out[$dateKey] = $v;
                }
            }
        }
        if (array_key_exists('control_measure', $body)) {
            $v = trim((string)($body['control_measure'] ?? ''));
            $out['control_measure'] = $v === '' ? null : mb_substr($v, 0, 255);
        }
        if (array_key_exists('treatment_details', $body)) {
            $v = trim((string)($body['treatment_details'] ?? ''));
            $out['treatment_details'] = $v === '' ? null : mb_substr($v, 0, 255);
        }
        if (array_key_exists('treatment_type', $body)) {
            $v = (string)($body['treatment_type'] ?? '');
            if ($v === '') {
                $out['treatment_type'] = null;
            } elseif (in_array($v, self::TREATMENT_TYPES, true)) {
                $out['treatment_type'] = $v;
            } else {
                $this->sendError('VALIDATION_ERROR', 'Invalid treatment type.', 400);
            }
        }
        if (array_key_exists('outcome', $body)) {
            $v = (string)($body['outcome'] ?? '');
            if ($v === '') {
                $out['outcome'] = null;
            } elseif (in_array($v, self::OUTCOMES, true)) {
                $out['outcome'] = $v;
            } else {
                $this->sendError('VALIDATION_ERROR', 'Invalid outcome.', 400);
            }
        }
        if (array_key_exists('treatment_cost', $body)) {
            $c = $body['treatment_cost'];
            if ($c === '' || $c === null) {
                $c = 0;
            }
            if (!is_numeric($c) || (float)$c < 0 || (float)$c > 99999999) {
                $this->sendError('VALIDATION_ERROR', 'Treatment cost must be a positive number.', 400);
            }
            $out['treatment_cost'] = round((float)$c, 2);
        }
        if (array_key_exists('resolved', $body)) {
            $out['resolved'] = !empty($body['resolved']) ? 1 : 0;
        }
        if (array_key_exists('field_id', $body)) {
            $out['field_id'] = !empty($body['field_id']) ? (int)$body['field_id'] : null;
        }
        if (array_key_exists('animal_id', $body)) {
            $out['animal_id'] = !empty($body['animal_id']) ? (int)$body['animal_id'] : null;
        }
        if (array_key_exists('crop_id', $body)) {
            $out['crop_id'] = !empty($body['crop_id']) ? (int)$body['crop_id'] : null;
        }
        return $out;
    }

    private function farmIdFor(?int $fieldId, ?int $animalId): ?int {
        if ($fieldId) {
            $s = $this->db->prepare("SELECT farm_id FROM fields WHERE id = ?");
            $s->execute([$fieldId]);
            $v = $s->fetchColumn();
            if ($v) return (int)$v;
        }
        if ($animalId) {
            $s = $this->db->prepare("SELECT farm_id FROM animals WHERE id = ?");
            $s->execute([$animalId]);
            $v = $s->fetchColumn();
            if ($v) return (int)$v;
        }
        return null;
    }

    /** Keep a linked expense in Finance in step with the recorded treatment cost. */
    private function syncExpense(int $reportId, array $user, bool $create): void {
        $r = $this->fetchReport($reportId);
        if (!$r) return;
        $cost = (float)$r['treatment_cost'];
        $txnId = $r['finance_transaction_id'] ? (int)$r['finance_transaction_id'] : null;
        $when = $r['treatment_date'] ?: $r['date'];
        $desc = mb_substr('Pest/disease control: ' . $r['name'] . ($r['treatment_details'] ? ' - ' . $r['treatment_details'] : ''), 0, 255);

        if ($txnId) {
            if ($cost > 0) {
                $u = $this->db->prepare("UPDATE finance_transactions SET amount = ?, date = ?, description = ? WHERE id = ?");
                $u->execute([$cost, $when, $desc, $txnId]);
            }
            return;
        }
        if (!$create || $cost <= 0) return;

        $farmId = $this->farmIdFor($r['field_id'] ? (int)$r['field_id'] : null, $r['animal_id'] ? (int)$r['animal_id'] : null);
        if (!$farmId) return;

        $ins = $this->db->prepare("
            INSERT INTO finance_transactions (farm_id, type, category, amount, currency, description, date, created_by)
            VALUES (?, 'expense', 'Pest & Disease Control', ?, 'ZMW', ?, ?, ?)
        ");
        $ins->execute([$farmId, $cost, $desc, $when, $user['id']]);
        $link = $this->db->prepare("UPDATE pest_disease_reports SET finance_transaction_id = ? WHERE id = ?");
        $link->execute([(int)$this->db->lastInsertId(), $reportId]);
    }

    /** The stock item and quantity a treatment used, when one was given: [item id, quantity] or [null, null]. */
    private function productUsed(array $user, array $body, string $host = 'plant'): array {
        if (empty($body['item_id'])) return [null, null];
        $cat = $this->db->prepare('SELECT item_name, category FROM inventory_items WHERE id = ?');
        $cat->execute([(int)$body['item_id']]);
        $it = $cat->fetch();
        if ($it && in_array($it['category'], self::NOT_FOR[$host], true)) {
            $this->sendError('VALIDATION_ERROR', "{$it['item_name']} is " . ($host === 'plant' ? 'a veterinary product, not for treating crops.' : 'not a veterinary product, so it is not for treating animals.'), 400, ['field' => 'item_id']);
        }
        if (!RBAC::allows($user['role'], 'inventory', 'stock_movement')) {
            $this->sendError('FORBIDDEN', 'Your role cannot take stock out of inventory. Save the report without the product, or ask a manager.', 403);
        }
        $qty = isset($body['quantity_used']) && is_numeric($body['quantity_used']) ? (float)$body['quantity_used'] : 0.0;
        if ($qty <= 0) $this->sendError('VALIDATION_ERROR', 'How much of the product was used? Enter the quantity.', 400);
        $this->guard($user, 'item', (int)$body['item_id']);
        return [(int)$body['item_id'], round($qty, 2)];
    }

    /** Default follow-up date from the knowledge base when the caller asks for one without choosing a date. */
    private function defaultFollowup(string $name, string $from, ?string $host = null): ?string {
        $kb = $this->matchKnowledge($name, null, $host);
        $days = $kb ? (int)$kb['followup_days'] : 5;
        return date('Y-m-d', strtotime($from . " +{$days} days"));
    }

    public function createReport(): void {
        $user = Middleware::authorize('pest_disease_reports', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['type', 'name', 'date']);

        $f = $this->normaliseFields($body);
        // Plants or animals: chosen, or (for older callers) taken from whether an animal was named
        $f['host'] = $f['host'] ?? (!empty($f['animal_id']) ? 'animal' : 'plant');
        $this->separateHosts($f, $body, null);
        $this->linkCycle($f, null);
        $fieldId  = $f['field_id']  ?? null;
        $animalId = $f['animal_id'] ?? null;
        if ($fieldId)  { $this->guard($user, 'field', (int)$fieldId); }
        if ($animalId) { $this->guard($user, 'animal', (int)$animalId); }

        if (!empty($body['set_followup']) && empty($f['followup_date'])) {
            $f['followup_date'] = $this->defaultFollowup($f['name'], $f['treatment_date'] ?? $f['date'], $f['host']);
        }

        $row = array_merge([
            'field_id' => null, 'animal_id' => null, 'severity' => 'medium', 'control_measure' => null,
            'resolved' => 0, 'treatment_type' => null, 'treatment_details' => null, 'treatment_date' => null,
            'treatment_cost' => 0, 'followup_date' => null, 'outcome' => null,
        ], $f);

        // The product used for the treatment comes out of stock with the report, or neither is saved
        [$itemId, $qtyUsed] = $this->productUsed($user, $body, $f['host']);
        $farmOfReport = $this->farmIdFor($fieldId ? (int)$fieldId : null, $animalId ? (int)$animalId : null);
        if ($itemId) { $row['item_id'] = $itemId; $row['quantity_used'] = $qtyUsed; }
        $stockItem = null; $stockLeft = null;

        $cols = array_keys($row);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO pest_disease_reports (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")"
            );
            $stmt->execute(array_values($row));
            $id = (int)$this->db->lastInsertId();
            if ($itemId) {
                [$stockItem, $stockLeft] = $this->takeStock($user, (int)$farmOfReport, $itemId, $qtyUsed, $row['treatment_date'] ?: $row['date'], "Used to treat {$row['name']} (report #{$id})");
            }
            $this->db->commit();
        } catch (FarmRuleError $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->sendError('INSUFFICIENT_STOCK', $e->getMessage(), 400);
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->sendError('REPORT_FAILED', 'The report could not be saved: ' . $e->getMessage(), 500);
        }
        if ($stockItem) $this->lowStockCheck((int)$farmOfReport, $stockItem, $stockLeft);

        if (!empty($body['record_expense'])) {
            $this->syncExpense($id, $user, true);
        }

        if ($row['severity'] === 'high') {
            $where = $fieldId ? "Field ID {$fieldId}" : "Animal ID {$animalId}";
            $farmId = $this->farmIdFor($fieldId ? (int)$fieldId : null, $animalId ? (int)$animalId : null);
            if ($farmId) {
                // Alert the owner, managers and agronomists of that farm (not just whoever logged it)
                $this->notifyFarm($farmId, 'pest',
                    "CRITICAL OUTBREAK: {$row['type']} '{$row['name']}' reported with HIGH severity on {$where}",
                    ['farm_owner', 'manager', 'agronomist']);
            }
        }

        Middleware::logAudit($user['id'], 'PEST_REPORT_CREATE', $id, "Logged {$row['severity']} {$row['type']} outbreak: {$row['name']}");
        $this->sendSuccess($this->fetchReport($id), 201);
    }

    public function updateReport(int $id): void {
        $user = Middleware::authorize('pest_disease_reports', 'update');
        $this->guard($user, 'pest', $id);
        $existing = $this->fetchReport($id);
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Outbreak report not found.', 404);
        }

        $body = $this->getJsonBody();
        $f = $this->normaliseFields($body);

        $this->separateHosts($f, $body, $existing);
        $this->linkCycle($f, $existing);
        if (!empty($body['set_followup']) && empty($f['followup_date']) && empty($existing['followup_date'])) {
            $f['followup_date'] = $this->defaultFollowup($f['name'] ?? $existing['name'], $f['treatment_date'] ?? $existing['treatment_date'] ?? $existing['date'], $f['host'] ?? $existing['host']);
        }
        // Resolving a report closes out its follow-up
        if (!empty($f['resolved'])) {
            $f['followup_date'] = null;
        }

        $newField  = array_key_exists('field_id', $f)  ? $f['field_id']  : $existing['field_id'];
        $newAnimal = array_key_exists('animal_id', $f) ? $f['animal_id'] : $existing['animal_id'];
        if (array_key_exists('field_id', $f) && $f['field_id'] && (int)$f['field_id'] !== (int)$existing['field_id']) { $this->guard($user, 'field', (int)$f['field_id']); }
        if (array_key_exists('animal_id', $f) && $f['animal_id'] && (int)$f['animal_id'] !== (int)$existing['animal_id']) { $this->guard($user, 'animal', (int)$f['animal_id']); }
        [$itemId, $qtyUsed] = $this->productUsed($user, $body, $f['host'] ?? $existing['host']);
        if ($itemId && !empty($existing['item_id'])) {
            $this->sendError('VALIDATION_ERROR', 'The product for this treatment was already taken out of stock. Correct the quantity on the Inventory page.', 400);
        }
        if ($itemId) { $f['item_id'] = $itemId; $f['quantity_used'] = $qtyUsed; }
        $stockItem = null; $stockLeft = null;
        $farmOfReport = $this->farmIdFor($newField ? (int)$newField : null, $newAnimal ? (int)$newAnimal : null);

        if (!empty($f)) {
            $this->db->beginTransaction();
            try {
                $sets = implode(', ', array_map(function ($c) { return "{$c} = ?"; }, array_keys($f)));
                $stmt = $this->db->prepare("UPDATE pest_disease_reports SET {$sets} WHERE id = ?");
                $stmt->execute(array_merge(array_values($f), [$id]));
                if ($itemId) {
                    $when = $f['treatment_date'] ?? $existing['treatment_date'] ?? $existing['date'];
                    [$stockItem, $stockLeft] = $this->takeStock($user, (int)$farmOfReport, $itemId, $qtyUsed, $when, 'Used to treat ' . ($f['name'] ?? $existing['name']) . " (report #{$id})");
                }
                $this->db->commit();
            } catch (FarmRuleError $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                $this->sendError('INSUFFICIENT_STOCK', $e->getMessage(), 400);
            } catch (Exception $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                $this->sendError('REPORT_FAILED', 'The report could not be saved: ' . $e->getMessage(), 500);
            }
        }
        if ($stockItem) $this->lowStockCheck((int)$farmOfReport, $stockItem, $stockLeft);

        if (array_key_exists('treatment_cost', $f) || array_key_exists('treatment_date', $f) || !empty($body['record_expense'])) {
            $this->syncExpense($id, $user, !empty($body['record_expense']));
        }

        Middleware::logAudit($user['id'], 'PEST_REPORT_UPDATE', $id, "Updated pest/disease report ID {$id}");
        $this->sendSuccess($this->fetchReport($id));
    }

    public function deleteReport(int $id): void {
        $user = Middleware::authorize('pest_disease_reports', 'delete');
        $this->guard($user, 'pest', $id);
        require_once __DIR__ . '/VisionController.php';
        VisionController::purgeForReport($id);
        $stmt = $this->db->prepare("DELETE FROM pest_disease_reports WHERE id = ?");
        $stmt->execute([$id]);
        Middleware::logAudit($user['id'], 'PEST_REPORT_DELETE', $id, "Deleted pest/disease report ID {$id}");
        $this->sendSuccess(['message' => "Report {$id} deleted."]);
    }

    // ── Knowledge base ───────────────────────────────────────────────────────

    public function listKnowledge(): void {
        Middleware::authorize('pest_knowledge', 'list');
        $rows = $this->db->query("
            SELECT id, name, type, host, aliases, affects, symptoms, prevention, season, followup_days
            FROM pest_knowledge_base ORDER BY host DESC, type, name
        ")->fetchAll();
        // ?host=plant|animal: only that side's pests and diseases (the report form offers only those)
        if (in_array($_GET['host'] ?? '', self::HOSTS, true)) {
            $rows = array_values(array_filter($rows, function ($r) { return $r['host'] === $_GET['host']; }));
        }
        $this->sendSuccess($rows);
    }

    private function matchKnowledge(string $name, ?string $type = null, ?string $host = null) {
        $name = trim($name);
        if ($name === '') return null;

        $sql = "
            SELECT * FROM pest_knowledge_base
            WHERE (LOWER(name) = LOWER(?)
               OR FIND_IN_SET(LOWER(?), REPLACE(LOWER(aliases), ', ', ',')) > 0
               OR LOWER(?) LIKE CONCAT('%', LOWER(name), '%')
               OR LOWER(name) LIKE CONCAT('%', LOWER(?), '%'))
        ";
        $params = [$name, $name, $name, $name];
        if ($type && in_array($type, ['pest', 'disease'], true)) {
            $sql .= " AND type = ?";
            $params[] = $type;
        }
        if ($host && in_array($host, self::HOSTS, true)) {
            $sql .= " AND host = ?";
            $params[] = $host;
        }
        // Exact name first, then alias, then fuzzy
        $sql .= " ORDER BY (LOWER(name) = LOWER(?)) DESC, CHAR_LENGTH(name) DESC LIMIT 1";
        $params[] = $name;

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: null;
    }

    /** What has this farm actually done about this pest before, what did it cost, and did it work? */
    private function treatmentHistory(string $name, ?int $fieldId = null): array {
        $sql = "
            SELECT treatment_type, COUNT(*) AS uses,
                   AVG(NULLIF(treatment_cost, 0)) AS avg_cost,
                   SUM(outcome = 'effective') AS effective,
                   SUM(outcome IN ('effective','partial','ineffective')) AS rated
            FROM pest_disease_reports
            WHERE LOWER(name) = LOWER(?) AND treatment_type IS NOT NULL AND treatment_type <> 'none'
              AND " . $this->pestScope($this->user) . "
        ";
        $params = [$name];
        if ($fieldId) {
            $sql .= " AND field_id = ?";
            $params[] = $fieldId;
        }
        $sql .= " GROUP BY treatment_type";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $rated = (int)$r['rated'];
            $out[$r['treatment_type']] = [
                'uses'           => (int)$r['uses'],
                'avg_cost'       => $r['avg_cost'] !== null ? round((float)$r['avg_cost'], 2) : null,
                'effective_rate' => $rated > 0 ? round(100 * (int)$r['effective'] / $rated) : null,
                'rated'          => $rated,
            ];
        }
        return $out;
    }

    public function advice(): void {
        $user = Middleware::authorize('pest_knowledge', 'advice');
        $this->user = $user;

        $name     = trim((string)($_GET['name'] ?? ''));
        $severity = in_array($_GET['severity'] ?? '', ['low', 'medium', 'high'], true) ? $_GET['severity'] : 'medium';
        $fieldId  = !empty($_GET['field_id']) ? (int)$_GET['field_id'] : null;
        $animalId = !empty($_GET['animal_id']) ? (int)$_GET['animal_id'] : null;
        $type     = $_GET['type'] ?? null;
        if ($fieldId) { $this->guard($user, 'field', $fieldId); }
        if ($animalId) { $this->guard($user, 'animal', $animalId); }
        // Advice only from the right side of the guide: a crop pest's treatment is no use on a goat
        $host = in_array($_GET['host'] ?? '', self::HOSTS, true) ? $_GET['host'] : ($animalId ? 'animal' : ($fieldId ? 'plant' : null));

        if ($name === '') {
            $this->sendError('VALIDATION_ERROR', 'Provide the pest or disease name.', 400);
        }

        $disclaimer = 'General guidance only. Always follow the product label, use registered products, wear protective equipment, and confirm with your local agronomist or veterinarian.';

        $kb = $this->matchKnowledge($name, $type, $host);
        $field = null;
        if ($fieldId) {
            $s = $this->db->prepare("SELECT id, name, size_hectares, soil_type FROM fields WHERE id = ?");
            $s->execute([$fieldId]);
            $field = $s->fetch() ?: null;
            if ($field) {
                $c = $this->db->prepare("SELECT crop_name, variety, status FROM crops WHERE field_id = ? AND status IN ('planned','growing') ORDER BY id DESC LIMIT 5");
                $c->execute([$fieldId]);
                $field['active_crops'] = $c->fetchAll();

                $p = $this->db->prepare("SELECT COUNT(*) AS n, MAX(date) AS last_date FROM pest_disease_reports WHERE field_id = ? AND LOWER(name) = LOWER(?)");
                $p->execute([$fieldId, $kb ? $kb['name'] : $name]);
                $field['previous_reports'] = $p->fetch();
            }
        }

        if (!$kb) {
            $this->sendSuccess([
                'matched'    => false,
                'name'       => $name,
                'severity'   => $severity,
                'field'      => $field,
                'host'       => $host,
                'generic'    => $host === 'animal' ? [
                    'Separate the affected animals from the rest of the herd or flock and check the others.',
                    'Note what you see (scratching, hair loss, weight loss, diarrhoea) and how many animals are affected.',
                    'Call your veterinarian or livestock officer before giving any medicine, and keep to the withdrawal period for meat, milk and eggs.',
                    'Record what you give here so the outcome and cost are tracked.',
                ] : [
                    'Mark the affected plants and note how fast it is spreading across the field.',
                    'Take clear photos and collect a sample to show your agronomist or extension officer.',
                    'Start with the lowest-risk control (hand-picking, removing infected plants) while you confirm the diagnosis.',
                    'Record what you apply here so the outcome and cost are tracked.',
                ],
                'followup_days' => 3,
                'disclaimer'    => $disclaimer,
            ]);
        }

        $t = $this->db->prepare("SELECT * FROM pest_treatments WHERE kb_id = ?");
        $t->execute([$kb['id']]);
        $treatments = $t->fetchAll();

        $history = $this->treatmentHistory($kb['name']);
        $sevRank = self::SEVERITY_RANK[$severity];

        // Order: the least intrusive option that is enough for this severity first,
        // escalation options (min severity above current) last.
        $typeOrder = $severity === 'high'
            ? ['chemical' => 0, 'biological' => 1, 'organic' => 2, 'manual' => 3]
            : ['manual' => 0, 'organic' => 1, 'biological' => 2, 'chemical' => 3];
        $levelRank = ['low' => 0, 'medium' => 1, 'high' => 2];

        foreach ($treatments as &$tr) {
            $tr['escalation'] = self::SEVERITY_RANK[$tr['min_severity']] > $sevRank;
            $tr['your_history'] = $history[$tr['treatment_type']] ?? null;
        }
        unset($tr);

        usort($treatments, function ($a, $b) use ($typeOrder, $levelRank) {
            if ($a['escalation'] !== $b['escalation']) return $a['escalation'] ? 1 : -1;
            $ta = $typeOrder[$a['treatment_type']] ?? 9;
            $tb = $typeOrder[$b['treatment_type']] ?? 9;
            if ($ta !== $tb) return $ta <=> $tb;
            return $levelRank[$a['cost_level']] <=> $levelRank[$b['cost_level']];
        });
        foreach ($treatments as $i => &$tr) {
            $tr['recommended'] = ($i === 0 && !$tr['escalation']);
        }
        unset($tr);

        $this->sendSuccess([
            'matched'       => true,
            'name'          => $kb['name'],
            'type'          => $kb['type'],
            'host'          => $kb['host'],
            'severity'      => $severity,
            'affects'       => $kb['affects'],
            'symptoms'      => $kb['symptoms'],
            'prevention'    => $kb['prevention'],
            'season'        => $kb['season'],
            'followup_days' => (int)$kb['followup_days'],
            'treatments'    => $treatments,
            'field'         => $field,
            'disclaimer'    => $disclaimer,
        ]);
    }

    // ── Trends, predictions & cost insights ──────────────────────────────────

    public function insights(): void {
        $user = Middleware::authorize('pest_disease_reports', 'insights');
        $this->user = $user;

        $months  = max(3, min(24, (int)($_GET['months'] ?? 6)));
        $fieldId = !empty($_GET['field_id']) ? (int)$_GET['field_id'] : null;
        if ($fieldId) { $this->guard($user, 'field', $fieldId); }
        $hostSql = in_array($_GET['host'] ?? '', self::HOSTS, true) ? " AND host = " . $this->db->quote($_GET['host']) : "";
        $fieldSql = ($fieldId ? " AND field_id = " . $fieldId : "") . $hostSql . " AND " . $this->pestScope($user)
            . (!empty($_GET['farm_id']) ? " AND " . $this->pestFarm((int)$_GET['farm_id']) : "");

        $start     = date('Y-m-01', strtotime('first day of this month -' . ($months - 1) . ' months'));
        $prevStart = date('Y-m-01', strtotime($start . ' -' . $months . ' months'));

        // 1. Monthly trend by severity (zero-filled)
        $rows = $this->db->prepare("
            SELECT DATE_FORMAT(date, '%Y-%m') AS ym, severity, COUNT(*) AS n
            FROM pest_disease_reports WHERE date >= ? {$fieldSql}
            GROUP BY ym, severity
        ");
        $rows->execute([$start]);
        $bucket = [];
        foreach ($rows->fetchAll() as $r) {
            $bucket[$r['ym']][$r['severity']] = (int)$r['n'];
        }
        $trend = [];
        for ($i = 0; $i < $months; $i++) {
            $ym = date('Y-m', strtotime($start . " +{$i} months"));
            $trend[] = [
                'month'  => $ym,
                'label'  => date('M', strtotime($ym . '-01')),
                'low'    => $bucket[$ym]['low'] ?? 0,
                'medium' => $bucket[$ym]['medium'] ?? 0,
                'high'   => $bucket[$ym]['high'] ?? 0,
            ];
        }

        // 2. Top offenders
        $top = $this->db->prepare("
            SELECT name, type, COUNT(*) AS reports, MAX(date) AS last_seen, SUM(treatment_cost) AS spend
            FROM pest_disease_reports WHERE date >= ? {$fieldSql}
            GROUP BY name, type ORDER BY reports DESC, spend DESC LIMIT 6
        ");
        $top->execute([$start]);
        $topPests = array_map(function ($r) {
            return ['name' => $r['name'], 'type' => $r['type'], 'reports' => (int)$r['reports'],
                    'last_seen' => $r['last_seen'], 'spend' => round((float)$r['spend'], 2)];
        }, $top->fetchAll());

        // 3. Spend: this period vs previous, split by treatment type
        $spend = $this->db->prepare("
            SELECT COALESCE(treatment_type, 'unrecorded') AS t, SUM(treatment_cost) AS total, COUNT(*) AS n
            FROM pest_disease_reports WHERE date >= ? {$fieldSql} GROUP BY t
        ");
        $spend->execute([$start]);
        $byType = [];
        $total = 0.0;
        foreach ($spend->fetchAll() as $r) {
            $byType[$r['t']] = ['total' => round((float)$r['total'], 2), 'treatments' => (int)$r['n']];
            $total += (float)$r['total'];
        }
        $prev = $this->db->prepare("SELECT COALESCE(SUM(treatment_cost),0) FROM pest_disease_reports WHERE date >= ? AND date < ? {$fieldSql}");
        $prev->execute([$prevStart, $start]);
        $prevTotal = (float)$prev->fetchColumn();

        // 4. Effectiveness and cost per pest+treatment (all time, farm-wide)
        $eff = $this->db->query("
            SELECT name, treatment_type, COUNT(*) AS uses,
                   AVG(NULLIF(treatment_cost,0)) AS avg_cost,
                   SUM(outcome='effective') AS effective,
                   SUM(outcome IN ('effective','partial','ineffective')) AS rated
            FROM pest_disease_reports
            WHERE treatment_type IS NOT NULL AND treatment_type <> 'none' AND " . $this->pestScope($user) . "
            GROUP BY name, treatment_type
        ")->fetchAll();

        $savings = [];
        $perPest = [];
        foreach ($eff as $r) {
            $perPest[strtolower($r['name'])][$r['treatment_type']] = [
                'name'      => $r['name'],
                'avg_cost'  => $r['avg_cost'] !== null ? (float)$r['avg_cost'] : null,
                'uses'      => (int)$r['uses'],
                'rated'     => (int)$r['rated'],
                'effective' => (int)$r['effective'],
            ];
        }
        foreach ($perPest as $opts) {
            if (empty($opts['chemical']) || $opts['chemical']['avg_cost'] === null) continue;
            $chem = $opts['chemical'];
            foreach (['manual', 'organic', 'biological'] as $alt) {
                if (empty($opts[$alt]) || $opts[$alt]['avg_cost'] === null) continue;
                $a = $opts[$alt];
                // Only suggest an alternative that has actually worked on this farm and costs less
                if ($a['rated'] >= 1 && $a['effective'] / max(1, $a['rated']) >= 0.5 && $a['avg_cost'] < $chem['avg_cost']) {
                    $savings[] = [
                        'name'           => $chem['name'],
                        'chemical_avg'   => round($chem['avg_cost'], 2),
                        'alternative'    => $alt,
                        'alternative_avg'=> round($a['avg_cost'], 2),
                        'saving_each'    => round($chem['avg_cost'] - $a['avg_cost'], 2),
                        'effective_rate' => round(100 * $a['effective'] / $a['rated']),
                    ];
                }
            }
        }
        usort($savings, function ($a, $b) { return $b['saving_each'] <=> $a['saving_each']; });

        // 5. Predictions: recurrence interval + peak months per pest, from this farm's own history
        $hist = $this->db->query("
            SELECT name, date FROM pest_disease_reports
            WHERE " . $this->pestScope($user) . ($fieldId ? " AND field_id = {$fieldId}" : "") . "
            ORDER BY name, date
        ")->fetchAll();
        $byName = [];
        foreach ($hist as $h) {
            $byName[$h['name']][] = $h['date'];
        }
        $today = strtotime(date('Y-m-d'));
        $predictions = [];
        foreach ($byName as $name => $dates) {
            $dates = array_values(array_unique($dates));
            if (count($dates) < 2) continue;
            $gaps = [];
            for ($i = 1; $i < count($dates); $i++) {
                $gap = (strtotime($dates[$i]) - strtotime($dates[$i - 1])) / 86400;
                if ($gap > 0) $gaps[] = $gap;
            }
            if (!$gaps) continue;
            $avgGap = array_sum($gaps) / count($gaps);
            $last   = end($dates);
            $next   = strtotime($last) + (int)round($avgGap * 86400);

            $monthCount = [];
            foreach ($dates as $d) {
                $m = (int)date('n', strtotime($d));
                $monthCount[$m] = ($monthCount[$m] ?? 0) + 1;
            }
            arsort($monthCount);
            $peakMonth = count($dates) >= 3 ? array_key_first($monthCount) : null;

            // A predicted date that is long past is useless for a seasonal pest: roll it forward
            $basis = 'interval';
            if ($next < $today - 14 * 86400) {
                if ($peakMonth) {
                    $year = (int)date('Y', $today) + ((int)date('n', $today) >= $peakMonth ? 1 : 0);
                    $next = mktime(0, 0, 0, $peakMonth, 1, $year);
                    $basis = 'seasonal';
                } else {
                    $step = max(1, (int)round($avgGap)) * 86400;
                    $next += (int)ceil(($today - $next) / $step) * $step;
                }
            }

            $n = count($dates);
            $predictions[] = [
                'name'          => $name,
                'occurrences'   => $n,
                'avg_interval_days' => (int)round($avgGap),
                'last_seen'     => $last,
                'expected_next' => date('Y-m-d', $next),
                'basis'         => $basis,
                'days_until'    => (int)round(($next - $today) / 86400),
                'peak_month'    => $peakMonth ? date('F', mktime(0, 0, 0, $peakMonth, 1)) : null,
                'confidence'    => $n >= 5 ? 'high' : ($n >= 3 ? 'medium' : 'low'),
            ];
        }
        usort($predictions, function ($a, $b) { return abs($a['days_until']) <=> abs($b['days_until']); });
        $predictions = array_slice($predictions, 0, 6);

        // 6. Follow-ups due (next 7 days, or overdue)
        $fu = $this->db->prepare("
            SELECT p.id, p.name, p.followup_date, f.name AS field_name, a.tag_number AS animal_tag
            FROM pest_disease_reports p
            LEFT JOIN fields f ON p.field_id = f.id
            LEFT JOIN animals a ON p.animal_id = a.id
            WHERE p.resolved = 0 AND p.followup_date IS NOT NULL AND p.followup_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
            AND " . $this->pestScope($user, 'p') . "
            ORDER BY p.followup_date ASC LIMIT 20
        ");
        $fu->execute();
        $followups = array_map(function ($r) use ($today) {
            $r['days'] = (int)round((strtotime($r['followup_date']) - $today) / 86400);
            return $r;
        }, $fu->fetchAll());

        // 7. Plain-language takeaways
        $notes = [];
        $reportCount = array_sum(array_map(function ($m) { return $m['low'] + $m['medium'] + $m['high']; }, $trend));
        if ($reportCount === 0) {
            $notes[] = ['level' => 'info', 'text' => 'No reports in this period yet. Log outbreaks with the treatment and cost to unlock trends and predictions.'];
        }
        if ($prevTotal > 0 && $total > 0) {
            $chg = round(100 * ($total - $prevTotal) / $prevTotal);
            $notes[] = ['level' => $chg > 20 ? 'warn' : 'info',
                        'text' => "Pest and disease spend is " . abs($chg) . "% " . ($chg >= 0 ? 'higher' : 'lower') . " than the previous {$months} months."];
        }
        $chemTotal = $byType['chemical']['total'] ?? 0;
        if ($total > 0 && $chemTotal / $total >= 0.7) {
            $notes[] = ['level' => 'info', 'text' => round(100 * $chemTotal / $total) . '% of control spend is on chemicals. Where scouting catches problems early, manual or organic control is often enough.'];
        }
        if ($savings) {
            $s = $savings[0];
            $notes[] = ['level' => 'good', 'text' => "For {$s['name']}, {$s['alternative']} control worked in {$s['effective_rate']}% of your rated cases and cost about " .
                        number_format($s['saving_each'], 0) . " ZMW less per treatment than chemical."];
        }
        foreach ($predictions as $p) {
            if ($p['days_until'] >= -7 && $p['days_until'] <= 30) {
                $when = $p['days_until'] <= 0 ? 'due about now' : "expected in about {$p['days_until']} days";
                $notes[] = ['level' => 'warn', 'text' => "{$p['name']} tends to return every ~{$p['avg_interval_days']} days ({$when}). Scout early and prepare your control."];
                break;
            }
        }
        if ($followups) {
            $overdue = count(array_filter($followups, function ($f) { return $f['days'] < 0; }));
            if ($overdue) $notes[] = ['level' => 'warn', 'text' => "{$overdue} follow-up inspection" . ($overdue > 1 ? 's are' : ' is') . " overdue."];
        }

        $this->sendSuccess([
            'period'      => ['months' => $months, 'from' => $start],
            'trend'       => $trend,
            'top_pests'   => $topPests,
            'spend'       => ['total' => round($total, 2), 'previous_total' => round($prevTotal, 2), 'by_type' => $byType],
            'savings'     => array_slice($savings, 0, 5),
            'predictions' => $predictions,
            'followups'   => $followups,
            'insights'    => $notes,
            'note'        => 'Predictions are estimates from your own report history and get better as you log more.',
        ]);
    }
}
?>
