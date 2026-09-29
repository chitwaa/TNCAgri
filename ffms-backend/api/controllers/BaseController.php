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

/** Thrown instead of answering over HTTP when a controller is run "internally" (by the AI assistant's tools). */
class InternalResult extends Exception {
    public $data; public int $status; public ?string $errorCode = null;
    public function __construct($data, int $status = 200, ?string $errorCode = null, string $message = '') { parent::__construct($message); $this->data = $data; $this->status = $status; $this->errorCode = $errorCode; }
    public function isError(): bool { return $this->errorCode !== null; }
}

class BaseController {
    protected PDO $db;
    protected ?array $user = null;
    /** When true, results and errors are thrown as InternalResult instead of being echoed, so code can reuse a controller safely. */
    public bool $internal = false;

    public function __construct() {
        $this->db = getDbConnection();
    }

    /**
     * Parse incoming JSON request body.
     */
    protected function getJsonBody(): array {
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