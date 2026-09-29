<?php
/**
 * FFMS Advisor evaluation suite.
 *
 * Runs the advisor rules against hand-made scenarios whose correct answer is known from agronomy
 * or common sense, and reports pass/fail. No database or network is used, so it is fast and
 * repeatable:   php tests/advisor_eval.php
 *
 * It also writes tests/advisor_eval_results.md — a results table you can paste into a report.
 */
require_once __DIR__ . '/../api/advisor_core/Lang.php';
require_once __DIR__ . '/../api/advisor_core/Rules.php';
require_once __DIR__ . '/../api/advisor_core/Render.php';

// ── Scenario builders ────────────────────────────────────────────────────
const TODAY = '2026-10-10';

function dayN(int $offset): string { return date('Y-m-d', strtotime(TODAY . " {$offset} days")); }

/** $past / $future: callables or arrays of day overrides. Defaults: dry, warm, calm. */
function weather(array $past = [], array $future = [], array $over = []): array {
    $mk = function (int $off, array $o): array {
        return array_merge([
            'date' => dayN($off), 'is_past' => $off < 0, 'tmax' => 30.0, 'tmin' => 16.0, 'rain_mm' => 0.0,
            'rain_prob' => 5.0, 'wind_kmh' => 8.0, 'et0_mm' => 5.5, 'rh_mean' => 45.0,
        ], $o);
    };
    $daily = [];
    for ($i = 10; $i >= 1; $i--) $daily[] = $mk(-$i, $past[-$i] ?? ($past['all'] ?? []));
    for ($i = 0; $i < 7; $i++)   $daily[] = $mk($i, $future[$i] ?? ($future['all'] ?? []));
    return array_merge(['available' => true, 'stale' => false, 'fetched_at' => TODAY . ' 06:00:00', 'daily' => $daily], $over);
}

function ctx(array $over = []): array {
    return array_merge([
        'today' => TODAY, 'lang' => 'en', 'region' => ['name' => 'Zambia', 'bbox' => [-18.5, -8.0, 21.5, 34.0]],
        'farm' => ['id' => 1, 'name' => 'Test Farm', 'lat' => -15.4, 'lng' => 28.3],
        'weather' => weather(),
        'fields' => [['id' => 10, 'name' => 'Block A', 'size_ha' => 10.0, 'soil_type' => 'Loamy', 'irrigation' => ['systems' => 1, 'records' => 3, 'applied_mm' => []]]],
        'crops' => [['id' => 100, 'field_id' => 10, 'field_name' => 'Block A', 'crop' => 'Tomatoes', 'progress_pct' => 65]],
        'animals' => 0, 'pests_open' => [], 'inventory' => [], 'harvests_soon' => [],
        'storage' => ['capacity_kg' => 0, 'stored_kg' => 0],
    ], $over);
}

function ids(array $recs): array { return array_column($recs, 'rule'); }
function has(array $recs, string $rule): bool { return in_array($rule, ids($recs), true); }
function get(array $recs, string $rule): ?array { foreach ($recs as $r) if ($r['rule'] === $rule) return $r; return null; }

// ── Scenarios: name => [context, assertion(recs) => bool, expectation text] ──
$S = [];
$add = function (string $group, string $name, array $c, callable $check, string $expect) use (&$S) { $S[] = compact('group', 'name', 'c', 'check', 'expect'); };

// Irrigation
$add('Irrigation', 'Hot dry spell, tomatoes flowering, drip system → irrigate now',
    ctx(['weather' => weather(['all' => ['et0_mm' => 6.5, 'tmax' => 33]], ['all' => ['et0_mm' => 6.5, 'tmax' => 33]])]),
    function ($r) { return has($r, 'irrigation.now') && in_array(get($r, 'irrigation.now')['priority'], ['high', 'urgent']); }, 'irrigation.now (high/urgent)');
$add('Irrigation', 'Dry soil but 20 mm rain very likely tomorrow → hold off',
    ctx(['weather' => weather(['all' => ['et0_mm' => 6.5]], [1 => ['rain_mm' => 20, 'rain_prob' => 90], 'all' => ['et0_mm' => 6.5]])]),
    function ($r) { return has($r, 'irrigation.hold_rain') && !has($r, 'irrigation.now'); }, 'irrigation.hold_rain, not .now');
