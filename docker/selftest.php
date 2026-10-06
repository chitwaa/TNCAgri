<?php
/**
 * Self-test of the HOSTED stack, run inside the container (QA only: it is switched on by the presence of
 * /opt/ffms/SELFTEST and is followed by a reload of the demo data, so nothing it creates survives).
 *
 *   php selftest.php
 *
 * It signs in as each demo role (tokens minted with the container's own JWT secret, no passwords involved) and calls the
 * real API over loopback HTTP, the same way a browser does:
 *   1. every read the app makes, for every role (must be 200 or a clean 403, never a 5xx or broken JSON)
 *   2. detail pages of the main lists
 *   3. every write the forms make: create, edit, delete (as admin)
 *   4. a real sign-in with a freshly created user, farm team add/remove, photo upload, the assistant, weather
 *   5. the public pages
 * Findings go to stdout (the start-up log) and to /tmp/ffms-selftest.txt.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$apiDir = getenv('FFMS_API_DIR') ?: '/var/www/html/projects/ffms-backend/api';
require_once $apiDir . '/config.php';
require_once $apiDir . '/db.php';
require_once $apiDir . '/jwt.php';

$port = getenv('PORT') ?: '80';
$root = 'http://127.0.0.1:' . $port . '/projects';
$base = $root . '/ffms-backend/api';
$here = __DIR__;
$report = [];          // every line, for /tmp/ffms-selftest.txt
$fails = 0; $warns = 0; $checks = 0;

function say(string $line): void { global $report; $report[] = $line; echo '[selftest] ' . $line . "\n"; }
function fail(string $what): void { global $fails; $fails++; say('FAIL ' . $what); }
function warn(string $what): void { global $warns; $warns++; say('warn ' . $what); }

/** One HTTP call. Returns code, decoded JSON, milliseconds and the raw body. */
function http(string $method, string $url, ?string $token = null, $body = null, int $timeout = 90): array {
    $ch = curl_init($url);
    $h = ['Accept: application/json'];
    if ($token) $h[] = 'Authorization: Bearer ' . $token;
    if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => $timeout]);
    $t = microtime(true);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    curl_close($ch);
    $ms = (int)((microtime(true) - $t) * 1000);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['code' => $code, 'json' => $json, 'ms' => $ms, 'raw' => (string)$raw, 'type' => $type, 'err' => $err];
}
function api(string $m, string $path, ?string $token, $body = null): array { global $base; return http($m, $base . $path, $token, $body); }
function data(array $r) { return is_array($r['json']) ? ($r['json']['data'] ?? null) : null; }
function errmsg(array $r): string { return is_array($r['json']) ? (string)($r['json']['error']['message'] ?? '') : substr($r['raw'], 0, 100); }

