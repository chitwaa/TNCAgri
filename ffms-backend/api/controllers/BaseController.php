<?php
/**
 * FFMS Base Controller
 * Provides standardized response formatting and request utilities.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../jwt.php';
require_once __DIR__ . '/../middleware.php';
require_once __DIR__ . '/../scope.php';
require_once __DIR__ . '/../services/MessageService.php';
require_once __DIR__ . '/../services/OptionLists.php';
require_once __DIR__ . '/../services/Vaccinations.php';

/** Thrown instead of answering over HTTP when a controller is run "internally" (by the AI assistant). It is an Error, not an Exception, so a controller's own catch (Exception) around its transaction cannot swallow it and try to roll back a commit that already happened. */
class InternalResult extends Error {
    public $data; public int $status; public ?string $errorCode = null;
    public function __construct($data, int $status = 200, ?string $errorCode = null, string $message = '') { parent::__construct($message); $this->data = $data; $this->status = $status; $this->errorCode = $errorCode; }
    public function isError(): bool { return $this->errorCode !== null; }
}

/** A farm rule said no (not enough stock, a record on another farm ...): the message is meant for the person. */
class FarmRuleError extends RuntimeException {}

class BaseController {
    protected PDO $db;
    protected ?array $user = null;
    /** When true, results and errors are thrown as InternalResult instead of being echoed, so code can reuse a controller safely. */
    public bool $internal = false;
    /** A request body supplied by code that runs a controller internally (the assistant's confirmed actions). */
    public ?array $bodyOverride = null;

    public function __construct() {
        $this->db = getDbConnection();
    }

    /**
     * Parse incoming JSON request body.
     */
    /**
     * Expected yield per hectare for a crop, as used by the crop prediction: the average harvested yield per
     * hectare of that crop on the user's own farms, or a standard benchmark when there is no history yet.
     * Returns [kg per hectare, number of past seasons it is based on].
     */
    protected function yieldPerHa(array $user, string $cropName): array {
        static $cache = [];
        $key = ($user['id'] ?? 0) . '|' . strtolower($cropName);
        if (isset($cache[$key])) return $cache[$key];
        $first = explode(' ', trim($cropName))[0];
        $stmt = $this->db->prepare("
            SELECT AVG(c2.yield_kg / CASE WHEN f2.size_hectares > 0 THEN f2.size_hectares ELSE 1 END) AS per_ha, COUNT(*) AS n
            FROM crops c2 JOIN fields f2 ON c2.field_id = f2.id
            WHERE (c2.crop_name LIKE ? OR c2.crop_name = ?) AND c2.yield_kg > 0 AND c2.status = 'harvested'
              AND " . $this->scopeWhere($user, 'f2.farm_id'));
        $stmt->execute(['%' . $first . '%', $cropName]);
        $row = $stmt->fetch();
        $perHa = !empty($row['per_ha']) ? (float)$row['per_ha'] : 0.0;
        $n = (int)($row['n'] ?? 0);
        if ($perHa <= 0) {
            $benchmarks = ['maize' => 3800, 'corn' => 3800, 'tomato' => 18000, 'tomatoes' => 18000,
                           'wheat' => 3200, 'soybean' => 2400, 'soybeans' => 2400, 'potato' => 16000];
            $perHa = $benchmarks[strtolower($first)] ?? 3000.0;
            $n = 0;
        }
        return $cache[$key] = [$perHa, $n];
    }

    /** Expected harvest (kg) of one crop row: yield per hectare times the area planted (the whole field when not recorded). */
    protected function expectedYieldKg(array $user, array $crop): float {
        [$perHa] = $this->yieldPerHa($user, (string)$crop['crop_name']);
        $ha = (float)($crop['area_ha'] ?? 0) > 0 ? (float)$crop['area_ha'] : (float)($crop['size_hectares'] ?? 0);
        return round($perHa * $ha, 2);
    }

    protected function getJsonBody(): array {
        if ($this->bodyOverride !== null) return $this->bodyOverride;
        $raw = file_get_contents('php://input');
        if (empty($raw)) {
            return $_POST ?: [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Send standard success envelope.
     */
    protected function sendSuccess($data = null, int $httpCode = 200): void {
        OptionLists::flush($this->db);   // the record saved, so the dropdown options it introduced are kept
        if ($this->internal) throw new InternalResult($data, $httpCode);
        http_response_code($httpCode);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'data' => $data
        ]);
        exit;
    }

    /**
     * Send standard error envelope.
     */
    protected function sendError(string $code, string $message, int $httpCode = 400, $details = null): void {
        OptionLists::discard();          // nothing was saved, so nothing is added to a dropdown either
        if ($this->internal) throw new InternalResult(null, $httpCode, $code, $message);
        http_response_code($httpCode);
        header('Content-Type: application/json');
        $errorPayload = [
            'code' => $code,
            'message' => $message
        ];
        if ($details !== null) {
            $errorPayload['details'] = $details;
        }
        echo json_encode([
            'success' => false,
            'error' => $errorPayload
        ]);
        exit;
    }

    /**
     * Validate required fields in payload.
     */
    protected function validateRequired(array $data, array $requiredFields): void {
        $missing = [];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || trim((string)$data[$field]) === '') {
                $missing[] = $field;
            }
        }
        if (!empty($missing)) {
            $this->sendError('VALIDATION_ERROR', 'Missing required fields: ' . implode(', ', $missing), 400, ['missing' => $missing]);
        }
    }

