<?php
/**
 * FFMS Notifications & System Alerts Controller
 * Database: MySQL 'ffms' (table: notifications)
 */

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../advisor_core/Advisor.php';
require_once __DIR__ . '/../services/MessageService.php';

class NotificationController extends BaseController {

    public function listNotifications(): void {
        $user = Middleware::authorize('notifications', 'list');

        $where = [];
        $params = [];

        // Auto-refresh smart system alerts before listing
        $this->generateSystemAlerts($user);

        // Scope notifications to the authenticated user
        $where[] = "user_id = ?";
        $params[] = $user['id'];

        if (isset($_GET['read'])) {
            $where[] = "read_flag = ?";
            $params[] = (int)$_GET['read'];
        }

        $sql = "SELECT * FROM notifications WHERE " . implode(" AND ", $where);
        $sql .= " ORDER BY id DESC LIMIT 50";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $notifications = $stmt->fetchAll();

        // Count unread for this user
        $cStmt = $this->db->prepare("SELECT COUNT(*) as unread FROM notifications WHERE read_flag = 0 AND user_id = ?");
        $cStmt->execute([$user['id']]);
        $unreadCount = (int)$cStmt->fetch()['unread'];

        // The Autopilot normally runs from the scheduler; when it has not run for a while, the page asks it to catch up
        // in a separate request (POST /autopilot/tick), so nobody waits for it here
        require_once __DIR__ . '/../services/Autopilot.php';
        $this->sendSuccess([
            'unread_count' => $unreadCount,
            'notifications' => $notifications,
            'autopilot_due' => Autopilot::isDue(),
        ]);
    }

