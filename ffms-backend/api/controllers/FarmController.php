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
            $this->sendError('VALIDATION_ERROR', 'A drawn boundary needs between 3 and 500 corners.', 400);
        }
        $out = [];
        foreach ($pts as $pt) {
            if (!is_array($pt) || count($pt) !== 2 || !is_numeric($pt[0]) || !is_numeric($pt[1])
                || $pt[0] < -90 || $pt[0] > 90 || $pt[1] < -180 || $pt[1] > 180) {
                $this->sendError('VALIDATION_ERROR', 'The drawn boundary contains an invalid point.', 400);
            }
            $out[] = [round((float)$pt[0], 6), round((float)$pt[1], 6)];
        }
        return json_encode($out);
    }

    // ── Field boundaries (drawn on the map) ──────────────────────────────────

    /**
     * Area in hectares and centre of a polygon of [lat, lng] points. A flat projection around the polygon's middle is
     * accurate to well under 1% at field scale (the same method as js/map-picker.js, so the two always agree).
     */
    public static function measure(array $pts): array {
        $n = count($pts);
        if ($n < 3) return ['hectares' => 0.0, 'lat' => null, 'lng' => null];
        $lat0 = array_sum(array_column($pts, 0)) / $n; $lng0 = array_sum(array_column($pts, 1)) / $n;
        $kx = 111320 * cos(deg2rad($lat0)); $ky = 110540;
        $xy = array_map(function ($p) use ($lat0, $lng0, $kx, $ky) { return [($p[1] - $lng0) * $kx, ($p[0] - $lat0) * $ky]; }, $pts);
        $a = 0.0; $cx = 0.0; $cy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $j = ($i + 1) % $n;
            $cross = $xy[$i][0] * $xy[$j][1] - $xy[$j][0] * $xy[$i][1];
            $a += $cross; $cx += ($xy[$i][0] + $xy[$j][0]) * $cross; $cy += ($xy[$i][1] + $xy[$j][1]) * $cross;
        }
        $a /= 2;
        if (abs($a) < 1e-6) return ['hectares' => 0.0, 'lat' => $lat0, 'lng' => $lng0];
        return ['hectares' => round(abs($a) / 10000, 3), 'lat' => $lat0 + ($cy / (6 * $a)) / $ky, 'lng' => $lng0 + ($cx / (6 * $a)) / $kx];
    }

    /** Is a [lat, lng] point inside a polygon of [lat, lng] points? (ray casting) */
    public static function inside(array $pt, array $poly): bool {
        $in = false; $n = count($poly);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$yi, $xi] = $poly[$i]; [$yj, $xj] = $poly[$j];
            if ((($yi > $pt[0]) !== ($yj > $pt[0])) && ($pt[1] < ($xj - $xi) * ($pt[0] - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) $in = !$in;
        }
        return $in;
    }

    /** A field's stored boundary (GeoJSON Polygon, [lng, lat] order) as [lat, lng] points, or null. */
    public static function fieldPoints(?string $geojson): ?array {
        if (!$geojson) return null;
        $g = json_decode($geojson, true);
        $ring = $g['coordinates'][0] ?? null;
        if (!is_array($ring) || count($ring) < 4) return null;
        $pts = array_map(function ($c) { return [(float)$c[1], (float)$c[0]]; }, $ring);
        array_pop($pts);                                       // GeoJSON repeats the first point at the end
        return $pts;
    }

    /**
     * Validate a field boundary drawn on the map ([lat, lng] points, as the map picker gives them) and turn it into the
     * GeoJSON Polygon that is stored. Returns [geojson or null, hectares or null].
     */
    private function cleanFieldBoundary($raw): array {
        if ($raw === null || $raw === '' || $raw === []) return [null, null];
        $pts = json_decode($this->cleanBoundary($raw), true);
        $m = self::measure($pts);
        if ($m['hectares'] < 0.005) $this->sendError('VALIDATION_ERROR', 'The drawn field is too small to measure. Draw its corners again.', 400);
        $ring = array_map(function ($p) { return [$p[1], $p[0]]; }, $pts);
        $ring[] = $ring[0];
        return [json_encode(['type' => 'Polygon', 'coordinates' => [$ring]]), round($m['hectares'], 2)];
    }

    /** Friendly checks on a drawn field: corners outside the farm's own boundary. */
    private function fieldWarnings(int $farmId, ?string $geojson): array {
        $pts = self::fieldPoints($geojson);
        if (!$pts) return [];
        $farm = $this->farmRow($farmId);
        $fb = $farm && $farm['boundary'] ? json_decode($farm['boundary'], true) : null;
        if (!$fb || count($fb) < 3) return [];
        $out = 0;
        foreach ($pts as $p) if (!self::inside($p, $fb)) $out++;
        return $out ? [$out . ' of the ' . count($pts) . ' corners lie outside the farm boundary. Check the drawing, or redraw the farm boundary.'] : [];
    }

    /** Add the drawn boundary as points and its measured area to field rows. */
    private static function decorateField(array &$f): void {
        $f['boundary'] = self::fieldPoints($f['boundary_geojson'] ?? null);
        $f['drawn_ha'] = $f['boundary'] ? round(self::measure($f['boundary'])['hectares'], 2) : null;
        unset($f['boundary_geojson']);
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
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) self::decorateField($r);
        unset($r);
        $this->sendSuccess($rows);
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
        self::decorateField($field);

        $this->sendSuccess($field);
    }

    public function createField(int $farmId): void {
        $user = Middleware::authorize('fields', 'create');
        $this->guard($user, 'farm', $farmId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name', 'size_hectares']);

        $name = trim($body['name']);
        [$boundary, $drawnHa] = $this->cleanFieldBoundary($body['boundary'] ?? null);
        $size = (float)$body['size_hectares'];
        if ($size <= 0 && $drawnHa) $size = $drawnHa;
        if ($size <= 0) {
            $this->sendError('VALIDATION_ERROR', 'Field size must be greater than zero.', 400);
        }
        $soil = $body['soil_type'] ?? 'Loamy';

        $stmt = $this->db->prepare("
            INSERT INTO fields (farm_id, name, size_hectares, soil_type, boundary_geojson, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$farmId, $name, $size, $soil, $boundary]);
        $fieldId = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'FIELD_CREATE', $fieldId, "Created field {$name} ({$size} ha)" . ($drawnHa ? ", drawn on the map ({$drawnHa} ha)" : ''));

        $stmt = $this->db->prepare("SELECT * FROM fields WHERE id = ?");
        $stmt->execute([$fieldId]);
        $row = $stmt->fetch();
        $row['warnings'] = $this->fieldWarnings($farmId, $boundary);
        self::decorateField($row);
        $this->sendSuccess($row, 201);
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
        $boundary = $existing['boundary_geojson'];
        if (array_key_exists('boundary', $body)) [$boundary] = $this->cleanFieldBoundary($body['boundary']);

        $stmt = $this->db->prepare("UPDATE fields SET name = ?, size_hectares = ?, soil_type = ?, boundary_geojson = ? WHERE id = ?");
        $stmt->execute([$name, $size, $soil, $boundary, $id]);

        Middleware::logAudit($user['id'], 'FIELD_UPDATE', $id, "Updated field {$name}" . (array_key_exists('boundary', $body) ? ($boundary ? ' (boundary redrawn)' : ' (boundary removed)') : ''));
        $stmt = $this->db->prepare("SELECT * FROM fields WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        $row['warnings'] = $this->fieldWarnings((int)$existing['farm_id'], $boundary);
        self::decorateField($row);
        $this->sendSuccess($row);
    }

    public function deleteField(int $id): void {
        $user = Middleware::authorize('fields', 'delete');
        $this->guard($user, 'field', $id);
        $stmt = $this->db->prepare("DELETE FROM fields WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'FIELD_DELETE', $id, "Deleted field ID {$id}");
        $this->sendSuccess(['message' => "Field {$id} deleted successfully."]);
    }

    // ── The living map: every field with what is happening on it now ─────────

    /**
     * GET /farms/{id}/map. The farm boundary and each field's drawn shape, coloured by what matters today: the crop and
     * its stage, open pest and disease reports, whether the Advisor says to irrigate, the last work done and what is due
     * next. One call, so the map can show the whole farm at a glance.
     */
    public function farmMap(int $farmId): void {
        $user = Middleware::authorize('farm_map', 'view');
        $this->guard($user, 'farm', $farmId);
        $farm = $this->farmRow($farmId);
        $st = $this->db->prepare('SELECT * FROM fields WHERE farm_id = ? ORDER BY name');
        $st->execute([$farmId]);
        $fields = $st->fetchAll();

        // Advisor status per field (irrigation) and per farm (weather), from the same rules as the Advisor page
        $irr = []; $weather = null;
        try {
            require_once __DIR__ . '/../advisor_core/Advisor.php';
            $ctx = Advisor::buildContext($this->db, ['id' => $farmId, 'name' => $farm['name'], 'latitude' => $farm['latitude'], 'longitude' => $farm['longitude']], 'en');
            $weather = ($ctx['weather']['available'] ?? false) ? ['current' => $ctx['weather']['current'] ?? null, 'today' => $ctx['weather']['daily'][0] ?? null] : null;
            foreach (AdvisorRender::all(AdvisorRules::evaluate($ctx), 'en') as $r) {
                if ($r['category'] === 'irrigation' && $r['field_id']) $irr[(int)$r['field_id']] = ['rule' => $r['rule'], 'title' => $r['title'], 'priority' => $r['priority']];
            }
        } catch (Throwable $e) { error_log('Farm map advice: ' . $e->getMessage()); }

        $out = [];
        foreach ($fields as $f) {
            $id = (int)$f['id'];
            $c = $this->db->prepare("SELECT id, crop_name, variety, status, planting_date, expected_harvest_date, area_ha FROM crops WHERE field_id = ? AND status IN ('growing','planned') ORDER BY (status = 'growing') DESC, planting_date DESC LIMIT 1");
            $c->execute([$id]);
            $crop = $c->fetch() ?: null;
            if ($crop && $crop['planting_date'] && $crop['expected_harvest_date'] && $crop['status'] === 'growing') {
                $tot = max(1, strtotime($crop['expected_harvest_date']) - strtotime($crop['planting_date']));
                $crop['progress_pct'] = (int)max(0, min(100, round((time() - strtotime($crop['planting_date'])) / $tot * 100)));
                $crop['days_to_harvest'] = (int)floor((strtotime($crop['expected_harvest_date']) - time()) / 86400);
            }
            $p = $this->db->prepare("SELECT COUNT(*) AS n, MAX(FIELD(severity, 'low', 'medium', 'high')) AS worst, SUBSTRING_INDEX(GROUP_CONCAT(name ORDER BY FIELD(severity, 'high', 'medium', 'low'), date DESC SEPARATOR '|'), '|', 1) AS top
                                     FROM pest_disease_reports WHERE field_id = ? AND resolved = 0");
            $p->execute([$id]);
            $pest = $p->fetch();
            $a = $this->db->prepare('SELECT a.type, a.date FROM crop_activities a JOIN crops c ON c.id = a.crop_id WHERE c.field_id = ? ORDER BY a.date DESC, a.id DESC LIMIT 1');
            $a->execute([$id]);
            $last = $a->fetch() ?: null;
            $r = $this->db->prepare("SELECT title, due_date FROM reminders WHERE field_id = ? AND status = 'open' AND due_date >= CURDATE() - INTERVAL 7 DAY ORDER BY due_date LIMIT 1");
            $r->execute([$id]);
            $next = $r->fetch() ?: null;
            $pts = self::fieldPoints($f['boundary_geojson']);
            $worst = [1 => 'low', 2 => 'medium', 3 => 'high'][(int)$pest['worst']] ?? null;
            $status = $worst === 'high' ? 'alert' : (isset($irr[$id]) && in_array($irr[$id]['rule'], ['irrigation.now', 'irrigation.now_no_system'], true) ? 'thirsty' : ($crop ? ($crop['status'] === 'growing' ? 'growing' : 'planned') : 'idle'));
            $out[] = ['id' => $id, 'name' => $f['name'], 'size_hectares' => (float)$f['size_hectares'], 'soil_type' => $f['soil_type'],
                      'boundary' => $pts, 'drawn_ha' => $pts ? round(self::measure($pts)['hectares'], 2) : null,
                      'crop' => $crop, 'pests' => ['open' => (int)$pest['n'], 'worst' => $worst, 'top' => $pest['top']],
                      'irrigation' => $irr[$id] ?? null, 'last_activity' => $last, 'next_reminder' => $next, 'status' => $status];
        }
        $this->sendSuccess([
            'farm' => ['id' => $farmId, 'name' => $farm['name'], 'lat' => $farm['latitude'] !== null ? (float)$farm['latitude'] : null, 'lng' => $farm['longitude'] !== null ? (float)$farm['longitude'] : null,
                       'boundary' => $farm['boundary'] ? json_decode($farm['boundary'], true) : null],
            'fields' => $out, 'weather' => $weather,
            'drawn' => count(array_filter($out, function ($x) { return $x['boundary']; })), 'total' => count($out),
        ]);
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
