<?php
/**
 * Dropdown lists people can add to, checked against the real database:  php tests/dropdown_options_test.php
 *
 * Builds a throw-away farm (named "zz_", removed at the end) and saves records through the real controllers as real
 * roles: choosing "Other" with a new name adds it to the list for everyone, the same name in another spelling is
 * reused, a record that fails to save adds nothing, and only an administrator can tidy a list.
 * Needs migration v15 (php database/migrate_v15.php). Run it against a development database only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
foreach (['Irrigation', 'Inventory', 'Finance', 'Crop', 'Extra', 'Options'] as $c) require_once __DIR__ . "/../api/controllers/{$c}Controller.php";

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
    catch (RuntimeException $e) { return [false, $e->getMessage()]; }   // refused by the role check
    finally { $_GET = $saved; Middleware::actAs(null); }
}
function one(string $sql, array $p = []) { $s = getDbConnection()->prepare($sql); $s->execute($p); return $s->fetchColumn(); }
function opts(string $list, string $like): int { return (int)one('SELECT COUNT(*) FROM dropdown_options WHERE list_key = ? AND value LIKE ?', [$list, $like]); }

$db = getDbConnection();
if (!(int)one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dropdown_options'")) {
    exit("Run php database/migrate_v15.php first.\n");
}
$hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
$mk = function (string $name, string $role) use ($db, $hash) {
    $db->prepare('INSERT INTO users (name, email, password_hash, role, active) VALUES (?, ?, ?, ?, 1)')->execute(["zz_{$name}", 'zz_' . strtolower($name) . '_' . bin2hex(random_bytes(3)) . '@ffms.test', $hash, $role]);
    return ['id' => (int)$db->lastInsertId(), 'role' => $role];
};
$owner = $mk('Owner', 'farm_owner'); $manager = $mk('Manager', 'manager'); $worker = $mk('Worker', 'worker'); $admin = $mk('Admin', 'admin');
$db->prepare("INSERT INTO farms (owner_id, name, location) VALUES (?, 'zz_Options Test Farm', 'test')")->execute([$owner['id']]);
$farmId = (int)$db->lastInsertId();
foreach ([$manager, $worker] as $m) $db->prepare('INSERT INTO farm_members (farm_id, user_id) VALUES (?, ?)')->execute([$farmId, $m['id']]);
$db->prepare("INSERT INTO fields (farm_id, name, size_hectares) VALUES (?, 'zz Block', 2)")->execute([$farmId]);
$fieldId = (int)$db->lastInsertId();
Scope::flush();
$today = date('Y-m-d');

try {
    // ── The lists the screens read ───────────────────────────────────────────
    [$ok, $lists] = call($worker, 'OptionsController', 'index');
    check('every role can read the lists, one per "Other" dropdown (' . count(OptionLists::LISTS) . ')', $ok && count($lists) === count(OptionLists::LISTS) && count($lists) >= 15, $ok ? '' : (string)$lists);
    check('... built-in options come from the database, in their usual order', $ok && array_column($lists['irrigation_type']['options'], 'value') === ['drip', 'sprinkler', 'flood'], json_encode($lists['irrigation_type'] ?? null));

    // ── Adding by choosing "Other" ───────────────────────────────────────────
    [$ok, $sys] = call($manager, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'other', 'type_other' => '  zz rain   gun ']);
    check('"Other" + a new name saves the record with the new option', $ok && $sys['type'] === 'zz_rain_gun', json_encode($sys));
    check('... and puts it on the list, tidied ("Zz rain gun")', one("SELECT label FROM dropdown_options WHERE list_key = 'irrigation_type' AND value = 'zz_rain_gun'") === 'Zz rain gun');
    [$ok, $lists] = call($worker, 'OptionsController', 'index');
    check('... so everyone sees it in the dropdown from now on', $ok && in_array('zz_rain_gun', array_column($lists['irrigation_type']['options'], 'value'), true));
    [$ok, $sys2] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'zz_rain_gun']);
    check('another person can simply pick it', $ok && $sys2['type'] === 'zz_rain_gun', json_encode($sys2));
    [$ok, $sys3] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'other', 'type_other' => 'ZZ-Rain Gun']);
    check('typing it again in another case and spelling reuses it (no duplicate)', $ok && $sys3['type'] === 'zz_rain_gun' && opts('irrigation_type', 'zz%') === 1, json_encode($sys3));
    [$ok, $sys4] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'other', 'type_other' => 'DRIP']);
    check('typing a built-in name picks the built-in option', $ok && $sys4['type'] === 'drip' && (int)one("SELECT COUNT(*) FROM dropdown_options WHERE list_key = 'irrigation_type'") === 4);
    [$ok, $sys5] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'Sprinkler']);
    check('a label sent instead of a value is understood', $ok && $sys5['type'] === 'sprinkler', json_encode($sys5));
    [$ok, $e] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'zz_hovercraft']);
    check('a value that is not on the list is refused with a plain message', !$ok && strpos((string)$e, 'Choose Other') !== false, (string)$e);
    [$ok, $e] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'other', 'type_other' => 'x']);
    check('a one-letter name is refused', !$ok, (string)$e);
    [$ok, $sys6] = call($owner, 'IrrigationController', 'createSystem', ['field_id' => $fieldId, 'type' => 'other']);
    check('plain "Other" with no name still works, as before', $ok && $sys6['type'] === 'other', json_encode($sys6));
    [$ok, $upd] = call($owner, 'IrrigationController', 'updateSystem', ['type' => 'other', 'type_other' => 'zz Centre pivot'], [(int)$sys6['id']]);
    check('editing a record can add an option too', $ok && $upd['type'] === 'zz_centre_pivot' && opts('irrigation_type', 'zz_centre_pivot') === 1, json_encode($upd));

    // ── Every kind of form: generic records, finance, stock, crop work ───────
    [$ok, $r] = call($manager, 'ExtraController', 'dispatch', ['type' => 'other', 'type_other' => 'zz Pruning', 'title' => 'zz prune', 'due_date' => $today], ['reminders', null, null, 'POST']);
    check('reminders: a new kind is saved and listed', $ok && $r['type'] === 'zz_pruning' && opts('reminder_type', 'zz_pruning') === 1, json_encode($r));
    [$ok, $e] = call($manager, 'ExtraController', 'dispatch', ['field_id' => $fieldId, 'scout_date' => $today, 'category' => 'other', 'category_other' => 'zz Hail damage', 'plants_checked' => 20], ['scouting', null, null, 'POST']);
    check('a record that fails to save adds nothing to the list', !$ok && opts('scouting_category', 'zz%') === 0, (string)$e);
    [$ok, $s] = call($manager, 'ExtraController', 'dispatch', ['field_id' => $fieldId, 'scout_date' => $today, 'category' => 'other', 'category_other' => 'zz Hail damage', 'finding' => 'zz torn leaves',
                                                              'plants_checked' => 20, 'plants_affected' => 2, 'severity' => 2, 'action' => 'other', 'action_other' => 'zz Photograph and wait'], ['scouting', null, null, 'POST']);
    check('scouting: two lists on one form, both added', $ok && $s['category'] === 'zz_hail_damage' && $s['action'] === 'zz_photograph_and_wait', json_encode($s));
    [$ok, $s2] = call($manager, 'ExtraController', 'dispatch', ['field_id' => $fieldId, 'scout_date' => $today, 'category' => 'zz_hail_damage', 'finding' => 'zz more', 'plants_checked' => 20], ['scouting', null, null, 'POST']);
    check('... and picked next time without typing', $ok && $s2['category'] === 'zz_hail_damage', json_encode($s2));
    [$ok, $t] = call($owner, 'FinanceController', 'createTransaction', ['farm_id' => $farmId, 'type' => 'expense', 'category' => 'transport', 'cost_type' => 'other', 'cost_type_other' => 'zz Transport', 'amount' => 50, 'date' => $today]);
    check('finance: a new cost type', $ok && $t['cost_type'] === 'zz_transport', json_encode($t));
    [$ok, $t2] = call($owner, 'FinanceController', 'createTransaction', ['farm_id' => $farmId, 'type' => 'income', 'category' => 'crop_sales', 'cost_type' => 'other', 'cost_type_other' => 'zz Ignored', 'amount' => 50, 'date' => $today]);
    check('... income has no cost type: refused, and nothing is added', !$ok && opts('cost_type', 'zz_ignored') === 0, (string)$t2);
    [$ok, $i] = call($manager, 'InventoryController', 'createItem', ['farm_id' => $farmId, 'item_name' => 'zz crates', 'category' => 'other', 'category_other' => 'zz Packaging', 'unit' => 'pcs']);
    check('stock: a new category', $ok && $i['category'] === 'zz_packaging', json_encode($i));
    $db->prepare("INSERT INTO crops (field_id, crop_name, planting_date, status) VALUES (?, 'zz Maize', CURDATE(), 'growing')")->execute([$fieldId]);
    $cropId = (int)$db->lastInsertId();
    [$ok, $a] = call($manager, 'CropController', 'createActivity', ['type' => 'other', 'type_other' => 'zz Mulching', 'date' => $today], [$cropId]);
    check('crop work: a new activity type', $ok && $a['type'] === 'zz_mulching', json_encode($a));

    // ── Keeping the lists tidy ───────────────────────────────────────────────
    $mulch = (int)one("SELECT id FROM dropdown_options WHERE list_key = 'crop_activity_type' AND value = 'zz_mulching'");
    $drip = (int)one("SELECT id FROM dropdown_options WHERE list_key = 'irrigation_type' AND value = 'drip'");
    [$ok] = call($owner, 'OptionsController', 'update', ['label' => 'zz Mulch'], [$mulch]);
    check('only an administrator can rename an option', !$ok);
    [$ok, $rn] = call($admin, 'OptionsController', 'update', ['label' => 'zz mulch (grass)'], [$mulch]);
    check('an administrator corrects the spelling; records keep working', $ok && $rn['label'] === 'Zz mulch (grass)' && one('SELECT type FROM crop_activities WHERE crop_id = ?', [$cropId]) === 'zz_mulching', json_encode($rn));
    [$ok, $e] = call($admin, 'OptionsController', 'update', ['label' => 'Weeding'], [$mulch]);
    check('... but cannot rename it to a name already on the list', !$ok, (string)$e);
    [$ok, $e] = call($admin, 'OptionsController', 'update', ['label' => 'Trickle'], [$drip]);
    check('built-in options cannot be renamed', !$ok, (string)$e);
    [$ok, $e] = call($admin, 'OptionsController', 'delete', [], [$mulch]);
    check('an option a record uses cannot be removed', !$ok && strpos((string)$e, '1 record') !== false, (string)$e);
    $db->prepare('DELETE FROM crop_activities WHERE crop_id = ?')->execute([$cropId]);
    [$ok] = call($admin, 'OptionsController', 'delete', [], [$mulch]);
    check('an unused option is removed', $ok && opts('crop_activity_type', 'zz%') === 0);
    [$ok, $lists] = call($admin, 'OptionsController', 'index', [], [], ['usage' => 1]);
    $rg = array_values(array_filter($lists['irrigation_type']['options'] ?? [], function ($o) { return $o['value'] === 'zz_rain_gun'; }))[0] ?? null;
    check('the list can show how many records use each option', $ok && $rg && $rg['used'] === 3, json_encode($rg));
    check('adding an option is in the audit trail', (int)one("SELECT COUNT(*) FROM audit_logs WHERE action = 'OPTION_ADD' AND user_id = ?", [$manager['id']]) >= 3);
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Middleware::actAs(null);
    $db->prepare('DELETE FROM crop_activities WHERE crop_id IN (SELECT c.id FROM crops c JOIN fields f ON f.id = c.field_id WHERE f.farm_id = ?)')->execute([$farmId]);
    $db->prepare('DELETE FROM crops WHERE field_id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM irrigation_systems WHERE field_id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM scouting_observations WHERE farm_id = ?')->execute([$farmId]);
    foreach (['reminders', 'finance_transactions', 'inventory_items'] as $t) $db->prepare("DELETE FROM {$t} WHERE farm_id = ?")->execute([$farmId]);
    $db->prepare('DELETE FROM fields WHERE id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM farms WHERE id = ?')->execute([$farmId]);
    $db->exec("DELETE FROM dropdown_options WHERE is_builtin = 0 AND value LIKE 'zz\\_%'");
    $uids = implode(',', array_map(function ($u) { return (int)$u['id']; }, [$owner, $manager, $worker, $admin]));
    $db->exec("DELETE FROM notifications WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM message_outbox WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM users WHERE id IN ({$uids})");
}
echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
