<?php
// Liveness probe for the host (Render health check, uptime monitors). Plain /healthz.php touches no database, so the
// site counts as up as soon as the web server answers. Add ?db=1 to also see whether the database is reachable yet
// (useful on a fresh start, while the built-in demo database is still loading).
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo "ok\n";
if (isset($_GET['db'])) {
    try {
        require_once __DIR__ . '/../ffms-backend/api/db.php';
        $n = (int)getDbConnection()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        echo "database: ready ($n accounts)\n";
    } catch (Throwable $e) {
        http_response_code(503);
        echo "database: not ready yet\n";
    }
}
