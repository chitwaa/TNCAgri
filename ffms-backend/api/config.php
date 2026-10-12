<?php
/**
 * FFMS Global Configuration
 * Set environment variables (e.g. via .env loaded by your server) to override defaults.
 * NEVER commit real credentials to source control.
 */

// Error reporting
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Debug mode exposes internal error details in API responses. Keep OFF outside local dev.
define('APP_DEBUG', filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOLEAN));

// Browser origins allowed to call the API cross-origin (comma-separated env override).
// The bundled frontend is same-origin (localhost), so the defaults are enough for XAMPP.
define('ALLOWED_ORIGINS', array_filter(array_map('trim', explode(',',
    getenv('ALLOWED_ORIGINS') ?: 'http://localhost,http://127.0.0.1,http://localhost:5173'))));

// The farms' own clock. PHP and the database must agree on what "today" is (alerts, expiries, the Autopilot), so the
// database session is set to the same offset in db.php. Zambia is UTC+2 all year (no daylight saving).
$tz = getenv('APP_TIMEZONE') ?: 'Africa/Lusaka';
if (!@date_default_timezone_set($tz)) date_default_timezone_set('Africa/Lusaka');

// App settings
define('APP_NAME', 'Full Farm Management System');
define('APP_VERSION', '1.0.0');

// JWT secret: MUST be overridden via JWT_SECRET environment variable in production.
$jwtSecret = getenv('JWT_SECRET');
if (!$jwtSecret) {
    // No env var: generate a random secret once and persist it next to the API
    // (dot-file, blocked from the web by api/.htaccess). Never derived from a guessable value.
    $secretFile = __DIR__ . '/.jwt_secret';
    if (is_file($secretFile)) {
        $jwtSecret = trim((string)file_get_contents($secretFile));
    }
    if (!$jwtSecret || strlen($jwtSecret) < 32) {
        $jwtSecret = bin2hex(random_bytes(32));
        if (@file_put_contents($secretFile, $jwtSecret, LOCK_EX) === false) {
            // Cannot be saved (read-only install directory, e.g. a container). A fresh random secret on every request
            // would make every token fail on the next request, so use a stable one derived from the database password.
            $dbSecret = getenv('DB_PASS');
            if ($dbSecret !== false && $dbSecret !== '') {
                $jwtSecret = hash('sha256', 'ffms-jwt|' . $dbSecret);
            } else {
                error_log('FFMS: JWT_SECRET is not set and api/.jwt_secret cannot be written; sign-ins will not survive between requests.');
            }
        }
    }
}
define('JWT_SECRET', $jwtSecret);
define('JWT_EXPIRY', 86400 * 7); // 7 days

// ── HTTPS ────────────────────────────────────────────────────────────────────
// FORCE_HTTPS=true  : plain-http requests are redirected to https (API and app pages) and HSTS is sent.
// TRUST_PROXY=true  : the server sits behind a load balancer / reverse proxy that terminates TLS and sends
//                     X-Forwarded-Proto. Only turn this on when that proxy is really there, otherwise a visitor could fake it.
// Set them in the web server environment (SetEnv FORCE_HTTPS true) or the host's control panel.
function ffms_env(string $key) {
    $v = getenv($key);
    if ($v === false || $v === '') $v = $_SERVER[$key] ?? ($_SERVER['REDIRECT_' . $key] ?? false);
    return $v;
}
define('APP_FORCE_HTTPS', filter_var(ffms_env('FORCE_HTTPS') ?: false, FILTER_VALIDATE_BOOLEAN));
define('APP_TRUST_PROXY', filter_var(ffms_env('TRUST_PROXY') ?: false, FILTER_VALIDATE_BOOLEAN));

/** Was this request made over TLS? (Honours X-Forwarded-Proto only when TRUST_PROXY is on.) */
function ffms_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    if (APP_TRUST_PROXY && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return true;
    return false;
}

/**
 * Redirect to https when forced, and send the transport-security headers. Call before any output.
 * $api = true answers with a JSON-friendly 308 (method and body preserved); pages get the same redirect.
 */
