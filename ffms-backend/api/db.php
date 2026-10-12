<?php
/**
 * FFMS Database Connection Singleton
 */

require_once __DIR__ . '/config.php';

function getDbConnection(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $driver = DB_DRIVER;

    if ($driver === 'mysql' || $driver === 'auto') {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => DB_TIMEOUT,
                // Same SQL mode on every server. The app was built and tested on MariaDB/XAMPP; a stock MySQL 8 host
                // adds ONLY_FULL_GROUP_BY and NO_ZERO_DATE on top, which would reject queries that work locally.
                // ... and the same clock as PHP (config.php), so NOW() and date() never disagree about the day.
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone='" . (new DateTime())->format('P') . "'"
            ] + ffms_db_ssl_options());   // TLS to a hosted database (config.php); nothing is added for a local one
            return $pdo;
        } catch (PDOException $e) {
            if ($driver === 'mysql') {
                throw new Exception("MySQL Connection failed: " . $e->getMessage());
            }
            // Auto fallback to SQLite
        }
    }

    // SQLite Connection
    $sqliteDir = dirname(SQLITE_PATH);
    if (!is_dir($sqliteDir)) {
        mkdir($sqliteDir, 0777, true);
    }

    $dsn = "sqlite:" . SQLITE_PATH;
    $pdo = new PDO($dsn, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    $pdo->exec("PRAGMA foreign_keys = ON;");
    return $pdo;
}
?>