    public function markAsRead(int $id): void {
        $user = Middleware::authorize('notifications', 'mark_read');

        $stmt = $this->db->prepare("UPDATE notifications SET read_flag = 1 WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $user['id']]);

        $stmt = $this->db->prepare("SELECT * FROM notifications WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function markAllAsRead(): void {
        $user = Middleware::authorize('notifications', 'mark_all_read');
        $stmt = $this->db->prepare("UPDATE notifications SET read_flag = 1 WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $this->sendSuccess(['message' => 'All notifications marked as read.']);
    }

    /**
     * Auto-generates alerts from the user's OWN farms only, and only the kinds their role acts on
     * (a worker doesn't need reorder alerts, an accountant doesn't need vaccination reminders).
     */
    public function generateSystemAlerts(array $user): void {
        $uid = (int)$user['id'];
        $role = $user['role'];

        // This runs on every page load (the bell), so it must cost a handful of database round trips, not hundreds: with a
        // database on another machine every round trip is time. Today's existing alerts are read once, new ones are queued
        // and written in ONE transaction, and a named lock keeps two simultaneous page loads from both writing the same
        // alerts (the second simply lists what the first produces).
        $lock = 'ffms_alerts_' . $uid;
        try {
            if ((int)$this->db->query('SELECT GET_LOCK(' . $this->db->quote($lock) . ', 0)')->fetchColumn() !== 1) return;
        } catch (Throwable $e) {
            $lock = null;                                   // a database without named locks: carry on unguarded
        }
        $this->alertSeen = [];
        $this->alertQueue = [];
        try {
            $st = $this->db->prepare('SELECT type, message FROM notifications WHERE user_id = ? AND created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY');
            $st->execute([$uid]);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $m]) $this->alertSeen[$t . "\0" . $m] = true;
        } catch (Throwable $e) {
            error_log('Alert generation error: ' . $e->getMessage());
        }
        $wants = [
            'inventory'   => ['admin', 'farm_owner', 'manager'],
            'expiry'      => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'vaccination' => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'maintenance' => ['admin', 'farm_owner', 'manager'],
            'harvest'     => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'pest'        => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'tasks'       => ['worker'],
            'money'       => ['admin', 'farm_owner', 'accountant'],
            'faults'      => ['admin', 'farm_owner', 'manager'],
            'reminders'   => ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
            'contracts'   => ['admin', 'farm_owner', 'manager', 'accountant'],
        ];
        $on = function (string $kind) use ($wants, $role): bool { return in_array($role, $wants[$kind], true); };

        try {
            if ($on('inventory')) {
                $rows = $this->db->query("
                    SELECT i.item_name, i.quantity, i.unit, i.reorder_level
                    FROM inventory_items i
                    WHERE i.quantity <= i.reorder_level AND " . $this->scopeWhere($user, 'i.farm_id'))->fetchAll();
                foreach ($rows as $item) {
                    $this->queueAlert($uid, 'inventory', "Low Stock Alert: '{$item['item_name']}' is at {$item['quantity']} {$item['unit']} (reorder level {$item['reorder_level']})");
                }
            }
            if ($on('expiry')) {
                $rows = $this->db->query("
                    SELECT i.item_name, i.expiry_date
                    FROM inventory_items i
                    WHERE i.expiry_date IS NOT NULL AND i.quantity > 0
                      AND i.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                      AND " . $this->scopeWhere($user, 'i.farm_id'))->fetchAll();
                foreach ($rows as $item) {
                    $state = strtotime($item['expiry_date']) < strtotime('today') ? 'has EXPIRED on' : 'expires on';
                    $this->queueAlert($uid, 'expiry', "Expiry Alert: '{$item['item_name']}' {$state} {$item['expiry_date']}");
                }
            }
            if ($on('vaccination')) {
                $rows = $this->db->query("
                    SELECT v.vaccine_name, v.next_due_date, a.tag_number
                    FROM animal_vaccinations v
                    JOIN animals a ON v.animal_id = a.id
                    WHERE v.next_due_date IS NOT NULL AND a.status = 'alive' AND " . Vaccinations::LATEST . "
                      AND v.next_due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                      AND v.next_due_date >= DATE_SUB(CURDATE(), INTERVAL 3 DAY)
                      AND " . $this->scopeWhere($user, 'a.farm_id'))->fetchAll();
                foreach ($rows as $vac) {
                    $this->queueAlert($uid, 'vaccination', "Vaccination Due: '{$vac['vaccine_name']}' for Animal [{$vac['tag_number']}] is due on {$vac['next_due_date']}");
                }
            }
            if ($on('maintenance')) {
                $rows = $this->db->query("
                    SELECT m.next_due_date, e.name AS equip_name
                    FROM equipment_maintenance m
                    JOIN equipment e ON m.equipment_id = e.id
                    WHERE m.next_due_date IS NOT NULL
                      AND m.next_due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                      AND m.next_due_date >= DATE_SUB(CURDATE(), INTERVAL 3 DAY)
                      AND " . $this->scopeWhere($user, 'e.farm_id'))->fetchAll();
                foreach ($rows as $m) {
                    $this->queueAlert($uid, 'maintenance', "Maintenance Due: '{$m['equip_name']}' scheduled servicing due on {$m['next_due_date']}");
                }
            }
            if ($on('harvest')) {
                $rows = $this->db->query("
                    SELECT c.crop_name, c.expected_harvest_date, f.name AS field_name
                    FROM crops c
                    JOIN fields f ON c.field_id = f.id
                    WHERE c.status = 'growing' AND c.expected_harvest_date IS NOT NULL
                      AND c.expected_harvest_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                      AND c.expected_harvest_date >= DATE_SUB(CURDATE(), INTERVAL 3 DAY)
                      AND " . $this->scopeWhere($user, 'f.farm_id'))->fetchAll();
                foreach ($rows as $cp) {
                    $this->queueAlert($uid, 'harvest', "Harvest Ready: Crop '{$cp['crop_name']}' ({$cp['field_name']}) expected harvest date is {$cp['expected_harvest_date']}");
                }
            }
            if ($on('pest')) {
                $ids = Scope::farmIds($user);
                $sc = $ids === null ? '1=1' : (!$ids ? '1=0' : '(p.field_id IN (SELECT id FROM fields WHERE farm_id IN (' . implode(',', $ids) . '))'
                        . ' OR p.animal_id IN (SELECT id FROM animals WHERE farm_id IN (' . implode(',', $ids) . ')))');
                $rows = $this->db->query("
                    SELECT p.name, p.followup_date FROM pest_disease_reports p
                    WHERE p.resolved = 0 AND p.followup_date IS NOT NULL AND p.followup_date <= CURDATE() AND {$sc}")->fetchAll();
                foreach ($rows as $r) {
                    $this->queueAlert($uid, 'pest', "Follow-up Due: inspection for '{$r['name']}' was due on {$r['followup_date']}");
                }
            }
            // Advisor: urgent advice, critical weather and "irrigate now" become alerts (deduplicated per day)
            $advice = Advisor::forUser($user, null, 'en', null, 60);
            foreach ($advice['recommendations'] as $r) {
                $critical = $r['priority'] === 'urgent' || $r['rule'] === 'irrigation.now' || ($r['category'] === 'weather' && $r['priority'] === 'high');
                if ($critical) {
                    $this->queueAlert($uid, 'advisor', mb_substr($r['title'] . ' — ' . $r['body'], 0, 250));
                }
            }
            if ($on('money')) {
                // Overdue invoices, loans about to end, budgets nearly used up: finance roles only
                $rows = $this->db->query("
                    SELECT i.invoice_number, i.due_date, DATEDIFF(CURDATE(), i.due_date) AS late,
                           i.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = i.id), 0) AS balance
                    FROM invoices i
                    WHERE i.status IN ('sent','partial') AND i.due_date IS NOT NULL AND i.due_date < CURDATE()
                      AND i.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = i.id), 0) > 0.005
                      AND " . $this->scopeWhere($user, 'i.farm_id'))->fetchAll();
                foreach ($rows as $r) {
                    $this->queueAlert($uid, 'invoice', "Overdue Invoice: {$r['invoice_number']} was due on {$r['due_date']} ({$r['late']} days ago), balance " . number_format((float)$r['balance'], 2));
                }
                $rows = $this->db->query("
                    SELECT l.lender, DATE_ADD(l.start_date, INTERVAL l.term_months MONTH) AS ends,
                           ROUND(l.principal + l.principal * l.interest_rate_pct / 100 * l.term_months / 12 - COALESCE((SELECT SUM(r.amount) FROM loan_repayments r WHERE r.loan_id = l.id), 0), 2) AS outstanding
                    FROM loans l
                    WHERE l.status = 'active' AND DATE_ADD(l.start_date, INTERVAL l.term_months MONTH) <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                      AND " . $this->scopeWhere($user, 'l.farm_id'))->fetchAll();
                foreach ($rows as $r) {
                    if ((float)$r['outstanding'] > 0) $this->queueAlert($uid, 'loan', "Loan Ending: '{$r['lender']}' ends on {$r['ends']} with " . number_format((float)$r['outstanding'], 2) . " still owed");
                }
                $rows = $this->db->query("
                    SELECT b.name, b.amount,
                      (SELECT COALESCE(SUM(f.amount), 0) FROM finance_transactions f WHERE f.farm_id = b.farm_id AND f.type = b.type AND f.date BETWEEN b.period_start AND b.period_end
                         AND (b.category IS NULL OR b.category = '' OR f.category = b.category OR f.cost_type = b.category)) AS actual
                    FROM budgets b
                    WHERE b.type = 'expense' AND CURDATE() BETWEEN b.period_start AND b.period_end AND b.amount > 0 AND " . $this->scopeWhere($user, 'b.farm_id'))->fetchAll();
                foreach ($rows as $r) {
                    $pct = round((float)$r['actual'] / (float)$r['amount'] * 100);
                    if ($pct >= 90) $this->queueAlert($uid, 'budget', "Budget " . ($pct > 100 ? 'Exceeded' : 'Nearly Used') . ": '{$r['name']}' is at {$pct}% of its limit");
                }
            }
            if ($on('faults')) {
                $rows = $this->db->query("
                    SELECT e.name, f.description FROM equipment_faults f JOIN equipment e ON e.id = f.equipment_id
                    WHERE f.status = 'open' AND f.severity = 'high' AND " . $this->scopeWhere($user, 'f.farm_id'))->fetchAll();
                foreach ($rows as $r) {
                    $this->queueAlert($uid, 'equipment', "Open High-Severity Fault: '{$r['name']}' - " . mb_substr($r['description'], 0, 100));
                }
            }
            if ($on('reminders')) {
                $rows = $this->db->query("
                    SELECT r.title, r.due_date FROM reminders r
                    WHERE r.status = 'open' AND r.due_date <= DATE_ADD(CURDATE(), INTERVAL 2 DAY) AND r.due_date >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
                      AND " . $this->scopeWhere($user, 'r.farm_id'))->fetchAll();
                foreach ($rows as $r) {
                    $late = strtotime($r['due_date']) < strtotime('today');
                    $this->queueAlert($uid, 'reminder', ($late ? 'Overdue Reminder: ' : 'Reminder: ') . "{$r['title']} (due {$r['due_date']})");
                }
            }
            if ($on('contracts')) {
                $rows = $this->db->query("
                    SELECT c.title, c.end_date FROM contracts c
                    WHERE c.status = 'active' AND c.end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY) AND " . $this->scopeWhere($user, 'c.farm_id'))->fetchAll();
                foreach ($rows as $r) {
                    $this->queueAlert($uid, 'contract', "Contract Ending: '{$r['title']}' ends on {$r['end_date']}");
                }
            }
            if ($on('tasks')) {
                $emp = Scope::employeeIds($user);
                if ($emp) {
                    $n = (int)$this->db->query("SELECT COUNT(*) FROM employee_tasks WHERE status = 'pending' AND date <= CURDATE() AND employee_id IN (" . implode(',', $emp) . ")")->fetchColumn();
                    if ($n > 0) {
                        $this->queueAlert($uid, 'tasks', "You have {$n} pending task" . ($n === 1 ? '' : 's') . " to complete");
                    }
                }
            }
            $this->flushAlerts($uid);
        } catch (Exception $e) {
            $this->alertQueue = [];
            error_log("Alert generation error: " . $e->getMessage());
        } finally {
            if ($lock !== null) {
                try { $this->db->query('SELECT RELEASE_LOCK(' . $this->db->quote($lock) . ')'); } catch (Throwable $e) { /* the lock goes with the connection anyway */ }
            }
        }
    }

    /** Alerts this user already has today, plus the ones queued by this run: "type\0message" => true. */
    private array $alertSeen = [];
    /** [type, message] pairs still to be written. */
    private array $alertQueue = [];

    /** Remember an alert for this user unless they already have it today. Nothing is written until flushAlerts(). */
    private function queueAlert(int $userId, string $type, string $message): void {
        $key = $type . "\0" . $message;
        if (isset($this->alertSeen[$key])) return;
        $this->alertSeen[$key] = true;
        $this->alertQueue[] = [$type, $message];
    }

    /** Write every queued alert in one transaction (one commit, not one per alert), then deliver them to people who opted in. */
    private function flushAlerts(int $userId): void {
        if (!$this->alertQueue) return;
        $queue = $this->alertQueue;
        $this->alertQueue = [];
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        try {
            $ins = $this->db->prepare("INSERT INTO notifications (user_id, type, message, read_flag, created_at) VALUES (?, ?, ?, 0, NOW())");
            foreach ($queue as [$type, $message]) $ins->execute([$userId, $type, $message]);
            if ($own) $this->db->commit();
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        // Email / SMS only for people who asked for it; their preference is looked up once, not once per alert.
        // Several new alerts at once go out as ONE message, not a flood.
        if (MessageService::optedIn($userId)) {
            if (count($queue) === 1) {
                MessageService::forUser($userId, 'TNC Agri alert', $queue[0][1]);
            } else {
                $body = count($queue) . " new alerts in TNC Agri:
" . implode("
", array_map(function ($q) { return '- ' . $q[1]; }, array_slice($queue, 0, 15)))
                      . (count($queue) > 15 ? "
... and " . (count($queue) - 15) . ' more in the app.' : '');
                MessageService::forUser($userId, 'TNC Agri: ' . count($queue) . ' new alerts', $body);
            }
        }
    }
}
?>