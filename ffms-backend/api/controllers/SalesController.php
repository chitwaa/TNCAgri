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
        if ($qty <= 0) $this->sendError('VALIDATION_ERROR', 'The quantity must be more than zero.', 400);
        // You can only sell what came off the field: the net harvest minus what earlier orders already took
        if ($harvestId) {
            $left = $this->harvestLeft($harvestId);
            if ($left !== null && $qty > $left['available'] + 0.001) {
                $this->sendError('NOT_ENOUGH_PRODUCE', 'Only ' . number_format($left['available'], 0) . ' kg of ' . $left['crop_name'] . ' from this harvest is left to sell (harvested ' . number_format($left['harvested'], 0)
                    . ' kg, losses ' . number_format($left['losses'], 0) . ' kg, already sold ' . number_format($left['sold'], 0) . ' kg).', 400);
            }
        }

        $stmt = $this->db->prepare("
            INSERT INTO sales_orders (customer_id, farm_id, harvest_id, quantity_kg, unit_price, status, order_date)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$custId, $farmId, $harvestId, $qty, $unitPrice, $status, $orderDate]);
        $orderId = (int)$this->db->lastInsertId();
        if ($status === 'delivered' && $harvestId) $this->releaseFromStore($harvestId, $qty, $orderDate);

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
        $released = null;
        // Delivered produce has left the farm: take it out of the store it was kept in
        if ($status === 'delivered' && $order['status'] !== 'delivered' && !empty($order['harvest_id'])) {
            $released = $this->releaseFromStore((int)$order['harvest_id'], (float)$order['quantity_kg'], date('Y-m-d'));
        }

        $total = (float)$order['quantity_kg'] * (float)$order['unit_price'];
        $this->syncFinanceIncomeIfPaid($id, $status, $total, $order['order_date'], $order['harvest_id'], $user['id']);

        $stmt = $this->db->prepare("SELECT * FROM sales_orders WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    /** What is left of one harvest to sell: harvested minus losses minus every order already placed against it. */
    private function harvestLeft(int $harvestId): ?array {
        $st = $this->db->prepare("SELECT h.quantity_kg, COALESCE(h.losses_kg, 0) AS losses, c.crop_name,
                COALESCE((SELECT SUM(so.quantity_kg) FROM sales_orders so WHERE so.harvest_id = h.id), 0) AS sold
            FROM harvests h JOIN crops c ON c.id = h.crop_id WHERE h.id = ?");
        $st->execute([$harvestId]);
        $r = $st->fetch();
        if (!$r) return null;
        return ['harvested' => (float)$r['quantity_kg'], 'losses' => (float)$r['losses'], 'sold' => (float)$r['sold'], 'crop_name' => $r['crop_name'],
                'available' => max(0, (float)$r['quantity_kg'] - (float)$r['losses'] - (float)$r['sold'])];
    }

    /**
     * Take delivered produce out of storage, oldest stock first. A store row that is only partly used is split, so the
     * part that left keeps its own dated record (storage duration stays honest) and the rest stays in store.
     * Returns the kilograms released (0 when the harvest was never put in a store).
     */
    private function releaseFromStore(int $harvestId, float $kg, string $date): float {
        $st = $this->db->prepare('SELECT id, warehouse_id, quantity_kg, date_in, spoilage_kg FROM warehouse_stock WHERE harvest_id = ? AND date_out IS NULL ORDER BY date_in ASC, id ASC');
        $st->execute([$harvestId]);
        $left = $kg; $done = 0.0;
        foreach ($st->fetchAll() as $r) {
            if ($left <= 0.0001) break;
            $have = (float)$r['quantity_kg'];
            if ($have <= $left + 0.0001) {
                $this->db->prepare('UPDATE warehouse_stock SET date_out = ? WHERE id = ?')->execute([$date, $r['id']]);
                $left -= $have; $done += $have;
            } else {
                $this->db->prepare('UPDATE warehouse_stock SET quantity_kg = ? WHERE id = ?')->execute([round($have - $left, 2), $r['id']]);
                $this->db->prepare('INSERT INTO warehouse_stock (warehouse_id, harvest_id, quantity_kg, date_in, date_out, spoilage_kg) VALUES (?, ?, ?, ?, ?, 0)')
                    ->execute([$r['warehouse_id'], $harvestId, round($left, 2), $r['date_in'], $date]);
                $done += $left; $left = 0;
            }
        }
        return round($done, 2);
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