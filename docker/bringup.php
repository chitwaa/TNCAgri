<?php
/**
 * Fills the built-in database inside the container. Called by docker/entrypoint.sh once mariadbd has been started:
 *
 *   php bringup.php <mariadbd pid>
 *
 * It talks to MariaDB with PDO over TCP, the same way the application does, as the account the server created for
 * itself at start-up (--init-file). Steps: wait until a query works, load the structure and the demo seed, set the demo
 * password, write the ready marker. Every step prints a timed progress line (shown in Render's log and at
 * healthz.php?log=1).
 *
 * Exit status: 0 = ready, 10 = the server died or never became usable (the caller may retry), 1 = loading failed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$pid      = (int)($argv[1] ?? 0);
$host     = getenv('DB_HOST') ?: '127.0.0.1';
$port     = getenv('DB_PORT') ?: '3306';
$name     = getenv('DB_NAME') ?: 'ffms';
$user     = getenv('DB_USER') ?: 'ffms';
$pass     = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
$seedDir  = getenv('FFMS_SEED_DIR') ?: '/opt/ffms';
$ready    = getenv('FFMS_READY_FILE') ?: '/tmp/ffms-db-ready';
$waitSecs = (int)(getenv('FFMS_WAIT_SECS') ?: 90);
$beat     = max(1, (int)(getenv('FFMS_HEARTBEAT_SECS') ?: 10));
$t0       = (int)(getenv('FFMS_T0') ?: time());

function out(string $m): void { global $t0; fwrite(STDOUT, '[ffms +' . (time() - $t0) . "s] $m\n"); }
function oops(string $m): void { fwrite(STDERR, "[ffms] $m\n"); }

/** Is the mariadbd process still there? (Only checkable on Linux; elsewhere assume yes.) */
function alive(int $pid): bool {
    if ($pid <= 0 || !is_dir('/proc/self')) return true;
    $stat = @file_get_contents("/proc/$pid/stat");
    return $stat !== false && !preg_match('/\)\s+[ZX]\s/', $stat);
}

function connect(string $host, string $port, string $name, string $user, string $pass): PDO {
    return new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

/** Split SQL text into statements on ';' that sit outside quotes and comments (same splitter as import_sql.php). */
function sql_statements(string $sql): Generator {
    $len = strlen($sql); $buf = ''; $i = 0;
    while ($i < $len) {
        $c = $sql[$i]; $n = $sql[$i + 1] ?? '';
        if ($c === "'" || $c === '"' || $c === '`') {
            $q = $c; $j = $i + 1;
            while ($j < $len) {
                if ($sql[$j] === '\\' && $q !== '`') { $j += 2; continue; }
                if ($sql[$j] === $q) { if (($sql[$j + 1] ?? '') === $q) { $j += 2; continue; } break; }
                $j++;
            }
            $buf .= substr($sql, $i, $j - $i + 1); $i = $j + 1; continue;
        }
        if (($c === '-' && $n === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n" || ($sql[$i + 2] ?? '') === "\r")) || $c === '#') {
            $e = strpos($sql, "\n", $i); $i = $e === false ? $len : $e + 1; continue;
        }
        if ($c === '/' && $n === '*') {
            $e = strpos($sql, '*/', $i + 2); $e = $e === false ? $len - 2 : $e;
            if (($sql[$i + 2] ?? '') === '!') $buf .= substr($sql, $i, $e + 2 - $i);
            $i = $e + 2; continue;
        }
        if ($c === ';') { $s = trim($buf); $buf = ''; $i++; if ($s !== '') yield $s; continue; }
        $buf .= $c; $i++;
    }
    $s = trim($buf); if ($s !== '') yield $s;
}

/** Load the structure and the demo seed (also used to reset the data after the optional self-test). */
function load_demo(PDO $pdo, string $seedDir, int $beat): void {
    $pdo->exec("SET NAMES utf8mb4");
    $pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (['deploy_all.sql', 'demo_seed.sql'] as $file) {
        $path = rtrim($seedDir, '/\\') . '/' . $file;
        $sql = @file_get_contents($path);
        if ($sql === false) { oops("Cannot read $path"); exit(1); }
        if (substr($sql, 0, 3) === "\xEF\xBB\xBF") $sql = substr($sql, 3);
        out("loading $file");
        $n = 0; $lastBeat = time();
        foreach (sql_statements($sql) as $stmt) {
            try { $pdo->exec($stmt); }
            catch (Throwable $e) {
                oops("Failed in $file at statement " . ($n + 1) . ': ' . substr(preg_replace('/\s+/', ' ', $stmt), 0, 160) . ' -> ' . $e->getMessage());
                exit(1);
            }
            $n++;
            if (time() - $lastBeat >= $beat) {
                $lastBeat = time();
                $tables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
                out("  ...still loading $file: $n statements done, $tables tables so far");
            }
        }
        out("loaded $file ($n statements)");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}

// 1. Wait until the account the server created for itself can run a query.
$start = time(); $try = 0; $pdo = null; $last = '';
while (true) {
    if (!alive($pid)) { oops("MariaDB is not running any more (pid $pid)."); exit(10); }
    $try++;
    try {
        $pdo = connect($host, $port, $name, $user, $pass);
        $pdo->query('SELECT 1');
        break;
    } catch (Throwable $e) {
        $last = preg_replace('/\s+/', ' ', $e->getMessage());
        if ($try <= 3 || $try % 10 === 0) out("  ...waiting for MariaDB, try $try: " . substr($last, 0, 200));
    }
    if (time() - $start > $waitSecs) { oops("MariaDB was not usable after {$waitSecs} s; last error: $last"); exit(10); }
    sleep(1);
}
out('MariaDB is accepting connections');

// 2. Load the structure and the demo seed.
load_demo($pdo, $seedDir, $beat);

// 3. Every demo account signs in with DEMO_PASSWORD (the seed holds no real hashes).
$pw = (string)getenv('DEMO_PASSWORD');
if (strlen($pw) < 8 || !preg_match('/\d/', $pw)) {
    if ($pw !== '') oops('DEMO_PASSWORD needs at least 8 characters and a digit; using a generated one instead');
    $pw = bin2hex(random_bytes(6)) . 'x7';
    out("Demo password for every demo account (valid until the next restart): $pw");
}
out('setting the demo password');
$setPassword = function () use ($pdo, $pw) { $pdo->prepare('UPDATE users SET password_hash = ?')->execute([password_hash($pw, PASSWORD_BCRYPT)]); };
$setPassword();

// QA only: when /opt/ffms/SELFTEST exists, exercise the hosted stack end to end, then reload the data so nothing it created survives.
$qaDir = rtrim($seedDir, '/\\');
if (is_file($qaDir . '/SELFTEST') && is_file($qaDir . '/selftest.php')) {
    out('self-test: running (the demo data is reloaded when it finishes)');
    $code = 0; passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($qaDir . '/selftest.php'), $code);
    out("self-test finished with status $code; reloading the demo data");
    load_demo($pdo, $seedDir, $beat);
    $setPassword();
}

@touch($ready);
out('Demo database ready: ' . (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() . ' accounts, '
    . (int)$pdo->query('SELECT COUNT(*) FROM farms')->fetchColumn() . ' farms. You can sign in now.');
exit(0);