// ── tokens for each role (ids are the same in the seed) ───────────────────────
$db = getDbConnection();
$roles = ['admin' => 1, 'farm_owner' => 84, 'manager' => 14, 'agronomist' => 83, 'accountant' => 15, 'worker' => 48];
$tok = [];
foreach ($roles as $role => $id) {
    $u = $db->query('SELECT id, name, email, role FROM users WHERE id = ' . (int)$id)->fetch(PDO::FETCH_ASSOC);
    if (!$u) { fail("no seed user $id for $role"); continue; }
    $tok[$role] = JWT::generate(['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'active' => 1]);
}
$admin = $tok['admin'] ?? null;
if (!$admin) { say('cannot continue without the admin user'); exit(1); }
say('start: ' . gmdate('H:i:s') . ' UTC, port ' . $port . ', PHP ' . PHP_VERSION . ', DB ' . $db->query('SELECT VERSION()')->fetchColumn());

// ── 1. reads, every role ─────────────────────────────────────────────────────
$gets = json_decode(file_get_contents($here . '/selftest_gets.json'), true) ?: [];
function multiGet(array $paths, string $token): array {
    global $base;
    $out = []; $chunks = array_chunk($paths, 4);
    foreach ($chunks as $chunk) {
        $mh = curl_multi_init(); $hs = [];
        foreach ($chunk as $p) {
            $ch = curl_init($base . $p);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token]]);
            curl_multi_add_handle($mh, $ch); $hs[$p] = $ch;
        }
        do { $st = curl_multi_exec($mh, $active); if ($active) curl_multi_select($mh, 1.0); } while ($active && $st === CURLM_OK);
        foreach ($hs as $p => $ch) {
            $raw = curl_multi_getcontent($ch);
            $out[$p] = ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode((string)$raw, true), 'raw' => (string)$raw, 'ms' => (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000)];
            curl_multi_remove_handle($mh, $ch); curl_close($ch);
        }
        curl_multi_close($mh);
    }
    return $out;
}
foreach ($roles as $role => $_) {
    if (!isset($tok[$role])) continue;
    $t0 = microtime(true); $ok = 0; $denied = 0; $slow = [];
    foreach (multiGet($gets, $tok[$role]) as $p => $r) {
        $GLOBALS['checks']++;
        if ($r['code'] === 200 && is_array($r['json']) && ($r['json']['success'] ?? null) === true) $ok++;
        elseif ($r['code'] === 403 && is_array($r['json'])) $denied++;
        elseif ($r['code'] === 404) warn("GET $p as $role -> 404 " . errmsg($r));
        else fail("GET $p as $role -> " . $r['code'] . ' ' . errmsg($r));
        if ($r['ms'] > 6000) $slow[] = $p . ' ' . $r['ms'] . 'ms';
    }
    say(sprintf('reads as %-10s %d ok, %d refused (403) of %d in %.0fs%s', $role, $ok, $denied, count($gets), microtime(true) - $t0, $slow ? ' | slow: ' . implode(', ', array_slice($slow, 0, 3)) : ''));
}

// ── 2. detail pages ──────────────────────────────────────────────────────────
$details = 0;
foreach (['/crops', '/animals', '/farms', '/employees', '/equipment', '/inventory', '/harvests', '/warehouses', '/customers', '/suppliers', '/sales-orders', '/purchase-orders', '/invoices', '/loans', '/budgets', '/contracts', '/quotations', '/irrigation-systems'] as $list) {
    $r = api('GET', $list, $admin); $rows = data($r);
    if (!is_array($rows) || !$rows || !isset($rows[0]['id'])) continue;
    $d = api('GET', $list . '/' . $rows[0]['id'], $admin); $checks++; $details++;
    if ($d['code'] >= 500 || ($d['code'] === 200 && !is_array($d['json']))) fail("GET $list/{$rows[0]['id']} -> " . $d['code'] . ' ' . errmsg($d));
}
say("detail pages checked: $details");

