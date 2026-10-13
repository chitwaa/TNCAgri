<?php
/**
 * Migration v15: dropdown lists people can add to (see api/services/OptionLists.php). Works on XAMPP's MariaDB and on
 * a hosted MySQL 8, and is safe to run more than once:
 *   php database/migrate_v15.php
 *
 *  1. Creates dropdown_options and puts the built-in options in it.
 *  2. Turns each column behind an "Other" dropdown from a fixed ENUM into VARCHAR(60), so it can hold options people
 *     add. NOT NULL and the default stay as they were.
 *  3. Puts any value already stored in those columns that is not a built-in option on its list, so no record shows a
 *     value the dropdown does not offer.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/services/OptionLists.php';

$db = getDbConnection();
$schema = $db->query('SELECT DATABASE()')->fetchColumn();
$done = [];

$db->exec("CREATE TABLE IF NOT EXISTS dropdown_options (
  id int(11) NOT NULL AUTO_INCREMENT,
  list_key varchar(50) NOT NULL,
  value varchar(60) NOT NULL,
  label varchar(80) NOT NULL,
  is_builtin tinyint(1) NOT NULL DEFAULT 0,
  sort_order int(11) NOT NULL DEFAULT 1000,
  created_by int(11) DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id),
  UNIQUE KEY uq_option_value (list_key, value),
  UNIQUE KEY uq_option_label (list_key, label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$n = OptionLists::seed($db);
$done[] = "dropdown_options: {$n} built-in option" . ($n === 1 ? '' : 's') . ' added';

$col = $db->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
$add = $db->prepare('INSERT IGNORE INTO dropdown_options (list_key, value, label, is_builtin, sort_order) VALUES (?, ?, ?, 0, 1000)');
foreach (OptionLists::LISTS as $key => $def) {
    [$t, $c] = [$def['table'], $def['column']];
    $col->execute([$schema, $t, $c]);
    $info = $col->fetch();
    if (!$info) { $done[] = "{$t}.{$c}: column missing, skipped"; continue; }
    if (stripos($info['COLUMN_TYPE'], 'varchar(60)') !== 0) {
        // MariaDB reports a default as 'drip' (quoted), MySQL 8 as drip; NULL means none
        $default = $info['COLUMN_DEFAULT'];
        $default = ($default === null || strtoupper($default) === 'NULL') ? null : trim($default, "'");
        $def_sql = 'varchar(60) ' . ($info['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL') . ($default !== null ? ' DEFAULT ' . $db->quote($default) : '');
        $db->exec("ALTER TABLE `{$t}` MODIFY `{$c}` {$def_sql}");
        $done[] = "{$t}.{$c}: {$info['COLUMN_TYPE']} -> {$def_sql}";
    }
    // Values already in use that are not on the list yet (a hosted database may hold some)
    $have = array_column(OptionLists::options($db, $key), 'value');
    foreach ($db->query("SELECT DISTINCT `{$c}` FROM `{$t}` WHERE `{$c}` IS NOT NULL AND `{$c}` <> ''")->fetchAll(PDO::FETCH_COLUMN) as $v) {
        if ($v === OptionLists::OTHER || in_array($v, $have, true)) continue;
        $add->execute([$key, $v, OptionLists::tidy(str_replace('_', ' ', $v))]);
        if ($add->rowCount()) $done[] = "{$key}: kept \"{$v}\" (already used by records)";
    }
}

echo "Migration v15 on '{$schema}':\n  " . implode("\n  ", $done) . "\n";
