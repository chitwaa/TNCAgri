<?php
// Liveness probe for the host (Render health check, uptime monitors).
//   /healthz.php          always "ok" and touches no database, so the site counts as up as soon as Apache answers
//   /healthz.php?db=1     also says whether the database is ready ("database: ready" / "database: not ready yet")
//   /healthz.php?version=1  also says which commit is live ("commit: abc1234", on Render), so a deploy can wait for it
// The detail views below stay OFF unless FFMS_DEBUG_TOKEN is set in the environment, and then they need ?token=<that value>:
//   &log=1       start-up log of the built-in database, which settings are set, every process in the container
//   &selftest=1  report of the QA self-test (docker/selftest.php) when the container was started with it switched on
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo "ok\n";

$secret = (string)getenv('FFMS_DEBUG_TOKEN');
$debug = $secret !== '' && isset($_GET['token']) && hash_equals($secret, (string)$_GET['token']);
if (($debug || isset($_GET['version'])) && ($commit = getenv('RENDER_GIT_COMMIT'))) echo 'commit: ' . substr($commit, 0, 7) . "\n";

if (isset($_GET['db']) || ($debug && (isset($_GET['log']) || isset($_GET['selftest'])))) {
    try {
        require_once __DIR__ . '/../ffms-backend/api/db.php';
        $n = (int)getDbConnection()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        echo $debug ? "database: ready ($n accounts)\n" : "database: ready\n";
    } catch (Throwable $e) {
        http_response_code(503);
        echo "database: not ready yet\n";
        if ($debug) echo 'reason: ' . preg_replace('/\s+/', ' ', substr($e->getMessage(), 0, 240)) . "\n";
    }
}

if ($debug && isset($_GET['log'])) {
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

if ($debug && isset($_GET['selftest'])) {
    echo "\n--- self-test report ---\n";
    $f = '/tmp/ffms-selftest.txt';
    if (is_readable($f)) echo implode("\n", array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], 0, 300)) . "\n";
    else echo "(no report: the self-test is off, or it has not finished yet)\n";
}
