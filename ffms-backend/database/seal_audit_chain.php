<?php
/**
 * Seal the audit entries written before the hash chain existed (migration v14), then verify the whole chain.
 *   php database/seal_audit_chain.php
 * Safe to run again: entries that are already sealed are left as they are.
 *
 * Development databases only:
 *   php database/seal_audit_chain.php --reseal-from=ID --reason="why"
 * recomputes the chain from entry ID onward (for example after test data was cleaned up on a schema that still nulled
 * user ids). The reseal itself is written to the audit trail with the reason, so it can never be done quietly.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/middleware.php';
require_once __DIR__ . '/../api/controllers/BaseController.php';
require_once __DIR__ . '/../api/controllers/AuditController.php';

$db = getDbConnection();
$from = null; $reason = '';
foreach ($argv as $a) {
    if (preg_match('/^--reseal-from=(\d+)$/', $a, $m)) $from = (int)$m[1];
    if (preg_match('/^--reason=(.+)$/', $a, $m)) $reason = trim($m[1], "\"' ");
}

if ($from) {
    if ($reason === '') { echo "Give a --reason for the reseal; it is recorded in the audit trail.\n"; exit(2); }
    $prev = $db->prepare('SELECT row_hash FROM audit_logs WHERE id < ? AND row_hash IS NOT NULL ORDER BY id DESC LIMIT 1');
    $prev->execute([$from]);
    $p = $prev->fetchColumn() ?: Middleware::AUDIT_GENESIS;
    $rows = $db->prepare('SELECT id, user_id, action, resource_id, ip_address, details, timestamp FROM audit_logs WHERE id >= ? ORDER BY id ASC');
    $rows->execute([$from]);
    $up = $db->prepare('UPDATE audit_logs SET prev_hash = ?, row_hash = ? WHERE id = ?');
    $n = 0;
    $db->beginTransaction();
    foreach ($rows->fetchAll() as $r) {
        $h = Middleware::auditHash($p, $r['user_id'] !== null ? (int)$r['user_id'] : null, (string)$r['action'], $r['resource_id'] !== null ? (int)$r['resource_id'] : null, $r['ip_address'], (string)$r['timestamp'], $r['details']);
        $up->execute([$p, $h, $r['id']]);
        $p = $h; $n++;
    }
    $db->commit();
    Middleware::logAudit(null, 'AUDIT_RESEALED', $from, mb_substr("Chain recomputed from entry #{$from} ({$n} entries). Reason: {$reason}", 0, 255));
    echo "Resealed {$n} entries from #{$from}.\n";
} else {
    $n = AuditController::sealExisting($db);
    echo "Sealed {$n} earlier entr" . ($n === 1 ? 'y' : 'ies') . ".\n";
}
$a = AuditController::anchor($db);
if ($a) echo "Anchored at entry #{$a['id']}.\n";
$v = AuditController::verifyChain($db);
echo $v['intact'] ? "Chain intact: {$v['checked']} entries checked.\n" : 'BROKEN: ' . $v['problem']['message'] . "\n";
exit($v['intact'] ? 0 : 1);
