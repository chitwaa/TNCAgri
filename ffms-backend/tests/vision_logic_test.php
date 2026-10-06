<?php
// 1) The answer-cleaning step: what the model returns is never trusted.
chdir('C:/xampp/htdocs/projects/ffms-backend/api');
require_once 'config.php'; require_once 'db.php'; require_once 'middleware.php'; require_once 'rbac.php'; require_once 'scope.php';
require_once 'controllers/VisionController.php';
$rc = new ReflectionMethod('VisionController', 'clean'); $rc->setAccessible(true);
$vc = (new ReflectionClass('VisionController'))->newInstanceWithoutConstructor();
$kb = getDbConnection()->query('SELECT id, name, type, affects, symptoms FROM pest_knowledge_base')->fetchAll();
$fail = 0;
function t($name, $ok, $extra = '') { global $fail; if (!$ok) $fail++; echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($extra !== '' ? "  -> $extra" : '') . "\n"; }

$out = $rc->invoke($vc, ['plausible' => true, 'quality' => 'good', 'observation' => str_repeat('x', 900), 'severity' => 'catastrophic', 'see_expert' => 1, 'note' => '',
    'candidates' => [
        ['name' => 'early blight', 'confidence' => 'medium', 'reason' => 'Rings on lower leaves'],
        ['name' => 'Purple Death Fungus', 'confidence' => 'high', 'reason' => 'invented'],
        ['name' => 'Late blight', 'confidence' => 'HIGH!!', 'reason' => 'Water-soaked'],
        ['name' => 'Early blight', 'confidence' => 'high', 'reason' => 'duplicate name, higher confidence'],
        ['name' => 'Aphids', 'confidence' => 'low', 'reason' => 'x'], ['name' => 'Ticks', 'confidence' => 'low', 'reason' => 'x'],
    ]], $kb);
$names = array_column($out['candidates'], 'name');
t('invented disease dropped', !in_array('Purple Death Fungus', $names), json_encode($names));
t('name matching ignores case', in_array('Early blight', $names));
t('duplicate names collapse to one entry', count(array_keys($names, 'Early blight')) === 1);
t('at most 3 candidates', count($out['candidates']) <= 3, count($out['candidates']));
t('best confidence first', $out['candidates'][0]['confidence'] === 'high', $out['candidates'][0]['name']);
t('unknown confidence text becomes low', array_values(array_filter($out['candidates'], function ($c) { return $c['name'] === 'Late blight'; }))[0]['confidence'] === 'low');
t('bad severity falls back to medium', $out['severity'] === 'medium');
t('observation is length-limited', mb_strlen($out['observation']) <= 600);
t('each candidate carries the KB "what to look for"', strlen($out['candidates'][0]['look_for']) > 20);
$none = $rc->invoke($vc, ['plausible' => false, 'candidates' => [['name' => 'Aphids', 'confidence' => 'high', 'reason' => 'x']], 'observation' => 'not a plant', 'severity' => 'low', 'see_expert' => false], $kb);
t('not-a-plant answers carry no candidates', $none['candidates'] === []);
$junk = $rc->invoke($vc, [], $kb);
t('empty model answer is safe', $junk['candidates'] === [] && $junk['plausible'] === false);

// 2) Farm isolation: a manager with no farm membership must not reach a photo or a field on another farm.
$db = getDbConnection();
$db->exec("INSERT INTO users (name,email,password_hash,role,active) VALUES ('zz_outsider','zz_outsider@x.test','x','manager',1)");
$uid = (int)$db->lastInsertId();
$photo = $db->query('SELECT id, field_id FROM photos WHERE field_id IS NOT NULL ORDER BY id DESC LIMIT 1')->fetch();
$madePhoto = null;
if (!$photo) {   // a fresh database has no photos yet: make one for the check, and remove it afterwards
    $f = $db->query('SELECT f.id, f.farm_id FROM fields f ORDER BY f.id LIMIT 1')->fetch();
    $db->prepare("INSERT INTO photos (farm_id, field_id, user_id, purpose, file, bytes) VALUES (?, ?, ?, 'diagnosis', 'zz_test.jpg', 1)")->execute([$f['farm_id'], $f['id'], $uid]);
    $madePhoto = (int)$db->lastInsertId();
    $photo = ['id' => $madePhoto, 'field_id' => $f['id']];
}
$tok = JWT::generate(['id' => $uid, 'name' => 'zz_outsider', 'email' => 'zz_outsider@x.test', 'role' => 'manager', 'active' => 1], 600);
function http($tok, $method, $path, $body = null) {
    $ch = curl_init('http://localhost/projects/ffms-backend/api' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tok], CURLOPT_POSTFIELDS => $body ? json_encode($body) : null]);
    curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return $c;
}
$got = http($tok, 'GET', '/vision/photos/' . $photo['id'] . '/image');
t('outsider cannot fetch a photo (404, got ' . $got . ')', $got === 404);
$jpg = base64_encode(file_get_contents('php://memory') ?: '');
t('outsider cannot diagnose on a field they cannot reach (404)', http($tok, 'POST', '/vision/diagnose', ['field_id' => (int)$photo['field_id'], 'image' => 'AAAA']) === 404);
if ($madePhoto) $db->exec("DELETE FROM photos WHERE id = $madePhoto");
$db->exec("DELETE FROM audit_logs WHERE user_id = $uid"); $db->exec("DELETE FROM users WHERE id = $uid");
echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