    /**
     * The value to store for a dropdown that people can add to (see OptionLists): the option chosen in $field, or, when
     * that is "other", the name typed in "{$field}_other", added to the list once the record is saved.
     * Returns $fallback when nothing was chosen; answers 400 with a plain message when the value is not on the list.
     */
    protected function listValue(array $user, string $list, array $body, string $field, ?string $fallback = null): ?string {
        $value = $body[$field] ?? null;
        $typed = $body[$field . '_other'] ?? null;
        if (trim((string)$value) === '' && trim((string)$typed) === '') return $fallback;
        try {
            return OptionLists::resolve($this->db, $list, $value, $typed, isset($user['id']) ? (int)$user['id'] : null);
        } catch (InvalidArgumentException $e) {
            $this->sendError('VALIDATION_ERROR', $e->getMessage(), 400, ['field' => $field]);
        }
        return $fallback;
    }

    // ── Data scope (farm-level isolation) ────────────────────────────────────

    /**
     * Single-record gate. Resolves the farm a record belongs to and makes sure the user may access
     * it. Unknown ids and records on other farms both answer 404, so ids can't be probed.
     * Returns the record's farm id.
     */
    protected function guard(array $user, string $entity, int $id): int {
        $farmId = Scope::farmOf($entity, $id);
        if ($farmId === null || !Scope::hasFarm($user, $farmId)) {
            $this->sendError('NOT_FOUND', 'Record not found.', 404);
        }
        return $farmId;
    }

    /** The user must have access to this farm (used when a request names a farm_id / parent). */
    protected function guardFarm(array $user, int $farmId): void {
        if (!Scope::hasFarm($user, $farmId)) {
            $this->sendError('FORBIDDEN', 'You do not have access to this farm.', 403);
        }
    }

    /** SQL condition (no bound params) narrowing $column to the user's farms — push onto $where. */
    protected function scopeWhere(array $user, string $column): string {
        return Scope::sql($user, $column);
    }

    /** farm_id from the request, else the user's default farm; must be accessible. */
    protected function resolveFarmId(array $user, array $body): int {
        $farmId = !empty($body['farm_id']) ? (int)$body['farm_id'] : (Scope::defaultFarm($user) ?? 0);
        if (!$farmId) {
            $this->sendError('NO_FARM', 'You are not assigned to any farm yet. Ask the farm owner or an administrator to add you.', 403);
        }
        $this->guardFarm($user, $farmId);
        return $farmId;
    }

