<?php
/**
 * Migration v19: crop growing cycles and their history (see api/services/CropCycles.php). Works on XAMPP's MariaDB and
 * on a hosted MySQL 8, and is safe to run more than once:
 *   php database/migrate_v19.php
 *
 * Every planting of a crop (one row of `crops`) is one growing cycle, and keeps its own records when the same crop is
 * planted again. This migration only adds to the existing structure; no record is removed or rewritten.
 *  1. crops.season: the planting season ("2025/26 rainy", "2026 dry"), filled in from each planting date.
 *  2. crop_activities gains what a spray or fertiliser record was missing: the target pest or disease, the rate
 *     (dosage), the planned interval between applications, and the observed result (filled in later).
 *  3. Pest and disease reports and scouting findings on a field are linked to the crop that was growing on that field
 *     at the time, so each cycle carries its own pest history. Ambiguous cases (no crop, or two crops at once) stay
 *     unlinked and are counted.
 *  4. New activity types: soil preparation, planting, irrigation.
 *  5. crop_cycle_analyses: saved AI and rule-based analyses (the reports people come back to).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/services/OptionLists.php';
require_once __DIR__ . '/../api/services/CropCycles.php';

$db = getDbConnection();
$schema = $db->query('SELECT DATABASE()')->fetchColumn();
$hasCol = function (string $t, string $c) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'); $s->execute([$schema, $t, $c]); return (bool)$s->fetchColumn();
};
$hasIdx = function (string $t, string $i) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?'); $s->execute([$schema, $t, $i]); return (bool)$s->fetchColumn();
};
$done = [];

// 1. Season of each cycle
if (!$hasCol('crops', 'season')) { $db->exec('ALTER TABLE crops ADD COLUMN season varchar(40) DEFAULT NULL AFTER planting_date'); $done[] = 'crops.season'; }
$n = 0;
$upd = $db->prepare('UPDATE crops SET season = ? WHERE id = ?');
foreach ($db->query('SELECT id, planting_date FROM crops WHERE season IS NULL AND planting_date IS NOT NULL')->fetchAll() as $c) {
    $upd->execute([CropCycles::season($c['planting_date']), $c['id']]); $n++;
}
if ($n) $done[] = "season filled in for {$n} crop" . ($n === 1 ? '' : 's');

// 2. Spray and fertiliser details
foreach (['target' => 'varchar(150) DEFAULT NULL', 'rate' => 'varchar(80) DEFAULT NULL', 'interval_days' => 'int(11) DEFAULT NULL',
          'outcome' => 'varchar(20) DEFAULT NULL', 'updated_by' => 'int(11) DEFAULT NULL', 'updated_at' => 'datetime DEFAULT NULL'] as $c => $def) {
    if (!$hasCol('crop_activities', $c)) { $db->exec("ALTER TABLE crop_activities ADD COLUMN `{$c}` {$def}"); $done[] = "crop_activities.{$c}"; }
}
if (!$hasIdx('crop_activities', 'idx_ca_crop_date')) { $db->exec('ALTER TABLE crop_activities ADD INDEX idx_ca_crop_date (crop_id, date)'); $done[] = 'index crop_activities (crop, date)'; }

// 3. Pest reports and scouting linked to the cycle growing on the field at the time
$linked = 0; $open = 0;
$set = $db->prepare('UPDATE pest_disease_reports SET crop_id = ? WHERE id = ?');
foreach ($db->query("SELECT id, field_id, date FROM pest_disease_reports WHERE host = 'plant' AND crop_id IS NULL AND field_id IS NOT NULL")->fetchAll() as $r) {
    $crop = CropCycles::cropOnField($db, (int)$r['field_id'], $r['date']);
    if ($crop) { $set->execute([$crop, $r['id']]); $linked++; } else $open++;
}
if ($linked || $open) $done[] = "pest reports linked to their crop: {$linked}" . ($open ? " ({$open} left unlinked: no single crop on the field that day)" : '');
$linked = 0; $open = 0;
$set = $db->prepare('UPDATE scouting_observations SET crop_id = ? WHERE id = ?');
foreach ($db->query('SELECT id, field_id, scout_date FROM scouting_observations WHERE crop_id IS NULL')->fetchAll() as $r) {
    $crop = CropCycles::cropOnField($db, (int)$r['field_id'], $r['scout_date']);
    if ($crop) { $set->execute([$crop, $r['id']]); $linked++; } else $open++;
}
if ($linked || $open) $done[] = "scouting findings linked to their crop: {$linked}" . ($open ? " ({$open} left unlinked)" : '');

// 4. Activity types
$n = OptionLists::seed($db);
if ($n) $done[] = "{$n} new activity type" . ($n === 1 ? '' : 's') . ' (soil preparation, planting, irrigation)';

// 5. Saved analyses
$db->exec("CREATE TABLE IF NOT EXISTS crop_cycle_analyses (
  id int(11) NOT NULL AUTO_INCREMENT,
  crop_name varchar(100) NOT NULL,
  farm_id int(11) DEFAULT NULL,
  cycle_ids varchar(500) NOT NULL,
  facts_hash char(64) NOT NULL,
  method varchar(20) NOT NULL DEFAULT 'rules',
  model varchar(60) DEFAULT NULL,
  result mediumtext NOT NULL,
  created_by int(11) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  KEY idx_cca_crop (crop_name, farm_id, created_at),
  KEY idx_cca_hash (facts_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

echo "Migration v19 on '{$schema}':\n  " . ($done ? implode("\n  ", $done) : 'nothing to do') . "\n";
