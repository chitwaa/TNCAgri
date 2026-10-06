<?php
/**
 * Load one or more .sql files into the database named by the DB_* environment variables.
 * Command line only, for putting the schema and the demo data on a hosted MySQL (Aiven, see DEPLOYMENT.md), where
 * phpMyAdmin's upload limit and timeouts get in the way.
 *
 *   DB_HOST=... DB_PORT=... DB_NAME=... DB_USER=... DB_PASS=... DB_SSL_CA=ca.pem DEMO_PASSWORD=... \
 *   php ffms-backend/database/import_sql.php ffms-backend/database/deploy_all.sql ffms-backend/database/demo_seed.sql --set-password
 *
 * (PowerShell: set $env:DB_HOST etc. first, then run the php line.)
 *
 *   --set-password  after loading, give every account the password in DEMO_PASSWORD (8+ characters with a digit). The
 *                   shipped seed holds no real password hashes, so without this nobody can sign in.
 *   --admin-email=EMAIL [--admin-name="Full Name"]
 *                   create (or promote) an administrator with the password in ADMIN_PASSWORD (8+ characters with a digit).
 *                   This is how an EMPTY system gets its first login.
 *   --force         wipe a target that already has users. deploy_all.sql starts with DROP TABLE, so without --force the
 *                   importer refuses to run on a database that holds users. This is also how the demo data is reset.
 *   --slow          send one statement at a time, so an error names the exact statement (the default sends batches).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$files = []; $force = false; $setPassword = false; $slow = false; $adminEmail = ''; $adminName = 'Administrator';
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--force') $force = true;
    elseif ($a === '--set-password') $setPassword = true;
    elseif ($a === '--slow') $slow = true;
    elseif (strpos($a, '--admin-email=') === 0) $adminEmail = trim(substr($a, 14));
    elseif (strpos($a, '--admin-name=') === 0) $adminName = trim(substr($a, 13));
    else $files[] = $a;
}
if (!$files) { fwrite(STDERR, "Usage: php import_sql.php file.sql [file2.sql ...] [--set-password] [--force] [--slow]  (set DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS first)\n"); exit(2); }
foreach ($files as $f) { if (!is_file($f)) { fwrite(STDERR, "No such file: $f\n"); exit(2); } }

$password = (string)getenv('DEMO_PASSWORD');
if ($setPassword && (strlen($password) < 8 || !preg_match('/\d/', $password))) {
    fwrite(STDERR, "--set-password needs DEMO_PASSWORD in the environment: at least 8 characters, with a digit.\n"); exit(2);
}
$adminPassword = (string)getenv('ADMIN_PASSWORD');
if ($adminEmail !== '') {
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "--admin-email is not a valid e-mail address.\n"); exit(2); }
    if (strlen($adminPassword) < 8 || !preg_match('/\d/', $adminPassword)) {
        fwrite(STDERR, "--admin-email needs ADMIN_PASSWORD in the environment: at least 8 characters, with a digit.\n"); exit(2);
    }
}

require __DIR__ . '/../api/config.php';
require __DIR__ . '/../api/services/SqlLoader.php';

$ssl = ffms_db_ssl_options();
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 20,
    ] + $ssl);
} catch (PDOException $e) {
    fwrite(STDERR, 'Could not connect to ' . DB_HOST . ':' . DB_PORT . ' / ' . DB_NAME . ' as ' . DB_USER . ': ' . $e->getMessage() . "\n");
    if (!$ssl) fwrite(STDERR, "(No TLS settings were given. Hosted databases usually require them: set DB_SSL_CA to the provider's CA certificate file.)\n");
    exit(1);
}
$cipher = $ssl ? (string)($pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1] ?? '') : '';
echo 'Connected to ' . DB_HOST . ' / ' . DB_NAME . ' (' . $pdo->query('SELECT VERSION()')->fetchColumn() . ')'
    . ($cipher !== '' ? ", encrypted ($cipher)" : ($ssl ? ', TLS requested but not active' : ', NOT encrypted')) . "\n";

if (!$force) {
    try {
        $n = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($n > 0) { fwrite(STDERR, "The target already has $n user(s); refusing to overwrite. Re-run with --force to wipe it.\n"); exit(1); }
    } catch (PDOException $e) { /* no users table yet: a fresh database */ }
}

SqlLoader::prepare($pdo);

$t0 = microtime(true); $total = 0;
foreach ($files as $f) {
    echo basename($f) . ' ... ';
    try {
        $count = SqlLoader::load($pdo, file_get_contents($f), $slow ? 0 : 300000, function ($done) { echo '.'; });
    } catch (RuntimeException $e) {
        fwrite(STDERR, "\n" . basename($f) . ': ' . $e->getMessage() . "\n"); exit(1);
    }
    $total += $count;
    echo " $count statements\n";
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

if ($setPassword) {
    $pdo->prepare('UPDATE users SET password_hash = ?')->execute([password_hash($password, PASSWORD_BCRYPT)]);
    echo 'Password set on ' . (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() . " accounts.\n";
}
if ($adminEmail !== '') {
    $hash = password_hash($adminPassword, PASSWORD_BCRYPT, ['cost' => 10]);
    $has = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $has->execute([$adminEmail]);
    if ($id = $has->fetchColumn()) {
        $pdo->prepare("UPDATE users SET role = 'admin', active = 1, password_hash = ? WHERE id = ?")->execute([$hash, $id]);
        echo "Administrator $adminEmail already existed: made an active admin with the new password.\n";
    } else {
        $pdo->prepare("INSERT INTO users (name, email, password_hash, role, active) VALUES (?, ?, ?, 'admin', 1)")->execute([$adminName, $adminEmail, $hash]);
        echo "Administrator account created: $adminEmail\n";
    }
}
$tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
printf("Done: %d statements in %.1fs, %d tables, %d accounts, %d farms.\n", $total, microtime(true) - $t0, $tables,
    (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM farms')->fetchColumn());
