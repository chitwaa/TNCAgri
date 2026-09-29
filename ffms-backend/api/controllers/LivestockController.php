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
        if (!empty($_GET['search'])) {
            $where[] = "(a.tag_number LIKE ? OR a.breed LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT a.*, fm.name as farm_name,
            (SELECT weight_kg FROM animal_weights WHERE animal_id = a.id ORDER BY date DESC LIMIT 1) as latest_weight_kg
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

        $vStmt = $this->db->prepare("SELECT * FROM animal_vaccinations WHERE animal_id = ? ORDER BY date DESC");
        $vStmt->execute([$id]);
        $animal['vaccinations'] = $vStmt->fetchAll();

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

    public function addVaccination(int $animalId): void {
        $user = Middleware::authorize('animal_vaccinations', 'create');
        $this->guard($user, 'animal', $animalId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['vaccine_name', 'date']);

        $name = trim($body['vaccine_name']);
        $date = $body['date'];
        $nextDue = !empty($body['next_due_date']) ? $body['next_due_date'] : null;

        $stmt = $this->db->prepare("
            INSERT INTO animal_vaccinations (animal_id, vaccine_name, date, next_due_date)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$animalId, $name, $date, $nextDue]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM animal_vaccinations WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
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