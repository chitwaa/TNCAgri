<?php
/**
 * FFMS Farm, Field & Farm-Team Controller
 * Tables: farms, fields, farm_members
 *
 * Access model: admins see all farms, owners see the farms they own, everyone else sees only the
 * farms they were assigned to (farm_members). See scope.php.
 */

require_once __DIR__ . '/BaseController.php';

class FarmController extends BaseController {

    private const STAFF_ROLES = ['manager', 'agronomist', 'worker', 'accountant'];

    private function farmRow(int $id) {
        $stmt = $this->db->prepare("
            SELECT f.*, u.name AS owner_name,
            (SELECT COUNT(*) FROM fields WHERE farm_id = f.id) AS fields_count,
            (SELECT COALESCE(SUM(size_hectares), 0) FROM fields WHERE farm_id = f.id) AS total_hectares,
            (SELECT COUNT(*) FROM farm_members WHERE farm_id = f.id) AS members_count
            FROM farms f
            LEFT JOIN users u ON f.owner_id = u.id
            WHERE f.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    /** Owner of this farm, or an admin — the only people who may delete it or manage its team. */
    private function requireFarmOwner(array $user, array $farm, string $what): void {
        if ($user['role'] !== 'admin' && (int)$farm['owner_id'] !== (int)$user['id']) {
            $this->sendError('FORBIDDEN', "Only the farm owner can {$what}.", 403);
        }
    }

    /**
     * Validate a drawn farm boundary: a list of 3-500 [latitude, longitude] points.
     * Returns the JSON to store (or null for "no boundary"); rejects anything malformed.
     */
    private function cleanBoundary($raw): ?string {
        if ($raw === null || $raw === '' || $raw === []) return null;
        $pts = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($pts) || count($pts) < 3 || count($pts) > 500) {
            $this->sendError('VALIDATION_ERROR', 'A farm boundary needs between 3 and 500 points.', 400);
        }
        $out = [];
        foreach ($pts as $pt) {
            if (!is_array($pt) || count($pt) !== 2 || !is_numeric($pt[0]) || !is_numeric($pt[1])
                || $pt[0] < -90 || $pt[0] > 90 || $pt[1] < -180 || $pt[1] > 180) {
                $this->sendError('VALIDATION_ERROR', 'The farm boundary contains an invalid point.', 400);
            }
            $out[] = [round((float)$pt[0], 6), round((float)$pt[1], 6)];
        }
        return json_encode($out);
    }

    // ── Farms ────────────────────────────────────────────────────────────────

    public function listFarms(): void {
        $user = Middleware::authorize('farms', 'list');

        $stmt = $this->db->prepare("
            SELECT f.*, u.name AS owner_name,
            (SELECT COUNT(*) FROM fields WHERE farm_id = f.id) AS fields_count,
            (SELECT COALESCE(SUM(size_hectares), 0) FROM fields WHERE farm_id = f.id) AS total_hectares,
            (SELECT COUNT(*) FROM farm_members WHERE farm_id = f.id) AS members_count
            FROM farms f
            LEFT JOIN users u ON f.owner_id = u.id
            WHERE " . $this->scopeWhere($user, 'f.id') . "
            ORDER BY f.id ASC
        ");
        $stmt->execute();
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getFarm(int $id): void {
        $user = Middleware::authorize('farms', 'get');
        $this->guard($user, 'farm', $id);

        $farm = $this->farmRow($id);
        $fStmt = $this->db->prepare("SELECT * FROM fields WHERE farm_id = ? ORDER BY id ASC");
        $fStmt->execute([$id]);
        $farm['fields'] = $fStmt->fetchAll();
        $this->sendSuccess($farm);
    }

    public function createFarm(): void {
        $user = Middleware::authorize('farms', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name']);

        $name = trim($body['name']);
        $location = !empty($body['location']) ? trim($body['location']) : null;
        $lat = isset($body['latitude']) && $body['latitude'] !== '' ? (float)$body['latitude'] : null;
        $lng = isset($body['longitude']) && $body['longitude'] !== '' ? (float)$body['longitude'] : null;
        if (($lat !== null && ($lat < -90 || $lat > 90)) || ($lng !== null && ($lng < -180 || $lng > 180))) {
            $this->sendError('VALIDATION_ERROR', 'Latitude must be between -90 and 90 and longitude between -180 and 180.', 400);
        }
        $ownerId = ($user['role'] === 'admin' && !empty($body['owner_id'])) ? (int)$body['owner_id'] : (int)$user['id'];
        $boundary = $this->cleanBoundary($body['boundary'] ?? null);

        $stmt = $this->db->prepare("
            INSERT INTO farms (owner_id, name, location, latitude, longitude, boundary, created_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$ownerId, $name, $location, $lat, $lng, $boundary]);
        $farmId = (int)$this->db->lastInsertId();
        Scope::flush();

        Middleware::logAudit($user['id'], 'FARM_CREATE', $farmId, "Created farm: {$name}");
        $this->sendSuccess($this->farmRow($farmId), 201);
    }

    public function updateFarm(int $id): void {
        $user = Middleware::authorize('farms', 'update');
        $this->guard($user, 'farm', $id);
        $body = $this->getJsonBody();
        $existing = $this->farmRow($id);

        $name = isset($body['name']) && trim($body['name']) !== '' ? trim($body['name']) : $existing['name'];
        $location = array_key_exists('location', $body) ? $body['location'] : $existing['location'];
        $lat = array_key_exists('latitude', $body) ? ($body['latitude'] === '' || $body['latitude'] === null ? null : (float)$body['latitude']) : $existing['latitude'];
        $lng = array_key_exists('longitude', $body) ? ($body['longitude'] === '' || $body['longitude'] === null ? null : (float)$body['longitude']) : $existing['longitude'];

        $boundary = array_key_exists('boundary', $body) ? $this->cleanBoundary($body['boundary']) : $existing['boundary'];

        $stmt = $this->db->prepare("UPDATE farms SET name = ?, location = ?, latitude = ?, longitude = ?, boundary = ? WHERE id = ?");
        $stmt->execute([$name, $location, $lat, $lng, $boundary, $id]);

        Middleware::logAudit($user['id'], 'FARM_UPDATE', $id, "Updated farm: {$name}");
        $this->sendSuccess($this->farmRow($id));
    }

    public function deleteFarm(int $id): void {
        $user = Middleware::authorize('farms', 'delete');
        $this->guard($user, 'farm', $id);
        $farm = $this->farmRow($id);
        $this->requireFarmOwner($user, $farm, 'delete this farm');

        $stmt = $this->db->prepare("DELETE FROM farms WHERE id = ?");
        $stmt->execute([$id]);
        Scope::flush();

        Middleware::logAudit($user['id'], 'FARM_DELETE', $id, "Deleted farm '{$farm['name']}' (ID {$id})");
        $this->sendSuccess(['message' => "Farm {$id} deleted successfully."]);
    }

    // ── Fields ───────────────────────────────────────────────────────────────

    public function listFields(int $farmId): void {
        $user = Middleware::authorize('fields', 'list');
        $this->guard($user, 'farm', $farmId);
        $stmt = $this->db->prepare("
            SELECT f.*,
            (SELECT COUNT(*) FROM crops WHERE field_id = f.id AND status = 'growing') AS active_crops_count
            FROM fields f
            WHERE f.farm_id = ?
            ORDER BY f.id ASC
        ");
        $stmt->execute([$farmId]);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getField(int $id): void {
        $user = Middleware::authorize('fields', 'get');
        $this->guard($user, 'field', $id);
        $stmt = $this->db->prepare("
            SELECT f.*, fm.name AS farm_name
            FROM fields f
            JOIN farms fm ON f.farm_id = fm.id
            WHERE f.id = ?
        ");
        $stmt->execute([$id]);
        $field = $stmt->fetch();

        $cStmt = $this->db->prepare("SELECT * FROM crops WHERE field_id = ? ORDER BY id DESC");
        $cStmt->execute([$id]);
        $field['crops'] = $cStmt->fetchAll();

        $this->sendSuccess($field);
    }

    public function createField(int $farmId): void {
        $user = Middleware::authorize('fields', 'create');
        $this->guard($user, 'farm', $farmId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name', 'size_hectares']);

        $name = trim($body['name']);
        $size = (float)$body['size_hectares'];
        if ($size <= 0) {
            $this->sendError('VALIDATION_ERROR', 'Field size must be greater than zero.', 400);
        }
        $soil = $body['soil_type'] ?? 'Loamy';
        $boundary = !empty($body['boundary_geojson']) ? $body['boundary_geojson'] : null;

        $stmt = $this->db->prepare("
            INSERT INTO fields (farm_id, name, size_hectares, soil_type, boundary_geojson, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$farmId, $name, $size, $soil, $boundary]);
        $fieldId = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'FIELD_CREATE', $fieldId, "Created field {$name} ({$size} ha)");

        $stmt = $this->db->prepare("SELECT * FROM fields WHERE id = ?");
        $stmt->execute([$fieldId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateField(int $id): void {
        $user = Middleware::authorize('fields', 'update');
        $this->guard($user, 'field', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM fields WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();

        $name = $body['name'] ?? $existing['name'];
        $size = isset($body['size_hectares']) ? (float)$body['size_hectares'] : $existing['size_hectares'];
        if ((float)$size <= 0) {
            $this->sendError('VALIDATION_ERROR', 'Field size must be greater than zero.', 400);
        }
        $soil = $body['soil_type'] ?? $existing['soil_type'];
        $boundary = array_key_exists('boundary_geojson', $body) ? $body['boundary_geojson'] : $existing['boundary_geojson'];

        $stmt = $this->db->prepare("UPDATE fields SET name = ?, size_hectares = ?, soil_type = ?, boundary_geojson = ? WHERE id = ?");
        $stmt->execute([$name, $size, $soil, $boundary, $id]);

        Middleware::logAudit($user['id'], 'FIELD_UPDATE', $id, "Updated field {$name}");
        $stmt = $this->db->prepare("SELECT * FROM fields WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteField(int $id): void {
        $user = Middleware::authorize('fields', 'delete');
        $this->guard($user, 'field', $id);
        $stmt = $this->db->prepare("DELETE FROM fields WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'FIELD_DELETE', $id, "Deleted field ID {$id}");
        $this->sendSuccess(['message' => "Field {$id} deleted successfully."]);
    }

    // ── Farm team (who may work on this farm) ────────────────────────────────

    private function memberList(int $farmId): array {
        $stmt = $this->db->prepare("
            SELECT u.id, u.name, u.email, u.phone, u.role, u.active, 'owner' AS relation
            FROM farms f JOIN users u ON u.id = f.owner_id WHERE f.id = ?
            UNION ALL
            SELECT u.id, u.name, u.email, u.phone, u.role, u.active, 'member' AS relation
            FROM farm_members m JOIN users u ON u.id = m.user_id WHERE m.farm_id = ?
            ORDER BY relation DESC, name ASC
        ");
        $stmt->execute([$farmId, $farmId]);
        return $stmt->fetchAll();
    }

    public function listMembers(int $farmId): void {
        $user = Middleware::authorize('farm_members', 'list');
        $this->guard($user, 'farm', $farmId);
        $this->sendSuccess($this->memberList($farmId));
    }

    public function addMember(int $farmId): void {
        $user = Middleware::authorize('farm_members', 'create');
        $this->guard($user, 'farm', $farmId);
        $farm = $this->farmRow($farmId);
        $this->requireFarmOwner($user, $farm, 'manage the farm team');

        $body = $this->getJsonBody();
        // Owners add people by exact email (so they can't browse everyone in the system).
        if (!empty($body['email'])) {
            $stmt = $this->db->prepare("SELECT id, name, role, active FROM users WHERE email = ?");
            $stmt->execute([strtolower(trim($body['email']))]);
        } elseif (!empty($body['user_id']) && $user['role'] === 'admin') {
            $stmt = $this->db->prepare("SELECT id, name, role, active FROM users WHERE id = ?");
            $stmt->execute([(int)$body['user_id']]);
        } else {
            $this->sendError('VALIDATION_ERROR', 'Provide the email address of the person to add.', 400);
        }
        $target = $stmt->fetch();
        if (!$target || !(int)$target['active'] || !in_array($target['role'], self::STAFF_ROLES, true)) {
            $this->sendError('NOT_FOUND', 'No active staff account (manager, agronomist, worker or accountant) with that email. They must register and be approved by an administrator first.', 404);
        }

        $ins = $this->db->prepare("INSERT IGNORE INTO farm_members (farm_id, user_id, added_by) VALUES (?, ?, ?)");
        $ins->execute([$farmId, (int)$target['id'], $user['id']]);
        Scope::flush((int)$target['id']);

        Middleware::logAudit($user['id'], 'FARM_MEMBER_ADD', $farmId, "Added {$target['name']} ({$target['role']}) to farm '{$farm['name']}'");
        $this->sendSuccess($this->memberList($farmId), 201);
    }

    public function removeMember(int $farmId, int $userId): void {
        $user = Middleware::authorize('farm_members', 'delete');
        $this->guard($user, 'farm', $farmId);
        $farm = $this->farmRow($farmId);
        $this->requireFarmOwner($user, $farm, 'manage the farm team');

        $stmt = $this->db->prepare("DELETE FROM farm_members WHERE farm_id = ? AND user_id = ?");
        $stmt->execute([$farmId, $userId]);
        Scope::flush($userId);

        Middleware::logAudit($user['id'], 'FARM_MEMBER_REMOVE', $farmId, "Removed user ID {$userId} from farm '{$farm['name']}'");
        $this->sendSuccess($this->memberList($farmId));
    }
}
?>
