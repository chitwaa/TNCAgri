<?php
/**
 * Crop growing cycles, their history and the grounded analysis, checked against the real database:
 *   php tests/crop_cycles_test.php
 *
 * Builds four seasons of maize on a throw-away farm ("zz_", removed at the end) with known figures (harvests, sprays,
 * fertiliser, pest reports, weather), then checks: each record lands on the right cycle, starting a new cycle leaves the
 * old ones intact, the figures per cycle are exactly what was recorded, patterns over few seasons are hypotheses, the
 * AI's statements are checked against the records, and the right roles see the right things. No AI or network is used.
 * Needs migration v19. Run it against a development database only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
putenv('FFMS_NO_AI=1');
require_once __DIR__ . '/../api/config.php';
foreach (['Crop', 'PestDisease', 'Extra', 'CropCycle'] as $c) require_once __DIR__ . "/../api/controllers/{$c}Controller.php";

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
function call(array $u, string $class, string $method, array $body = [], array $args = [], array $get = []): array {
    Middleware::actAs($u);
    $o = new $class(); $o->internal = true; $o->bodyOverride = $body;
    $saved = $_GET; $_GET = $get;
    try { $o->$method(...$args); return [true, null]; }
    catch (InternalResult $r) { return $r->isError() ? [false, $r->getMessage()] : [true, $r->data]; }
    catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    finally { $_GET = $saved; Middleware::actAs(null); }
}
function one(string $sql, array $p = []) { $s = getDbConnection()->prepare($sql); $s->execute($p); return $s->fetchColumn(); }

$db = getDbConnection();
if (!(int)one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crop_cycle_analyses'")) exit("Run php database/migrate_v19.php first.\n");
$hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
$mk = function (string $name, string $role) use ($db, $hash) {
    $db->prepare('INSERT INTO users (name, email, password_hash, role, active) VALUES (?, ?, ?, ?, 1)')->execute(["zz_{$name}", 'zz_' . strtolower($name) . '_' . bin2hex(random_bytes(3)) . '@ffms.test', $hash, $role]);
    return ['id' => (int)$db->lastInsertId(), 'role' => $role];
};
$owner = $mk('Owner', 'farm_owner'); $manager = $mk('Manager', 'manager'); $worker = $mk('Worker', 'worker'); $outsider = $mk('Outsider', 'farm_owner');
$db->prepare("INSERT INTO farms (owner_id, name, location) VALUES (?, 'zz_Cycles Farm', 'test')")->execute([$owner['id']]);
$farmId = (int)$db->lastInsertId();
foreach ([$manager, $worker] as $m) $db->prepare('INSERT INTO farm_members (farm_id, user_id) VALUES (?, ?)')->execute([$farmId, $m['id']]);
$db->prepare("INSERT INTO fields (farm_id, name, size_hectares) VALUES (?, 'zz Block', 4)")->execute([$farmId]);
$fieldId = (int)$db->lastInsertId();
Scope::flush();
$crop = 'zzMaize';

// Four past seasons: planted, sprayed, harvested. More rain went with more yield in every season.
$seasons = [
    ['2022-11-15', '2023-04-10', 2.0, 9000,  300, 2],   // planting, harvest, area ha, kg, rain mm (spread over the season), sprays
    ['2023-11-20', '2024-04-15', 2.0, 11000, 450, 3],
    ['2024-11-18', '2025-04-12', 2.0, 13000, 600, 3],
    ['2025-04-05', '2025-08-20', 2.0, 7000,  100, 1],
];
$ids = [];
try {
    foreach ($seasons as $i => [$plant, $harv, $area, $kg, $rain, $sprays]) {
        $db->prepare("INSERT INTO crops (field_id, crop_name, variety, planting_date, season, area_ha, status, actual_harvest_date, yield_kg) VALUES (?, ?, 'zz', ?, ?, ?, 'harvested', ?, ?)")
           ->execute([$fieldId, $crop, $plant, CropCycles::season($plant), $area, $harv, $kg]);
        $cid = (int)$db->lastInsertId(); $ids[] = $cid;
        $db->prepare('INSERT INTO harvests (crop_id, harvest_date, quantity_kg, losses_kg) VALUES (?, ?, ?, ?)')->execute([$cid, $harv, $kg, $kg * 0.05]);
        // Weather: rain on 10 evenly spaced days, dry days in between, every day of the season logged
        $days = (int)round((strtotime($harv) - strtotime($plant)) / 86400);
        for ($d = 0; $d <= $days; $d++) {
            $date = date('Y-m-d', strtotime("{$plant} +{$d} days"));
            $r = ($d % (int)ceil($days / 10) === 0) ? $rain / 10 : 0;
            $db->prepare("INSERT INTO weather_logs (farm_id, date, rainfall_mm, temp_c, source) VALUES (?, ?, ?, 24, 'manual')")->execute([$farmId, $date, $r]);
        }
    }

    // ── Seasons and links ─────────────────────────────────────────────────────
    check('season labels: Nov = rainy season across two years, Apr = dry season', CropCycles::season('2024-11-18') === '2024/25 rainy' && CropCycles::season('2025-02-01') === '2024/25 rainy' && CropCycles::season('2025-04-05') === '2025 dry');

    // Sprays and fertiliser recorded through the crop page, with their details
    foreach ($seasons as $i => $s) {
        for ($k = 0; $k < $s[5]; $k++) {
            $date = date('Y-m-d', strtotime($s[0] . ' +' . (30 + $k * 14) . ' days'));
            [$ok, $a] = call($manager, 'CropController', 'createActivity', ['type' => 'spray', 'date' => $date, 'notes' => 'zz Emamectin', 'target' => 'Fall armyworm', 'rate' => '0.4 kg/ha', 'interval_days' => 14], [$ids[$i]]);
            if (!$ok) check('spray recorded', false, (string)$a);
        }
        call($manager, 'CropController', 'createActivity', ['type' => 'fertilizer', 'date' => date('Y-m-d', strtotime($s[0] . ' +21 days')), 'notes' => 'zz Urea top dressing', 'rate' => '200 kg/ha'], [$ids[$i]]);
    }
    $spray = (int)one("SELECT id FROM crop_activities WHERE crop_id = ? AND type = 'spray' ORDER BY id LIMIT 1", [$ids[0]]);
    check('a spray keeps its target, rate and interval', one('SELECT CONCAT(target, "|", rate, "|", interval_days) FROM crop_activities WHERE id = ?', [$spray]) === 'Fall armyworm|0.4 kg/ha|14');
    [$ok, $e] = call($manager, 'CropController', 'createActivity', ['type' => 'weeding', 'date' => '2023-01-10', 'target' => 'Fall armyworm'], [$ids[0]]);
    check('a target pest on weeding is refused (only spraying has one)', !$ok, (string)$e);
    [$ok, $e] = call($manager, 'CropController', 'createActivity', ['type' => 'spray', 'date' => '2022-06-01'], [$ids[0]]);
    check('work dated long before the planting belongs to an earlier cycle: refused', !$ok, (string)$e);
    [$ok, $e] = call($manager, 'CropController', 'createActivity', ['type' => 'spray', 'date' => '2023-09-01'], [$ids[0]]);
    check('work dated after the cycle ended belongs to the crop now in the field: refused', !$ok, (string)$e);
    [$ok, $u] = call($manager, 'CropController', 'updateActivity', ['outcome' => 'effective', 'notes' => 'zz Emamectin, larvae dead after 3 days'], [$spray]);
    check('the result of a spray can be added afterwards', $ok && $u['outcome'] === 'effective', json_encode($u));
    [$ok, $e] = call($manager, 'CropController', 'updateActivity', ['date' => '2023-01-01'], [$spray]);
    check('...but its date (and stock) cannot be changed that way', !$ok, (string)$e);

    // Pest reports and scouting land on the cycle growing on the field that day
    [$ok, $r] = call($owner, 'PestDiseaseController', 'createReport', ['host' => 'plant', 'type' => 'pest', 'name' => 'Fall armyworm', 'date' => '2023-01-05', 'field_id' => $fieldId, 'severity' => 'high']);
    check('a pest report on the field is linked to the cycle of that date', $ok && (int)$r['crop_id'] === $ids[0], json_encode($r['crop_id'] ?? $r));
    [$ok, $r2] = call($owner, 'PestDiseaseController', 'createReport', ['host' => 'plant', 'type' => 'pest', 'name' => 'Aphids', 'date' => '2023-09-15', 'field_id' => $fieldId, 'severity' => 'low']);
    check('a report between cycles (nothing growing) stays unlinked', $ok && $r2['crop_id'] === null, json_encode($r2['crop_id'] ?? $r2));
    [$ok, $e] = call($owner, 'PestDiseaseController', 'createReport', ['host' => 'plant', 'type' => 'pest', 'name' => 'Aphids', 'date' => '2023-01-05', 'field_id' => $fieldId, 'crop_id' => 999999999]);
    check('a crop from another field is refused', !$ok, (string)$e);
    [$ok, $sc] = call($manager, 'ExtraController', 'dispatch', ['field_id' => $fieldId, 'scout_date' => '2024-12-20', 'finding' => 'zz armyworm', 'plants_checked' => 20, 'plants_affected' => 6], ['scouting', null, null, 'POST']);
    check('a scouting finding is linked to the cycle of that date', $ok && (int)$sc['crop_id'] === $ids[2], json_encode($sc['crop_id'] ?? $sc));

    // ── The figures per cycle ────────────────────────────────────────────────
    [$ok, $d] = call($worker, 'CropCycleController', 'cycles', [], [], ['crop' => $crop]);
    $c = $d['facts']['cycles'] ?? [];
    check('all four cycles of the crop, in planting order, numbered', $ok && count($c) === 4 && array_column($c, 'cycle_no') === [1, 2, 3, 4] && array_column($c, 'id') === $ids, json_encode(array_column($c, 'id')));
    check('yield per hectare = harvested kg / area (9,000 kg on 2 ha = 4.5 t/ha)', ($c[0]['yield_t_ha'] ?? null) == 4.5 && $c[2]['yield_t_ha'] == 6.5);
    check('sprays per cycle, products, targets, days between sprays', $c[1]['sprays']['applications'] === 3 && $c[1]['sprays']['avg_days_between'] == 14.0 && $c[1]['sprays']['targets'] === ['Fall armyworm'] && $c[1]['sprays']['products'] === ['zz Emamectin'], json_encode($c[1]['sprays']));
    check('the spray programme lists each application with its day after planting', $c[0]['spray_program'][0]['dap'] === 30 && $c[0]['spray_program'][0]['outcome'] === 'effective' && $c[0]['spray_program'][1]['days_since_last'] === 14);
    check('pest reports and scouting belong to their own cycle', $c[0]['pests']['reports'] === 1 && $c[0]['pests']['high'] === 1 && $c[1]['pests']['reports'] === 0 && $c[2]['pests']['scouting_findings'] === 1);
    check('rain during each cycle is the sum of the weather log (300 mm)', ($c[0]['weather']['rain_mm'] ?? null) == 300 && $c[0]['weather']['coverage_pct'] === 100, json_encode($c[0]['weather']));
    check('losses as a share of the harvest (5%)', $c[0]['loss_pct'] == 5.0);
    check('what is missing is listed per cycle (no soil test, no growth measurements)', in_array('No soil test for the field before planting', $c[0]['gaps'], true) && in_array('No growth measurements', $c[0]['gaps'], true));
    check('a farm worker sees no costs', !array_key_exists('costs', $c[0]));
    [$ok, $d2] = call($owner, 'CropCycleController', 'cycles', [], [], ['crop' => $crop]);
    check('the owner sees costs per cycle', $ok && array_key_exists('costs', $d2['facts']['cycles'][0]));
    [$ok, $o] = call($outsider, 'CropCycleController', 'cycles', [], [], ['crop' => $crop]);
    check('someone from another farm sees none of these cycles', $ok && $o['facts']['cycles'] === []);

    // ── A new cycle leaves the old ones as they were ─────────────────────────
    $before = json_encode(array_map(function ($x) { return [$x['yield_kg'], $x['sprays']['applications'], $x['pests']['reports']]; }, $c));
    [$ok, $new] = call($manager, 'CropController', 'createCrop', ['field_id' => $fieldId, 'crop_name' => $crop, 'status' => 'growing', 'planting_date' => date('Y-m-d', strtotime('-20 days'))]);
    [$ok2, $d3] = call($worker, 'CropCycleController', 'cycles', [], [], ['crop' => $crop]);
    $after = json_encode(array_map(function ($x) { return [$x['yield_kg'], $x['sprays']['applications'], $x['pests']['reports']]; }, array_slice($d3['facts']['cycles'], 0, 4)));
    check('planting the crop again starts cycle 5 with its own season', $ok && count($d3['facts']['cycles']) === 5 && $d3['facts']['cycles'][4]['cycle_no'] === 5 && $new['season'] === CropCycles::season($new['planting_date']), json_encode($new['season'] ?? $new));
    check('...and cycles 1 to 4 keep exactly their records', $before === $after);

    // ── Comparison: facts versus hypotheses ──────────────────────────────────
    $cmp = $d3['comparison'];
    $rainF = array_values(array_filter($cmp['findings'], function ($f) { return ($f['factor'] ?? '') === 'rain'; }));
    check('rain moved with yield in all 4 harvested cycles: reported as a data-backed association, not a cause', $rainF && $rainF[0]['kind'] === 'data' && stripos($rainF[0]['text'], 'not proof of cause') !== false, json_encode($rainF));
    [$ok, $d4] = call($worker, 'CropCycleController', 'cycles', [], [], ['crop' => $crop, 'ids' => implode(',', array_slice($ids, 0, 3))]);
    $rainF3 = array_values(array_filter($d4['comparison']['findings'], function ($f) { return ($f['factor'] ?? '') === 'rain'; }));
    check('the same pattern over only 3 cycles is a hypothesis', $rainF3 && $rainF3[0]['kind'] === 'hypothesis', json_encode($rainF3));
    check('the best and weakest cycle are compared factor by factor (rain: as logged in each season)', (bool)array_filter($cmp['differences'], function ($x) use ($c) { return $x['factor'] === 'rain' && $x['best'] == $c[2]['weather']['rain_mm'] && $x['weakest'] == $c[3]['weather']['rain_mm']; }), json_encode($cmp['differences']));
    check('past spray programmes are never offered as a prescription', (bool)array_filter($cmp['suggestions'], function ($s) { return $s['basis'] === 'safety' && stripos($s['text'], 'not a prescription') !== false; }));
    [$ok, $one] = call($worker, 'CropCycleController', 'cycles', [], [], ['crop' => $crop, 'ids' => (string)$ids[0]]);
    check('with one harvested cycle, it says there is not enough to compare', $ok && !$one['comparison']['sufficient'] && stripos(implode(' ', $one['comparison']['gaps']), 'at least two') !== false);

    // ── The AI's answer is checked against the records ───────────────────────
    $facts = $d3['facts'];
    $fake = ['summary' => 'Four seasons of zzMaize; the best yielded 6.5 t/ha.',
             'findings' => [['text' => 'Nov 2024 yielded 6.5 t/ha, 44% more than Nov 2022 (4.5 t/ha).', 'kind' => 'data', 'cycle_ids' => [$ids[2], $ids[0], 424242]],
                            ['text' => 'Yield was 8.9 t/ha in the best season.', 'kind' => 'data'],
                            ['text' => 'More sprays led to higher yield.', 'kind' => 'data']],
             'suggestions' => [['text' => 'Spray emamectin at the same rate as last season.', 'basis' => 'data'], ['text' => 'Record the area planted each season.', 'basis' => 'gap']],
             'data_gaps' => ['No soil tests']];
    $few = $d4['comparison'];
    $g = CropAnalysis::ground($facts, $few, $fake);
    check('a statement whose figures are all on record is kept', $g['findings'] && strpos($g['findings'][0]['text'], '44%') !== false);
    check('a statement with a figure not on record (8.9 t/ha) is removed and reported', count($g['removed']) === 1 && strpos($g['removed'][0]['why'], '8.9') !== false, json_encode($g['removed']));
    check('with few cycles, "led to" is turned into a hypothesis', (bool)array_filter($g['findings'], function ($f) { return strpos($f['text'], 'led to') !== false && $f['kind'] === 'hypothesis'; }));
    check('cycle ids not in the data are dropped', $g['findings'][0]['cycle_ids'] === [$ids[2], $ids[0]]);
    check('a suggestion about spraying is flagged for the label and safety reminder, and the reminder is always added', $g['suggestions'][0]['safety'] === true && end($g['suggestions'])['basis'] === 'safety');

    // ── Running and saving the analysis ──────────────────────────────────────
    [$ok, $e] = call($worker, 'CropCycleController', 'analyse', ['crop' => $crop]);
    check('a farm worker cannot run the analysis', !$ok);
    [$ok, $an] = call($manager, 'CropCycleController', 'analyse', ['crop' => $crop]);
    check('a manager runs it; without AI the rule-based analysis is used and says so', $ok && $an['method'] === 'rules' && $an['result']['reason'] !== '' && $an['result']['findings'], json_encode(array_keys($an ?? [])));
    [$ok, $again] = call($manager, 'CropCycleController', 'analyse', ['crop' => $crop]);
    check('the same records give the saved analysis back instead of a new one', $ok && $again['cached'] && $again['id'] === $an['id']);
    [$ok, $list] = call($worker, 'CropCycleController', 'analyses', [], [], ['crop' => $crop]);
    check('earlier analyses can be read back by the farm', $ok && count($list) === 1);
    [$ok, $none] = call($outsider, 'CropCycleController', 'analyses', [], [], ['crop' => $crop]);
    check('...but not by another farm', $ok && $none === []);
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Middleware::actAs(null);
    $db->prepare('DELETE FROM crop_cycle_analyses WHERE crop_name = ?')->execute([$crop]);
    $db->prepare('DELETE FROM pest_disease_reports WHERE field_id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM scouting_observations WHERE field_id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM crop_activities WHERE crop_id IN (SELECT id FROM crops WHERE field_id = ?)')->execute([$fieldId]);
    $db->prepare('DELETE FROM harvests WHERE crop_id IN (SELECT id FROM crops WHERE field_id = ?)')->execute([$fieldId]);
    $db->prepare('DELETE FROM crops WHERE field_id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM weather_logs WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM fields WHERE id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM farms WHERE id = ?')->execute([$farmId]);
    $uids = implode(',', array_map(function ($u) { return (int)$u['id']; }, [$owner, $manager, $worker, $outsider]));
    $db->exec("DELETE FROM notifications WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM message_outbox WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM users WHERE id IN ({$uids})");
}
echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
