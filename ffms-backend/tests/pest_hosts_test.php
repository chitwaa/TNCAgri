<?php
/**
 * Plant pests and animal pests kept apart, checked against the real database:  php tests/pest_hosts_test.php
 *
 * Sends requests straight to the pest controller as a farm owner on a throw-away farm ("zz_", removed at the end):
 * each side has its own guide entries and advice, a report is about plants (a field) or animals (an animal) and never
 * both, a pest from the other side is refused, and stock has to suit the side. Needs migration v17.
 * Run it against a development database only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/controllers/PestDiseaseController.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
function call(array $u, string $method, array $body = [], array $args = [], array $get = []): array {
    Middleware::actAs($u);
    $o = new PestDiseaseController(); $o->internal = true; $o->bodyOverride = $body;
    $saved = $_GET; $_GET = $get;
    try { $o->$method(...$args); return [true, null]; }
    catch (InternalResult $r) { return $r->isError() ? [false, $r->getMessage()] : [true, $r->data]; }
    catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    finally { $_GET = $saved; Middleware::actAs(null); }
}
function one(string $sql, array $p = []) { $s = getDbConnection()->prepare($sql); $s->execute($p); return $s->fetchColumn(); }

$db = getDbConnection();
if (!(int)one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pest_disease_reports' AND COLUMN_NAME = 'host'")) exit("Run php database/migrate_v17.php first.\n");
$db->prepare("INSERT INTO users (name, email, password_hash, role, active) VALUES ('zz_Owner', ?, ?, 'farm_owner', 1)")->execute(['zz_owner_' . bin2hex(random_bytes(3)) . '@ffms.test', password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT)]);
$owner = ['id' => (int)$db->lastInsertId(), 'role' => 'farm_owner'];
$db->prepare("INSERT INTO farms (owner_id, name, location) VALUES (?, 'zz_Pest Sides Farm', 'test')")->execute([$owner['id']]);
$farmId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO fields (farm_id, name, size_hectares) VALUES (?, 'zz Block', 2)")->execute([$farmId]);
$fieldId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO animals (farm_id, tag_number, species, sex, status) VALUES (?, 'zz-G1', 'Goat', 'female', 'alive')")->execute([$farmId]);
$goat = (int)$db->lastInsertId();
$db->prepare("INSERT INTO inventory_items (farm_id, item_name, category, quantity, unit, reorder_level) VALUES (?, 'zz Ivermectin', 'veterinary', 10, 'ml', 0)")->execute([$farmId]);
$vet = (int)$db->lastInsertId();
$db->prepare("INSERT INTO inventory_items (farm_id, item_name, category, quantity, unit, reorder_level) VALUES (?, 'zz Urea', 'fertilizer', 10, 'kg', 0)")->execute([$farmId]);
$urea = (int)$db->lastInsertId();
$db->prepare("INSERT INTO inventory_items (farm_id, item_name, category, quantity, unit, reorder_level) VALUES (?, 'zz Dimethoate', 'chemical', 10, 'L', 0)")->execute([$farmId]);
$crop = (int)$db->lastInsertId();
Scope::flush();
$today = date('Y-m-d');
$plant = function (array $x) use ($fieldId, $today) { return array_merge(['host' => 'plant', 'type' => 'pest', 'date' => $today, 'field_id' => $fieldId, 'severity' => 'low'], $x); };
$animal = function (array $x) use ($goat, $today) { return array_merge(['host' => 'animal', 'type' => 'pest', 'date' => $today, 'animal_id' => $goat, 'severity' => 'low'], $x); };

try {
    // ── Each side has its own guide ──────────────────────────────────────────
    [$ok, $kbP] = call($owner, 'listKnowledge', [], [], ['host' => 'plant']);
    [$ok2, $kbA] = call($owner, 'listKnowledge', [], [], ['host' => 'animal']);
    $pn = array_column($kbP ?: [], 'name'); $an = array_column($kbA ?: [], 'name');
    check('plant guide: aphids, caterpillars (diamondback moth), stem borers, whiteflies; no ticks', $ok && !array_diff(['Aphids', 'Diamondback moth', 'Stalk borer', 'Whiteflies'], $pn) && !in_array('Ticks', $pn, true), implode(', ', $pn));
    check('animal guide: ticks, fleas, lice, mites; no aphids', $ok2 && !array_diff(['Ticks', 'Fleas', 'Lice', 'Mange mites'], $an) && !in_array('Aphids', $an, true), implode(', ', $an));
    check('every guide entry is on exactly one side', count($pn) + count($an) === (int)one('SELECT COUNT(*) FROM pest_knowledge_base'));

    // ── Advice comes from the right side ─────────────────────────────────────
    [$ok, $adv] = call($owner, 'advice', [], [], ['name' => 'mites', 'host' => 'animal']);
    check('"mites" on an animal: advice for mange mites', $ok && $adv['name'] === 'Mange mites' && $adv['host'] === 'animal', json_encode($adv['name'] ?? $adv));
    [$ok, $adv2] = call($owner, 'advice', [], [], ['name' => 'mites', 'field_id' => $fieldId]);
    check('"mites" on a field: advice for red spider mite', $ok && $adv2['name'] === 'Red spider mite', json_encode($adv2['name'] ?? $adv2));
    $titles = array_column($adv['treatments'] ?? [], 'title');
    check('animal advice offers animal treatments only (no crop sprays)', $titles && !preg_grep('/spray the crop|insecticide|fungicide|neem/i', $titles), implode(' | ', $titles));
    [$ok, $adv3] = call($owner, 'advice', [], [], ['name' => 'Ticks', 'field_id' => $fieldId]);
    check('ticks asked about on a field: not matched to the animal guide', $ok && empty($adv3['matched']), json_encode($adv3['name'] ?? null));
    [$ok, $adv4] = call($owner, 'advice', [], [], ['name' => 'zz unknown', 'animal_id' => $goat]);
    check('unknown problem on an animal: first steps are about animals and the vet', $ok && stripos(implode(' ', $adv4['generic'] ?? []), 'veterinarian') !== false, json_encode($adv4['generic'] ?? null));

    // ── Reports: one side, its own target ────────────────────────────────────
    [$ok, $r1] = call($owner, 'createReport', $plant(['name' => 'Whiteflies']));
    check('a plant report is saved against a field, marked plant', $ok && $r1['host'] === 'plant' && (int)$r1['field_id'] === $fieldId && $r1['animal_id'] === null, json_encode($r1));
    [$ok, $r2] = call($owner, 'createReport', $animal(['name' => 'Lice']));
    check('an animal report is saved against an animal, marked animal', $ok && $r2['host'] === 'animal' && (int)$r2['animal_id'] === $goat && $r2['field_id'] === null, json_encode($r2));
    [$ok, $e] = call($owner, 'createReport', $plant(['name' => 'Aphids', 'animal_id' => $goat]));
    check('a plant report naming an animal is refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'createReport', $animal(['name' => 'Fleas', 'field_id' => $fieldId]));
    check('an animal report naming a field is refused', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'createReport', $plant(['name' => 'Ticks']));
    check('ticks recorded on a field: refused, pointing to Animals', !$ok && stripos((string)$e, 'animals') !== false, (string)$e);
    [$ok, $e] = call($owner, 'createReport', $animal(['name' => 'Aphids']));
    check('aphids recorded on an animal: refused', !$ok, (string)$e);
    [$ok, $r3] = call($owner, 'createReport', $plant(['name' => 'Mites']));
    check('"mites" on a field is allowed (spider mites)', $ok && $r3['host'] === 'plant', (string)($r3['name'] ?? ''));
    [$ok, $r4] = call($owner, 'createReport', $plant(['name' => 'zz Strange beetle']));
    check('a pest the guide does not know can still be recorded', $ok);
    [$ok, $e] = call($owner, 'createReport', $plant(['name' => 'Aphids', 'field_id' => null]));
    check('a plant report needs a field', !$ok, (string)$e);
    [$ok, $r5] = call($owner, 'createReport', ['type' => 'pest', 'name' => 'Ticks', 'date' => $today, 'animal_id' => $goat]);
    check('an older caller that only names an animal gets an animal report', $ok && $r5['host'] === 'animal', json_encode($r5['host'] ?? $r5));

    // Stock has to suit the side
    [$ok, $e] = call($owner, 'createReport', $plant(['name' => 'Aphids', 'item_id' => $vet, 'quantity_used' => 1]));
    check('a veterinary product cannot treat a crop', !$ok && stripos((string)$e, 'veterinary') !== false, (string)$e);
    [$ok, $e] = call($owner, 'createReport', $animal(['name' => 'Lice', 'item_id' => $urea, 'quantity_used' => 1]));
    check('fertiliser cannot treat an animal', !$ok, (string)$e);
    [$ok, $e] = call($owner, 'createReport', $animal(['name' => 'Ticks', 'item_id' => $crop, 'quantity_used' => 1]));
    check('a crop insecticide cannot treat an animal', !$ok && stripos((string)$e, 'veterinary') !== false, (string)$e);
    [$ok, $r6] = call($owner, 'createReport', $animal(['name' => 'Mange mites', 'item_id' => $vet, 'quantity_used' => 2]));
    check('a veterinary product treats an animal and comes out of stock', $ok && (float)one('SELECT quantity FROM inventory_items WHERE id = ?', [$vet]) === 8.0, json_encode($r6['id'] ?? $r6));

    // Changing side on an edit
    [$ok, $u] = call($owner, 'updateReport', ['host' => 'animal', 'animal_id' => $goat, 'name' => 'Fleas'], [(int)$r4['id']]);
    check('moving a report to Animals clears its field', $ok && $u['host'] === 'animal' && $u['field_id'] === null && (int)$u['animal_id'] === $goat, json_encode($u));
    [$ok, $e] = call($owner, 'updateReport', ['name' => 'Whiteflies'], [(int)$r2['id']]);
    check('renaming an animal report to a plant pest is refused', !$ok, (string)$e);

    // ── Records and management information per side ──────────────────────────
    [$ok, $list] = call($owner, 'listReports', [], [], ['host' => 'animal', 'farm_id' => $farmId]);
    check('the list can show one side only', $ok && $list && !array_filter($list, function ($r) { return $r['host'] !== 'animal'; }), json_encode(array_column($list ?: [], 'host')));
    [$ok, $ins] = call($owner, 'insights', [], [], ['host' => 'plant', 'farm_id' => $farmId]);
    $tops = array_column($ins['top_pests'] ?? [], 'name');
    check('trends and costs can be shown for plants only', $ok && $tops && !array_intersect($tops, ['Lice', 'Ticks', 'Mange mites', 'Fleas']), implode(', ', $tops));
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Middleware::actAs(null);
    $db->prepare('DELETE FROM pest_disease_reports WHERE field_id = ? OR animal_id = ?')->execute([$fieldId, $goat]);
    $db->prepare('DELETE FROM stock_movements WHERE item_id IN (?, ?, ?)')->execute([$vet, $urea, $crop]);
    foreach (['inventory_items', 'animals', 'notifications'] as $t) { try { $db->prepare("DELETE FROM {$t} WHERE farm_id = ?")->execute([$farmId]); } catch (PDOException $e) {} }
    $db->prepare('DELETE FROM fields WHERE id = ?')->execute([$fieldId]);
    $db->prepare('DELETE FROM farms WHERE id = ?')->execute([$farmId]);
    $db->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$owner['id']]);
    $db->prepare('DELETE FROM message_outbox WHERE user_id = ?')->execute([$owner['id']]);
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$owner['id']]);
}
echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
