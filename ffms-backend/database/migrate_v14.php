<?php
/**
 * Apply migration v14 (the living system) to any database: XAMPP's MariaDB or a hosted MySQL 8.
 *   php database/migrate_v14.php            (uses the DB_* settings, so it also works against the hosted database)
 *
 * migrate_v14_living_system.sql does the same with MariaDB's "IF NOT EXISTS" shortcuts, which MySQL 8 does not accept;
 * this script checks the schema first and only adds what is missing, so it is safe to run more than once anywhere.
 * Afterwards it seals the existing audit entries into the hash chain.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/middleware.php';
require_once __DIR__ . '/../api/controllers/BaseController.php';
require_once __DIR__ . '/../api/controllers/AuditController.php';

$db = getDbConnection();
$schema = $db->query('SELECT DATABASE()')->fetchColumn();
$hasCol = function (string $t, string $c) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'); $s->execute([$schema, $t, $c]); return (bool)$s->fetchColumn();
};
$hasIdx = function (string $t, string $i) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?'); $s->execute([$schema, $t, $i]); return (bool)$s->fetchColumn();
};
$done = [];
$run = function (string $sql, string $what) use ($db, &$done) { $db->exec($sql); $done[] = $what; };

// assistant_actions: farm work, plans, reasons, expiry
$run("ALTER TABLE assistant_actions MODIFY user_id int(11) DEFAULT NULL, MODIFY conversation_id int(11) DEFAULT NULL", 'assistant_actions: user and conversation optional');
foreach (['farm_id' => 'int(11) DEFAULT NULL', 'source' => "varchar(20) NOT NULL DEFAULT 'sprout'", 'plan_id' => 'int(11) DEFAULT NULL', 'dedupe_key' => 'varchar(160) DEFAULT NULL',
          'reason' => 'varchar(600) DEFAULT NULL', 'expires_at' => 'datetime DEFAULT NULL', 'decided_by' => 'int(11) DEFAULT NULL'] as $c => $def) {
    if (!$hasCol('assistant_actions', $c)) $run("ALTER TABLE assistant_actions ADD COLUMN `{$c}` {$def}", "assistant_actions.{$c}");
}
foreach (['idx_aa_farm_status' => '(farm_id, status)', 'idx_aa_dedupe' => '(dedupe_key)', 'idx_aa_plan' => '(plan_id)'] as $i => $cols) {
    if (!$hasIdx('assistant_actions', $i)) $run("ALTER TABLE assistant_actions ADD INDEX {$i} {$cols}", "index {$i}");
}

$db->exec("CREATE TABLE IF NOT EXISTS autopilot_runs (
  id int(11) NOT NULL AUTO_INCREMENT, trigger_kind varchar(20) NOT NULL DEFAULT 'scheduler', triggered_by int(11) DEFAULT NULL,
  started_at datetime NOT NULL DEFAULT current_timestamp(), finished_at datetime DEFAULT NULL, status varchar(12) NOT NULL DEFAULT 'running',
  summary mediumtext DEFAULT NULL, PRIMARY KEY (id), KEY idx_ar_started (started_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS autopilot_events (
  id int(11) NOT NULL AUTO_INCREMENT, run_id int(11) DEFAULT NULL, farm_id int(11) DEFAULT NULL, job varchar(40) NOT NULL,
  kind varchar(12) NOT NULL DEFAULT 'info', title varchar(220) NOT NULL, detail text DEFAULT NULL, ref_type varchar(30) DEFAULT NULL,
  ref_id int(11) DEFAULT NULL, payload mediumtext DEFAULT NULL, undone_at datetime DEFAULT NULL, undone_by int(11) DEFAULT NULL,
  dedupe_key varchar(160) DEFAULT NULL, created_at datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id), KEY idx_ae_farm_time (farm_id, created_at), KEY idx_ae_run (run_id), KEY idx_ae_dedupe (dedupe_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$done[] = 'autopilot tables';

$cols = [
    ['irrigation_schedules', 'postponed_from', 'date DEFAULT NULL'], ['irrigation_schedules', 'auto_note', 'varchar(255) DEFAULT NULL'],
    ['equipment', 'service_interval_hours', 'decimal(8,1) DEFAULT NULL'],
    ['pest_disease_reports', 'item_id', 'int(11) DEFAULT NULL'], ['pest_disease_reports', 'quantity_used', 'decimal(12,2) DEFAULT NULL'],
    ['audit_logs', 'prev_hash', 'char(64) DEFAULT NULL'], ['audit_logs', 'row_hash', 'char(64) DEFAULT NULL'],
];
foreach ($cols as [$t, $c, $def]) if (!$hasCol($t, $c)) $run("ALTER TABLE `{$t}` ADD COLUMN `{$c}` {$def}", "{$t}.{$c}");

// The audit trail keeps who did what even after the account is deleted (and a deletion must not rewrite history)
$fk = $db->prepare("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = 'audit_logs'");
$fk->execute([$schema]);
foreach ($fk->fetchAll(PDO::FETCH_COLUMN) as $name) $run("ALTER TABLE audit_logs DROP FOREIGN KEY `{$name}`", "audit_logs: dropped {$name}");

echo "Migration v14 on '{$schema}':\n" . ($done ? '  ' . implode("\n  ", $done) . "\n" : "  nothing to do\n");
$n = AuditController::sealExisting($db);
echo "Sealed {$n} earlier audit entr" . ($n === 1 ? 'y' : 'ies') . ".\n";
AuditController::anchor($db);
$v = AuditController::verifyChain($db);
echo $v['intact'] ? "Audit chain intact: {$v['checked']} entries.\n" : 'Audit chain problem: ' . $v['problem']['message'] . "\n";