function ffms_enforce_https(bool $api = false): void {
    if (APP_FORCE_HTTPS && !ffms_is_https() && PHP_SAPI !== 'cli') {
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 308);
        exit;
    }
    if (ffms_is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: ' . ($api ? 'no-referrer' : 'strict-origin-when-cross-origin'));
    header('X-Frame-Options: ' . ($api ? 'DENY' : 'SAMEORIGIN'));
    if ($api) { header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'"); header('Cache-Control: no-store'); }
}

// Delivery of alerts and password-reset links (see services/MessageService.php)
define('MAIL_FROM', getenv('MAIL_FROM') ?: 'FFMS <noreply@ffms.local>');
define('SMS_WEBHOOK_URL', getenv('SMS_WEBHOOK_URL') ?: '');      // an SMS gateway that accepts {"to","message"}; empty = SMS is recorded but not sent
define('SMS_WEBHOOK_TOKEN', getenv('SMS_WEBHOOK_TOKEN') ?: '');
// On Render the public address is provided as RENDER_EXTERNAL_URL, so password-reset links work without extra setup.
define('APP_FRONTEND_URL', rtrim(getenv('APP_FRONTEND_URL')
    ?: (getenv('RENDER_EXTERNAL_URL') ? rtrim(getenv('RENDER_EXTERNAL_URL'), '/') . '/projects/ffms-frontend' : 'http://localhost/projects/ffms-frontend'), '/'));

// Database settings (MySQL primary source of truth)
define('DB_DRIVER', getenv('DB_DRIVER') ?: 'mysql');
define('DB_HOST',   getenv('DB_HOST')   ?: '127.0.0.1');
define('DB_PORT',   getenv('DB_PORT')   ?: '3306');
define('DB_NAME',   getenv('DB_NAME')   ?: 'ffms');
define('DB_USER',   getenv('DB_USER')   ?: 'root');
define('DB_PASS',   getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_TIMEOUT', max(2, (int)(getenv('DB_TIMEOUT') ?: 2))); // seconds to wait for the server; raise it for a remote database
define('SQLITE_PATH', __DIR__ . '/../database/ffms.sqlite');

/**
 * Extra PDO options for a database reached over TLS. Managed MySQL services (Aiven and most others) refuse a plain connection.
 *   DB_SSL_CA      path to the CA certificate file the provider gives you; the server is then verified (preferred)
 *   DB_SSL_CA_PEM  the same certificate as text, for hosts where a file is awkward (a Render environment variable)
 *   DB_SSL=1       encrypt without a certificate (not verified)
 *   DB_SSL_VERIFY=0  with a certificate: encrypt but skip the check that the certificate matches the host name
 * With none of these set the connection is plain, as it is for XAMPP and for the database built into the container.
 */
function ffms_db_ssl_options(): array {
    if (!defined('PDO::MYSQL_ATTR_SSL_CA')) return [];
    $ca = trim((string)getenv('DB_SSL_CA'));
    $pem = trim(str_replace('\\n', "\n", (string)getenv('DB_SSL_CA_PEM')));       // tolerate a pasted "\n" for line breaks
    if ($ca === '' && $pem !== '') {
        $ca = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ffms-db-ca-' . substr(sha1($pem), 0, 12) . '.pem';
        if (!is_file($ca)) { @file_put_contents($ca, $pem . "\n"); @chmod($ca, 0600); }
    }
    $on = in_array(strtolower((string)getenv('DB_SSL')), ['1', 'true', 'yes', 'on', 'required'], true);
    if ($ca === '' && !$on) return [];
    if ($ca !== '') {
        $verify = !in_array(strtolower((string)getenv('DB_SSL_VERIFY')), ['0', 'false', 'no', 'off'], true);
        return [PDO::MYSQL_ATTR_SSL_CA => $ca, PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => $verify];
    }
    // No certificate: encrypted but unverified. Pointing the client at a certificate FOLDER is what switches TLS on.
    return [PDO::MYSQL_ATTR_SSL_CAPATH => sys_get_temp_dir(), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false];
}

// Region FFMS is deployed in. A farm whose GPS position falls outside it is almost certainly a data-entry
// error (swapped sign, typo), so weather advice is paused for it instead of guessing. Set EXPECTED_REGION=none to disable.
define('EXPECTED_REGION_NAME', getenv('EXPECTED_REGION_NAME') ?: 'Zambia');
define('EXPECTED_REGION_ENABLED', strtolower((string)getenv('EXPECTED_REGION')) !== 'none');
define('EXPECTED_REGION_BBOX', [-18.5, -8.0, 21.5, 34.0]); // lat_min, lat_max, lng_min, lng_max (Zambia with margin)

// OpenWeatherMap API key — set WEATHER_API_KEY env var to enable live weather
define('WEATHER_API_KEY', getenv('WEATHER_API_KEY') ?: '');
?>