$add('Irrigation', 'Good rain 2 days ago (30 mm), normal weather → soil fine',
    ctx(['weather' => weather([-2 => ['rain_mm' => 30, 'rain_prob' => 100]])]),
    function ($r) { return has($r, 'irrigation.ok') && !has($r, 'irrigation.now'); }, 'irrigation.ok');
$add('Irrigation', 'Dry but no irrigation system on the field → advise, do not pretend a system exists',
    ctx(['weather' => weather(['all' => ['et0_mm' => 6.5]], ['all' => ['et0_mm' => 6.5]]),
         'fields' => [['id' => 10, 'name' => 'Block A', 'size_ha' => 10.0, 'soil_type' => 'Loamy', 'irrigation' => ['systems' => 0, 'records' => 0, 'applied_mm' => []]]]]),
    function ($r) { return has($r, 'irrigation.now_no_system') && !has($r, 'irrigation.now'); }, 'irrigation.now_no_system');
$add('Irrigation', 'Irrigation recorded yesterday (40 mm) → does not ask to irrigate again',
    ctx(['weather' => weather(['all' => ['et0_mm' => 6.5]], ['all' => ['et0_mm' => 6.5]]),
         'fields' => [['id' => 10, 'name' => 'Block A', 'size_ha' => 10.0, 'soil_type' => 'Loamy', 'irrigation' => ['systems' => 1, 'records' => 5, 'applied_mm' => [dayN(-1) => 40.0]]]]]),
    function ($r) { return !has($r, 'irrigation.now'); }, 'no irrigation.now');
$sandy = ctx(['weather' => weather(['all' => ['et0_mm' => 4.5]], ['all' => ['et0_mm' => 4.5]])]);
$sandy['fields'][0]['soil_type'] = 'Sandy';
$clay = $sandy; $clay['fields'][0]['soil_type'] = 'Clay';
$add('Irrigation', 'Same weather: sandy soil needs water sooner than clay',
    $sandy, function ($r) use ($clay) {
        $rank = ['irrigation.now' => 3, 'irrigation.soon' => 2, 'irrigation.ok' => 1, 'irrigation.hold_rain' => 1, 'irrigation.now_no_system' => 3];
        $cr = AdvisorRules::evaluate($clay);
        $sr = $rank[ids($r)[0] === null ? 'irrigation.ok' : (function () use ($r) { foreach ($r as $x) if ($x['category'] === 'irrigation') return $x['rule']; return 'irrigation.ok'; })()];
        $cRule = 'irrigation.ok'; foreach ($cr as $x) if ($x['category'] === 'irrigation') $cRule = $x['rule'];
        return $sr > $rank[$cRule];
    }, 'sandy is more urgent than clay');
$add('Irrigation', 'A large shortfall is refilled in stages: one application never exceeds the trigger depth',
    ctx(['weather' => weather(['all' => ['et0_mm' => 8.0]], ['all' => ['et0_mm' => 8.0]])]),
    function ($r) { $a = get($r, 'irrigation.now'); $c = ctx(); $raw = AdvisorRules::waterBalance($c['fields'][0], $c['crops'][0], $c)['raw']; return $a && $a['params']['apply_mm'] <= $raw + 0.05 && $a['params']['apply_mm'] > 0; }, 'apply_mm ≤ trigger depth');
$add('Irrigation', 'No crop growing on the field → no irrigation advice',
    ctx(['crops' => []]), function ($r) { foreach ($r as $x) if ($x['category'] === 'irrigation') return false; return true; }, 'no irrigation recs');
$add('Irrigation', 'Water balance stays within physical limits (0 ≤ deficit ≤ soil capacity)',
    ctx(['weather' => weather(['all' => ['et0_mm' => 9.0]])]),
    function ($r) { $c = ctx(['weather' => weather(['all' => ['et0_mm' => 9.0]])]); $b = AdvisorRules::waterBalance($c['fields'][0], $c['crops'][0], $c); return $b['deficit_now'] >= 0 && $b['deficit_now'] <= $b['taw'] + 1e-9; }, '0 ≤ deficit ≤ TAW');

