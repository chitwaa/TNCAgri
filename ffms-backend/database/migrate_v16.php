<?php
/**
 * Migration v16: a crop's status decides which of its details apply (see CropController::lifecycle).
 * Works on XAMPP's MariaDB and on a hosted MySQL 8, and is safe to run more than once:
 *   php database/migrate_v16.php
 *
 *  1. crops.failed_date and crops.failure_reason: what a failed crop records instead of a harvest.
 *  2. The "reason the crop failed" dropdown (one that grows with "Other", like the others in migration v15).
 * Run migrate_v15.php first.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/services/OptionLists.php';

$db = getDbConnection();
$schema = $db->query('SELECT DATABASE()')->fetchColumn();
$hasCol = function (string $t, string $c) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'); $s->execute([$schema, $t, $c]); return (bool)$s->fetchColumn();
};
$hasTable = (bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dropdown_options'")->fetchColumn();
if (!$hasTable) exit("Run php database/migrate_v15.php first.\n");

$done = [];
if (!$hasCol('crops', 'failed_date')) { $db->exec('ALTER TABLE crops ADD COLUMN failed_date date DEFAULT NULL AFTER actual_harvest_date'); $done[] = 'crops.failed_date'; }
if (!$hasCol('crops', 'failure_reason')) { $db->exec('ALTER TABLE crops ADD COLUMN failure_reason varchar(60) DEFAULT NULL AFTER failed_date'); $done[] = 'crops.failure_reason'; }
$n = OptionLists::seed($db);
$done[] = "dropdown_options: {$n} built-in option" . ($n === 1 ? '' : 's') . ' added';

echo "Migration v16 on '{$schema}':\n  " . implode("\n  ", $done) . "\n";
