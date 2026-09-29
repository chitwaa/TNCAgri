<?php
/**
 * FFMS Suppliers & Procurement Controller
 * Database: MySQL 'ffms' (tables: suppliers, purchase_orders)
 */

require_once __DIR__ . '/BaseController.php';

class SupplierController extends BaseController {

    public function listSuppliers(): void {
        $user = Middleware::authorize('suppliers', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 's.farm_id');
        if (!empty($_GET['farm_id'])) { $where[] = "s.farm_id = " . (int)$_GET['farm_id']; }

        if (!empty($_GET['search'])) {
            $where[] = "(s.name LIKE ? OR s.category LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT s.*, 
            (SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = s.id) as orders_count,
            (SELECT COALESCE(SUM(quantity * unit_cost), 0) FROM purchase_orders WHERE supplier_id = s.id) as total_procurement_value
            FROM suppliers s
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY s.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getSupplier(int $id): void {
        $user = Middleware::authorize('suppliers', 'get');
        $this->guard($user, 'supplier', $id);
        $stmt = $this->db->prepare("SELECT * FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        $supplier = $stmt->fetch();
        if (!$supplier) {
            $this->sendError('NOT_FOUND', 'Supplier not found in database.', 404);
        }

        $poStmt = $this->db->prepare("SELECT * FROM purchase_orders WHERE supplier_id = ? ORDER BY order_date DESC");
        $poStmt->execute([$id]);
        $supplier['purchase_orders'] = $poStmt->fetchAll();

        $this->sendSuccess($supplier);
    }

    public function createSupplier(): void {
        $user = Middleware::authorize('suppliers', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name']);

        $name = trim($body['name']);
        $farmId = $this->resolveFarmId($user, $body);
        $phone = !empty($body['phone']) ? trim($body['phone']) : null;
        $category = !empty($body['category']) ? trim($body['category']) : 'General Supplies';
        $rating = isset($body['rating']) ? (float)$body['rating'] : 5.0;

        $stmt = $this->db->prepare("
            INSERT INTO suppliers (name, phone, category, rating, farm_id, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$name, $phone, $category, $rating, $farmId]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'SUPPLIER_CREATE', $id, "Added supplier: {$name}");

        $stmt = $this->db->prepare("SELECT * FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateSupplier(int $id): void {
        $user = Middleware::authorize('suppliers', 'update');
        $this->guard($user, 'supplier', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Supplier not found.', 404);
        }

        $name = $body['name'] ?? $existing['name'];
        $phone = array_key_exists('phone', $body) ? $body['phone'] : $existing['phone'];
        $category = $body['category'] ?? $existing['category'];
        $rating = isset($body['rating']) ? (float)$body['rating'] : $existing['rating'];

        $stmt = $this->db->prepare("
            UPDATE suppliers SET name = ?, phone = ?, category = ?, rating = ?
            WHERE id = ?
        ");
        $stmt->execute([$name, $phone, $category, $rating, $id]);

        $stmt = $this->db->prepare("SELECT * FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteSupplier(int $id): void {
        $user = Middleware::authorize('suppliers', 'delete');
        $this->guard($user, 'supplier', $id);
        $stmt = $this->db->prepare("DELETE FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'SUPPLIER_DELETE', $id, "Deleted supplier ID {$id}");
        $this->sendSuccess(['message' => "Supplier {$id} deleted successfully."]);
    }

    // --- Purchase Orders ---

    public function listPurchaseOrders(): void {
        $user = Middleware::authorize('purchase_orders', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'po.farm_id');
        if (!empty($_GET['farm_id'])) { $where[] = "po.farm_id = " . (int)$_GET['farm_id']; }

        if (!empty($_GET['supplier_id'])) {
            $where[] = "po.supplier_id = ?";
            $params[] = $_GET['supplier_id'];
        }
        if (!empty($_GET['status'])) {
            $where[] = "po.status = ?";
            $params[] = $_GET['status'];
        }

        $sql = "
            SELECT po.*, s.name as supplier_name, s.phone as supplier_phone
            FROM purchase_orders po
            JOIN suppliers s ON po.supplier_id = s.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY po.order_date DESC, po.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function createPurchaseOrder(): void {
        $user = Middleware::authorize('purchase_orders', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['supplier_id', 'item_description', 'quantity', 'unit_cost', 'order_date']);

        $supplierId = (int)$body['supplier_id'];
        $farmId = $this->guard($user, 'supplier', $supplierId);
        $itemDesc = trim($body['item_description']);
        $qty = (float)$body['quantity'];
        $unitCost = (float)$body['unit_cost'];
        $orderDate = $body['order_date'];
        $status = in_array($body['status'] ?? '', ['pending', 'received', 'paid']) ? $body['status'] : 'pending';

        $stmt = $this->db->prepare("
            INSERT INTO purchase_orders (supplier_id, farm_id, item_description, quantity, unit_cost, status, order_date)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$supplierId, $farmId, $itemDesc, $qty, $unitCost, $status, $orderDate]);
        $poId = (int)$this->db->lastInsertId();

        $this->syncFinanceExpenseIfPaid($poId, $status, $qty * $unitCost, $itemDesc, $orderDate, $user['id']);

        $stmt = $this->db->prepare("SELECT * FROM purchase_orders WHERE id = ?");
        $stmt->execute([$poId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updatePurchaseOrderStatus(int $id): void {
        $user = Middleware::authorize('purchase_orders', 'update');
        $this->guard($user, 'po', $id);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['status']);

        $status = in_array($body['status'], ['pending', 'received', 'paid']) ? $body['status'] : 'pending';

        $stmt = $this->db->prepare("SELECT * FROM purchase_orders WHERE id = ?");
        $stmt->execute([$id]);
        $po = $stmt->fetch();
        if (!$po) {
            $this->sendError('NOT_FOUND', 'Purchase order not found.', 404);
        }

        $stmt = $this->db->prepare("UPDATE purchase_orders SET status = ? WHERE id = ?");
        $stmt->execute([$status, $id]);

        $total = (float)$po['quantity'] * (float)$po['unit_cost'];
        $this->syncFinanceExpenseIfPaid($id, $status, $total, $po['item_description'], $po['order_date'], $user['id']);

        $stmt = $this->db->prepare("SELECT * FROM purchase_orders WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    private function syncFinanceExpenseIfPaid(int $poId, string $status, float $amount, string $itemDesc, string $date, int $userId): void {
        if ($status !== 'paid') return;

        // Check if already synced in finance_transactions
        $check = $this->db->prepare("SELECT id FROM finance_transactions WHERE description LIKE ?");
        $check->execute(["%PO #{$poId}%"]);
        if (!$check->fetch()) {
            // Book the expense to the purchase order's own farm (never to "any" farm)
            $fStmt = $this->db->prepare("SELECT farm_id FROM purchase_orders WHERE id = ?");
            $fStmt->execute([$poId]);
            $farmId = (int)$fStmt->fetchColumn();
            if (!$farmId) return;

            $stmt = $this->db->prepare("
                INSERT INTO finance_transactions (farm_id, type, category, amount, currency, description, date, created_by)
                VALUES (?, 'expense', 'procurement', ?, 'ZMW', ?, ?, ?)
            ");
            $stmt->execute([$farmId, $amount, "Payment for PO #{$poId}: {$itemDesc}", $date, $userId]);
        }
    }

    /** Router alias */
    public function updatePurchaseOrder(int $id): void {
        $this->updatePurchaseOrderStatus($id);
    }

    public function getPurchaseOrder(int $id): void {
        $user = Middleware::authorize('purchase_orders', 'get');
        $this->guard($user, 'po', $id);
        $stmt = $this->db->prepare("
            SELECT po.*, s.name as supplier_name, s.phone as supplier_phone
            FROM purchase_orders po
            JOIN suppliers s ON po.supplier_id = s.id
            WHERE po.id = ?
        ");
        $stmt->execute([$id]);
        $po = $stmt->fetch();
        if (!$po) {
            $this->sendError('NOT_FOUND', 'Purchase order not found.', 404);
        }
        $this->sendSuccess($po);
    }

    public function deletePurchaseOrder(int $id): void {
        $user = Middleware::authorize('purchase_orders', 'delete');
        $this->guard($user, 'po', $id);
        $stmt = $this->db->prepare("SELECT id FROM purchase_orders WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            $this->sendError('NOT_FOUND', 'Purchase order not found.', 404);
        }
        $stmt = $this->db->prepare("DELETE FROM purchase_orders WHERE id = ?");
        $stmt->execute([$id]);
        Middleware::logAudit($user['id'], 'PURCHASE_ORDER_DELETE', $id, "Deleted purchase order ID {$id}");
        $this->sendSuccess(['message' => "Purchase order {$id} deleted successfully."]);
    }
}
?>