// Weather alerts
$add('Weather alerts', 'Ordinary mild week with normal rain → no weather alerts',
    ctx(['weather' => weather([-3 => ['rain_mm' => 14.0, 'rain_prob' => 100], -7 => ['rain_mm' => 9.0, 'rain_prob' => 100]], [2 => ['rain_mm' => 6.0, 'rain_prob' => 60]])]),
    function ($r) { foreach ($r as $x) if ($x['category'] === 'weather') return false; return true; }, 'no alerts');
$add('Weather alerts', 'Frost forecast (1 °C) → high-priority frost alert',
    ctx(['weather' => weather([], [2 => ['tmin' => 1.0]])]),
    function ($r) { $a = get($r, 'alert.frost'); return $a && $a['priority'] === 'high'; }, 'alert.frost (high)');
$add('Weather alerts', 'Hard frost (-1 °C) → urgent',
    ctx(['weather' => weather([], [2 => ['tmin' => -1.0]])]),
    function ($r) { $a = get($r, 'alert.frost'); return $a && $a['priority'] === 'urgent'; }, 'alert.frost (urgent)');
$add('Weather alerts', 'Heat wave (39 °C) → urgent heat alert',
    ctx(['weather' => weather([], [1 => ['tmax' => 39.0]])]),
    function ($r) { $a = get($r, 'alert.heat'); return $a && $a['priority'] === 'urgent'; }, 'alert.heat (urgent)');
$add('Weather alerts', '33 °C with cattle on the farm → livestock heat-stress advice, but not a crop heat alert',
    ctx(['animals' => 12, 'weather' => weather([], [1 => ['tmax' => 33.0]])]),
    function ($r) { return has($r, 'alert.heat_livestock') && !has($r, 'alert.heat'); }, 'alert.heat_livestock only');
$add('Weather alerts', '45 mm rain in a day → heavy rain alert',
    ctx(['weather' => weather([], [3 => ['rain_mm' => 45.0, 'rain_prob' => 95]])]),
    function ($r) { return has($r, 'alert.heavy_rain'); }, 'alert.heavy_rain');
$add('Weather alerts', 'Gale (55 km/h) → wind alert',
    ctx(['weather' => weather([], [1 => ['wind_kmh' => 55.0]])]),
    function ($r) { return has($r, 'alert.wind'); }, 'alert.wind');
$add('Weather alerts', '10 dry days and none forecast, crops planted → dry-spell alert',
    ctx(), function ($r) { return has($r, 'alert.dry_spell'); }, 'alert.dry_spell');
$add('Weather alerts', 'Dry spell but nothing planted → no dry-spell alert',
    ctx(['crops' => []]), function ($r) { return !has($r, 'alert.dry_spell'); }, 'no dry-spell');

// Spraying
$pests = [['id' => 1, 'name' => 'Fall armyworm', 'severity' => 'high'], ['id' => 2, 'name' => 'Aphids', 'severity' => 'low']];
$add('Spraying', 'Open pest reports, dry and calm today → good spraying weather',
    ctx(['pests_open' => $pests]), function ($r) { return has($r, 'spray.window'); }, 'spray.window');
$add('Spraying', 'Rain today, dry tomorrow → hold off, name tomorrow',
    ctx(['pests_open' => $pests, 'weather' => weather([], [0 => ['rain_mm' => 12, 'rain_prob' => 90]])]),
    function ($r) { $a = get($r, 'spray.hold'); return $a && ($a['params']['when']['key'] ?? '') === 'when.tomorrow'; }, 'spray.hold (tomorrow)');
$add('Spraying', 'Windy every day for 3 days → no good window',
    ctx(['pests_open' => $pests, 'weather' => weather([], ['all' => ['wind_kmh' => 25.0]])]),
    function ($r) { return has($r, 'spray.none'); }, 'spray.none');
$add('Spraying', 'No open pest reports → no spraying advice',
    ctx(), function ($r) { foreach ($r as $x) if ($x['category'] === 'spraying') return false; return true; }, 'no spraying recs');
