<?php
/**
 * Helpers for the one-year sample-data generator (seed_year.php).
 *
 * Nothing here invents weather: rainfall, temperature and humidity come from Open-Meteo's historical archive
 * for each farm's own coordinates, and everything that depends on weather (planting dates, irrigation days,
 * disease outbreaks, yields) is derived from those real numbers.
 */

function dplus(string $d, int $n): string { return date('Y-m-d', strtotime($d . ' ' . ($n >= 0 ? '+' : '') . $n . ' days')); }
function ddiff(string $a, string $b): int { return (int)round((strtotime($b) - strtotime($a)) / 86400); }
function dow(string $d): int { return (int)date('N', strtotime($d)); }          // 1 = Monday ... 7 = Sunday
function rnd(float $a, float $b): float { return $a + mt_rand() / mt_getrandmax() * ($b - $a); }
function rint(int $a, int $b): int { return mt_rand($a, $b); }
function chance(float $p): bool { return mt_rand() / mt_getrandmax() < $p; }
function pick(array $a) { return $a[mt_rand(0, count($a) - 1)]; }
function money(float $v): float { return round($v, 2); }
function clamp(float $v, float $lo, float $hi): float { return max($lo, min($hi, $v)); }
function ts(string $d, int $h0 = 7, int $h1 = 17): string { return $d . sprintf(' %02d:%02d:%02d', rint($h0, $h1), rint(0, 59), rint(0, 59)); }

final class Seeder {
    public PDO $db;
    public array $manifest = [];
    private array $stmts = [];
    public string $today = '2026-09-20';
    public string $start = '2025-09-20';
    public array $wx = [];          // [farm_id][Y-m-d] => [rain, temp, rh]
    public array $item = [];        // inventory: name => ['id','farm','qty','cost','unit','supplier']
    public array $audit = [];
    public array $stats = [];

    public function __construct(PDO $db) { $this->db = $db; }

    public function insert(string $table, array $row): int {
        $cols = array_keys($row);
        $key = $table . '|' . implode(',', $cols);
        if (!isset($this->stmts[$key])) {
            $this->stmts[$key] = $this->db->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        }
        $this->stmts[$key]->execute(array_values($row));
        $id = (int)$this->db->lastInsertId();
        $this->manifest[$table][] = $id;
        $this->stats[$table] = ($this->stats[$table] ?? 0) + 1;
        return $id;
    }

    public function q(string $sql, array $params = []): array {
        $s = $this->db->prepare($sql); $s->execute($params); return $s->fetchAll();
    }

    public function log(int $userId, string $action, ?int $resourceId, string $details, string $when): void {
        $this->audit[] = [$userId, $action, $resourceId, '197.213.' . rint(1, 250) . '.' . rint(2, 250), $when, mb_substr($details, 0, 255)];
    }

