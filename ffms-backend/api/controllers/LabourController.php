<?php
/**
 * FFMS Labour & Workforce Management Controller
 * Database: MySQL 'ffms' (tables: employees, employee_attendance, employee_tasks)
 */

require_once __DIR__ . '/BaseController.php';

class LabourController extends BaseController {

    /** Workers may only act on their OWN employee record; managers/owners/admins on any in scope. */
    private function assertOwnEmployee(array $user, int $employeeId): void {
        if ($user['role'] === 'worker' && !in_array($employeeId, Scope::employeeIds($user), true)) {
            $this->sendError('FORBIDDEN', 'You can only update your own attendance and tasks.', 403);
        }
    }

    /** Validate a login account being linked to an employee record (must be staff on the same farm). */
    private function resolveLinkedUser(int $farmId, $userId): ?int {
        if ($userId === null || $userId === '' || (int)$userId === 0) return null;
        $stmt = $this->db->prepare("
            SELECT u.id FROM users u
            WHERE u.id = ? AND u.active = 1 AND u.role IN ('worker','manager','agronomist','accountant')
              AND u.id IN (SELECT user_id FROM farm_members WHERE farm_id = ?)
        ");
        $stmt->execute([(int)$userId, $farmId]);
        if (!$stmt->fetch()) {
            $this->sendError('VALIDATION_ERROR', 'That login account is not an active staff member of this farm. Add them to the farm team first.', 400);
        }
        return (int)$userId;
    }

    /** GET /my/work — a worker's own tasks and attendance, without exposing anyone else's records. */
    public function myWork(): void {
        $user = Middleware::authorize('my_work', 'list');
        $ids = Scope::employeeIds($user);
        if (!$ids) {
            $this->sendSuccess(['linked' => false, 'employees' => [], 'tasks' => [], 'attendance' => []]);
        }
        $in = implode(',', $ids);
        $emps = $this->db->query("SELECT e.id, e.name, e.role, e.farm_id, fm.name AS farm_name FROM employees e JOIN farms fm ON e.farm_id = fm.id WHERE e.id IN ({$in})")->fetchAll();
        $tasks = $this->db->query("SELECT * FROM employee_tasks WHERE employee_id IN ({$in}) ORDER BY status ASC, date DESC, id DESC LIMIT 60")->fetchAll();
        $att = $this->db->query("SELECT * FROM employee_attendance WHERE employee_id IN ({$in}) ORDER BY date DESC LIMIT 30")->fetchAll();
        $this->sendSuccess(['linked' => true, 'employees' => $emps, 'tasks' => $tasks, 'attendance' => $att]);
    }

    public function listEmployees(): void {
        $user = Middleware::authorize('employees', 'list');

        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($user, 'e.farm_id');

        if (!empty($_GET['farm_id'])) {
            $where[] = "e.farm_id = ?";
            $params[] = $_GET['farm_id'];
        }
        if (!empty($_GET['search'])) {
            $where[] = "(e.name LIKE ? OR e.role LIKE ?)";
            $search = '%' . trim($_GET['search']) . '%';
            $params[] = $search;
            $params[] = $search;
        }

        $sql = "
            SELECT e.*, fm.name as farm_name,
            (SELECT status FROM employee_attendance WHERE employee_id = e.id AND date = CURDATE() LIMIT 1) as today_attendance,
            (SELECT COUNT(*) FROM employee_tasks WHERE employee_id = e.id AND status = 'pending') as pending_tasks_count
            FROM employees e
            JOIN farms fm ON e.farm_id = fm.id
        ";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY e.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function getEmployee(int $id): void {
        $user = Middleware::authorize('employees', 'get');
        $this->guard($user, 'employee', $id);
        $stmt = $this->db->prepare("
            SELECT e.*, fm.name as farm_name
            FROM employees e
            JOIN farms fm ON e.farm_id = fm.id
            WHERE e.id = ?
        ");
        $stmt->execute([$id]);
        $emp = $stmt->fetch();
        if (!$emp) {
            $this->sendError('NOT_FOUND', 'Employee record not found in database.', 404);
        }

        $attStmt = $this->db->prepare("SELECT * FROM employee_attendance WHERE employee_id = ? ORDER BY date DESC LIMIT 30");
        $attStmt->execute([$id]);
        $emp['attendance_history'] = $attStmt->fetchAll();

        $tStmt = $this->db->prepare("SELECT * FROM employee_tasks WHERE employee_id = ? ORDER BY date DESC LIMIT 30");
        $tStmt->execute([$id]);
        $emp['tasks'] = $tStmt->fetchAll();

        $this->sendSuccess($emp);
    }

    public function createEmployee(): void {
        $user = Middleware::authorize('employees', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'name']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $linkedUser = $this->resolveLinkedUser($farmId, $body['user_id'] ?? null);
        $name = trim($body['name']);
        $role = !empty($body['role']) ? trim($body['role']) : 'Field Assistant';
        $phone = !empty($body['phone']) ? trim($body['phone']) : null;
        $wageRate = isset($body['wage_rate']) ? (float)$body['wage_rate'] : null;
        $wageType = in_array(strtolower($body['wage_type'] ?? ''), ['daily', 'monthly']) ? strtolower($body['wage_type']) : 'monthly';

        $stmt = $this->db->prepare("
            INSERT INTO employees (farm_id, user_id, name, role, phone, wage_rate, wage_type, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$farmId, $linkedUser, $name, $role, $phone, $wageRate, $wageType]);
        $id = (int)$this->db->lastInsertId();

        Middleware::logAudit($user['id'], 'EMPLOYEE_CREATE', $id, "Added employee: {$name} ({$role})");

        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateEmployee(int $id): void {
        $user = Middleware::authorize('employees', 'update');
        $this->guard($user, 'employee', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$id]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $this->sendError('NOT_FOUND', 'Employee not found.', 404);
        }

        $farmId = $body['farm_id'] ?? $existing['farm_id'];
        if ((int)$farmId !== (int)$existing['farm_id']) { $this->guardFarm($user, (int)$farmId); }
        $linkedUser = array_key_exists('user_id', $body) ? $this->resolveLinkedUser((int)$farmId, $body['user_id']) : $existing['user_id'];
        $name = $body['name'] ?? $existing['name'];
        $role = $body['role'] ?? $existing['role'];
        $phone = array_key_exists('phone', $body) ? $body['phone'] : $existing['phone'];
        $wageRate = isset($body['wage_rate']) ? (float)$body['wage_rate'] : $existing['wage_rate'];
        $wageType = isset($body['wage_type']) && in_array(strtolower($body['wage_type']), ['daily', 'monthly']) ? strtolower($body['wage_type']) : $existing['wage_type'];

        $stmt = $this->db->prepare("
            UPDATE employees SET farm_id = ?, user_id = ?, name = ?, role = ?, phone = ?, wage_rate = ?, wage_type = ?
            WHERE id = ?
        ");
        $stmt->execute([$farmId, $linkedUser, $name, $role, $phone, $wageRate, $wageType, $id]);

        $stmt = $this->db->prepare("SELECT * FROM employees WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteEmployee(int $id): void {
        $user = Middleware::authorize('employees', 'delete');
        $this->guard($user, 'employee', $id);
        $stmt = $this->db->prepare("DELETE FROM employees WHERE id = ?");
        $stmt->execute([$id]);

        Middleware::logAudit($user['id'], 'EMPLOYEE_DELETE', $id, "Deleted employee record ID {$id}");
        $this->sendSuccess(['message' => "Employee {$id} deleted successfully."]);
    }

    // --- Task list (work allocation) ---

    /** GET /employee-tasks — all tasks on the user's farms, optionally by status / employee / date. */
    public function listTasks(): void {
        $user = Middleware::authorize('employee_tasks', 'list');
        $where = [$this->scopeWhere($user, 'e.farm_id')];
        $params = [];
        if (!empty($_GET['farm_id'])) { $where[] = 'e.farm_id = ' . (int)$_GET['farm_id']; }
        if (!empty($_GET['status']) && in_array($_GET['status'], ['pending', 'done'], true)) {
            $where[] = 't.status = ?';
            $params[] = $_GET['status'];
        }
        if (!empty($_GET['employee_id'])) {
            $where[] = 't.employee_id = ?';
            $params[] = (int)$_GET['employee_id'];
        }
        $stmt = $this->db->prepare("
            SELECT t.*, e.name AS employee_name, e.farm_id, fm.name AS farm_name
            FROM employee_tasks t
            JOIN employees e ON t.employee_id = e.id
            JOIN farms fm ON e.farm_id = fm.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY t.status ASC, t.date DESC, t.id DESC LIMIT 200
        ");
        $stmt->execute($params);
        $this->sendSuccess($stmt->fetchAll());
    }

    // --- Payroll & labour cost ---

    private function payrollRows(array $user, string $month, ?int $farmId): array {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->sendError('VALIDATION_ERROR', 'Month must look like 2026-09.', 400);
        }
        $from = $month . '-01';
        $to = date('Y-m-t', strtotime($from));
        $where = [$this->scopeWhere($user, 'e.farm_id')];
        if ($farmId) { $where[] = 'e.farm_id = ' . $farmId; }

        $stmt = $this->db->prepare("
            SELECT e.id, e.name, e.role, e.wage_rate, e.wage_type, e.farm_id, fm.name AS farm_name,
                   COALESCE(SUM(att.status = 'present'), 0) AS present_days,
                   COALESCE(SUM(att.status = 'half_day'), 0) AS half_days,
                   COALESCE(SUM(att.status = 'absent'), 0) AS absent_days
            FROM employees e
            JOIN farms fm ON e.farm_id = fm.id
            LEFT JOIN employee_attendance att ON att.employee_id = e.id AND att.date BETWEEN ? AND ?
            WHERE " . implode(' AND ', $where) . "
            GROUP BY e.id, e.name, e.role, e.wage_rate, e.wage_type, e.farm_id, fm.name
            ORDER BY fm.name, e.name
        ");
        $stmt->execute([$from, $to]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $rate = (float)$r['wage_rate'];
            $worked = (float)$r['present_days'] + 0.5 * (float)$r['half_days'];
            // Daily-rated staff are paid for days worked; monthly-rated staff for the month
            $r['days_worked'] = $worked;
            $r['gross_pay'] = round($r['wage_type'] === 'daily' ? $rate * $worked : $rate, 2);
        }
        return $rows;
    }

    /** GET /labour/payroll?month=YYYY-MM[&farm_id=] */
    public function payroll(): void {
        $user = Middleware::authorize('payroll', 'view');
        $month = $_GET['month'] ?? date('Y-m');
        $farmId = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        if ($farmId) { $this->guardFarm($user, $farmId); }
        $rows = $this->payrollRows($user, $month, $farmId);
        $byFarm = [];
        foreach ($rows as $r) {
            $byFarm[$r['farm_name']] = ($byFarm[$r['farm_name']] ?? 0) + $r['gross_pay'];
        }
        $this->sendSuccess([
            'month' => $month,
            'rows' => $rows,
            'total' => round(array_sum(array_column($rows, 'gross_pay')), 2),
            'by_farm' => $byFarm,
            'note' => 'Daily-rated staff are paid for days present (half days count 0.5). Monthly-rated staff are shown at their full monthly wage.',
        ]);
    }

    /** POST /labour/payroll/post {month, farm_id} — books the month's payroll as ONE expense in Finance. */
    public function postPayroll(): void {
        $user = Middleware::authorize('payroll', 'post');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['month', 'farm_id']);
        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $month = (string)$body['month'];
        $rows = $this->payrollRows($user, $month, $farmId);
        $total = round(array_sum(array_column($rows, 'gross_pay')), 2);
        if ($total <= 0) {
            $this->sendError('NOTHING_TO_POST', 'There is no payroll to record for that month.', 400);
        }
        $desc = "Payroll {$month}";
        $dup = $this->db->prepare("SELECT id FROM finance_transactions WHERE farm_id = ? AND category = 'labour' AND description = ?");
        $dup->execute([$farmId, $desc]);
        if ($dup->fetch()) {
            $this->sendError('ALREADY_POSTED', "Payroll for {$month} was already recorded in Finance for this farm.", 409);
        }
        $ins = $this->db->prepare("
            INSERT INTO finance_transactions (farm_id, type, category, amount, currency, description, date, created_by)
            VALUES (?, 'expense', 'labour', ?, 'ZMW', ?, ?, ?)
        ");
        $ins->execute([$farmId, $total, $desc, date('Y-m-t', strtotime($month . '-01')), $user['id']]);
        Middleware::logAudit($user['id'], 'PAYROLL_POSTED', (int)$this->db->lastInsertId(), "Recorded {$desc}: ZMW {$total} for farm {$farmId}");
        $this->sendSuccess(['message' => "Payroll for {$month} recorded as an expense.", 'amount' => $total], 201);
    }

    // --- Attendance & Tasks ---

    public function logAttendance(): void {
        $user = Middleware::authorize('employee_attendance', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['employee_id', 'date', 'status']);

        $empId = (int)$body['employee_id'];
        $this->guard($user, 'employee', $empId);
        $this->assertOwnEmployee($user, $empId);
        $date = $body['date'];
        $status = in_array($body['status'], ['present', 'absent', 'half_day']) ? $body['status'] : 'present';

        $stmt = $this->db->prepare("
            INSERT INTO employee_attendance (employee_id, date, status)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status)
        ");
        $stmt->execute([$empId, $date, $status]);

        $stmt = $this->db->prepare("SELECT * FROM employee_attendance WHERE employee_id = ? AND date = ?");
        $stmt->execute([$empId, $date]);
        $this->sendSuccess($stmt->fetch());
    }

    public function createTask(): void {
        $user = Middleware::authorize('employee_tasks', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['employee_id', 'date', 'description']);

        $empId = (int)$body['employee_id'];
        $this->guard($user, 'employee', $empId);
        $date = $body['date'];
        $desc = trim($body['description']);
        $status = in_array($body['status'] ?? '', ['pending', 'done']) ? $body['status'] : 'pending';

        $stmt = $this->db->prepare("
            INSERT INTO employee_tasks (employee_id, date, description, status)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$empId, $date, $desc, $status]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM employee_tasks WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    public function updateTaskStatus(int $taskId): void {
        $user = Middleware::authorize('employee_tasks', 'update');
        $this->guard($user, 'task', $taskId);
        if ($user['role'] === 'worker') {
            $own = $this->db->prepare("SELECT employee_id FROM employee_tasks WHERE id = ?");
            $own->execute([$taskId]);
            $this->assertOwnEmployee($user, (int)$own->fetchColumn());
        }
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['status']);

        $status = in_array($body['status'], ['pending', 'done']) ? $body['status'] : 'done';

        $stmt = $this->db->prepare("UPDATE employee_tasks SET status = ? WHERE id = ?");
        $stmt->execute([$status, $taskId]);

        $stmt = $this->db->prepare("SELECT * FROM employee_tasks WHERE id = ?");
        $stmt->execute([$taskId]);
        $this->sendSuccess($stmt->fetch());
    }

    /** Router alias: POST /employees/{id}/attendance */
    public function addAttendance(int $employeeId): void {
        $body = array_merge($this->getJsonBody(), ['employee_id' => $employeeId]);
        $_POST = [];
        // Re-use logAttendance logic inline
        $user = Middleware::authorize('employee_attendance', 'create');
        $this->guard($user, 'employee', $employeeId);
        $this->assertOwnEmployee($user, $employeeId);
        $this->validateRequired($body, ['date', 'status']);
        $date = $body['date'];
        $status = in_array($body['status'], ['present', 'absent', 'half_day']) ? $body['status'] : 'present';
        $stmt = $this->db->prepare("
            INSERT INTO employee_attendance (employee_id, date, status)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status)
        ");
        $stmt->execute([$employeeId, $date, $status]);
        $stmt = $this->db->prepare("SELECT * FROM employee_attendance WHERE employee_id = ? AND date = ?");
        $stmt->execute([$employeeId, $date]);
        $this->sendSuccess($stmt->fetch());
    }

    /** Router alias: POST /employees/{id}/tasks */
    public function addTask(int $employeeId): void {
        $body = array_merge($this->getJsonBody(), ['employee_id' => $employeeId]);
        $user = Middleware::authorize('employee_tasks', 'create');
        $this->guard($user, 'employee', $employeeId);
        $this->validateRequired($body, ['date', 'description']);
        $date = $body['date'];
        $desc = trim($body['description']);
        $status = in_array($body['status'] ?? '', ['pending', 'done']) ? $body['status'] : 'pending';
        $stmt = $this->db->prepare("
            INSERT INTO employee_tasks (employee_id, date, description, status)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$employeeId, $date, $desc, $status]);
        $id = (int)$this->db->lastInsertId();
        $stmt = $this->db->prepare("SELECT * FROM employee_tasks WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }

    /** Router alias: PUT /employee-tasks/{id} */
    public function updateTask(int $taskId): void {
        $this->updateTaskStatus($taskId);
    }
}
?>