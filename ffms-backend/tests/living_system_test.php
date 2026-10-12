<?php
/**
 * The living system, checked end to end against the real database:  php tests/living_system_test.php
 *
 * Builds a throw-away farm (everything is named "zz_" and removed at the end), then runs the real controllers and
 * services as real roles: stock that follows the work, harvests into storage, sales that cannot exceed the harvest,
 * servicing by hours, the audit hash chain, prepared work and plans with per-role confirmation, the Autopilot's rain
 * guard and its undo, the photo-to-plan service, and field boundaries. No AI service and no network are needed.
 * Run it against a development database only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/services/Autopilot.php';
require_once __DIR__ . '/../api/services/ActionPlans.php';
require_once __DIR__ . '/../api/controllers/FarmController.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
/** Run a controller method as a person; returns [ok, data or error message]. */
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
$hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
$mk = function (string $name, string $role) use ($db, $hash) {
    $db->prepare('INSERT INTO users (name, email, password_hash, role, active) VALUES (?, ?, ?, ?, 1)')->execute(["zz_{$name}", 'zz_' . strtolower($name) . '_' . bin2hex(random_bytes(3)) . '@ffms.test', $hash, $role]);
    return ['id' => (int)$db->lastInsertId(), 'role' => $role];
};
$owner = $mk('Owner', 'farm_owner'); $manager = $mk('Manager', 'manager'); $agro = $mk('Agro', 'agronomist'); $worker = $mk('Worker', 'worker'); $outsider = $mk('Outsider', 'farm_owner');
$db->prepare("INSERT INTO farms (owner_id, name, location, latitude, longitude, boundary) VALUES (?, 'zz_Living Test Farm', 'test', -15.40, 28.30, ?)")
   ->execute([$owner['id'], json_encode([[-15.398, 28.298], [-15.398, 28.302], [-15.402, 28.302], [-15.402, 28.298]])]);
$farmId = (int)$db->lastInsertId();
foreach ([$manager, $agro, $worker] as $m) $db->prepare('INSERT INTO farm_members (farm_id, user_id) VALUES (?, ?)')->execute([$farmId, $m['id']]);
Scope::flush();

