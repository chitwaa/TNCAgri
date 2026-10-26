<?php
/**
 * The assistant's tools: read-only questions it may put to the farm's own records.
 *
 * Every tool is a thin wrapper over an existing controller (so it inherits that controller's farm scope and rules)
 * and belongs to one RBAC resource and action. Two independent gates decide what a person's assistant can do:
 *   1. the tool list offered to the model is filtered by the person's role, so it cannot even ask for what its role may not see;
 *   2. run() checks the role again before executing, and the controllers themselves enforce farm scope.
 * The read tools never write anything. The propose_* tools (services/AssistantActions.php) only PREPARE a change: nothing is saved
 * until the person taps Confirm. Results are trimmed and scrubbed (no contact details, no hashes) before they leave the server.
 */

require_once __DIR__ . '/../controllers/BaseController.php';
foreach (['Dashboard', 'Crop', 'Weather', 'Inventory', 'Livestock', 'PestDisease', 'Labour', 'Equipment', 'Harvest', 'Finance', 'Sales', 'Extra', 'Insight'] as $c) {
    require_once __DIR__ . "/../controllers/{$c}Controller.php";
}
require_once __DIR__ . '/../advisor_core/Advisor.php';
require_once __DIR__ . '/AssistantActions.php';
require_once __DIR__ . '/WhatIf.php';
require_once __DIR__ . '/CodebaseSearch.php';

final class AssistantTools {
    /** Tests replace this to run stand-in controllers. */
    public static $factory = null;
    /** When an evaluation sets this to [], every tool call is recorded here (name, arguments, result) to check grounding. */
    public static ?array $trace = null;

    public static function settings(): array {
        static $cache = null;
        if ($cache === null) {
            $cache = ['ai_enabled' => '1', 'ai_share_finance' => '1'];
            try { foreach (getDbConnection()->query('SELECT k, v FROM app_settings')->fetchAll() as $r) $cache[$r['k']] = $r['v']; } catch (Throwable $e) {}
        }
        return $cache;
    }
    public static function flushSettings(): void { /* settings() caches per request; a new request re-reads */ }

    // ── Plumbing ─────────────────────────────────────────────────────────────

    private static function make(string $class): object {
        $o = self::$factory ? call_user_func(self::$factory, $class) : new $class();
        $o->internal = true;
        return $o;
    }

    /** Run a controller method and return what it would have sent. */
    public static function call(string $class, string $method, array $get = [], array $args = []) {
        $obj = self::make($class);
        $saved = $_GET; $_GET = array_filter($get, function ($v) { return $v !== null && $v !== ''; });
        try { $obj->$method(...$args); }
        catch (InternalResult $r) { $_GET = $saved; if ($r->isError()) throw new RuntimeException($r->getMessage()); return $r->data; }
        finally { $_GET = $saved; }
        return null;
    }
    private static function extra(string $slug, array $get = []) { return self::call('ExtraController', 'dispatch', $get, [$slug, null, null, 'GET']); }

    public static function farmId(array $u, ?string $name): ?int {
        if (!$name) return null;
        $rows = getDbConnection()->query('SELECT id, name FROM farms WHERE ' . Scope::sql($u, 'id'))->fetchAll();
        foreach ($rows as $r) if (stripos($r['name'], $name) !== false) return (int)$r['id'];
        throw new RuntimeException("No farm called \"{$name}\" is available to this user.");
    }

    /** Keep only the named keys of each row, and at most $limit rows. */
    private static function slim($rows, array $keep, int $limit = 15): array {
        $out = [];
        foreach (array_slice(is_array($rows) ? $rows : [], 0, $limit) as $r) {
            $o = []; foreach ($keep as $k) if (array_key_exists($k, $r) && $r[$k] !== null && $r[$k] !== '') $o[$k] = $r[$k];
            $out[] = $o;
        }
        return $out;
    }

    /** Cap every list at $n items (recursively) and drop anything that looks like a contact detail or secret. */
    private static function tidy($v, int $n = 12) {
        if (!is_array($v)) return $v;
        $isList = array_keys($v) === range(0, count($v) - 1);
        if ($isList) { $total = count($v); $v = array_slice($v, 0, $n); $out = array_map(function ($x) use ($n) { return self::tidy($x, $n); }, $v); if ($total > $n) $out[] = ['_note' => ($total - $n) . ' more not shown']; return $out; }
        $out = [];
        foreach ($v as $k => $x) { if (preg_match('/password|token|hash|e-?mail|phone|secret/i', (string)$k)) continue; $out[$k] = self::tidy($x, $n); }
        return $out;
    }

