<?php
// Liveness probe for the host (Render health check, uptime monitors). Plain /healthz.php touches no database, so the
// site counts as up as soon as the web server answers.
//   ?db=1   also reports whether the database is reachable yet, and why not (a fresh start loads the demo data first)
//   ?log=1  adds the start-up log of the built-in database and every process in the container, with anything that
//           looks like a secret hidden. Meant for diagnosing a hosted deployment; remove it once hosting is stable.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo "ok\n";
$commit = getenv('RENDER_GIT_COMMIT');
if ($commit) echo 'commit: ' . substr($commit, 0, 7) . "\n";

if (isset($_GET['db']) || isset($_GET['log'])) {
    try {
        require_once __DIR__ . '/../ffms-backend/api/db.php';
        $n = (int)getDbConnection()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        echo "database: ready ($n accounts)\n";
    } catch (Throwable $e) {
        http_response_code(503);
        echo "database: not ready yet\n";
        echo 'reason: ' . preg_replace('/\s+/', ' ', substr($e->getMessage(), 0, 240)) . "\n";
    }
}

if (isset($_GET['log'])) {
    $hide = '/passw|secret|token|hash/i';
    echo "\n--- settings (set / missing only) ---\n";
    foreach (['JWT_SECRET', 'DEMO_PASSWORD', 'GEMINI_API_KEY', 'FORCE_HTTPS', 'TRUST_PROXY', 'DB_HOST'] as $k) {
        echo str_pad($k, 15) . (getenv($k) !== false && getenv($k) !== '' ? 'set' : 'missing') . "\n";
    }
    echo 'api folder writable by the web server: ' . (is_writable(__DIR__ . '/../ffms-backend/api') ? 'yes' : 'NO') . "\n";
    echo "\n--- start-up log (last 60 lines) ---\n";
    $f = getenv('FFMS_BOOT_LOG') ?: '/tmp/ffms-boot.log';
    if (is_readable($f)) {
        foreach (array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], -60) as $l) {
            echo preg_match($hide, $l) ? "[line hidden]\n" : substr($l, 0, 220) . "\n";
        }
    } else {
        echo "(none: using an external database, or the start-up script has not written anything)\n";
    }
    echo "\n--- processes (pid, parent, state, command) ---\n";
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $p) {
        $stat = @file_get_contents($p);
        if ($stat === false || !preg_match('/^(\d+) \((.*)\) (\S) (\d+)/s', $stat, $m)) continue;
        $cmd = trim(str_replace("\0", ' ', (string)@file_get_contents(dirname($p) . '/cmdline')));
        if ($cmd === '') $cmd = '[' . $m[2] . ']';
        echo $m[1] . ' ' . $m[4] . ' ' . $m[3] . ' ' . (preg_match($hide, $cmd) ? '[hidden]' : substr($cmd, 0, 170)) . "\n";
    }
}

if (isset($_GET['selftest'])) {
    // Result of the QA self-test that the container runs at start-up when it is switched on (see docker/selftest.php).
    echo "
--- self-test report ---
";
    $f = '/tmp/ffms-selftest.txt';
    if (is_readable($f)) echo implode("
", array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], 0, 300)) . "
";
    else echo "(no report: the self-test is off, or it has not finished yet)
";
}
