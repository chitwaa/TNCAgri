<?php
/**
 * Status decides which details apply, checked against the real database:  php tests/status_rules_test.php
 *
 * Sends requests straight to the controllers (no form in between), as a real role on a throw-away farm (named "zz_",
 * removed at the end), and checks that contradictory records are refused and that details left over from an earlier
 * status are cleared: a failed crop has no yield, a harvest needs a planted crop, a cause belongs to a death, and so on.
 * Needs migrations v15 and v16. Run it against a development database only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
foreach (['Crop', 'Harvest', 'Finance', 'Extra'] as $c) require_once __DIR__ . "/../api/controllers/{$c}Controller.php";

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
function call(array $u, string $class, string $method, array $body = [], array $args = []): array {
    Middleware::actAs($u);
    $o = new $class(); $o->internal = true; $o->bodyOverride = $body;
    try { $o->$method(...$args); return [true, null]; }
    catch (InternalResult $r) { return $r->isError() ? [false, $r->getMessage()] : [true, $r->data]; }
    catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    finally { Middleware::actAs(null); }
}
function extra(array $u, string $slug, array $body, ?int $id = null): array { return call($u, 'ExtraController', 'dispatch', $body, [$slug, $id, null, $id ? 'PUT' : 'POST']); }
function one(string $sql, array $p = []) { $s = getDbConnection()->prepare($sql); $s->execute($p); return $s->fetchColumn(); }

$db = getDbConnection();
if (!(int)one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crops' AND COLUMN_NAME = 'failure_reason'")) exit("Run php database/migrate_v16.php first.\n");
$db->prepare("INSERT INTO users (name, email, password_hash, role, active) VALUES ('zz_Owner', ?, ?, 'farm_owner', 1)")->execute(['zz_owner_' . bin2hex(random_bytes(3)) . '@ffms.test', password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);
$owner = ['id' => (int)$db->lastInsertId(), 'role' => 'farm_owner'];
$db->prepare("INSERT INTO farms (owner_id, name, location) VALUES (?, 'zz_Status Rules Farm', 'test')")->execute([$owner['id']]);
$farmId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO fields (farm_id, name, size_hectares) VALUES (?, 'zz Block', 5)")->execute([$farmId]);
$fieldId = (int)$db->lastInsertId();
Scope::flush();
$today = date('Y-m-d'); $ago = function (int $d) { return date('Y-m-d', strtotime("-{$d} days")); }; $ahead = date('Y-m-d', strtotime('+20 days'));
$crop = function (array $extra) use ($fieldId) { return array_merge(['field_id' => $fieldId, 'crop_name' => 'zz Maize'], $extra); };

try {
    // ── Crops: each status allows only its own details ───────────────────────
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'failed', 'planting_date' => $ago(60), 'failed_date' => $ago(5), 'failure_reason' => 'drought', 'yield_kg' => 500]));
    check('Failed crop with a yield: refused', !$ok && stripos((string)$e, 'yield') !== false, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'failed', 'planting_date' => $ago(60), 'failure_reason' => 'drought']));
    check('Failed crop without the date it failed: refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'failed', 'planting_date' => $ago(60), 'failed_date' => $ago(5)]));
    check('Failed crop without a reason: refused', !$ok && stripos((string)$e, 'why') !== false, (string)$e);
    [$ok, $f] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'failed', 'planting_date' => $ago(60), 'failed_date' => $ago(5), 'failure_reason' => 'other', 'failure_reason_other' => 'zz Elephants']));
    check('Failed crop with date and reason (a new reason via Other) is saved, without yield', $ok && $f['failure_reason'] === 'zz_elephants' && $f['yield_kg'] === null, json_encode($f));
    $failedId = (int)($f['id'] ?? 0);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'harvested', 'planting_date' => $ago(120), 'actual_harvest_date' => $ago(2)]));
    check('Harvested crop without a yield: refused', !$ok && stripos((string)$e, 'yield') !== false, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'harvested', 'planting_date' => $ago(120), 'yield_kg' => 4000]));
    check('Harvested crop without a harvest date: refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'harvested', 'planting_date' => $ago(120), 'actual_harvest_date' => $ago(2), 'yield_kg' => 4000, 'failure_reason' => 'drought']));
    check('Harvested crop with a failure reason: refused', !$ok, (string)$e);
    [$ok, $h] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'harvested', 'planting_date' => $ago(120), 'actual_harvest_date' => $ago(2), 'yield_kg' => 4000]));
    check('Harvested crop with harvest date and yield is saved', $ok && (float)$h['yield_kg'] === 4000.0, json_encode($h));
    $harvestedId = (int)($h['id'] ?? 0);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'growing', 'planting_date' => $ahead]));
    check('Growing crop planted in the future: refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'growing', 'planting_date' => $ago(30), 'yield_kg' => 10]));
    check('Growing crop with a typed-in yield: refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'growing']));
    check('Growing crop without a planting date: refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'planned', 'planting_date' => $ahead, 'expected_harvest_date' => $ago(1)]));
    check('Expected harvest before planting: refused', !$ok, (string)$e);
    [$ok, $pl] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'planned', 'planting_date' => $ahead]));
    check('Planned crop with a future planting date is saved', $ok && $pl['status'] === 'planned', json_encode($pl));
    $plannedId = (int)($pl['id'] ?? 0);
    [$ok, $e] = call($owner, 'CropController', 'createCrop', $crop(['status' => 'dormant', 'planting_date' => $ago(3)]));
    check('An unknown status is refused, not quietly changed', !$ok, (string)$e);

    // Changing status: leftovers are cleared, contradictions refused
    [$ok, $u] = call($owner, 'CropController', 'updateCrop', ['status' => 'failed', 'failed_date' => $ago(1), 'failure_reason' => 'hail'], [$harvestedId]);
    check('Harvested -> Failed (no harvest records): the old yield and harvest date are cleared', $ok && $u['yield_kg'] === null && $u['actual_harvest_date'] === null && $u['failure_reason'] === 'hail', json_encode($u));
    [$ok, $e] = call($owner, 'CropController', 'updateCrop', ['yield_kg' => 300], [$harvestedId]);
    check('...and a yield cannot be put back on it while it is Failed', !$ok, (string)$e);
    [$ok, $u] = call($owner, 'CropController', 'updateCrop', ['status' => 'growing'], [$failedId]);
    check('Failed -> Growing: the failure details are cleared', $ok && $u['failed_date'] === null && $u['failure_reason'] === null, json_encode($u));
    $growingId = $failedId;

    // ── Harvest records follow the crop's status ──────────────────────────────
    [$ok, $e] = call($owner, 'HarvestController', 'createHarvest', ['crop_id' => $plannedId, 'harvest_date' => $today, 'quantity_kg' => 100]);
    check('A harvest on a Planned crop: refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'HarvestController', 'createHarvest', ['crop_id' => $harvestedId, 'harvest_date' => $today, 'quantity_kg' => 100]);
    check('A harvest on a Failed crop: refused', !$ok && stripos((string)$e, 'Failed') !== false, (string)$e);
    [$ok, $e] = call($owner, 'HarvestController', 'createHarvest', ['crop_id' => $growingId, 'harvest_date' => $ago(90), 'quantity_kg' => 100]);
    check('A harvest dated before planting: refused', !$ok, (string)$e);
    [$ok, $hv] = call($owner, 'HarvestController', 'createHarvest', ['crop_id' => $growingId, 'harvest_date' => $today, 'quantity_kg' => 250, 'final' => false]);
    check('One pick of a Growing crop is recorded; the crop stays Growing with that yield', $ok && one('SELECT status FROM crops WHERE id = ?', [$growingId]) === 'growing' && (float)one('SELECT yield_kg FROM crops WHERE id = ?', [$growingId]) === 250.0, json_encode($hv));
    [$ok, $e] = call($owner, 'CropController', 'updateCrop', ['status' => 'failed', 'failed_date' => $today, 'failure_reason' => 'pest'], [$growingId]);
    check('A crop with harvest records cannot be marked Failed', !$ok && stripos((string)$e, 'harvest record') !== false, (string)$e);
    [$ok, $e] = call($owner, 'CropController', 'updateCrop', ['status' => 'harvested', 'actual_harvest_date' => $today, 'yield_kg' => 999], [$growingId]);
    check('Harvested with a yield that differs from its harvest records: refused', !$ok, (string)$e);
    [$ok, $u] = call($owner, 'CropController', 'updateCrop', ['status' => 'harvested', 'actual_harvest_date' => $today], [$growingId]);
    check('Harvested with harvest records: the yield is their total', $ok && (float)$u['yield_kg'] === 250.0, json_encode($u));
    [$ok, $e] = extra($owner, 'harvest-plans', ['crop_id' => $harvestedId, 'planned_start' => $today, 'planned_end' => $ahead, 'target_kg' => 100]);
    check('A harvest plan for a Failed crop: refused', !$ok, (string)$e);

    // ── The same principle on other forms ─────────────────────────────────────
    [$ok, $e] = call($owner, 'FinanceController', 'createTransaction', ['farm_id' => $farmId, 'type' => 'income', 'category' => 'crop_sales', 'cost_type' => 'labour', 'amount' => 10, 'date' => $today]);
    check('Finance: income with a cost type is refused', !$ok, (string)$e);
    $db->prepare("INSERT INTO animals (farm_id, tag_number, species, sex, status) VALUES (?, 'zz-A1', 'Goat', 'female', 'alive')")->execute([$farmId]);
    $goat = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO animals (farm_id, tag_number, species, sex, status) VALUES (?, 'zz-A2', 'Goat', 'female', 'alive')")->execute([$farmId]);
    $goat2 = (int)$db->lastInsertId();
    [$ok, $e] = extra($owner, 'animal-events', ['event_type' => 'sold', 'animal_id' => $goat, 'event_date' => $today, 'cause' => 'disease']);
    check('Animal events: a sale with a cause of death is refused', !$ok && stripos((string)$e, 'death') !== false, (string)$e);
    [$ok, $e] = extra($owner, 'animal-events', ['event_type' => 'death', 'animal_id' => $goat, 'event_date' => $today, 'birth_weight_kg' => 3]);
    check('Animal events: a death with a birth weight is refused', !$ok, (string)$e);
    [$ok, $ev] = extra($owner, 'animal-events', ['event_type' => 'death', 'animal_id' => $goat, 'event_date' => $today, 'cause' => 'predator']);
    check('Animal events: a death with its cause is saved', $ok && $ev['cause'] === 'predator', json_encode($ev));
    [$ok, $e] = extra($owner, 'animal-treatments', ['animal_id' => $goat2, 'condition_name' => 'zz cough', 'treatment' => 'zz rest', 'start_date' => $today, 'withdrawal_days' => 0, 'route' => 'oral', 'outcome' => 'died', 'follow_up_date' => $ahead]);
    check('Treatments: a follow-up date for an animal that died is refused', !$ok, (string)$e);
    [$ok, $t] = extra($owner, 'animal-treatments', ['animal_id' => $goat2, 'condition_name' => 'zz cough', 'treatment' => 'zz rest', 'start_date' => $today, 'withdrawal_days' => 0, 'route' => 'oral', 'outcome' => 'ongoing', 'follow_up_date' => $ahead]);
    [$ok2, $t2] = $ok ? extra($owner, 'animal-treatments', ['outcome' => 'culled'], (int)$t['id']) : [false, null];
    check('Treatments: marking it culled clears the follow-up date left from before', $ok && $ok2 && $t2['follow_up_date'] === null, json_encode($t2));
    [$ok, $e] = extra($owner, 'seedling-batches', ['crop_name' => 'zz Tomato', 'sown_date' => $ago(10), 'quantity_sown' => 100, 'status' => 'transplanted']);
    check('Nursery: transplanted without how many: refused', !$ok, (string)$e);
    [$ok, $e] = extra($owner, 'seedling-batches', ['crop_name' => 'zz Tomato', 'sown_date' => $ago(10), 'quantity_sown' => 100, 'status' => 'sown', 'transplanted_qty' => 50]);
    check('Nursery: a batch still sown with a number transplanted: refused', !$ok, (string)$e);
    $db->prepare("INSERT INTO customers (farm_id, name) VALUES (?, 'zz Buyer')")->execute([$farmId]);
    $cust = (int)$db->lastInsertId();
    [$ok, $e] = extra($owner, 'contracts', ['farm_id' => $farmId, 'contract_type' => 'supplier', 'title' => 'zz seed supply', 'start_date' => $today, 'customer_id' => $cust, 'status' => 'draft']);
    check('Contracts: a supplier agreement with a customer is refused', !$ok, (string)$e);
    [$ok, $e] = extra($owner, 'land-use-plans', ['field_id' => $fieldId, 'season' => 'zz 2027', 'planned_use' => 'fallow', 'planned_crop' => 'Maize']);
    check('Land use: fallow land with a crop is refused', !$ok, (string)$e);
    [$ok, $lu] = extra($owner, 'land-use-plans', ['field_id' => $fieldId, 'season' => 'zz 2027', 'planned_use' => 'pasture', 'planned_crop' => 'Napier grass']);
    check('Land use: pasture with what is sown is saved', $ok && $lu['planned_crop'] === 'Napier grass', json_encode($lu));
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Middleware::actAs(null);
    $db->prepare('DELETE FROM harvests WHERE crop_id IN (SELECT id FROM crops WHERE field_id = ?)')->execute([$fieldId]);
    $db->prepare('DELETE FROM harvest_plans WHERE crop_id IN (SELECT id FROM crops WHERE field_id = ?)')->execute([$fieldId]);
    $db->prepare('DELETE FROM crops WHERE field_id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM animal_events WHERE animal_id IN (SELECT id FROM animals WHERE farm_id = ?)')->execute([$farmId]);
    $db->prepare('DELETE FROM animal_treatments WHERE animal_id IN (SELECT id FROM animals WHERE farm_id = ?)')->execute([$farmId]);
    foreach (['animals', 'seedling_batches', 'contracts', 'customers', 'land_use_plans', 'finance_transactions', 'notifications'] as $t) {
        try { $db->prepare("DELETE FROM {$t} WHERE farm_id = ?")->execute([$farmId]); } catch (PDOException $e) {}
    }
    $db->prepare('DELETE FROM fields WHERE id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM farms WHERE id = ?')->execute([$farmId]);
    $db->exec("DELETE FROM dropdown_options WHERE is_builtin = 0 AND value LIKE 'zz\\_%'");
    $db->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$owner['id']]);
    $db->prepare('DELETE FROM message_outbox WHERE user_id = ?')->execute([$owner['id']]);
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$owner['id']]);
}
echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