    // ── Weather (real, from Open-Meteo) ──────────────────────────────────────
    public function curlJson(string $url): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        $j = $raw ? json_decode($raw, true) : null;
        if (!$j || empty($j['daily']['time'])) throw new RuntimeException('Weather service did not answer (' . ($err ?: 'no data') . '). Real weather is required; nothing was written.');
        return $j['daily'];
    }

    public function loadWeather(int $farmId, float $lat, float $lng, string $cacheDir): void {
        $file = $cacheDir . "/wx_{$farmId}.json";
        if (is_file($file) && filemtime($file) > time() - 86400) {
            $daily = json_decode(file_get_contents($file), true);
        } else {
            $tz = 'Africa%2FLusaka';
            $vars = 'precipitation_sum,temperature_2m_mean,relative_humidity_2m_mean';
            $archiveEnd = dplus($this->today, -8);
            $a = $this->curlJson("https://archive-api.open-meteo.com/v1/archive?latitude={$lat}&longitude={$lng}&start_date={$this->start}&end_date={$archiveEnd}&daily={$vars}&timezone={$tz}");
            $b = $this->curlJson("https://api.open-meteo.com/v1/forecast?latitude={$lat}&longitude={$lng}&daily={$vars}&past_days=10&forecast_days=1&timezone={$tz}");
            $daily = [];
            foreach ([$a, $b] as $set) {
                foreach ($set['time'] as $i => $d) {
                    if ($d > $this->today) continue;
                    $daily[$d] = [$set['precipitation_sum'][$i], $set['temperature_2m_mean'][$i], $set['relative_humidity_2m_mean'][$i]];
                }
            }
            ksort($daily);
            @mkdir($cacheDir, 0775, true);
            file_put_contents($file, json_encode($daily));
        }
        foreach ($daily as $d => $v) {
            if ($v[0] === null || $v[1] === null) continue;
            $this->wx[$farmId][$d] = ['rain' => (float)$v[0], 'temp' => (float)$v[1], 'rh' => $v[2] === null ? null : (float)$v[2]];
        }
    }

    public function rain(int $farm, string $d): float { return $this->wx[$farm][$d]['rain'] ?? 0.0; }
    public function rainSum(int $farm, string $from, string $to): float {
        $s = 0.0; for ($d = $from; $d <= $to; $d = dplus($d, 1)) $s += $this->rain($farm, $d); return $s;
    }
    public function rainyDays(int $farm, string $from, string $to, float $min = 1.0): int {
        $n = 0; for ($d = $from; $d <= $to; $d = dplus($d, 1)) if ($this->rain($farm, $d) >= $min) $n++; return $n;
    }
    public function avgRh(int $farm, string $from, string $to): float {
        $s = 0; $n = 0; for ($d = $from; $d <= $to; $d = dplus($d, 1)) { $r = $this->wx[$farm][$d]['rh'] ?? null; if ($r !== null) { $s += $r; $n++; } } return $n ? $s / $n : 0;
    }
    public function longestDry(int $farm, string $from, string $to): int {
        $best = 0; $run = 0;
        for ($d = $from; $d <= $to; $d = dplus($d, 1)) { if ($this->rain($farm, $d) < 1.0) { $run++; $best = max($best, $run); } else $run = 0; }
        return $best;
    }
    /** First planting day after the season's first useful rains: 3-day total >= 25 mm, then 2 days for the soil to settle. */
    public function plantingDate(int $farm, string $from): string {
        for ($d = $from; $d < $this->today; $d = dplus($d, 1)) {
            if ($this->rain($farm, $d) + $this->rain($farm, dplus($d, -1)) + $this->rain($farm, dplus($d, -2)) >= 25) return dplus($d, 2);
        }
        return dplus($from, 30);
    }
    /** First day on or after $from that is not a Sunday and has little rain (fieldwork days). */
    public function workDay(int $farm, string $from): string {
        $d = $from;
        for ($i = 0; $i < 14; $i++, $d = dplus($d, 1)) if (dow($d) !== 7 && $this->rain($farm, $d) < 8) return $d;
        return $from;
    }

    // ── Inventory ────────────────────────────────────────────────────────────
    public function defItem(int $farm, string $name, string $cat, string $unit, float $unitCost, int $supplier, float $reorder, ?string $expiry = null, string $created = '2025-09-20'): void {
        $id = $this->insert('inventory_items', ['farm_id' => $farm, 'item_name' => $name, 'category' => $cat, 'quantity' => 0, 'unit' => $unit, 'reorder_level' => $reorder, 'expiry_date' => $expiry, 'updated_at' => $created . ' 08:00:00']);
        $this->item[$farm . '|' . $name] = ['id' => $id, 'farm' => $farm, 'qty' => 0.0, 'cost' => $unitCost, 'unit' => $unit, 'supplier' => $supplier, 'reorder' => $reorder, 'name' => $name];
    }

    /** Buy stock: a purchase order (paid, so Finance gets the expense like the app does) plus the stock_in it delivers. */
    public function buy(int $farm, string $name, string $date, float $qty, int $userId = 14, string $status = 'paid', ?int $crop = null): void {
        $it = &$this->item[$farm . '|' . $name];
        $infl = 1 + 0.10 * max(0, ddiff($this->start, $date)) / 365;                 // prices drift up over the year
        $unit = money($it['cost'] * $infl * rnd(0.97, 1.04));
        $po = $this->insert('purchase_orders', ['supplier_id' => $it['supplier'], 'item_description' => "{$name} ({$qty} {$it['unit']})", 'quantity' => $qty, 'unit_cost' => $unit, 'status' => $status, 'order_date' => $date, 'farm_id' => $farm]);
        $this->log($userId, 'PURCHASE_ORDER_CREATE', $po, "Created PO #{$po}: {$name}", ts($date));
        if ($status === 'paid') {
            $f = $this->insert('finance_transactions', ['farm_id' => $farm, 'type' => 'expense', 'category' => 'procurement', 'amount' => money($qty * $unit), 'currency' => 'ZMW', 'description' => "Payment for PO #{$po}: {$name} ({$qty} {$it['unit']})", 'crop_id' => $crop, 'date' => $date, 'created_by' => 15]);
            $this->log(15, 'FINANCE_CREATE', $f, "Recorded expense: procurement K" . money($qty * $unit), ts($date));
        }
        if ($status !== 'pending') $this->move($farm, $name, 'stock_in', $qty, $date, "Delivery: PO #{$po}", $userId);
    }

    public function move(int $farm, string $name, string $type, float $qty, string $date, string $note, int $userId): void {
        $it = &$this->item[$farm . '|' . $name];
        $it['qty'] = $type === 'stock_in' ? $it['qty'] + $qty : $it['qty'] - $qty;
        $id = $this->insert('stock_movements', ['item_id' => $it['id'], 'type' => $type, 'quantity' => $qty, 'note' => mb_substr($note, 0, 255), 'date' => $date, 'created_by' => $userId]);
        $this->log($userId, 'STOCK_MOVEMENT', $it['id'], "{$type} of {$qty} {$it['unit']} for {$name}", ts($date));
    }

    /** Use stock. If the store cannot cover it, the farm buys first (with 30% headroom) - just as a manager would. */
    public function use(int $farm, string $name, string $date, float $qty, string $note, int $userId = 14, int $buyLead = 3, ?int $crop = null): void {
        $it = $this->item[$farm . '|' . $name] ?? null;
        if (!$it) throw new RuntimeException("Unknown inventory item {$name}");
        $qty = round($qty, 2);
        if ($qty <= 0) return;
        if ($it['qty'] < $qty + $it['reorder']) {
            $need = ceil(($qty + $it['reorder'] * 1.6 - $it['qty']) * 1.15);
            $this->buy($farm, $name, max($this->start, dplus($date, -$buyLead)), (float)$need, $userId, 'paid', $crop);
        }
        $this->move($farm, $name, 'stock_out', $qty, $date, $note, $userId);
    }

    /**
     * Walk every item's movements in date order and, wherever the balance would go below zero, add the delivery
     * a manager would have ordered two days earlier. (Crops are generated one after another, so a purchase made for a
     * later crop can hide a shortfall on an earlier date.)
     */
    public function repairStock(): int {
        $fixed = 0;
        foreach ($this->item as $it) {
            $bal = 0.0;
            foreach ($this->q('SELECT date, type, quantity FROM stock_movements WHERE item_id = ? ORDER BY date, id', [$it['id']]) as $r) {
                $qty = (float)$r['quantity'];
                if ($r['type'] === 'stock_in') { $bal += $qty; continue; }
                if ($bal < $qty) {
                    $need = ceil(($qty - $bal) * 1.2 + $it['reorder'] * 0.5);
                    $this->buy($it['farm'], $it['name'], max($this->start, dplus($r['date'], -2)), (float)$need, 14);
                    $bal += $need; $fixed++;
                }
                $bal -= $qty;
            }
        }
        return $fixed;
    }

    /** Leave an item running low on purpose (a stock-take, spillage, heavy use this week) so there are real alerts to act on. */
    public function drawDown(int $farm, string $name, float $target, string $date, string $note, int $userId = 14): void {
        $it = $this->item[$farm . '|' . $name];
        if ($it['qty'] > $target) $this->move($farm, $name, 'stock_out', round($it['qty'] - $target, 2), $date, $note, $userId);
    }

    public function finance(int $farm, string $type, string $cat, float $amt, string $desc, string $date, ?int $crop, int $by): int {
        $id = $this->insert('finance_transactions', ['farm_id' => $farm, 'type' => $type, 'category' => $cat, 'amount' => money($amt), 'currency' => 'ZMW', 'description' => mb_substr($desc, 0, 255), 'crop_id' => $crop, 'date' => $date, 'created_by' => $by]);
        $this->log($by, 'FINANCE_CREATE', $id, "Recorded {$type}: {$cat} K" . money($amt), ts($date));
        return $id;
    }

    public function flushAudit(): void {
        usort($this->audit, function ($a, $b) { return strcmp($a[4], $b[4]); });
        $st = $this->db->prepare('INSERT INTO audit_logs (user_id, action, resource_id, ip_address, `timestamp`, details) VALUES (?,?,?,?,?,?)');
        $ids = [];
        foreach ($this->audit as $r) { $st->execute($r); $ids[] = (int)$this->db->lastInsertId(); }
        $this->manifest['audit_logs'] = $ids;
        $this->stats['audit_logs'] = count($ids);
    }
}