// ── 3. every write the forms make ────────────────────────────────────────────
$flows = json_decode(file_get_contents($here . '/selftest_flows.json'), true) ?: [];
$lists = [];   // cache: endpoint => rows
function rows(string $ep): array { global $lists, $admin; if (!isset($lists[$ep])) { $r = api('GET', $ep, $admin); $d = data($r); $lists[$ep] = is_array($d) ? $d : []; } return $lists[$ep]; }
function fieldRows(): array {
    global $lists, $admin;
    if (!isset($lists['@fields'])) {
        $all = [];
        foreach (rows('/farms') as $f) { $r = api('GET', '/farms/' . $f['id'] . '/fields', $admin); foreach ((array)data($r) as $x) { $x['farm_id'] = $f['id']; $all[] = $x; } }
        $lists['@fields'] = $all;
    }
    return $lists['@fields'];
}
/** Make every *_id in a payload point at a row that exists (and sits on the payload's farm). */
function fixIds(array $body): array {
    $map = ['crop_id' => '/crops', 'animal_id' => '/animals', 'harvest_id' => '/harvests', 'equipment_id' => '/equipment', 'system_id' => '/irrigation-systems',
            'employee_id' => '/employees', 'customer_id' => '/customers', 'supplier_id' => '/suppliers', 'destination_id' => '/market-destinations',
            'contract_id' => '/contracts', 'warehouse_id' => '/warehouses', 'sales_order_id' => '/sales-orders', 'feed_item_id' => '/inventory', 'medicine_item_id' => '/inventory', 'field_id' => '@fields'];
    $farm = $body['farm_id'] ?? null;
    foreach ($map as $key => $ep) {
        if (!array_key_exists($key, $body) || $body[$key] === null) continue;
        $list = $ep === '@fields' ? fieldRows() : rows($ep);
        if ($key === 'feed_item_id') $list = array_values(array_filter($list, fn($r) => ($r['category'] ?? '') === 'feed'));
        if ($key === 'medicine_item_id') $list = array_values(array_filter($list, fn($r) => ($r['category'] ?? '') === 'veterinary'));
        $fits = fn($r) => $farm === null || !isset($r['farm_id']) || (string)$r['farm_id'] === (string)$farm;
        $cur = array_values(array_filter($list, fn($r) => (string)$r['id'] === (string)$body[$key] && $fits($r)));
        if ($cur) continue;
        $alt = array_values(array_filter($list, $fits));
        if ($alt) $body[$key] = (int)$alt[0]['id'];
    }
    // a crop picked for a harvest/measurement/reminder must be on the field's farm: good enough for the demo data
    return $body;
}
$wrote = 0;
foreach ($flows as $fl) {
    $path = $fl['path']; $body = fixIds($fl['body']);
    $label = 'POST ' . $path; $checks++;
    $r = api('POST', $path, $admin, $body);
    $id = null; $d = data($r);
    if (is_array($d)) $id = $d['id'] ?? ($d['harvest']['id'] ?? ($d['record']['id'] ?? null));
    if ($r['code'] !== 200 && $r['code'] !== 201) { fail("$label -> " . $r['code'] . ' ' . errmsg($r)); continue; }
    $wrote++;
    foreach ($fl['children'] ?? [] as $ch) {
        if ($id === null) break;
        $cr = api('POST', str_replace('@id', (string)$id, $ch['path']), $admin, $ch['body']); $checks++;
        if ($cr['code'] !== 200 && $cr['code'] !== 201) fail('POST ' . $ch['path'] . ' -> ' . $cr['code'] . ' ' . errmsg($cr)); else $wrote++;
    }
    if ($id === null) continue;
    $pr = api('PUT', $path . '/' . $id, $admin, $body); $checks++;
    if ($pr['code'] >= 500) fail("PUT $path/$id -> " . $pr['code'] . ' ' . errmsg($pr));
    elseif ($pr['code'] !== 200) warn("PUT $path/$id -> " . $pr['code'] . ' ' . errmsg($pr));
    $dr = api('DELETE', $path . '/' . $id, $admin); $checks++;
    if ($dr['code'] >= 500) fail("DELETE $path/$id -> " . $dr['code'] . ' ' . errmsg($dr));
    elseif ($dr['code'] !== 200) warn("DELETE $path/$id -> " . $dr['code'] . ' ' . errmsg($dr));
}
say("writes: " . $wrote . ' of ' . count($flows) . ' creates accepted (each also edited and deleted)');

