<?php
/**
 * Load one or more .sql files into the database named by the DB_* environment variables.
 * Command line only, for putting the schema (and optionally demo data) on a hosted MySQL such as db4free.net,
 * where phpMyAdmin's upload limit and timeouts get in the way.
 *
 *   DB_HOST=db4free.net DB_PORT=3306 DB_NAME=... DB_USER=... DB_PASS=... \
 *   php ffms-backend/database/import_sql.php ffms-backend/database/deploy_all.sql [more.sql ...] [--force]
 *
 * (PowerShell: set $env:DB_HOST etc. first, then run the php line.)
 *
 * Refuses to run when the users table already has rows, because deploy_all.sql starts with DROP TABLE; pass --force
 * only when you really mean to wipe the target.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$files = []; $force = false;
foreach (array_slice($argv, 1) as $a) { if ($a === '--force') $force = true; else $files[] = $a; }
if (!$files) { fwrite(STDERR, "Usage: php import_sql.php file.sql [file2.sql ...] [--force]  (set DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS first)\n"); exit(2); }
foreach ($files as $f) { if (!is_file($f)) { fwrite(STDERR, "No such file: $f\n"); exit(2); } }

require __DIR__ . '/../api/config.php';

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 20,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, 'Could not connect to ' . DB_HOST . ':' . DB_PORT . ' / ' . DB_NAME . ' as ' . DB_USER . ': ' . $e->getMessage() . "\n");
    exit(1);
}
echo 'Connected to ' . DB_HOST . ' / ' . DB_NAME . ' (' . $pdo->query('SELECT VERSION()')->fetchColumn() . ")\n";

if (!$force) {
    try {
        $n = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($n > 0) { fwrite(STDERR, "The target already has $n user(s); refusing to overwrite. Re-run with --force to wipe it.\n"); exit(1); }
    } catch (PDOException $e) { /* no users table yet: a fresh database */ }
}

$pdo->exec("SET NAMES utf8mb4");
$pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$pdo->exec("SET FOREIGN_KEY_CHECKS=0");
$pdo->exec("SET time_zone='+00:00'");

/** Split SQL text into statements on ';' that sit outside quotes and comments. */
function sql_statements(string $sql): Generator {
    $len = strlen($sql); $buf = ''; $i = 0;
    while ($i < $len) {
        $c = $sql[$i]; $n = $sql[$i + 1] ?? '';
        if ($c === "'" || $c === '"' || $c === '`') {                       // quoted string / identifier
            $q = $c; $j = $i + 1;
            while ($j < $len) {
                if ($sql[$j] === '\\' && $q !== '`') { $j += 2; continue; }
                if ($sql[$j] === $q) { if (($sql[$j + 1] ?? '') === $q) { $j += 2; continue; } break; }
                $j++;
            }
            $buf .= substr($sql, $i, $j - $i + 1); $i = $j + 1; continue;
        }
        if (($c === '-' && $n === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n" || ($sql[$i + 2] ?? '') === "\r")) || $c === '#') {
            $e = strpos($sql, "\n", $i); $i = $e === false ? $len : $e + 1; continue;   // line comment
        }
        if ($c === '/' && $n === '*') {                                     // block comment; /*! ... */ is executable, keep it
            $e = strpos($sql, '*/', $i + 2); $e = $e === false ? $len - 2 : $e;
            if (($sql[$i + 2] ?? '') === '!') $buf .= substr($sql, $i, $e + 2 - $i);
            $i = $e + 2; continue;
        }
        if ($c === ';') { $s = trim($buf); $buf = ''; $i++; if ($s !== '') yield $s; continue; }
        $buf .= $c; $i++;
    }
    $s = trim($buf); if ($s !== '') yield $s;
}

$t0 = microtime(true); $total = 0;
foreach ($files as $f) {
    $sql = file_get_contents($f);
    if (substr($sql, 0, 3) === "\xEF\xBB\xBF") $sql = substr($sql, 3);        // strip a UTF-8 BOM
    $count = 0;
    foreach (sql_statements($sql) as $stmt) {
        try { $pdo->exec($stmt); }
        catch (PDOException $e) {
            fwrite(STDERR, "\nFailed in " . basename($f) . " at statement " . ($count + 1) . ":\n  " . substr(preg_replace('/\s+/', ' ', $stmt), 0, 220) . "\n  " . $e->getMessage() . "\n");
            exit(1);
        }
        $count++; if ($count % 50 === 0) echo '.';
    }
    $total += $count;
    echo "\n" . basename($f) . ": $count statements\n";
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
printf("Done: %d statements in %.1fs, %d tables in the database.\n", $total, microtime(true) - $t0, $tables);
