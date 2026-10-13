<?php
/**
 * FFMS Financial Management Controller
 * Database: MySQL 'ffms' (table: finance_transactions)
 */

require_once __DIR__ . '/BaseController.php';

class FinanceController extends BaseController {

    public function listTransactions(): void {
        $user = Middleware::authorize('finance_transactions', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 't.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "t.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['type'])) {
            $where[] = "t.type = ?";
            $params[] = $_GET['type'];
        }
        if (!empty($_GET['category'])) {
            $where[] = "t.category = ?";
            $params[] = $_GET['category'];
        }
        if (!empty($_GET['from'])) {
            $where[] = "t.date >= ?";
            $params[] = $_GET['from'];
        }
        if (!empty($_GET['to'])) {
            $where[] = "t.date <= ?";
            $params[] = $_GET['to'];
        }
        if (!empty($_GET['search'])) {
            $where[] = "(t.description LIKE ? OR t.category LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT t.*, fm.name as farm_name, c.crop_name, u.name as created_by_name
            FROM finance_transactions t
            JOIN farms fm ON t.farm_id = fm.id
            LEFT JOIN crops c ON t.crop_id = c.id
            LEFT JOIN users u ON t.created_by = u.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY t.date DESC, t.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getTransaction(int $id): void {
        $user = Middleware::authorize('finance_transactions', 'get');
        $this->guard($user, 'txn', $id);
        $stmt = $this->db->prepare("
            SELECT t.*, fm.name as farm_name, c.crop_name, u.name as created_by_name
            FROM finance_transactions t
            JOIN farms fm ON t.farm_id = fm.id
            LEFT JOIN crops c ON t.crop_id = c.id
            LEFT JOIN users u ON t.created_by = u.id
            WHERE t.id = ?
        ");
        $stmt->execute([$id]);
        $tx = $stmt->fetch();
        if (!$tx) {
            $this->sendError('NOT_FOUND', 'Transaction not found in database.', 404);
        }
        $this->sendSuccess($tx);
    }

    public function createTransaction(): void {
        $user = Middleware::authorize('finance_transactions', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'type', 'category', 'amount', 'date']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $type = $body['type']; // 'income' or 'expense'
        $category = trim($body['category']);
        $amount = (float)$body['amount'];
        $currency = $body['currency'] ?? 'ZMW';
        $desc = !empty($body['description']) ? trim($body['description']) : null;
        $costType = $this->costType($user, $body, $type);
        $cropId = !empty($body['crop_id']) ? (int)$body['crop_id'] : null;
        if ($cropId && Scope::farmOf('crop', $cropId) !== $farmId) {
            $this->sendError('VALIDATION_ERROR', 'That crop does not belong to the selected farm.', 400);
        }
        if (!in_array($type, ['income', 'expense'], true) || $amount <= 0) {
            $this->sendError('VALIDATION_ERROR', 'Type must be income or expense and amount must be greater than zero.', 400);
        }
        $date = $body['date'];

        $stmt = $this->db->prepare("
            INSERT INTO finance_transactions (farm_id, type, category, cost_type, amount, currency, description, crop_id, date, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$farmId, $type, $category, $costType, $amount, $currency, $desc, $cropId, $date, $user['id']]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'FINANCE_CREATE', $id, "Logged {$type} of {$currency} {$amount} ({$category})");

        $stmt = $this->db->prepare("SELECT * FROM finance_transactions WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateTransaction(int $id): void {
        $user = Middleware::authorize('finance_transactions', 'update');
        $this->guard($user, 'txn', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM finance_transactions WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Transaction not found in database.', 404);
        }

        $farmId = $body['farm_id'] ?? $existing['farm_id'];
        if ((int)$farmId !== (int)$existing['farm_id']) { $this->guardFarm($user, (int)$farmId); }
        $type = $body['type'] ?? $existing['type'];
        $category = $body['category'] ?? $existing['category'];
        $amount = isset($body['amount']) ? (float)$body['amount'] : $existing['amount'];
        $currency = $body['currency'] ?? $existing['currency'];
        $desc = array_key_exists('description', $body) ? $body['description'] : $existing['description'];
        $cropId = array_key_exists('crop_id', $body) ? (!empty($body['crop_id']) ? (int)$body['crop_id'] : null) : $existing['crop_id'];
        $date = $body['date'] ?? $existing['date'];
        $costType = array_key_exists('cost_type', $body) || array_key_exists('cost_type_other', $body) ? $this->costType($user, $body, $type) : ($type === 'expense' ? $existing['cost_type'] : null);

        $stmt = $this->db->prepare("
            UPDATE finance_transactions SET 
                farm_id = ?, type = ?, category = ?, cost_type = ?, amount = ?, currency = ?, description = ?, crop_id = ?, date = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $type, $category, $costType, $amount, $currency, $desc, $cropId, $date, $id]);

        $stmt = $this->db->prepare("SELECT * FROM finance_transactions WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    /** Structured cost type, used by budgets and cost reports. Only spending has one; people can add types (OptionLists). */
    private function costType(array $user, array $body, string $type): ?string {
        if ($type !== 'expense') {
            // Income has no cost type: refuse one rather than store a contradiction (the form hides it for income)
            foreach (['cost_type', 'cost_type_other'] as $k) {
                if (isset($body[$k]) && trim((string)$body[$k]) !== '') $this->sendError('VALIDATION_ERROR', 'A cost type only applies to spending, not to income.', 400, ['field' => 'cost_type']);
            }
            return null;
        }
        return $this->listValue($user, 'cost_type', $body, 'cost_type', null);
    }

    public function deleteTransaction(int $id): void {
        $user = Middleware::authorize('finance_transactions', 'delete');
        $this->guard($user, 'txn', $id);
        $stmt = $this->db->prepare("DELETE FROM finance_transactions WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'FINANCE_DELETE', $id, "Deleted financial transaction ID {$id}");
        $this->sendSuccess(['message' => "Transaction {$id} deleted successfully."]);
    }

    public function getSummary(): void {
        $user = Middleware::authorize('finance_transactions', 'summary');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['from'])) {
            $where[] = "date >= ?";
            $params[] = $_GET['from'];
        }
        if (!empty($_GET['to'])) {
            $where[] = "date <= ?";
            $params[] = $_GET['to'];
        }

        $whereClause = !empty($where) ? " WHERE " . implode(" AND ", $where) : "";

        // Total Income calculated dynamically from real DB
        $incStmt = $this->db->prepare("SELECT COALESCE(SUM(amount), 0) as total FROM finance_transactions {$whereClause} " . ($whereClause ? " AND type = 'income'" : " WHERE type = 'income'"));
        $incStmt->execute($params);
        $totalIncome = (float)$incStmt->fetch()['total'];

        // Total Expense calculated dynamically from real DB
        $expStmt = $this->db->prepare("SELECT COALESCE(SUM(amount), 0) as total FROM finance_transactions {$whereClause} " . ($whereClause ? " AND type = 'expense'" : " WHERE type = 'expense'"));
        $expStmt->execute($params);
        $totalExpense = (float)$expStmt->fetch()['total'];

        $netProfit = $totalIncome - $totalExpense;

        // Breakdown by Category directly from database
        $catStmt = $this->db->prepare("
            SELECT type, category, COALESCE(SUM(amount), 0) as total, COUNT(*) as count
            FROM finance_transactions {$whereClause}
            GROUP BY type, category
            ORDER BY total DESC
        ");
        $catStmt->execute($params);
        $categories = $catStmt->fetchAll();

        // Recent 5 transactions from database
        $recentStmt = $this->db->prepare("
            SELECT * FROM finance_transactions {$whereClause}
            ORDER BY date DESC, id DESC LIMIT 5
        ");
        $recentStmt->execute($params);
        $recent = $recentStmt->fetchAll();

        // Unit economics (spec: cost per hectare, cost per kilogram, return on investment)
        $farmCond = !empty($_GET['farm_id']) ? ' AND f.farm_id = ' . (int)$_GET['farm_id'] : '';
        $ha = (float)$this->db->query("SELECT COALESCE(SUM(f.size_hectares),0) FROM fields f WHERE " . $this->scopeWhere($user, 'f.farm_id') . $farmCond)->fetchColumn();
        $hp = [];
        $hSql = "SELECT COALESCE(SUM(h.quantity_kg),0) FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id WHERE " . $this->scopeWhere($user, 'f.farm_id') . $farmCond;
        if (!empty($_GET['from'])) { $hSql .= ' AND h.harvest_date >= ?'; $hp[] = $_GET['from']; }
        if (!empty($_GET['to']))   { $hSql .= ' AND h.harvest_date <= ?'; $hp[] = $_GET['to']; }
        $hs = $this->db->prepare($hSql);
        $hs->execute($hp);
        $kg = (float)$hs->fetchColumn();

        $this->sendSuccess([
            'hectares' => $ha,
            'harvested_kg' => $kg,
            'cost_per_hectare' => $ha > 0 ? round($totalExpense / $ha, 2) : null,
            'cost_per_kg' => $kg > 0 ? round($totalExpense / $kg, 2) : null,
            'roi_pct' => $totalExpense > 0 ? round(($netProfit / $totalExpense) * 100, 1) : null,
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_profit' => $netProfit,
            'profit_margin_pct' => $totalIncome > 0 ? round(($netProfit / $totalIncome) * 100, 2) : 0,
            'categories' => $categories,
            'recent_transactions' => $recent
        ]);
    }
}
?>