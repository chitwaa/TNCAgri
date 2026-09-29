<?php
/**
 * FFMS Database Setup — ONE-TIME installer.
 * Creates all tables and a single admin account with a random password. No demo data.
 * Called by ffms-frontend/setup.php
 *
 * Safety rules (the schema files contain DROP TABLE, so a re-run would wipe data):
 *   - localhost only
 *   - refuses to run if a lock file exists or the users table already has rows
 *   - writes database/.setup_done when finished; delete that file only if you truly want a fresh install
 */
header('Content-Type: text/plain; charset=utf-8');

$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    echo "Forbidden: setup can only run from localhost.";
    exit;
}

$lockFile = __DIR__ . '/.setup_done';
if (is_file($lockFile)) {
    http_response_code(403);
    echo "Setup has already been completed and is locked.\n";
    echo "Delete database/.setup_done only if you intend to reinstall from scratch (this wipes all data).\n";
    exit;
}

require_once __DIR__ . '/../api/config.php';

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    echo "[*] Connected to MySQL database '" . DB_NAME . "'\n";
} catch (PDOException $e) {
    http_response_code(500);
    error_log('FFMS setup connection failed: ' . $e->getMessage());
    echo "[-] MySQL connection failed.\n";
    echo "    Ensure XAMPP MySQL is running and the '" . DB_NAME . "' database exists.\n";
    exit;
}

// Never wipe a database that already has users.
try {
    $existing = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($existing > 0) {
        file_put_contents($lockFile, date('c'));
        http_response_code(403);
        echo "[-] The database already contains {$existing} user(s). Setup refused and is now locked.\n";
        exit;
    }
} catch (PDOException $e) {
    // users table doesn't exist yet — fresh database, carry on.
}

function runSqlFile(PDO $pdo, string $file, bool $stopOnError): int {
    $sql = file_get_contents($file);
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);                 // UTF-8 BOM
    $sql = preg_replace('/^\s*USE\s+`[^`]+`\s*;/im', '', $sql);       // already connected to the right DB
    $count = 0;
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (strlen($stmt) < 5) continue;
        try {
            // query()+closeCursor(): some migration statements (PREPARE/EXECUTE, SELECT) return a result set,
            // and leaving it open makes every following statement fail with error 2014.
            $res = $pdo->query($stmt);
            if ($res) { $res->closeCursor(); }
            $count++;
        } catch (PDOException $e) {
            if ($stopOnError) throw $e;
            error_log('FFMS setup: skipped statement: ' . substr($e->getMessage(), 0, 160));
        }
    }
    return $count;
}

try {
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $count = runSqlFile($pdo, __DIR__ . '/schema_mysql_utf8.sql', false);
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    echo "[+] Schema applied ({$count} statements).\n";
} catch (Exception $e) {
    error_log('FFMS setup schema error: ' . $e->getMessage());
    echo "[-] Schema error — see the PHP error log.\n";
    exit;
}

// Idempotent migrations (v2: phone column, v3: pest treatment + knowledge base, v4: roles/farm teams)
foreach (['migrate_v2.sql', 'migrate_v3_pest_management.sql', 'migrate_v4_rbac.sql', 'migrate_v5_advisor.sql', 'migrate_v6_farm_boundary.sql'] as $migration) {
    $path = __DIR__ . '/' . $migration;
    if (is_file($path)) {
        runSqlFile($pdo, $path, false);
        echo "[+] {$migration} applied.\n";
    }
}

// Ensure phone column exists (safe for existing installs)
try {
    $pdo->exec("ALTER TABLE users ADD COLUMN `phone` varchar(30) DEFAULT NULL");
} catch (PDOException $e) { /* already exists */ }

// First admin account with a random, one-time password
$password = bin2hex(random_bytes(5)) . 'A1!';
$hash     = password_hash($password, PASSWORD_BCRYPT);
$ins      = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, active, created_at) VALUES (?, ?, ?, 'admin', 1, NOW())");
$ins->execute(['System Administrator', 'admin@ffms.local', $hash]);

file_put_contents($lockFile, date('c'));

echo "[+] Admin account created.\n";
echo "    Email:    admin@ffms.local\n";
echo "    Password: {$password}\n";
echo "    Save this now — it is shown only once. Change it after first login.\n";
echo "\n[+] Setup complete and locked. Login at ffms-frontend/login.php\n";
