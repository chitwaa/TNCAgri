<?php
/**
 * Migration v18: a full vaccination history for each animal, built on the existing animal_vaccinations table.
 * Works on XAMPP's MariaDB and on a hosted MySQL 8, and is safe to run more than once:
 *   php database/migrate_v18.php
 *
 *  1. animal_vaccinations gains what a record was missing: the disease it protects against, the dose, notes, and who
 *     recorded and last corrected it (and when). Existing records keep everything they had.
 *  2. The target disease is filled in for existing records whose vaccine is well known (FMD, anthrax/blackleg, ...).
 *  3. One record per animal, vaccine and day: a unique key stops the same dose being recorded twice. If the data
 *     already holds such duplicates they are listed and the key is left out, so nothing is deleted here.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';

$db = getDbConnection();
$schema = $db->query('SELECT DATABASE()')->fetchColumn();
$hasCol = function (string $c) use ($db, $schema): bool {
    $s = $db->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'animal_vaccinations' AND COLUMN_NAME = ?"); $s->execute([$schema, $c]); return (bool)$s->fetchColumn();
};
$hasIdx = function (string $i) use ($db, $schema): bool {
    $s = $db->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'animal_vaccinations' AND INDEX_NAME = ?"); $s->execute([$schema, $i]); return (bool)$s->fetchColumn();
};
$done = [];

$cols = [
    'target_disease' => 'varchar(150) DEFAULT NULL AFTER vaccine_name',
    'dose'           => 'varchar(80) DEFAULT NULL AFTER date',
    'notes'          => 'varchar(255) DEFAULT NULL AFTER next_due_date',
    'created_by'     => 'int(11) DEFAULT NULL',
    'created_at'     => 'datetime DEFAULT NULL',
    'updated_by'     => 'int(11) DEFAULT NULL',
    'updated_at'     => 'datetime DEFAULT NULL',
];
foreach ($cols as $c => $def) {
    if (!$hasCol($c)) { $db->exec("ALTER TABLE animal_vaccinations ADD COLUMN `{$c}` {$def}"); $done[] = "animal_vaccinations.{$c}"; }
}

// What the common vaccines and preventive treatments protect against
$targets = [
    ['%foot%mouth%', 'Foot and mouth disease'], ['%fmd%', 'Foot and mouth disease'],
    ['%anthrax%blackleg%', 'Anthrax and blackleg'], ['%blackleg%', 'Blackleg'], ['%anthrax%', 'Anthrax'],
    ['%east coast%', 'East Coast fever'], ['%itm%', 'East Coast fever'],
    ['%ppr%', 'Peste des petits ruminants (PPR)'], ['%newcastle%', 'Newcastle disease'], ['%gumboro%', 'Gumboro (infectious bursal disease)'],
    ['%lumpy%', 'Lumpy skin disease'], ['%brucell%', 'Brucellosis'], ['%rabies%', 'Rabies'], ['%cbpp%', 'Contagious bovine pleuropneumonia'],
    ['%deworm%', 'Internal parasites (worms)'], ['%albendazole%', 'Internal parasites (worms)'], ['%ivermectin%', 'Internal parasites (worms)'],
];
$fill = $db->prepare('UPDATE animal_vaccinations SET target_disease = ? WHERE target_disease IS NULL AND LOWER(vaccine_name) LIKE ?');
$n = 0;
foreach ($targets as [$like, $disease]) { $fill->execute([$disease, $like]); $n += $fill->rowCount(); }
if ($n) $done[] = "target disease filled in for {$n} existing record" . ($n === 1 ? '' : 's');

// No second record of the same dose
if (!$hasIdx('uq_vacc_dose')) {
    $dupes = $db->query("SELECT animal_id, vaccine_name, date, COUNT(*) AS n FROM animal_vaccinations GROUP BY animal_id, LOWER(vaccine_name), date HAVING n > 1")->fetchAll();
    if ($dupes) {
        $done[] = 'NOT added: the unique key (these doses are recorded more than once; correct them in the app, then run this again): '
            . implode('; ', array_map(function ($d) { return "animal {$d['animal_id']} {$d['vaccine_name']} {$d['date']} x{$d['n']}"; }, $dupes));
    } else {
        $db->exec('ALTER TABLE animal_vaccinations ADD UNIQUE KEY uq_vacc_dose (animal_id, vaccine_name, date)');
        $done[] = 'unique key: one record per animal, vaccine and day';
    }
}
if (!$hasIdx('idx_vacc_due')) { $db->exec('ALTER TABLE animal_vaccinations ADD INDEX idx_vacc_due (next_due_date)'); $done[] = 'index on next_due_date'; }

echo "Migration v18 on '{$schema}':\n  " . ($done ? implode("\n  ", $done) : 'nothing to do') . "\n";
