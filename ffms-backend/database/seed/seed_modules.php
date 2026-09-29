<?php
/**
 * FFMS sample data for the modules added in migration v7
 * (invoices, loans, budgets, quotations, contracts, markets, machinery, feed, reviews, planning ...).
 *
 *   php database/seed/seed_modules.php            write the sample data
 *   php database/seed/seed_modules.php --dry      run everything, then roll back (writes nothing, shows counts)
 *   php database/seed/seed_modules.php --remove   delete exactly the rows this script added (manifest_modules.json)
 *
 * It builds on the one-year data set (seed_year.php): invoices come from the real sales orders, dispatches from
 * delivered orders, market prices follow the crops each farm grows, reminders point at the crops and fields that
 * exist. Nothing you created is edited or deleted. Names of people and companies are invented; prices, costs
 * and rates are realistic Zambian-kwacha approximations, not quotes.
 *
 * Remove this data BEFORE removing the one-year data set (this data refers to its customers, suppliers and sales).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
set_time_limit(0);
require_once __DIR__ . '/../../api/db.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../../api/advisor_core/CropKnowledge.php';

$mode = $argv[1] ?? '';
$db = getDbConnection();
$manifestFile = __DIR__ . '/manifest_modules.json';

// ── Remove ──────────────────────────────────────────────────────────────────
if ($mode === '--remove') {
    if (!is_file($manifestFile)) { echo "Nothing to remove (no manifest).\n"; exit(0); }
    $m = json_decode(file_get_contents($manifestFile), true);
    $order = ['quality_checks', 'harvest_plans', 'scouting_observations', 'animal_treatments', 'animal_events', 'seedling_batches', 'seed_lots', 'message_outbox', 'crop_measurements', 'soil_tests', 'reminders', 'postharvest_records', 'land_use_plans', 'employee_reviews', 'livestock_production',
              'feed_logs', 'pump_readings', 'equipment_faults', 'equipment_allocations', 'equipment_assets', 'dispatches', 'contracts', 'market_prices',
              'market_destinations', 'inventory_costs', 'quotations', 'budgets', 'loan_repayments', 'loans', 'invoice_payments', 'invoices'];
    foreach ($order as $t) {
        if (empty($m[$t])) continue;
        foreach (array_chunk($m[$t], 500) as $chunk) $db->exec("DELETE FROM `$t` WHERE id IN (" . implode(',', array_map('intval', $chunk)) . ')');
        echo str_pad($t, 24) . count($m[$t]) . " removed\n";
    }
    if (!empty($m['crop_areas'])) { $db->exec('UPDATE crops SET area_ha = NULL WHERE id IN (' . implode(',', array_map('intval', $m['crop_areas'])) . ')'); echo str_pad('crop areas (reset)', 24) . count($m['crop_areas']) . "\n"; }
    foreach ($m['animal_status'] ?? [] as $aid => $old) $db->prepare('UPDATE animals SET status = ? WHERE id = ?')->execute([$old, $aid]);
    if (!empty($m['animal_status'])) echo str_pad('animals (restored)', 24) . count($m['animal_status']) . "\n";
    foreach ($m['harvest_grades'] ?? [] as $hid => $old) $db->prepare('UPDATE harvests SET grade = ? WHERE id = ?')->execute([$old, $hid]);
    if (!empty($m['harvest_grades'])) echo str_pad('harvest grades (reset)', 24) . count($m['harvest_grades']) . "\n";
    if (!empty($m['cost_type_ids'])) {
        foreach (array_chunk($m['cost_type_ids'], 500) as $chunk) $db->exec('UPDATE finance_transactions SET cost_type = NULL WHERE id IN (' . implode(',', array_map('intval', $chunk)) . ')');
        echo str_pad('cost types (reset)', 24) . count($m['cost_type_ids']) . "\n";
    }
    @unlink($manifestFile);
    echo "Module sample data removed.\n";
    exit(0);
}
if ($mode !== '--dry' && is_file($manifestFile)) { fwrite(STDERR, "Module sample data is already installed. Run with --remove first.\n"); exit(1); }

mt_srand(20260921);
$s = new Seeder($db);
$T = '2026-09-20';                                   // "today" of the one-year data set
$ADMIN = 1; $MGR = 14; $ACCT = 15; $WORK = 48; $AGRO = 83; $OWNER = 84;
$F1 = 4; $F2 = 14;

/** First value of a one-column query, or $default. */
function one(Seeder $s, string $sql, array $p = [], $default = null) { $r = $s->q($sql, $p); return $r ? array_values($r[0])[0] : $default; }

