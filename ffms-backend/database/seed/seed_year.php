<?php
/**
 * FFMS one-year sample data (2025-09-20 to 2026-09-20).
 *
 *   php database/seed/seed_year.php            write the year of data
 *   php database/seed/seed_year.php --dry      run everything, then roll back (shows the numbers, writes nothing)
 *   php database/seed/seed_year.php --remove   delete exactly the rows this script added (uses seed/manifest.json)
 *
 * It adds history to the existing farms (Shantumbu, Lilayi) and never edits or deletes a row you created.
 * Weather is REAL (Open-Meteo archive for each farm's coordinates); planting dates, irrigation, disease outbreaks and
 * yields are derived from it. Prices, wages and input costs are realistic Zambian-kwacha approximations, not quotes.
 * Names of people, companies and suppliers are invented.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
set_time_limit(0);
require_once __DIR__ . '/../../api/db.php';
require_once __DIR__ . '/lib.php';

$mode = $argv[1] ?? '';
$db = getDbConnection();
$manifestFile = __DIR__ . '/manifest.json';

// ── Remove ──────────────────────────────────────────────────────────────────
if ($mode === '--remove') {
    if (!is_file($manifestFile)) { echo "Nothing to remove (no manifest).\n"; exit(0); }
    $m = json_decode(file_get_contents($manifestFile), true);
    $order = ['audit_logs', 'employee_tasks', 'employee_attendance', 'employees', 'equipment_usage_logs', 'equipment_maintenance', 'equipment',
              'animal_breeding', 'animal_vaccinations', 'animal_weights', 'pest_disease_reports', 'sales_orders', 'warehouse_stock', 'warehouses',
              'purchase_orders', 'stock_movements', 'inventory_items', 'irrigation_schedules', 'irrigation_systems', 'finance_transactions',
              'harvests', 'crop_activities', 'crops', 'fields', 'customers', 'suppliers', 'animals', 'weather_logs'];
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($order as $t) {
        if (empty($m[$t])) continue;
        foreach (array_chunk($m[$t], 500) as $chunk) $db->exec("DELETE FROM `$t` WHERE id IN (" . implode(',', array_map('intval', $chunk)) . ')');
        echo str_pad($t, 24) . count($m[$t]) . " removed\n";
    }
    foreach ($m['farm_members'] ?? [] as [$f, $u]) $db->exec('DELETE FROM farm_members WHERE farm_id = ' . (int)$f . ' AND user_id = ' . (int)$u);
    if (!empty($m['users'])) $db->exec('DELETE FROM users WHERE id IN (' . implode(',', array_map('intval', $m['users'])) . ')');
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    @unlink($manifestFile); @unlink(__DIR__ . '/test_accounts.txt');
    echo "Sample data removed.\n";
    exit(0);
}
if ($mode !== '--dry' && is_file($manifestFile)) { fwrite(STDERR, "Sample data is already installed. Run with --remove first.\n"); exit(1); }

mt_srand(20260920);
$s = new Seeder($db);
$U = ['admin' => 1, 'manager' => 14, 'accountant' => 15, 'worker' => 48];
$F1 = 4; $F2 = 14;

function s(): Seeder { global $s; return $s; }

// Zambian public holidays inside the window (no work, no attendance)
$HOLIDAYS = ['2025-10-24', '2025-12-25', '2026-01-01', '2026-03-08', '2026-03-12', '2026-04-03', '2026-04-04', '2026-05-01', '2026-05-25', '2026-07-06', '2026-07-07', '2026-08-03'];

$db->beginTransaction();
try {

// ── Farms, weather, people ─────────────────────────────────────────────────
function WeatherServiceCheck(array $f): bool { return $f['latitude'] !== null && $f['longitude'] !== null && (float)$f['latitude'] > -18.5 && (float)$f['latitude'] < -8 && (float)$f['longitude'] > 21.5 && (float)$f['longitude'] < 34; }
$farms = [];
foreach ($s->q('SELECT id, name, latitude, longitude FROM farms WHERE id IN (?, ?)', [$F1, $F2]) as $f) $farms[(int)$f['id']] = $f;
if (count($farms) !== 2) throw new RuntimeException('Farms 4 and 14 (Shantumbu, Lilayi) must exist.');
foreach ($farms as $id => $f) {
    if (!WeatherServiceCheck($f)) throw new RuntimeException("{$f['name']} has no plausible coordinates; fix them on the Farms page first.");
    $s->loadWeather($id, (float)$f['latitude'], (float)$f['longitude'], __DIR__ . '/cache');
}

// Real weather goes into weather_logs (only days that are not already there)
foreach ($farms as $id => $f) {
    $have = array_column($s->q('SELECT date FROM weather_logs WHERE farm_id = ?', [$id]), 'date');
    $have = array_flip($have);
    foreach ($s->wx[$id] as $d => $w) {
        if (isset($have[$d])) continue;
        $s->insert('weather_logs', ['farm_id' => $id, 'date' => $d, 'rainfall_mm' => $w['rain'], 'temp_c' => round($w['temp'], 2), 'humidity_pct' => $w['rh'] === null ? null : round($w['rh'], 2), 'source' => 'api']);
    }
}

// Two more roles to test with (random passwords, written to seed/test_accounts.txt)
$accounts = [];
foreach ([['agronomist', 'Bwalya Mulenga', 'bwalya.mulenga@ffms.test', '0971 220 118'], ['farm_owner', 'Chileshe Banda', 'chileshe.banda@ffms.test', '0966 340 552']] as [$role, $name, $email, $phone]) {
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789'; $pw = ''; for ($i = 0; $i < 14; $i++) $pw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    $id = $s->insert('users', ['name' => $name, 'email' => $email, 'password_hash' => password_hash($pw, PASSWORD_BCRYPT, ['cost' => 10]), 'role' => $role, 'active' => 1, 'created_at' => '2025-09-20 09:00:00', 'phone' => $phone]);
    $U[$role] = $id;
    $accounts[] = sprintf("%-12s %-26s %s", $role, $email, $pw);
}
function member(int $farm, int $user, int $by = 1): void {
    global $db, $s;
    $has = $db->prepare('SELECT 1 FROM farm_members WHERE farm_id = ? AND user_id = ?'); $has->execute([$farm, $user]);
    if ($has->fetch()) return;
    $db->prepare('INSERT INTO farm_members (farm_id, user_id, added_by, created_at) VALUES (?,?,?,?)')->execute([$farm, $user, $by, '2025-09-20 09:30:00']);
    $s->manifest['farm_members'][] = [$farm, $user];
}
foreach ([$F1, $F2] as $fm) { member($fm, $U['agronomist']); member($fm, $U['farm_owner']); }
member($F2, $U['manager']); member($F2, $U['accountant']);          // so every role can see both farms
member($F1, $U['worker']);

// ── Fields ──────────────────────────────────────────────────────────────────
$fld = [];
$tf = $s->q("SELECT id FROM fields WHERE farm_id = ? AND name = 'Tomato Field' LIMIT 1", [$F1]);
if (!$tf) throw new RuntimeException("Expected the 'Tomato Field' on Shantumbu Farm.");
$fld['tomato'] = (int)$tf[0]['id'];
foreach ([[$F1, 'maize', 'Maize Block A', 30, 'Clay'], [$F1, 'hort', 'Horticulture Block', 8, 'Loamy'], [$F1, 'gnut', 'Groundnut Block C', 12, 'Sandy'],
          [$F2, 'home', 'Lilayi Home Plot', 4, 'Loamy'], [$F2, 'lmaize', 'Lilayi Maize Field', 10, 'Sandy'], [$F2, 'paddock', 'Paddock North', 15, 'Loamy']] as [$fm, $k, $n, $ha, $soil]) {
    $fld[$k] = $s->insert('fields', ['farm_id' => $fm, 'name' => $n, 'size_hectares' => $ha, 'soil_type' => $soil, 'created_at' => '2025-09-20 08:00:00']);
    $s->log($U['manager'], 'FIELD_CREATE', $fld[$k], "Created field: {$n}", '2025-09-20 08:10:00');
}

// ── Suppliers, customers, warehouses ─────────────────────────────────────────
$sup = [];
foreach ([['agri', $F1, 'Agri-Input Suppliers Lusaka', '0211 255 310', 'Seed & fertiliser', 4.5], ['chem', $F1, 'Kafue Agro-Chemicals', '0211 262 774', 'Chemicals', 4.2],
          ['fuel', $F1, 'Chilanga Fuel Depot', '0977 410 265', 'Fuel', 4.0], ['irr', $F1, 'Zambia Irrigation Supplies', '0211 244 590', 'Irrigation & packaging', 4.1],
          ['motor', $F1, 'Great East Tractors & Spares', '0211 233 847', 'Machinery spares', 3.8], ['vet', $F2, 'Lusaka Vet & Feed Supplies', '0211 281 336', 'Veterinary & feed', 4.6],
          ['lagri', $F2, 'Lilayi Agro Dealers', '0965 118 902', 'Seed, fertiliser & chemicals', 4.0], ['lfuel', $F2, 'Chilanga Fuel Depot (Lilayi)', '0977 410 266', 'Fuel', 4.0]] as [$k, $fm, $n, $ph, $cat, $rt]) {
    $sup[$k] = $s->insert('suppliers', ['name' => $n, 'phone' => $ph, 'category' => $cat, 'rating' => $rt, 'created_at' => '2025-09-20 08:30:00', 'farm_id' => $fm]);
    $s->log($U['manager'], 'SUPPLIER_CREATE', $sup[$k], "Added supplier: {$n}", '2025-09-20 08:35:00');
}
$cus = [];
foreach ([['mill', $F1, 'Zambezi Milling Ltd', '0211 250 900', 'Lusaka, Industrial Area', 'business'], ['oil', $F1, 'Ndola Oilseed Processors', '0212 620 144', 'Ndola', 'business'],
          ['soweto', $F1, 'Soweto Market Traders', '0966 771 208', 'Soweto Market, Lusaka', 'business'], ['kab', $F1, 'Kabwata Fresh Foods', '0977 605 331', 'Kabwata, Lusaka', 'business'],
          ['coop', $F1, 'Chilanga Agro-Dealers Coop', '0211 278 645', 'Chilanga', 'business'], ['tembo', $F1, 'Mr Joseph Tembo (bulk buyer)', '0955 120 476', 'Kafue', 'individual'],
          ['kfp', $F2, 'Kafue Fresh Produce', '0966 233 019', 'Kafue', 'business'], ['walk', $F2, 'Roadside Market (walk-in)', '', 'Lilayi Road', 'individual'],
          ['lcoop', $F2, 'Chilanga Agro-Dealers Coop', '0211 278 645', 'Chilanga', 'business'], ['butch', $F2, 'Lilayi Butchery', '0977 512 830', 'Lilayi', 'business'],
          ['meat', $F2, 'Chilanga Meat Traders', '0965 442 187', 'Chilanga', 'business']] as [$k, $fm, $n, $ph, $loc, $type]) {
    $cus[$k] = $s->insert('customers', ['name' => $n, 'phone' => $ph, 'location' => $loc, 'type' => $type, 'created_at' => '2025-09-20 09:00:00', 'farm_id' => $fm]);
    $s->log($U['manager'], 'CUSTOMER_CREATE', $cus[$k], "Added customer: {$n}", '2025-09-20 09:05:00');
}
$wh = [];
foreach ([['grain', $F1, 'Main Grain Store', 300000, 'dry'], ['cold', $F1, 'Horticulture Cold Room', 25000, 'cold'], ['lstore', $F2, 'Lilayi Store', 40000, 'dry'], ['lcool', $F2, 'Lilayi Cool Room', 3000, 'cold']] as [$k, $fm, $n, $cap, $type]) {
    $wh[$k] = $s->insert('warehouses', ['farm_id' => $fm, 'name' => $n, 'capacity_kg' => $cap, 'type' => $type]);
    $s->log($U['manager'], 'WAREHOUSE_CREATE', $wh[$k], "Added warehouse: {$n}", '2025-09-20 09:10:00');
}

// ── Inventory catalogue (balances are built from real purchases and use, below) ───
foreach ([
    ['Maize seed SC 513', 'seed', 'kg', 62, 'agri', 100], ['Soya seed Lukanga', 'seed', 'kg', 24, 'agri', 200], ['Groundnut seed MGV5', 'seed', 'kg', 30, 'agri', 100],
    ['Tomato seedlings (Rodade)', 'seed', 'seedlings', 0.85, 'agri', 0], ['Onion seed (Texas Grano)', 'seed', 'kg', 1400, 'agri', 5], ['Cabbage seedlings', 'seed', 'seedlings', 0.6, 'agri', 0],
    ['Compound D (10:20:10)', 'fertilizer', 'kg', 17.5, 'agri', 1000], ['Urea (46% N)', 'fertilizer', 'kg', 15.5, 'agri', 1000], ['NPK 15:15:15', 'fertilizer', 'kg', 19, 'agri', 500], ['CAN (26% N)', 'fertilizer', 'kg', 12, 'agri', 500],
    ['Glyphosate 360 SL', 'chemical', 'L', 95, 'chem', 50], ['Atrazine 500 SC', 'chemical', 'L', 120, 'chem', 30], ['Emamectin benzoate 5% SG', 'chemical', 'kg', 1900, 'chem', 5],
    ['Cypermethrin 20% EC', 'chemical', 'L', 140, 'chem', 30], ['Mancozeb 80% WP', 'chemical', 'kg', 85, 'chem', 100], ['Chlorothalonil 720 SC', 'chemical', 'L', 260, 'chem', 20],
    ['Dimethoate 40% EC', 'chemical', 'L', 150, 'chem', 20, '2026-10-15'], ['Metalaxyl-M + Mancozeb', 'chemical', 'kg', 480, 'chem', 20],
    ['Diesel', 'fuel', 'L', 27, 'fuel', 1500], ['Harvest crates', 'tool', 'units', 45, 'irr', 100], ['Grain bags (50 kg)', 'other', 'units', 6.5, 'agri', 2000], ['Drip tape spares', 'tool', 'rolls', 850, 'irr', 6],
] as $r) $s->defItem($F1, $r[0], $r[1], $r[2], $r[3], $sup[$r[4]], $r[5], $r[6] ?? null);
foreach ([
    ['Maize seed SC 403', 'seed', 'kg', 60, 'lagri', 50], ['Rape seed', 'seed', 'kg', 320, 'lagri', 3], ['Tomato seedlings (Lilayi)', 'seed', 'seedlings', 0.9, 'lagri', 0],
    ['Compound D (10:20:10)', 'fertilizer', 'kg', 18, 'lagri', 300], ['Urea (46% N)', 'fertilizer', 'kg', 16, 'lagri', 300],
    ['Cypermethrin 20% EC', 'chemical', 'L', 145, 'lagri', 10], ['Mancozeb 80% WP', 'chemical', 'kg', 88, 'lagri', 20], ['Glyphosate 360 SL', 'chemical', 'L', 98, 'lagri', 20], ['Amitraz acaricide (cattle dip)', 'chemical', 'L', 210, 'vet', 10],
    ['Dairy meal', 'feed', 'kg', 8.2, 'vet', 500], ['Mineral lick (cattle)', 'feed', 'kg', 11, 'vet', 100], ['Goat pellets', 'feed', 'kg', 7.4, 'vet', 200], ['Hay bales', 'feed', 'bales', 55, 'vet', 30],
    ['FMD vaccine', 'veterinary', 'doses', 45, 'vet', 30, '2026-11-30'], ['Anthrax/Blackleg vaccine', 'veterinary', 'doses', 28, 'vet', 30, '2027-03-31'],
    ['Ivermectin injectable', 'veterinary', 'ml', 4.5, 'vet', 100, '2026-10-10'], ['Albendazole drench', 'veterinary', 'L', 380, 'vet', 5], ['Oxytetracycline LA', 'veterinary', 'ml', 3.2, 'vet', 100, '2026-08-31'],
    ['Diesel', 'fuel', 'L', 27, 'lfuel', 300],
] as $r) $s->defItem($F2, $r[0], $r[1], $r[2], $r[3], $sup[$r[4]], $r[5], $r[6] ?? null);

// ── Equipment ────────────────────────────────────────────────────────────────
$EQ = [];
foreach ([
    [$F1, 'tractor', 'Massey Ferguson 375 tractor', 'Tractor', '2019-03-14', 'diesel'], [$F1, 'tractor2', 'John Deere 5090E tractor', 'Tractor', '2022-08-02', 'diesel'],
    [$F1, 'plough', 'Disc plough (3-disc)', 'Implement', '2019-04-02', 'none'], [$F1, 'sprayer', 'Boom sprayer 600 L', 'Sprayer', '2021-10-11', 'none'],
    [$F1, 'sheller', 'Maize sheller', 'Processing', '2020-02-20', 'diesel'], [$F1, 'truck', 'Toyota Hilux double cab', 'Vehicle', '2021-05-05', 'diesel'],
    [$F1, 'bh', 'Borehole pump (7.5 kW)', 'Pump', '2022-01-10', 'electric'], [$F1, 'riverpump', 'River intake pump', 'Pump', '2018-06-20', 'diesel'],
    [$F2, 'ltractor', 'Ford 3610 tractor', 'Tractor', '2016-11-08', 'diesel'], [$F2, 'lsprayer', 'Knapsack sprayers (6)', 'Sprayer', '2024-02-15', 'none'],
    [$F2, 'lbh', 'Solar borehole pump', 'Pump', '2023-03-15', 'solar'], [$F2, 'ltruck', 'Toyota Hilux single cab', 'Vehicle', '2017-07-19', 'diesel'],
] as [$fm, $k, $n, $type, $pd, $fuel]) {
    $EQ[$k] = $s->insert('equipment', ['farm_id' => $fm, 'name' => $n, 'type' => $type, 'purchase_date' => $pd, 'fuel_type' => $fuel, 'created_at' => '2025-09-20 08:45:00']);
    $s->log($U['manager'], 'EQUIPMENT_CREATE', $EQ[$k], "Added equipment: {$n}", '2025-09-20 08:50:00');
}

/** Tractor/vehicle work: hours are spread over working days (max 9 h a day), fuel is taken from the diesel store. */
function machineWork(int $farm, string $eq, string $from, float $hours, string $note, ?int $operator = null, float $lph = 9.0): void {
    global $s, $EQ, $HOLIDAYS;
    $d = $from;
    while ($hours > 0.05 && $d <= $s->today) {
        $d = $s->workDay($farm, $d);
        if ($d > $s->today) return;
        if (in_array($d, $HOLIDAYS, true)) { $d = dplus($d, 1); continue; }
        $h = min($hours, 9.0) * rnd(0.85, 1.0); $h = round(min($h, $hours), 1);
        $fuel = round($h * $lph * rnd(0.9, 1.12), 1);
        $s->insert('equipment_usage_logs', ['equipment_id' => $EQ[$eq], 'date' => $d, 'hours_used' => $h, 'fuel_consumed_liters' => $fuel, 'operator_id' => $operator]);
        $s->use($farm, 'Diesel', $d, $fuel, "Fuel: {$note}", 14);
        $hours -= $h; $d = dplus($d, 1);
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// CROPS: each crop is planted after the real first rains (or by season for irrigated crops), fed and sprayed
// on a programme, harvested in batches, stored and sold at seasonal prices.
// ═══════════════════════════════════════════════════════════════════════════════
$crops = [];

function priceSeasonal(array $byMonth, string $date, float $noise = 0.06): float {
    $m = (int)date('n', strtotime($date));
    return money($byMonth[$m] * rnd(1 - $noise, 1 + $noise));
}

function growCrop(array $c): array {
    global $s, $U, $HOLIDAYS;
    $farm = $c['farm'];
    $plant = $c['plant'];
    $ha = (float)$c['ha'];
    $userMk = $c['creator'] ?? $U['agronomist'];
    $exp = dplus($plant, $c['days']);
    $status = $c['status'];
    $cropId = $s->insert('crops', ['field_id' => $c['field'], 'crop_name' => $c['name'], 'variety' => $c['variety'], 'planting_date' => $plant, 'planting_density' => $c['density'],
        'expected_harvest_date' => $exp, 'actual_harvest_date' => null, 'status' => 'growing', 'yield_kg' => null, 'created_at' => dplus($plant, -6) . ' 10:00:00']);
    $s->log($userMk, 'CROP_CREATE', $cropId, "Created crop: {$c['name']} ({$c['variety']})", ts(dplus($plant, -6)));

    foreach ($c['acts'] as $a) {
        $d = $s->workDay($farm, dplus($plant, $a['off']));
        if ($d > $s->today) continue;
        if ($status === 'failed' && isset($c['failDate']) && $d > $c['failDate']) continue;
        $s->insert('crop_activities', ['crop_id' => $cropId, 'type' => $a['type'], 'date' => $d, 'notes' => $a['note'], 'created_at' => ts($d, 15, 18)]);
        foreach ($a['use'] ?? [] as [$item, $perHa]) $s->use($farm, $item, $d, $perHa * $ha, "{$c['name']}: " . $a['note'], $U['manager'], 3, $cropId);
        if (!empty($a['mach'])) machineWork($farm, $a['eq'] ?? 'tractor', dplus($d, $a['machDelay'] ?? 0), $ha * $a['mach'], "{$c['name']} - " . $a['note'], null);
        if (!empty($a['cost'])) $s->finance($farm, 'expense', $a['costCat'] ?? 'crop_operations', $a['cost'] * $ha, $a['costNote'] ?? $a['note'], $d, $cropId, $U['manager']);
    }

    $harvests = [];
    if ($status === 'harvested') {
        $total = $c['ypha'] * $ha;
        $w = array_column($c['harv'], 1); $sum = array_sum($w);
        foreach ($c['harv'] as [$off, $wt]) {
            $d = $s->workDay($farm, dplus($plant, $off));
            if ($d > $s->today) continue;
            $qty = money($total * $wt / $sum * rnd(0.93, 1.07));
            $loss = money($qty * ($c['loss'] ?? 0.03) * rnd(0.6, 1.5));
            $grade = chance($c['gradeA'] ?? 0.75) ? 'Grade A' : 'Grade B';
            $hid = $s->insert('harvests', ['crop_id' => $cropId, 'harvest_date' => $d, 'quantity_kg' => $qty, 'grade' => $grade, 'losses_kg' => $loss, 'storage_location' => $c['storage']]);
            if (!empty($c['bags'])) $s->use($farm, 'Grain bags (50 kg)', $d, ceil($qty / 50), "Bags for {$c['name']} harvest", $U['manager'], 2, $cropId);
            if (!empty($c['crates'])) $s->use($farm, 'Harvest crates', $d, ceil($qty / 25 * 0.03), 'Crates replaced (breakage)', $U['manager'], 2, $cropId);
            $s->log($U['manager'], 'HARVEST_CREATE', $hid, "Logged harvest of {$qty} kg for Crop ID {$cropId}", ts($d, 16, 19));
            $harvests[] = ['id' => $hid, 'date' => $d, 'qty' => $qty, 'loss' => $loss];
        }
        if ($harvests) {
            $last = end($harvests)['date']; $yield = array_sum(array_column($harvests, 'qty'));
            $s->db->prepare('UPDATE crops SET status = ?, actual_harvest_date = ?, yield_kg = ? WHERE id = ?')->execute(['harvested', $last, $yield, $cropId]);
            // labour and haulage on harvest days
            foreach ($harvests as $h) {
                if (!empty($c['haulHours'])) machineWork($farm, $farm === 4 ? 'truck' : 'ltruck', $h['date'], $c['haulHours'] * min(1, $h['qty'] / 12000), "{$c['name']} haulage", null, 12.0);
            }
        }
    } elseif ($status === 'failed') {
        $s->db->prepare('UPDATE crops SET status = ? WHERE id = ?')->execute(['failed', $cropId]);
    }
    return ['id' => $cropId, 'harvests' => $harvests, 'field' => $c['field']];
}

/** Sell a crop's harvests to customers in orders spread after each harvest; store it; book paid orders to Finance like the app does. */
function sellCrop(array $crop, int $farm, array $sp): void {
    global $s, $U, $wh;
    foreach ($crop['harvests'] as $h) {
        $net = $h['qty'] - $h['loss'];
        $n = rint($sp['orders'][0], $sp['orders'][1]);
        $soldTotal = 0.0; $lastSale = null;
        for ($i = 0; $i < $n; $i++) {
            $frac = ($i === $n - 1) ? 1.0 : rnd(0.25, 0.6);
            $remaining = $net * (1 - $sp['hold']) - $soldTotal;
            $q = round($frac >= 1.0 ? $remaining : min($remaining, $net * (1 - $sp['hold']) / $n * rnd(0.7, 1.3)), 1);
            if ($q < 1) continue;
            $od = dplus($h['date'], rint($sp['delay'][0], $sp['delay'][1]));
            if ($od > $s->today) continue;
            $price = ($sp['price'])($od);
            $age = ddiff($od, $s->today);
            $status = $age > 30 ? (chance(0.06) ? 'pending' : 'delivered') : ($age > 9 ? (chance(0.5) ? 'delivered' : 'paid') : (chance(0.5) ? 'pending' : 'paid'));
            $cust = pick($sp['cust']);
            $oid = $s->insert('sales_orders', ['customer_id' => $cust, 'harvest_id' => $h['id'], 'quantity_kg' => $q, 'unit_price' => $price, 'status' => $status, 'order_date' => $od, 'farm_id' => $farm]);
            $s->log($U['manager'], 'SALES_ORDER_CREATE', $oid, "Created sales order #{$oid}", ts($od));
            if ($status !== 'pending') $s->finance($farm, 'income', 'crop_sales', $q * $price, "Payment for Sales Order #{$oid}", $od, $crop['id'], $U['accountant']);
            if (!empty($sp['transport'])) $s->finance($farm, 'expense', 'transport', $q * $price * $sp['transport'] * rnd(0.8, 1.2), "Delivery of order #{$oid}", $od, $crop['id'], $U['manager']);
            $soldTotal += $q; $lastSale = max($lastSale ?? $od, $od);
        }
        $spoil = money($net * $sp['spoil'] * rnd(0.5, 1.5));
        $left = round($net - $soldTotal - $spoil, 2);
        if ($soldTotal > 0) $s->insert('warehouse_stock', ['warehouse_id' => $wh[$sp['wh']], 'harvest_id' => $h['id'], 'quantity_kg' => round($soldTotal, 2), 'date_in' => $h['date'], 'date_out' => $lastSale, 'spoilage_kg' => 0]);
        if ($left > 1 || $spoil > 0) $s->insert('warehouse_stock', ['warehouse_id' => $wh[$sp['wh']], 'harvest_id' => $h['id'], 'quantity_kg' => max($left, 0), 'date_in' => $h['date'], 'date_out' => null, 'spoilage_kg' => $spoil]);
    }
}

// Season facts taken from the real weather
$rainSeason = $s->rainSum($F1, '2025-11-15', '2026-03-31');
$dryJanFeb  = $s->longestDry($F1, '2026-01-01', '2026-02-28');
$maizeF = clamp(0.62 + 0.38 * $rainSeason / 650, 0.7, 1.05) * ($dryJanFeb > 12 ? 0.93 : 1.0);
$plantShan  = $s->plantingDate($F1, '2025-11-01');
$plantLil   = dplus($s->plantingDate($F2, '2025-11-01'), 3);
echo "Season rain (15 Nov-31 Mar): " . round($rainSeason) . " mm, longest dry spell Jan-Feb: {$dryJanFeb} days, maize yield factor " . round($maizeF, 2) . ", planting {$plantShan}\n";

$maizeSale = ['orders' => [3, 5], 'delay' => [7, 140], 'hold' => 0.12, 'spoil' => 0.004, 'wh' => 'grain', 'cust' => [$cus['mill'], $cus['mill'], $cus['tembo']],
    'price' => function ($d) { return priceSeasonal([1 => 6.1, 2 => 6.2, 3 => 5.9, 4 => 5.0, 5 => 4.8, 6 => 5.0, 7 => 5.5, 8 => 5.9, 9 => 6.2, 10 => 6.3, 11 => 6.4, 12 => 6.3], $d); }];

// Maize, Shantumbu (30 ha, rain-fed): the big grain crop
$maize = growCrop(['farm' => $F1, 'field' => $fld['maize'], 'name' => 'Maize', 'variety' => 'SC 513', 'plant' => $plantShan, 'days' => 148, 'ha' => 30, 'density' => '75 x 25 cm, 1 plant/station', 'status' => 'harvested',
    'ypha' => 7000 * $maizeF, 'bags' => true, 'loss' => 0.03, 'gradeA' => 0.8, 'storage' => 'Main Grain Store', 'haulHours' => 6,
    'harv' => [[148, 0.2], [153, 0.25], [158, 0.25], [164, 0.2], [170, 0.1]],
    'acts' => [
        ['off' => -14, 'type' => 'other', 'note' => 'Land preparation: ploughing and discing', 'mach' => 1.6, 'machDelay' => 0, 'use' => [['Glyphosate 360 SL', 2]]],
        ['off' => 0, 'type' => 'fertilizer', 'note' => 'Planting with basal Compound D (250 kg/ha)', 'use' => [['Maize seed SC 513', 25], ['Compound D (10:20:10)', 250]], 'mach' => 0.9],
        ['off' => 7, 'type' => 'spray', 'note' => 'Pre-emergence herbicide (atrazine)', 'use' => [['Atrazine 500 SC', 3]], 'mach' => 0.25, 'eq' => 'tractor2'],
        ['off' => 24, 'type' => 'weeding', 'note' => 'First weeding (hand hoe, casual gang)', 'cost' => 260, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
        ['off' => 35, 'type' => 'fertilizer', 'note' => 'Top dressing with urea (200 kg/ha)', 'use' => [['Urea (46% N)', 200]]],
        ['off' => 52, 'type' => 'weeding', 'note' => 'Second weeding', 'cost' => 220, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
    ]]);
sellCrop($maize, $F1, $maizeSale);
$crops['maize'] = $maize;

// Soya beans on the Tomato Field (50 ha): a legume before this month's tomatoes
$soyaPlant = dplus($plantShan, 9);
$soyaF = clamp(0.65 + 0.35 * $rainSeason / 650, 0.72, 1.05);
$soya = growCrop(['farm' => $F1, 'field' => $fld['tomato'], 'name' => 'Soya beans', 'variety' => 'Lukanga', 'plant' => $soyaPlant, 'days' => 118, 'ha' => 50, 'density' => '45 x 5 cm', 'status' => 'harvested',
    'ypha' => 2500 * $soyaF, 'bags' => true, 'loss' => 0.025, 'gradeA' => 0.85, 'storage' => 'Main Grain Store', 'haulHours' => 8,
    'harv' => [[118, 0.3], [122, 0.3], [126, 0.25], [131, 0.15]],
    'acts' => [
        ['off' => -10, 'type' => 'other', 'note' => 'Land preparation and burn-down', 'mach' => 1.4, 'use' => [['Glyphosate 360 SL', 2]]],
        ['off' => 0, 'type' => 'fertilizer', 'note' => 'Planting with basal fertiliser (100 kg/ha)', 'use' => [['Soya seed Lukanga', 80], ['Compound D (10:20:10)', 100]], 'mach' => 0.8],
        ['off' => 21, 'type' => 'weeding', 'note' => 'Weeding', 'cost' => 240, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
        ['off' => 60, 'type' => 'spray', 'note' => 'Preventive fungicide against soya rust (mancozeb)', 'use' => [['Mancozeb 80% WP', 2]], 'mach' => 0.25, 'eq' => 'tractor2'],
    ]]);
sellCrop($soya, $F1, ['orders' => [3, 5], 'delay' => [5, 135], 'hold' => 0.10, 'spoil' => 0.003, 'wh' => 'grain', 'cust' => [$cus['oil']],
    'price' => function ($d) { return priceSeasonal([1 => 13.8, 2 => 13.9, 3 => 13.5, 4 => 12.6, 5 => 12.8, 6 => 13.1, 7 => 13.6, 8 => 14.0, 9 => 14.2, 10 => 14.4, 11 => 14.0, 12 => 13.9], $d); }]);
$crops['soya'] = $soya;

// Groundnuts (12 ha)
$gnut = growCrop(['farm' => $F1, 'field' => $fld['gnut'], 'name' => 'Groundnuts', 'variety' => 'MGV5', 'plant' => dplus($plantShan, 12), 'days' => 125, 'ha' => 12, 'density' => '45 x 15 cm', 'status' => 'harvested',
    'ypha' => 1150 * clamp(0.7 + 0.3 * $rainSeason / 650, 0.72, 1.05), 'bags' => true, 'loss' => 0.05, 'gradeA' => 0.7, 'storage' => 'Main Grain Store',
    'harv' => [[125, 0.4], [131, 0.4], [137, 0.2]],
    'acts' => [
        ['off' => -8, 'type' => 'other', 'note' => 'Ploughing and ridging', 'mach' => 1.5],
        ['off' => 0, 'type' => 'other', 'note' => 'Planting shelled seed (100 kg/ha)', 'use' => [['Groundnut seed MGV5', 100]]],
        ['off' => 20, 'type' => 'weeding', 'note' => 'First weeding', 'cost' => 250, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
        ['off' => 45, 'type' => 'weeding', 'note' => 'Second weeding and earthing up', 'cost' => 230, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
    ]]);
sellCrop($gnut, $F1, ['orders' => [3, 4], 'delay' => [7, 140], 'hold' => 0.08, 'spoil' => 0.012, 'wh' => 'grain', 'cust' => [$cus['oil'], $cus['coop']],
    'price' => function ($d) { return priceSeasonal([1 => 24, 2 => 24, 3 => 23, 4 => 22, 5 => 22.5, 6 => 24, 7 => 25.5, 8 => 26, 9 => 26, 10 => 26.5, 11 => 25, 12 => 24.5], $d); }]);
$crops['gnut'] = $gnut;

// Tomatoes A, Horticulture Block (8 ha, drip): planted before the rains, harvested through the wet season
$wetTom = $s->rainyDays($F1, '2025-12-10', '2026-02-05');
$tomF = clamp(0.95 - 0.006 * $wetTom, 0.6, 0.9);
$tomA = growCrop(['farm' => $F1, 'field' => $fld['hort'], 'name' => 'Tomatoes', 'variety' => 'Rodade', 'plant' => '2025-09-24', 'days' => 84, 'ha' => 8, 'density' => '100 x 40 cm, drip', 'status' => 'harvested',
    'ypha' => 24000 * $tomF, 'crates' => true, 'loss' => 0.07, 'gradeA' => 0.62, 'storage' => 'Horticulture Cold Room', 'haulHours' => 4,
    'harv' => [[84, 3], [88, 4], [91, 5], [95, 6], [98, 7], [102, 8], [105, 8], [109, 8], [112, 7], [116, 6], [119, 5], [123, 4], [126, 3], [130, 2]],
    'acts' => [
        ['off' => -3, 'type' => 'other', 'note' => 'Bed preparation and drip line laying', 'mach' => 2.0, 'use' => [['Drip tape spares', 0.5]]],
        ['off' => 0, 'type' => 'other', 'note' => 'Transplanting seedlings (25,000/ha) with basal NPK', 'use' => [['Tomato seedlings (Rodade)', 25000], ['NPK 15:15:15', 600]]],
        ['off' => 14, 'type' => 'weeding', 'note' => 'Weeding and staking', 'cost' => 900, 'costCat' => 'labour_casual', 'costNote' => 'Casual gang: weeding and staking, per hectare'],
        ['off' => 30, 'type' => 'fertilizer', 'note' => 'Top dressing with CAN (300 kg/ha)', 'use' => [['CAN (26% N)', 300]]],
        ['off' => 45, 'type' => 'spray', 'note' => 'Fortnightly protectant spray (mancozeb)', 'use' => [['Mancozeb 80% WP', 2]], 'mach' => 0.3, 'eq' => 'tractor2'],
        ['off' => 60, 'type' => 'spray', 'note' => 'Fortnightly protectant spray (mancozeb)', 'use' => [['Mancozeb 80% WP', 2]], 'mach' => 0.3, 'eq' => 'tractor2'],
        ['off' => 75, 'type' => 'spray', 'note' => 'Protectant spray and insect control (cypermethrin)', 'use' => [['Mancozeb 80% WP', 2], ['Cypermethrin 20% EC', 0.4]], 'mach' => 0.3, 'eq' => 'tractor2'],
    ]]);
sellCrop($tomA, $F1, ['orders' => [3, 5], 'delay' => [0, 6], 'hold' => 0.0, 'spoil' => 0.03, 'wh' => 'cold', 'cust' => [$cus['soweto'], $cus['kab'], $cus['soweto']], 'transport' => 0.05,
    'price' => function ($d) { return priceSeasonal([1 => 16.5, 2 => 14, 3 => 11, 4 => 10, 5 => 9.5, 6 => 9, 7 => 9.5, 8 => 10, 9 => 11, 10 => 12.5, 11 => 14, 12 => 18], $d, 0.1); }]);
$crops['tomA'] = $tomA;

// Cabbage after the tomatoes (4 ha)
$cab = growCrop(['farm' => $F1, 'field' => $fld['hort'], 'name' => 'Cabbage', 'variety' => 'Copenhagen Market', 'plant' => '2026-02-24', 'days' => 80, 'ha' => 4, 'density' => '60 x 45 cm', 'status' => 'harvested',
    'ypha' => 30000 * 0.9, 'crates' => true, 'loss' => 0.05, 'gradeA' => 0.7, 'storage' => 'Horticulture Cold Room',
    'harv' => [[80, 0.35], [85, 0.4], [91, 0.25]],
    'acts' => [
        ['off' => -5, 'type' => 'other', 'note' => 'Bed preparation', 'mach' => 1.5],
        ['off' => 0, 'type' => 'other', 'note' => 'Transplanting seedlings with basal NPK', 'use' => [['Cabbage seedlings', 30000], ['NPK 15:15:15', 500]]],
        ['off' => 21, 'type' => 'fertilizer', 'note' => 'Top dressing with CAN', 'use' => [['CAN (26% N)', 250]]],
        ['off' => 35, 'type' => 'spray', 'note' => 'Caterpillar control (cypermethrin)', 'use' => [['Cypermethrin 20% EC', 0.5]], 'mach' => 0.3, 'eq' => 'tractor2'],
    ]]);
sellCrop($cab, $F1, ['orders' => [3, 4], 'delay' => [0, 8], 'hold' => 0.0, 'spoil' => 0.04, 'wh' => 'cold', 'cust' => [$cus['soweto'], $cus['kab']], 'transport' => 0.05,
    'price' => function ($d) { return priceSeasonal([1 => 6, 2 => 6, 3 => 5.5, 4 => 5.2, 5 => 5, 6 => 5.4, 7 => 6, 8 => 6.5, 9 => 6.5, 10 => 6, 11 => 6, 12 => 6.2], $d, 0.1); }]);
$crops['cab'] = $cab;

// Onions on the same block (8 ha): still growing, harvest due next week
$onion = growCrop(['farm' => $F1, 'field' => $fld['hort'], 'name' => 'Onions', 'variety' => 'Texas Grano', 'plant' => '2026-05-30', 'days' => 120, 'ha' => 8, 'density' => '30 x 10 cm, 4 rows/bed', 'status' => 'growing',
    'acts' => [
        ['off' => -45, 'type' => 'other', 'note' => 'Nursery seedbed sown (32 kg seed)', 'use' => [['Onion seed (Texas Grano)', 4]]],
        ['off' => -6, 'type' => 'other', 'note' => 'Bed preparation', 'mach' => 1.5],
        ['off' => 0, 'type' => 'fertilizer', 'note' => 'Transplanting with basal NPK (400 kg/ha)', 'use' => [['NPK 15:15:15', 400]]],
        ['off' => 21, 'type' => 'weeding', 'note' => 'Weeding', 'cost' => 800, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
        ['off' => 35, 'type' => 'fertilizer', 'note' => 'Top dressing with CAN (250 kg/ha)', 'use' => [['CAN (26% N)', 250]]],
        ['off' => 60, 'type' => 'spray', 'note' => 'Fungicide against purple blotch', 'use' => [['Chlorothalonil 720 SC', 2]], 'mach' => 0.3, 'eq' => 'tractor2'],
        ['off' => 80, 'type' => 'weeding', 'note' => 'Second weeding', 'cost' => 700, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding gang, per hectare'],
        ['off' => 95, 'type' => 'spray', 'note' => 'Aphid control (dimethoate)', 'use' => [['Dimethoate 40% EC', 0.8]], 'mach' => 0.3, 'eq' => 'tractor2'],
    ]]);
$crops['onion'] = $onion;

// Lilayi: maize (10 ha, lower input)
$lmaize = growCrop(['farm' => $F2, 'field' => $fld['lmaize'], 'name' => 'Maize', 'variety' => 'SC 403', 'plant' => $plantLil, 'days' => 145, 'ha' => 10, 'density' => '75 x 25 cm', 'status' => 'harvested',
    'ypha' => 4600 * $maizeF, 'loss' => 0.04, 'gradeA' => 0.65, 'storage' => 'Lilayi Store', 'creator' => $U['manager'],
    'harv' => [[147, 0.4], [153, 0.35], [160, 0.25]],
    'acts' => [
        ['off' => -10, 'type' => 'other', 'note' => 'Ploughing and burn-down', 'mach' => 1.8, 'eq' => 'ltractor', 'use' => [['Glyphosate 360 SL', 2]]],
        ['off' => 0, 'type' => 'fertilizer', 'note' => 'Planting with basal Compound D (200 kg/ha)', 'use' => [['Maize seed SC 403', 25], ['Compound D (10:20:10)', 200]]],
        ['off' => 25, 'type' => 'weeding', 'note' => 'Weeding', 'cost' => 240, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding, per hectare'],
        ['off' => 35, 'type' => 'fertilizer', 'note' => 'Top dressing with urea (150 kg/ha)', 'use' => [['Urea (46% N)', 150]]],
    ]]);
sellCrop($lmaize, $F2, ['orders' => [1, 3], 'delay' => [10, 140], 'hold' => 0.25, 'spoil' => 0.006, 'wh' => 'lstore', 'cust' => [$cus['lcoop'], $cus['walk']],
    'price' => function ($d) { return priceSeasonal([1 => 6.0, 2 => 6.1, 3 => 5.8, 4 => 4.9, 5 => 4.7, 6 => 4.9, 7 => 5.4, 8 => 5.8, 9 => 6.1, 10 => 6.2, 11 => 6.3, 12 => 6.2], $d, 0.08); }]);
$crops['lmaize'] = $lmaize;

// Lilayi Home Plot: rape three times a year, dry-season tomatoes, a failed bean crop
foreach ([['2025-10-03', 3, 'Rape'], ['2026-01-14', 3, 'Rape'], ['2026-06-08', 3, 'Rape']] as $i => [$pd, $ha, $nm]) {
    $r = growCrop(['farm' => $F2, 'field' => $fld['home'], 'name' => 'Rape', 'variety' => 'Giant', 'plant' => $pd, 'days' => 38, 'ha' => 1.2, 'density' => 'broadcast in beds', 'status' => 'harvested', 'creator' => $U['manager'],
        'ypha' => 11000 * rnd(0.85, 1.05), 'loss' => 0.06, 'gradeA' => 0.75, 'storage' => 'Lilayi Cool Room', 'harv' => [[38, 3], [45, 3], [52, 2], [59, 2], [66, 1]],
        'acts' => [['off' => 0, 'type' => 'other', 'note' => 'Sowing (4 kg/ha) after bed preparation', 'use' => [['Rape seed', 4]]], ['off' => 20, 'type' => 'fertilizer', 'note' => 'Top dressing with urea', 'use' => [['Urea (46% N)', 120]]]]]);
    sellCrop($r, $F2, ['orders' => [2, 3], 'delay' => [0, 4], 'hold' => 0.0, 'spoil' => 0.05, 'wh' => 'lcool', 'cust' => [$cus['kfp'], $cus['walk']], 'transport' => 0.04,
        'price' => function ($d) { return priceSeasonal([1 => 7.5, 2 => 7, 3 => 6.5, 4 => 6.5, 5 => 7, 6 => 7.5, 7 => 8, 8 => 8.5, 9 => 8.5, 10 => 8, 11 => 7.5, 12 => 7.5], $d, 0.1); }]);
    $crops['rape' . $i] = $r;
}
$ltom = growCrop(['farm' => $F2, 'field' => $fld['home'], 'name' => 'Tomatoes', 'variety' => 'Rodade', 'plant' => '2026-04-28', 'days' => 88, 'ha' => 2, 'density' => '100 x 40 cm, drip', 'status' => 'harvested', 'creator' => $U['manager'],
    'ypha' => 21000 * 0.95, 'loss' => 0.06, 'gradeA' => 0.7, 'storage' => 'Lilayi Cool Room', 'haulHours' => 2,
    'harv' => [[88, 3], [92, 4], [96, 5], [100, 6], [104, 6], [108, 5], [112, 4], [116, 3]],
    'acts' => [
        ['off' => 0, 'type' => 'other', 'note' => 'Transplanting with basal Compound D', 'use' => [['Tomato seedlings (Lilayi)', 25000], ['Compound D (10:20:10)', 500]]],
        ['off' => 21, 'type' => 'weeding', 'note' => 'Weeding and staking', 'cost' => 900, 'costCat' => 'labour_casual', 'costNote' => 'Casual gang, per hectare'],
        ['off' => 35, 'type' => 'fertilizer', 'note' => 'Top dressing with urea', 'use' => [['Urea (46% N)', 250]]],
        ['off' => 45, 'type' => 'spray', 'note' => 'Protectant spray (mancozeb)', 'use' => [['Mancozeb 80% WP', 2]], 'eq' => 'lsprayer'],
        ['off' => 60, 'type' => 'spray', 'note' => 'Protectant spray (mancozeb)', 'use' => [['Mancozeb 80% WP', 2]], 'eq' => 'lsprayer'],
    ]]);
sellCrop($ltom, $F2, ['orders' => [3, 4], 'delay' => [0, 5], 'hold' => 0.0, 'spoil' => 0.035, 'wh' => 'lcool', 'cust' => [$cus['kfp'], $cus['walk']], 'transport' => 0.05,
    'price' => function ($d) { return priceSeasonal([7 => 9.5, 8 => 10.5, 9 => 12, 6 => 9, 5 => 9], $d, 0.1); }]);
$crops['ltom'] = $ltom;

$beans = growCrop(['farm' => $F2, 'field' => $fld['home'], 'name' => 'Sugar beans', 'variety' => 'Kabulangeti', 'plant' => '2026-01-20', 'days' => 90, 'ha' => 1.5, 'density' => '45 x 10 cm', 'status' => 'failed',
    'failDate' => '2026-03-02', 'creator' => $U['manager'],
    'acts' => [['off' => 0, 'type' => 'other', 'note' => 'Planting', 'use' => []], ['off' => 20, 'type' => 'weeding', 'note' => 'Weeding', 'cost' => 240, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding, per hectare'],
               ['off' => 40, 'type' => 'other', 'note' => 'Waterlogging after heavy rain: crop lost, field drained and abandoned']]]);
$crops['beans'] = $beans;

// Napier fodder on the paddock (still growing, never sold)
$napier = growCrop(['farm' => $F2, 'field' => $fld['paddock'], 'name' => 'Napier grass', 'variety' => 'Bana', 'plant' => '2025-12-12', 'days' => 90, 'ha' => 12, 'density' => 'cuttings at 90 x 60 cm', 'status' => 'growing', 'creator' => $U['manager'],
    'acts' => [['off' => 0, 'type' => 'other', 'note' => 'Planting cuttings after the first good rains'], ['off' => 30, 'type' => 'weeding', 'note' => 'Weeding', 'cost' => 200, 'costCat' => 'labour_casual', 'costNote' => 'Casual weeding, per hectare'],
               ['off' => 45, 'type' => 'fertilizer', 'note' => 'Top dressing with urea (100 kg/ha)', 'use' => [['Urea (46% N)', 100]]]]]);
$db->prepare('UPDATE crops SET expected_harvest_date = NULL WHERE id = ?')->execute([$napier['id']]);   // perennial fodder: cut repeatedly, no single harvest date
$crops['napier'] = $napier;

// ═══════════════════════════════════════════════════════════════════════════════
// IRRIGATION (schedules follow the real weather: no watering after rain)
// ═══════════════════════════════════════════════════════════════════════════════
$sys = [];
$sys['hort']   = $s->insert('irrigation_systems', ['field_id' => $fld['hort'], 'type' => 'drip', 'water_source' => 'Borehole (electric pump)', 'status' => 'active', 'created_at' => '2025-09-20 08:00:00']);
$sys['hort2']  = $s->insert('irrigation_systems', ['field_id' => $fld['hort'], 'type' => 'sprinkler', 'water_source' => 'Borehole (electric pump)', 'status' => 'maintenance', 'created_at' => '2025-09-20 08:00:00']);
$sys['tomato'] = $s->insert('irrigation_systems', ['field_id' => $fld['tomato'], 'type' => 'sprinkler', 'water_source' => 'River intake (diesel pump)', 'status' => 'active', 'created_at' => '2025-09-20 08:00:00']);
$sys['home']   = $s->insert('irrigation_systems', ['field_id' => $fld['home'], 'type' => 'drip', 'water_source' => 'Borehole (solar pump)', 'status' => 'active', 'created_at' => '2025-09-20 08:00:00']);

/** Irrigate a system between two dates: skip days with rain in the last 2 days; volume from the duration and the system's flow. */
function irrigate(int $farm, int $sysId, string $from, string $to, int $every, int $minutes, float $lph, float $costPerHour, ?string $pumpEq = null, float $dieselLph = 0.0): void {
    global $s, $HOLIDAYS;
    $n = 0;
    for ($d = $from; $d <= min($to, $s->today); $d = dplus($d, 1)) {
        if (($n++ % $every) !== 0) continue;
        if ($s->rain($farm, $d) + $s->rain($farm, dplus($d, -1)) >= 4) continue;
        $min = (int)round($minutes * rnd(0.85, 1.15) / 5) * 5;
        $hours = $min / 60;
        $s->insert('irrigation_schedules', ['system_id' => $sysId, 'scheduled_date' => $d, 'duration_minutes' => $min, 'water_used_liters' => round($hours * $lph * rnd(0.95, 1.05), 0),
            'cost' => money($hours * $costPerHour * rnd(0.95, 1.08)), 'created_at' => dplus($d, -1) . ' 17:00:00']);
        if ($pumpEq) {
            global $EQ;
            $fuel = round($hours * $dieselLph, 1);
            $s->insert('equipment_usage_logs', ['equipment_id' => $EQ[$pumpEq], 'date' => $d, 'hours_used' => round($hours, 2), 'fuel_consumed_liters' => $fuel, 'operator_id' => null]);
            if ($fuel > 0) $s->use($farm, 'Diesel', $d, $fuel, 'Fuel: irrigation pump', 14);
        }
    }
}
irrigate($F1, $sys['hort'], '2025-09-24', '2026-02-02', 1, 150, 100000, 42, 'bh');       // tomatoes under drip
irrigate($F1, $sys['hort'], '2026-02-24', '2026-05-24', 2, 130, 100000, 42, 'bh');       // cabbage
irrigate($F1, $sys['hort'], '2026-05-30', $s->today, 1, 170, 100000, 42, 'bh');         // onions through the dry season
irrigate($F1, $sys['tomato'], '2026-09-14', $s->today, 1, 100, 1500000, 0, 'riverpump', 34);   // newly planted tomatoes
irrigate($F1, $sys['tomato'], '2026-01-25', '2026-02-28', 6, 300, 1500000, 0, 'riverpump', 34);  // soya rescue watering in the dry spell
irrigate($F2, $sys['home'], '2025-10-03', '2025-11-10', 1, 120, 50000, 0);
irrigate($F2, $sys['home'], '2026-04-28', '2026-09-12', 1, 120, 50000, 0);                // dry-season tomatoes and rape
// electricity for the borehole is booked monthly by the accountant
$energy = $s->q("SELECT DATE_FORMAT(scheduled_date,'%Y-%m') m, SUM(cost) c FROM irrigation_schedules WHERE system_id IN (?,?) AND cost > 0 GROUP BY m ORDER BY m", [$sys['hort'], $sys['hort2']]);
foreach ($energy as $e) {
    $end = min(date('Y-m-t', strtotime($e['m'] . '-01')), $s->today);
    if ($end < $s->today) $s->finance($F1, 'expense', 'utilities', (float)$e['c'] * 1.6, 'Electricity: borehole pump ' . $e['m'] . ' (energy plus standing charge)', $end, null, $U['accountant']);
}

// ═══════════════════════════════════════════════════════════════════════════════
// PEST & DISEASE (dates chosen from the real weather where it drives the problem)
// ═══════════════════════════════════════════════════════════════════════════════
function wetSpell(int $farm, string $from, string $to): ?string {
    global $s;
    for ($d = $from; $d <= $to; $d = dplus($d, 1)) if ($s->rainyDays($farm, dplus($d, -4), $d) >= 3 && $s->avgRh($farm, dplus($d, -4), $d) >= 70) return $d;
    return null;
}
function dryAfter(int $farm, string $from, string $to, int $days = 5): ?string {
    global $s;
    for ($d = $from; $d <= $to; $d = dplus($d, 1)) if ($s->rainyDays($farm, dplus($d, -($days - 1)), $d, 1.0) === 0) return $d;
    return null;
}
function pestReport(array $p): int {
    global $s, $U;
    $treated = $p['treat'] ?? null;
    $tdate = $treated ? ($p['tdate'] ?? dplus($p['date'], 1)) : null;
    $cost = $p['cost'] ?? 0;
    if (!empty($p['use'])) foreach ($p['use'] as [$farmId, $item, $qty]) $s->use($farmId, $item, $tdate ?? $p['date'], $qty, 'Pest control: ' . $p['name'], $U['agronomist'], 2);
    $id = $s->insert('pest_disease_reports', ['field_id' => $p['field'] ?? null, 'animal_id' => $p['animal'] ?? null, 'type' => $p['type'], 'name' => $p['name'], 'severity' => $p['sev'], 'date' => $p['date'],
        'control_measure' => $p['measure'] ?? null, 'resolved' => $p['resolved'] ?? 1, 'treatment_type' => $treated, 'treatment_details' => $p['details'] ?? null, 'treatment_date' => $tdate,
        'treatment_cost' => $cost, 'followup_date' => $p['follow'] ?? null, 'outcome' => $p['outcome'] ?? null, 'finance_transaction_id' => null, 'created_at' => ts($p['date'], 8, 12)]);
    $s->log($U['agronomist'], 'PEST_REPORT_CREATE', $id, "Reported {$p['type']}: {$p['name']} ({$p['sev']})", ts($p['date'], 8, 12));
    if ($cost > 0 && $tdate) {
        $fid = $s->finance($p['farm'], 'expense', 'Pest & Disease Control', $cost, "Treatment: {$p['name']}" . (!empty($p['details']) ? ' - ' . $p['details'] : ''), $tdate, $p['crop'] ?? null, $U['manager']);
        $s->db->prepare('UPDATE pest_disease_reports SET finance_transaction_id = ? WHERE id = ?')->execute([$fid, $id]);
    }
    return $id;
}
$fawDate = dryAfter($F1, dplus($plantShan, 18), dplus($plantShan, 50), 5) ?? dplus($plantShan, 30);
pestReport(['farm' => $F1, 'field' => $fld['maize'], 'crop' => $maize['id'], 'type' => 'pest', 'name' => 'Fall armyworm', 'sev' => 'high', 'date' => $fawDate, 'measure' => 'Scouted 20% of plants with whorl damage; sprayed the same week',
    'treat' => 'chemical', 'details' => 'Emamectin benzoate 300 g/ha, evening application, whorl-directed', 'cost' => 3200, 'use' => [[$F1, 'Emamectin benzoate 5% SG', 9]], 'follow' => dplus($fawDate, 3), 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['maize'], 'crop' => $maize['id'], 'type' => 'pest', 'name' => 'Fall armyworm', 'sev' => 'medium', 'date' => dplus($fawDate, 16), 'measure' => 'Second wave on the field edges',
    'treat' => 'chemical', 'details' => 'Cypermethrin spot spray on the affected edges', 'cost' => 900, 'use' => [[$F1, 'Cypermethrin 20% EC', 12]], 'follow' => dplus($fawDate, 19), 'outcome' => 'partial', 'resolved' => 1]);
$gls = wetSpell($F1, '2026-01-25', '2026-03-05') ?? '2026-02-10';
pestReport(['farm' => $F1, 'field' => $fld['maize'], 'crop' => $maize['id'], 'type' => 'disease', 'name' => 'Grey leaf spot', 'sev' => 'medium', 'date' => $gls, 'measure' => 'Lesions on lower leaves after a wet week',
    'treat' => 'chemical', 'details' => 'Mancozeb 2 kg/ha', 'cost' => 1400, 'use' => [[$F1, 'Mancozeb 80% WP', 60]], 'follow' => dplus($gls, 7), 'outcome' => 'partial', 'resolved' => 1]);
$eb = wetSpell($F1, '2025-11-05', '2025-12-31') ?? '2025-11-20';
pestReport(['farm' => $F1, 'field' => $fld['hort'], 'crop' => $tomA['id'], 'type' => 'disease', 'name' => 'Early blight', 'sev' => 'medium', 'date' => $eb, 'measure' => 'Dark rings on lower leaves, first rains of the season',
    'treat' => 'chemical', 'details' => 'Mancozeb plus removal of infected lower leaves', 'cost' => 1800, 'use' => [[$F1, 'Mancozeb 80% WP', 32]], 'follow' => dplus($eb, 5), 'outcome' => 'effective', 'resolved' => 1]);
$lb = wetSpell($F1, '2025-12-28', '2026-02-05') ?? '2026-01-15';
pestReport(['farm' => $F1, 'field' => $fld['hort'], 'crop' => $tomA['id'], 'type' => 'disease', 'name' => 'Late blight', 'sev' => 'high', 'date' => $lb, 'measure' => 'Water-soaked patches spreading fast after 4 rainy days; harvest continued on healthy blocks',
    'treat' => 'chemical', 'details' => 'Metalaxyl-M + mancozeb every 5 days for three rounds', 'cost' => 2600, 'use' => [[$F1, 'Metalaxyl-M + Mancozeb', 16]], 'follow' => dplus($lb, 3), 'outcome' => 'partial', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['hort'], 'crop' => $tomA['id'], 'type' => 'pest', 'name' => 'Red spider mite', 'sev' => 'medium', 'date' => '2025-10-27', 'measure' => 'Stippled leaves during the hot dry weeks',
    'treat' => 'organic', 'details' => 'Neem oil + soap spray, twice a week', 'cost' => 650, 'follow' => '2025-11-01', 'outcome' => 'partial', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['hort'], 'crop' => $cab['id'], 'type' => 'pest', 'name' => 'Diamondback moth', 'sev' => 'medium', 'date' => '2026-03-30', 'measure' => 'Windowing on young leaves',
    'treat' => 'biological', 'details' => 'Bacillus thuringiensis sprays, weekly', 'cost' => 1100, 'follow' => '2026-04-06', 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['hort'], 'crop' => $cab['id'], 'type' => 'pest', 'name' => 'Aphids', 'sev' => 'low', 'date' => '2026-04-14', 'measure' => 'Colonies on outer leaves',
    'treat' => 'manual', 'details' => 'Hand removal and soapy water wash', 'cost' => 0, 'follow' => '2026-04-19', 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['gnut'], 'crop' => $gnut['id'], 'type' => 'pest', 'name' => 'Aphids', 'sev' => 'medium', 'date' => '2026-01-24', 'measure' => 'Colonies on young shoots (vector of rosette)',
    'treat' => 'chemical', 'details' => 'Dimethoate 1 L/ha', 'cost' => 700, 'use' => [[$F1, 'Dimethoate 40% EC', 12]], 'follow' => '2026-01-29', 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['gnut'], 'crop' => $gnut['id'], 'type' => 'disease', 'name' => 'Groundnut rosette', 'sev' => 'medium', 'date' => '2026-02-12', 'measure' => 'About 3% of plants stunted and mottled',
    'treat' => 'manual', 'details' => 'Rogued infected plants and burned them', 'cost' => 350, 'follow' => '2026-02-19', 'outcome' => 'partial', 'resolved' => 1]);
pestReport(['farm' => $F1, 'field' => $fld['tomato'], 'crop' => $soya['id'], 'type' => 'disease', 'name' => 'Soybean rust', 'sev' => 'medium', 'date' => '2026-03-14', 'measure' => 'Pustules on lower leaves in a humid week',
    'treat' => 'chemical', 'details' => 'Mancozeb protectant spray across the field', 'cost' => 2100, 'use' => [[$F1, 'Mancozeb 80% WP', 100]], 'follow' => '2026-03-21', 'outcome' => 'partial', 'resolved' => 1]);
// Open now: onion aphids (treatment planned) and a follow-up coming due
pestReport(['farm' => $F1, 'field' => $fld['hort'], 'crop' => $onion['id'], 'type' => 'pest', 'name' => 'Aphids', 'sev' => 'medium', 'date' => '2026-09-12', 'measure' => 'Colonies in the leaf axils; watching thresholds',
    'treat' => 'chemical', 'details' => 'Dimethoate applied 13 Sep', 'tdate' => '2026-09-13', 'cost' => 480, 'use' => [[$F1, 'Dimethoate 40% EC', 6]], 'follow' => '2026-09-22', 'outcome' => 'pending', 'resolved' => 0]);
// Lilayi
pestReport(['farm' => $F2, 'field' => $fld['lmaize'], 'crop' => $lmaize['id'], 'type' => 'pest', 'name' => 'Stalk borer', 'sev' => 'low', 'date' => dplus($plantLil, 38), 'measure' => 'Dead hearts in about 2% of plants',
    'treat' => 'manual', 'details' => 'Removed and destroyed affected plants; sand + ash into whorls', 'cost' => 0, 'follow' => dplus($plantLil, 45), 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F2, 'field' => $fld['lmaize'], 'crop' => $lmaize['id'], 'type' => 'disease', 'name' => 'Maize streak virus', 'sev' => 'low', 'date' => dplus($plantLil, 52), 'measure' => 'Streaking on a few young plants',
    'treat' => 'manual', 'details' => 'Rogued affected plants', 'cost' => 0, 'follow' => dplus($plantLil, 60), 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F2, 'field' => $fld['paddock'], 'crop' => $napier['id'], 'type' => 'pest', 'name' => 'African armyworm', 'sev' => 'high', 'date' => '2025-12-30', 'measure' => 'Caterpillars stripping the new grass after the first storms',
    'treat' => 'chemical', 'details' => 'Cypermethrin 400 ml/ha over the whole paddock', 'cost' => 1500, 'use' => [[$F2, 'Cypermethrin 20% EC', 5]], 'follow' => '2026-01-01', 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F2, 'field' => $fld['home'], 'crop' => $ltom['id'], 'type' => 'pest', 'name' => 'Red spider mite', 'sev' => 'medium', 'date' => '2026-08-06', 'measure' => 'Stippling and webbing in the dry, warm weeks',
    'treat' => 'chemical', 'details' => 'Cypermethrin, then repeated after 7 days', 'cost' => 620, 'use' => [[$F2, 'Cypermethrin 20% EC', 2]], 'follow' => '2026-08-11', 'outcome' => 'partial', 'resolved' => 1]);

// ═══════════════════════════════════════════════════════════════════════════════
// LIVESTOCK (Lilayi): cattle, goats, pigs, with births, weights, vaccinations and health events
// ═══════════════════════════════════════════════════════════════════════════════
$animals = [];
function addAnimal(string $tag, string $species, string $breed, ?string $dob, string $sex, string $status = 'alive'): int {
    global $s, $F2, $U, $animals;
    $created = ($dob && $dob > $s->start) ? $dob . ' 09:00:00' : '2025-09-20 10:00:00';
    $id = $s->insert('animals', ['farm_id' => $F2, 'tag_number' => $tag, 'species' => $species, 'breed' => $breed, 'dob' => $dob, 'sex' => $sex, 'status' => $status, 'created_at' => $created]);
    $s->log($U['manager'], 'ANIMAL_CREATE', $id, "Registered animal {$tag}", $created);
    $animals[$tag] = ['id' => $id, 'species' => $species, 'sex' => $sex, 'dob' => $dob, 'status' => $status];
    return $id;
}
$breedC = ['Boran', 'Boran', 'Brahman cross', 'Angoni'];
for ($i = 1; $i <= 18; $i++) addAnimal(sprintf('LIL-C%03d', $i), 'Cattle', pick($breedC), date('Y-m-d', strtotime('2018-01-01 +' . rint(0, 1700) . ' days')), 'female');
for ($i = 1; $i <= 2; $i++) addAnimal(sprintf('LIL-B%03d', $i), 'Cattle', 'Boran', date('Y-m-d', strtotime('2019-01-01 +' . rint(0, 900) . ' days')), 'male');
for ($i = 1; $i <= 8; $i++) addAnimal(sprintf('LIL-S%03d', $i), 'Cattle', pick($breedC), date('Y-m-d', strtotime('2024-02-01 +' . rint(0, 240) . ' days')), 'male');
for ($i = 1; $i <= 4; $i++) addAnimal(sprintf('LIL-H%03d', $i), 'Cattle', 'Boran', date('Y-m-d', strtotime('2024-10-01 +' . rint(0, 90) . ' days')), 'female');
for ($i = 1; $i <= 20; $i++) addAnimal(sprintf('LIL-G%03d', $i), 'Goat', pick(['Boer', 'Kalahari Red', 'Local']), date('Y-m-d', strtotime('2022-01-01 +' . rint(0, 1000) . ' days')), 'female');
for ($i = 21; $i <= 24; $i++) addAnimal(sprintf('LIL-G%03d', $i), 'Goat', 'Boer', date('Y-m-d', strtotime('2022-06-01 +' . rint(0, 600) . ' days')), 'male');
foreach ([['LIL-P001', 'female'], ['LIL-P002', 'female'], ['LIL-P003', 'male']] as [$t, $sx]) addAnimal($t, 'Pig', 'Landrace cross', date('Y-m-d', strtotime('2023-08-01 +' . rint(0, 300) . ' days')), $sx);
for ($i = 4; $i <= 8; $i++) addAnimal(sprintf('LIL-P%03d', $i), 'Pig', 'Landrace cross', '2026-03-' . sprintf('%02d', rint(1, 20)), chance(0.5) ? 'male' : 'female');

// Births in the year: calvings from cows served earlier, kids in the rains (calves get their own records)
$calvers = ['LIL-C002' => '2025-11-08', 'LIL-C005' => '2025-12-02', 'LIL-C007' => '2026-01-14', 'LIL-C009' => '2026-02-03', 'LIL-C011' => '2026-06-20', 'LIL-C013' => '2026-07-11', 'LIL-C015' => '2026-08-26'];
$calfN = 30;
foreach ($calvers as $cow => $when) {
    $sex = chance(0.5) ? 'male' : 'female';
    $tag = sprintf('LIL-C%03d', ++$calfN);
    addAnimal($tag, 'Cattle', $animals[$cow]['id'] ? 'Boran cross' : 'Boran', $when, $sex);
    $s->insert('animal_breeding', ['animal_id' => $animals[$cow]['id'], 'date' => $when, 'type' => 'Calving', 'outcome' => "Live {$sex} calf, tag {$tag}"]);
    $s->insert('animal_breeding', ['animal_id' => $animals[$cow]['id'], 'date' => dplus($when, -283), 'type' => 'Natural service', 'outcome' => 'Confirmed pregnant']);
}
foreach (['LIL-C003' => '2026-05-09', 'LIL-C006' => '2026-05-20', 'LIL-C010' => '2026-06-02', 'LIL-C014' => '2026-06-15', 'LIL-C016' => '2026-07-01'] as $cow => $when) {
    $s->insert('animal_breeding', ['animal_id' => $animals[$cow]['id'], 'date' => $when, 'type' => 'Natural service', 'outcome' => 'Bull LIL-B001 running with the herd; pregnancy check due']);
}
$kidN = 40;
foreach (['2025-12-18', '2025-12-21', '2026-01-04', '2026-01-09', '2026-01-09', '2026-01-23', '2026-02-02', '2026-02-11'] as $k => $when) {
    $doe = sprintf('LIL-G%03d', 1 + $k * 2);
    $tag = sprintf('LIL-G%03d', ++$kidN);
    addAnimal($tag, 'Goat', 'Boer cross', $when, chance(0.5) ? 'male' : 'female');
    $s->insert('animal_breeding', ['animal_id' => $animals[$doe]['id'], 'date' => $when, 'type' => 'Kidding', 'outcome' => "Live kid, tag {$tag}"]);
}
/** An animal sold or dead: nothing is recorded for it after that day. */
function retire(string $tag, string $when, string $status): void {
    global $s, $animals;
    $id = $animals[$tag]['id'];
    $s->db->prepare('UPDATE animals SET status = ? WHERE id = ?')->execute([$status, $id]);
    $s->db->prepare('DELETE FROM animal_weights WHERE animal_id = ? AND date > ?')->execute([$id, $when]);
    $s->db->prepare('DELETE FROM animal_vaccinations WHERE animal_id = ? AND date > ?')->execute([$id, $when]);
    $animals[$tag]['status'] = $status;
}
// Weights: quarterly for the herd, monthly for the steers being finished
foreach ($animals as $tag => $a) {
    if ($a['species'] !== 'Cattle' && $a['species'] !== 'Goat') continue;
    if ($a['dob'] && $a['dob'] > '2026-09-01') continue;
    $isSteer = strpos($tag, 'LIL-S') === 0;
    $adultC = $a['species'] === 'Cattle' && (!$a['dob'] || $a['dob'] < '2024-01-01');
    $base = $a['species'] === 'Goat' ? rnd(28, 40) : ($adultC ? rnd(360, 470) : ($isSteer ? rnd(230, 290) : (strpos($tag, 'LIL-H') === 0 ? rnd(190, 250) : rnd(120, 200))));
    $step = $isSteer ? 30 : ($a['species'] === 'Goat' ? 60 : 91);
    $from = ($a['dob'] && $a['dob'] > $s->start) ? dplus($a['dob'], 2) : dplus($s->start, rint(0, 9));
    $w = ($a['dob'] && $a['dob'] > $s->start) ? rnd(26, 34) : $base;
    for ($d = $from; $d <= $s->today; $d = dplus($d, $step)) {
        $s->insert('animal_weights', ['animal_id' => $a['id'], 'date' => $d, 'weight_kg' => round($w, 1)]);
        $gain = $a['species'] === 'Goat' ? rnd(1.5, 3.5) : ($isSteer ? rnd(18, 28) : ($adultC ? rnd(-3, 9) : rnd(14, 24)));
        // dry-season condition loss, wet-season gain
        $m = (int)date('n', strtotime($d));
        if ($m >= 7 && $m <= 10) $gain -= ($adultC ? 8 : 4);
        $w = max(20, $w + $gain);
    }
}
// Vaccinations and routine treatments
$vacc = [['FMD vaccine', '2026-03-10', '2026-09-08'], ['Anthrax/Blackleg vaccine', '2025-10-14', '2026-10-13']];
foreach ($animals as $tag => $a) {
    if ($a['species'] === 'Cattle' && (!$a['dob'] || $a['dob'] < '2026-06-01')) {
        $s->insert('animal_vaccinations', ['animal_id' => $a['id'], 'vaccine_name' => 'Anthrax/Blackleg vaccine', 'date' => '2025-10-14', 'next_due_date' => '2026-10-13']);
        $s->insert('animal_vaccinations', ['animal_id' => $a['id'], 'vaccine_name' => 'Foot-and-mouth (FMD) vaccine', 'date' => '2026-03-10', 'next_due_date' => '2026-09-06']);
        if ($a['dob'] && $a['dob'] > '2025-06-01' && $a['dob'] < '2026-06-01') $s->insert('animal_vaccinations', ['animal_id' => $a['id'], 'vaccine_name' => 'East Coast fever immunisation (ITM)', 'date' => dplus($a['dob'], 90), 'next_due_date' => null]);
    }
    if ($a['species'] === 'Goat') {
        $s->insert('animal_vaccinations', ['animal_id' => $a['id'], 'vaccine_name' => 'Albendazole deworming', 'date' => '2025-11-12', 'next_due_date' => '2026-03-12']);
        $s->insert('animal_vaccinations', ['animal_id' => $a['id'], 'vaccine_name' => 'Albendazole deworming', 'date' => '2026-03-12', 'next_due_date' => '2026-07-14']);
        $s->insert('animal_vaccinations', ['animal_id' => $a['id'], 'vaccine_name' => 'PPR vaccine', 'date' => '2025-10-28', 'next_due_date' => '2026-10-27']);
    }
}
$s->use($F2, 'Anthrax/Blackleg vaccine', '2025-10-14', 34, 'Annual vaccination, cattle', $U['agronomist']);
$s->use($F2, 'FMD vaccine', '2026-03-10', 33, 'FMD round, cattle', $U['agronomist']);
$s->use($F2, 'Albendazole drench', '2025-11-12', 1.5, 'Deworming, goats', $U['agronomist']);
$s->use($F2, 'Albendazole drench', '2026-03-12', 1.7, 'Deworming, goats', $U['agronomist']);
$s->use($F2, 'Ivermectin injectable', '2026-05-04', 60, 'Tick and worm control, cattle', $U['agronomist']);
// Health events
$ecfCow = $animals['LIL-C012']['id']; $ecfCalf = $animals['LIL-C031']['id'];
pestReport(['farm' => $F2, 'animal' => $ecfCow, 'type' => 'disease', 'name' => 'East Coast fever', 'sev' => 'high', 'date' => '2026-02-09', 'measure' => 'Fever, swollen lymph nodes, isolated from the herd; vet called',
    'treat' => 'chemical', 'details' => 'Buparvaquone injection by the vet, supportive care', 'tdate' => '2026-02-09', 'cost' => 1850, 'use' => [[$F2, 'Oxytetracycline LA', 60]], 'follow' => '2026-02-10', 'outcome' => 'effective', 'resolved' => 1]);
pestReport(['farm' => $F2, 'animal' => $ecfCalf, 'type' => 'disease', 'name' => 'East Coast fever', 'sev' => 'high', 'date' => '2026-02-12', 'measure' => 'Calf collapsed; treatment started too late',
    'treat' => 'chemical', 'details' => 'Buparvaquone injection', 'tdate' => '2026-02-12', 'cost' => 950, 'use' => [[$F2, 'Oxytetracycline LA', 40]], 'follow' => '2026-02-13', 'outcome' => 'ineffective', 'resolved' => 1]);
retire('LIL-C031', '2026-02-12', 'dead');
foreach (['2026-01-28', '2026-03-04'] as $i => $when) {
    pestReport(['farm' => $F2, 'animal' => $animals['LIL-C0' . sprintf('%02d', 4 + $i * 3)]['id'], 'type' => 'pest', 'name' => 'Ticks', 'sev' => 'high', 'date' => $when, 'measure' => 'Heavy tick load in the wet weeks; dip frequency raised to weekly',
        'treat' => 'chemical', 'details' => 'Amitraz dip, weekly for four weeks', 'tdate' => dplus($when, 1), 'cost' => 480, 'use' => [[$F2, 'Amitraz acaricide (cattle dip)', 9]], 'follow' => dplus($when, 8), 'outcome' => 'effective', 'resolved' => 1]);
}
pestReport(['farm' => $F2, 'animal' => $animals['LIL-G005']['id'], 'type' => 'pest', 'name' => 'Internal parasites (worms)', 'sev' => 'medium', 'date' => '2026-01-22', 'measure' => 'Poor condition and pale eyelids in the wet season',
    'treat' => 'chemical', 'details' => 'Albendazole drench, dosed by weight', 'tdate' => '2026-01-23', 'cost' => 260, 'follow' => '2026-02-06', 'outcome' => 'effective', 'resolved' => 1]);
retire('LIL-G019', '2026-01-30', 'dead');
pestReport(['farm' => $F2, 'animal' => $animals['LIL-C008']['id'], 'type' => 'pest', 'name' => 'Ticks', 'sev' => 'low', 'date' => '2026-09-14', 'measure' => 'Rising tick counts as the dry season ends; dip due',
    'treat' => null, 'follow' => '2026-09-22', 'outcome' => 'pending', 'resolved' => 0]);
// Feeding: dry-season hay and dairy meal, mineral lick all year
$feedFrom = '2025-09-22';
for ($d = $feedFrom; $d <= $s->today; $d = dplus($d, 7)) {
    $m = (int)date('n', strtotime($d)); $dry = ($m >= 6 && $m <= 11);
    $s->use($F2, 'Mineral lick (cattle)', $d, round(rnd(24, 32), 1), 'Weekly mineral lick, cattle', $U['manager']);
    if ($dry) { $s->use($F2, 'Dairy meal', $d, round(rnd(140, 190), 0), 'Dry-season supplement, cattle', $U['manager']); $s->use($F2, 'Hay bales', $d, round(rnd(9, 14), 0), 'Dry-season hay', $U['manager']); }
    $s->use($F2, 'Goat pellets', $d, round(rnd(55, 75), 0), 'Weekly goat pellets', $U['manager']);
}
// Livestock sales (live weight) and vet fees
foreach ([['LIL-S001', '2026-03-12', 'butch'], ['LIL-S002', '2026-03-12', 'butch'], ['LIL-S003', '2026-07-08', 'meat'], ['LIL-S004', '2026-07-08', 'meat'], ['LIL-S005', '2026-08-29', 'butch']] as [$tag, $when, $c]) {
    $wt = $s->q('SELECT weight_kg FROM animal_weights WHERE animal_id = ? AND date <= ? ORDER BY date DESC LIMIT 1', [$animals[$tag]['id'], $when]);
    $kg = round(($wt ? (float)$wt[0]['weight_kg'] : 340) + rnd(5, 25), 0); $price = priceSeasonal([3 => 32, 7 => 34, 8 => 34.5], $when, 0.03);
    $oid = $s->insert('sales_orders', ['customer_id' => $cus[$c], 'harvest_id' => null, 'quantity_kg' => $kg, 'unit_price' => $price, 'status' => 'delivered', 'order_date' => $when, 'farm_id' => $F2]);
    $s->finance($F2, 'income', 'livestock_sales', $kg * $price, "Payment for Sales Order #{$oid}", $when, null, $U['accountant']);
    $s->log($U['manager'], 'SALES_ORDER_CREATE', $oid, "Created sales order #{$oid} (steer {$tag})", ts($when));
    retire($tag, $when, 'sold');
}
foreach ([['LIL-G010', '2025-12-20'], ['LIL-G012', '2025-12-20'], ['LIL-G014', '2026-06-18'], ['LIL-G016', '2026-06-18']] as [$tag, $when]) {
    $kg = round(rnd(32, 44), 0); $price = money(rnd(40, 46));
    $oid = $s->insert('sales_orders', ['customer_id' => $cus['meat'], 'harvest_id' => null, 'quantity_kg' => $kg, 'unit_price' => $price, 'status' => 'delivered', 'order_date' => $when, 'farm_id' => $F2]);
    $s->finance($F2, 'income', 'livestock_sales', $kg * $price, "Payment for Sales Order #{$oid}", $when, null, $U['accountant']);
    retire($tag, $when, 'sold');
}
foreach (['2025-11-19' => 650, '2026-02-09' => 1850, '2026-04-22' => 900, '2026-07-29' => 700] as $when => $fee) $s->finance($F2, 'expense', 'veterinary', $fee, 'Veterinary call-out and consultation', $when, null, $U['manager']);

// ═══════════════════════════════════════════════════════════════════════════════
// LABOUR: employees, a year of attendance (real rain affects turnout), tasks, monthly payroll
// ═══════════════════════════════════════════════════════════════════════════════
$emps = [];
function addEmp(int $farm, string $name, string $role, string $phone, float $rate, string $type, string $hired, ?int $user = null, ?string $until = null): void {
    global $s, $emps, $U;
    $id = $s->insert('employees', ['farm_id' => $farm, 'name' => $name, 'role' => $role, 'phone' => $phone, 'wage_rate' => $rate, 'wage_type' => $type, 'created_at' => $hired . ' 08:00:00', 'user_id' => $user]);
    $s->log($U['manager'], 'EMPLOYEE_CREATE', $id, "Added employee: {$name} ({$role})", $hired . ' 08:15:00');
    $emps[] = ['id' => $id, 'farm' => $farm, 'name' => $name, 'role' => $role, 'rate' => $rate, 'type' => $type, 'from' => max($hired, $s->start), 'until' => $until, 'user' => $user, 'sunday' => (stripos($role, 'guard') !== false)];
}
// seasonal casual pool (daily rate): the same people come back for planting, harvest and the onion/tomato season
$casualWindows = [['2025-11-20', '2025-12-14', 8], ['2026-04-10', '2026-05-25', 10], ['2026-09-01', '2026-09-20', 6]];
foreach (['Bwalya Kalunga', 'Mutale Mulenga', 'Chishimba Nkandu', 'Sikazwe Kabanda', 'Mwamba Lweendo', 'Chanda Mwape', 'Nkole Banda', 'Musonda Zulu', 'Lubuto Phiri', 'Kunda Mwila'] as $ci => $cname) {
    addEmp($F1, $cname . ' (casual)', 'Casual Labourer', '', 85, 'daily', '2025-11-20');
    $emps[count($emps) - 1]['cidx'] = $ci;
}
foreach ([['Kelvin Zulu', 'Farm Supervisor', '0977 101 201', 6500, 'monthly'], ['Mwansa Chola', 'Crop Supervisor', '0966 101 202', 5200, 'monthly'], ['Bupe Kunda', 'Irrigation Supervisor', '0955 101 203', 4600, 'monthly'],
          ['Patrick Sakala', 'Tractor Operator', '0977 101 204', 4200, 'monthly'], ['Lubinda Mubita', 'Tractor Operator', '0966 101 205', 4200, 'monthly'], ['Emmanuel Lungu', 'Store Clerk', '0955 101 206', 3800, 'monthly'],
          ['Fred Mwale', 'Security Guard', '0977 101 207', 2600, 'monthly'], ['Joseph Kabwe', 'Irrigation Attendant', '0966 101 208', 2800, 'monthly'],
          ['Mercy Tembo', 'Field Worker', '0955 101 209', 95, 'daily'], ['Chanda Bwalya', 'Field Worker', '0977 101 210', 95, 'daily'], ['Given Phiri', 'Field Worker', '0966 101 211', 100, 'daily'],
          ['Ruth Mumba', 'Field Worker', '0955 101 212', 95, 'daily'], ['Stephen Zimba', 'Field Worker', '0977 101 213', 100, 'daily'], ['Faith Ngoma', 'Packhouse Worker', '0966 101 214', 105, 'daily']] as $e)
    addEmp($F1, $e[0], $e[1], $e[2], $e[3], $e[4], '2025-09-20');
foreach ([['Sydney Musonda', 'Herdsman', '0977 202 301', 3200, 'monthly'], ['Grace Nyirenda', 'Field Worker', '0966 202 302', 95, 'daily'], ['Musa Daka', 'Herdsman', '0955 202 303', 100, 'daily'],
          ['Chola Mumba', 'Field Worker', '0977 202 304', 95, 'daily'], ['Agnes Phiri', 'Livestock Attendant', '0966 202 305', 2900, 'monthly'], ['Sam Simwanza', 'Security Guard', '0955 202 306', 2600, 'monthly']] as $e)
    addEmp($F2, $e[0], $e[1], $e[2], $e[3], $e[4], '2025-09-20');
addEmp($F2, 'Post Malone', 'Farm Worker', '0977 000 048', 100, 'daily', '2025-09-20', $U['worker']);
$attByMonth = [];
foreach ($emps as $e) {
    $end = $e['until'] ?? $s->today;
    for ($d = $e['from']; $d <= $end && $d <= $s->today; $d = dplus($d, 1)) {
        if (in_array($d, $HOLIDAYS, true)) continue;
        if (dow($d) === 7 && !$e['sunday']) continue;
        if ($e['role'] === 'Casual Labourer') {
            $in = false;
            foreach ($casualWindows as [$wa, $wb, $wn]) if ($d >= $wa && $d <= $wb && $e['cidx'] < $wn) $in = true;
            if (!$in) continue;
        }
        $rain = $s->rain($e['farm'], $d);
        $pAbsent = 0.03 + ($rain > 25 ? 0.10 : 0) + (dow($d) === 1 ? 0.015 : 0);
        $r = mt_rand() / mt_getrandmax();
        $st = $r < $pAbsent ? 'absent' : ($r < $pAbsent + 0.015 ? 'half_day' : 'present');
        $s->insert('employee_attendance', ['employee_id' => $e['id'], 'date' => $d, 'status' => $st]);
        $mk = $e['farm'] . '|' . substr($d, 0, 7);
        $attByMonth[$mk][$e['id']] = ($attByMonth[$mk][$e['id']] ?? 0) + ($st === 'present' ? 1 : ($st === 'half_day' ? 0.5 : 0));
    }
}
// Payroll: posted for every completed month, exactly as the Labour page's "post to Finance" does. The current month stays open.
$empById = []; foreach ($emps as $e) $empById[$e['id']] = $e;
$months = []; for ($m = '2025-10'; $m <= '2026-08'; $m = date('Y-m', strtotime($m . '-01 +1 month'))) $months[] = $m;
foreach ([$F1, $F2] as $fm) foreach ($months as $m) {
    $total = 0.0;
    foreach ($emps as $e) {
        if ($e['farm'] !== $fm) continue;
        $days = $attByMonth[$fm . '|' . $m][$e['id']] ?? null;
        if ($days === null && $e['type'] === 'daily') continue;
        if ($e['type'] === 'monthly') { if ($e['from'] > date('Y-m-t', strtotime($m . '-01'))) continue; $total += $e['rate']; } else $total += $e['rate'] * $days;
    }
    if ($total <= 0) continue;
    $fid = $s->finance($fm, 'expense', 'labour', $total, "Payroll {$m}", date('Y-m-t', strtotime($m . '-01')), null, $U['accountant']);
    $s->log($U['accountant'], 'PAYROLL_POSTED', $fid, "Recorded Payroll {$m}: ZMW " . money($total) . " for farm {$fm}", date('Y-m-t', strtotime($m . '-01')) . ' 16:20:00');
}
// Tasks
$taskPool = [
    'Tractor Operator' => ['Service the tractor (250 h)', 'Plough Maize Block A', 'Disc and ridge Groundnut Block C', 'Spray boom calibration', 'Haul harvest to the store'],
    'Field Worker' => ['Weed Horticulture Block beds', 'Stake and tie tomatoes', 'Scout maize for armyworm', 'Harvest tomatoes into crates', 'Transplant onion seedlings', 'Fill gaps in the maize rows', 'Clear drainage furrows'],
    'Irrigation Attendant' => ['Check drip lines for leaks', 'Flush the drip filters', 'Move sprinkler laterals', 'Log pump hours'],
    'Store Clerk' => ['Stock-take: chemicals store', 'Weigh and record incoming harvest', 'Reconcile fuel drums', 'Fumigate the grain store'],
    'Herdsman' => ['Dip the cattle', 'Move the herd to fresh grazing', 'Check water troughs', 'Weigh the steers', 'Repair the kraal fence'],
    'Livestock Attendant' => ['Feed and water the goats', 'Clean the pig pens', 'Record births and weights', 'Deworm the goats'],
    'Farm Worker' => ['Water the vegetable plot', 'Harvest rape', 'Weed the home plot', 'Clean the cool room', 'Load produce for Kafue market', 'Repair drip lines'],
    'default' => ['Clean the workshop', 'Assist with loading', 'General farm duties'],
];
foreach ($emps as $e) {
    if ($e['role'] === 'Casual Labourer') continue;
    $pool = $taskPool[$e['role']] ?? $taskPool['default'];
    $end = $s->today; $d = dplus($e['from'], rint(3, 9));
    while ($d <= $end) {
        $status = ($d < dplus($s->today, -6)) ? 'done' : (chance(0.4) ? 'done' : 'pending');
        $s->insert('employee_tasks', ['employee_id' => $e['id'], 'date' => $d, 'description' => pick($pool), 'status' => $status]);
        $d = dplus($d, rint(9, 16));
    }
    if ($e['user']) {   // Post Malone: a few upcoming tasks so "My Work" has something to tick off
        foreach ([[1, 'Weed and water the home plot'], [1, 'Feed the goats with Agnes'], [2, 'Load tomatoes for Kafue market'], [3, 'Dip the cattle (weekly)']] as [$off, $t])
            $s->insert('employee_tasks', ['employee_id' => $e['id'], 'date' => dplus($s->today, $off), 'description' => $t, 'status' => 'pending']);
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// EQUIPMENT upkeep, insurance, bank charges, other income, and a few restock purchases
// ═══════════════════════════════════════════════════════════════════════════════
foreach ([
    [$F1, 'tractor', '2025-11-03', 'Service: oil, filters, greasing (250 h)', 4800], [$F1, 'tractor', '2026-05-12', 'Service and hydraulic hose replacement', 7300],
    [$F1, 'tractor2', '2026-01-19', 'Service (500 h): fuel filters, injectors cleaned', 6400], [$F1, 'sprayer', '2025-11-10', 'Nozzles and pump diaphragm replaced', 2900],
    [$F1, 'truck', '2026-02-24', 'Clutch replacement', 8500], [$F1, 'truck', '2026-07-15', 'Tyres and wheel alignment', 5200], [$F1, 'bh', '2026-04-08', 'Pump controller replaced', 6800],
    [$F1, 'riverpump', '2026-02-05', 'Impeller and seals', 3100], [$F2, 'ltractor', '2025-12-09', 'Service and battery replacement', 5400], [$F2, 'ltractor', '2026-06-17', 'Service and tyre repair', 3900],
    [$F2, 'ltruck', '2026-03-27', 'Service and brake pads', 2800], [$F2, 'lbh', '2026-08-04', 'Solar panel cleaning and inverter check', 900],
] as [$fm, $k, $when, $what, $cost]) {
    $next = dplus($when, $k === 'truck' || $k === 'ltruck' ? 120 : 150);
    $s->insert('equipment_maintenance', ['equipment_id' => $EQ[$k], 'date' => $when, 'description' => $what, 'cost' => $cost, 'next_due_date' => $next]);
    $s->finance($fm, 'expense', 'repairs', $cost, "Equipment maintenance: {$what}", $when, null, $U['manager']);
}
$s->finance($F1, 'expense', 'insurance', 48000, 'Annual crop and equipment insurance premium', '2025-11-14', null, $U['accountant']);
$s->finance($F2, 'expense', 'insurance', 9500, 'Annual livestock and equipment insurance premium', '2025-11-14', null, $U['accountant']);
foreach (['2025-12-31', '2026-03-31', '2026-06-30', '2026-09-15'] as $q) {
    $s->finance($F1, 'expense', 'land_rent_rates', 30000, 'Land lease and council rates (quarter)', $q, null, $U['accountant']);
    $s->finance($F2, 'expense', 'land_rent_rates', 8000, 'Ground rent and council rates (quarter)', $q, null, $U['accountant']);
}
for ($m = '2025-10'; $m <= '2026-08'; $m = date('Y-m', strtotime($m . '-01 +1 month'))) {
    $mm = (int)substr($m, 5, 2); $end = date('Y-m-t', strtotime($m . '-01'));
    if ($mm >= 10 || $mm <= 4) { $s->finance($F1, 'expense', 'loan_interest', rnd(27000, 36000), "Seasonal input loan interest {$m}", $end, null, $U['accountant']); $s->finance($F2, 'expense', 'loan_interest', rnd(3800, 5200), "Input loan interest {$m}", $end, null, $U['accountant']); }
    $s->finance($F1, 'expense', 'telephone_internet', rnd(850, 1150), "Telephone and internet {$m}", $end, null, $U['accountant']);
    $s->finance($F1, 'expense', 'sundries', rnd(1800, 5200), "Sundry farm supplies {$m}", $end, null, $U['manager']);
}
$s->finance($F1, 'expense', 'licences', 3500, 'Farm and water-use permits renewal', '2026-01-12', null, $U['accountant']);
for ($m = '2025-10'; $m <= '2026-08'; $m = date('Y-m', strtotime($m . '-01 +1 month'))) {
    $s->finance($F1, 'expense', 'bank_charges', rnd(380, 620), "Bank charges {$m}", date('Y-m-t', strtotime($m . '-01')), null, $U['accountant']);
}
foreach (['2025-11-06' => 2400, '2025-12-04' => 3600, '2026-08-13' => 3000, '2026-09-04' => 2200] as $when => $amt)
    $s->finance($F1, 'income', 'other_income', $amt, 'Hire of tractor and plough to a neighbouring farm', $when, null, $U['accountant']);
// A few large orders still waiting to be paid or received (so the Sales and Suppliers pages show live work)
$s->buy($F1, 'Compound D (10:20:10)', '2026-09-08', 12000, 14, 'received');
$s->buy($F1, 'Tomato seedlings (Rodade)', '2026-09-16', 60000, 14, 'pending');
$s->buy($F2, 'Dairy meal', '2026-09-15', 2500, 14, 'received');

echo 'Stock repaired with ' . $s->repairStock() . " earlier deliveries\n";
$s->drawDown($F1, 'Dimethoate 40% EC', 7, '2026-09-16', 'Stock-take: used on onions and drum leaked in transit');
$s->drawDown($F1, 'Diesel', 620, '2026-09-18', 'Weekly use: irrigation pump and hauling');
$s->drawDown($F2, 'Hay bales', 8, '2026-09-19', 'Dry-season feeding');
$s->drawDown($F2, 'Mancozeb 80% WP', 9, '2026-09-17', 'Used on dry-season tomatoes');
$s->drawDown($F2, 'Goat pellets', 60, '2026-09-19', 'Weekly feeding');
// ── Finish: inventory balances, audit trail, logins ──────────────────────────
foreach ($s->item as $it) $db->prepare('UPDATE inventory_items SET quantity = ?, updated_at = ? WHERE id = ?')->execute([round(max(0, $it['qty']), 2), $s->today . ' 07:30:00', $it['id']]);
$logins = [[$U['manager'], 0.9], [$U['accountant'], 0.6], [$U['agronomist'], 0.5], [$U['admin'], 0.35], [$U['farm_owner'], 0.2], [$U['worker'], 0.7]];
for ($d = $s->start; $d <= $s->today; $d = dplus($d, 1)) foreach ($logins as [$uid, $p]) if (dow($d) < 7 && chance($p)) $s->log($uid, 'LOGIN_SUCCESS', $uid, 'Login: user ' . $uid, ts($d, 6, 11));
foreach ([['2025-11-18', 'LOGIN_FAILED', 0, 'Failed login for chileshe.banda@ffms.test'], ['2026-01-27', 'LOGIN_FAILED', 0, 'Failed login for mo.salah'], ['2026-04-02', 'LOGIN_FAILED', 0, 'Failed login for admin@ffms.local']] as [$d, $a, $u, $t]) $s->log($U['manager'], $a, null, $t, ts($d));
foreach ([['2026-02-16', 'Worker attempted to open Finance'], ['2026-05-19', 'Worker attempted to open Users'], ['2026-08-11', 'Accountant attempted to edit a crop']] as $i => [$d, $t]) $s->log($i === 2 ? $U['accountant'] : $U['worker'], 'RBAC_DENIED', null, $t, ts($d));
$s->flushAudit();

if ($mode === '--dry') { $db->rollBack(); echo "DRY RUN: rolled back.\n"; }
else {
    $db->commit();
    file_put_contents($manifestFile, json_encode($s->manifest));
    file_put_contents(__DIR__ . '/test_accounts.txt', "Test accounts created by the sample-data script (delete this file after use).\n\n" . implode("\n", $accounts) . "\n");
    echo "Committed.\n";
}
echo "\nRows written:\n";
ksort($s->stats);
foreach ($s->stats as $t => $n) echo '  ' . str_pad($t, 24) . number_format($n) . "\n";
echo '  ' . str_pad('TOTAL', 24) . number_format(array_sum($s->stats)) . "\n";

} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "FAILED and rolled back: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    exit(1);
}