    /**
     * Notify the people who actually care about a farm event: the farm's owner plus any assigned
     * staff whose role is in $roles. (Notifications used to go only to whoever triggered the event.)
     */
    /**
     * Take stock out for something that used it (a spray, a treatment). Call it inside the caller's transaction: the item
     * row is locked, the balance checked, a stock movement written. Throws FarmRuleError with a plain message when the
     * item is on another farm or there is not enough. Returns [item row, new balance, unit cost or null].
     */
    protected function takeStock(array $user, int $farmId, int $itemId, float $qty, string $date, string $note): array {
        $st = $this->db->prepare('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE');
        $st->execute([$itemId]);
        $item = $st->fetch();
        if (!$item || (int)$item['farm_id'] !== $farmId) throw new FarmRuleError('That stock item belongs to a different farm.');
        if ($qty <= 0) throw new FarmRuleError('How much of ' . $item['item_name'] . ' was used? Give a quantity above zero.');
        $have = (float)$item['quantity'];
        if ($qty > $have + 1e-9) throw new FarmRuleError("Only {$have} {$item['unit']} of {$item['item_name']} is in stock, so {$qty} {$item['unit']} cannot be taken out.");
        $new = round($have - $qty, 2);
        $this->db->prepare('UPDATE inventory_items SET quantity = ? WHERE id = ?')->execute([$new, $itemId]);
        $this->db->prepare("INSERT INTO stock_movements (item_id, type, quantity, note, date, created_by) VALUES (?, 'stock_out', ?, ?, ?, ?)")
            ->execute([$itemId, $qty, mb_substr($note, 0, 255), $date, $user['id']]);
        $c = $this->db->prepare('SELECT unit_cost FROM inventory_costs WHERE item_id = ?');
        $c->execute([$itemId]);
        $cost = $c->fetchColumn();
        return [$item, $new, $cost !== false && $cost !== null ? (float)$cost : null];
    }

    /** After the transaction that took stock commits: tell the people who reorder when an item has fallen to its reorder level. */
    protected function lowStockCheck(int $farmId, array $item, float $newQty): void {
        if ($newQty <= (float)$item['reorder_level']) {
            $this->notifyFarm($farmId, 'inventory', "Low Stock Alert: {$item['item_name']} balance is at {$newQty} {$item['unit']} (reorder level: {$item['reorder_level']})", ['farm_owner', 'manager']);
        }
    }

    protected function notifyFarm(int $farmId, string $type, string $message, array $roles = ['farm_owner', 'manager']): void {
        $in = implode(',', array_fill(0, count($roles), '?'));
        $stmt = $this->db->prepare("
            SELECT DISTINCT u.id FROM users u
            WHERE u.active = 1 AND u.role IN ({$in}) AND (
                u.id = (SELECT owner_id FROM farms WHERE id = ?)
                OR u.id IN (SELECT user_id FROM farm_members WHERE farm_id = ?)
            )
        ");
        $stmt->execute(array_merge($roles, [$farmId, $farmId]));
        $ins = $this->db->prepare("INSERT INTO notifications (user_id, type, message, read_flag, created_at) VALUES (?, ?, ?, 0, NOW())");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $ins->execute([(int)$uid, $type, mb_substr($message, 0, 255)]);
            MessageService::forUser((int)$uid, 'FFMS alert', $message);
        }
    }

    /**
     * Helper for standard CRUD List with optional ?farm_id, ?search, ?page
     */
    protected function handleGenericList(string $table, array $allowedFilters = [], ?string $searchColumn = null, string $orderBy = 'id DESC'): void {
        $where = [];
        $params = [];

        if (isset($_GET['farm_id']) && in_array('farm_id', $allowedFilters)) {
            $where[] = "farm_id = ?";
            $params[] = $_GET['farm_id'];
        }

        foreach ($allowedFilters as $filter) {
            if ($filter !== 'farm_id' && isset($_GET[$filter])) {
                $where[] = "$filter = ?";
                $params[] = $_GET[$filter];
            }
        }

        if (!empty($_GET['search']) && $searchColumn) {
            $where[] = "$searchColumn LIKE ?";
            $params[] = '%' . trim($_GET['search']) . '%';
        }

        $sql = "SELECT * FROM {$table}";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY {$orderBy}";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $records = $stmt->fetchAll();

        $this->sendSuccess($records);
    }
}
?>