// ── 4. real sign-in, team, photo, assistant, weather ─────────────────────────
$email = 'qa.selftest@example.test'; $pw = 'SelfTest12345';
$cr = api('POST', '/users', $admin, ['name' => 'Self Test', 'email' => $email, 'password' => $pw, 'role' => 'manager']); $checks++;
$uid = data($cr)['id'] ?? null;
if ($cr['code'] !== 201 || !$uid) fail('create user -> ' . $cr['code'] . ' ' . errmsg($cr));
else {
    $lr = api('POST', '/auth/login', null, ['email' => $email, 'password' => $pw]); $checks++;
    $utok = data($lr)['token'] ?? null;
    if (!$utok) fail('login with a new account -> ' . $lr['code'] . ' ' . errmsg($lr));
    else {
        // the token issued by one request must be accepted by the next (this is what once logged everyone out)
        $same = 0; for ($i = 0; $i < 6; $i++) { $pr = api('GET', '/auth/permissions', $utok); if ($pr['code'] === 200) $same++; }
        $checks++; if ($same !== 6) fail("a fresh sign-in token was accepted by only $same of 6 later requests");
        else say('sign-in: a new account logs in and its token is accepted on 6 of 6 later requests');
    }
    $tr = api('POST', '/farms/4/members', $admin, ['email' => $email]); $checks++;
    if ($tr['code'] !== 201 && $tr['code'] !== 200) fail('add to farm team -> ' . $tr['code'] . ' ' . errmsg($tr));
    $fr = api('GET', '/farms', $utok ?? null); $checks++;
    if ($utok && $fr['code'] === 200 && count((array)data($fr)) !== 1) warn('a manager given one farm sees ' . count((array)data($fr)) . ' farms');
    $rr = api('DELETE', '/farms/4/members/' . $uid, $admin); $checks++; if ($rr['code'] !== 200) warn('remove from farm team -> ' . $rr['code'] . ' ' . errmsg($rr));
    $dr = api('DELETE', '/users/' . $uid, $admin); $checks++; if ($dr['code'] !== 200) warn('delete user -> ' . $dr['code'] . ' ' . errmsg($dr));
}
// photo diagnosis (no AI key needed: the photo is saved and the notice says it was not analysed)
$img = getenv('FFMS_SELFTEST_IMG') ?: '/var/www/html/projects/ffms-frontend/images/farm-login-2.jpg';
if (is_file($img)) {
    $pr = api('POST', '/vision/diagnose', $admin, ['field_id' => 6, 'image' => base64_encode(file_get_contents($img))]); $checks++;
    $pid = data($pr)['photo_id'] ?? null;
    if ($pr['code'] !== 201 || !$pid) fail('photo diagnose -> ' . $pr['code'] . ' ' . errmsg($pr));
    else {
        $ir = http('GET', $base . '/vision/photos/' . $pid . '/image', $admin); $checks++;
        if ($ir['code'] !== 200 || strpos($ir['type'], 'image/jpeg') === false) fail('photo image -> ' . $ir['code'] . ' ' . $ir['type']);
        else say('photo: uploaded, stored and served back (' . strlen($ir['raw']) . ' bytes); AI ' . (data($pr)['ai'] ? 'answered' : 'off: ' . substr((string)data($pr)['notice'], 0, 70)));
    }
}
$ar = api('POST', '/assistant/chat', $admin, ['message' => 'How many crops do I have?']); $checks++;
if ($ar['code'] !== 200 || empty(data($ar)['reply'])) fail('assistant chat -> ' . $ar['code'] . ' ' . errmsg($ar));
else say('assistant: answered in ' . $ar['ms'] . ' ms' . (!empty(data($ar)['fallback']) ? ' (fallback: ' . substr((string)data($ar)['notice'], 0, 60) . ')' : ' (AI)'));
foreach (['/weather/current?farm_id=4', '/weather/forecast?farm_id=4'] as $wp) {
    $wr = api('GET', $wp, $admin); $checks++;
    if ($wr['code'] !== 200) fail("GET $wp -> " . $wr['code'] . ' ' . errmsg($wr));
    else say(sprintf('weather %s: %d ms, %s', $wp, $wr['ms'], isset(data($wr)['temperature']) || isset(data($wr)['temp']) || isset(data($wr)['current']) || isset(data($wr)['days']) || isset(data($wr)['forecast']) ? 'live data' : 'answered (' . substr(json_encode(data($wr)), 0, 70) . ')'));
}

// ── 4b. the flows a demo leans on ───────────────────────────────────────────
// weather: is the live service reachable from this container, and what is in the cache?
$wx = http('GET', 'https://api.open-meteo.com/v1/forecast?latitude=-15.4&longitude=28.3&current_weather=true', null, null, 20); $checks++;
if ($wx['code'] === 200 && isset($wx['json']['current_weather'])) say(sprintf('weather: Open-Meteo reachable from the container (%d ms, %s C)', $wx['ms'], $wx['json']['current_weather']['temperature'] ?? '?'));
else fail('weather: Open-Meteo not reachable from the container: HTTP ' . $wx['code'] . ' ' . $wx['err']);
try {
    $c = $db->query('SELECT farm_id, fetched_at, retry_after, LENGTH(payload) AS bytes FROM weather_cache')->fetchAll(PDO::FETCH_ASSOC);
    say('weather cache after the reads: ' . ($c ? implode('; ', array_map(fn($r) => 'farm ' . $r['farm_id'] . ' ' . $r['bytes'] . ' bytes' . ($r['retry_after'] ? ' BACKING OFF' : ' ok'), $c)) : 'EMPTY (nothing was fetched live)'));
    foreach ($c as $r) if ($r['retry_after']) fail('weather cache for farm ' . $r['farm_id'] . ' is backing off (live fetch failed)');
} catch (Throwable $e) { warn('weather cache not readable: ' . $e->getMessage()); }