$add('Spraying', 'A high-severity open report makes the advice high priority',
    ctx(['pests_open' => $pests]), function ($r) { $a = get($r, 'spray.window'); return $a && $a['priority'] === 'high'; }, 'priority high');

// Yield benchmarks
$add('Harvest', 'Benchmark lookup understands plurals and varieties (Tomatoes → tomato, Groundnuts, Maize hybrid)',
    ctx(), function ($r) { return AdvisorRules::benchmarkYield('Tomatoes') == 18000 && AdvisorRules::benchmarkYield('Groundnuts') == 1200 && AdvisorRules::benchmarkYield('Maize hybrid') == 3800 && AdvisorRules::benchmarkYield('Dragonfruit') == 3000; }, 'correct benchmarks, default for unknown');
$add('Spraying', 'Breezy day (peak 18 km/h at 10 m) is still acceptable to spray; 25 km/h is not',
    ctx(['pests_open' => $pests, 'weather' => weather([], [0 => ['wind_kmh' => 18.0], 1 => ['wind_kmh' => 25.0]])]),
    function ($r) { return has($r, 'spray.window'); }, 'spray.window today');

// Disease
$wet = ['rain_mm' => 12.0, 'rh_mean' => 85.0, 'rain_prob' => 90, 'tmax' => 26.0];
$add('Disease risk', '4 wet humid days in 5, tomatoes → disease pressure high',
    ctx(['weather' => weather([-1 => $wet, -2 => $wet, -3 => $wet, -4 => $wet])]),
    function ($r) { $a = get($r, 'disease.high'); return $a && strpos($a['params']['diseases'], 'blight') !== false; }, 'disease.high (blight)');
$add('Disease risk', 'Dry weather → no disease-pressure alert',
    ctx(), function ($r) { return !has($r, 'disease.high') && !has($r, 'disease.rising'); }, 'none');
$add('Disease risk', 'Wet weather but the only crop is beans (no mapped disease) → no alert',
    ctx(['weather' => weather([-1 => $wet, -2 => $wet, -3 => $wet, -4 => $wet]), 'crops' => [['id' => 100, 'field_id' => 10, 'field_name' => 'Block A', 'crop' => 'Beans', 'progress_pct' => 40]]]),
    function ($r) { return !has($r, 'disease.high'); }, 'none');
$add('Disease risk', 'Wet spell forecast ahead, maize → rising-risk notice',
    ctx(['weather' => weather([], [0 => $wet, 1 => $wet, 2 => $wet]), 'crops' => [['id' => 100, 'field_id' => 10, 'field_name' => 'Block A', 'crop' => 'Maize', 'progress_pct' => 40]]]),
    function ($r) { return has($r, 'disease.rising'); }, 'disease.rising');

// Stock
$add('Stock', 'Uses ~10 kg/day, only 20 kg left → runs out in ~2 days, high priority',
    ctx(['inventory' => [['id' => 1, 'name' => 'CAN fertilizer', 'unit' => 'kg', 'quantity' => 20.0, 'outflow' => ['n' => 6, 'total_out' => 140.0, 'first_date' => dayN(-14)]]]]),
    function ($r) { $a = get($r, 'stock.runout'); return $a && $a['priority'] === 'high' && $a['params']['days'] <= 3; }, 'stock.runout (high, ≤3 days)');
$add('Stock', 'Plenty of stock for the usage rate → no alert',
    ctx(['inventory' => [['id' => 1, 'name' => 'Seed', 'unit' => 'kg', 'quantity' => 500.0, 'outflow' => ['n' => 5, 'total_out' => 30.0, 'first_date' => dayN(-30)]]]]),
    function ($r) { return !has($r, 'stock.runout'); }, 'none');
$add('Stock', 'Only one withdrawal → too little evidence, no prediction',
    ctx(['inventory' => [['id' => 1, 'name' => 'Lime', 'unit' => 'kg', 'quantity' => 5.0, 'outflow' => ['n' => 1, 'total_out' => 50.0, 'first_date' => dayN(-3)]]]]),
    function ($r) { return !has($r, 'stock.runout'); }, 'none');
