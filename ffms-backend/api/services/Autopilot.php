<?php
/**
 * The Autopilot: the part of TNC Agri that works when nobody is looking.
 *
 * Every pass (from the scheduler, the "Run now" button, or a page noticing it has not run for a while) it looks at every
 * farm and does one of three things with what it finds:
 *
 *   ACTS      only where acting is safe, reversible and obviously right. Today that is one thing: when heavy rain is
 *             forecast, planned irrigation on that farm is moved to the first day after the rain, and the people who run the
 *             farm are told. Every such move can be undone with one tap.
 *   PREPARES  work for a person to confirm: record today's watering with the volume worked out, raise the purchase order
 *             for stock about to run out (supplier and price from the last order), book the spraying day, plan the sale
 *             of produce that will not keep. These land in "Ready for you" (services/AssistantActions.php).
 *   ALERTS    the right people, by role, in the app and (if they opted in) by email or SMS: storage life running out,
 *             humid days for grain in a dry store, prices above the usual, a cluster of animal deaths, machines due a
 *             service by hours run.
 *
 * Every pass and everything it did is recorded (autopilot_runs, autopilot_events), so the system can always say what it
 * did and why. The rules are the farm's own records plus the forecast; no AI service is involved, so it costs nothing to
 * run and always gives the same answer for the same data.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../scope.php';
require_once __DIR__ . '/../middleware.php';
require_once __DIR__ . '/../advisor_core/Advisor.php';
require_once __DIR__ . '/AssistantActions.php';
require_once __DIR__ . '/MessageService.php';
require_once __DIR__ . '/../controllers/AuditController.php';
require_once __DIR__ . '/../controllers/NotificationController.php';

final class Autopilot {
    public const DEFAULTS = [
        'autopilot_enabled'       => '1',   // master switch
        'autopilot_weather_guard' => '1',   // move irrigation when heavy rain is coming
        'autopilot_rain_mm'       => '8',   // expected rain over today and tomorrow that counts as "heavy enough"
        'autopilot_prepare'       => '1',   // prepare work for people to confirm
        'autopilot_digest'        => '1',   // a morning summary by email/SMS for people who opted in
        'autopilot_every_hours'   => '3',   // how often a page may ask it to catch up
    ];

    /** Days produce keeps in a dry store and a cold store (typical values; the alert says so). */
    private const SHELF = [
        'tomato' => [10, 21], 'cabbage' => [21, 90], 'onion' => [120, 180], 'potato' => [60, 150], 'sweet potato' => [90, 150],
        'rape' => [3, 10], 'carrot' => [14, 120], 'banana' => [7, 21], 'mango' => [7, 21], 'cassava' => [3, 14], 'pepper' => [10, 21],
        'maize' => [270, 365], 'soya' => [270, 365], 'bean' => [240, 365], 'groundnut' => [180, 270], 'wheat' => [300, 365], 'sorghum' => [300, 365],
    ];
    private const GRAINS = ['maize', 'soya', 'bean', 'groundnut', 'wheat', 'sorghum'];

    private PDO $db;
    private ?int $runId = null;
    private array $set;
    private array $tally = ['acted' => 0, 'prepared' => 0, 'alerted' => 0, 'checked' => 0];
    private array $farmsDone = [];

    private function __construct() { $this->db = getDbConnection(); $this->set = self::settings(); }

    // ── Settings and status ──────────────────────────────────────────────────

    public static function settings(): array {
        $s = self::DEFAULTS;
        try { foreach (getDbConnection()->query("SELECT k, v FROM app_settings WHERE k LIKE 'autopilot\\_%'")->fetchAll() as $r) if (array_key_exists($r['k'], $s)) $s[$r['k']] = $r['v']; } catch (Throwable $e) {}
        return $s;
    }

    public static function saveSettings(array $in, int $by): array {
        $db = getDbConnection();
        $up = $db->prepare('INSERT INTO app_settings (k, v, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by)');
        foreach (['enabled', 'weather_guard', 'prepare', 'digest'] as $k) if (array_key_exists($k, $in)) $up->execute(['autopilot_' . $k, !empty($in[$k]) ? '1' : '0', $by]);
        if (array_key_exists('rain_mm', $in)) {
            $v = (float)$in['rain_mm'];
            if ($v < 2 || $v > 100) throw new RuntimeException('The rain threshold must be between 2 and 100 mm.');
            $up->execute(['autopilot_rain_mm', (string)round($v, 1), $by]);
        }
        return self::settings();
    }

    public static function lastRun(): ?array {
        try { $r = getDbConnection()->query("SELECT * FROM autopilot_runs WHERE status <> 'running' OR started_at > NOW() - INTERVAL 10 MINUTE ORDER BY id DESC LIMIT 1")->fetch(); }
        catch (Throwable $e) { return null; }
        if (!$r) return null;
        $r['summary'] = $r['summary'] ? json_decode($r['summary'], true) : null;
        return $r;
    }

    /** Has the Autopilot gone longer than its interval without a pass? (cheap: one query) */
    public static function isDue(): bool {
        $s = self::settings();
        if (!(int)$s['autopilot_enabled']) return false;
        try { $t = getDbConnection()->query("SELECT MAX(started_at) FROM autopilot_runs")->fetchColumn(); } catch (Throwable $e) { return false; }
        return !$t || strtotime($t) < time() - 3600 * max(1, (float)$s['autopilot_every_hours']);
    }

    // ── Running ──────────────────────────────────────────────────────────────

    /**
     * One pass. $trigger: scheduler | manual | page. $light skips the per-person work (alerts for everyone, the morning
     * digest), which is what a page-triggered catch-up does. $farmIds limits the farm checks (an owner's "Run now").
     */
    public static function run(string $trigger = 'scheduler', ?int $by = null, bool $light = false, ?array $farmIds = null): array {
        $ap = new self();
        if (!(int)$ap->set['autopilot_enabled'] && $trigger !== 'manual') return ['skipped' => 'The Autopilot is switched off.'];
        $db = $ap->db;
        try { if ((int)$db->query("SELECT GET_LOCK('ffms_autopilot', 0)")->fetchColumn() !== 1) return ['skipped' => 'The Autopilot is already running.']; } catch (Throwable $e) {}
        @set_time_limit(300);
        $started = microtime(true);
        $db->prepare('INSERT INTO autopilot_runs (trigger_kind, triggered_by) VALUES (?, ?)')->execute([$trigger, $by]);
        $ap->runId = (int)$db->lastInsertId();
        $errors = [];
        try {
            AssistantActions::expireOld();
            $sql = 'SELECT id, name, latitude, longitude, owner_id FROM farms' . ($farmIds !== null ? ' WHERE id IN (' . (implode(',', array_map('intval', $farmIds)) ?: '0') . ')' : '') . ' ORDER BY id';
            foreach ($db->query($sql)->fetchAll() as $farm) {
                try { $ap->farm($farm); }
                catch (Throwable $e) { $errors[] = $farm['name'] . ': ' . $e->getMessage(); error_log('Autopilot farm ' . $farm['id'] . ': ' . $e->getMessage()); }
            }
            if (!$light) {
                try { $ap->alertsForEveryone(); } catch (Throwable $e) { $errors[] = 'alerts: ' . $e->getMessage(); }
                if ((int)$ap->set['autopilot_digest']) { try { $ap->digests(); } catch (Throwable $e) { $errors[] = 'digest: ' . $e->getMessage(); } }
            }
            try { $ap->anchorAudit(); } catch (Throwable $e) { $errors[] = 'audit: ' . $e->getMessage(); }
        } finally {
            $summary = $ap->tally + ['farms' => $ap->farmsDone, 'seconds' => round(microtime(true) - $started, 1), 'errors' => $errors, 'light' => $light];
            $db->prepare("UPDATE autopilot_runs SET finished_at = NOW(), status = ?, summary = ? WHERE id = ?")->execute([$errors ? 'partial' : 'done', json_encode($summary), $ap->runId]);
            Middleware::logAudit($by, 'AUTOPILOT_RUN', $ap->runId, "Autopilot pass ({$trigger}): {$ap->tally['acted']} acted, {$ap->tally['prepared']} prepared, {$ap->tally['alerted']} alerted" . ($errors ? ', ' . count($errors) . ' problem(s)' : ''));
            try { $db->query("SELECT RELEASE_LOCK('ffms_autopilot')"); } catch (Throwable $e) {}
        }
        return ['run_id' => $ap->runId] + $summary;
    }

    /** All checks for one farm. */
    private function farm(array $farm): void {
        $ctx = Advisor::buildContext($this->db, $farm, 'en');
        $recs = AdvisorRules::evaluate($ctx);
        $weatherOk = ($ctx['weather']['available'] ?? false) && !array_filter($recs, function ($r) { return $r['rule'] === 'data.odd_location'; });
        $before = $this->tally;
        if ($weatherOk && (int)$this->set['autopilot_weather_guard']) $this->weatherGuard($farm, $ctx);
        if ((int)$this->set['autopilot_prepare']) $this->fromAdvice($farm, $ctx, $recs);
        $this->storageWatch($farm, $weatherOk ? $ctx : null);
        $this->marketWatch($farm);
        $this->livestockWatch($farm);
        $this->machineryWatch($farm);
        $this->farmsDone[] = ['id' => (int)$farm['id'], 'name' => $farm['name'], 'weather' => (bool)$weatherOk,
            'acted' => $this->tally['acted'] - $before['acted'], 'prepared' => $this->tally['prepared'] - $before['prepared'], 'alerted' => $this->tally['alerted'] - $before['alerted']];
    }

    // ── Recording what was done ──────────────────────────────────────────────

    private function seen(string $key): bool {
        $st = $this->db->prepare('SELECT 1 FROM autopilot_events WHERE dedupe_key = ? LIMIT 1');
        $st->execute([$key]);
        return (bool)$st->fetchColumn();
    }

    private function event(?int $farmId, string $job, string $kind, string $title, ?string $detail = null, ?string $refType = null, ?int $refId = null, ?array $payload = null, ?string $key = null): int {
        $this->db->prepare('INSERT INTO autopilot_events (run_id, farm_id, job, kind, title, detail, ref_type, ref_id, payload, dedupe_key) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->runId, $farmId, $job, $kind, mb_substr($title, 0, 220), $detail, $refType, $refId, $payload ? json_encode($payload) : null, $key]);
        if (isset($this->tally[$kind])) $this->tally[$kind]++;
        return (int)$this->db->lastInsertId();
    }

    /**
     * Tell the people of a farm in these roles, once per day per message. Urgent news (watering moved, a possible
     * outbreak) is also emailed/texted at once to those who opted in; the rest waits for the morning summary.
     */
    private function notify(int $farmId, string $type, string $message, array $roles, bool $urgent = false): int {
        $in = implode(',', array_fill(0, count($roles), '?'));
        $st = $this->db->prepare("SELECT DISTINCT u.id FROM users u WHERE u.active = 1 AND u.role IN ({$in})
            AND (u.id = (SELECT owner_id FROM farms WHERE id = ?) OR u.id IN (SELECT user_id FROM farm_members WHERE farm_id = ?) OR u.role = 'admin')");
        $st->execute(array_merge($roles, [$farmId, $farmId]));
        $message = mb_substr($message, 0, 255);
        $dup = $this->db->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND message = ? AND created_at >= CURDATE()');
        $ins = $this->db->prepare('INSERT INTO notifications (user_id, type, message, read_flag, created_at) VALUES (?, ?, ?, 0, NOW())');
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $dup->execute([$uid, $message]);
            if ($dup->fetchColumn()) continue;
            $ins->execute([(int)$uid, $type, $message]);
            if ($urgent && MessageService::optedIn((int)$uid)) MessageService::forUser((int)$uid, 'TNC Agri: ' . ucfirst($type), $message);
            $n++;
        }
        return $n;
    }

    private function prepare(int $farmId, string $job, string $action, string $title, array $lines, array $args, string $reason, string $key, string $expires): ?int {
        if (AssistantActions::exists($key)) return null;
        $id = AssistantActions::store(['farm_id' => $farmId, 'source' => 'autopilot', 'dedupe_key' => $key, 'action' => $action, 'title' => $title,
                                       'lines' => $lines, 'args' => $args, 'reason' => $reason, 'expires_at' => $expires]);
        $this->event($farmId, $job, 'prepared', $title, $reason, 'prepared_action', $id, null, 'ev|' . $key);
        return $id;
    }

    // ── 1. Weather guard: heavy rain coming, move the watering ───────────────

    private function weatherGuard(array $farm, array $ctx): void {
        $farmId = (int)$farm['id'];
        $today = $ctx['today'];
        $future = array_values(array_filter($ctx['weather']['daily'] ?? [], function ($d) use ($today) { return $d['date'] >= $today; }));
        if (count($future) < 2) return;
        $expected = 0.0;
        foreach (array_slice($future, 0, 2) as $d) $expected += (float)$d['rain_mm'] * (($d['rain_prob'] === null ? 50.0 : (float)$d['rain_prob']) / 100);
        $threshold = (float)$this->set['autopilot_rain_mm'];
        if ($expected < $threshold) return;

        // The rain window, and the first day after it that is not itself wet
        $wetDays = [];
        foreach (array_slice($future, 0, 3) as $d) if ((float)$d['rain_mm'] >= 2) $wetDays[] = $d['date'];
        $lastWet = $wetDays ? max($wetDays) : $future[1]['date'];
        $resume = date('Y-m-d', strtotime($lastWet . ' +1 day'));
        $rainText = AssistantActions::num(round($expected, 1)) . ' mm of rain';
        $peak = array_reduce(array_slice($future, 0, 2), function ($m, $d) { return (float)$d['rain_mm'] > (float)($m['rain_mm'] ?? -1) ? $d : $m; }, []);

        // Planned watering in the window. Today's is only moved before 10:00, in case it has already been done.
        $from = (int)date('G') < 10 ? $today : date('Y-m-d', strtotime($today . ' +1 day'));
        $st = $this->db->prepare("SELECT s.id, s.scheduled_date, s.water_used_liters, i.type AS system_type, f.name AS field_name
            FROM irrigation_schedules s JOIN irrigation_systems i ON i.id = s.system_id JOIN fields f ON f.id = i.field_id
            WHERE f.farm_id = ? AND s.scheduled_date BETWEEN ? AND ? ORDER BY s.scheduled_date, s.id");
        $st->execute([$farmId, $from, $lastWet]);
        $moved = [];
        foreach ($st->fetchAll() as $s) {
            $key = 'rain-guard|' . $s['id'] . '|' . $s['scheduled_date'];
            if ($this->seen($key)) continue;
            $note = 'Moved by the Autopilot: ' . $rainText . ' expected by ' . date('j M', strtotime($lastWet));
            $this->db->prepare('UPDATE irrigation_schedules SET postponed_from = COALESCE(postponed_from, scheduled_date), scheduled_date = ?, auto_note = ? WHERE id = ?')
                ->execute([$resume, mb_substr($note, 0, 255), $s['id']]);
            $this->event($farmId, 'weather_guard', 'acted',
                'Watering on ' . $s['field_name'] . ' moved from ' . date('j M', strtotime($s['scheduled_date'])) . ' to ' . date('j M', strtotime($resume)),
                $rainText . ' is expected over today and tomorrow (heaviest ' . AssistantActions::num((float)($peak['rain_mm'] ?? 0)) . ' mm on ' . date('D j M', strtotime($peak['date'] ?? $today)) . ', ' . (int)($peak['rain_prob'] ?? 0) . '% chance). The threshold is ' . AssistantActions::num($threshold) . ' mm. Watering into wet soil wastes water and pumping cost and can waterlog the roots.',
                'irrigation_schedule', (int)$s['id'], ['from' => $s['scheduled_date'], 'to' => $resume], $key);
            Middleware::logAudit(null, 'AUTOPILOT_ACT', (int)$s['id'], "Irrigation schedule {$s['id']} on {$s['field_name']} moved {$s['scheduled_date']} -> {$resume} (rain guard, {$rainText})");
            $moved[] = $s['field_name'] . ' (' . date('j M', strtotime($s['scheduled_date'])) . ')';
        }
        if ($moved) {
            $msg = 'Rain guard at ' . $farm['name'] . ': ' . $rainText . ' is forecast, so watering on ' . implode(', ', $moved) . ' was moved to ' . date('j M', strtotime($resume)) . '. Undo it on the Autopilot page if needed.';
            $this->notify($farmId, 'irrigation', $msg, ['farm_owner', 'manager', 'agronomist'], true);
            $this->tally['alerted']++;
        } else {
            $key = 'rain-ahead|' . $farmId . '|' . $today;
            if (!$this->seen($key)) $this->event($farmId, 'weather_guard', 'checked', 'Heavy rain ahead (' . $rainText . '): no planned watering needed moving', 'Irrigation planned for the next two days would have been moved automatically.', null, null, null, $key);
        }
    }

    // ── 2. From advice to prepared work ──────────────────────────────────────

    private function fromAdvice(array $farm, array $ctx, array $recs): void {
        $farmId = (int)$farm['id'];
        $today = $ctx['today'];
        $endToday = $today . ' 23:59:59';
        $rendered = [];
        foreach (AdvisorRender::all($recs, 'en') as $r) $rendered[$r['id']] = $r;

        foreach ($recs as $rec) {
            $r = $rendered[$rec['id']];
            $why = implode(' ', array_slice($r['why'], 0, 3));
            $entity = explode(':', $rec['id'])[1] ?? '';
            switch ($rec['rule']) {
                case 'irrigation.now':
                    $fieldId = (int)$rec['field_id'];
                    $sys = $this->db->prepare("SELECT id, type FROM irrigation_systems WHERE field_id = ? AND status = 'active' ORDER BY id LIMIT 1");
                    $sys->execute([$fieldId]);
                    $system = $sys->fetch();
                    if (!$system) break;
                    $litres = (int)$rec['params']['litres'];
                    $vol = self::volume($litres);
                    $this->prepare($farmId, 'advice', 'irrigation', 'Water ' . $rec['field_name'] . ' today: ' . $vol,
                        [$r['body'], $vol . ' (' . AssistantActions::num((float)$rec['params']['apply_mm']) . ' mm over the field) through the ' . $system['type'] . ' system', 'Confirm once it is watered, or to put it on today\'s schedule.'],
                        ['system_id' => (int)$system['id'], 'scheduled_date' => $today, 'water_used_liters' => $litres, 'field_name' => $rec['field_name'],
                         '_editable' => ['water_used_liters' => ['type' => 'number', 'label' => 'Litres applied', 'min' => 1, 'max' => 100000000]]],
                        $why, 'irr-now|' . $fieldId . '|' . $today, $endToday);
                    break;

                case 'spray.window':
                case 'spray.hold':
                    $ok = null;
                    foreach (($ctx['weather']['daily'] ?? []) as $d) {
                        if ($d['date'] < $today || $d['date'] > date('Y-m-d', strtotime($today . ' +3 days'))) continue;
                        if ((float)$d['rain_mm'] < 1 && (float)($d['rain_prob'] ?? 0) < 40 && (float)$d['wind_kmh'] < 20) { $ok = $d; break; }
                    }
                    if (!$ok) break;
                    $names = (string)$rec['params']['names'];
                    $dup = $this->db->prepare("SELECT 1 FROM reminders WHERE farm_id = ? AND type = 'spray' AND status = 'open' AND due_date BETWEEN ? AND ?");
                    $dup->execute([$farmId, $today, date('Y-m-d', strtotime($today . ' +3 days'))]);
                    if ($dup->fetchColumn()) break;
                    $this->prepare($farmId, 'advice', 'reminder', 'Book the spray for ' . AssistantActions::nice($ok['date']),
                        ['Spray against ' . $names, 'Best day: ' . AssistantActions::nice($ok['date']) . ' (' . AssistantActions::num((float)$ok['rain_mm']) . ' mm rain, ' . (int)($ok['rain_prob'] ?? 0) . '% chance, wind ' . round((float)$ok['wind_kmh']) . ' km/h)', 'Goes on the calendar as a spraying reminder'],
                        ['farm_id' => $farmId, 'type' => 'spray', 'title' => mb_substr('Spray: ' . $names, 0, 150), 'due_date' => $ok['date']],
                        'Open reports: ' . $names . '. A spray needs a dry, calm day so it is not washed off or carried off target.', 'spray|' . $farmId . '|' . $ok['date'], $ok['date'] . ' 23:59:59');
                    break;

                case 'stock.runout':
                    $itemId = (int)preg_replace('/\D/', '', $entity);
                    $p = $rec['params'];
                    $orderQty = max(1, (float)$p['order_qty']);
                    $week = date('o-W');
                    $lp = AssistantActions::lastPrice($farmId, (string)$p['item']);
                    $reason = 'At the recent rate of ' . AssistantActions::num((float)$p['rate']) . ' ' . $p['unit'] . ' a day, ' . AssistantActions::num((float)$p['qty']) . ' ' . $p['unit'] . ' lasts about ' . (int)$p['days'] . ' days. The order tops it up to 30 days of use.';
                    if ($lp) {
                        $sup = $this->db->prepare('SELECT name FROM suppliers WHERE id = ?'); $sup->execute([$lp[1]]);
                        $supName = (string)$sup->fetchColumn();
                        $this->prepare($farmId, 'advice', 'purchase_order', 'Order ' . AssistantActions::num($orderQty) . ' ' . $p['unit'] . ' of ' . $p['item'],
                            [$p['item'] . ' runs out in about ' . (int)$p['days'] . ' days', 'Order ' . AssistantActions::num($orderQty) . ' ' . $p['unit'] . ' from ' . $supName . ' at K ' . number_format($lp[0], 2) . ' (the last price paid) = K ' . number_format($orderQty * $lp[0], 2), 'The order is raised as pending; nothing is paid until it is marked paid'],
                            ['supplier_id' => $lp[1], 'item_description' => $p['item'], 'quantity' => $orderQty, 'unit_cost' => $lp[0], 'order_date' => $today, 'supplier_name' => $supName,
                             '_editable' => ['quantity' => ['type' => 'number', 'label' => 'Quantity (' . $p['unit'] . ')', 'min' => 0, 'max' => 1000000]]],
                            $reason, 'stock|' . $itemId . '|' . $week, date('Y-m-d 23:59:59', strtotime('+3 days')));
                    } else {
                        $this->prepare($farmId, 'advice', 'reminder', 'Order ' . $p['item'] . ' this week',
                            [$p['item'] . ' runs out in about ' . (int)$p['days'] . ' days', 'About ' . AssistantActions::num($orderQty) . ' ' . $p['unit'] . ' covers the next 30 days', 'No earlier order to copy a supplier and price from, so this goes on the calendar'],
                            ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Order ' . AssistantActions::num($orderQty) . ' ' . $p['unit'] . ' of ' . $p['item'], 0, 150), 'due_date' => $today],
                            $reason, 'stock|' . $itemId . '|' . $week, date('Y-m-d 23:59:59', strtotime('+3 days')));
                    }
                    break;

                case 'disease.high':
                    $key = 'disease|' . $farmId . '|' . date('Y-m-d', strtotime('monday this week'));
                    $this->prepare($farmId, 'advice', 'reminder', 'Scout for disease tomorrow',
                        [$r['title'], 'A scouting walk tomorrow catches it while it is still cheap to control', 'Goes on the calendar'],
                        ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Scout: ' . $r['title'], 0, 150), 'due_date' => date('Y-m-d', strtotime($today . ' +1 day'))],
                        $why, $key, date('Y-m-d 23:59:59', strtotime('+2 days')));
                    break;

                case 'harvest.storage_short':
                    $cropId = (int)preg_replace('/\D/', '', $entity);
                    $p = $rec['params'];
                    $due = date('Y-m-d', max(strtotime($today), strtotime($p['date'] . ' -10 days')));
                    $this->prepare($farmId, 'advice', 'reminder', 'Make room for the ' . $p['crop'] . ' harvest',
                        ['About ' . number_format((float)$p['kg']) . ' kg of ' . $p['crop'] . ' is expected around ' . AssistantActions::nice($p['date']), 'Only ' . number_format((float)$p['free']) . ' kg of storage is free', 'Reminder to sell, move or hire storage by ' . AssistantActions::nice($due)],
                        ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Arrange storage or sale for ' . $p['crop'] . ' (' . number_format((float)$p['kg']) . ' kg due ' . date('j M', strtotime($p['date'])) . ')', 0, 150), 'due_date' => $due, 'crop_id' => $cropId],
                        $why, 'storage-short|' . $cropId . '|' . $p['date'], date('Y-m-d 23:59:59', strtotime($p['date'])));
                    break;
            }
        }
    }

    /** Litres as people say them: cubic metres once it gets large. */
    public static function volume(float $litres): string {
        return $litres >= 100000 ? number_format($litres / 1000) . ' m³ (' . AssistantActions::num(round($litres / 1e6, 2)) . ' million L)' : number_format($litres) . ' L';
    }

    // ── 3. Storage: how long produce has been kept, and the weather around it ─

    private function shelf(string $crop): ?array {
        $c = strtolower($crop);
        foreach (self::SHELF as $k => $v) if (strpos($c, $k) !== false) return [$k, $v];
        return null;
    }

    private function storageWatch(array $farm, ?array $ctx): void {
        $farmId = (int)$farm['id'];
        // One line per store and crop: the oldest batch decides how urgent it is, the quantity is all of that crop there
        $st = $this->db->prepare("SELECT MIN(ws.id) AS id, SUM(ws.quantity_kg) AS quantity_kg, MIN(ws.date_in) AS date_in, COUNT(*) AS batches,
                w.id AS wid, w.name AS store, w.type, c.crop_name, MIN(c.id) AS crop_id, DATEDIFF(CURDATE(), MIN(ws.date_in)) AS days
            FROM warehouse_stock ws JOIN warehouses w ON w.id = ws.warehouse_id JOIN harvests h ON h.id = ws.harvest_id JOIN crops c ON c.id = h.crop_id
            WHERE w.farm_id = ? AND ws.date_out IS NULL AND ws.quantity_kg > 0
            GROUP BY w.id, w.name, w.type, c.crop_name");
        $st->execute([$farmId]);
        $rows = $st->fetchAll();
        $cold = $this->db->prepare("SELECT name, capacity_kg - COALESCE((SELECT SUM(quantity_kg) FROM warehouse_stock s WHERE s.warehouse_id = w.id AND s.date_out IS NULL), 0) AS free FROM warehouses w WHERE farm_id = ? AND type = 'cold' ORDER BY free DESC LIMIT 1");
        $cold->execute([$farmId]);
        $coldStore = $cold->fetch();
        $grainStores = [];
        foreach ($rows as $r) {
            $sh = $this->shelf($r['crop_name']);
            if (!$sh) continue;
            [$kind, [$dry, $coldDays]] = $sh;
            if (in_array($kind, self::GRAINS, true) && $r['type'] === 'dry') $grainStores[$r['wid']] = $r['store'];
            $life = $r['type'] === 'cold' ? $coldDays : $dry;
            $pct = (int)$r['days'] / $life;
            if ($pct < 0.75) continue;
            $level = $pct >= 1 ? 'over' : 'near';
            $key = 'shelf|' . $r['wid'] . '|' . strtolower($r['crop_name']) . '|' . $r['date_in'] . '|' . $level;
            if ($this->seen($key)) continue;
            $left = $life - (int)$r['days'];
            $kg = number_format((float)$r['quantity_kg']);
            $batches = (int)$r['batches'] > 1 ? ' (' . (int)$r['batches'] . ' batches)' : '';
            $msg = $level === 'over'
                ? "Spoilage risk: {$kg} kg of {$r['crop_name']} in {$r['store']}{$batches}, the oldest kept {$r['days']} days, past the usual {$life} days in a {$r['type']} store. Check it and sell or use it first."
                : "Sell soon: {$kg} kg of {$r['crop_name']} in {$r['store']}{$batches} has about {$left} days of storage life left ({$r['days']} of {$life} days).";
            $moveTip = ($r['type'] === 'dry' && $coldStore && (float)$coldStore['free'] >= (float)$r['quantity_kg'] && $coldDays > $dry) ? " Moving it to {$coldStore['name']} would give it about " . ($coldDays - (int)$r['days']) . ' more days.' : '';
            $this->event($farmId, 'storage', 'alerted', $msg, 'Typical storage life for ' . $kind . ': ' . $dry . ' days in a dry store, ' . $coldDays . ' in a cold store. Your store conditions may differ.' . $moveTip, 'warehouse_stock', (int)$r['id'], null, $key);
            $this->notify($farmId, 'storage', $msg . $moveTip, ['farm_owner', 'manager']);
            if ((int)$this->set['autopilot_prepare']) {
                $this->prepare($farmId, 'storage', 'reminder', 'Sell or move ' . $r['crop_name'] . ' from ' . $r['store'],
                    [$kg . ' kg in ' . $r['store'] . ' for ' . $r['days'] . ' days (typical life ' . $life . ' days)', $moveTip !== '' ? trim($moveTip) : 'Plan the sale before quality drops', 'Reminder for ' . AssistantActions::nice(date('Y-m-d'))],
                    ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Sell or move ' . $kg . ' kg ' . $r['crop_name'] . ' (' . $r['store'] . ')', 0, 150), 'due_date' => date('Y-m-d'), 'crop_id' => (int)$r['crop_id']],
                    $msg, 'shelf-act|' . $r['wid'] . '|' . strtolower($r['crop_name']) . '|' . $r['date_in'] . '|' . $level, date('Y-m-d 23:59:59', strtotime('+3 days')));
            }
        }
        // Humid days ahead for grain in a dry store: moulds and weevils
        if ($ctx && $grainStores) {
            $today = $ctx['today'];
            $next = array_slice(array_values(array_filter($ctx['weather']['daily'] ?? [], function ($d) use ($today) { return $d['date'] >= $today; })), 0, 3);
            $rh = array_filter(array_map(function ($d) { return $d['rh_mean'] ?? $d['humidity'] ?? null; }, $next), function ($v) { return $v !== null; });
            $avg = $rh ? array_sum($rh) / count($rh) : null;
            if ($avg !== null && $avg >= 75) {
                foreach ($grainStores as $wid => $name) {
                    $key = 'humid|' . $wid . '|' . date('Y-m-d', strtotime('monday this week'));
                    if ($this->seen($key)) continue;
                    $msg = "Humid days ahead at {$farm['name']} (about " . round($avg) . "% humidity): air {$name} on dry afternoons and check grain moisture (keep it under about 13%).";
                    $this->event($farmId, 'storage', 'alerted', $msg, 'Grain kept in humid air picks up moisture, which lets moulds and weevils take hold.', 'warehouse', (int)$wid, null, $key);
                    $this->notify($farmId, 'storage', $msg, ['farm_owner', 'manager']);
                }
            }
        }
    }

    // ── 4. Market: is now a good time to sell what is in store? ──────────────

    private function marketWatch(array $farm): void {
        $farmId = (int)$farm['id'];
        $st = $this->db->prepare("SELECT c.crop_name, SUM(ws.quantity_kg) AS kg FROM warehouse_stock ws JOIN warehouses w ON w.id = ws.warehouse_id JOIN harvests h ON h.id = ws.harvest_id JOIN crops c ON c.id = h.crop_id
            WHERE w.farm_id = ? AND ws.date_out IS NULL GROUP BY c.crop_name HAVING kg > 0");
        $st->execute([$farmId]);
        foreach ($st->fetchAll() as $s) {
            $p = $this->db->prepare("SELECT AVG(price_per_kg) AS avg, COUNT(*) AS n FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) AND price_date >= CURDATE() - INTERVAL 120 DAY");
            $p->execute([$farmId, $s['crop_name']]);
            $base = $p->fetch();
            if ((int)$base['n'] < 3 || (float)$base['avg'] <= 0) continue;
            $l = $this->db->prepare("SELECT mp.price_per_kg, mp.price_date, d.name AS market, COALESCE(d.transport_cost_per_kg, 0) AS transport FROM market_prices mp LEFT JOIN market_destinations d ON d.id = mp.destination_id
                WHERE mp.farm_id = ? AND LOWER(mp.crop_name) = LOWER(?) AND mp.price_date >= CURDATE() - INTERVAL 14 DAY ORDER BY (mp.price_per_kg - COALESCE(d.transport_cost_per_kg, 0)) DESC LIMIT 1");
            $l->execute([$farmId, $s['crop_name']]);
            $best = $l->fetch();
            if (!$best) continue;
            $net = (float)$best['price_per_kg'] - (float)$best['transport'];
            $gain = ($net / (float)$base['avg'] - 1) * 100;
            if ($gain < 10) continue;
            $key = 'market|' . $farmId . '|' . strtolower($s['crop_name']) . '|' . date('o-W');
            if ($this->seen($key)) continue;
            $kg = (float)$s['kg'];
            $msg = "Good time to sell {$s['crop_name']}: " . ($best['market'] ? $best['market'] : 'a recorded market') . ' paid K ' . number_format((float)$best['price_per_kg'], 2) . '/kg on ' . date('j M', strtotime($best['price_date']))
                 . ((float)$best['transport'] > 0 ? ' (K ' . number_format($net, 2) . ' after transport)' : '') . ', ' . round($gain) . '% above your 4-month average of K ' . number_format((float)$base['avg'], 2) . '. You have ' . number_format($kg) . ' kg in store, worth about K ' . number_format($kg * $net) . ' at that price.';
            $this->event($farmId, 'market', 'alerted', $msg, 'Based on ' . (int)$base['n'] . ' prices you recorded in the last 120 days. Prices recorded by hand; check the market before committing.', null, null, null, $key);
            $this->notify($farmId, 'market', $msg, ['farm_owner', 'manager', 'accountant']);
            if ((int)$this->set['autopilot_prepare']) {
                $this->prepare($farmId, 'market', 'reminder', 'Arrange a sale of ' . $s['crop_name'],
                    [number_format($kg) . ' kg of ' . $s['crop_name'] . ' in store', 'Best recent price: K ' . number_format($net, 2) . '/kg' . ($best['market'] ? ' at ' . $best['market'] : '') . ' (' . round($gain) . '% above your average)', 'Reminder today to call buyers'],
                    ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Sell ' . $s['crop_name'] . ' while the price is up' . ($best['market'] ? ' (' . $best['market'] . ')' : ''), 0, 150), 'due_date' => date('Y-m-d')],
                    $msg, 'market-act|' . $farmId . '|' . strtolower($s['crop_name']) . '|' . date('o-W'), date('Y-m-d 23:59:59', strtotime('+4 days')));
            }
        }
    }

    // ── 5. Livestock: deaths that come in clusters ───────────────────────────

    private function livestockWatch(array $farm): void {
        $farmId = (int)$farm['id'];
        $st = $this->db->prepare("SELECT a.species, e.event_date, COALESCE(e.cause, 'unknown') AS cause FROM animal_events e JOIN animals a ON a.id = e.animal_id
            WHERE a.farm_id = ? AND e.event_type = 'death' AND e.event_date >= CURDATE() - INTERVAL 14 DAY ORDER BY e.event_date");
        $st->execute([$farmId]);
        $by = [];
        foreach ($st->fetchAll() as $r) $by[$r['species']][] = $r;
        foreach ($by as $species => $deaths) {
            if (count($deaths) < 3) continue;
            $last = end($deaths)['event_date'];
            if (strtotime($last) < strtotime('-3 days')) continue;
            $key = 'deaths|' . $farmId . '|' . strtolower($species) . '|' . $deaths[0]['event_date'];
            if ($this->seen($key)) continue;
            $causes = array_count_values(array_column($deaths, 'cause')); arsort($causes);
            $msg = 'Possible outbreak at ' . $farm['name'] . ': ' . count($deaths) . ' ' . $species . ' died in the last 14 days (most recent ' . date('j M', strtotime($last)) . ', main cause recorded: ' . array_key_first($causes) . '). Isolate sick animals and call the vet.';
            $this->event($farmId, 'livestock', 'alerted', $msg, 'Three or more deaths of one species within two weeks is worth a vet\'s visit even when each looked unrelated.', null, null, null, $key);
            $this->notify($farmId, 'livestock', $msg, ['farm_owner', 'manager', 'agronomist'], true);
        }
    }

    // ── 6. Machinery: servicing by hours run ─────────────────────────────────

    private function machineryWatch(array $farm): void {
        $farmId = (int)$farm['id'];
        $st = $this->db->prepare("SELECT e.id, e.name, e.service_interval_hours,
                (SELECT MAX(m.date) FROM equipment_maintenance m WHERE m.equipment_id = e.id) AS last_service,
                (SELECT COALESCE(SUM(u.hours_used), 0) FROM equipment_usage_logs u WHERE u.equipment_id = e.id AND u.date > COALESCE((SELECT MAX(m.date) FROM equipment_maintenance m WHERE m.equipment_id = e.id), '1000-01-01')) AS hours
            FROM equipment e WHERE e.farm_id = ? AND e.service_interval_hours > 0");
        $st->execute([$farmId]);
        foreach ($st->fetchAll() as $e) {
            $iv = (float)$e['service_interval_hours']; $h = (float)$e['hours'];
            if ($h < 0.9 * $iv) continue;
            $due = $h >= $iv;
            $key = 'service|' . $e['id'] . '|' . ($e['last_service'] ?: 'never') . '|' . ($due ? 'due' : 'soon');
            if ($this->seen($key)) continue;
            $msg = ($due ? 'Service due: ' : 'Service soon: ') . $e['name'] . ' has run ' . round($h) . ' h since ' . ($e['last_service'] ? 'its last service on ' . date('j M Y', strtotime($e['last_service'])) : 'it was registered') . ' (interval ' . round($iv) . ' h).';
            $this->event($farmId, 'machinery', 'alerted', $msg, 'Servicing by hours run catches wear that calendar dates miss on busy machines.', 'equipment', (int)$e['id'], null, $key);
            $this->notify($farmId, 'maintenance', $msg, ['farm_owner', 'manager']);
            if ((int)$this->set['autopilot_prepare']) {
                $this->prepare($farmId, 'machinery', 'reminder', 'Book a service for ' . $e['name'],
                    [round($h) . ' of ' . round($iv) . ' hours since the last service', 'Goes on the calendar for ' . AssistantActions::nice(date('Y-m-d', strtotime($due ? 'today' : '+3 days')))],
                    ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Service ' . $e['name'] . ' (' . round($h) . ' h run)', 0, 150), 'due_date' => date('Y-m-d', strtotime($due ? 'today' : '+3 days'))],
                    $msg, 'service-act|' . $e['id'] . '|' . ($e['last_service'] ?: 'never'), date('Y-m-d 23:59:59', strtotime('+7 days')));
            }
        }
    }

    // ── Everyone's alerts, the morning digest, the audit anchor ──────────────

    /** Build each active person's alerts now, so email and SMS go out even if nobody opens the app today. */
    private function alertsForEveryone(): void {
        $users = $this->db->query('SELECT id, role FROM users WHERE active = 1')->fetchAll();
        $nc = new NotificationController();
        foreach ($users as $u) {
            try { $nc->generateSystemAlerts(['id' => (int)$u['id'], 'role' => $u['role']]); } catch (Throwable $e) { error_log('Autopilot alerts for ' . $u['id'] . ': ' . $e->getMessage()); }
        }
    }

    /** Once a day, a short summary for each person who asked for email or SMS alerts: what is waiting and what happened. */
    private function digests(): void {
        $users = $this->db->query('SELECT id, name, role FROM users WHERE active = 1 AND (notify_email = 1 OR notify_sms = 1)')->fetchAll();
        foreach ($users as $u) {
            $key = 'digest|' . $u['id'] . '|' . date('Y-m-d');
            if ($this->seen($key)) continue;
            $user = ['id' => (int)$u['id'], 'role' => $u['role']];
            $ready = AssistantActions::inbox($user, null, 10);
            $farms = Scope::farmIds($user);
            $sc = $farms === null ? '1=1' : ($farms ? 'farm_id IN (' . implode(',', $farms) . ')' : '1=0');
            $done = $this->db->query("SELECT title FROM autopilot_events WHERE kind = 'acted' AND undone_at IS NULL AND created_at >= NOW() - INTERVAL 1 DAY AND {$sc} ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
            $unread = (int)$this->db->query('SELECT COUNT(*) FROM notifications WHERE read_flag = 0 AND user_id = ' . (int)$u['id'])->fetchColumn();
            if (!$ready && !$done && !$unread) continue;
            $first = explode(' ', trim($u['name']))[0];
            $lines = ["Good morning {$first}. Here is your TNC Agri summary for " . date('l j F') . '.'];
            if ($ready) { $lines[] = ''; $lines[] = count($ready) . ' thing' . (count($ready) === 1 ? ' is' : 's are') . ' ready for you to confirm:'; foreach (array_slice($ready, 0, 5) as $g) $lines[] = '- ' . $g['cards'][0]['title'] . (count($g['cards']) > 1 ? ' (+' . (count($g['cards']) - 1) . ' more steps)' : ''); }
            if ($done) { $lines[] = ''; $lines[] = 'Done for you automatically:'; foreach ($done as $t) $lines[] = '- ' . $t; }
            if ($unread) { $lines[] = ''; $lines[] = "{$unread} unread alert" . ($unread === 1 ? '' : 's') . ' in the app.'; }
            $lines[] = ''; $lines[] = 'Open TNC Agri > Autopilot to confirm or undo.';
            MessageService::forUser((int)$u['id'], 'Your TNC Agri morning summary', implode("\n", $lines));
            $this->event(null, 'digest', 'checked', 'Morning summary sent to ' . $u['name'], null, 'user', (int)$u['id'], null, $key);
        }
    }

    private function anchorAudit(): void {
        $key = 'anchor|' . date('Y-m-d');
        if ($this->seen($key)) return;
        $a = AuditController::anchor($this->db);
        if ($a) $this->event(null, 'audit', 'checked', 'Audit trail anchored at entry #' . $a['id'], 'The newest audit hash is written down daily so that removing entries is noticed.', null, null, null, $key);
    }

    // ── Reading back, and undoing ────────────────────────────────────────────

    /** What the Autopilot did on the farms this person can see, newest first. */
    public static function events(array $u, ?int $farmId = null, int $limit = 60): array {
        $farms = Scope::farmIds($u);
        $sc = $farms === null ? '1=1' : ($farms ? 'e.farm_id IN (' . implode(',', $farms) . ')' : '1=0');
        $sql = "SELECT e.*, f.name AS farm_name FROM autopilot_events e LEFT JOIN farms f ON f.id = e.farm_id WHERE e.kind <> 'checked' AND {$sc}"
             . ($farmId ? ' AND e.farm_id = ' . (int)$farmId : '') . ' ORDER BY e.id DESC LIMIT ' . max(1, min(200, $limit));
        $rows = getDbConnection()->query($sql)->fetchAll();
        foreach ($rows as &$r) {
            $p = $r['payload'] ? json_decode($r['payload'], true) : null;
            $r['can_undo'] = $r['kind'] === 'acted' && $r['ref_type'] === 'irrigation_schedule' && !$r['undone_at'] && $p
                && RBAC::allows($u['role'], 'irrigation_schedules', 'create') && strtotime($r['created_at']) > time() - 7 * 86400;
            unset($r['payload'], $r['dedupe_key']);
        }
        return $rows;
    }

    /** Undo something the Autopilot did (today: put a moved watering back on its original day). */
    public static function undo(array $u, int $eventId): array {
        $db = getDbConnection();
        $st = $db->prepare('SELECT * FROM autopilot_events WHERE id = ?');
        $st->execute([$eventId]);
        $e = $st->fetch();
        if (!$e || !$e['farm_id'] || !Scope::hasFarm($u, (int)$e['farm_id'])) throw new RuntimeException('That entry was not found.');
        if ($e['undone_at']) throw new RuntimeException('This was already undone.');
        if ($e['kind'] !== 'acted' || $e['ref_type'] !== 'irrigation_schedule') throw new RuntimeException('Only automatic changes can be undone.');
        if (!RBAC::allows($u['role'], 'irrigation_schedules', 'create')) throw new RuntimeException('Your role cannot change irrigation schedules.');
        $p = json_decode((string)$e['payload'], true) ?: [];
        $s = $db->prepare('SELECT scheduled_date FROM irrigation_schedules WHERE id = ?');
        $s->execute([(int)$e['ref_id']]);
        $now = $s->fetchColumn();
        if ($now === false) throw new RuntimeException('That watering no longer exists.');
        if ($now !== ($p['to'] ?? null)) throw new RuntimeException('That watering has been changed since, so it was left as it is.');
        $db->prepare('UPDATE irrigation_schedules SET scheduled_date = ?, postponed_from = NULL, auto_note = ? WHERE id = ?')
            ->execute([$p['from'], 'Autopilot move undone by a person', (int)$e['ref_id']]);
        $db->prepare('UPDATE autopilot_events SET undone_at = NOW(), undone_by = ? WHERE id = ?')->execute([$u['id'], $eventId]);
        Middleware::logAudit($u['id'], 'AUTOPILOT_UNDO', (int)$e['ref_id'], 'Undid: ' . $e['title']);
        return ['undone' => true, 'message' => 'Watering is back on ' . date('j M', strtotime($p['from'])) . '.'];
    }
}