// sign out must really end the session
$lo = api('POST', '/users', $admin, ['name' => 'Self Test Two', 'email' => 'qa.selftest2@example.test', 'password' => 'SelfTest12345', 'role' => 'worker']); $checks++;
$u2 = data($lo)['id'] ?? null;
if ($u2) {
    $lg = api('POST', '/auth/login', null, ['email' => 'qa.selftest2@example.test', 'password' => 'SelfTest12345']); $t2 = data($lg)['token'] ?? null; $checks++;
    if ($t2) {
        $before = api('GET', '/auth/permissions', $t2)['code'];
        api('POST', '/auth/logout', $t2);
        $after = api('GET', '/auth/permissions', $t2)['code'];
        if ($before === 200 && $after === 401) say('sign-out: the token works before logout and is refused (401) after it');
        else fail("sign-out: token status before=$before after=$after (expected 200 then 401)");
    } else fail('sign-out test could not sign in: ' . $lg['code'] . ' ' . errmsg($lg));
    api('DELETE', '/users/' . $u2, $admin);
}
// forgot password must not crash without a mail server
$fp = api('POST', '/auth/forgot', null, ['email' => 'admin@ffms.local']); $checks++;
if ($fp['code'] >= 500) fail('forgot password -> ' . $fp['code'] . ' ' . errmsg($fp)); else say('forgot password: answered ' . $fp['code'] . ' without a mail server');
// sign-up request, approval with a farm, first sign-in
$rq = api('POST', '/auth/register-request', null, ['name' => 'Self Test Req', 'email' => 'qa.selftest3@example.test', 'phone' => '0977000111', 'farm_name' => 'Self Test Farm', 'role' => 'worker', 'password' => 'SelfTest12345']); $checks++;
$rid = data($rq)['id'] ?? null;
if ($rq['code'] !== 201) fail('sign-up request -> ' . $rq['code'] . ' ' . errmsg($rq));
else {
    if (!$rid) { $pend = data(api('GET', '/account-requests?status=pending', $admin)); foreach ((array)$pend as $x) if (($x['email'] ?? '') === 'qa.selftest3@example.test') $rid = $x['id']; }
    $ap = api('POST', '/account-requests/' . $rid . '/approve', $admin, ['role' => 'worker', 'farm_ids' => [4]]); $checks++;
    if ($ap['code'] !== 200) fail('approve request -> ' . $ap['code'] . ' ' . errmsg($ap));
    else {
        $l3 = api('POST', '/auth/login', null, ['email' => 'qa.selftest3@example.test', 'password' => 'SelfTest12345']); $checks++;
        if (empty(data($l3)['token'])) fail('approved account cannot sign in: ' . $l3['code'] . ' ' . errmsg($l3)); else say('sign-up: request, approval with a farm and first sign-in all work');
        $nu = $db->prepare('SELECT id FROM users WHERE email = ?'); $nu->execute(['qa.selftest3@example.test']); $nid = $nu->fetchColumn();
        if ($nid) api('DELETE', '/users/' . $nid, $admin);
    }
}
// Sprout: ask for an action, get a confirm card, confirm it
$sp = api('POST', '/assistant/chat', $admin, ['message' => 'Record a fuel expense of K75 at Shantumbu Farm for today.']); $checks++;
$acts = data($sp)['actions'] ?? [];
if ($sp['code'] !== 200) fail('Sprout action request -> ' . $sp['code'] . ' ' . errmsg($sp));
elseif (!$acts) warn('Sprout did not prepare an action for the expense request (it answered: ' . substr((string)(data($sp)['reply'] ?? ''), 0, 90) . ')');
else {
    $aid = $acts[0]['id'] ?? null; $before = (int)$db->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn();
    $cf = $aid ? api('POST', '/assistant/actions/' . $aid . '/confirm', $admin) : ['code' => 0, 'json' => null, 'raw' => '']; $checks++;
    $after = (int)$db->query('SELECT COUNT(*) FROM finance_transactions')->fetchColumn();
    if ($cf['code'] === 200 && $after === $before + 1) say('Sprout: prepared an action, the confirm card worked and the expense was saved');
    elseif ($cf['code'] === 200) warn('Sprout: confirm answered 200 but the finance row count went ' . $before . ' -> ' . $after);
    else fail('Sprout confirm -> ' . $cf['code'] . ' ' . errmsg($cf));
}
// notifications: mark one read, then all
$nl = data(api('GET', '/notifications', $admin)); $checks++;
$first = is_array($nl) ? ($nl['items'][0]['id'] ?? ($nl[0]['id'] ?? null)) : null;
if ($first) { $mr = api('PUT', '/notifications/' . $first . '/read', $admin); $checks++; if ($mr['code'] >= 400) fail('mark notification read -> ' . $mr['code'] . ' ' . errmsg($mr)); }
$ma = api('POST', '/notifications/mark-all-read', $admin); $checks++; if ($ma['code'] >= 400) fail('mark all read -> ' . $ma['code'] . ' ' . errmsg($ma));
// a burst like opening the dashboard (8 parallel reads) and how much memory the container is using
$burst = multiGet(array_fill(0, 8, '/dashboard'), $admin); $worst = 0; $badBurst = 0;
foreach ($burst as $r) { $worst = max($worst, $r['ms']); if ($r['code'] !== 200) $badBurst++; }
$checks++; if ($badBurst) fail("burst of 8 dashboard reads: $badBurst failed"); else say("burst: 8 parallel dashboard reads all ok, slowest $worst ms");
$cg = '/sys/fs/cgroup/';
$memCur = @trim((string)file_get_contents($cg . 'memory.current')); $memMax = @trim((string)file_get_contents($cg . 'memory.max')); $memPeak = @trim((string)file_get_contents($cg . 'memory.peak'));
$oom = (string)@file_get_contents($cg . 'memory.events'); preg_match('/oom_kill\s+(\d+)/', $oom, $om);
if ($memCur !== '') {
    say(sprintf('memory: now %d MB, peak %s MB, limit %s MB, oom kills %s', $memCur / 1048576, $memPeak !== '' ? (int)($memPeak / 1048576) : '?', is_numeric($memMax) ? (int)($memMax / 1048576) : $memMax, $om[1] ?? '?'));
    if (($om[1] ?? '0') !== '0') fail('the container has been killed for running out of memory (' . $om[1] . ' times)');
}

