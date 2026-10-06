<?php
/**
 * FFMS Farm Dashboard & Analytics Controller
 *
 * One endpoint, shaped by who is asking:
 *  - every figure is limited to the caller's farms (or the single farm they picked)
 *  - sections the role has no business seeing (money for a worker, payroll for an agronomist)
 *    are simply not included in the response, so they can't leak even through dev tools.
 */

require_once __DIR__ . '/BaseController.php';

class DashboardController extends BaseController {

    public function getDashboard(): void {
        $user = Middleware::authorize('dashboard', 'view');
        $role = $user['role'];

        // ── Which farm(s)? ───────────────────────────────────────────────
        $farmId = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        if ($farmId) {
            $this->guardFarm($user, $farmId);
        }
        $F = function (string $col) use ($user, $farmId): string {
            return $farmId ? "{$col} = {$farmId}" : $this->scopeWhere($user, $col);
        };
        $can = function (string $res, string $act) use ($role): bool { return RBAC::allows($role, $res, $act); };

        $farms = $this->db->query("SELECT id, name FROM farms WHERE " . $this->scopeWhere($user, 'id') . " ORDER BY name")->fetchAll();
        $selectedFarm = null;
        if ($farmId) {
            foreach ($farms as $f) { if ((int)$f['id'] === $farmId) $selectedFarm = $f; }
        }

        $out = [
            'role'      => $role,
            'farms'     => $farms,
            'farm'      => $selectedFarm,
            'farm_id'   => $farmId,
            'has_farms' => count($farms) > 0,
            'sections'  => [],
        ];

        if (!$farms) {
            // Nothing assigned yet (e.g. a newly approved staff member)
            $out['my_tasks'] = $this->myTasks($user);
            $this->sendSuccess($out);
        }

        // ── Land & crops ─────────────────────────────────────────────────
        $a = $this->db->query("SELECT COUNT(*) AS n, COALESCE(SUM(size_hectares),0) AS ha FROM fields f WHERE " . $F('f.farm_id'))->fetch();
        $out['fields_count'] = (int)$a['n'];
        $out['total_acreage_hectares'] = (float)$a['ha'];

        $c = $this->db->query("
            SELECT COUNT(*) AS total,
                   SUM(c.status = 'growing') AS growing, SUM(c.status = 'harvested') AS harvested,
                   SUM(c.status = 'planned') AS planned, SUM(c.status = 'failed') AS failed
            FROM crops c JOIN fields f ON c.field_id = f.id WHERE " . $F('f.farm_id'))->fetch();
        $out['total_crops']   = (int)$c['total'];
        $out['active_crops']  = (int)$c['growing'];
        $out['harvested_crops'] = (int)$c['harvested'];
        $out['planned_crops'] = (int)$c['planned'];
        $out['failed_crops']  = (int)$c['failed'];

        // Current crop stages (progress between planting and expected harvest)
        $stages = $this->db->query("
            SELECT c.id, c.crop_name, c.variety, c.planting_date, c.expected_harvest_date, f.name AS field_name
            FROM crops c JOIN fields f ON c.field_id = f.id
            WHERE c.status = 'growing' AND " . $F('f.farm_id') . "
            ORDER BY c.expected_harvest_date IS NULL, c.expected_harvest_date ASC LIMIT 8")->fetchAll();
        $today = strtotime('today');
        foreach ($stages as &$s) {
            $pct = null;
            if ($s['planting_date'] && $s['expected_harvest_date']) {
                $start = strtotime($s['planting_date']);
                $end = strtotime($s['expected_harvest_date']);
                if ($end > $start) {
                    $pct = (int)max(0, min(100, round(100 * ($today - $start) / ($end - $start))));
                }
            }
            $s['progress_pct'] = $pct;
            $s['stage'] = $pct === null ? 'Growing' : ($pct < 25 ? 'Establishment' : ($pct < 60 ? 'Vegetative' : ($pct < 90 ? 'Maturing' : 'Harvest-ready')));
            $s['days_to_harvest'] = $s['expected_harvest_date'] ? (int)round((strtotime($s['expected_harvest_date']) - $today) / 86400) : null;
        }
        unset($s);
        $out['crop_stages'] = $stages;

        // Actual production this year
        $h = $this->db->query("
            SELECT COALESCE(SUM(h.quantity_kg),0) AS kg, COALESCE(SUM(h.losses_kg),0) AS losses
            FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id
            WHERE YEAR(h.harvest_date) = YEAR(CURDATE()) AND " . $F('f.farm_id'))->fetch();
        $out['production'] = [
            'harvested_kg_year' => (float)$h['kg'],
            'losses_kg_year'    => (float)$h['losses'],
            'yield_per_ha_kg'   => $out['total_acreage_hectares'] > 0 ? round((float)$h['kg'] / $out['total_acreage_hectares'], 1) : 0,
        ];

        // ── Livestock ────────────────────────────────────────────────────
        $l = $this->db->query("SELECT species, COUNT(*) AS n FROM animals WHERE status = 'alive' AND " . $F('farm_id') . " GROUP BY species ORDER BY n DESC")->fetchAll();
        $out['livestock_count'] = array_sum(array_map(function ($r) { return (int)$r['n']; }, $l));
        $out['livestock_by_species'] = $l;

        // ── Inventory ────────────────────────────────────────────────────
        $low = $this->db->query("
            SELECT item_name, quantity, unit, reorder_level FROM inventory_items i
            WHERE i.quantity <= i.reorder_level AND " . $F('i.farm_id') . " ORDER BY i.quantity ASC LIMIT 5")->fetchAll();
        $out['inventory_alerts'] = (int)$this->db->query("SELECT COUNT(*) FROM inventory_items i WHERE i.quantity <= i.reorder_level AND " . $F('i.farm_id'))->fetchColumn();
        $out['low_stock_items'] = $low;
        $out['expiring_items'] = (int)$this->db->query("
            SELECT COUNT(*) FROM inventory_items i
            WHERE i.expiry_date IS NOT NULL AND i.quantity > 0 AND i.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND " . $F('i.farm_id'))->fetchColumn();

        // ── Equipment & irrigation ───────────────────────────────────────
        $out['total_equipment'] = (int)$this->db->query("SELECT COUNT(*) FROM equipment e WHERE " . $F('e.farm_id'))->fetchColumn();
        $out['maintenance_due'] = (int)$this->db->query("
            SELECT COUNT(*) FROM equipment_maintenance m JOIN equipment e ON m.equipment_id = e.id
            WHERE m.next_due_date IS NOT NULL AND m.next_due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND " . $F('e.farm_id'))->fetchColumn();
        $ir = $this->db->query("
            SELECT COUNT(*) AS total, SUM(i.status = 'active') AS active, SUM(i.status = 'maintenance') AS maintenance
            FROM irrigation_systems i JOIN fields f ON i.field_id = f.id WHERE " . $F('f.farm_id'))->fetch();
        $out['irrigation'] = ['systems' => (int)$ir['total'], 'active' => (int)$ir['active'], 'in_maintenance' => (int)$ir['maintenance']];

        // ── Pests & disease ──────────────────────────────────────────────
        $ids = $farmId ? [$farmId] : Scope::farmIds($user);
        if ($ids === null) {
            $pc = '1=1';
        } else {
            $in = implode(',', $ids ?: [0]);
            $pc = "(p.field_id IN (SELECT id FROM fields WHERE farm_id IN ({$in})) OR p.animal_id IN (SELECT id FROM animals WHERE farm_id IN ({$in})))";
        }
        $out['active_pest_alerts'] = (int)$this->db->query("SELECT COUNT(*) FROM pest_disease_reports p WHERE p.resolved = 0 AND {$pc}")->fetchColumn();
        $out['pest_alerts'] = $this->db->query("
            SELECT p.id, p.name, p.type, p.severity, p.date, f.name AS field_name, a.tag_number AS animal_tag
            FROM pest_disease_reports p LEFT JOIN fields f ON p.field_id = f.id LEFT JOIN animals a ON p.animal_id = a.id
            WHERE p.resolved = 0 AND {$pc}
            ORDER BY FIELD(p.severity,'high','medium','low'), p.date DESC LIMIT 5")->fetchAll();

        // ── Weather (latest reading for the farm in focus) ───────────────
        // This is the last LOGGED reading (a day's average once the forecast service has filled the log), so it is only the
        // fallback: the page asks /weather/now for the live temperature of the farm named in weather_farm.
        // With no farm picked it is the same default farm the Weather page opens on, so the two always agree.
        $wf = $farmId ?: (Scope::defaultFarm($user) ?: ($farms[0]['id'] ?? null));
        $out['weather'] = null;
        $out['weather_farm'] = null;
        if ($wf) {
            $wfName = '';
            foreach ($farms as $f) { if ((int)$f['id'] === (int)$wf) $wfName = $f['name']; }
            $out['weather_farm'] = ['id' => (int)$wf, 'name' => $wfName];
            $w = $this->db->prepare("SELECT date, temp_c, humidity_pct, rainfall_mm FROM weather_logs WHERE farm_id = ? ORDER BY date DESC, id DESC LIMIT 1");
            $w->execute([(int)$wf]);
            $row = $w->fetch();
            if ($row) {
                $row['farm_id'] = (int)$wf;
                $row['farm_name'] = $wfName;
                $out['weather'] = $row;
            }
        }

        // ── Expected harvests (next 30 days) ─────────────────────────────
        $out['expected_harvests'] = $this->db->query("
            SELECT c.crop_name, c.expected_harvest_date, f.name AS field_name
            FROM crops c JOIN fields f ON c.field_id = f.id
            WHERE c.status = 'growing' AND c.expected_harvest_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND " . $F('f.farm_id') . "
            ORDER BY c.expected_harvest_date ASC LIMIT 5")->fetchAll();

        // ── Figures and monthly series for the dashboard cards and charts (calendar year) ──
        $out['actual_production_kg'] = $out['production']['harvested_kg_year'];
        $out['harvest_losses_kg'] = $out['production']['losses_kg_year'];
        $out['harvest_batches'] = (int)$this->db->query("
            SELECT COUNT(*) FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id
            WHERE YEAR(h.harvest_date) = YEAR(CURDATE()) AND " . $F('f.farm_id'))->fetchColumn();
        $out['expected_harvest_kg'] = $this->expectedHarvestKg($user, $F('f.farm_id'));
        $out['inventory_count'] = (int)$this->db->query("SELECT COUNT(*) FROM inventory_items i WHERE " . $F('i.farm_id'))->fetchColumn();
        $out['irrigation_active'] = $out['irrigation']['active'];
        $out['latest_weather'] = $out['weather'];

        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $series = function (string $sql): array {
            $vals = array_fill(0, 12, 0.0);
            foreach ($this->db->query($sql)->fetchAll() as $r) $vals[(int)$r['m'] - 1] = round((float)$r['v'], 2);
            return $vals;
        };
        $charts = ['month_labels' => $months];
        $charts['monthly_yield'] = $series("
            SELECT MONTH(h.harvest_date) AS m, SUM(h.quantity_kg) AS v
            FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id
            WHERE YEAR(h.harvest_date) = YEAR(CURDATE()) AND " . $F('f.farm_id') . " GROUP BY MONTH(h.harvest_date)");
        $charts['monthly_losses'] = $series("
            SELECT MONTH(h.harvest_date) AS m, SUM(COALESCE(h.losses_kg,0)) AS v
            FROM harvests h JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id
            WHERE YEAR(h.harvest_date) = YEAR(CURDATE()) AND " . $F('f.farm_id') . " GROUP BY MONTH(h.harvest_date)");
        $mix = $this->db->query("
            SELECT c.crop_name AS label, COUNT(*) AS n FROM crops c JOIN fields f ON c.field_id = f.id
            WHERE c.status IN ('growing','planned') AND " . $F('f.farm_id') . "
            GROUP BY c.crop_name ORDER BY n DESC, c.crop_name LIMIT 8")->fetchAll();
        $charts['crop_distribution'] = ['labels' => array_column($mix, 'label'), 'values' => array_map('intval', array_column($mix, 'n'))];
        $charts['livestock'] = ['labels' => array_column($l, 'species'), 'values' => array_map('intval', array_column($l, 'n'))];
        $out['charts'] = $charts;

        // ── Role-gated sections ──────────────────────────────────────────
        if ($can('finance_transactions', 'summary')) {
            $out['charts']['monthly_revenue'] = $series("
                SELECT MONTH(t.date) AS m, SUM(t.amount) AS v FROM finance_transactions t
                WHERE t.type = 'income' AND YEAR(t.date) = YEAR(CURDATE()) AND " . $F('t.farm_id') . " GROUP BY MONTH(t.date)");
            $out['charts']['monthly_expenses'] = $series("
                SELECT MONTH(t.date) AS m, SUM(t.amount) AS v FROM finance_transactions t
                WHERE t.type = 'expense' AND YEAR(t.date) = YEAR(CURDATE()) AND " . $F('t.farm_id') . " GROUP BY MONTH(t.date)");
            $fin = $this->db->query("
                SELECT COALESCE(SUM(CASE WHEN type='income' THEN amount ELSE 0 END),0) AS income,
                       COALESCE(SUM(CASE WHEN type='expense' THEN amount ELSE 0 END),0) AS expense
                FROM finance_transactions t WHERE YEAR(t.date) = YEAR(CURDATE()) AND " . $F('t.farm_id'))->fetch();
            $income = (float)$fin['income'];
            $expense = (float)$fin['expense'];
            $out['finance'] = [
                'period' => 'This year',
                'income' => $income, 'expense' => $expense, 'profit' => $income - $expense,
                'profit_margin_pct' => $income > 0 ? round((($income - $expense) / $income) * 100, 1) : 0,
            ];
            $out['sections'][] = 'finance';
        }
        if ($can('employees', 'list')) {
            $out['total_employees'] = (int)$this->db->query("SELECT COUNT(*) FROM employees e WHERE " . $F('e.farm_id'))->fetchColumn();
            $out['present_today'] = (int)$this->db->query("
                SELECT COUNT(*) FROM employee_attendance att JOIN employees e ON att.employee_id = e.id
                WHERE att.date = CURDATE() AND att.status IN ('present','half_day') AND " . $F('e.farm_id'))->fetchColumn();
            $out['sections'][] = 'workforce';
        }
        if ($can('sales_orders', 'list')) {
            $out['market_prices'] = $this->db->query("
                SELECT c.crop_name, ROUND(AVG(so.unit_price),2) AS avg_price, COUNT(*) AS orders, MAX(so.order_date) AS last_sale
                FROM sales_orders so JOIN harvests h ON so.harvest_id = h.id JOIN crops c ON h.crop_id = c.id
                WHERE " . $F('so.farm_id') . "
                GROUP BY c.crop_name ORDER BY last_sale DESC LIMIT 5")->fetchAll();
            $out['pending_orders'] = (int)$this->db->query("SELECT COUNT(*) FROM sales_orders so WHERE so.status = 'pending' AND " . $F('so.farm_id'))->fetchColumn();
            $out['avg_market_price'] = round((float)$this->db->query("SELECT COALESCE(AVG(so.unit_price),0) FROM sales_orders so WHERE so.unit_price > 0 AND " . $F('so.farm_id'))->fetchColumn(), 2);
            $out['sections'][] = 'sales';
        }

        // ── Personal: my tasks (anyone linked to an employee record) ──────
        $out['my_tasks'] = $this->myTasks($user);

        // ── Activity feed: admin sees all, owners/managers see their own farms' people ──
        if ($role === 'admin') {
            $out['recent_activity'] = $this->db->query("
                SELECT a.action, a.details, a.timestamp, u.name AS user_name, u.role AS user_role
                FROM audit_logs a LEFT JOIN users u ON a.user_id = u.id ORDER BY a.id DESC LIMIT 8")->fetchAll();
        } elseif (in_array($role, ['farm_owner', 'manager'], true)) {
            $fids = $farmId ? [$farmId] : (Scope::farmIds($user) ?: [0]);
            $in = implode(',', array_map('intval', $fids));
            $out['recent_activity'] = $this->db->query("
                SELECT a.action, a.details, a.timestamp, u.name AS user_name, u.role AS user_role
                FROM audit_logs a JOIN users u ON a.user_id = u.id
                WHERE a.action NOT IN ('LOGIN_SUCCESS','LOGOUT','LOGIN_FAILED')
                  AND (u.id IN (SELECT user_id FROM farm_members WHERE farm_id IN ({$in}))
                       OR u.id IN (SELECT owner_id FROM farms WHERE id IN ({$in})))
                ORDER BY a.id DESC LIMIT 8")->fetchAll();
        }

        $this->sendSuccess($out);
    }

    /** Expected harvest of the crops in the ground: the sum of each crop's prediction (BaseController::expectedYieldKg). */
    private function expectedHarvestKg(array $user, string $farmFilter): float {
        $crops = $this->db->query("
            SELECT c.crop_name, c.area_ha, f.size_hectares FROM crops c JOIN fields f ON c.field_id = f.id
            WHERE c.status IN ('growing','planned') AND {$farmFilter}")->fetchAll();
        $total = 0.0;
        foreach ($crops as $c) $total += $this->expectedYieldKg($user, $c);
        return round($total, 1);
    }

    private function myTasks(array $user): array {
        $emp = Scope::employeeIds($user);
        if (!$emp) return [];
        return $this->db->query("
            SELECT t.id, t.description, t.date, t.status FROM employee_tasks t
            WHERE t.employee_id IN (" . implode(',', $emp) . ")
            ORDER BY t.status ASC, t.date ASC, t.id DESC LIMIT 8")->fetchAll();
    }
}
?>
