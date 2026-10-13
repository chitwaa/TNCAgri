<?php
/**
 * FFMS Livestock Management Controller
 * Database: MySQL 'ffms' (tables: animals, animal_vaccinations, animal_weights, animal_breeding)
 */

require_once __DIR__ . '/BaseController.php';

class LivestockController extends BaseController {

    public function listAnimals(): void {
        $user = Middleware::authorize('animals', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'a.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "a.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['species'])) {
            $where[] = "a.species = ?";
            $params[] = $_GET['species'];
        }
        if (!empty($_GET['status'])) {
            $where[] = "a.status = ?";
            $params[] = $_GET['status'];
        }
        // ?vaccinated=none: animals with no vaccination recorded; ?vaccinated=due: a dose due within 14 days or overdue
        if (($_GET['vaccinated'] ?? '') === 'none') {
            $where[] = "NOT EXISTS (SELECT 1 FROM animal_vaccinations v WHERE v.animal_id = a.id)";
        } elseif (($_GET['vaccinated'] ?? '') === 'due') {
            $where[] = "a.status = 'alive' AND EXISTS (SELECT 1 FROM animal_vaccinations v WHERE v.animal_id = a.id AND v.next_due_date <= DATE_ADD(CURDATE(), INTERVAL 14 DAY) AND " . Vaccinations::LATEST . ")";
        }
        if (!empty($_GET['search'])) {
            $where[] = "(a.tag_number LIKE ? OR a.breed LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT a.*, fm.name as farm_name,
            (SELECT weight_kg FROM animal_weights WHERE animal_id = a.id ORDER BY date DESC LIMIT 1) as latest_weight_kg,
            (SELECT COUNT(*) FROM animal_vaccinations v WHERE v.animal_id = a.id) AS vaccination_count,
            (SELECT MAX(v.date) FROM animal_vaccinations v WHERE v.animal_id = a.id) AS last_vaccination_date,
            (SELECT MIN(v.next_due_date) FROM animal_vaccinations v WHERE v.animal_id = a.id AND v.next_due_date IS NOT NULL AND a.status = 'alive' AND " . Vaccinations::LATEST . ") AS next_vaccination_due
            FROM animals a
            JOIN farms fm ON a.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY a.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getAnimal(int $id): void {
        $user = Middleware::authorize('animals', 'get');
        $this->guard($user, 'animal', $id);
        $stmt = $this->db->prepare("
            SELECT a.*, fm.name as farm_name
            FROM animals a
            JOIN farms fm ON a.farm_id = fm.id
            WHERE a.id = ?
        ");
        $stmt->execute([$id]);
        $animal = $stmt->fetch();
        if (!$animal) {
            $this->sendError('NOT_FOUND', 'Animal record not found in database.', 404);
        }

        $animal['vaccinations'] = $this->vaccinationRows('v.animal_id = ?', [$id]);
        $animal['vaccination_schedule'] = $animal['status'] === 'alive' ? Vaccinations::schedule($this->db, $id) : [];

        $wStmt = $this->db->prepare("SELECT * FROM animal_weights WHERE animal_id = ? ORDER BY date ASC");
        $wStmt->execute([$id]);
        $animal['weights'] = $wStmt->fetchAll();

        $bStmt = $this->db->prepare("SELECT * FROM animal_breeding WHERE animal_id = ? ORDER BY date DESC");
        $bStmt->execute([$id]);
        $animal['breeding'] = $bStmt->fetchAll();

        $this->sendSuccess($animal);
    }

    public function createAnimal(): void {
        $user = Middleware::authorize('animals', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'tag_number', 'species']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $tagNumber = trim($body['tag_number']);
        $species = trim($body['species']);
        $breed = !empty($body['breed']) ? trim($body['breed']) : null;
        $dob = !empty($body['dob']) ? $body['dob'] : null;
        $sex = in_array(strtolower($body['sex'] ?? ''), ['male', 'female']) ? strtolower($body['sex']) : 'female';
        $status = in_array($body['status'] ?? '', ['alive', 'sold', 'dead']) ? $body['status'] : 'alive';

        // Check duplicate tag per farm
        $stmt = $this->db->prepare("SELECT id FROM animals WHERE farm_id = ? AND tag_number = ?");
        $stmt->execute([$farmId, $tagNumber]);
        if ($stmt->fetch()) {
            $this->sendError('DUPLICATE_TAG', "Animal tag '{$tagNumber}' already exists on this farm.", 400);
        }

        $stmt = $this->db->prepare("
            INSERT INTO animals (farm_id, tag_number, species, breed, dob, sex, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$farmId, $tagNumber, $species, $breed, $dob, $sex, $status]);
        $animalId = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'ANIMAL_CREATE', $animalId, "Registered {$species} Tag #{$tagNumber}");

        $stmt = $this->db->prepare("SELECT * FROM animals WHERE id = ?");
        $stmt->execute([$animalId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateAnimal(int $id): void {
        $user = Middleware::authorize('animals', 'update');
        $this->guard($user, 'animal', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM animals WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Animal record not found.', 404);
        }

        $farmId = $body['farm_id'] ?? $existing['farm_id'];
        if ((int)$farmId !== (int)$existing['farm_id']) { $this->guardFarm($user, (int)$farmId); }
        $tagNumber = $body['tag_number'] ?? $existing['tag_number'];
        $species = $body['species'] ?? $existing['species'];
        $breed = array_key_exists('breed', $body) ? $body['breed'] : $existing['breed'];
        $dob = array_key_exists('dob', $body) ? $body['dob'] : $existing['dob'];
        $sex = isset($body['sex']) && in_array(strtolower($body['sex']), ['male', 'female']) ? strtolower($body['sex']) : $existing['sex'];
        $status = isset($body['status']) && in_array($body['status'], ['alive', 'sold', 'dead']) ? $body['status'] : $existing['status'];

        $stmt = $this->db->prepare("
            UPDATE animals SET 
                farm_id = ?, tag_number = ?, species = ?, breed = ?, dob = ?, sex = ?, status = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $tagNumber, $species, $breed, $dob, $sex, $status, $id]);

        $stmt = $this->db->prepare("SELECT * FROM animals WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteAnimal(int $id): void {
        $user = Middleware::authorize('animals', 'delete');
        $this->guard($user, 'animal', $id);
        $stmt = $this->db->prepare("DELETE FROM animals WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'ANIMAL_DELETE', $id, "Deleted animal record {$id}");
        $this->sendSuccess(['message' => "Animal {$id} deleted successfully."]);
    }

    // --- Sub-resources ---

    // ── Vaccination history ──────────────────────────────────────────────────
    // One record per dose, linked to one animal for good (a record is never moved to another animal). Who recorded and
    // who last corrected each record is kept on it, and every change is in the audit trail with its old values.

    private const VACC_FIELDS = ['vaccine_name' => 150, 'target_disease' => 150, 'dose' => 80, 'notes' => 255];

    /** GET /animals/{id}/vaccinations: the animal's whole history (oldest first), what is due next, and a summary. */
    public function listVaccinations(int $animalId): void {
        $user = Middleware::authorize('animal_vaccinations', 'list');
        $this->guard($user, 'animal', $animalId);
        $a = $this->db->prepare('SELECT a.id, a.tag_number, a.species, a.breed, a.sex, a.dob, a.status, a.farm_id, fm.name AS farm_name FROM animals a JOIN farms fm ON fm.id = a.farm_id WHERE a.id = ?');
        $a->execute([$animalId]);
        $animal = $a->fetch();
        $records = $this->vaccinationRows('v.animal_id = ?', [$animalId]);
        $schedule = $animal['status'] === 'alive' ? Vaccinations::schedule($this->db, $animalId) : [];
        $this->sendSuccess([
            'animal'   => $animal,
            'records'  => $records,
            'schedule' => $schedule,
            'summary'  => [
                'count'     => count($records),
                'first'     => $records ? $records[0]['date'] : null,
                'last'      => $records ? $records[count($records) - 1]['date'] : null,
                'next_due'  => $schedule[0] ?? null,
                'overdue'   => count(array_filter($schedule, function ($s) { return $s['days'] < 0; })),
            ],
        ]);
    }

    /** Records with who recorded and corrected them, oldest first (the order they were given). */
    private function vaccinationRows(string $where, array $params): array {
        $s = $this->db->prepare("SELECT v.*, cu.name AS created_by_name, uu.name AS updated_by_name,
                                        (v.next_due_date IS NOT NULL AND " . Vaccinations::LATEST . ") AS is_current
                                 FROM animal_vaccinations v
                                 LEFT JOIN users cu ON cu.id = v.created_by LEFT JOIN users uu ON uu.id = v.updated_by
                                 WHERE {$where} ORDER BY v.date ASC, v.id ASC");
        $s->execute($params);
        return array_map(function ($r) { $r['is_current'] = (bool)$r['is_current']; return $r; }, $s->fetchAll());
    }

    private function vaccinationRow(int $id): ?array {
        $rows = $this->vaccinationRows('v.id = ?', [$id]);
        return $rows[0] ?? null;
    }

    /**
     * The values of a record as they will be saved, checked: a vaccine name, a real date that is not in the future,
     * not before the animal was born and not after it died or was sold, a next dose after this one, and no second record
     * of the same vaccine on the same day for the same animal. $old is the stored record when correcting one.
     */
    private function vaccinationValues(array $body, array $animal, ?array $old): array {
        $v = [];
        foreach (self::VACC_FIELDS as $f => $max) {
            $raw = array_key_exists($f, $body) ? $body[$f] : ($old[$f] ?? null);
            $raw = $raw === null ? '' : trim(preg_replace('/\s+/u', ' ', (string)$raw));
            $v[$f] = $raw === '' ? null : mb_substr($raw, 0, $max);
        }
        if ($v['vaccine_name'] === null) $this->sendError('VALIDATION_ERROR', 'Enter the vaccine (or treatment) that was given.', 400, ['field' => 'vaccine_name']);
        foreach (['date', 'next_due_date'] as $f) {
            $raw = array_key_exists($f, $body) ? $body[$f] : ($old[$f] ?? null);
            $raw = $raw === null ? '' : trim((string)$raw);
            if ($raw === '') { $v[$f] = null; continue; }
            $d = DateTime::createFromFormat('Y-m-d', $raw);
            if (!$d || $d->format('Y-m-d') !== $raw) $this->sendError('VALIDATION_ERROR', 'Dates must be written as YYYY-MM-DD.', 400, ['field' => $f]);
            $v[$f] = $raw;
        }
        $date = $v['date'];
        if ($date === null) $this->sendError('VALIDATION_ERROR', 'Enter the date it was given.', 400, ['field' => 'date']);
        if ($date > date('Y-m-d')) $this->sendError('VALIDATION_ERROR', 'The date given is in the future. Record a planned dose as the "next due" date of the last one.', 400, ['field' => 'date']);
        if (!empty($animal['dob']) && $date < $animal['dob']) $this->sendError('VALIDATION_ERROR', "The date given is before {$animal['tag_number']} was born ({$animal['dob']}).", 400, ['field' => 'date']);
        if ($animal['status'] !== 'alive') {
            $e = $this->db->prepare("SELECT MAX(event_date) FROM animal_events WHERE animal_id = ? AND event_type IN ('death', 'sold')");
            $e->execute([$animal['id']]);
            $end = $e->fetchColumn();
            if ($end && $date > $end) $this->sendError('VALIDATION_ERROR', "{$animal['tag_number']} was " . ($animal['status'] === 'dead' ? 'dead' : 'sold') . " by {$end}, so it could not be vaccinated on {$date}.", 400, ['field' => 'date']);
        }
        if ($v['next_due_date'] !== null) {
            if ($v['next_due_date'] <= $date) $this->sendError('VALIDATION_ERROR', 'The next dose has to be after the date this one was given.', 400, ['field' => 'next_due_date']);
            if ($animal['status'] !== 'alive' && (!$old || $v['next_due_date'] !== $old['next_due_date'])) {
                $this->sendError('VALIDATION_ERROR', "{$animal['tag_number']} is no longer on the farm, so no next dose can be scheduled.", 400, ['field' => 'next_due_date']);
            }
        }
        $dup = $this->db->prepare('SELECT id FROM animal_vaccinations WHERE animal_id = ? AND LOWER(vaccine_name) = LOWER(?) AND date = ? AND id <> ?');
        $dup->execute([$animal['id'], $v['vaccine_name'], $date, $old ? (int)$old['id'] : 0]);
        if ($dup->fetchColumn()) {
            $this->sendError('DUPLICATE', "{$v['vaccine_name']} on {$date} is already recorded for {$animal['tag_number']}. Correct that record instead of adding it again.", 409, ['field' => 'vaccine_name']);
        }
        return $v;
    }

    private function animalFor(int $animalId): array {
        $a = $this->db->prepare('SELECT id, tag_number, dob, status FROM animals WHERE id = ?');
        $a->execute([$animalId]);
        return $a->fetch();
    }

    /** POST /animals/{id}/vaccinations: record a dose given to this animal. */
    public function addVaccination(int $animalId): void {
        $user = Middleware::authorize('animal_vaccinations', 'create');
        $this->guard($user, 'animal', $animalId);
        $animal = $this->animalFor($animalId);
        $v = $this->vaccinationValues($this->getJsonBody(), $animal, null);

        $this->db->prepare('INSERT INTO animal_vaccinations (animal_id, vaccine_name, target_disease, date, dose, next_due_date, notes, created_by, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$animalId, $v['vaccine_name'], $v['target_disease'], $v['date'], $v['dose'], $v['next_due_date'], $v['notes'], $user['id']]);
        $id = (int)$this->db->lastInsertId();
        Middleware::logAudit($user['id'], 'VACCINATION_CREATE', $id, "{$animal['tag_number']}: {$v['vaccine_name']} on {$v['date']}" . ($v['next_due_date'] ? ", next {$v['next_due_date']}" : ''));
        $this->sendSuccess($this->vaccinationRow($id), 201);
    }

    /** PUT /vaccinations/{id}: correct a record. It stays with its animal; the old values go to the audit trail. */
    public function updateVaccination(int $id): void {
        $user = Middleware::authorize('animal_vaccinations', 'update');
        $this->guard($user, 'vaccination', $id);
        $old = $this->vaccinationRow($id);
        $body = $this->getJsonBody();
        if (isset($body['animal_id']) && (int)$body['animal_id'] !== (int)$old['animal_id']) {
            $this->sendError('VALIDATION_ERROR', 'A vaccination stays with the animal it was given to. Delete it and record it on the right animal instead.', 400, ['field' => 'animal_id']);
        }
        $animal = $this->animalFor((int)$old['animal_id']);
        $v = $this->vaccinationValues($body, $animal, $old);

        $changes = [];
        foreach (['vaccine_name', 'target_disease', 'date', 'dose', 'next_due_date', 'notes'] as $f) {
            if ((string)$old[$f] !== (string)$v[$f]) $changes[] = "{$f}: \"" . ($old[$f] ?? '') . "\" -> \"" . ($v[$f] ?? '') . '"';
        }
        if (!$changes) $this->sendSuccess($old);
        $this->db->prepare('UPDATE animal_vaccinations SET vaccine_name = ?, target_disease = ?, date = ?, dose = ?, next_due_date = ?, notes = ?, updated_by = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$v['vaccine_name'], $v['target_disease'], $v['date'], $v['dose'], $v['next_due_date'], $v['notes'], $user['id'], $id]);
        Middleware::logAudit($user['id'], 'VACCINATION_UPDATE', $id, "{$animal['tag_number']}: " . mb_substr(implode('; ', $changes), 0, 900));
        $this->sendSuccess($this->vaccinationRow($id));
    }

    /** DELETE /vaccinations/{id}: remove a record entered by mistake (owners and administrators); the audit trail keeps what it said. */
    public function deleteVaccination(int $id): void {
        $user = Middleware::authorize('animal_vaccinations', 'delete');
        $this->guard($user, 'vaccination', $id);
        $old = $this->vaccinationRow($id);
        $animal = $this->animalFor((int)$old['animal_id']);
        $this->db->prepare('DELETE FROM animal_vaccinations WHERE id = ?')->execute([$id]);
        Middleware::logAudit($user['id'], 'VACCINATION_DELETE', $id, "{$animal['tag_number']}: removed {$old['vaccine_name']} on {$old['date']}" . ($old['dose'] ? " ({$old['dose']})" : '') . ($old['next_due_date'] ? ", next {$old['next_due_date']}" : ''));
        $this->sendSuccess(['message' => 'Vaccination record removed.']);
    }

    public function addWeight(int $animalId): void {
        $user = Middleware::authorize('animal_weights', 'create');
        $this->guard($user, 'animal', $animalId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['date', 'weight_kg']);

        $date = $body['date'];
        $weight = (float)$body['weight_kg'];

        $stmt = $this->db->prepare("
            INSERT INTO animal_weights (animal_id, date, weight_kg)
            VALUES (?, ?, ?)
        ");
        $stmt->execute([$animalId, $date, $weight]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM animal_weights WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function addBreeding(int $animalId): void {
        $user = Middleware::authorize('animal_breeding', 'create');
        $this->guard($user, 'animal', $animalId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['date']);

        $date = $body['date'];
        $type = !empty($body['type']) ? trim($body['type']) : 'Natural';
        $outcome = !empty($body['outcome']) ? trim($body['outcome']) : 'Pending';

        $stmt = $this->db->prepare("
            INSERT INTO animal_breeding (animal_id, date, type, outcome)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$animalId, $date, $type, $outcome]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM animal_breeding WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }
}
?>