// ── 5. public pages ──────────────────────────────────────────────────────────
$pages = ['login', 'register', 'forgot', 'dashboard', 'farms', 'crops', 'livestock', 'feeding', 'health', 'inventory', 'warehouses', 'harvest', 'postharvest', 'irrigation', 'labour', 'equipment',
          'machinery', 'performance', 'finance', 'budgets', 'invoices', 'quotations', 'contracts', 'sales', 'suppliers', 'reports', 'audit', 'users', 'advisor', 'agronomy', 'planning', 'weather',
          'pests', 'notifications', 'assistant', 'whatif', 'healthz'];
$bad = [];
foreach ($pages as $pg) { $pr = http('GET', $root . '/ffms-frontend/' . $pg . '.php'); $checks++; if ($pr['code'] !== 200 || strpos($pr['raw'], 'Fatal error') !== false || strpos($pr['raw'], 'Warning:') !== false) $bad[] = $pg . ' ' . $pr['code']; }
if ($bad) fail('pages: ' . implode(', ', $bad)); else say('pages: all ' . count($pages) . ' return 200 with no PHP errors');

say(sprintf('DONE: %d checks, %d failures, %d warnings', $checks, $fails, $warns));
@file_put_contents('/tmp/ffms-selftest.txt', implode("\n", array_slice($report, 0, 400)) . "\n");
exit($fails ? 1 : 0);
