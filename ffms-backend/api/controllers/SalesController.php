<?php
/**
 * FFMS Customers & Sales CRM Controller
 * Database: MySQL 'ffms' (tables: customers, sales_orders, harvests)
 */

require_once __DIR__ . '/BaseController.php';

class SalesController extends BaseController {

    // --- Customers ---

    public function listCustomers(): void {
        $user = Middleware::authorize('customers', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'c.farm_id');
        if (!empty($_GET['farm_id'])) { $where[] = "c.farm_id = " . (int)$_GET['farm_id']; }

        if (!empty($_GET['search'])) {
            $where[] = "(c.name LIKE ? OR c.location LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT c.*,
            (SELECT COUNT(*) FROM sales_orders WHERE customer_id = c.id) as total_orders,
            (SELECT COALESCE(SUM(quantity_kg * unit_price), 0) FROM sales_orders WHERE customer_id = c.id) as total_spent
            FROM customers c
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY c.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getCustomer(int $id): void {
        $user = Middleware::authorize('customers', 'get');
        $this->guard($user, 'customer', $id);
        $stmt = $this->db->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$id]);
        $cust = $stmt->fetch();
        if (!$cust) {
            $this->sendError('NOT_FOUND', 'Customer not found in database.', 404);
        }

        $soStmt = $this->db->prepare("SELECT * FROM sales_orders WHERE customer_id = ? ORDER BY order_date DESC");
        $soStmt->execute([$id]);
        $cust['orders'] = $soStmt->fetchAll();

        $this->sendSuccess($cust);
    }