$db->beginTransaction();
try {

// ── Look-ups ─────────────────────────────────────────────────────────────────
$customers = []; foreach ($s->q('SELECT id, farm_id, name, type FROM customers') as $r) $customers[$r['farm_id']][$r['name']] = $r;
$suppliers = []; foreach ($s->q('SELECT id, farm_id, name FROM suppliers') as $r) $suppliers[$r['farm_id']][$r['name']] = (int)$r['id'];
$equip = [];     foreach ($s->q('SELECT id, farm_id, name, type, purchase_date FROM equipment') as $r) $equip[(int)$r['id']] = $r;
$fields = [];    foreach ($s->q('SELECT id, farm_id, name, size_hectares FROM fields') as $r) $fields[(int)$r['id']] = $r;
$employees = []; foreach ($s->q('SELECT id, farm_id, name, role FROM employees ORDER BY id') as $r) $employees[(int)$r['farm_id']][] = $r;
function empLike(array $employees, int $farm, string $like, int $fallbackIndex = 0): ?int {
    foreach ($employees[$farm] ?? [] as $e) if (stripos($e['name'] . ' ' . $e['role'], $like) !== false) return (int)$e['id'];
    return isset($employees[$farm][$fallbackIndex]) ? (int)$employees[$farm][$fallbackIndex]['id'] : null;
}
$cust = function (int $farm, string $like) use ($customers): ?int { foreach ($customers[$farm] ?? [] as $n => $r) if (stripos($n, $like) !== false) return (int)$r['id']; return null; };
$supp = function (int $farm, string $like) use ($suppliers): ?int { foreach ($suppliers[$farm] ?? [] as $n => $id) if (stripos($n, $like) !== false) return $id; return null; };
if (!$equip || !$fields) throw new RuntimeException('Run seed_year.php first: there are no farms data (equipment / fields) to attach the module data to.');

// ── 1. Cost types on the existing expenses (so budgets have something to match) ──
$ids = [];
foreach ($s->q("SELECT id, category, description FROM finance_transactions WHERE type = 'expense' AND cost_type IS NULL") as $r) {
    $d = strtolower((string)$r['description']); $c = $r['category'];
    if ($c === 'procurement') $t = preg_match('/diesel|fuel|petrol/', $d) ? 'fuel' : 'input';
    elseif ($c === 'labour' || $c === 'labour_casual') $t = 'labour';
    elseif ($c === 'repairs') $t = 'equipment';
    elseif ($c === 'Pest & Disease Control') $t = 'input';
    elseif ($c === 'veterinary' || $c === 'transport') $t = 'production';
    else $t = 'other';
    $db->prepare('UPDATE finance_transactions SET cost_type = ? WHERE id = ?')->execute([$t, $r['id']]);
    $ids[] = (int)$r['id'];
}
$s->manifest['cost_type_ids'] = $ids;
$s->stats['cost types set'] = count($ids);

// ── 2. Stock costs (from the latest real purchase price of each item) ────────
foreach ($s->q('SELECT id, farm_id, item_name, category FROM inventory_items') as $it) {
    $c = one($s, "SELECT unit_cost FROM purchase_orders WHERE farm_id = ? AND item_description LIKE ? ORDER BY order_date DESC, id DESC LIMIT 1", [$it['farm_id'], $it['item_name'] . ' (%'], null);
    if ($c === null) $c = ['seed' => 45, 'fertilizer' => 22, 'chemical' => 180, 'feed' => 9, 'veterinary' => 95, 'fuel' => 27, 'tool' => 150][$it['category']] ?? 20;
    $s->insert('inventory_costs', ['farm_id' => $it['farm_id'], 'item_id' => $it['id'], 'unit_cost' => money((float)$c)]);
}

// ── 3. Machinery: value, allocation, faults, pump readings ───────────────────
$assets = [ // name fragment => [cost, salvage %, life years]
    'Massey' => [420000, .15, 15], 'John Deere' => [690000, .15, 15], 'Disc plough' => [65000, .10, 12], 'Boom sprayer' => [85000, .10, 8],
    'sheller' => [48000, .10, 10], 'double cab' => [480000, .20, 10], 'Borehole pump' => [72000, .10, 8], 'River intake' => [38000, .10, 8],
    'Ford' => [260000, .15, 15], 'Knapsack' => [9000, .0, 5], 'Solar' => [145000, .10, 10], 'single cab' => [210000, .20, 10],
];
foreach ($equip as $e) {
    foreach ($assets as $frag => [$cost, $salv, $life]) if (stripos($e['name'], $frag) !== false) {
        $s->insert('equipment_assets', ['farm_id' => $e['farm_id'], 'equipment_id' => $e['id'], 'purchase_cost' => $cost, 'salvage_value' => round($cost * $salv), 'useful_life_years' => $life]);
        break;
    }
}
$eq = function (string $frag) use ($equip): ?int { foreach ($equip as $e) if (stripos($e['name'], $frag) !== false) return (int)$e['id']; return null; };
$fld = function (string $frag) use ($fields): ?int { foreach ($fields as $f) if (stripos($f['name'], $frag) !== false) return (int)$f['id']; return null; };

$operator1 = empLike($employees, $F1, 'operator', 10); $super1 = empLike($employees, $F1, 'Kelvin', 10); $super2 = empLike($employees, $F1, 'Mwansa', 11);
$operator2 = empLike($employees, $F2, 'operator', 0);
$alloc = [
    [$F1, 'Massey', 'Maize Block A', $operator1, '2025-11-05', '2025-11-20', 'Ploughing for the maize crop'],
    [$F1, 'John Deere', 'Groundnut', $operator1, '2026-02-10', '2026-02-25', 'Ridging groundnut block'],
    [$F1, 'Boom sprayer', 'Horticulture', $super2, '2026-03-01', '2026-03-14', 'Cabbage spray programme'],
    [$F1, 'Massey', 'Tomato Field', $operator1, '2026-09-01', null, 'Land preparation for the new tomato crop'],
    [$F1, 'John Deere', 'Maize Block A', $operator1, '2026-08-20', null, 'Ripping and ploughing ahead of the rains'],
    [$F1, 'Disc plough', 'Maize Block A', null, '2026-08-20', null, 'Pulled by the John Deere'],
    [$F1, 'Boom sprayer', 'Tomato Field', $super2, '2026-09-14', null, 'Blight spray on the new transplants'],
    [$F1, 'double cab', null, $super1, '2026-01-01', null, 'Supervisor vehicle'],
    [$F1, 'Borehole pump', 'Horticulture', null, '2025-09-20', null, 'Drip irrigation supply'],
    [$F2, 'Ford', 'Lilayi Maize', $operator2, '2025-11-08', '2025-11-22', 'Ploughing for maize'],
    [$F2, 'Ford', 'Paddock North', $operator2, '2026-09-10', null, 'Fertiliser spreading on the Napier grass'],
    [$F2, 'Knapsack', 'Home Plot', null, '2026-06-05', null, 'Rape and tomato spraying'],
];
foreach ($alloc as [$farm, $frag, $fragField, $emp, $from, $to, $why]) {
    $e = $eq($frag); if (!$e || $equip[$e]['farm_id'] != $farm) continue;
    $s->insert('equipment_allocations', ['farm_id' => $farm, 'equipment_id' => $e, 'field_id' => $fragField ? $fld($fragField) : null, 'employee_id' => $emp,
        'from_date' => $from, 'to_date' => $to, 'purpose' => $why, 'created_by' => $MGR]);
}

$faults = [ // farm, equipment, date reported, severity, text, resolved date or null, reporter
    [$F1, 'River intake', '2026-09-17', 'high', 'Flow dropped by about a third; suspect a blocked intake screen', null, $WORK],
    [$F1, 'double cab', '2026-09-15', 'medium', 'Rear brake pads are worn and the pedal feels soft', null, $MGR],
    [$F1, 'sheller', '2026-09-18', 'low', 'Drive belt slipping under a full load', null, $WORK],
    [$F1, 'Massey', '2026-07-02', 'high', 'Hydraulic oil leaking at the lift arm', '2026-07-09', $WORK],
    [$F1, 'Boom sprayer', '2026-08-12', 'medium', 'Two nozzles blocked, uneven spray pattern', '2026-08-14', $WORK],
    [$F1, 'Borehole pump', '2026-06-10', 'low', 'Trips out under load in the afternoon heat', '2026-06-13', $WORK],
    [$F1, 'John Deere', '2026-05-21', 'medium', 'Coolant temperature warning light on', '2026-05-24', $MGR],
    [$F2, 'Ford', '2026-09-19', 'high', 'Clutch slipping when pulling the loaded trailer', null, $WORK],
    [$F2, 'Knapsack', '2026-09-08', 'medium', 'Two of the six sprayers leak at the trigger', null, $WORK],
    [$F2, 'Solar', '2026-07-22', 'low', 'Low output on cloudy days', '2026-07-30', $MGR],
    [$F2, 'Ford', '2026-04-03', 'low', 'Battery flat overnight', '2026-04-04', $WORK],
];
foreach ($faults as [$farm, $frag, $when, $sev, $txt, $res, $by]) {
    $e = $eq($frag); if (!$e || $equip[$e]['farm_id'] != $farm) continue;
    $s->insert('equipment_faults', ['farm_id' => $farm, 'equipment_id' => $e, 'reported_date' => $when, 'severity' => $sev, 'description' => $txt,
        'status' => $res ? 'resolved' : 'open', 'resolved_date' => $res, 'reported_by' => $by]);
}

// Weekly pump readings for the last 20 weeks; the river pump loses flow over the last six weeks
foreach ([['River intake', 620, 3.4, $F1], ['Borehole pump', 410, 4.6, $F1], ['Solar borehole', 190, 2.8, $F2]] as [$frag, $flow0, $bar0, $farm]) {
    $e = $eq($frag); if (!$e) continue;
    $hours = rnd(3000, 5200);
    for ($w = 20; $w >= 0; $w--) {
        $d = dplus($T, -7 * $w - rint(0, 2));
        $decline = ($frag === 'River intake' && $w <= 6) ? (7 - $w) * 0.05 : 0;
        $hours += rnd(18, 34);
        $cloud = ($frag === 'Solar borehole') ? rnd(0.85, 1.05) : 1;
        $s->insert('pump_readings', ['farm_id' => $farm, 'equipment_id' => $e, 'reading_date' => $d,
            'flow_lpm' => round($flow0 * (1 - $decline) * rnd(0.96, 1.03) * $cloud, 1), 'pressure_bar' => round($bar0 * (1 - $decline * 0.8) * rnd(0.97, 1.03), 2),
            'hours_run' => round($hours, 1), 'notes' => ($decline > 0.2 ? 'Flow well below normal, check the intake screen' : null), 'created_by' => $WORK]);
    }
}

// ── 4. Markets, prices, contracts ────────────────────────────────────────────
$dest = [];
$destRows = [
    [$F1, 'Soweto Market, Lusaka', 'local_market', 'Soweto Market, Lusaka', 38, 0.45], [$F1, 'Freshmarket Wholesale, Lusaka', 'wholesaler', 'Lusaka industrial area', 35, 0.40],
    [$F1, 'Zambezi Milling (grain intake)', 'processor', 'Lusaka, Makeni', 30, 0.30], [$F1, 'Ndola Oilseed Processors', 'processor', 'Ndola', 320, 0.90],
    [$F1, 'Chirundu border buyers', 'export', 'Chirundu, Zimbabwe border', 130, 0.70],
    [$F2, 'Kafue Fresh Produce', 'wholesaler', 'Kafue town', 28, 0.35], [$F2, 'Lilayi roadside market', 'local_market', 'Great East Road, Lilayi', 2, 0.10],
    [$F2, 'Lilayi Butchery', 'retailer', 'Lilayi', 5, 0.15],
];
foreach ($destRows as [$farm, $name, $type, $loc, $km, $tc]) {
    $dest[$farm][$name] = $s->insert('market_destinations', ['farm_id' => $farm, 'name' => $name, 'type' => $type, 'location' => $loc, 'distance_km' => $km, 'transport_cost_per_kg' => $tc, 'notes' => null]);
}
$d1 = function (int $farm, string $frag) use ($dest): ?int { foreach ($dest[$farm] ?? [] as $n => $id) if (stripos($n, $frag) !== false) return $id; return null; };

// Prices per kg, with the seasonal shape of each crop (dry-season vegetables cost more, grain is cheapest just after harvest)
$base = ['Tomatoes' => [9.5, [1.20, 1.15, 1.05, .85, .75, .80, .95, 1.10, 1.25, 1.30, 1.10, 1.05]], 'Maize' => [5.4, [1.10, 1.15, 1.10, 1.00, .90, .85, .85, .90, .95, 1.00, 1.05, 1.10]],
         'Soya beans' => [10.4, [1.00, 1.02, 1.00, .96, .95, .95, .98, 1.00, 1.03, 1.05, 1.05, 1.03]], 'Groundnuts' => [18, [1.05, 1.05, 1.00, .95, .92, .95, 1.00, 1.05, 1.08, 1.10, 1.08, 1.05]],
         'Cabbage' => [4.6, [1.05, 1.00, .90, .85, .90, 1.00, 1.10, 1.15, 1.10, 1.05, 1.00, 1.00]], 'Onions' => [11, [1.10, 1.05, .95, .85, .80, .85, .95, 1.10, 1.20, 1.25, 1.20, 1.15]],
         'Rape' => [5.8, [.95, .95, .95, 1.00, 1.05, 1.10, 1.10, 1.05, 1.00, .95, .95, .95]]];
$sold = [$F1 => ['Tomatoes' => ['Soweto', 'Freshmarket'], 'Maize' => ['Zambezi'], 'Soya beans' => ['Ndola'], 'Groundnuts' => ['Ndola'], 'Cabbage' => ['Soweto', 'Freshmarket'], 'Onions' => ['Freshmarket', 'Chirundu']],
         $F2 => ['Tomatoes' => ['Kafue', 'roadside'], 'Rape' => ['roadside', 'Kafue'], 'Maize' => ['roadside']]];
$sources = ['Market visit', 'Buyer quote', 'Phone call to a trader', 'Market visit'];
foreach ($sold as $farm => $crops) foreach ($crops as $crop => $places) foreach ($places as $pi => $place) {
    [$b, $shape] = $base[$crop];
    for ($m = 7; $m >= 0; $m--) {
        $d = dplus($T, -30 * $m - rint(0, 8)); $month = (int)date('n', strtotime($d)) - 1;
        $price = $b * $shape[$month] * ($pi ? 0.96 : 1.0) * rnd(0.95, 1.06) * (1 + 0.06 * (7 - $m) / 7);   // slow rise over the year
        $s->insert('market_prices', ['farm_id' => $farm, 'crop_name' => $crop, 'destination_id' => $d1($farm, $place), 'price_per_kg' => money($price), 'price_date' => $d, 'source' => pick($sources), 'created_by' => $ACCT]);
    }
}

$C = [];
$contractRows = [
    ['k_tom', $F1, 'buyer', 'Weekly tomatoes for Kabwata Fresh Foods', $cust($F1, 'Kabwata'), null, 'Tomatoes', 52000, 9.50, '2026-01-01', '2026-12-31', 'active', 'Delivered weekly on Tuesdays, Grade A and B only. Payment within 14 days of invoice. Price reviewed each quarter.'],
    ['k_maize', $F1, 'buyer', 'Maize offtake, Zambezi Milling', $cust($F1, 'Zambezi'), null, 'Maize', 150000, 5.80, '2026-03-01', '2026-09-30', 'active', 'Moisture at or below 12.5%. Delivered to the mill in 30 t loads. Payment within 21 days.'],
    ['k_gnuts', $F1, 'buyer', 'Groundnut offtake, Ndola Oilseed', $cust($F1, 'Ndola'), null, 'Groundnuts', 20000, 18.50, '2026-01-15', '2026-09-01', 'completed', 'Shelled, aflatoxin-tested. Fully delivered and paid.'],
    ['k_fert', $F1, 'supplier', 'Seasonal fertiliser supply, Agri-Input', null, $supp($F1, 'Agri-Input'), 'Fertiliser', null, null, '2026-01-01', '2027-03-31', 'active', 'Volume discount of 4% above 100 bags per order. Delivery to the farm within 5 working days.'],
    ['k_soya', $F1, 'contract_farming', 'Contracted soya, Ndola Oilseed', $cust($F1, 'Ndola'), null, 'Soya beans', 30000, 11.20, '2026-11-01', '2027-04-30', 'draft', 'Buyer supplies certified seed on credit, deducted from the first delivery. Not yet signed.'],
    ['k_but', $F2, 'buyer', 'Beef supply, Lilayi Butchery', $cust($F2, 'Lilayi Butchery'), null, 'Beef (carcass weight)', 4000, 62.00, '2026-04-01', '2027-03-31', 'active', 'Two animals a month, collected from the farm. Payment on collection.'],
    ['k_milk', $F2, 'buyer', 'Milk to Kafue Fresh Produce', $cust($F2, 'Kafue Fresh'), null, 'Milk (litres)', 30000, 7.50, '2026-05-01', '2027-04-30', 'active', 'Collected each morning in a cooled tank. Price per litre, butterfat 3.5% or above.'],
];
foreach ($contractRows as [$key, $farm, $type, $title, $cid, $sid, $crop, $qty, $price, $from, $to, $status, $terms]) {
    $C[$key] = $s->insert('contracts', ['farm_id' => $farm, 'contract_type' => $type, 'title' => $title, 'customer_id' => $cid, 'supplier_id' => $sid, 'crop_name' => $crop, 'quantity_kg' => $qty,
        'price_per_kg' => $price, 'start_date' => $from, 'end_date' => $to, 'terms' => $terms, 'status' => $status, 'created_by' => $OWNER]);
}

// ── 5. Invoices and payments, from the real sales orders ─────────────────────
$invNo = [];
foreach ([$F1, $F2] as $f) $invNo[$f] = (int)one($s, 'SELECT COUNT(*) FROM invoices WHERE farm_id = ?', [$f], 0);
$orders = $s->q("SELECT so.*, cu.name AS cname, cu.type AS ctype FROM sales_orders so JOIN customers cu ON cu.id = so.customer_id WHERE so.order_date >= '2026-03-01' ORDER BY so.order_date, so.id");
$methods = ['bank', 'bank', 'bank', 'bank', 'mobile_money', 'mobile_money', 'mobile_money', 'cash', 'cash', 'cheque'];
$n = 0; $first = true; $pendingSeen = 0; $pendingTotal = count(array_filter($orders, function ($o) { return $o['status'] === 'pending'; }));
foreach ($orders as $o) {
    $n++;
    $farm = (int)$o['farm_id']; $amount = money((float)($o['total'] ?: $o['quantity_kg'] * $o['unit_price']));
    if ($amount <= 0) continue;
    $issue = $o['order_date']; $due = dplus($issue, $o['ctype'] === 'business' ? 14 : 7);
    $number = 'INV-2026-' . str_pad((string)++$invNo[$farm], 4, '0', STR_PAD_LEFT);
    $status = 'sent'; $payments = [];
    if ($first) { $status = 'void'; $first = false; }                                             // one cancelled invoice
    elseif ($o['status'] === 'pending') { $pendingSeen++; $status = ($pendingSeen === $pendingTotal) ? 'draft' : 'sent'; }
    elseif (ddiff($issue, $T) >= 12) {
        $unpaid = ($issue >= '2026-06-01' && $issue <= '2026-08-25' && $n % 9 === 0);             // a few old invoices nobody has paid
        $partial = (!$unpaid && $issue >= '2026-07-01' && $n % 13 === 0);
        if ($partial) $payments[] = [dplus($issue, rint(6, 20)), money($amount * 0.5)];
        elseif (!$unpaid) {
            $day = min(dplus($issue, rint(2, 24)), dplus($T, -1));
            if (chance(0.3)) { $first_part = money($amount * 0.6); $payments[] = [$day, $first_part]; $payments[] = [min(dplus($day, rint(5, 15)), dplus($T, -1)), money($amount - $first_part)]; }
            else $payments[] = [$day, $amount];
        }
    }
    $paid = array_sum(array_column($payments, 1));
    if ($status === 'sent' && $paid > 0) $status = ($paid + 0.005 >= $amount) ? 'paid' : 'partial';
    $inv = $s->insert('invoices', ['farm_id' => $farm, 'customer_id' => $o['customer_id'], 'sales_order_id' => $o['id'], 'invoice_number' => $number, 'issue_date' => $issue, 'due_date' => $due,
        'amount' => $amount, 'status' => $status, 'notes' => $status === 'void' ? 'Cancelled: order re-issued with corrected quantity' : null, 'created_by' => $ACCT]);
    foreach ($payments as [$pd, $pa]) {
        $meth = pick($methods);
        $s->insert('invoice_payments', ['farm_id' => $farm, 'invoice_id' => $inv, 'amount' => $pa, 'paid_date' => $pd, 'method' => $meth,
            'reference' => $meth === 'cash' ? null : ($meth === 'cheque' ? 'CHQ' . rint(100200, 199999) : 'TXN' . rint(1000000, 9999999)), 'created_by' => $ACCT]);
    }
}

// ── 6. Loans and repayments ──────────────────────────────────────────────────
function loanDue(float $p, float $r, int $m): float { return $p + $p * $r / 100 * $m / 12; }
$loans = [
    [$F1, 'Zanaco Agri Finance', 'John Deere 5090E tractor purchase', 350000, 16, 36, '2025-10-01', 'active', 11],
    [$F1, 'Agri-Input Suppliers credit', 'Seed and fertiliser on credit for the season', 60000, 12, 12, '2025-10-15', 'active', 10],
    [$F1, 'Constituency Development Fund', 'Borehole and drip line extension', 40000, 0, 12, '2025-01-10', 'paid_off', 12],
    [$F2, 'Lilayi Farmers Co-op', 'Bridging loan for feed', 45000, 20, 6, '2026-06-01', 'active', 4],
    [$F2, 'Livestock restocking fund', 'Restocking goats', 25000, 15, 12, '2025-09-25', 'defaulted', 3],
];
foreach ($loans as [$farm, $lender, $why, $principal, $rate, $term, $start, $status, $paidCount]) {
    $id = $s->insert('loans', ['farm_id' => $farm, 'lender' => $lender, 'purpose' => $why, 'principal' => $principal, 'interest_rate_pct' => $rate, 'term_months' => $term, 'start_date' => $start, 'status' => $status, 'created_by' => $ACCT]);
    $inst = money(loanDue($principal, $rate, $term) / $term);
    for ($i = 1; $i <= $paidCount; $i++) {
        $d = date('Y-m-d', strtotime("$start +$i month"));
        if ($d > $T) break;
        $s->insert('loan_repayments', ['farm_id' => $farm, 'loan_id' => $id, 'amount' => $inst, 'paid_date' => $d, 'notes' => $i === 1 ? 'First instalment' : null, 'created_by' => $ACCT]);
    }
}

// ── 7. Budgets (actual spending comes from the real Finance entries) ─────────
$actual = function (int $farm, string $type, ?string $cat, string $from, string $to) use ($s): float {
    return (float)one($s, "SELECT COALESCE(SUM(f.amount), 0) FROM finance_transactions f WHERE f.farm_id = ? AND f.type = ? AND f.date BETWEEN ? AND ? AND (? IS NULL OR f.category = ? OR f.cost_type = ?)", [$farm, $type, $from, $to, $cat, $cat, $cat], 0);
};
$budgets = [ // farm, name, category, type, from, to, factor (budget = actual x factor, so some are on track, close to the limit or over)
    [$F1, 'Fuel, 2026', 'fuel', 'expense', '2026-01-01', '2026-12-31', 1.35, 30000],
    [$F1, 'Labour, third quarter', 'labour', 'expense', '2026-07-01', '2026-09-30', 1.07, 90000],
    [$F1, 'Inputs, third quarter', 'input', 'expense', '2026-07-01', '2026-09-30', 0.86, 60000],
    [$F1, 'Repairs and equipment, 2026', 'equipment', 'expense', '2026-01-01', '2026-12-31', 1.6, 50000],
    [$F1, 'Sales target, second half of 2026', null, 'income', '2026-07-01', '2026-12-31', 1.35, 400000],
    [$F2, 'Labour, third quarter', 'labour', 'expense', '2026-07-01', '2026-09-30', 1.25, 30000],
    [$F2, 'Inputs, third quarter', 'input', 'expense', '2026-07-01', '2026-09-30', 1.04, 20000],
    [$F2, 'Sales target, second half of 2026', null, 'income', '2026-07-01', '2026-12-31', 1.3, 120000],
];
foreach ($budgets as [$farm, $name, $cat, $type, $from, $to, $factor, $fallback]) {
    $a = $actual($farm, $type, $cat, $from, $to);
    $s->insert('budgets', ['farm_id' => $farm, 'name' => $name, 'category' => $cat, 'type' => $type, 'period_start' => $from, 'period_end' => $to,
        'amount' => round($a > 0 ? $a * $factor : $fallback, -2), 'notes' => null, 'created_by' => $OWNER]);
}

// ── 8. Quotations ────────────────────────────────────────────────────────────
$poOf = function (int $farm, ?int $supplier, string $like) use ($s): ?int { return $supplier ? (($v = one($s, 'SELECT id FROM purchase_orders WHERE farm_id = ? AND supplier_id = ? AND item_description LIKE ? ORDER BY id DESC LIMIT 1', [$farm, $supplier, $like], null)) ? (int)$v : null) : null; };
$quotes = [ // farm, supplier, item, qty, price, valid until, status, notes
    [$F1, $supp($F1, 'Agri-Input'), 'Compound D fertiliser, 50 kg bags', 200, 1180, dplus($T, 9), 'received', 'Delivery included within 30 km'],
    [$F1, $supp($F1, 'Kafue Agro'), 'Compound D fertiliser, 50 kg bags', 200, 1225, dplus($T, 6), 'received', 'Delivery K40 per bag'],
    [$F1, $supp($F1, 'Great East'), 'Compound D fertiliser, 50 kg bags', 200, 0, null, 'requested', 'Asked on Friday, quote promised for Monday'],
    [$F1, $supp($F1, 'Irrigation'), 'Drip tape 16 mm, 2,000 m roll', 6, 3850, dplus($T, 14), 'received', 'Includes 12 connectors per roll'],
    [$F1, $supp($F1, 'Agri-Input'), 'Drip tape 16 mm, 2,000 m roll', 6, 4300, dplus($T, 14), 'rejected', 'More expensive and thinner wall'],
    [$F1, $supp($F1, 'Great East'), 'Clutch kit for the Massey Ferguson 375', 1, 8900, dplus($T, 4), 'received', 'Fitted at their workshop for K1,200 extra'],
    [$F1, $supp($F1, 'Fuel Depot'), 'Diesel, bulk delivery 10,000 litres', 10000, 27.4, dplus($T, 3), 'received', 'Price fixed for the week'],
    [$F1, $supp($F1, 'Agri-Input'), 'Maize seed, 25 kg bags', 60, 1250, dplus($T, -20), 'accepted', 'Accepted and ordered in August'],
    [$F2, $supp($F2, 'Vet & Feed'), 'Dairy meal, 50 kg bags', 100, 385, dplus($T, 10), 'received', null],
    [$F2, $supp($F2, 'Agro Dealers'), 'Dairy meal, 50 kg bags', 100, 402, dplus($T, 10), 'received', null],
    [$F2, $supp($F2, 'Vet & Feed'), 'FMD vaccine, 200 doses', 200, 0, null, 'requested', 'Waiting for the vet to confirm dose price'],
];
foreach ($quotes as [$farm, $sid, $item, $qty, $price, $valid, $status, $notes]) {
    if (!$sid) continue;
    $s->insert('quotations', ['farm_id' => $farm, 'supplier_id' => $sid, 'item_description' => $item, 'quantity' => $qty, 'unit_price' => $price, 'valid_until' => $valid, 'status' => $status,
        'notes' => $notes, 'purchase_order_id' => $status === 'accepted' ? $poOf($farm, $sid, '%seed%') : null, 'created_by' => $status === 'requested' ? $MGR : $ACCT]);
}

// ── 9. Dispatches (from delivered sales orders) ──────────────────────────────
$drivers = ['Kelvin Zulu', 'Peter Mwale', 'Joseph Banda', 'Given Phiri'];
$rows = $s->q("SELECT so.id, so.farm_id, so.customer_id, so.quantity_kg, so.order_date, cu.name AS cname, c.crop_name FROM sales_orders so JOIN customers cu ON cu.id = so.customer_id
               LEFT JOIN harvests h ON h.id = so.harvest_id LEFT JOIN crops c ON c.id = h.crop_id WHERE so.status = 'delivered' AND so.order_date >= ? ORDER BY so.order_date DESC LIMIT 40", [dplus($T, -100)]);
foreach ($rows as $r) {
    $farm = (int)$r['farm_id']; $crop = $r['crop_name'] ?: 'Produce';
    $cold = in_array($crop, ['Tomatoes', 'Cabbage', 'Onions', 'Rape'], true);
    $wh = one($s, "SELECT id FROM warehouses WHERE farm_id = ? AND type = ? LIMIT 1", [$farm, $cold ? 'cold' : 'dry'], null);
    $place = stripos($r['cname'], 'Soweto') !== false ? 'Soweto' : (stripos($r['cname'], 'Zambezi') !== false ? 'Zambezi' : (stripos($r['cname'], 'Ndola') !== false ? 'Ndola' : (stripos($r['cname'], 'Kafue') !== false ? 'Kafue' : null)));
    $contract = null;
    if ($farm === $F1 && stripos($r['cname'], 'Kabwata') !== false && $crop === 'Tomatoes') $contract = $C['k_tom'];
    if ($farm === $F1 && stripos($r['cname'], 'Zambezi') !== false && $crop === 'Maize') $contract = $C['k_maize'];
    if ($farm === $F1 && stripos($r['cname'], 'Ndola') !== false && $crop === 'Groundnuts') $contract = $C['k_gnuts'];
    $s->insert('dispatches', ['farm_id' => $farm, 'customer_id' => $r['customer_id'], 'contract_id' => $contract, 'warehouse_id' => $wh, 'destination_id' => $place ? $d1($farm, $place) : null,
        'crop_name' => $crop, 'quantity_kg' => $r['quantity_kg'], 'dispatch_date' => $r['order_date'], 'vehicle' => pick(['Hilux ABX 4512', 'Isuzu truck ALC 9083', 'Canter ACE 3317']),
        'driver' => pick($drivers), 'status' => 'delivered', 'notes' => null, 'created_by' => $MGR]);
}
// Past deliveries under the other contracts, so their progress bars show real numbers
$past = [
    [$F1, 'k_gnuts', 'Ndola', 'Groundnuts', [[5200, '2026-02-12'], [4800, '2026-03-30'], [5000, '2026-05-14'], [5000, '2026-07-02']]],
    [$F2, 'k_but', 'Lilayi Butchery', 'Beef (carcass weight)', [[186, dplus($T, -41)], [172, dplus($T, -12)]]],
    [$F2, 'k_milk', 'Kafue', 'Milk (litres)', [[1150, dplus($T, -28)], [1240, dplus($T, -21)], [1190, dplus($T, -14)], [1260, dplus($T, -7)]]],
];
foreach ($past as [$farm, $ck, $who, $what, $loads]) {
    foreach ($loads as [$kg, $when]) {
        $s->insert('dispatches', ['farm_id' => $farm, 'customer_id' => $cust($farm, $who), 'contract_id' => $C[$ck], 'warehouse_id' => null, 'destination_id' => $d1($farm, $who === 'Kafue' ? 'Kafue' : ($who === 'Ndola' ? 'Ndola' : 'Butchery')),
            'crop_name' => $what, 'quantity_kg' => $kg, 'dispatch_date' => $when, 'vehicle' => pick(['Hilux ABX 4512', 'Isuzu truck ALC 9083']), 'driver' => pick($drivers), 'status' => 'delivered', 'notes' => null, 'created_by' => $MGR]);
    }
}
// Loads that are on the road or waiting today
$live = [[$F1, 'Tomatoes', 1800, 'Kabwata', 'in_transit', -1, 'Isuzu truck ALC 9083'], [$F1, 'Onions', 2400, 'Freshmarket', 'pending', 0, 'Canter ACE 3317'], [$F2, 'Tomatoes', 350, 'Kafue', 'in_transit', 0, 'Hilux ABX 4512']];
foreach ($live as [$farm, $crop, $kg, $who, $st, $off, $veh]) {
    $cid = $cust($farm, $who);
    $s->insert('dispatches', ['farm_id' => $farm, 'customer_id' => $cid, 'contract_id' => ($who === 'Kabwata' ? $C['k_tom'] : null), 'warehouse_id' => one($s, "SELECT id FROM warehouses WHERE farm_id = ? AND type = 'cold' LIMIT 1", [$farm], null),
        'destination_id' => $d1($farm, $who === 'Freshmarket' ? 'Freshmarket' : ($who === 'Kafue' ? 'Kafue' : 'Soweto')), 'crop_name' => $crop, 'quantity_kg' => $kg, 'dispatch_date' => dplus($T, $off), 'vehicle' => $veh,
        'driver' => pick($drivers), 'status' => $st, 'notes' => $st === 'pending' ? 'Loading this afternoon' : null, 'created_by' => $MGR]);
}

// ── 10. Livestock: feed and production (Lilayi) ──────────────────────────────
$feed = []; foreach ($s->q("SELECT id, item_name FROM inventory_items WHERE farm_id = ? AND category = 'feed'", [$F2]) as $r) $feed[$r['item_name']] = (int)$r['id'];
for ($i = 44; $i >= 0; $i--) {
    $d = dplus($T, -$i);
    if (isset($feed['Dairy meal'])) $s->insert('feed_logs', ['farm_id' => $F2, 'animal_id' => null, 'species' => 'Cattle (milking herd)', 'feed_item_id' => $feed['Dairy meal'], 'quantity' => round(rnd(46, 58), 1), 'log_date' => $d, 'notes' => null, 'created_by' => $WORK]);
    if (isset($feed['Hay bales'])) $s->insert('feed_logs', ['farm_id' => $F2, 'animal_id' => null, 'species' => 'Cattle (all)', 'feed_item_id' => $feed['Hay bales'], 'quantity' => rint(3, 4), 'log_date' => $d, 'notes' => null, 'created_by' => $WORK]);
    if (isset($feed['Goat pellets'])) $s->insert('feed_logs', ['farm_id' => $F2, 'animal_id' => null, 'species' => 'Goats', 'feed_item_id' => $feed['Goat pellets'], 'quantity' => round(rnd(7, 12), 1), 'log_date' => $d, 'notes' => null, 'created_by' => $WORK]);
    if (isset($feed['Mineral lick (cattle)']) && $i % 7 === 0) $s->insert('feed_logs', ['farm_id' => $F2, 'animal_id' => null, 'species' => 'Cattle (all)', 'feed_item_id' => $feed['Mineral lick (cattle)'], 'quantity' => 2, 'log_date' => $d, 'notes' => 'Weekly top-up', 'created_by' => $MGR]);
}
$cows = array_slice(array_column($s->q("SELECT id FROM animals WHERE farm_id = ? AND species = 'Cattle' AND sex = 'female' AND status = 'alive' ORDER BY id", [$F2]), 'id'), 0, 6);
foreach ($cows as $ci => $cow) {
    $yield = rnd(7.5, 13.5);
    for ($i = 29; $i >= 0; $i--) {
        $s->insert('livestock_production', ['farm_id' => $F2, 'animal_id' => $cow, 'species' => 'Cattle', 'product' => 'milk', 'quantity' => round($yield * rnd(0.88, 1.10), 1), 'unit' => 'litres',
            'log_date' => dplus($T, -$i), 'notes' => null, 'created_by' => $WORK]);
    }
}
foreach ([['Cattle', 'meat', 186, 'kg', -41, 'Carcass weight, sold to the butchery'], ['Cattle', 'meat', 172, 'kg', -12, 'Carcass weight'], ['Pig', 'meat', 74, 'kg', -26, 'Two pigs, dressed weight'], ['Goat', 'milk', 22, 'litres', -3, 'Small herd, hand milked']] as [$sp, $pr, $q, $u, $off, $nt]) {
    $s->insert('livestock_production', ['farm_id' => $F2, 'animal_id' => null, 'species' => $sp, 'product' => $pr, 'quantity' => $q, 'unit' => $u, 'log_date' => dplus($T, $off), 'notes' => $nt, 'created_by' => $MGR]);
}

// ── 11. Labour reviews ───────────────────────────────────────────────────────
$notes = [5 => 'Consistently ahead of the plan, trains new staff, never late.', 4 => 'Reliable and careful. A little more initiative would take this to excellent.', 3 => 'Does the job as asked. Needs reminders on record keeping.',
          2 => 'Several late arrivals this quarter. Talked through expectations and agreed a check-in in one month.'];
foreach ([$F1, $F2] as $farm) {
    foreach ($employees[$farm] ?? [] as $i => $e) {
        if (stripos($e['name'], 'casual') !== false) continue;
        foreach (['Q2 2026' => '2026-07-05', 'Q3 2026' => '2026-09-15'] as $period => $when) {
            if ($period === 'Q2 2026' && $i % 3 === 2) continue;             // not everyone was reviewed twice
            $rating = min(5, max(2, (int)round(3.6 + (mt_rand() / mt_getrandmax() - 0.45) * 2.4)));
            $s->insert('employee_reviews', ['farm_id' => $farm, 'employee_id' => $e['id'], 'period_label' => $period, 'rating' => $rating, 'notes' => $notes[$rating], 'review_date' => $when, 'reviewed_by' => $farm === $F1 ? $OWNER : $MGR]);
        }
    }
}

// ── 12. Land, soil, growth, post-harvest ─────────────────────────────────────
$plan = [ // field fragment => [2025/26 use, crop, 2026/27 use, crop, note]
    'Tomato Field' => ['crop', 'Soya beans and tomatoes', 'crop', 'Tomatoes then maize', 'Second tomato crop is in; maize follows after the rains start'],
    'Maize Block A' => ['crop', 'Maize', 'crop', 'Soya beans', 'Rotate to a legume after maize'],
    'Horticulture' => ['crop', 'Tomatoes, cabbage, onions', 'crop', 'Cabbage and rape', 'Onions come out at the end of September'],
    'Groundnut' => ['crop', 'Groundnuts', 'crop', 'Maize', 'Legume, then cereal'],
    'Home Plot' => ['crop', 'Rape, tomatoes', 'crop', 'Rape and tomatoes', 'Keep the succession going'],
    'Lilayi Maize' => ['crop', 'Maize', 'fallow', null, 'Rest for one season to rebuild the soil'],
    'Paddock North' => ['pasture', 'Napier grass', 'pasture', 'Napier grass', 'Cut and carry fodder for the milking herd'],
];
foreach ($fields as $f) {
    foreach ($plan as $frag => [$u1, $c1, $u2, $c2, $nt]) if (stripos($f['name'], $frag) !== false) {
        $s->insert('land_use_plans', ['farm_id' => $f['farm_id'], 'field_id' => $f['id'], 'season' => '2025/26 rainy', 'planned_use' => $u1, 'planned_crop' => $c1, 'area_ha' => $f['size_hectares'], 'status' => 'done', 'notes' => null, 'created_by' => $MGR]);
        $s->insert('land_use_plans', ['farm_id' => $f['farm_id'], 'field_id' => $f['id'], 'season' => '2026/27 rainy', 'planned_use' => $u2, 'planned_crop' => $c2, 'area_ha' => $f['size_hectares'], 'status' => $u2 === 'pasture' ? 'active' : 'planned', 'notes' => $nt, 'created_by' => $AGRO]);
    }
}
foreach ($fields as $f) {
    foreach (['2025-09-10' => 0, '2026-06-15' => 1] as $when => $second) {
        $ph = round(rnd(5.1, 6.9) + ($second ? 0.15 : 0), 1);
        $s->insert('soil_tests', ['farm_id' => $f['farm_id'], 'field_id' => $f['id'], 'test_date' => $when, 'ph' => $ph, 'nitrogen_mgkg' => round(rnd(14, 46), 1), 'phosphorus_mgkg' => round(rnd(8, 32), 1),
            'potassium_mgkg' => round(rnd(80, 210), 1), 'organic_matter_pct' => round(rnd(1.4, 3.6), 1), 'notes' => $ph < 5.5 ? 'Acidic: lime recommended before planting' : ($second ? 'After the season, fertiliser applied as planned' : 'Baseline test'), 'created_by' => $AGRO]);
    }
}
$onion = (int)one($s, "SELECT id FROM crops WHERE crop_name = 'Onions' AND status = 'growing' ORDER BY id DESC LIMIT 1", [], 0);
if ($onion) for ($w = 0; $w <= 12; $w++) {
    $d = dplus('2026-06-13', 7 * $w); if ($d > $T) break;
    $t = $w / 12;
    $s->insert('crop_measurements', ['farm_id' => $F1, 'crop_id' => $onion, 'measure_date' => $d, 'height_cm' => round(9 + 38 * sqrt($t) * rnd(0.96, 1.04), 1), 'leaf_count' => (int)round(3 + 6 * $t), 'canopy_pct' => round(min(92, 12 + 82 * $t), 1),
        'notes' => $w === 12 ? 'Tops falling over: bulbs are maturing' : null, 'created_by' => $AGRO]);
}
foreach ($s->q("SELECT c.id, f.farm_id, c.crop_name, c.planting_date FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.status = 'growing' AND c.id <> ?", [$onion]) as $c) {
    for ($k = 0; $k < 3; $k++) {
        $d = dplus($T, -7 * (2 - $k)); if ($d < $c['planting_date']) continue;
        $s->insert('crop_measurements', ['farm_id' => $c['farm_id'], 'crop_id' => $c['id'], 'measure_date' => $d, 'height_cm' => round(($c['crop_name'] === 'Napier grass' ? 118 : 12) + $k * ($c['crop_name'] === 'Napier grass' ? 9 : 4), 1),
            'leaf_count' => $c['crop_name'] === 'Napier grass' ? null : 4 + $k * 2, 'canopy_pct' => $c['crop_name'] === 'Napier grass' ? 88 : 10 + $k * 8, 'notes' => null, 'created_by' => $WORK]);
    }
}
$pack = ['Tomatoes' => ['sorting', '20 kg crate', 20], 'Maize' => ['drying', '50 kg sack', 50], 'Soya beans' => ['cleaning', '50 kg sack', 50], 'Groundnuts' => ['drying', '25 kg sack', 25],
         'Cabbage' => ['cooling', '10 kg net bag', 10], 'Onions' => ['curing', '25 kg net bag', 25], 'Rape' => ['washing', '5 kg crate', 5]];
foreach ($s->q("SELECT h.id, h.harvest_date, h.quantity_kg, h.losses_kg, c.crop_name, f.farm_id FROM harvests h JOIN crops c ON c.id = h.crop_id JOIN fields f ON f.id = c.field_id ORDER BY h.harvest_date DESC LIMIT 48") as $h) {
    if (!isset($pack[$h['crop_name']])) continue;
    [$how, $pkg, $kgPer] = $pack[$h['crop_name']];
    $good = max(0, (float)$h['quantity_kg'] - (float)$h['losses_kg']);
    $s->insert('postharvest_records', ['farm_id' => $h['farm_id'], 'harvest_id' => $h['id'], 'record_date' => dplus($h['harvest_date'], rint(0, 1)), 'handling' => $how, 'packaging' => null, 'units' => null, 'unit_weight_kg' => null,
        'notes' => 'Handled the day of harvest', 'created_by' => $WORK]);
    $s->insert('postharvest_records', ['farm_id' => $h['farm_id'], 'harvest_id' => $h['id'], 'record_date' => dplus($h['harvest_date'], rint(1, 3)), 'handling' => 'sorting', 'packaging' => $pkg, 'units' => (int)floor($good / $kgPer),
        'unit_weight_kg' => $kgPer, 'notes' => 'Packed and labelled for dispatch', 'created_by' => $WORK]);
}

// ── 13. Reminders ────────────────────────────────────────────────────────────
$crop = function (string $name, int $farm, string $status) use ($s): ?int { return ($v = one($s, "SELECT c.id FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.crop_name = ? AND f.farm_id = ? AND c.status = ? ORDER BY c.id DESC LIMIT 1", [$name, $farm, $status], null)) ? (int)$v : null; };
$tom = $crop('Tomatoes', $F1, 'growing'); $oni = $crop('Onions', $F1, 'growing'); $nap = $crop('Napier grass', $F2, 'growing');
$rem = [ // farm, type, title, due offset or date, crop, field fragment, repeat, status, by
    [$F1, 'spray', 'Blight spray on the new tomatoes', dplus($T, 3), $tom, 'Tomato Field', 14, 'open', $AGRO],
    [$F1, 'spray', 'Blight spray on the new tomatoes', dplus($T, -11), $tom, 'Tomato Field', 14, 'done', $AGRO],
    [$F1, 'fertilizer', 'Top-dress onions with LAN', dplus($T, 5), $oni, null, null, 'open', $AGRO],
    [$F1, 'irrigation', 'Flush the drip lines', dplus($T, 1), null, 'Horticulture', 7, 'open', $MGR],
    [$F1, 'planting', 'Plant maize once the rains are established', '2026-11-05', null, 'Maize Block A', null, 'open', $AGRO],
    [$F1, 'other', 'Service the borehole pump', dplus($T, 12), null, null, null, 'open', $MGR],
    [$F1, 'other', 'Renew the farm water-use permit', dplus($T, -4), null, null, null, 'open', $OWNER],
    [$F1, 'planting', 'Order maize seed for the new season', dplus($T, -2), null, null, null, 'open', $MGR],
    [$F1, 'fertilizer', 'Basal fertiliser on the soya block', dplus($T, -45), null, 'Tomato Field', null, 'done', $AGRO],
    [$F2, 'vaccination', 'Foot-and-mouth booster for the herd', dplus($T, 6), null, null, null, 'open', $MGR],
    [$F2, 'vaccination', 'Deworm the goats', dplus($T, 9), null, null, 90, 'open', $AGRO],
    [$F2, 'fertilizer', 'Fertilise the Napier grass after cutting', dplus($T, 20), $nap, 'Paddock North', null, 'open', $AGRO],
    [$F2, 'planting', 'Sow rape on the home plot', dplus($T, 10), null, 'Home Plot', null, 'open', $AGRO],
    [$F2, 'other', 'Dip the cattle', $T, null, null, 7, 'open', $MGR],
];
foreach ($rem as [$farm, $type, $title, $due, $cropId, $fragField, $repeat, $status, $by]) {
    $s->insert('reminders', ['farm_id' => $farm, 'type' => $type, 'title' => $title, 'due_date' => $due, 'crop_id' => $cropId, 'field_id' => $fragField ? $fld($fragField) : null, 'repeat_days' => $repeat, 'status' => $status, 'created_by' => $by]);
}

// ── 14. Message outbox (what alert delivery would have recorded) ─────────────
$mail = 'The mail server did not accept the message (check the SMTP settings in php.ini).';
foreach ([
    [$OWNER, 'email', 'chileshe.banda@ffms.test', 'FFMS alert', 'Overdue Invoice: an invoice was due more than 30 days ago. (sample message)', 'failed', $mail],
    [$OWNER, 'sms', '0977000000', null, 'Open High-Severity Fault: River intake pump. (sample message)', 'skipped', 'No SMS gateway is configured.'],
    [$MGR, 'email', 'moza@gmail.com', 'FFMS alert', 'Reminder: Blight spray on the new tomatoes (due soon). (sample message)', 'failed', $mail],
    [$ACCT, 'email', 'salah@mail.com', 'FFMS alert', 'Budget Nearly Used: Labour, third quarter. (sample message)', 'failed', $mail],
    [$MGR, 'sms', '0966000000', null, 'Contract Ending: Maize offtake, Zambezi Milling. (sample message)', 'skipped', 'No SMS gateway is configured.'],
] as [$uid, $ch, $to, $subj, $body, $st, $err]) {
    $s->insert('message_outbox', ['user_id' => $uid, 'channel' => $ch, 'recipient' => $to, 'subject' => $subj, 'body' => $body, 'status' => $st, 'error' => $err]);
}


// ── 15. Seeds and nursery ────────────────────────────────────────────────────
$sup1 = $supp($F1, 'Agri-Input'); $sup2 = $supp($F2, 'Agro Dealers');
$lots = [ // farm, crop, variety, lot, supplier, qty, unit, germination %, test date, bought, expiry, treatment
    [$F1, 'Maize', 'SC 403', 'L-2026-118', $sup1, 500, 'kg', 94, '2026-08-05', '2026-08-12', '2027-06-30', 'Dressed with Thiram'],
    [$F1, 'Soya beans', 'Safari', 'L-2026-071', $sup1, 300, 'kg', 91, '2026-08-05', '2026-08-12', '2027-05-30', 'Inoculated'],
    [$F1, 'Groundnuts', 'Chalimbana', 'L-2026-033', $sup1, 200, 'kg', 88, '2026-07-14', '2026-07-20', dplus($T, 42), null],
    [$F1, 'Tomatoes', 'Rodade', 'L-2026-204', $sup1, 0.5, 'kg', 85, '2026-08-01', '2026-08-03', '2027-02-15', null],
    [$F1, 'Onions', 'Texas Grano', 'L-2026-190', $sup1, 4, 'kg', 72, '2026-04-01', '2026-04-05', dplus($T, 51), null],
    [$F1, 'Cabbage', 'Copenhagen Market', 'L-2025-412', $sup1, 0.4, 'kg', 62, '2026-02-10', '2025-11-20', '2027-01-10', null],
    [$F1, 'Rape', 'Giant', 'L-2025-088', $sup1, 2, 'kg', 80, '2025-11-01', '2025-10-15', '2026-08-15', null],
    [$F2, 'Rape', 'Hobson', 'L-2026-301', $sup2, 3, 'kg', 89, '2026-05-20', '2026-05-25', '2027-04-30', null],
    [$F2, 'Maize', 'SC 513', 'L-2026-119', $sup2, 100, 'kg', 92, '2026-08-05', '2026-08-14', '2027-06-30', 'Dressed with Thiram'],
];
$lotId = [];
foreach ($lots as [$farm, $crop, $var, $lot, $sid, $qty, $unit, $germ, $tested, $bought, $exp, $treat]) {
    $lotId[$farm . $crop] = $s->insert('seed_lots', ['farm_id' => $farm, 'crop_name' => $crop, 'variety' => $var, 'lot_number' => $lot, 'supplier_id' => $sid, 'item_id' => null, 'quantity' => $qty, 'unit' => $unit,
        'germination_pct' => $germ, 'germination_test_date' => $tested, 'purchase_date' => $bought, 'expiry_date' => $exp, 'treatment' => $treat, 'notes' => null, 'created_by' => $AGRO]);
}
$nur = [ // farm, crop, variety, lot key, sown, sown qty, came up, transplanted on, planted qty, field fragment, status, notes
    [$F1, 'Onions', 'Texas Grano', $F1 . 'Onions', '2026-04-15', 8000, 6300, '2026-05-30', 6100, 'Horticulture', 'transplanted', 'Planted out at pencil thickness'],
    [$F1, 'Tomatoes', 'Rodade', $F1 . 'Tomatoes', '2026-07-01', 2000, 800, null, null, null, 'failed', 'Damping off after a cold snap; resown in August'],
    [$F1, 'Tomatoes', 'Rodade', $F1 . 'Tomatoes', '2026-08-28', 4000, 3560, '2026-09-14', 3400, 'Tomato Field', 'transplanted', null],
    [$F1, 'Cabbage', 'Copenhagen Market', $F1 . 'Cabbage', '2026-09-10', 3000, 2650, null, null, null, 'hardening', 'Hardening off in the shade house'],
    [$F2, 'Tomatoes', 'Rodade', null, '2026-04-05', 1500, 1390, '2026-04-28', 1280, 'Home Plot', 'transplanted', null],
    [$F2, 'Rape', 'Hobson', $F2 . 'Rape', '2026-09-08', 900, null, null, null, null, 'sown', 'Seed trays on the raised bench'],
];
foreach ($nur as [$farm, $crop, $var, $lk, $sown, $qs, $up, $tp, $qt, $fragField, $status, $nt]) {
    $s->insert('seedling_batches', ['farm_id' => $farm, 'crop_name' => $crop, 'variety' => $var, 'seed_lot_id' => $lk ? ($lotId[$lk] ?? null) : null, 'sown_date' => $sown, 'quantity_sown' => $qs, 'germinated_qty' => $up,
        'transplant_date' => $tp, 'transplanted_qty' => $qt, 'field_id' => $fragField ? $fld($fragField) : null, 'status' => $status, 'notes' => $nt, 'created_by' => $WORK]);
}

// ── 16. Animal births, deaths and sales (from the animals already on record) ──
$causeFor = function (?string $dob, string $date): string {
    $months = $dob ? (strtotime($date) - strtotime($dob)) / (30.44 * 86400) : 24;
    $r = mt_rand() / mt_getrandmax();
    if ($months < 2) return $r < 0.35 ? 'birth_complication' : ($r < 0.8 ? 'disease' : 'unknown');
    if ($months > 60) return $r < 0.45 ? 'old_age' : ($r < 0.8 ? 'disease' : 'unknown');
    return $r < 0.42 ? 'disease' : ($r < 0.57 ? 'injury' : ($r < 0.67 ? 'predator' : ($r < 0.75 ? 'poisoning' : ($r < 0.8 ? 'theft' : 'unknown'))));
};
$stories = [ // animal reports for East Coast fever give the outbreak its real dates
    'fever' => $s->q("SELECT animal_id, date FROM pest_disease_reports WHERE animal_id IS NOT NULL")];
$outbreak = []; foreach ($stories['fever'] as $r) $outbreak[(int)$r['animal_id']] = $r['date'];
foreach ($s->q("SELECT id, farm_id, species, dob, created_at FROM animals WHERE status = 'dead' ORDER BY id") as $a) {
    $lo = max($a['dob'] ?: '2025-09-20', '2025-09-20');
    $date = isset($outbreak[(int)$a['id']]) ? dplus($outbreak[(int)$a['id']], rint(2, 6)) : dplus($lo, rint(5, max(6, min(330, ddiff($lo, $T) - 2))));
    if ($date > $T) $date = dplus($T, -rint(1, 20));
    $cause = isset($outbreak[(int)$a['id']]) ? 'disease' : $causeFor($a['dob'], $date);
    $s->insert('animal_events', ['farm_id' => $a['farm_id'], 'animal_id' => $a['id'], 'event_type' => 'death', 'event_date' => $date, 'cause' => $cause,
        'details' => isset($outbreak[(int)$a['id']]) ? 'Died during the East Coast fever outbreak' : null, 'created_by' => $MGR]);
}
foreach ($s->q("SELECT id, farm_id, species, dob FROM animals WHERE dob >= '2025-09-20' ORDER BY dob") as $a) {
    $w = ['Cattle' => [26, 38], 'Goat' => [2.4, 4.2], 'Pig' => [1.1, 1.9]][$a['species']] ?? [2, 4];
    $s->insert('animal_events', ['farm_id' => $a['farm_id'], 'animal_id' => $a['id'], 'event_type' => 'birth', 'event_date' => $a['dob'], 'dam_id' => null, 'sire_id' => null,
        'birth_weight_kg' => round(rnd($w[0], $w[1]), 2), 'litter_size' => null, 'stillborn' => null, 'created_by' => $WORK]);
}
foreach ($s->q("SELECT id, farm_id, dob FROM animals WHERE status = 'sold' ORDER BY id") as $a) {
    $lo = max($a['dob'] ?: '2025-09-20', '2025-09-20');
    $s->insert('animal_events', ['farm_id' => $a['farm_id'], 'animal_id' => $a['id'], 'event_type' => 'sold', 'event_date' => dplus($lo, rint(10, max(11, min(320, ddiff($lo, $T) - 3)))), 'details' => pick(['Sold at the Lilayi market', 'Sold to Lilayi Butchery', 'Sold to Chilanga Meat Traders']), 'created_by' => $MGR]);
}


// More deaths spread across the year, so the mortality analysis has a real pattern to show: a fever cluster in February,
// two young animals lost soon after birth, and the odd predator or injury loss. The animals are marked dead here and
// restored to alive by --remove.
$restoreStatus = [];
$kill = function (string $species, int $offset, string $date, string $cause, ?string $note, bool $young = false) use ($s, $db, $F2, $MGR, &$restoreStatus): void {
    $sql = "SELECT id, dob FROM animals WHERE farm_id = ? AND species = ? AND status = 'alive' AND id NOT IN (SELECT COALESCE(animal_id, 0) FROM animal_treatments)" . ($young ? " AND dob >= '2025-09-20' AND dob < ?" : " AND (dob IS NULL OR dob < ?)") . " ORDER BY id DESC LIMIT 1 OFFSET " . (int)$offset;
    $r = $s->q($sql, [$F2, $species, $young ? $date : dplus($date, -60)]);
    if (!$r) return;
    $a = $r[0];
    if ($a['dob'] && $date < $a['dob']) $date = dplus($a['dob'], 9);
    $restoreStatus[(int)$a['id']] = 'alive';
    $db->prepare("UPDATE animals SET status = 'dead' WHERE id = ?")->execute([$a['id']]);
    $s->insert('animal_events', ['farm_id' => $F2, 'animal_id' => $a['id'], 'event_type' => 'death', 'event_date' => $date, 'cause' => $cause, 'details' => $note, 'created_by' => $MGR]);
};
$kill('Cattle', 0, '2026-02-10', 'disease', 'East Coast fever, second case in the same paddock');
$kill('Cattle', 1, '2026-02-13', 'disease', 'East Coast fever');
$kill('Cattle', 2, '2026-02-18', 'disease', 'East Coast fever; vet called, herd dipped twice a week afterwards');
$kill('Cattle', 0, '2026-05-06', 'birth_complication', 'Calf lost soon after a difficult birth', true);
$kill('Goat', 0, '2026-03-22', 'predator', 'Taken at night from the open kraal');
$kill('Goat', 1, '2026-06-09', 'injury', 'Broken leg after a fall');
$kill('Goat', 2, '2026-07-27', 'poisoning', 'Suspected poisonous plant in the new paddock');
$kill('Goat', 3, '2026-09-04', 'disease', 'Pneumonia');
$kill('Pig', 0, '2025-11-30', 'birth_complication', 'Sow lost during farrowing');
$kill('Pig', 1, '2026-08-18', 'unknown', 'Found dead in the morning, no signs seen');
$s->manifest['animal_status'] = $restoreStatus;

// ── 17. Treatments ───────────────────────────────────────────────────────────
$vets = []; foreach ($s->q("SELECT id, item_name FROM inventory_items WHERE farm_id = ? AND category = 'veterinary'", [$F2]) as $r) $vets[] = (int)$r['id'];
$aliveOf = function (string $species, int $skip = 0) use ($s, $F2): ?int { $r = $s->q("SELECT id FROM animals WHERE farm_id = ? AND species = ? AND status = 'alive' ORDER BY id LIMIT 1 OFFSET " . (int)$skip, [$F2, $species]); return $r ? (int)$r[0]['id'] : null; };
$tr = [ // animal, group, condition, symptoms, drug, dose, route, start, end, withdrawal, vet, outcome, follow-up
    [$aliveOf('Cattle', 0), null, 'Mastitis', 'Hot, swollen quarter and clots in the milk', 'Intramammary antibiotic', '1 tube per quarter, 3 milkings', 'other', dplus($T, -19), dplus($T, -17), 4, 'Dr Mumba', 'recovered', null],
    [$aliveOf('Cattle', 3), null, 'East Coast fever', 'High temperature, swollen lymph nodes, off feed', 'Buparvaquone', '2.5 mg/kg, single injection', 'injection', dplus($T, -4), dplus($T, -4), 42, 'Dr Mumba', 'ongoing', dplus($T, 2)],
    [$aliveOf('Cattle', 5), null, 'Foot rot', 'Lameness, swelling between the claws', 'Oxytetracycline LA', '20 mg/kg, repeat after 3 days', 'injection', dplus($T, -12), dplus($T, -9), 28, 'Dr Mumba', 'recovered', null],
    [$aliveOf('Cattle', 8), null, 'Eye infection (pink eye)', 'Watering, cloudy eye', 'Oxytetracycline spray', 'Daily for 5 days', 'topical', dplus($T, -30), dplus($T, -26), 0, null, 'recovered', null],
    [$aliveOf('Cattle', 11), null, 'Calf scours', 'Watery diarrhoea, weak', 'Oral rehydration and antibiotic', '3 days', 'oral', dplus($T, -8), dplus($T, -5), 7, 'Dr Mumba', 'recovered', null],
    [null, 'Goats', 'Internal parasites', 'Rough coat, pale gums', 'Albendazole drench', 'Per body weight, whole flock', 'oral', dplus($T, -31), dplus($T, -31), 14, null, 'recovered', dplus($T, 60)],
    [$aliveOf('Goat', 2), null, 'Foot rot', 'Lameness', 'Foot bath and oxytetracycline', 'Single dose', 'injection', dplus($T, -16), dplus($T, -14), 28, null, 'recovered', null],
    [$aliveOf('Goat', 4), null, 'Pneumonia', 'Coughing, nasal discharge', 'Tylosin', '10 mg/kg for 5 days', 'injection', dplus($T, -6), dplus($T, -2), 21, 'Dr Mumba', 'ongoing', dplus($T, 3)],
    [null, 'Pigs', 'Respiratory infection', 'Coughing in the weaner pen', 'Tiamulin in the feed', '5 days', 'oral', dplus($T, -10), dplus($T, -5), 10, 'Dr Mumba', 'ongoing', dplus($T, 1)],
    [$aliveOf('Pig', 1), null, 'Skin mites', 'Scratching, dry flaky skin', 'Ivermectin', '1 ml per 33 kg', 'injection', dplus($T, -25), dplus($T, -25), 28, null, 'recovered', null],
    [null, 'Cattle (whole herd)', 'Tick control', 'Routine dipping', 'Acaricide dip', 'Weekly', 'dip', dplus($T, -7), dplus($T, -7), 0, null, 'recovered', dplus($T, 0)],
    [$aliveOf('Cattle', 14), null, 'Bloat', 'Swollen left flank after fresh grass', 'Anti-bloat drench', 'Single dose', 'oral', dplus($T, -55), dplus($T, -55), 0, null, 'recovered', null],
    [$aliveOf('Cattle', 17), null, 'Chronic lameness', 'Old hoof injury, keeps returning', 'Hoof trimming and anti-inflammatory', 'As needed', 'injection', dplus($T, -70), dplus($T, -68), 7, 'Dr Mumba', 'chronic', dplus($T, 14)],
    [$aliveOf('Cattle', 20), null, 'Lumpy skin disease', 'Skin nodules, fever', 'Supportive care and antibiotics', '7 days', 'injection', dplus($T, -90), dplus($T, -83), 28, 'Dr Mumba', 'recovered', null],
];
foreach ($tr as [$an, $group, $cond, $sym, $drug, $dose, $route, $st, $en, $wd, $vet, $out, $fu]) {
    if (!$an && !$group) continue;
    $med = ($vets && $wd > 0) ? $vets[array_rand($vets)] : null;
    $s->insert('animal_treatments', ['farm_id' => $F2, 'animal_id' => $an, 'species' => $group, 'condition_name' => $cond, 'symptoms' => $sym, 'treatment' => $drug, 'dose' => $dose, 'route' => $route,
        'start_date' => $st, 'end_date' => $en, 'withdrawal_days' => $wd, 'medicine_item_id' => null, 'quantity_used' => null, 'vet_name' => $vet, 'outcome' => $out, 'follow_up_date' => $fu, 'notes' => null, 'created_by' => $AGRO]);
}

// ── 18. Field scouting: weekly walks ─────────────────────────────────────────
$onionCrop = (int)one($s, "SELECT id FROM crops WHERE crop_name = 'Onions' AND status = 'growing' ORDER BY id DESC LIMIT 1", [], 0);
$tomCrop = (int)one($s, "SELECT c.id FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.crop_name = 'Tomatoes' AND c.status = 'growing' AND f.farm_id = ? ORDER BY c.id DESC LIMIT 1", [$F1], 0);
$napCrop = (int)one($s, "SELECT id FROM crops WHERE crop_name = 'Napier grass' AND status = 'growing' LIMIT 1", [], 0);
$horti = $fld('Horticulture'); $tomF = $fld('Tomato Field'); $pad = $fld('Paddock North'); $home = $fld('Home Plot');
$walk = function (int $farm, int $field, ?int $crop, string $date, string $stage, array $finds) use ($s, $WORK, $AGRO) {
    $pt = 0;
    foreach ($finds as [$cat, $what, $affected, $sev, $action]) {
        $pt++;
        $s->insert('scouting_observations', ['farm_id' => $farm, 'field_id' => $field, 'crop_id' => $crop, 'scout_date' => $date, 'sample_point' => 'Point ' . (($pt % 4) + 1), 'growth_stage' => $stage, 'category' => $cat,
            'finding' => $what, 'plants_checked' => 20, 'plants_affected' => $affected, 'severity' => $sev, 'action' => $action, 'notes' => null, 'created_by' => $pt % 2 ? $WORK : $AGRO]);
    }
};
for ($w = 6; $w >= 0; $w--) {
    $d = dplus($T, -7 * $w - 1);
    $thrips = min(12, (int)round(1 + (6 - $w) * 1.6 + rnd(-1, 1)));
    $walk($F1, $horti, $onionCrop ?: null, $d, $w > 2 ? 'Bulbing' : 'Bulb maturing', [['pest', 'Thrips on leaf bases', $thrips, $thrips > 9 ? 4 : ($thrips > 5 ? 3 : 2), $thrips > 9 ? 'spray' : 'monitor'], ['weed', 'Nutsedge between the rows', rint(2, 6), 2, 'monitor'], ['water', 'Leaf tip burn from wind and heat', rint(0, 3), 1, 'none']]);
}
$walk($F1, $horti, $onionCrop ?: null, dplus($T, -3), 'Bulb maturing', [['disease', 'Purple blotch on outer leaves', 7, 3, 'monitor']]);
for ($w = 1; $w >= 0; $w--) $walk($F1, $tomF, $tomCrop ?: null, dplus($T, -5 * $w - 2), 'Transplant established', [['pest', 'Aphids on growing tips', $w ? 3 : 9, $w ? 2 : 3, $w ? 'monitor' : 'spray'], ['pest', 'Cutworm damage at the base', $w ? 1 : 2, 2, 'monitor'], ['nutrient', 'Pale lower leaves (nitrogen?)', rint(3, 6), 2, 'fertilise']]);
$walk($F2, $pad, $napCrop ?: null, dplus($T, -2), 'Regrowth after cutting', [['pest', 'Armyworm feeding on young leaves', 7, 4, 'spray'], ['nutrient', 'Yellowing between the veins', 5, 2, 'fertilise'], ['weed', 'Couch grass creeping in', 4, 2, 'monitor']]);
$walk($F2, $home, null, dplus($T, -9), 'Land preparation', [['weed', 'Heavy weed cover before planting', 15, 3, 'remove'], ['other', 'Termite mounds at the north edge', 2, 1, 'monitor']]);

// ── 19. Harvest schedule ─────────────────────────────────────────────────────
$hilux = $eq('double cab'); $coldRoom = one($s, "SELECT id FROM warehouses WHERE farm_id = ? AND type = 'cold' LIMIT 1", [$F1], null); $dryStore = one($s, "SELECT id FROM warehouses WHERE farm_id = ? AND type = 'dry' LIMIT 1", [$F1], null);
$cabbage = (int)one($s, "SELECT c.id FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.crop_name = 'Cabbage' AND f.farm_id = ? ORDER BY c.id DESC LIMIT 1", [$F1], 0);
$rape = (int)one($s, "SELECT c.id FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.crop_name = 'Rape' AND f.farm_id = ? ORDER BY c.id DESC LIMIT 1", [$F2], 0);
$plans = [ // farm, crop, start, end, target kg, crew, equipment, warehouse, status, notes
    [$F1, $onionCrop, '2026-09-26', '2026-10-03', 70000, 20, $hilux, $coldRoom, 'planned', 'First lifting: the driest beds'],
    [$F1, $onionCrop, '2026-10-02', '2026-10-09', 80000, 18, $hilux, $coldRoom, 'planned', 'Second lifting, after the first is cured'],
    [$F1, $tomCrop, '2026-12-12', '2026-12-24', 90000, 25, $hilux, $coldRoom, 'planned', 'Pick twice a week for two weeks'],
    [$F1, $cabbage, '2026-05-12', '2026-05-16', 30000, 12, $hilux, $coldRoom, 'done', null],
    [$F2, $rape, '2026-07-14', '2026-07-16', 1800, 4, null, null, 'done', null],
];
foreach ($plans as [$farm, $cropId, $from, $to, $kg, $crew, $eqId, $whId, $status, $nt]) {
    if (!$cropId) continue;
    $s->insert('harvest_plans', ['farm_id' => $farm, 'crop_id' => $cropId, 'planned_start' => $from, 'planned_end' => $to, 'target_kg' => $kg, 'crew_size' => $crew, 'equipment_id' => $eqId, 'warehouse_id' => $whId, 'status' => $status, 'notes' => $nt, 'created_by' => $MGR]);
}

// ── 20. Quality checks on recent harvests (and the harvest takes the grade) ──
$profile = ['Tomatoes' => [[55, 75], [15, 25], [4, 10], [3, 10]], 'Maize' => [[78, 90], [6, 12], [2, 5], [1, 4]], 'Soya beans' => [[80, 92], [5, 10], [1, 4], [1, 4]], 'Groundnuts' => [[70, 85], [8, 15], [3, 7], [2, 6]],
            'Cabbage' => [[62, 80], [12, 22], [3, 8], [2, 8]], 'Onions' => [[58, 74], [14, 24], [4, 9], [3, 9]], 'Rape' => [[60, 78], [12, 22], [4, 10], [2, 8]]];
$gradeRestore = [];
foreach ($s->q("SELECT h.id, h.harvest_date, h.grade, c.crop_name, f.farm_id FROM harvests h JOIN crops c ON c.id = h.crop_id JOIN fields f ON f.id = c.field_id ORDER BY h.harvest_date DESC LIMIT 30") as $h) {
    if (!isset($profile[$h['crop_name']])) continue;
    [$ra, $rb, $rc, $rr] = $profile[$h['crop_name']];
    $A = rnd($ra[0], $ra[1]); $B = rnd($rb[0], $rb[1]); $C = rnd($rc[0], $rc[1]); $R = rnd($rr[0], $rr[1]);
    $tot = $A + $B + $C + $R; $A = round($A / $tot * 100, 1); $B = round($B / $tot * 100, 1); $C = round($C / $tot * 100, 1); $R = round(100 - $A - $B - $C, 1);
    $grain = in_array($h['crop_name'], ['Maize', 'Soya beans', 'Groundnuts'], true);
    $s->insert('quality_checks', ['farm_id' => $h['farm_id'], 'harvest_id' => $h['id'], 'check_date' => dplus($h['harvest_date'], rint(0, 2)), 'grade_a_pct' => $A, 'grade_b_pct' => $B, 'grade_c_pct' => $C, 'reject_pct' => $R,
        'moisture_pct' => $grain ? round(rnd($h['crop_name'] === 'Groundnuts' ? 6.5 : 11.5, $h['crop_name'] === 'Groundnuts' ? 9 : 14), 1) : null, 'brix' => $h['crop_name'] === 'Tomatoes' ? round(rnd(4.2, 5.8), 1) : null,
        'avg_size_mm' => in_array($h['crop_name'], ['Tomatoes', 'Onions'], true) ? round(rnd(48, 72), 1) : null, 'defects' => $R > 6 ? pick(['Cracking after rain', 'Blossom-end rot', 'Bruising in transit', 'Sunscald', 'Insect damage']) : null, 'notes' => null, 'created_by' => $WORK]);
    $label = $A >= 60 ? 'Grade A' : ($A + $B >= 60 ? 'Grade B' : ($R >= 40 ? 'Reject' : 'Grade C'));
    $gradeRestore[(int)$h['id']] = $h['grade'];
    $db->prepare('UPDATE harvests SET grade = ? WHERE id = ?')->execute([$label, $h['id']]);
}
$s->manifest['harvest_grades'] = $gradeRestore;


// ── 21. Area planted on each crop, so yields per hectare and expectations are fair ──
// Fields often carry several crops in a year, so a crop rarely covers the whole field. The area is chosen so that the
// recorded yield lands near a normal yield for that crop (within about 20%), rounded to half a hectare.
$areaIds = [];
foreach ($s->q("SELECT c.id, c.crop_name, c.status, c.yield_kg, f.size_hectares, COALESCE((SELECT SUM(h.quantity_kg) FROM harvests h WHERE h.crop_id = c.id), 0) AS harvested
                FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.area_ha IS NULL ORDER BY c.id") as $c) {
    $k = CropKnowledge::find($c['crop_name']);
    $size = (float)$c['size_hectares'];
    $kg = (float)$c['harvested'] > 0 ? (float)$c['harvested'] : (float)$c['yield_kg'];
    if ($c['status'] === 'harvested' && $k && $kg > 0) $area = round($kg / ($k['yield_t_ha'] * 1000 * rnd(0.8, 1.2)) * 2) / 2;
    elseif ($c['status'] === 'failed') $area = 1.5;
    elseif ($c['status'] === 'growing' && $c['crop_name'] === 'Onions') $area = 4.0;
    else continue;
    $area = max(0.5, min($size, $area));
    $db->prepare('UPDATE crops SET area_ha = ? WHERE id = ?')->execute([$area, $c['id']]);
    $areaIds[] = (int)$c['id'];
}
$s->manifest['crop_areas'] = $areaIds;
$s->stats['crop areas set'] = count($areaIds);

// ── Done ─────────────────────────────────────────────────────────────────────
ksort($s->stats);
echo "\nModule sample data (" . ($mode === '--dry' ? 'DRY RUN, rolled back' : 'written') . ")\n";
$total = 0;
foreach ($s->stats as $t => $n) { echo '  ' . str_pad($t, 24) . $n . "\n"; $total += $n; }
echo '  ' . str_pad('TOTAL', 24) . $total . "\n";
if ($mode === '--dry') { $db->rollBack(); }
else { $db->commit(); file_put_contents($manifestFile, json_encode($s->manifest)); }
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "\nFailed, nothing was written: " . $e->getMessage() . "\n  at " . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
