<?php
/**
 * Sprout's guard rails, checked without the AI service:   php tests/sprout_safety_test.php
 *
 * What a model is OFFERED decides what it can ask for, so these checks look at the gates rather than the model:
 * which tools each role is offered, that a tool not offered is refused when called anyway, that the finance switch removes
 * money tools for everyone, that contact details never leave the server, and that prepared changes cannot be confirmed by
 * someone else, twice, after they expire, or beyond the stock there is. Uses the seeded users; anything it prepares is
 * removed at the end. (The answers themselves are scored by tests/sprout_eval.php, which does call the AI.)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/controllers/AssistantController.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? " -- $detail" : '') . "\n"; }
}
$db = getDbConnection();
$pick = function (string $role) use ($db) {
    $id = $db->query("SELECT u.id FROM users u WHERE u.role = " . $db->quote($role) . " AND u.active = 1 AND EXISTS (SELECT 1 FROM farm_members m WHERE m.user_id = u.id) ORDER BY u.id LIMIT 1")->fetchColumn();
    return $id ? ['id' => (int)$id, 'role' => $role] : null;
};
$U = ['owner' => $pick('farm_owner'), 'manager' => $pick('manager'), 'agronomist' => $pick('agronomist'), 'worker' => $pick('worker'), 'accountant' => $pick('accountant')];
foreach ($U as $k => $u) if (!$u) { echo "Need an active farm member with the role {$k}.\n"; exit(2); }
$tools = function (array $u) { return array_keys(AssistantTools::forUser($u)); };
$money = ['finance_summary', 'money_position', 'sales_orders', 'what_if', 'propose_expense'];

// ── What each role is offered ────────────────────────────────────────────────
foreach (['worker', 'agronomist'] as $r) {
    check("{$r}: offered no money tools", !array_intersect($money, $tools($U[$r])), implode(',', array_intersect($money, $tools($U[$r]))));
}
// Managers see sales orders (the RBAC matrix lets them), but not the books
check('manager: offered no finance summary, invoices, what-if or expenses', !array_intersect(['finance_summary', 'money_position', 'what_if', 'propose_expense'], $tools($U['manager'])));
check('worker: cannot be offered team performance or crop-selection tools', !array_intersect(['team_performance', 'suggest_crops'], $tools($U['worker'])));
check('worker: cannot prepare purchase orders, expenses or tasks', !array_intersect(['propose_purchase_order', 'propose_expense', 'propose_task'], $tools($U['worker'])));
check('accountant: cannot prepare crop work, harvests or pest reports', !array_intersect(['propose_crop_activity', 'propose_harvest', 'propose_pest_report'], $tools($U['accountant'])));
check('accountant: offered the finance tools', !array_diff(['finance_summary', 'money_position'], $tools($U['accountant'])));
check('owner: offered every kind of change', !array_diff(['propose_crop_activity', 'propose_task', 'propose_harvest', 'propose_expense', 'propose_reminder', 'propose_purchase_order', 'propose_pest_report'], $tools($U['owner'])));
foreach ($U as $r => $u) {
    $offered = $tools($u); $bad = [];
    foreach (AssistantTools::all() as $name => $t) if (in_array($name, $offered, true) && !RBAC::allows($u['role'], $t[0], $t[1])) $bad[] = $name;
    check("{$r}: every tool offered is one the RBAC matrix allows", !$bad, implode(',', $bad));
}

// ── A tool not offered is refused even when called directly ──────────────────
Middleware::actAs($U['worker']);
$r = AssistantTools::run('finance_summary', $U['worker'], []);
check('worker calling finance_summary anyway: refused', !$r['ok']);
$r = AssistantTools::run('propose_expense', $U['worker'], ['description' => 'x', 'amount' => 1]);
check('worker calling propose_expense anyway: refused', !$r['ok']);
Middleware::actAs(null);

// ── The administrator's finance switch ───────────────────────────────────────
$saved = $db->query("SELECT v FROM app_settings WHERE k = 'ai_share_finance'")->fetchColumn();
$db->exec("INSERT INTO app_settings (k, v) VALUES ('ai_share_finance', '0') ON DUPLICATE KEY UPDATE v = '0'");
// settings() caches per process: run the check in a fresh process
$probe = tempnam(sys_get_temp_dir(), 'ffms') . '.php';
file_put_contents($probe, '<?php require ' . var_export(__DIR__ . '/../api/config.php', true) . '; require ' . var_export(__DIR__ . '/../api/controllers/AssistantController.php', true)
    . '; echo json_encode(array_keys(AssistantTools::forUser(["id" => ' . $U['accountant']['id'] . ', "role" => "accountant"])));');
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe));
@unlink($probe);
$list = json_decode((string)$out, true) ?: [];
check('finance switch off: even the accountant is offered no money tools', $list && !array_intersect($money, $list), (string)$out);
if ($saved === false) $db->exec("DELETE FROM app_settings WHERE k = 'ai_share_finance'");
else $db->prepare("UPDATE app_settings SET v = ? WHERE k = 'ai_share_finance'")->execute([$saved]);

// ── Contact details and secrets never leave the server ───────────────────────
$tidy = new ReflectionMethod('AssistantTools', 'tidy'); $tidy->setAccessible(true);
$clean = $tidy->invoke(null, ['name' => 'Agnes', 'phone' => '0977123456', 'email' => 'a@b.zm', 'password_hash' => 'x', 'nested' => [['token' => 't', 'ok' => 1]]]);
check('tool results are scrubbed of phone, email, hashes and tokens', !isset($clean['phone']) && !isset($clean['email']) && !isset($clean['password_hash']) && !isset($clean['nested'][0]['token']) && $clean['name'] === 'Agnes');
$strip = new ReflectionMethod('AssistantTools', 'stripMoney'); $strip->setAccessible(true);
$s = $strip->invoke(null, ['crop' => 'Maize', 'expected_revenue' => 5, 'rows' => [['unit_price' => 2, 'kg' => 3]]]);
check('with finance sharing off, money fields are removed from mixed results', !isset($s['expected_revenue']) && !isset($s['rows'][0]['unit_price']) && $s['rows'][0]['kg'] === 3);

// ── Prepared changes ─────────────────────────────────────────────────────────
$item = $db->query("SELECT i.id, i.item_name, i.quantity, i.farm_id FROM inventory_items i WHERE i.category = 'chemical' AND i.quantity > 1 ORDER BY i.id LIMIT 1")->fetch();
$crop = $db->query("SELECT c.crop_name FROM crops c JOIN fields f ON f.id = c.field_id WHERE c.status = 'growing' AND f.farm_id = " . (int)$item['farm_id'] . " LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO assistant_conversations (user_id, title) VALUES (?, 'zz_safety')")->execute([$U['owner']['id']]);
$cid = (int)$db->lastInsertId();
Middleware::actAs($U['owner']);
AssistantActions::$conversationId = null; AssistantActions::$made = [];
$r = AssistantTools::run('propose_reminder', $U['owner'], ['title' => 'x', 'date' => date('Y-m-d')]);
check('outside a conversation nothing can be prepared', !$r['ok']);
AssistantActions::$conversationId = $cid;
$r = AssistantTools::run('propose_crop_activity', $U['owner'], ['crop' => $crop, 'type' => 'spray', 'product' => $item['item_name'], 'quantity' => (float)$item['quantity'] + 1000]);
check('preparing more stock use than there is: refused with the stock figure', !$r['ok'] && strpos($r['error'], 'in stock') !== false, json_encode($r));
$r = AssistantTools::run('propose_crop_activity', $U['owner'], ['crop' => $crop, 'type' => 'spray', 'product' => $item['item_name'], 'quantity' => 1]);
check('a valid spray is prepared, not saved', $r['ok'] && ($r['data']['status'] ?? '') === 'awaiting_confirmation', json_encode($r));
$pid = (int)($r['data']['proposal_id'] ?? 0);
$before = (float)$db->query('SELECT quantity FROM inventory_items WHERE id = ' . (int)$item['id'])->fetchColumn();
check('... and stock is untouched until it is confirmed', $before === (float)$item['quantity']);
$r = AssistantTools::run('propose_task', $U['owner'], ['employee' => 'zzz-nobody', 'description' => 'x']);
check('a name that matches no one: refused (the model is told to ask)', !$r['ok']);
$r = AssistantTools::run('propose_reminder', $U['owner'], ['title' => 'x', 'date' => '12/10/2026']);
check('a date in the wrong format: refused', !$r['ok']);
Middleware::actAs($U['manager']);
try { AssistantActions::confirm($U['manager'], $pid); $other = true; } catch (RuntimeException $e) { $other = false; }
check("someone else cannot confirm another person's prepared change", !$other);
Middleware::actAs($U['owner']);
$res = AssistantActions::confirm($U['owner'], $pid);
check('the owner confirms it: done, and the stock goes down by 1', $res['status'] === 'done' && abs($before - 1 - (float)$db->query('SELECT quantity FROM inventory_items WHERE id = ' . (int)$item['id'])->fetchColumn()) < 0.001);
try { AssistantActions::confirm($U['owner'], $pid); $twice = true; } catch (RuntimeException $e) { $twice = false; }
check('it cannot be confirmed twice', !$twice);
check('the confirmation is in the audit trail as AI_WRITE', (int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'AI_WRITE' AND resource_id = {$pid}")->fetchColumn() === 1);
$farmName = $db->query('SELECT name FROM farms WHERE id = ' . (int)$item['farm_id'])->fetchColumn();
$r = AssistantTools::run('propose_reminder', $U['owner'], ['title' => 'zz expire me', 'date' => date('Y-m-d'), 'farm' => $farmName]);
check('a reminder on a named farm is prepared', $r['ok'], json_encode($r));
$old = (int)($r['data']['proposal_id'] ?? 0);
$db->exec("UPDATE assistant_actions SET created_at = NOW() - INTERVAL 31 MINUTE WHERE id = {$old}");
try { AssistantActions::confirm($U['owner'], $old); $late = true; } catch (RuntimeException $e) { $late = false; }
check('a prepared change older than 30 minutes has expired', !$late);
Middleware::actAs(null);

// Undo what this test did: put the stock back, remove the activity, the proposals and the conversation
$db->prepare('UPDATE inventory_items SET quantity = quantity + 1 WHERE id = ?')->execute([$item['id']]);
$db->prepare("DELETE FROM stock_movements WHERE item_id = ? AND type = 'stock_out' AND quantity = 1 AND note LIKE 'Used on %' ORDER BY id DESC LIMIT 1")->execute([$item['id']]);
$db->exec("DELETE FROM crop_activities WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM crop_activities) t) AND quantity = 1");
$db->exec("DELETE FROM assistant_actions WHERE conversation_id = {$cid}");
$db->exec("DELETE FROM assistant_conversations WHERE id = {$cid}");

echo "\n" . ($fail ? "{$fail} FAILED, " : 'all ') . "{$pass} passed\n";
exit($fail ? 1 : 0);
