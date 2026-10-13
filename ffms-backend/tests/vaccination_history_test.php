<?php
/**
 * Animal vaccination history, checked against the real database:  php tests/vaccination_history_test.php
 *
 * Works on a throw-away farm ("zz_", removed at the end) through the real controllers and roles: the history of each
 * animal in date order, the next dose, animals with no record, corrections that keep the record on its animal and
 * leave the old values in the audit trail, no double records, and only the latest dose counting as due.
 * Needs migration v18. Run it against a development database only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/controllers/LivestockController.php';
require_once __DIR__ . '/../api/controllers/ExtraController.php';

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
if (!(int)one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'animal_vaccinations' AND COLUMN_NAME = 'target_disease'")) exit("Run php database/migrate_v18.php first.\n");
$hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
$mk = function (string $name, string $role) use ($db, $hash) {
    $db->prepare('INSERT INTO users (name, email, password_hash, role, active) VALUES (?, ?, ?, ?, 1)')->execute(["zz_{$name}", 'zz_' . strtolower($name) . '_' . bin2hex(random_bytes(3)) . '@ffms.test', $hash, $role]);
    return ['id' => (int)$db->lastInsertId(), 'role' => $role];
};
$owner = $mk('Owner', 'farm_owner'); $manager = $mk('Manager', 'manager'); $worker = $mk('Worker', 'worker'); $outsider = $mk('Outsider', 'farm_owner');
$db->prepare("INSERT INTO farms (owner_id, name, location) VALUES (?, 'zz_Vaccination Farm', 'test')")->execute([$owner['id']]);
$farmId = (int)$db->lastInsertId();
foreach ([$manager, $worker] as $m) $db->prepare('INSERT INTO farm_members (farm_id, user_id) VALUES (?, ?)')->execute([$farmId, $m['id']]);
$cow = function (string $tag, string $dob) use ($db, $farmId) {
    $db->prepare("INSERT INTO animals (farm_id, tag_number, species, sex, dob, status) VALUES (?, ?, 'Cattle', 'female', ?, 'alive')")->execute([$farmId, $tag, $dob]);
    return (int)$db->lastInsertId();
};
$a1 = $cow('zz-C1', date('Y-m-d', strtotime('-3 years'))); $a2 = $cow('zz-C2', date('Y-m-d', strtotime('-2 years'))); $calf = $cow('zz-C3', date('Y-m-d', strtotime('-20 days')));
Scope::flush();
$d = function (int $days) { return date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' days')); };

try {
    // ── Recording ─────────────────────────────────────────────────────────────
    [$ok, $v1] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz FMD vaccine', 'target_disease' => 'Foot and mouth disease', 'date' => $d(-200), 'dose' => '2 ml', 'next_due_date' => $d(-20), 'notes' => 'Left neck'], [$a1]);
    check('a vaccination is recorded with vaccine, disease, date, dose, next dose and notes', $ok && $v1['target_disease'] === 'Foot and mouth disease' && $v1['dose'] === '2 ml' && $v1['notes'] === 'Left neck' && (int)$v1['animal_id'] === $a1, json_encode($v1));
    check('... and who recorded it', $ok && $v1['created_by_name'] === 'zz_Manager');
    [$ok, $v2] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz FMD vaccine', 'target_disease' => 'Foot and mouth disease', 'date' => $d(-25), 'dose' => '2 ml', 'next_due_date' => $d(155)], [$a1]);
    [$ok3, $v3] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz Anthrax', 'target_disease' => 'Anthrax', 'date' => $d(-100), 'next_due_date' => $d(-5)], [$a1]);
    check('more doses can be recorded on the same animal', $ok && $ok3);

    [$ok, $e] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'ZZ fmd VACCINE', 'date' => $d(-25)], [$a1]);
    check('the same vaccine on the same day is not recorded twice (any letter case)', !$ok && stripos((string)$e, 'already recorded') !== false, (string)$e);
    [$ok, $e] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz FMD vaccine', 'date' => $d(3)], [$a2]);
    check('a date in the future is refused', !$ok, (string)$e);
    [$ok, $e] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz FMD vaccine', 'date' => $d(-60)], [$calf]);
    check('a date before the animal was born is refused', !$ok && stripos((string)$e, 'born') !== false, (string)$e);
    [$ok, $e] = call($manager, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz FMD vaccine', 'date' => $d(-5), 'next_due_date' => $d(-6)], [$a2]);
    check('a next dose before this one is refused', !$ok, (string)$e);
    [$ok, $e] = call($manager, 'LivestockController', 'addVaccination', ['date' => $d(-5)], [$a2]);
    check('a record needs the vaccine name', !$ok, (string)$e);
    [$ok, $e] = call($worker, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz X', 'date' => $d(-1)], [$a2]);
    check('a farm worker cannot record vaccinations (as before)', !$ok);
    [$ok, $e] = call($outsider, 'LivestockController', 'addVaccination', ['vaccine_name' => 'zz X', 'date' => $d(-1)], [$a2]);
    check('someone from another farm cannot record on this animal', !$ok);

    // ── The history ───────────────────────────────────────────────────────────
    [$ok, $h] = call($worker, 'LivestockController', 'listVaccinations', [], [$a1]);
    $dates = array_column($h['records'] ?? [], 'date');
    $sorted = $dates; sort($sorted);
    check('every role on the farm can read the history', $ok && count($dates) === 3, json_encode($h['summary'] ?? $h));
    check('... in the order the doses were given (oldest first)', $dates === $sorted, implode(', ', $dates));
    check('... with the next scheduled dose of each vaccine; a dose replaced by a later one is not due', $ok && count($h['schedule']) === 2
        && $h['schedule'][0]['vaccine_name'] === 'zz Anthrax' && $h['schedule'][0]['days'] === -5 && $h['schedule'][1]['next_due_date'] === $d(155), json_encode($h['schedule'] ?? null));
    check('... and a summary: 3 doses, 1 overdue', $h['summary']['count'] === 3 && $h['summary']['overdue'] === 1, json_encode($h['summary']));
    [$ok, $e] = call($outsider, 'LivestockController', 'listVaccinations', [], [$a1]);
    check('someone from another farm cannot read it', !$ok);
    [$ok, $p] = call($worker, 'LivestockController', 'getAnimal', [], [$a1]);
    check('the animal profile carries the same history and schedule', $ok && count($p['vaccinations']) === 3 && count($p['vaccination_schedule']) === 2);

    // ── The animal list shows who has none ────────────────────────────────────
    [$ok, $list] = call($worker, 'LivestockController', 'listAnimals', [], [], ['farm_id' => $farmId]);
    $by = []; foreach ($list ?: [] as $r) $by[$r['tag_number']] = $r;
    check('the list counts each animal\'s vaccinations, with the last one and the next due', $ok && (int)$by['zz-C1']['vaccination_count'] === 3 && $by['zz-C1']['last_vaccination_date'] === $d(-25) && $by['zz-C1']['next_vaccination_due'] === $d(-5), json_encode($by['zz-C1'] ?? null));
    check('animals with no vaccination record show 0', (int)$by['zz-C2']['vaccination_count'] === 0 && $by['zz-C2']['next_vaccination_due'] === null);
    [$ok, $none] = call($worker, 'LivestockController', 'listAnimals', [], [], ['farm_id' => $farmId, 'vaccinated' => 'none']);
    check('the list can show only the animals with no vaccination', $ok && array_column($none, 'tag_number') == ['zz-C3', 'zz-C2'] || (count($none) === 2 && !in_array('zz-C1', array_column($none, 'tag_number'), true)), json_encode(array_column($none ?: [], 'tag_number')));
    [$ok, $due] = call($worker, 'LivestockController', 'listAnimals', [], [], ['farm_id' => $farmId, 'vaccinated' => 'due']);
    check('...or only those with a dose due or overdue', $ok && array_column($due, 'tag_number') === ['zz-C1'], json_encode(array_column($due ?: [], 'tag_number')));

    // ── Correcting records ────────────────────────────────────────────────────
    [$ok, $u] = call($manager, 'LivestockController', 'updateVaccination', ['dose' => '3 ml', 'notes' => 'Right neck'], [(int)$v1['id']]);
    check('a manager corrects the dose and notes; the rest of the record is kept', $ok && $u['dose'] === '3 ml' && $u['vaccine_name'] === 'zz FMD vaccine' && $u['date'] === $d(-200) && $u['updated_by_name'] === 'zz_Manager', json_encode($u));
    $audit = one("SELECT details FROM audit_logs WHERE action = 'VACCINATION_UPDATE' AND resource_id = ? ORDER BY id DESC LIMIT 1", [(int)$v1['id']]);
    check('... and the old values stay in the audit trail', strpos((string)$audit, '"2 ml" -> "3 ml"') !== false, (string)$audit);
    [$ok, $e] = call($manager, 'LivestockController', 'updateVaccination', ['animal_id' => $a2], [(int)$v1['id']]);
    check('a record cannot be moved to another animal', !$ok && (int)one('SELECT animal_id FROM animal_vaccinations WHERE id = ?', [(int)$v1['id']]) === $a1, (string)$e);
    [$ok, $e] = call($manager, 'LivestockController', 'updateVaccination', ['date' => $d(-25)], [(int)$v1['id']]);
    check('a correction cannot make it a duplicate of another record', !$ok, (string)$e);
    [$ok, $e] = call($manager, 'LivestockController', 'updateVaccination', ['date' => $d(1)], [(int)$v1['id']]);
    check('a correction is checked like a new record (no future date)', !$ok, (string)$e);
    [$ok, $e] = call($worker, 'LivestockController', 'updateVaccination', ['dose' => '9 ml'], [(int)$v1['id']]);
    check('a farm worker cannot change records', !$ok && one('SELECT dose FROM animal_vaccinations WHERE id = ?', [(int)$v1['id']]) === '3 ml');
    [$ok, $e] = call($manager, 'LivestockController', 'deleteVaccination', [], [(int)$v3['id']]);
    check('a manager cannot delete a record', !$ok);
    [$ok] = call($owner, 'LivestockController', 'deleteVaccination', [], [(int)$v3['id']]);
    check('the owner removes a record entered by mistake; the audit trail keeps what it said', $ok && !(int)one('SELECT COUNT(*) FROM animal_vaccinations WHERE id = ?', [(int)$v3['id']])
        && strpos((string)one("SELECT details FROM audit_logs WHERE action = 'VACCINATION_DELETE' AND resource_id = ?", [(int)$v3['id']]), 'zz Anthrax') !== false);

    // ── Alerts and calendar follow the same rule ──────────────────────────────
    Middleware::actAs($owner);
    $x = new ExtraController(); $x->internal = true; $saved = $_GET;
    $_GET = ['from' => $d(-30), 'to' => $d(200), 'farm_id' => $farmId];
    try { $x->calendar(); $cal = []; } catch (InternalResult $r) { $cal = $r->data; } finally { $_GET = $saved; Middleware::actAs(null); }
    $events = array_values(array_filter($cal['events'] ?? (is_array($cal) ? $cal : []), function ($ev) { return isset($ev['title']) && strpos($ev['title'], 'zz FMD') !== false; }));
    check('the calendar shows only the next FMD dose, not the one already given again', count($events) === 1 && ($events[0]['date'] ?? $events[0]['d'] ?? '') === $d(155), json_encode($events));
    $db->prepare("UPDATE animals SET status = 'sold' WHERE id = ?")->execute([$a1]);
    [$ok, $h2] = call($worker, 'LivestockController', 'listVaccinations', [], [$a1]);
    check('an animal that was sold has no doses due, but keeps its history', $ok && $h2['schedule'] === [] && count($h2['records']) === 2);
} catch (Throwable $e) {
    check('no unexpected error', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Middleware::actAs(null);
    $db->prepare('DELETE FROM animals WHERE farm_id = ?')->execute([$farmId]);     // vaccinations go with them (ON DELETE CASCADE)
    $db->prepare('DELETE FROM farms WHERE id = ?')->execute([$farmId]);
    $uids = implode(',', array_map(function ($u) { return (int)$u['id']; }, [$owner, $manager, $worker, $outsider]));
    $db->exec("DELETE FROM notifications WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM message_outbox WHERE user_id IN ({$uids})");
    $db->exec("DELETE FROM users WHERE id IN ({$uids})");
}
echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
