<?php
/**
 * FFMS Inventory Management Controller
 * Database: MySQL 'ffms' (tables: inventory_items, stock_movements)
 */

require_once __DIR__ . '/BaseController.php';

class InventoryController extends BaseController {

    public function listInventory(): void {
        $user = Middleware::authorize('inventory', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'i.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "i.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['category'])) {
            $where[] = "i.category = ?";
            $params[] = $_GET['category'];
        }
        if (!empty($_GET['search'])) {
            $where[] = "i.item_name LIKE ?";
            $params[] = '%' . trim($_GET['search']) . '%';
        }

        $sql = "
            SELECT i.*, fm.name as farm_name,
            (CASE WHEN i.quantity <= i.reorder_level THEN 1 ELSE 0 END) as is_low_stock
            FROM inventory_items i
            JOIN farms fm ON i.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY is_low_stock DESC, i.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getLowStock(): void {
        $user = Middleware::authorize('inventory', 'low_stock');

        $where = ["i.quantity <= i.reorder_level"];
        $params = [];
        $where[] = $this->scopeWhere($user, 'i.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "i.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }

        $sql = "
            SELECT i.*, fm.name as farm_name
            FROM inventory_items i
            JOIN farms fm ON i.farm_id = fm.id
            WHERE " . implode(" AND ", $where) . "
            ORDER BY i.quantity ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getItem(int $id): void {
        $user = Middleware::authorize('inventory', 'get');
        $this->guard($user, 'item', $id);
        $stmt = $this->db->prepare("
            SELECT i.*, fm.name as farm_name
            FROM inventory_items i
            JOIN farms fm ON i.farm_id = fm.id
            WHERE i.id = ?
        ");
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        if (!$item) {
            $this->sendError('NOT_FOUND', 'Inventory item not found in database.', 404);
        }

        // Get movement history with creator name
        $mStmt = $this->db->prepare("
            SELECT sm.*, u.name as created_by_name
            FROM stock_movements sm
            LEFT JOIN users u ON sm.created_by = u.id
            WHERE sm.item_id = ?
            ORDER BY sm.date DESC, sm.id DESC
        ");
        $mStmt->execute([$id]);
        $item['movements'] = $mStmt->fetchAll();

        $this->sendSuccess($item);
    }

    public function createItem(): void {
        $user = Middleware::authorize('inventory', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'item_name', 'category', 'unit']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $name = trim($body['item_name']);
        $category = $this->listValue($user, 'inventory_category', $body, 'category', 'other');
        $qty = isset($body['quantity']) ? (float)$body['quantity'] : 0.0;
        $unit = trim($body['unit']);
        $reorder = isset($body['reorder_level']) ? (float)$body['reorder_level'] : 0.0;
        $expiry = !empty($body['expiry_date']) ? $body['expiry_date'] : null;

        $stmt = $this->db->prepare("
            INSERT INTO inventory_items (farm_id, item_name, category, quantity, unit, reorder_level, expiry_date)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$farmId, $name, $category, $qty, $unit, $reorder, $expiry]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'INVENTORY_CREATE', $id, "Added item {$name} ({$qty} {$unit})");

        $stmt = $this->db->prepare("SELECT * FROM inventory_items WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateItem(int $id): void {
        $user = Middleware::authorize('inventory', 'update');
        $this->guard($user, 'item', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM inventory_items WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Inventory item not found in database.', 404);
        }

        $farmId = $body['farm_id'] ?? $existing['farm_id'];
        if ((int)$farmId !== (int)$existing['farm_id']) { $this->guardFarm($user, (int)$farmId); }
        $name = $body['item_name'] ?? $existing['item_name'];
        $category = array_key_exists('category', $body) || array_key_exists('category_other', $body)
            ? $this->listValue($user, 'inventory_category', $body, 'category', $existing['category']) : $existing['category'];
        $qty = isset($body['quantity']) ? (float)$body['quantity'] : $existing['quantity'];
        $unit = $body['unit'] ?? $existing['unit'];
        $reorder = isset($body['reorder_level']) ? (float)$body['reorder_level'] : $existing['reorder_level'];
        $expiry = array_key_exists('expiry_date', $body) ? (!empty($body['expiry_date']) ? $body['expiry_date'] : null) : $existing['expiry_date'];

        $stmt = $this->db->prepare("
            UPDATE inventory_items SET 
                farm_id = ?, item_name = ?, category = ?, quantity = ?, 
                unit = ?, reorder_level = ?, expiry_date = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $name, $category, $qty, $unit, $reorder, $expiry, $id]);

        $stmt = $this->db->prepare("SELECT * FROM inventory_items WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteItem(int $id): void {
        $user = Middleware::authorize('inventory', 'delete');
        $this->guard($user, 'item', $id);
        $stmt = $this->db->prepare("DELETE FROM inventory_items WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'INVENTORY_DELETE', $id, "Deleted inventory item ID {$id}");
        $this->sendSuccess(['message' => "Inventory item {$id} deleted successfully."]);
    }

    public function stockMovement(int $id): void {
        $user = Middleware::authorize('inventory', 'stock_movement');
        $this->guard($user, 'item', $id);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['type', 'quantity', 'date']);

        $type = $body['type']; // 'stock_in' or 'stock_out'
        $qty = (float)$body['quantity'];
        $note = $body['note'] ?? null;
        $date = $body['date'];

        if ($qty <= 0) {
            $this->sendError('VALIDATION_ERROR', 'Quantity must be greater than zero.', 400);
        }

        // Use Database Transaction for transactional consistency
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT * FROM inventory_items WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $item = $stmt->fetch();
            if (!$item) {
                $this->db->rollBack();
                $this->sendError('NOT_FOUND', 'Inventory item not found.', 404);
            }

            $currentQty = (float)$item['quantity'];
            if ($type === 'stock_out' && $currentQty < $qty) {
                $this->db->rollBack();
                $this->sendError('INSUFFICIENT_STOCK', "Cannot remove {$qty} {$item['unit']}. Current stock is only {$currentQty} {$item['unit']}.", 400);
            }

            $newQty = ($type === 'stock_in') ? ($currentQty + $qty) : ($currentQty - $qty);

            // Record movement
            $mStmt = $this->db->prepare("
                INSERT INTO stock_movements (item_id, type, quantity, note, date, created_by)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $mStmt->execute([$id, $type, $qty, $note, $date, $user['id']]);

            // Update balance
            $uStmt = $this->db->prepare("
                UPDATE inventory_items SET quantity = ? WHERE id = ?
            ");
            $uStmt->execute([$newQty, $id]);

            // If low stock reached, insert notification
            if ($newQty <= (float)$item['reorder_level']) {
                // Tell the people who reorder stock (owner + managers), not just whoever moved it
                $this->notifyFarm((int)$item['farm_id'], 'inventory',
                    "Low Stock Alert: {$item['item_name']} balance is at {$newQty} {$item['unit']} (reorder level: {$item['reorder_level']})",
                    ['farm_owner', 'manager']);
            }

            $this->db->commit();

            Middleware::logAudit($user['id'], 'STOCK_MOVEMENT', $id, "{$type} of {$qty} {$item['unit']} for {$item['item_name']}");

            $stmt = $this->db->prepare("SELECT * FROM inventory_items WHERE id = ?");
            $stmt->execute([$id]);
            $updated = $stmt->fetch();

            $this->sendSuccess([
                'movement' => ['item_id' => $id, 'type' => $type, 'quantity' => $qty, 'date' => $date, 'note' => $note],
                'inventory' => $updated
            ], 201);

        } catch (Exception $e) {
            $this->db->rollBack();
            $this->sendError('TRANSACTION_FAILED', "Stock movement failed: " . $e->getMessage(), 500);
        }
    }
}
?>