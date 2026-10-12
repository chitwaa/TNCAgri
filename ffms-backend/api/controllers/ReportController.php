<?php
/**
 * FFMS Reports & Analytics Controller
 * Database: MySQL 'ffms'
 * Queries real database tables dynamically. Returns genuine empty states if no data.
 */

require_once __DIR__ . '/BaseController.php';

class ReportController extends BaseController {

    public function generateReport(string $type): void {
        $user = Middleware::authorize('reports', 'generate');
        $this->user = $user;
        // Which report types a role may open is part of the central RBAC matrix
        if (!RBAC::canReport($user['role'], $type)) {
            if (!isset(RBAC::reportTypes()[$type])) {
                $this->sendError('INVALID_REPORT_TYPE', 'Supported report types: ' . implode(', ', array_keys(RBAC::reportTypes())), 400);
            }
            Middleware::logAudit($user['id'], 'RBAC_DENIED', null, "Role '{$user['role']}' denied report {$type}");
            $this->sendError('FORBIDDEN', 'Your role cannot view this report.', 403);
        }

        $farmId = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        if ($farmId) { $this->guardFarm($user, $farmId); }
        $from = $_GET['from'] ?? date('Y-01-01');
        $to = $_GET['to'] ?? date('Y-12-31');

        switch ($type) {
            case 'crop-production':
                $data = $this->getCropProductionReport($farmId, $from, $to);
                break;
            case 'livestock':
                $data = $this->getLivestockReport($farmId, $from, $to);
                break;
            case 'financial':
                $data = $this->getFinancialReport($farmId, $from, $to);
                break;
            case 'inventory':
                $data = $this->getInventoryReport($farmId);
                break;
            case 'labour':
                $data = $this->getLabourReport($farmId, $from, $to);
                break;
            case 'equipment':
                $data = $this->getEquipmentReport($farmId, $from, $to);
                break;
            case 'sales':
                $data = $this->getSalesReport($farmId, $from, $to);
                break;
            case 'irrigation':
                $data = $this->getIrrigationReport($farmId, $from, $to);
                break;
            case 'pest-disease':
                $data = $this->getPestReport($farmId, $from, $to);
                break;
            case 'profitability':
                $data = $this->getProfitabilityReport($farmId, $from, $to);
                break;
            case 'farm-performance':
                $data = $this->getFarmPerformanceReport($farmId, $from, $to);
                break;
            default:
                $this->sendError('INVALID_REPORT_TYPE', "Supported report types: " . implode(', ', array_keys(RBAC::reportTypes())), 400);
                return;
        }

        $this->sendSuccess([
            'report_type' => $type,
            'generated_at' => date('Y-m-d H:i:s'),
            'farm_id' => $farmId,
            'date_range' => ['from' => $from, 'to' => $to],
            'data' => $data
        ]);
    }

    private function getCropProductionReport(?int $farmId, string $from, string $to): array {
        $where = ["h.harvest_date BETWEEN ? AND ?"];
        $params = [$from, $to];
        $where[] = $this->scopeWhere($this->user, 'f.farm_id');
        if ($farmId) {
            $where[] = "f.farm_id = ?";
            $params[] = $farmId;
        }

        $sql = "
            SELECT 
                c.crop_name, c.variety, f.name as field_name, f.size_hectares,
                COUNT(h.id) as harvest_events,
                SUM(h.quantity_kg) as total_yield_kg,
                SUM(h.losses_kg) as total_losses_kg,
                AVG(h.quantity_kg / CASE WHEN f.size_hectares > 0 THEN f.size_hectares ELSE 1 END) as avg_yield_per_ha,
                h.grade
            FROM harvests h
            JOIN crops c ON h.crop_id = c.id
            JOIN fields f ON c.field_id = f.id
            WHERE " . implode(" AND ", $where) . "
            GROUP BY c.crop_name, c.variety, f.name, f.size_hectares, h.grade
            ORDER BY total_yield_kg DESC
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $totalYield = 0.0;
        $totalLosses = 0.0;
        foreach ($rows as $r) {
            $totalYield += (float)$r['total_yield_kg'];
            $totalLosses += (float)$r['total_losses_kg'];
        }

        return [
            'summary' => [
                'total_harvest_kg' => $totalYield,
                'total_losses_kg' => $totalLosses,
                'net_usable_kg' => $totalYield - $totalLosses,
                'loss_percentage' => $totalYield > 0 ? round(($totalLosses / $totalYield) * 100, 2) : 0
            ],
            'records' => $rows
        ];
    }