$add('Stock', 'Few withdrawals → flagged low confidence',
    ctx(['inventory' => [['id' => 1, 'name' => 'Lime', 'unit' => 'kg', 'quantity' => 30.0, 'outflow' => ['n' => 2, 'total_out' => 60.0, 'first_date' => dayN(-14)]]]]),
    function ($r) { $a = get($r, 'stock.runout'); return $a && $a['confidence'] === 'low'; }, 'confidence low');

// Harvest
$h = ['crop_id' => 100, 'crop' => 'Tomatoes', 'field_id' => 10, 'field_name' => 'Block A', 'size_ha' => 10.0, 'expected_date' => dayN(20),
      'expected_kg' => 180000.0, 'yield_per_ha' => 18000.0, 'basis' => 'benchmark', 'history_n' => 0, 'avg_price' => null];
$add('Harvest', '180 t expected but only 50 t of storage free → storage shortfall',
    ctx(['harvests_soon' => [$h], 'storage' => ['capacity_kg' => 100000.0, 'stored_kg' => 50000.0]]),
    function ($r) { return has($r, 'harvest.storage_short'); }, 'harvest.storage_short');
$add('Harvest', 'Plenty of storage → plan, not shortfall',
    ctx(['harvests_soon' => [$h], 'storage' => ['capacity_kg' => 500000.0, 'stored_kg' => 10000.0]]),
    function ($r) { return has($r, 'harvest.plan') && !has($r, 'harvest.storage_short'); }, 'harvest.plan');
$add('Harvest', 'No warehouse registered → plan message without inventing a storage figure',
    ctx(['harvests_soon' => [$h]]),
    function ($r) { $a = get($r, 'harvest.plan'); return $a && $a['body_key'] === 'harvest.plan_nostorage.body'; }, 'plan_nostorage');
$add('Harvest', 'Benchmark yield → low confidence; own history → medium',
    ctx(['harvests_soon' => [$h, array_merge($h, ['crop_id' => 101, 'basis' => 'history', 'history_n' => 2])]]),
    function ($r) { $conf = []; foreach ($r as $x) if ($x['category'] === 'harvest') $conf[$x['id']] = $x['confidence']; return ($conf['harvest.plan:crop100'] ?? '') === 'low' && ($conf['harvest.plan:crop101'] ?? '') === 'medium'; }, 'low vs medium');

// Data quality
$add('Data quality', 'No coordinates → asks for them and gives no weather-based advice',
    ctx(['weather' => ['available' => false, 'reason' => 'no_coordinates']]),
    function ($r) { return has($r, 'data.no_coordinates') && !has($r, 'irrigation.ok') && !has($r, 'alert.dry_spell'); }, 'data.no_coordinates only');
$add('Data quality', 'Weather served from cache after an outage → says so',
    ctx(['weather' => weather([], [], ['stale' => true])]), function ($r) { return has($r, 'data.weather_stale'); }, 'data.weather_stale');
$add('Data quality', 'Farm placed in the Arctic (65°N) → flags suspicious GPS and pauses weather advice',
    ctx(['farm' => ['id' => 1, 'name' => 'Test Farm', 'lat' => 65.0, 'lng' => -37.0]]),
    function ($r) { return has($r, 'data.odd_location') && !has($r, 'alert.heat') && !has($r, 'alert.dry_spell') && !has($r, 'irrigation.now') && !has($r, 'irrigation.ok'); }, 'data.odd_location, weather advice paused');

$add('Data quality', 'Farm at (23, -14) - the Sahara, not Zambia -> flagged, weather advice paused',
    ctx(['farm' => ['id' => 1, 'name' => 'Test Farm', 'lat' => 23.0, 'lng' => -14.0]]),
    function ($r) { $a = get($r, 'data.odd_location'); return $a && strpos(AdvisorRender::rec($a, 'en')['body'], 'Zambia') !== false && !has($r, 'irrigation.now') && !has($r, 'alert.dry_spell'); }, 'data.odd_location naming Zambia');
