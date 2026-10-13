<?php
/**
 * FFMS Data Scope — farm-level data isolation.
 *
 * RBAC (rbac.php) answers "may this role do this action?". Scope answers "on WHICH farms?".
 *   admin      -> every farm
 *   farm_owner -> farms they own (+ any they were also added to)
 *   others     -> farms they were assigned to via farm_members
 *
 * Every list query is narrowed with Scope::sql() and every single-record operation goes through
 * BaseController::guard(), so a user can never read or change another farm's data by guessing ids.
 */

require_once __DIR__ . '/db.php';

class Scope {
    private static array $cache = [];

    /** Farm ids the user may access, or null for "all farms" (admin). */
    public static function farmIds(array $user): ?array {
        if (($user['role'] ?? '') === 'admin') {
            return null;
        }
        $uid = (int)$user['id'];
        if (isset(self::$cache[$uid])) {
            return self::$cache[$uid];
        }
        $db = getDbConnection();
        $stmt = $db->prepare("
            SELECT id FROM farms WHERE owner_id = ?
            UNION
            SELECT farm_id FROM farm_members WHERE user_id = ?
        ");
        $stmt->execute([$uid, $uid]);
        return self::$cache[$uid] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Forget cached scope (after membership changes within one request). */
    public static function flush(?int $userId = null): void {
        if ($userId === null) self::$cache = [];
        else unset(self::$cache[$userId]);
    }

    public static function hasFarm(array $user, int $farmId): bool {
        $ids = self::farmIds($user);
        return $ids === null || in_array($farmId, $ids, true);
    }

    /**
     * SQL condition limiting $column (a farm id column) to the user's farms.
     * Ids are cast to int, so it is safe to inline.
     */
    public static function sql(array $user, string $column): string {
        $ids = self::farmIds($user);
        if ($ids === null) return '1=1';
        if (!$ids) return '1=0';
        return "{$column} IN (" . implode(',', $ids) . ")";
    }

    /** First accessible farm, used as the default when a create request doesn't name one. */
    public static function defaultFarm(array $user): ?int {
        $ids = self::farmIds($user);
        if ($ids === null) {
            $id = getDbConnection()->query("SELECT MIN(id) FROM farms")->fetchColumn();
            return $id ? (int)$id : null;
        }
        return $ids ? min($ids) : null;
    }

    /** The employee record linked to this login (workers), if any. */
    public static function employeeIds(array $user): array {
        $stmt = getDbConnection()->prepare("SELECT id FROM employees WHERE user_id = ?");
        $stmt->execute([(int)$user['id']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** SQL that resolves the farm id of one record of each entity type. */
    public const FARM_OF = [
        'farm'      => "SELECT id FROM farms WHERE id = ?",
        'field'     => "SELECT farm_id FROM fields WHERE id = ?",
        'crop'      => "SELECT f.farm_id FROM crops c JOIN fields f ON c.field_id = f.id WHERE c.id = ?",
        'system'    => "SELECT f.farm_id FROM irrigation_systems i JOIN fields f ON i.field_id = f.id WHERE i.id = ?",
        'schedule'  => "SELECT f.farm_id FROM irrigation_schedules s JOIN irrigation_systems i ON s.system_id = i.id JOIN fields f ON i.field_id = f.id WHERE s.id = ?",
        'animal'    => "SELECT farm_id FROM animals WHERE id = ?",
        'activity'  => "SELECT f.farm_id FROM crop_activities a JOIN crops c ON c.id = a.crop_id JOIN fields f ON f.id = c.field_id WHERE a.id = ?",
        'vaccination' => "SELECT a.farm_id FROM animal_vaccinations v JOIN animals a ON a.id = v.animal_id WHERE v.id = ?",
        'item'      => "SELECT farm_id FROM inventory_items WHERE id = ?",
        'equipment' => "SELECT farm_id FROM equipment WHERE id = ?",
        'employee'  => "SELECT farm_id FROM employees WHERE id = ?",
        'task'      => "SELECT e.farm_id FROM employee_tasks t JOIN employees e ON t.employee_id = e.id WHERE t.id = ?",
        'harvest'   => "SELECT f.farm_id FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id WHERE h.id = ?",
        'weather'   => "SELECT farm_id FROM weather_logs WHERE id = ?",
        'warehouse' => "SELECT farm_id FROM warehouses WHERE id = ?",
        'wstock'    => "SELECT w.farm_id FROM warehouse_stock ws JOIN warehouses w ON ws.warehouse_id = w.id WHERE ws.id = ?",
        'txn'       => "SELECT farm_id FROM finance_transactions WHERE id = ?",
        'customer'  => "SELECT farm_id FROM customers WHERE id = ?",
        'order'     => "SELECT farm_id FROM sales_orders WHERE id = ?",
        'supplier'  => "SELECT farm_id FROM suppliers WHERE id = ?",
        'po'        => "SELECT farm_id FROM purchase_orders WHERE id = ?",
        'seedlot'   => "SELECT farm_id FROM seed_lots WHERE id = ?",
        'invoice'   => "SELECT farm_id FROM invoices WHERE id = ?",
        'loan'      => "SELECT farm_id FROM loans WHERE id = ?",
        'photo'     => "SELECT farm_id FROM photos WHERE id = ?",
        'destination' => "SELECT farm_id FROM market_destinations WHERE id = ?",
        'contract'  => "SELECT farm_id FROM contracts WHERE id = ?",
        'pest'      => "SELECT COALESCE(f.farm_id, a.farm_id) FROM pest_disease_reports p LEFT JOIN fields f ON p.field_id = f.id LEFT JOIN animals a ON p.animal_id = a.id WHERE p.id = ?",
    ];

    public static function farmOf(string $entity, int $id): ?int {
        if (!isset(self::FARM_OF[$entity])) {
            throw new InvalidArgumentException("Unknown scope entity: {$entity}");
        }
        $stmt = getDbConnection()->prepare(self::FARM_OF[$entity]);
        $stmt->execute([$id]);
        $v = $stmt->fetchColumn();
        return ($v === false || $v === null) ? null : (int)$v;
    }
}