    private function getLivestockReport(?int $farmId, string $from, string $to): array {
        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($this->user, 'farm_id');
        if ($farmId) {
            $where[] = "farm_id = ?";
            $params[] = $farmId;
        }
        $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

        // Species Breakdown directly from database
        $stmt = $this->db->prepare("
            SELECT species, status, COUNT(*) as count
            FROM animals {$whereClause}
            GROUP BY species, status
            ORDER BY count DESC
        ");
        $stmt->execute($params);
        $species = $stmt->fetchAll();

        // Recent weight gain records
        $wStmt = $this->db->prepare("
            SELECT a.tag_number, a.species, a.breed, w.date, w.weight_kg
            FROM animal_weights w
            JOIN animals a ON w.animal_id = a.id
            WHERE " . $this->scopeWhere($this->user, 'a.farm_id') . ($farmId ? " AND a.farm_id = ?" : "") . " AND w.date BETWEEN ? AND ?
            
            ORDER BY w.date DESC LIMIT 20
        ");
        $farmId ? $wStmt->execute([$farmId, $from, $to]) : $wStmt->execute([$from, $to]);
        $weights = $wStmt->fetchAll();

        return [
            'species_breakdown' => $species,
            'recent_weight_records' => $weights
        ];
    }

    private function getFinancialReport(?int $farmId, string $from, string $to): array {
        $where = ["date BETWEEN ? AND ?"];
        $params = [$from, $to];
        $where[] = $this->scopeWhere($this->user, 'farm_id');
        if ($farmId) {
            $where[] = "farm_id = ?";
            $params[] = $farmId;
        }
        $whereClause = "WHERE " . implode(" AND ", $where);

        $stmt = $this->db->prepare("
            SELECT 
                type, category, 
                SUM(amount) as total_amount, 
                COUNT(*) as transaction_count
            FROM finance_transactions {$whereClause}
            GROUP BY type, category
            ORDER BY type ASC, total_amount DESC
        ");
        $stmt->execute($params);
        $breakdown = $stmt->fetchAll();

        $inc = 0.0;
        $exp = 0.0;
        foreach ($breakdown as $b) {
            if ($b['type'] === 'income') $inc += (float)$b['total_amount'];
            else $exp += (float)$b['total_amount'];
        }

        return [
            'income' => $inc,
            'expense' => $exp,
            'net_profit' => $inc - $exp,
            'profit_margin_pct' => $inc > 0 ? round((($inc - $exp) / $inc) * 100, 2) : 0,
            'breakdown' => $breakdown
        ];
    }

    private function getInventoryReport(?int $farmId): array {
        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($this->user, 'farm_id');
        if ($farmId) {
            $where[] = "farm_id = ?";
            $params[] = $farmId;
        }
        $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

        $stmt = $this->db->prepare("
            SELECT category, COUNT(*) as items_count, 
                   SUM(CASE WHEN quantity <= reorder_level THEN 1 ELSE 0 END) as low_stock_items,
                   SUM(quantity) as total_quantity
            FROM inventory_items {$whereClause}
            GROUP BY category
            ORDER BY items_count DESC
        ");
        $stmt->execute($params);
        $categories = $stmt->fetchAll();

        // Low stock items — add the condition to the existing WHERE clause
        $lowWhere = $where;
        $lowParams = $params;
        $lowWhere[] = "quantity <= reorder_level";
        $lowWhereClause = "WHERE " . implode(" AND ", $lowWhere);

        $lowStmt = $this->db->prepare("
            SELECT * FROM inventory_items {$lowWhereClause}
            ORDER BY quantity ASC
        ");
        $lowStmt->execute($lowParams);
        $lowStock = $lowStmt->fetchAll();

        return [
            'category_breakdown' => $categories,
            'critical_low_stock' => $lowStock
        ];
    }

    private function getLabourReport(?int $farmId, string $from, string $to): array {
        $where = ["att.date BETWEEN ? AND ?"];
        $params = [$from, $to];
        $where[] = $this->scopeWhere($this->user, 'e.farm_id');
        if ($farmId) {
            $where[] = "e.farm_id = ?";
            $params[] = $farmId;
        }
        $whereClause = "WHERE " . implode(" AND ", $where);

        $stmt = $this->db->prepare("
            SELECT 
                e.name as employee_name, e.role, e.wage_rate, e.wage_type,
                COUNT(att.id) as total_days_recorded,
                SUM(CASE WHEN att.status = 'present' THEN 1 ELSE 0 END) as present_days,
                SUM(CASE WHEN att.status = 'half_day' THEN 1 ELSE 0 END) as half_days,
                SUM(CASE WHEN att.status = 'absent' THEN 1 ELSE 0 END) as absent_days
            FROM employees e
            LEFT JOIN employee_attendance att ON e.id = att.employee_id
            {$whereClause}
            GROUP BY e.id, e.name, e.role, e.wage_rate, e.wage_type
            ORDER BY present_days DESC
        ");
        $stmt->execute($params);
        $employees = $stmt->fetchAll();

        return [
            'attendance_summary' => $employees
        ];
    }

    private function getEquipmentReport(?int $farmId, string $from, string $to): array {
        $where = [];
        $params = [];
        $where[] = $this->scopeWhere($this->user, 'e.farm_id');
        if ($farmId) {
            $where[] = "e.farm_id = ?";
            $params[] = $farmId;
        }
        $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

        // Validate date format to prevent injection (secondary safety)
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : date('Y-01-01');
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)   ? $to   : date('Y-12-31');

        $stmt = $this->db->prepare("
            SELECT 
                e.id, e.name, e.type, e.fuel_type,
                COALESCE((SELECT SUM(ul.hours_used) FROM equipment_usage_logs ul WHERE ul.equipment_id = e.id AND ul.date BETWEEN ? AND ?), 0) as period_hours_used,
                COALESCE((SELECT SUM(ul.fuel_consumed_liters) FROM equipment_usage_logs ul WHERE ul.equipment_id = e.id AND ul.date BETWEEN ? AND ?), 0) as period_fuel_liters,
                COALESCE((SELECT SUM(m.cost) FROM equipment_maintenance m WHERE m.equipment_id = e.id AND m.date BETWEEN ? AND ?), 0) as period_maintenance_cost
            FROM equipment e
            {$whereClause}
            ORDER BY period_hours_used DESC
        ");
        // Bind date params for each of the 3 subqueries, then the farm_id if present
        $bindParams = [$from, $to, $from, $to, $from, $to];
        foreach ($params as $p) $bindParams[] = $p;
        $stmt->execute($bindParams);
        $rows = $stmt->fetchAll();

        return [
            'equipment_utilization' => $rows
        ];
    }

    /** One-farm filter on top of the user's scope (used by the report queries). */
    private function farmCond(string $col, ?int $farmId): string {
        return $this->scopeWhere($this->user, $col) . ($farmId ? " AND {$col} = " . (int)$farmId : '');
    }

    private function getSalesReport(?int $farmId, string $from, string $to): array {
        $cond = $this->farmCond('so.farm_id', $farmId);
        $stmt = $this->db->prepare("
            SELECT COALESCE(cr.crop_name, 'Unlinked sale') AS crop_name,
                   COUNT(*) AS orders, SUM(so.quantity_kg) AS kg_sold,
                   SUM(so.quantity_kg * so.unit_price) AS revenue,
                   AVG(so.unit_price) AS avg_price,
                   SUM(CASE WHEN so.status IN ('paid','delivered') THEN so.quantity_kg * so.unit_price ELSE 0 END) AS collected
            FROM sales_orders so
            LEFT JOIN harvests h ON so.harvest_id = h.id
            LEFT JOIN crops cr ON h.crop_id = cr.id
            WHERE so.order_date BETWEEN ? AND ? AND {$cond}
            GROUP BY crop_name ORDER BY revenue DESC
        ");
        $stmt->execute([$from, $to]);
        $byCrop = $stmt->fetchAll();

        $c = $this->db->prepare("
            SELECT c.name AS customer, COUNT(*) AS orders, SUM(so.quantity_kg * so.unit_price) AS revenue
            FROM sales_orders so JOIN customers c ON so.customer_id = c.id
            WHERE so.order_date BETWEEN ? AND ? AND {$cond}
            GROUP BY c.id, c.name ORDER BY revenue DESC LIMIT 10
        ");
        $c->execute([$from, $to]);

        $rev = array_sum(array_map(function ($r) { return (float)$r['revenue']; }, $byCrop));
        $col = array_sum(array_map(function ($r) { return (float)$r['collected']; }, $byCrop));
        return [
            'summary' => ['total_revenue' => $rev, 'collected' => $col, 'outstanding' => $rev - $col,
                          'orders' => array_sum(array_map(function ($r) { return (int)$r['orders']; }, $byCrop))],
            'by_crop' => $byCrop,
            'top_customers' => $c->fetchAll(),
        ];
    }

    private function getIrrigationReport(?int $farmId, string $from, string $to): array {
        $cond = $this->farmCond('f.farm_id', $farmId);
        $stmt = $this->db->prepare("
            SELECT i.id, i.type, i.water_source, i.status, f.name AS field_name, fm.name AS farm_name, f.size_hectares,
                   COUNT(s.id) AS sessions, COALESCE(SUM(s.duration_minutes), 0) AS minutes,
                   COALESCE(SUM(s.water_used_liters), 0) AS water_liters, COALESCE(SUM(s.cost), 0) AS cost
            FROM irrigation_systems i
            JOIN fields f ON i.field_id = f.id
            JOIN farms fm ON f.farm_id = fm.id
            LEFT JOIN irrigation_schedules s ON s.system_id = i.id AND s.scheduled_date BETWEEN ? AND ?
            WHERE {$cond}
            GROUP BY i.id, i.type, i.water_source, i.status, f.name, fm.name, f.size_hectares
            ORDER BY water_liters DESC
        ");
        $stmt->execute([$from, $to]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['liters_per_ha'] = (float)$r['size_hectares'] > 0 ? round((float)$r['water_liters'] / (float)$r['size_hectares']) : null;
        }
        unset($r);
        return [
            'summary' => [
                'total_water_liters' => array_sum(array_map(function ($r) { return (float)$r['water_liters']; }, $rows)),
                'total_cost' => array_sum(array_map(function ($r) { return (float)$r['cost']; }, $rows)),
                'systems' => count($rows),
            ],
            'systems' => $rows,
        ];
    }

    private function getPestReport(?int $farmId, string $from, string $to): array {
        $ids = Scope::farmIds($this->user);
        if ($ids === null) {
            $sc = '1=1';
        } else {
            $in = implode(',', $ids ?: [0]);
            $sc = "(p.field_id IN (SELECT id FROM fields WHERE farm_id IN ({$in})) OR p.animal_id IN (SELECT id FROM animals WHERE farm_id IN ({$in})))";
        }
        if ($farmId) {
            $fid = (int)$farmId;
            $sc .= " AND (p.field_id IN (SELECT id FROM fields WHERE farm_id = {$fid}) OR p.animal_id IN (SELECT id FROM animals WHERE farm_id = {$fid}))";
        }
        $stmt = $this->db->prepare("
            SELECT p.name, p.type, COUNT(*) AS reports, SUM(p.severity = 'high') AS high_severity,
                   SUM(p.resolved = 1) AS resolved, COALESCE(SUM(p.treatment_cost), 0) AS treatment_cost,
                   SUM(p.outcome = 'effective') AS effective, SUM(p.outcome IN ('effective','partial','ineffective')) AS rated
            FROM pest_disease_reports p
            WHERE p.date BETWEEN ? AND ? AND {$sc}
            GROUP BY p.name, p.type ORDER BY reports DESC
        ");
        $stmt->execute([$from, $to]);
        $rows = $stmt->fetchAll();
        return [
            'summary' => [
                'total_reports' => array_sum(array_map(function ($r) { return (int)$r['reports']; }, $rows)),
                'open' => array_sum(array_map(function ($r) { return (int)$r['reports'] - (int)$r['resolved']; }, $rows)),
                'treatment_cost' => array_sum(array_map(function ($r) { return (float)$r['treatment_cost']; }, $rows)),
            ],
            'by_pest' => $rows,
        ];
    }

    /** Revenue, cost and profit per crop — the "which crops actually make money" report. */
    /**
     * One page that answers "how is the farm doing?": production, animals, people, upkeep and (for finance
     * roles only) money. Managers get everything except the money rows, so no pay or profit leaks through.
     */
    private function getFarmPerformanceReport(?int $farmId, string $from, string $to): array {
        $role = $this->user['role'];
        $money = RBAC::allows($role, 'finance_transactions', 'summary');
        $rows = [];
        $add = function (string $area, string $measure, $value, string $note = '') use (&$rows) { $rows[] = ['area' => $area, 'measure' => $measure, 'value' => $value, 'note' => $note]; };
        $q = function (string $sql, array $p = []) { $s = $this->db->prepare($sql); $s->execute($p); return $s->fetch(); };
        $fc = function (string $col) use ($farmId) { return $this->farmCond($col, $farmId); };

        // Production
        $ha = (float)$q("SELECT COALESCE(SUM(size_hectares), 0) AS v FROM fields f WHERE " . $fc('f.farm_id'))['v'];
        $h = $q("SELECT COALESCE(SUM(h.quantity_kg), 0) AS kg, COALESCE(SUM(h.losses_kg), 0) AS loss FROM harvests h JOIN crops c ON c.id = h.crop_id JOIN fields f ON f.id = c.field_id
                 WHERE h.harvest_date BETWEEN ? AND ? AND " . $fc('f.farm_id'), [$from, $to]);
        $kg = (float)$h['kg']; $loss = (float)$h['loss'];
        $add('Production', 'Land farmed', number_format($ha, 1) . ' ha');
        $add('Production', 'Harvested', number_format($kg, 0) . ' kg', 'In the period');
        $add('Production', 'Yield per hectare', $ha > 0 ? number_format($kg / $ha, 0) . ' kg/ha' : '—');
        $add('Production', 'Losses and wastage', $kg > 0 ? round($loss / $kg * 100, 1) . '%' : '—', number_format($loss, 0) . ' kg lost');

        // Livestock
        $l = $q("SELECT SUM(a.status = 'alive') AS alive, SUM(a.status = 'dead') AS dead, COUNT(*) AS total FROM animals a WHERE " . $fc('a.farm_id'));
        $add('Livestock', 'Animals alive', (int)$l['alive']);
        $add('Livestock', 'Mortality', (int)$l['total'] > 0 ? round((int)$l['dead'] / (int)$l['total'] * 100, 1) . '%' : '—', (int)$l['dead'] . ' of ' . (int)$l['total'] . ' recorded');
        $pr = $this->db->prepare("SELECT p.product, p.unit, SUM(p.quantity) AS q FROM livestock_production p WHERE p.log_date BETWEEN ? AND ? AND " . $fc('p.farm_id') . " GROUP BY p.product, p.unit");
        $pr->execute([$from, $to]);
        foreach ($pr->fetchAll() as $r) $add('Livestock', ucfirst($r['product']) . ' produced', number_format((float)$r['q'], 0) . ' ' . $r['unit']);

        // People
        $t = $q("SELECT COUNT(*) AS n, COALESCE(SUM(t.status = 'done'), 0) AS d FROM employee_tasks t JOIN employees e ON e.id = t.employee_id WHERE t.date BETWEEN ? AND ? AND " . $fc('e.farm_id'), [$from, $to]);
        $add('Labour', 'Tasks completed', (int)$t['n'] > 0 ? round((int)$t['d'] / (int)$t['n'] * 100) . '%' : '—', (int)$t['d'] . ' of ' . (int)$t['n']);
        $a = $q("SELECT COUNT(*) AS n, COALESCE(SUM(a.status = 'present'), 0) + 0.5 * COALESCE(SUM(a.status = 'half_day'), 0) AS p FROM employee_attendance a JOIN employees e ON e.id = a.employee_id WHERE a.date BETWEEN ? AND ? AND " . $fc('e.farm_id'), [$from, $to]);
        $add('Labour', 'Attendance', (int)$a['n'] > 0 ? round((float)$a['p'] / (int)$a['n'] * 100) . '%' : '—');

        // Upkeep and risk
        $add('Upkeep', 'Open equipment faults', (int)$q("SELECT COUNT(*) AS v FROM equipment_faults f WHERE f.status = 'open' AND " . $fc('f.farm_id'))['v']);
        $add('Upkeep', 'Open pest / disease reports', (int)$q("SELECT COUNT(*) AS v FROM pest_disease_reports p LEFT JOIN fields f ON f.id = p.field_id LEFT JOIN animals a ON a.id = p.animal_id WHERE p.resolved = 0 AND " . $this->farmCond('COALESCE(f.farm_id, a.farm_id)', $farmId))['v']);
        $add('Upkeep', 'Overdue reminders', (int)$q("SELECT COUNT(*) AS v FROM reminders r WHERE r.status = 'open' AND r.due_date < CURDATE() AND " . $fc('r.farm_id'))['v']);
        $add('Upkeep', 'Low-stock items', (int)$q("SELECT COUNT(*) AS v FROM inventory_items i WHERE i.quantity <= i.reorder_level AND " . $fc('i.farm_id'))['v']);

        $summary = ['hectares' => $ha, 'harvested_kg' => $kg, 'yield_per_ha' => $ha > 0 ? round($kg / $ha, 0) : null, 'loss_pct' => $kg > 0 ? round($loss / $kg * 100, 1) : null];

        if ($money) {
            $rev = (float)$q("SELECT COALESCE(SUM(so.quantity_kg * so.unit_price), 0) AS v FROM sales_orders so WHERE so.status IN ('paid','delivered') AND so.order_date BETWEEN ? AND ? AND " . $fc('so.farm_id'), [$from, $to])['v'];
            $exp = (float)$q("SELECT COALESCE(SUM(t.amount), 0) AS v FROM finance_transactions t WHERE t.type = 'expense' AND t.date BETWEEN ? AND ? AND " . $fc('t.farm_id'), [$from, $to])['v'];
            $profit = $rev - $exp;
            $add('Money', 'Sales revenue', number_format($rev, 2), 'Paid or delivered sales');
            $add('Money', 'Spending', number_format($exp, 2));
            $add('Money', 'Profit', number_format($profit, 2), $rev > 0 ? round($profit / $rev * 100, 1) . '% margin' : '');
            $add('Money', 'Cost per hectare', $ha > 0 ? number_format($exp / $ha, 2) : '—');
            $add('Money', 'Cost per kg harvested', $kg > 0 ? number_format($exp / $kg, 2) : '—');
            $inv = $q("SELECT COUNT(*) AS n, COALESCE(SUM(i.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = i.id), 0)), 0) AS bal FROM invoices i
                       WHERE i.status IN ('sent','partial') AND i.due_date < CURDATE() AND " . $fc('i.farm_id'));
            $add('Money', 'Overdue invoices', number_format((float)$inv['bal'], 2), (int)$inv['n'] . ' invoice(s)');
            $ln = $q("SELECT COALESCE(SUM(ROUND(l.principal + l.principal * l.interest_rate_pct / 100 * l.term_months / 12 - COALESCE((SELECT SUM(r.amount) FROM loan_repayments r WHERE r.loan_id = l.id), 0), 2)), 0) AS v FROM loans l WHERE l.status = 'active' AND " . $fc('l.farm_id'));
            $add('Money', 'Loans still owed', number_format((float)$ln['v'], 2));
            $ast = $q("SELECT COALESCE(SUM(a.purchase_cost), 0) AS cost FROM equipment_assets a WHERE " . $fc('a.farm_id'));
            $add('Money', 'Machinery bought for', number_format((float)$ast['cost'], 2));
            $summary += ['revenue' => $rev, 'expense' => $exp, 'profit' => $profit];
        }
        return ['summary' => $summary, 'measures' => $rows, 'includes_money' => $money,
                'note' => $money ? 'Money rows are shown because your role handles finance.' : 'Money figures are left out for your role.'];
    }

    private function getProfitabilityReport(?int $farmId, string $from, string $to): array {
        $cond = $this->farmCond('f.farm_id', $farmId);
        $stmt = $this->db->prepare("
            SELECT c.id, c.crop_name, c.variety, f.name AS field_name, f.size_hectares,
                   COALESCE((SELECT SUM(h.quantity_kg) FROM harvests h WHERE h.crop_id = c.id AND h.harvest_date BETWEEN ? AND ?), 0) AS harvested_kg,
                   COALESCE((SELECT SUM(so.quantity_kg * so.unit_price) FROM sales_orders so JOIN harvests h ON so.harvest_id = h.id
                             WHERE h.crop_id = c.id AND so.order_date BETWEEN ? AND ? AND so.status IN ('paid','delivered')), 0) AS revenue,
                   COALESCE((SELECT SUM(t.amount) FROM finance_transactions t
                             WHERE t.crop_id = c.id AND t.type = 'expense' AND t.date BETWEEN ? AND ?), 0) AS direct_cost,
                   COALESCE((SELECT SUM(a.cost) FROM crop_activities a WHERE a.crop_id = c.id AND a.cost IS NOT NULL AND a.date BETWEEN ? AND ?), 0) AS inputs_used
            FROM crops c
            JOIN fields f ON c.field_id = f.id
            WHERE {$cond}
            ORDER BY revenue DESC
        ");
        $stmt->execute([$from, $to, $from, $to, $from, $to, $from, $to]);
        $rows = $stmt->fetchAll();
        $tRev = 0.0; $tCost = 0.0;
        foreach ($rows as &$r) {
            // A crop's cost: expenses tagged to it, plus the stock it used (sprays, fertiliser) at its recorded unit cost.
            // Stock is bought for the whole farm, so its purchase is not tagged to a crop; what each crop used is counted here.
            $r['cost'] = round((float)$r['direct_cost'] + (float)$r['inputs_used'], 2);
            $r['profit'] = (float)$r['revenue'] - (float)$r['cost'];
            $ha = (float)$r['size_hectares'];
            $kg = (float)$r['harvested_kg'];
            $r['profit_per_ha'] = $ha > 0 ? round($r['profit'] / $ha, 2) : null;
            $r['cost_per_kg'] = $kg > 0 ? round((float)$r['cost'] / $kg, 2) : null;
            $r['roi_pct'] = (float)$r['cost'] > 0 ? round(100 * $r['profit'] / (float)$r['cost'], 1) : null;
            $tRev += (float)$r['revenue'];
            $tCost += (float)$r['cost'];
        }
        unset($r);
        return [
            'summary' => ['revenue' => $tRev, 'cost' => $tCost, 'profit' => $tRev - $tCost,
                          'roi_pct' => $tCost > 0 ? round(100 * ($tRev - $tCost) / $tCost, 1) : null],
            'crops' => $rows,
            'note' => 'Revenue counts paid or delivered sales linked to a harvest. Cost counts finance expenses tagged to the crop.',
        ];
    }
}
?>