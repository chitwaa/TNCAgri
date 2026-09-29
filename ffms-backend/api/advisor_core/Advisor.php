<?php
/**
 * FFMS Advisor — gathers a farm's data from the database and the weather service into the plain
 * context that AdvisorRules understands, then renders the result for a user.
 *
 * Access rules are inherited, not re-invented: a user only gets advice for farms in their scope,
 * and each recommendation is only shown to roles it is relevant to.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../scope.php';
require_once __DIR__ . '/../services/WeatherService.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Rules.php';
require_once __DIR__ . '/Render.php';

class Advisor {
    const PRIORITY_RANK = ['urgent' => 4, 'high' => 3, 'normal' => 2, 'info' => 1];

    /**
     * @return array{farms: array, recommendations: array, counts: array}
     */
    public static function forUser(array $user, ?int $farmId = null, string $lang = 'en', ?string $category = null, int $limit = 100, bool $forceWeather = false): array {
        $db = getDbConnection();
        $where = Scope::sql($user, 'id') . ($farmId ? ' AND id = ' . (int)$farmId : '');
        $farms = $db->query("SELECT id, name, latitude, longitude FROM farms WHERE {$where} ORDER BY name")->fetchAll();

        $all = [];
        $farmInfo = [];
        foreach ($farms as $farm) {
            $ctx = self::buildContext($db, $farm, $lang, $forceWeather);
            $farmInfo[] = [
                'id' => (int)$farm['id'], 'name' => $farm['name'],
                'weather' => [
                    'available' => (bool)($ctx['weather']['available'] ?? false),
                    'stale' => (bool)($ctx['weather']['stale'] ?? false),
                    'fetched_at' => $ctx['weather']['fetched_at'] ?? null,
                    'reason' => $ctx['weather']['reason'] ?? null,
                ],
            ];
            foreach (AdvisorRules::evaluate($ctx) as $rec) {
                if (!in_array($user['role'], $rec['roles'], true)) continue;
                if ($category && $rec['category'] !== $category) continue;
                $all[] = $rec;
            }
        }
        usort($all, function ($a, $b) {
            $d = self::PRIORITY_RANK[$b['priority']] <=> self::PRIORITY_RANK[$a['priority']];
            return $d !== 0 ? $d : strcmp($a['category'], $b['category']);
        });

        $counts = ['urgent' => 0, 'high' => 0, 'normal' => 0, 'info' => 0];
        foreach ($all as $r) $counts[$r['priority']]++;

        return [
            'farms' => $farmInfo,
            'recommendations' => AdvisorRender::all(array_slice($all, 0, $limit), $lang),
            'counts' => $counts,
        ];
    }

    public static function buildContext(PDO $db, array $farm, string $lang, bool $forceWeather = false): array {
        $farmId = (int)$farm['id'];
        $weather = WeatherService::forFarm($farmId, $farm['latitude'], $farm['longitude'], $forceWeather);
        $today = ($weather['available'] ?? false) && !empty($weather['today']) ? $weather['today'] : date('Y-m-d');

        // Fields
        $f = $db->prepare("SELECT id, name, size_hectares, soil_type FROM fields WHERE farm_id = ? ORDER BY id");
        $f->execute([$farmId]);
        $fieldRows = $f->fetchAll();
        $fieldIds = array_map(function ($r) { return (int)$r['id']; }, $fieldRows);

        $fields = [];
        $sizes = [];
        foreach ($fieldRows as $r) {
            $sizes[(int)$r['id']] = (float)$r['size_hectares'];
            $fields[(int)$r['id']] = [
                'id' => (int)$r['id'], 'name' => $r['name'], 'size_ha' => (float)$r['size_hectares'], 'soil_type' => $r['soil_type'],
                'irrigation' => ['systems' => 0, 'records' => 0, 'applied_mm' => []],
            ];
        }

        if ($fieldIds) {
            $in = implode(',', $fieldIds);
            foreach ($db->query("SELECT field_id, COUNT(*) AS n FROM irrigation_systems WHERE field_id IN ({$in}) AND status <> 'inactive' GROUP BY field_id") as $r) {
                $fields[(int)$r['field_id']]['irrigation']['systems'] = (int)$r['n'];
            }
            foreach ($db->query("
                SELECT i.field_id, COUNT(*) AS n FROM irrigation_schedules s JOIN irrigation_systems i ON s.system_id = i.id
                WHERE i.field_id IN ({$in}) AND s.water_used_liters > 0 GROUP BY i.field_id") as $r) {
                $fields[(int)$r['field_id']]['irrigation']['records'] = (int)$r['n'];
            }
            $since = date('Y-m-d', strtotime($today . ' -12 days'));
            $q = $db->prepare("
                SELECT i.field_id, s.scheduled_date AS d, SUM(s.water_used_liters) AS liters
                FROM irrigation_schedules s JOIN irrigation_systems i ON s.system_id = i.id
                WHERE i.field_id IN ({$in}) AND s.scheduled_date >= ? AND s.water_used_liters > 0
                GROUP BY i.field_id, s.scheduled_date");
            $q->execute([$since]);
            foreach ($q->fetchAll() as $r) {
                $ha = $sizes[(int)$r['field_id']] ?: 1;
                // 1 mm over 1 hectare = 10,000 litres
                $fields[(int)$r['field_id']]['irrigation']['applied_mm'][$r['d']] = (float)$r['liters'] / ($ha * 10000);
            }
        }

        // Growing crops with a stage estimate
        $crops = [];
        $c = $db->prepare("
            SELECT c.id, c.field_id, c.crop_name, c.planting_date, c.expected_harvest_date, f.name AS field_name, f.size_hectares
            FROM crops c JOIN fields f ON c.field_id = f.id WHERE f.farm_id = ? AND c.status = 'growing'");
        $c->execute([$farmId]);
        $cropRows = $c->fetchAll();
        foreach ($cropRows as $r) {
            $pct = null;
            if ($r['planting_date'] && $r['expected_harvest_date']) {
                $s = strtotime($r['planting_date']); $e = strtotime($r['expected_harvest_date']);
                if ($e > $s) $pct = max(0, min(100, 100 * (strtotime($today) - $s) / ($e - $s)));
            }
            $crops[] = ['id' => (int)$r['id'], 'field_id' => (int)$r['field_id'], 'field_name' => $r['field_name'], 'crop' => $r['crop_name'], 'progress_pct' => $pct];
        }

        // Animals
        $a = $db->prepare("SELECT COUNT(*) FROM animals WHERE farm_id = ? AND status = 'alive'");
        $a->execute([$farmId]);

        // Open pest / disease reports on this farm
        $p = $db->prepare("
            SELECT p.id, p.name, p.severity FROM pest_disease_reports p
            WHERE p.resolved = 0 AND (p.field_id IN (SELECT id FROM fields WHERE farm_id = ?) OR p.animal_id IN (SELECT id FROM animals WHERE farm_id = ?))
            ORDER BY FIELD(p.severity, 'high', 'medium', 'low'), p.id DESC LIMIT 10");
        $p->execute([$farmId, $farmId]);

        // Inventory with recent withdrawals
        $inv = $db->prepare("
            SELECT i.id, i.item_name, i.unit, i.quantity,
                   (SELECT COUNT(*) FROM stock_movements m WHERE m.item_id = i.id AND m.type = 'stock_out' AND m.date >= ?) AS n,
                   (SELECT COALESCE(SUM(m.quantity), 0) FROM stock_movements m WHERE m.item_id = i.id AND m.type = 'stock_out' AND m.date >= ?) AS total_out,
                   (SELECT MIN(m.date) FROM stock_movements m WHERE m.item_id = i.id AND m.type = 'stock_out' AND m.date >= ?) AS first_date
            FROM inventory_items i WHERE i.farm_id = ?");
        $since60 = date('Y-m-d', strtotime($today . ' -60 days'));
        $inv->execute([$since60, $since60, $since60, $farmId]);
        $inventory = [];
        foreach ($inv->fetchAll() as $r) {
            $inventory[] = ['id' => (int)$r['id'], 'name' => $r['item_name'], 'unit' => $r['unit'], 'quantity' => (float)$r['quantity'],
                'outflow' => (int)$r['n'] > 0 ? ['n' => (int)$r['n'], 'total_out' => (float)$r['total_out'], 'first_date' => $r['first_date']] : null];
        }

        // Storage
        $st = $db->prepare("SELECT COALESCE(SUM(capacity_kg), 0) FROM warehouses WHERE farm_id = ?");
        $st->execute([$farmId]);
        $cap = (float)$st->fetchColumn();
        $sd = $db->prepare("SELECT COALESCE(SUM(ws.quantity_kg), 0) FROM warehouse_stock ws JOIN warehouses w ON ws.warehouse_id = w.id WHERE w.farm_id = ? AND ws.date_out IS NULL");
        $sd->execute([$farmId]);
        $stored = (float)$sd->fetchColumn();

        // Harvests due soon, with an expected yield
        $harvests = [];
        $lo = date('Y-m-d', strtotime($today . ' -7 days'));
        $hi = date('Y-m-d', strtotime($today . ' +45 days'));
        foreach ($cropRows as $r) {
            if (!$r['expected_harvest_date'] || $r['expected_harvest_date'] < $lo || $r['expected_harvest_date'] > $hi) continue;
            $first = strtolower(explode(' ', trim($r['crop_name']))[0]);
            $hist = $db->prepare("
                SELECT AVG(c2.yield_kg / GREATEST(f2.size_hectares, 0.01)) AS yph, COUNT(*) AS n
                FROM crops c2 JOIN fields f2 ON c2.field_id = f2.id
                WHERE c2.status = 'harvested' AND c2.yield_kg > 0 AND LOWER(c2.crop_name) LIKE ? AND f2.farm_id = ?");
            $hist->execute(['%' . $first . '%', $farmId]);
            $h = $hist->fetch();
            $n = (int)($h['n'] ?? 0);
            if ($n > 0 && (float)$h['yph'] > 0) { $yph = (float)$h['yph']; $basis = 'history'; }
            else { $yph = AdvisorRules::benchmarkYield($r['crop_name']); $basis = 'benchmark'; }

            $pr = $db->prepare("
                SELECT AVG(so.unit_price) FROM sales_orders so JOIN harvests hv ON so.harvest_id = hv.id JOIN crops c3 ON hv.crop_id = c3.id
                WHERE so.farm_id = ? AND LOWER(c3.crop_name) LIKE ?");
            $pr->execute([$farmId, '%' . $first . '%']);
            $price = $pr->fetchColumn();

            $harvests[] = [
                'crop_id' => (int)$r['id'], 'crop' => $r['crop_name'], 'field_id' => (int)$r['field_id'], 'field_name' => $r['field_name'],
                'size_ha' => (float)$r['size_hectares'], 'expected_date' => $r['expected_harvest_date'],
                'yield_per_ha' => $yph, 'expected_kg' => $yph * (float)$r['size_hectares'], 'basis' => $basis, 'history_n' => $n,
                'avg_price' => $price !== null && $price !== false ? (float)$price : null,
            ];
        }

        return [
            'today' => $today, 'lang' => $lang,
            'farm' => ['id' => $farmId, 'name' => $farm['name'], 'lat' => $farm['latitude'], 'lng' => $farm['longitude']],
            'weather' => $weather,
            'region' => (defined('EXPECTED_REGION_ENABLED') && EXPECTED_REGION_ENABLED) ? ['name' => EXPECTED_REGION_NAME, 'bbox' => EXPECTED_REGION_BBOX] : null,
            'fields' => array_values($fields), 'crops' => $crops, 'animals' => (int)$a->fetchColumn(),
            'pests_open' => $p->fetchAll(), 'inventory' => $inventory, 'harvests_soon' => $harvests,
            'storage' => ['capacity_kg' => $cap, 'stored_kg' => $stored],
        ];
    }
}