$add('Data quality', 'Swapped latitude/longitude (28.3, -15.4) -> flagged',
    ctx(['farm' => ['id' => 1, 'name' => 'Test Farm', 'lat' => 28.3, 'lng' => -15.4]]),
    function ($r) { return has($r, 'data.odd_location'); }, 'data.odd_location');
$add('Data quality', 'Real Zambian positions (Lusaka, Kitwe, Livingstone) are accepted',
    ctx(), function ($r) { foreach ([[-15.4, 28.3], [-12.8, 28.2], [-17.9, 25.9]] as [$la, $ln]) { $c = ctx(['farm' => ['id' => 1, 'name' => 'F', 'lat' => $la, 'lng' => $ln]]); if (has(AdvisorRules::evaluate($c), 'data.odd_location')) return false; } return true; }, 'no odd_location');
$add('Data quality', 'Region check switched off -> only impossible polar positions are flagged',
    ctx(['region' => null, 'farm' => ['id' => 1, 'name' => 'F', 'lat' => 23.0, 'lng' => -14.0]]),
    function ($r) { return !has($r, 'data.odd_location'); }, 'not flagged');

// Ordering & rendering
$add('Quality', 'Urgent items are listed before information',
    ctx(['weather' => weather([], [1 => ['tmax' => 39.0]])]),
    function ($r) { $rank = ['urgent' => 4, 'high' => 3, 'normal' => 2, 'info' => 1]; for ($i = 1; $i < count($r); $i++) if ($rank[$r[$i - 1]['priority']] < $rank[$r[$i]['priority']]) return false; return true; }, 'sorted by priority');

// ── Run ──────────────────────────────────────────────────────────────────
$rows = []; $pass = 0; $allRecs = [];
foreach ($S as $s) {
    $recs = AdvisorRules::evaluate($s['c']);
    $allRecs = array_merge($allRecs, $recs);
    try { $ok = (bool)($s['check'])($recs); } catch (Throwable $e) { $ok = false; }
    $rows[] = [$s['group'], $s['name'], $s['expect'], implode(', ', array_unique(ids($recs))) ?: '(none)', $ok];
    if ($ok) $pass++;
}

// Every sentence must render fully: no leftover {placeholders}, in English and (falling back) Bemba
$broken = [];
foreach (['en', 'bem'] as $lang) {
    foreach (AdvisorRender::all($allRecs, $lang) as $r) {
        foreach (array_merge([$r['title'], $r['body']], $r['why']) as $txt) {
            if (strpos($txt, '{') !== false) $broken[] = "[$lang] {$r['rule']}: $txt";
        }
    }
}
$renderOk = !$broken;
$rows[] = ['Quality', 'Every generated sentence renders completely in en and bem (no unfilled {placeholders})', 'no unfilled placeholders', $renderOk ? 'ok' : implode(' | ', array_slice($broken, 0, 3)), $renderOk];
if ($renderOk) $pass++;

$total = count($rows);
echo str_pad('GROUP', 15) . str_pad('RESULT', 8) . "SCENARIO\n" . str_repeat('-', 110) . "\n";
foreach ($rows as [$g, $n, $exp, $got, $ok]) {
    echo str_pad($g, 15) . str_pad($ok ? 'PASS' : 'FAIL', 8) . $n . ($ok ? '' : "\n" . str_repeat(' ', 23) . "expected: $exp | got: $got") . "\n";
}
echo "\n{$pass}/{$total} scenarios passed\n";

// Markdown report
$md = "# Advisor evaluation results\n\nGenerated " . date('Y-m-d H:i') . " by `tests/advisor_eval.php`. {$pass} of {$total} scenarios passed.\n\n";
$md .= "| Group | Scenario | Expected | Advisor said | Result |\n|---|---|---|---|---|\n";
foreach ($rows as [$g, $n, $exp, $got, $ok]) {
    $md .= '| ' . $g . ' | ' . str_replace('|', '\\|', $n) . ' | ' . str_replace('|', '\\|', $exp) . ' | ' . str_replace('|', '\\|', $got) . ' | ' . ($ok ? '✅ pass' : '❌ FAIL') . " |\n";
}
file_put_contents(__DIR__ . '/advisor_eval_results.md', $md);
exit($pass === $total ? 0 : 1);