    public function createCustomer(): void {
        $user = Middleware::authorize('customers', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['name']);

        $name = trim($body['name']);
        $farmId = $this->resolveFarmId($user, $body);
        $phone = !empty($body['phone']) ? trim($body['phone']) : null;
        $loc = !empty($body['location']) ? trim($body['location']) : null;
        $type = in_array($body['type'] ?? '', ['individual', 'business']) ? $body['type'] : 'individual';

        $stmt = $this->db->prepare("
            INSERT INTO customers (name, phone, location, type, farm_id, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$name, $phone, $loc, $type, $farmId]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'CUSTOMER_CREATE', $id, "Added customer: {$name}");

        $stmt = $this->db->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateCustomer(int $id): void {
        $user = Middleware::authorize('customers', 'update');
        $this->guard($user, 'customer', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Customer not found.', 404);
        }

        $name = $body['name'] ?? $existing['name'];
        $phone = array_key_exists('phone', $body) ? $body['phone'] : $existing['phone'];
        $loc = array_key_exists('location', $body) ? $body['location'] : $existing['location'];
        $type = isset($body['type']) && in_array($body['type'], ['individual', 'business']) ? $body['type'] : $existing['type'];

        $stmt = $this->db->prepare("
            UPDATE customers SET name = ?, phone = ?, location = ?, type = ?
            WHERE id = ?
        ");
        $stmt->execute([$name, $phone, $loc, $type, $id]);

        $stmt = $this->db->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteCustomer(int $id): void {
        $user = Middleware::authorize('customers', 'delete');
        $this->guard($user, 'customer', $id);
        $stmt = $this->db->prepare("DELETE FROM customers WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'CUSTOMER_DELETE', $id, "Deleted customer ID {$id}");
        $this->sendSuccess(['message' => "Customer {$id} deleted successfully."]);
    }

    // --- Sales Orders ---

    public function listOrders(): void {
        $user = Middleware::authorize('sales_orders', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'so.farm_id');
        if (!empty($_GET['farm_id'])) { $where[] = "so.farm_id = " . (int)$_GET['farm_id']; }

        if (!empty($_GET['customer_id'])) {
            $where[] = "so.customer_id = ?";
            $params[] = $_GET['customer_id'];
        }
        if (!empty($_GET['status'])) {
            $where[] = "so.status = ?";
            $params[] = $_GET['status'];
        }

        $sql = "
            SELECT so.*, c.name as customer_name, c.phone as customer_phone, cr.crop_name
            FROM sales_orders so
            JOIN customers c ON so.customer_id = c.id
            LEFT JOIN harvests h ON so.harvest_id = h.id
            LEFT JOIN crops cr ON h.crop_id = cr.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY so.order_date DESC, so.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function createOrder(): void {
        $user = Middleware::authorize('sales_orders', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['customer_id', 'quantity_kg', 'unit_price', 'order_date']);

        $custId = (int)$body['customer_id'];
        $farmId = $this->guard($user, 'customer', $custId);
        $harvestId = !empty($body['harvest_id']) ? (int)$body['harvest_id'] : null;
        if ($harvestId && Scope::farmOf('harvest', $harvestId) !== $farmId) {
            $this->sendError('VALIDATION_ERROR', "That harvest belongs to a different farm than the customer's.", 400);
        }
        $qty = (float)$body['quantity_kg'];
        $unitPrice = (float)$body['unit_price'];
        $orderDate = $body['order_date'];
        $status = in_array($body['status'] ?? '', ['pending', 'paid', 'delivered']) ? $body['status'] : 'pending';

        $stmt = $this->db->prepare("
            INSERT INTO sales_orders (customer_id, farm_id, harvest_id, quantity_kg, unit_price, status, order_date)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$custId, $farmId, $harvestId, $qty, $unitPrice, $status, $orderDate]);
        $orderId = (int)$this->db->lastInsertId();

        $this->syncFinanceIncomeIfPaid($orderId, $status, $qty * $unitPrice, $orderDate, $harvestId, $user['id']);

        $stmt = $this->db->prepare("SELECT * FROM sales_orders WHERE id = ?");
        $stmt->execute([$orderId]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateOrderStatus(int $id): void {
        $user = Middleware::authorize('sales_orders', 'update');
        $this->guard($user, 'order', $id);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['status']);

        $status = in_array($body['status'], ['pending', 'paid', 'delivered']) ? $body['status'] : 'pending';

        $stmt = $this->db->prepare("SELECT * FROM sales_orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            $this->sendError('NOT_FOUND', 'Sales order not found.', 404);
        }

        $stmt = $this->db->prepare("UPDATE sales_orders SET status = ? WHERE id = ?");
        $stmt->execute([$status, $id]);

        $total = (float)$order['quantity_kg'] * (float)$order['unit_price'];
        $this->syncFinanceIncomeIfPaid($id, $status, $total, $order['order_date'], $order['harvest_id'], $user['id']);

        $stmt = $this->db->prepare("SELECT * FROM sales_orders WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    private function syncFinanceIncomeIfPaid(int $orderId, string $status, float $amount, string $date, ?int $harvestId, int $userId): void {
        if ($status !== 'paid' && $status !== 'delivered') return;

        // Check if already created in finance_transactions
        $check = $this->db->prepare("SELECT id FROM finance_transactions WHERE description LIKE ?");
        $check->execute(["%Sales Order #{$orderId}%"]);
        if (!$check->fetch()) {
            // Find crop_id and farm_id from harvest
            $cropId = null;
            $farmId = null;
            if ($harvestId) {
                $hStmt = $this->db->prepare("SELECT c.id as crop_id, f.farm_id FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id WHERE h.id = ?");
                $hStmt->execute([$harvestId]);
                $hRow = $hStmt->fetch();
                if ($hRow) {
                    $cropId = (int)$hRow['crop_id'];
                    $farmId = (int)$hRow['farm_id'];
                }
            }

            // No harvest linked: book the income to the order's own farm (never to "any" farm)
            if (!$farmId) {
                $fStmt = $this->db->prepare("SELECT farm_id FROM sales_orders WHERE id = ?");
                $fStmt->execute([$orderId]);
                $v = $fStmt->fetchColumn();
                $farmId = $v ? (int)$v : null;
            }

            if (!$farmId) return; // No farm found — skip auto-sync

            $stmt = $this->db->prepare("
                INSERT INTO finance_transactions (farm_id, type, category, amount, currency, description, crop_id, date, created_by)
                VALUES (?, 'income', 'crop_sales', ?, 'ZMW', ?, ?, ?, ?)
            ");
            $stmt->execute([$farmId, $amount, "Payment for Sales Order #{$orderId}", $cropId, $date, $userId]);
        }
    }

    public function updateOrder(int $id): void {
        $this->updateOrderStatus($id);
    }

    public function getOrder(int $id): void {
        $user = Middleware::authorize('sales_orders', 'get');
        $this->guard($user, 'order', $id);
        $stmt = $this->db->prepare("
            SELECT so.*, c.name as customer_name, c.phone as customer_phone, cr.crop_name
            FROM sales_orders so
            JOIN customers c ON so.customer_id = c.id
            LEFT JOIN harvests h ON so.harvest_id = h.id
            LEFT JOIN crops cr ON h.crop_id = cr.id
            WHERE so.id = ?
        ");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            $this->sendError('NOT_FOUND', 'Sales order not found.', 404);
        }
        $this->sendSuccess($order);
    }

    public function deleteOrder(int $id): void {
        $user = Middleware::authorize('sales_orders', 'delete');
        $this->guard($user, 'order', $id);
        $stmt = $this->db->prepare("SELECT id FROM sales_orders WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            $this->sendError('NOT_FOUND', 'Sales order not found.', 404);
        }
        $stmt = $this->db->prepare("DELETE FROM sales_orders WHERE id = ?");
        $stmt->execute([$id]);
        Middleware::logAudit($user['id'], 'SALES_ORDER_DELETE', $id, "Deleted sales order ID {$id}");
        $this->sendSuccess(['message' => "Sales order {$id} deleted successfully."]);
    }
}
?>