    private static function stripMoney(array $v): array {
        foreach ($v as $k => $x) {
            if (preg_match('/revenue|price|contract_price|contracted|profit|income|expense|amount|cost|balance|margin/i', (string)$k)) { unset($v[$k]); continue; }
            if (is_array($x)) $v[$k] = self::stripMoney($x);
        }
        return $v;
    }

    // ── The tools ────────────────────────────────────────────────────────────

    /** name => [resource, action, description, params, money?, handler] */
    public static function all(): array {
        return array_merge(self::readTools(), WhatIf::tool(), AssistantActions::tools());
    }

    /** The read-only tools. */
    private static function readTools(): array {
        $farmP = ['farm' => ['type' => 'string', 'description' => 'Optional farm name (part of it is enough). Leave out for all of the user\'s farms.']];
        return [
            'farm_overview' => ['dashboard', 'view', 'A snapshot of the whole farm: land, active crops, livestock, stock alerts, pests, weather, coming harvests and (for finance roles) profit. Good first call for general questions.',
                ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $d = self::call('DashboardController', 'getDashboard', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]); if (!self::settings()['ai_share_finance'] || !RBAC::allows($u['role'], 'finance_transactions', 'summary')) unset($d['finance']); return self::tidy($d, 8); }],

            'list_crops' => ['crops', 'list', 'The crops on the farm with status, field, planting and expected harvest dates and yield so far.',
                ['type' => 'object', 'properties' => $farmP + ['status' => ['type' => 'string', 'enum' => ['planned', 'growing', 'harvested', 'failed']], 'crop' => ['type' => 'string', 'description' => 'Crop name to search for, e.g. tomatoes']]], false,
                function ($u, $a) { $r = self::call('CropController', 'listCrops', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'status' => $a['status'] ?? null, 'search' => $a['crop'] ?? null]);
                    return self::slim($r, ['crop_name', 'variety', 'status', 'field_name', 'farm_name', 'planting_date', 'expected_harvest_date', 'actual_harvest_date', 'yield_kg', 'area_ha'], 25); }],

            'crop_details' => ['crops', 'get', 'Everything about one crop: its activities (spraying, fertiliser), harvests, the expected yield, pest and scouting reports on its field, and growth measurements. Use for "how are my tomatoes doing?".',
                ['type' => 'object', 'properties' => ['crop' => ['type' => 'string', 'description' => 'Crop name, e.g. tomatoes'], 'farm' => $farmP['farm']], 'required' => ['crop']], false,
                function ($u, $a) { return self::cropDetails($u, (string)$a['crop'], $a['farm'] ?? null); }],

            'weather_outlook' => ['weather', 'view', 'Current weather, the 7-day forecast and recent rainfall for a farm.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $d = self::call('WeatherController', 'outlook', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]); return self::tidy(array_intersect_key($d, array_flip(['farm', 'available', 'stale', 'current', 'daily', 'timezone', 'reason'])), 16); }],

            'rule_based_advice' => ['advisor', 'view', 'The farm\'s own rule-based recommendations (irrigation, spraying windows, stock run-outs, harvest, disease pressure), each with the reasons it was raised. Use this to ground advice.',
                ['type' => 'object', 'properties' => $farmP + ['category' => ['type' => 'string', 'enum' => ['irrigation', 'weather', 'spraying', 'disease', 'stock', 'harvest', 'data']]]], false,
                function ($u, $a) { $d = Advisor::forUser($u, self::farmId($u, $a['farm'] ?? null), 'en', $a['category'] ?? null, 12);
                    return ['recommendations' => self::slim($d['recommendations'] ?? [], ['title', 'body', 'priority_label', 'category_label', 'farm_name', 'field_name', 'why', 'confidence_label'], 10)]; }],

            'inventory_status' => ['inventory', 'list', 'Stock levels: items that are low or out, items expiring soon, and (with "item") how much of a particular item is in stock on each farm.', ['type' => 'object', 'properties' => $farmP + ['category' => ['type' => 'string', 'enum' => ['seed', 'fertilizer', 'chemical', 'feed', 'veterinary', 'fuel', 'tool', 'other']], 'item' => ['type' => 'string', 'description' => 'An item to look up by name (part of it is enough), e.g. Mancozeb']]], false,
                function ($u, $a) { $rows = self::call('InventoryController', 'listInventory', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'category' => $a['category'] ?? null]) ?: [];
                    $low = array_values(array_filter($rows, function ($r) { return (float)$r['quantity'] <= (float)$r['reorder_level']; }));
                    $soon = array_values(array_filter($rows, function ($r) { return !empty($r['expiry_date']) && $r['expiry_date'] <= date('Y-m-d', strtotime('+60 days')); }));
                    $out = ['items_total' => count($rows), 'low_or_out' => self::slim($low, ['item_name', 'category', 'quantity', 'unit', 'reorder_level', 'farm_name'], 15), 'expiring_within_60_days' => self::slim($soon, ['item_name', 'quantity', 'unit', 'expiry_date'], 12)];
                    if (!empty($a['item'])) {
                        $q = mb_strtolower(trim((string)$a['item']));
                        $out['matching_items'] = self::slim(array_values(array_filter($rows, function ($r) use ($q) { return mb_strpos(mb_strtolower($r['item_name']), $q) !== false; })), ['item_name', 'category', 'quantity', 'unit', 'reorder_level', 'expiry_date', 'farm_name'], 15);
                        if (!$out['matching_items']) $out['matching_items_note'] = 'No item with that name is recorded on these farms.';
                    }
                    return $out; }],

            'livestock_overview' => ['animals', 'list', 'Animals on the farm by species, plus recent births, deaths and sales.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $rows = self::call('LivestockController', 'listAnimals', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]) ?: []; $by = [];
                    foreach ($rows as $r) { $k = $r['species'] . ' (' . $r['status'] . ')'; $by[$k] = ($by[$k] ?? 0) + 1; }
                    $out = ['animals_total' => count($rows), 'by_species_and_status' => $by];
                    if (RBAC::allows($u['role'], 'animal_events', 'list')) $out['recent_events'] = self::slim(self::extra('animal-events', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]), ['event_type', 'event_date', 'tag_number', 'species', 'cause', 'details'], 10);
                    return $out; }],

            'animal_health' => ['animal_treatments', 'list', 'Animal treatments: who is being treated, which animals are inside a milk/meat withdrawal period (must not be sold), and follow-ups due.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $rows = self::extra('animal-treatments', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]) ?: [];
                    $keep = ['tag_number', 'species_label', 'condition_name', 'treatment', 'start_date', 'outcome', 'withdrawal_until', 'follow_up_date'];
                    return ['ongoing' => self::slim(array_values(array_filter($rows, function ($r) { return $r['outcome'] === 'ongoing'; })), $keep, 12),
                            'in_withdrawal_do_not_sell' => self::slim(array_values(array_filter($rows, function ($r) { return (int)$r['in_withdrawal'] === 1; })), $keep, 12),
                            'follow_ups_due' => self::slim(array_values(array_filter($rows, function ($r) { return $r['outcome'] === 'ongoing' && !empty($r['follow_up_date']) && $r['follow_up_date'] <= date('Y-m-d'); })), $keep, 8)]; }],

            'pests_and_scouting' => ['pest_disease_reports', 'list', 'Open pest and disease reports, and recent field scouting findings that need action.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $f = self::farmId($u, $a['farm'] ?? null);
                    $out = ['open_reports' => self::slim(self::call('PestDiseaseController', 'listReports', ['farm_id' => $f, 'resolved' => 0]) ?: [], ['name', 'type', 'severity', 'field_name', 'animal_tag', 'date', 'followup_date', 'treatment_type'], 12)];
                    if (RBAC::allows($u['role'], 'scouting_observations', 'list')) { $s = self::extra('scouting', ['farm_id' => $f, 'from' => date('Y-m-d', strtotime('-21 days'))]) ?: [];
                        $out['scouting_needing_action'] = self::slim(array_values(array_filter($s, function ($r) { return $r['level'] === 'act'; })), ['scout_date', 'field_name', 'crop_name', 'finding', 'incidence_pct', 'severity', 'action'], 10); }
                    return $out; }],

            'my_tasks' => ['my_work', 'list', 'The signed-in person\'s own tasks and attendance (for staff linked to an employee record).', ['type' => 'object', 'properties' => new stdClass()], false,
                function ($u, $a) { $d = self::call('LabourController', 'myWork'); return ['linked' => $d['linked'] ?? false, 'tasks' => self::slim($d['tasks'] ?? [], ['description', 'date', 'status'], 20)]; }],

            'team_tasks' => ['employee_tasks', 'list', 'Pending and overdue tasks across the team.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $r = self::call('LabourController', 'listTasks', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'status' => 'pending']) ?: [];
                    $over = array_values(array_filter($r, function ($x) { return $x['date'] < date('Y-m-d'); }));
                    return ['pending_total' => count($r), 'overdue_total' => count($over), 'overdue' => self::slim($over, ['employee_name', 'description', 'date'], 12), 'upcoming' => self::slim(array_values(array_filter($r, function ($x) { return $x['date'] >= date('Y-m-d'); })), ['employee_name', 'description', 'date'], 10)]; }],

            'equipment_status' => ['equipment', 'list', 'Machinery: open faults and what needs servicing.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $f = self::farmId($u, $a['farm'] ?? null); $out = ['equipment' => self::slim(self::call('EquipmentController', 'listEquipment', ['farm_id' => $f]) ?: [], ['name', 'type', 'next_maintenance_due', 'last_maintenance_date', 'total_hours'], 15)];
                    if (RBAC::allows($u['role'], 'equipment_faults', 'list')) $out['open_faults'] = self::slim(self::extra('equipment-faults', ['farm_id' => $f, 'status' => 'open']), ['equipment_name', 'severity', 'description', 'reported_date'], 12);
                    return $out; }],

            'harvest_outlook' => ['harvests', 'list', 'Planned harvests (with warnings such as a full store or double-booked vehicle) and recent harvests.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $f = self::farmId($u, $a['farm'] ?? null); $out = ['recent_harvests' => self::slim(self::call('HarvestController', 'listHarvests', ['farm_id' => $f]) ?: [], ['crop_name', 'field_name', 'harvest_date', 'quantity_kg', 'grade', 'losses_kg'], 8)];
                    if (RBAC::allows($u['role'], 'harvest_plans', 'list')) { $p = self::extra('harvest-plans', ['farm_id' => $f]) ?: [];
                        $out['planned'] = self::slim(array_values(array_filter($p, function ($r) { return in_array($r['status'], ['planned', 'in_progress'], true); })), ['crop_name', 'field_name', 'planned_start', 'planned_end', 'target_kg', 'status', 'warnings'], 10); }
                    return $out; }],

            'yield_vs_expected' => ['yield_comparison', 'view', 'For every crop, the expected yield versus what was harvested, and the reasons for the gap (rain, dry spells, pests, losses).', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $d = self::call('InsightController', 'yieldComparison', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]); return ['summary' => $d['summary'], 'crops' => self::slim($d['crops'], ['crop_name', 'field_name', 'status', 'hectares', 'expected_kg', 'actual_kg', 'variance_pct', 'verdict', 'basis', 'factors'], 14)]; }],

            'crop_history' => ['crop_history', 'view', 'Every growing cycle (planting) of one crop compared: season, field, yield per hectare, sprays and fertiliser, pest reports, rain, irrigation, losses, and what is missing from the records, plus which differences are measured and which are only hypotheses. Use for "how did my maize do compared with last season" or "what changed between my tomato plantings". Past spray programmes are references, never a prescription.',
                ['type' => 'object', 'properties' => $farmP + ['crop' => ['type' => 'string', 'description' => 'The crop name, e.g. Maize']], 'required' => ['crop']], false,
                function ($u, $a) { $d = self::call('CropCycleController', 'cycles', ['crop' => $a['crop'] ?? '', 'farm_id' => self::farmId($u, $a['farm'] ?? null)]);
                    $cycles = array_map(function ($c) { return ['label' => $c['label'], 'status' => $c['status'], 'season' => $c['season'], 'area_ha' => $c['area_ha'], 'yield_kg' => $c['yield_kg'], 'yield_t_ha' => $c['yield_t_ha'],
                        'duration_days' => $c['duration_days'], 'sprays' => $c['sprays']['applications'], 'spray_products' => $c['sprays']['products'], 'spray_targets' => $c['sprays']['targets'], 'spray_results' => $c['sprays']['outcomes'],
                        'fertiliser_applications' => $c['fertilizer']['applications'], 'pest_reports' => $c['pests']['reports'], 'high_severity_pests' => $c['pests']['high'], 'pest_names' => $c['pests']['names'],
                        'rain_mm' => $c['weather']['rain_mm'], 'weather_coverage_pct' => $c['weather']['coverage_pct'], 'longest_dry_spell_days' => $c['weather']['longest_dry_spell'], 'irrigation_mm' => $c['irrigation']['applied_mm'],
                        'loss_pct' => $c['loss_pct'], 'missing' => $c['gaps']]; }, $d['facts']['cycles']);
                    return ['crop' => $d['facts']['crop'], 'typical' => $d['facts']['reference'], 'cycles' => array_slice($cycles, -8), 'findings' => $d['comparison']['findings'], 'gaps' => array_slice($d['comparison']['gaps'], 0, 10),
                            'note' => 'Findings marked hypothesis are not proven. Do not recommend repeating an old spray programme; treatment must fit the pest found now, the crop stage and the label.']; }],

            'harvest_forecast' => ['revenue_forecast', 'view', 'The expected harvest of crops in the ground, storage fit, best month to sell, risks and (for finance roles) expected revenue with a low-base-high range.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $d = self::call('InsightController', 'revenueForecast', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]);
                    if (!self::settings()['ai_share_finance']) $d = self::stripMoney($d); return self::tidy($d, 10); }],

            'suggest_crops' => ['crop_selection', 'view', 'What to plant on a field: ranks crops by how well they fit its weather, soil pH, irrigation, rotation and market trend, with reasons.',
                ['type' => 'object', 'properties' => ['field' => ['type' => 'string', 'description' => 'Field name (part of it is enough)'], 'month' => ['type' => 'integer', 'description' => 'Planting month 1-12; defaults to this month']], 'required' => ['field']], false,
                function ($u, $a) { $id = getDbConnection()->prepare('SELECT id FROM fields WHERE name LIKE ? AND ' . Scope::sql($u, 'farm_id') . ' ORDER BY id LIMIT 1'); $id->execute(['%' . $a['field'] . '%']); $fid = (int)$id->fetchColumn();
                    if (!$fid) throw new RuntimeException('No field matching "' . $a['field'] . '" was found.');
                    $d = self::call('InsightController', 'cropSelection', ['field_id' => $fid, 'month' => $a['month'] ?? null]);
                    $d['suggestions'] = array_map(function ($s) { unset($s['gross_per_ha']); $s['good'] = array_slice($s['good'], 0, 3); $s['watch'] = array_slice($s['watch'], 0, 3); return $s; }, array_slice($d['suggestions'], 0, 6));
                    return self::tidy($d, 8); }],

            'mortality_report' => ['mortality_analysis', 'view', 'Animal deaths: rate by species, causes, age at death, and clusters worth a vet\'s attention.', ['type' => 'object', 'properties' => $farmP + ['from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'], 'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD']]], false,
                function ($u, $a) { $d = self::call('InsightController', 'mortality', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'from' => $a['from'] ?? null, 'to' => $a['to'] ?? null]); unset($d['by_month']); return self::tidy($d, 8); }],

            'upcoming_calendar' => ['calendar', 'view', 'What is due soon: reminders, harvests, planting, vaccinations, servicing, follow-ups, tasks (and invoices due for finance roles).', ['type' => 'object', 'properties' => $farmP + ['days' => ['type' => 'integer', 'description' => 'How many days ahead (default 14)']]], false,
                function ($u, $a) { $d = self::call('ExtraController', 'calendar', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'from' => date('Y-m-d', strtotime('-3 days')), 'to' => date('Y-m-d', strtotime('+' . max(1, min(60, (int)($a['days'] ?? 14))) . ' days'))]);
                    return self::slim($d ?: [], ['date', 'kind_label', 'title', 'detail', 'farm_name'], 30); }],

            'market_prices' => ['market_prices', 'list', 'Recent market prices per kg that were recorded for crops, by market.', ['type' => 'object', 'properties' => $farmP + ['crop' => ['type' => 'string']]], false,
                function ($u, $a) { $r = self::extra('market-prices', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'crop_name' => $a['crop'] ?? null]) ?: [];
                    return self::slim($r, ['crop_name', 'destination_name', 'price_per_kg', 'price_date'], 30); }],

            'team_performance' => ['labour_performance', 'view', 'How each worker is doing over the last 90 days: task completion, attendance and review ratings.', ['type' => 'object', 'properties' => $farmP], false,
                function ($u, $a) { $d = self::call('ExtraController', 'labourPerformance', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]);
                    return self::slim($d['employees'] ?? [], ['name', 'role', 'tasks_done', 'tasks_total', 'completion_pct', 'attendance_pct', 'avg_rating'], 25); }],

            // ── Money: only offered to finance roles, and only when the administrator allows finance data to be shared ──
            'finance_summary' => ['finance_transactions', 'summary', 'Income, expenses, profit, margin, cost per hectare and per kilogram, and return on investment for a period.',
                ['type' => 'object', 'properties' => $farmP + ['from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'], 'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD']]], true,
                function ($u, $a) { return self::tidy(self::call('FinanceController', 'getSummary', ['farm_id' => self::farmId($u, $a['farm'] ?? null), 'from' => $a['from'] ?? null, 'to' => $a['to'] ?? null]), 10); }],

            'money_position' => ['invoices', 'list', 'Overdue invoices, loans still owed and budgets that are close to or over their limit.', ['type' => 'object', 'properties' => $farmP], true,
                function ($u, $a) { $f = self::farmId($u, $a['farm'] ?? null); $out = [];
                    $inv = self::extra('invoices', ['farm_id' => $f]) ?: [];
                    $over = array_values(array_filter($inv, function ($r) { return $r['display_status'] === 'overdue'; }));
                    // The full count and total, so a shortened list is never mistaken for all of them
                    $out['overdue_count'] = count($over);
                    $out['overdue_total_balance'] = round(array_sum(array_map(function ($r) { return (float)$r['balance']; }, $over)), 2);
                    $out['overdue_invoices'] = self::slim($over, ['invoice_number', 'customer_name', 'due_date', 'balance'], 12);
                    if (RBAC::allows($u['role'], 'loans', 'list')) $out['active_loans'] = self::slim(array_values(array_filter(self::extra('loans', ['farm_id' => $f]) ?: [], function ($r) { return $r['status'] === 'active'; })), ['lender', 'purpose', 'outstanding', 'end_date'], 8);
                    if (RBAC::allows($u['role'], 'budgets', 'list')) $out['budgets_at_risk'] = self::slim(array_values(array_filter(self::extra('budgets', ['farm_id' => $f]) ?: [], function ($r) { return in_array($r['state'], ['Over budget', 'Close to limit'], true); })), ['name', 'category', 'amount', 'actual', 'pct_used', 'state'], 8);
                    return $out; }],

            'sales_orders' => ['sales_orders', 'list', 'Recent sales orders and how many are still unpaid or undelivered.', ['type' => 'object', 'properties' => $farmP], true,
                function ($u, $a) { $r = self::call('SalesController', 'listOrders', ['farm_id' => self::farmId($u, $a['farm'] ?? null)]) ?: [];
                    $open = array_values(array_filter($r, function ($x) { return $x['status'] === 'pending'; }));
                    return ['orders_total' => count($r), 'pending' => count($open), 'pending_orders' => self::slim($open, ['customer_name', 'crop_name', 'quantity_kg', 'total', 'order_date'], 10), 'latest' => self::slim($r, ['customer_name', 'crop_name', 'quantity_kg', 'total', 'status', 'order_date'], 8)]; }],

            // ── Codebase tools: only offered to admin / farm_owner ────────────
            'search_codebase' => ['codebase', 'search',
                'Search the system\'s PHP source files for a keyword and return matching lines with context. Use this to answer technical questions about how the system works: "how does form validation work", "where is JWT verified", "how are permissions checked", "what does the autopilot do". Give a short, specific keyword (e.g. "validate", "JWT", "RBAC::allows", "stockMovement").',
                ['type' => 'object', 'properties' => [
                    'keyword' => ['type' => 'string', 'description' => 'The term to search for in the source code, e.g. "validate", "sanitize", "jwt", "RBAC::allows"'],
                    'max_matches' => ['type' => 'integer', 'description' => 'Maximum results to return (default 8, max 12)'],
                ], 'required' => ['keyword']], false,
                function ($u, $a) {
                    $kw = trim((string)($a['keyword'] ?? ''));
                    if ($kw === '') throw new RuntimeException('A keyword is required.');
                    $max = max(1, min(12, (int)($a['max_matches'] ?? 8)));
                    $hits = CodebaseSearch::search($kw, $max);
                    if (!$hits) return ['found' => 0, 'note' => 'No source files contain "' . $kw . '". Try a shorter or different term.'];
                    return ['found' => count($hits), 'keyword' => $kw, 'matches' => $hits];
                }],

            'read_source_file' => ['codebase', 'search',
                'Read the contents of one PHP source file (or a named function / class inside it). Use this after search_codebase identifies the right file. Path is relative to api/, e.g. "controllers/AuthController.php" or "services/AssistantTools.php". Optionally pass a selector (function or class name) to get just that block.',
                ['type' => 'object', 'properties' => [
                    'path'     => ['type' => 'string', 'description' => 'Relative path inside api/, e.g. "controllers/CropController.php"'],
                    'selector' => ['type' => 'string', 'description' => 'Optional function or class name to extract, e.g. "createCrop" or "RBAC"'],
                ], 'required' => ['path']], false,
                function ($u, $a) {
                    $result = CodebaseSearch::read(trim((string)($a['path'] ?? '')), trim((string)($a['selector'] ?? '')));
                    if (isset($result['error'])) throw new RuntimeException($result['error']);
                    return $result;
                }],

            'list_source_files' => ['codebase', 'search',
                'List the PHP source files in the api/ folder (or a sub-folder). Useful to orient yourself before reading a file. Pass a sub-path like "controllers" or "services" to narrow it down.',
                ['type' => 'object', 'properties' => [
                    'path'      => ['type' => 'string', 'description' => 'Sub-folder to list, e.g. "controllers" or "services". Leave blank for the api/ root.'],
                    'recursive' => ['type' => 'boolean', 'description' => 'Set true to list all files recursively.'],
                ]], false,
                function ($u, $a) {
                    return CodebaseSearch::listFiles(trim((string)($a['path'] ?? '')), !empty($a['recursive']));
                }],
        ];
    }

    /** One crop, in depth (looked up by name inside the person's own farms). */
    private static function cropDetails(array $u, string $name, ?string $farm): array {
        $db = getDbConnection();
        $farmId = self::farmId($u, $farm);
        $st = $db->prepare("SELECT c.*, f.name AS field_name, f.size_hectares, f.farm_id, fm.name AS farm_name FROM crops c JOIN fields f ON f.id = c.field_id JOIN farms fm ON fm.id = f.farm_id
                            WHERE LOWER(c.crop_name) LIKE ? AND " . Scope::sql($u, 'f.farm_id') . ($farmId ? ' AND f.farm_id = ' . $farmId : '') . "
                            ORDER BY (c.status = 'growing') DESC, (c.status = 'planned') DESC, c.planting_date DESC LIMIT 4");
        $st->execute(['%' . strtolower($name) . '%']);
        $crops = $st->fetchAll();
        if (!$crops) throw new RuntimeException("No crop matching \"{$name}\" was found on this user's farms.");
        $out = [];
        foreach ($crops as $c) {
            $id = (int)$c['id'];
            $item = ['crop' => self::slim([$c], ['crop_name', 'variety', 'status', 'field_name', 'farm_name', 'size_hectares', 'area_ha', 'planting_date', 'expected_harvest_date', 'actual_harvest_date', 'yield_kg'], 1)[0]];
            if (!empty($c['planting_date']) && !empty($c['expected_harvest_date']) && $c['status'] === 'growing') {
                $tot = max(1, (strtotime($c['expected_harvest_date']) - strtotime($c['planting_date'])) / 86400); $done = (time() - strtotime($c['planting_date'])) / 86400;
                $item['growth_progress_pct'] = (int)round(max(0, min(100, $done / $tot * 100))); $item['days_to_expected_harvest'] = (int)floor((strtotime($c['expected_harvest_date']) - time()) / 86400);
            }
            $a = $db->prepare('SELECT type, date, notes FROM crop_activities WHERE crop_id = ? ORDER BY date DESC, id DESC LIMIT 8'); $a->execute([$id]); $item['recent_activities'] = $a->fetchAll();
            $h = $db->prepare('SELECT harvest_date, quantity_kg, grade, losses_kg FROM harvests WHERE crop_id = ? ORDER BY harvest_date DESC LIMIT 6'); $h->execute([$id]); $item['harvests'] = $h->fetchAll();
            $p = $db->prepare('SELECT name, type, severity, date, resolved, treatment_type FROM pest_disease_reports WHERE field_id = ? AND date >= ? ORDER BY date DESC LIMIT 6'); $p->execute([$c['field_id'], $c['planting_date'] ?: date('Y-m-d', strtotime('-1 year'))]); $item['pest_reports_on_field'] = $p->fetchAll();
            if (RBAC::allows($u['role'], 'scouting_observations', 'list')) { $s = $db->prepare('SELECT scout_date, finding, plants_affected, plants_checked, severity, action FROM scouting_observations WHERE field_id = ? ORDER BY scout_date DESC, id DESC LIMIT 6'); $s->execute([$c['field_id']]); $item['scouting'] = $s->fetchAll(); }
            if (RBAC::allows($u['role'], 'crop_measurements', 'list')) { $m = $db->prepare('SELECT measure_date, height_cm, leaf_count, canopy_pct FROM crop_measurements WHERE crop_id = ? ORDER BY measure_date DESC LIMIT 4'); $m->execute([$id]); $item['growth_measurements'] = $m->fetchAll(); }
            try { $item['yield_prediction'] = self::tidy(self::call('CropController', 'getPrediction', [], [$id]), 6); } catch (Throwable $e) {}
            $out[] = $item;
        }
        return ['matches' => $out];
    }

    // ── Offered to a person, executed for a person ───────────────────────────

    /** Tools this person's role may use (and that the administrator has not switched off). */
    public static function forUser(array $u): array {
        $set = self::settings(); $out = [];
        foreach (self::all() as $name => $t) {
            if (!RBAC::allows($u['role'], $t[0], $t[1])) continue;
            if ($t[4] && !(int)$set['ai_share_finance']) continue;
            $out[$name] = $t;
        }
        return $out;
    }

    /** Gemini function declarations for the tools above. */
    public static function declarations(array $u, bool $withActions = true): array {
        $decl = [];
        foreach (self::forUser($u) as $name => $t) {
            if (!$withActions && strpos($name, 'propose_') === 0) continue;
            $params = $t[3];
            if (isset($params['properties']) && $params['properties'] instanceof stdClass) { $params = ['type' => 'object', 'properties' => new stdClass()]; }
            $decl[] = ['name' => $name, 'description' => $t[2], 'parameters' => $params];
        }
        return [['functionDeclarations' => $decl]];
    }

    /** Run one tool for one person: role check again, trim, cap the size. Returns ['ok'=>bool, 'data'|'error'=>...]. */
    public static function run(string $name, array $u, array $args): array {
        $tools = self::forUser($u);
        if (!isset($tools[$name])) {
            if (self::$trace !== null) self::$trace[] = ['tool' => $name, 'args' => $args, 'ok' => false, 'json' => 'not offered to this role'];
            return ['ok' => false, 'error' => 'That information is not available to this user\'s role.'];
        }
        try {
            $data = call_user_func($tools[$name][5], $u, $args);
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (strlen($json) > 14000) { $data = self::tidy($data, 5); $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); }
            if (strlen($json) > 14000) $data = ['_note' => 'The result was too large to show; ask a narrower question.'];
            if (self::$trace !== null) self::$trace[] = ['tool' => $name, 'args' => $args, 'ok' => true, 'json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)];
            return ['ok' => true, 'data' => $data];
        } catch (Throwable $e) {
            if (self::$trace !== null) self::$trace[] = ['tool' => $name, 'args' => $args, 'ok' => false, 'json' => $e->getMessage()];
            return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** A short human label for the "based on" chips under an answer. */
    public static function label(string $name): string {
        static $l = ['farm_overview' => 'Farm overview', 'list_crops' => 'Crops', 'crop_details' => 'Crop records', 'weather_outlook' => 'Weather', 'rule_based_advice' => 'Advice rules', 'inventory_status' => 'Inventory',
                     'livestock_overview' => 'Livestock', 'animal_health' => 'Animal health', 'pests_and_scouting' => 'Pests and scouting', 'my_tasks' => 'Your tasks', 'team_tasks' => 'Team tasks',
                     'equipment_status' => 'Equipment', 'harvest_outlook' => 'Harvests', 'yield_vs_expected' => 'Yield history', 'crop_history' => 'Crop cycles', 'harvest_forecast' => 'Harvest forecast', 'suggest_crops' => 'Crop fit analysis',
                     'mortality_report' => 'Mortality records', 'upcoming_calendar' => 'Calendar', 'market_prices' => 'Market prices', 'team_performance' => 'Team performance', 'finance_summary' => 'Finance',
                     'money_position' => 'Invoices, loans and budgets', 'sales_orders' => 'Sales', 'what_if' => 'What-if scenario'];
        return $l[$name] ?? $name;
    }
}