try {
    // ── Fields drawn on the map ──────────────────────────────────────────────
    $sq = [[-15.3990, 28.2990], [-15.3990, 28.299932], [-15.399905, 28.299932], [-15.399905, 28.2990]];   // ~1 ha (100 m x 100 m)
    $m = FarmController::measure($sq);
    check('field area: a 100 m square measures about 1 ha', abs($m['hectares'] - 1.0) < 0.06, (string)$m['hectares']);
    [$ok, $f] = call($owner, 'FarmController', 'createField', ['name' => 'zz Block A', 'size_hectares' => 0, 'soil_type' => 'Loamy', 'boundary' => $sq], [$farmId]);
    check('field drawn on the map is saved, with its size taken from the drawing', $ok && abs((float)$f['size_hectares'] - 1.0) < 0.06 && count($f['boundary']) === 4 && !$f['warnings'], json_encode($f));
    $fieldId = (int)$f['id'];
    [$ok, $f2] = call($owner, 'FarmController', 'createField', ['name' => 'zz Outside', 'size_hectares' => 1, 'boundary' => [[-15.39, 28.29], [-15.39, 28.291], [-15.391, 28.291]]], [$farmId]);
    check('a field drawn outside the farm boundary is saved with a warning', $ok && !empty($f2['warnings']), json_encode($f2['warnings'] ?? null));
    [$ok, $e] = call($owner, 'FarmController', 'createField', ['name' => 'zz Bad', 'size_hectares' => 1, 'boundary' => [[-15.39, 28.29], [-15.39, 28.291]]], [$farmId]);
    check('a boundary with fewer than 3 corners is refused', !$ok);
    [$ok, $map] = call($worker, 'FarmController', 'farmMap', [], [$farmId]);
    check('the living map lists fields with their shapes for any farm member', $ok && $map['total'] === 2 && $map['drawn'] === 2, json_encode(array_keys($map ?? [])));
    [$ok] = call($outsider, 'FarmController', 'farmMap', [], [$farmId]);
    check('someone from another farm cannot see the map', !$ok);

    // ── Stock follows the work ───────────────────────────────────────────────
    $db->prepare("INSERT INTO crops (field_id, crop_name, variety, planting_date, expected_harvest_date, status) VALUES (?, 'Tomatoes', 'zz', CURDATE() - INTERVAL 60 DAY, CURDATE() + INTERVAL 20 DAY, 'growing')")->execute([$fieldId]);
    $cropId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_items (farm_id, item_name, category, quantity, unit, reorder_level) VALUES (?, 'zz Mancozeb 80% WP', 'chemical', 10, 'kg', 2)")->execute([$farmId]);
    $itemId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_costs (farm_id, item_id, unit_cost) VALUES (?, ?, 120)')->execute([$farmId, $itemId]);
    [$ok, $a] = call($manager, 'CropController', 'createActivity', ['type' => 'spray', 'date' => date('Y-m-d'), 'item_id' => $itemId, 'quantity' => 2.5], [$cropId]);
    check('a spray with a product takes it out of stock', $ok && (float)one('SELECT quantity FROM inventory_items WHERE id = ?', [$itemId]) === 7.5, json_encode($a));
    check('... with a stock movement and the cost kept on the activity (2.5 x K120)', $ok && (float)$a['cost'] === 300.0 && (int)one("SELECT COUNT(*) FROM stock_movements WHERE item_id = ? AND type = 'stock_out'", [$itemId]) === 1);
    [$ok, $e] = call($manager, 'CropController', 'createActivity', ['type' => 'spray', 'date' => date('Y-m-d'), 'item_id' => $itemId, 'quantity' => 50], [$cropId]);
    check('more than is in stock: refused, and nothing is half-saved', !$ok && (float)one('SELECT quantity FROM inventory_items WHERE id = ?', [$itemId]) === 7.5 && (int)one('SELECT COUNT(*) FROM crop_activities WHERE crop_id = ?', [$cropId]) === 1, (string)$e);
    [$ok, $e] = call($agro, 'CropController', 'createActivity', ['type' => 'spray', 'date' => date('Y-m-d'), 'item_id' => $itemId, 'quantity' => 1], [$cropId]);
    check('an agronomist (no stock rights) cannot take stock out with an activity', !$ok, (string)$e);
    [$ok, $r] = call($manager, 'PestDiseaseController', 'createReport', ['type' => 'disease', 'name' => 'Late blight', 'date' => date('Y-m-d'), 'field_id' => $fieldId, 'severity' => 'high', 'item_id' => $itemId, 'quantity_used' => 1.5]);
    check('a treatment with a product takes it out of stock too', $ok && (float)one('SELECT quantity FROM inventory_items WHERE id = ?', [$itemId]) === 6.0 && (int)$r['item_id'] === $itemId, json_encode($r));
    $reportId = (int)($r['id'] ?? 0);

    // ── Harvests into storage; sales cannot exceed the harvest ───────────────
    $db->prepare("INSERT INTO warehouses (farm_id, name, capacity_kg, type) VALUES (?, 'zz Cold Room', 1000, 'cold')")->execute([$farmId]);
    $whId = (int)$db->lastInsertId();
    [$ok, $h] = call($manager, 'HarvestController', 'createHarvest', ['crop_id' => $cropId, 'harvest_date' => date('Y-m-d'), 'quantity_kg' => 600, 'losses_kg' => 50, 'warehouse_id' => $whId, 'final' => false]);
    check('a harvest goes straight into the chosen store (net of losses)', $ok && (float)one('SELECT SUM(quantity_kg) FROM warehouse_stock WHERE harvest_id = ? AND date_out IS NULL', [$h['id'] ?? 0]) === 550.0, json_encode($h));
    check('one pick of several keeps the crop growing, with its yield updated', one('SELECT status FROM crops WHERE id = ?', [$cropId]) === 'growing' && (float)one('SELECT yield_kg FROM crops WHERE id = ?', [$cropId]) === 600.0);
    [$ok, $e] = call($manager, 'HarvestController', 'createHarvest', ['crop_id' => $cropId, 'harvest_date' => date('Y-m-d'), 'quantity_kg' => 900, 'warehouse_id' => $whId]);
    check('a harvest bigger than the free space is refused with the space left', !$ok && strpos((string)$e, '450') !== false, (string)$e);
    $harvestId = (int)$h['id'];
    $db->prepare("INSERT INTO customers (name, farm_id, type) VALUES ('zz Buyer', ?, 'business')")->execute([$farmId]);
    $custId = (int)$db->lastInsertId();
    [$ok, $e] = call($owner, 'SalesController', 'createOrder', ['customer_id' => $custId, 'harvest_id' => $harvestId, 'quantity_kg' => 700, 'unit_price' => 9, 'order_date' => date('Y-m-d')]);
    check('selling more than the harvest left is refused', !$ok && strpos((string)$e, '550') !== false, (string)$e);
    [$ok, $o] = call($owner, 'SalesController', 'createOrder', ['customer_id' => $custId, 'harvest_id' => $harvestId, 'quantity_kg' => 200, 'unit_price' => 9, 'order_date' => date('Y-m-d')]);
    check('a sale within the harvest is accepted', $ok, (string)($o['id'] ?? ''));
    [$ok] = call($owner, 'SalesController', 'updateOrderStatus', ['status' => 'delivered'], [(int)$o['id']]);
    check('delivering it takes 200 kg out of the store (350 left in, 200 dated out)', $ok && (float)one('SELECT SUM(quantity_kg) FROM warehouse_stock WHERE harvest_id = ? AND date_out IS NULL', [$harvestId]) === 350.0
        && (float)one('SELECT SUM(quantity_kg) FROM warehouse_stock WHERE harvest_id = ? AND date_out IS NOT NULL', [$harvestId]) === 200.0);
    [$ok, $hl] = call($owner, 'HarvestController', 'getHarvest', [], [$harvestId]);
    check('the harvest shows what is sold and what is left to sell', $ok && (float)$hl['sold_kg'] === 200.0 && (float)$hl['available_kg'] === 350.0, json_encode($hl));

    // ── Machinery servicing by hours ─────────────────────────────────────────
    [$ok, $eq] = call($manager, 'EquipmentController', 'createEquipment', ['farm_id' => $farmId, 'name' => 'zz Tractor', 'service_interval_hours' => 100]);
    $eqId = (int)($eq['id'] ?? 0);
    call($worker, 'EquipmentController', 'logUsage', ['date' => date('Y-m-d'), 'hours_used' => 85], [$eqId]);
    [$ok, $u2] = call($worker, 'EquipmentController', 'logUsage', ['date' => date('Y-m-d'), 'hours_used' => 10], [$eqId]);
    check('95 of 100 hours run: service "soon", and the managers are told', $ok && $u2['service']['state'] === 'soon' && (int)one("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND message LIKE '%zz Tractor%'", [$manager['id']]) >= 1, json_encode($u2['service'] ?? null));

    // ── Audit hash chain ─────────────────────────────────────────────────────
    $v = AuditController::verifyChain($db);
    check('the audit chain verifies end to end', $v['intact'] && $v['checked'] > 0, json_encode($v['problem']));
    $db->beginTransaction();
    $last = (int)one('SELECT MAX(id) FROM audit_logs');
    $db->prepare("UPDATE audit_logs SET details = CONCAT(COALESCE(details, ''), ' (edited)') WHERE id = ?")->execute([$last - 3]);
    $v2 = AuditController::verifyChain($db);
    $db->rollBack();
    check('editing an old audit entry is detected', !$v2['intact'] && $v2['problem']['kind'] === 'changed' && $v2['problem']['id'] === $last - 3, json_encode($v2['problem']));
    $db->beginTransaction();
    $db->prepare('DELETE FROM audit_logs WHERE id = ?')->execute([$last - 5]);
    $v3 = AuditController::verifyChain($db);
    $db->rollBack();
    check('deleting an audit entry is detected', !$v3['intact'] && $v3['problem']['kind'] === 'removed', json_encode($v3['problem']));

    // ── Prepared work: who may confirm what ──────────────────────────────────
    $db->prepare("INSERT INTO suppliers (name, farm_id) VALUES ('zz Agro Supplies', ?)")->execute([$farmId]);
    $supId = (int)$db->lastInsertId();
    $po = AssistantActions::store(['farm_id' => $farmId, 'source' => 'autopilot', 'dedupe_key' => 'zz-test-po-' . $farmId, 'action' => 'purchase_order', 'title' => 'zz Order Mancozeb',
        'lines' => ['test'], 'args' => ['supplier_id' => $supId, 'item_description' => 'zz Mancozeb', 'quantity' => 5, 'unit_cost' => 120, 'order_date' => date('Y-m-d'), 'supplier_name' => 'zz',
        '_editable' => ['quantity' => ['type' => 'number', 'label' => 'Quantity', 'min' => 0, 'max' => 50]]], 'expires_at' => date('Y-m-d 23:59:59')]);
    $ids = function ($u) use ($farmId) { $out = []; foreach (AssistantActions::inbox($u, $farmId) as $g) foreach ($g['cards'] as $c) $out[] = $c['id']; return $out; };
    check('a farm purchase order waits for the manager', in_array($po, $ids($manager), true));
    check('... but not for the worker or the agronomist (their roles cannot order)', !in_array($po, $ids($worker), true) && !in_array($po, $ids($agro), true));
    check('... and not for someone from another farm', !in_array($po, $ids($outsider), true));
    check('the same work is never prepared twice (dedupe)', AssistantActions::exists('zz-test-po-' . $farmId));
    Middleware::actAs($worker);
    try { AssistantActions::confirm($worker, $po); $okW = true; } catch (RuntimeException $e) { $okW = false; }
    check('the worker cannot confirm it', !$okW);
    Middleware::actAs($manager);
    try { AssistantActions::confirm($manager, $po, ['quantity' => 500]); $over = true; } catch (RuntimeException $e) { $over = false; }
    check('an adjusted quantity outside its limits is refused', !$over);
    $res = AssistantActions::confirm($manager, $po, ['quantity' => 8]);
    Middleware::actAs(null);
    check('confirmed with an adjusted quantity: the purchase order is raised for 8', $res['status'] === 'done' && (float)one('SELECT quantity FROM purchase_orders WHERE farm_id = ? AND supplier_id = ?', [$farmId, $supId]) === 8.0, json_encode($res));
    check('confirmed work is in the audit trail', (int)one("SELECT COUNT(*) FROM audit_logs WHERE action = 'AUTOPILOT_CONFIRMED' AND resource_id = ?", [$po]) === 1);

    // ── Autopilot rain guard, and undo ───────────────────────────────────────
    $db->prepare("INSERT INTO irrigation_systems (field_id, type, water_source, status) VALUES (?, 'drip', 'zz borehole', 'active')")->execute([$fieldId]);
    $sysId = (int)$db->lastInsertId();
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $db->prepare('INSERT INTO irrigation_schedules (system_id, scheduled_date, water_used_liters) VALUES (?, ?, 20000)')->execute([$sysId, $tomorrow]);
    $schedId = (int)$db->lastInsertId();
    $ap = (new ReflectionClass('Autopilot'))->newInstanceWithoutConstructor();
    $rp = new ReflectionProperty('Autopilot', 'db'); $rp->setAccessible(true); $rp->setValue($ap, $db);
    $rs = new ReflectionProperty('Autopilot', 'set'); $rs->setAccessible(true); $rs->setValue($ap, Autopilot::DEFAULTS);
    $rt = new ReflectionProperty('Autopilot', 'tally'); $rt->setAccessible(true); $rt->setValue($ap, ['acted' => 0, 'prepared' => 0, 'alerted' => 0, 'checked' => 0]);
    $guard = new ReflectionMethod('Autopilot', 'weatherGuard'); $guard->setAccessible(true);
    $today = date('Y-m-d');
    $wet = ['today' => $today, 'weather' => ['available' => true, 'daily' => [
        ['date' => $today, 'rain_mm' => 14, 'rain_prob' => 90, 'wind_kmh' => 10, 'rh_mean' => 85],
        ['date' => $tomorrow, 'rain_mm' => 9, 'rain_prob' => 80, 'wind_kmh' => 12, 'rh_mean' => 88],
        ['date' => date('Y-m-d', strtotime('+2 days')), 'rain_mm' => 0, 'rain_prob' => 10, 'wind_kmh' => 8, 'rh_mean' => 60]]]];
    $guard->invoke($ap, ['id' => $farmId, 'name' => 'zz_Living Test Farm'], $wet);
    $moved = one('SELECT scheduled_date FROM irrigation_schedules WHERE id = ?', [$schedId]);
    check('heavy rain forecast (19 mm expected): tomorrow\'s watering is moved past the rain', $moved === date('Y-m-d', strtotime('+2 days')), (string)$moved);
    check('... the field team is told', (int)one("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND message LIKE 'Rain guard%' AND created_at >= CURDATE()", [$manager['id']]) >= 1);
    $guard->invoke($ap, ['id' => $farmId, 'name' => 'zz_Living Test Farm'], $wet);
    check('... and running again does not move it twice', one('SELECT scheduled_date FROM irrigation_schedules WHERE id = ?', [$schedId]) === $moved);
    $dry = $wet; $dry['weather']['daily'][0]['rain_mm'] = 0.5; $dry['weather']['daily'][1]['rain_mm'] = 0;
    $db->prepare('INSERT INTO irrigation_schedules (system_id, scheduled_date, water_used_liters) VALUES (?, ?, 20000)')->execute([$sysId, $tomorrow]);
    $sched2 = (int)$db->lastInsertId();
    $guard->invoke($ap, ['id' => $farmId, 'name' => 'zz_Living Test Farm'], $dry);
    check('dry forecast: watering is left alone', one('SELECT scheduled_date FROM irrigation_schedules WHERE id = ?', [$sched2]) === $tomorrow);
    $evId = (int)one("SELECT id FROM autopilot_events WHERE farm_id = ? AND kind = 'acted' ORDER BY id DESC LIMIT 1", [$farmId]);
    try { Autopilot::undo($worker, $evId); $wUndo = true; } catch (RuntimeException $e) { $wUndo = false; }
    check('a worker cannot undo it', !$wUndo);
    $u = Autopilot::undo($manager, $evId);
    check('the manager undoes it: the watering is back on its day', $u['undone'] && one('SELECT scheduled_date FROM irrigation_schedules WHERE id = ?', [$schedId]) === $tomorrow);
    try { Autopilot::undo($manager, $evId); $twice = true; } catch (RuntimeException $e) { $twice = false; }
    check('... and it cannot be undone twice', !$twice);

    // ── Photo diagnosis to a full plan ───────────────────────────────────────
    $db->prepare("INSERT INTO employees (farm_id, name, role) VALUES (?, 'zz Agnes', 'Sprayer')")->execute([$farmId]);
    $empId = (int)$db->lastInsertId();
    $kb = $db->query("SELECT id, name FROM pest_knowledge_base WHERE name = 'Late blight'")->fetch();
    $analysis = ['plausible' => true, 'observation' => 'zz dark lesions', 'severity' => 'high', 'see_expert' => false,
                 'candidates' => [['kb_id' => (int)$kb['id'], 'name' => 'Late blight', 'type' => 'disease', 'confidence' => 'high', 'reason' => 'zz water-soaked lesions']]];
    $db->prepare("INSERT INTO photos (farm_id, field_id, user_id, purpose, file, bytes, analysis) VALUES (?, ?, ?, 'diagnosis', 'zz_none.jpg', 1, ?)")->execute([$farmId, $fieldId, $manager['id'], json_encode($analysis)]);
    $photoId = (int)$db->lastInsertId();
    // earlier use on record, so the plan can suggest a rate: 2.5 kg on this ~1 ha field
    Middleware::actAs($manager);
    $plan = ActionPlans::fromPhoto($manager, $photoId, (int)$kb['id'], 'high');
    $acts = array_column($plan['cards'], 'action');
    check('the photo plan records the problem, books the spray and offers to assign it', in_array('pest_report', $acts, true) && in_array('reminder', $acts, true) && in_array('task', $acts, true), json_encode($acts));
    $report = $plan['cards'][0];
    check('... picks the product from stock and suggests the farm\'s own earlier rate (no invented dose)', strpos(implode(' ', $report['lines']), 'zz Mancozeb') !== false && !empty($report['editable']['quantity_used']['hint']) && strpos($report['editable']['quantity_used']['hint'], 'Same rate') !== false, json_encode($report));
    $agroPlan = ActionPlans::fromPhoto($agro, $photoId, (int)$kb['id'], 'high');
    check('an agronomist\'s plan leaves out what their role cannot do (assigning tasks)', !in_array('task', array_column($agroPlan['cards'], 'action'), true), json_encode(array_column($agroPlan['cards'], 'action')));
    $taskCard = null; foreach ($plan['cards'] as $c) if ($c['action'] === 'task') $taskCard = $c;
    $stockBefore = (float)one('SELECT quantity FROM inventory_items WHERE id = ?', [$itemId]);
    $out = AssistantActions::confirmPlan($manager, $plan['plan_id'], [$report['id'] => ['quantity_used' => 2], $taskCard['id'] => ['employee_id' => $empId]]);
    Middleware::actAs(null);
    check('confirming the plan runs every step', !$out['failed'] && count($out['results']) === count($plan['cards']), json_encode($out['failed']));
    check('... the report is saved with the photo attached', (int)one('SELECT COUNT(*) FROM photos WHERE id = ? AND report_id IS NOT NULL', [$photoId]) === 1);
    check('... 2 kg is issued from stock', abs($stockBefore - 2 - (float)one('SELECT quantity FROM inventory_items WHERE id = ?', [$itemId])) < 0.001);
    check('... the spray is on the calendar and Agnes has the task', (int)one("SELECT COUNT(*) FROM reminders WHERE farm_id = ? AND type = 'spray'", [$farmId]) >= 1 && (int)one("SELECT COUNT(*) FROM employee_tasks WHERE employee_id = ?", [$empId]) === 1);
    AssistantActions::cancelPlan($agro, $agroPlan['plan_id']);
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Middleware::actAs(null);
    // Clean up everything made here (the audit trail keeps its entries: it is append-only by design)
    $db->prepare('DELETE FROM photos WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM reminders WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM purchase_orders WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM sales_orders WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM customers WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM suppliers WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM assistant_actions WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM autopilot_events WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM inventory_costs WHERE farm_id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM farms WHERE id = ?')->execute([$farmId]);
    $uids = implode(',', array_map(function ($u) { return (int)$u['id']; }, [$owner, $manager, $agro, $worker, $outsider]));
    $db->exec("DELETE FROM notifications WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM message_outbox WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM users WHERE id IN ({$uids})");
}
echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
