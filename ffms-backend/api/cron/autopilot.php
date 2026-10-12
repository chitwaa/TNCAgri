<?php
/**
 * Run one Autopilot pass from the command line. Schedule it to run every hour (or at least every morning):
 *
 *   Windows (XAMPP), once, in a terminal:
 *     schtasks /Create /SC HOURLY /TN "TNC Agri Autopilot" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\projects\ffms-backend\api\cron\autopilot.php"
 *   Linux / macOS (crontab -e):
 *     0 * * * * php /path/to/ffms-backend/api/cron/autopilot.php >> /var/log/tnc-autopilot.log 2>&1
 *   Hosted without a shell: set AUTOPILOT_TOKEN and call GET /api/autopilot/cron?token=... from any free scheduler.
 *
 * Options: --light (skip everyone's alerts and the morning digest)   --farm=ID (only that farm, repeatable)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../services/Autopilot.php';

$light = in_array('--light', $argv, true);
$farms = [];
foreach ($argv as $a) if (preg_match('/^--farm=(\d+)$/', $a, $m)) $farms[] = (int)$m[1];

$r = Autopilot::run('scheduler', null, $light, $farms ?: null);
if (isset($r['skipped'])) { echo date('Y-m-d H:i') . ' ' . $r['skipped'] . "\n"; exit(0); }
echo date('Y-m-d H:i') . " Autopilot pass #{$r['run_id']} in {$r['seconds']} s: {$r['acted']} acted, {$r['prepared']} prepared, {$r['alerted']} alerted.\n";
foreach ($r['farms'] as $f) echo "  {$f['name']}: {$f['acted']} acted, {$f['prepared']} prepared, {$f['alerted']} alerted" . ($f['weather'] ? '' : ' (no usable forecast)') . "\n";
foreach ($r['errors'] as $e) echo "  problem: {$e}\n";
exit($r['errors'] ? 1 : 0);
