<?php
/**
 * From a diagnosed photo to a complete plan: what to record, what to use, what to buy, when to spray and who does it.
 *
 * A photo diagnosis names a problem from the pest knowledge base. This service turns that into the work that follows,
 * using what the farm already knows rather than guesses:
 *   - the treatment the knowledge base recommends for this severity (the same ordering as Pests > Advice);
 *   - a product the farm actually has in stock that is commonly registered for this problem, with the quantity this farm
 *     used last time on the same area (never an invented dose: with no history the person types it, per the label);
 *   - the next day the forecast is fit to spray (less than 1 mm rain, under 40% chance, wind under 20 km/h);
 *   - what is short, ordered from the supplier and at the price the farm last paid;
 *   - a follow-up check after the knowledge base's interval.
 * The steps are stored as one plan of prepared work (services/AssistantActions.php). Nothing happens until a person
 * confirms; they can change the quantity and choose who does the work first. Steps their role may not do are left out
 * or turned into a reminder for whoever can.
 */

require_once __DIR__ . '/AssistantActions.php';
require_once __DIR__ . '/WeatherService.php';

final class ActionPlans {
    /**
     * Active ingredients commonly registered against each problem, used only to FIND a matching product in the farm's
     * own stock. The plan always says to check the label for the crop and pest; it never states a dose.
     */
    private const ACTIVE = [
        'late blight'        => ['mancozeb', 'metalaxyl', 'chlorothalonil', 'copper', 'cymoxanil'],
        'early blight'       => ['mancozeb', 'chlorothalonil', 'copper', 'azoxystrobin', 'difenoconazole'],
        'grey leaf spot'     => ['azoxystrobin', 'propiconazole', 'pyraclostrobin', 'tebuconazole'],
        'fall armyworm'      => ['emamectin', 'chlorantraniliprole', 'lambda', 'spinetoram', 'bacillus', 'neem'],
        'african armyworm'   => ['cypermethrin', 'lambda', 'emamectin', 'chlorpyrifos'],
        'aphids'             => ['dimethoate', 'imidacloprid', 'acetamiprid', 'neem'],
        'red spider mite'    => ['abamectin', 'neem', 'dimethoate'],
        'stalk borer'        => ['cypermethrin', 'emamectin', 'lambda'],
        'maize streak virus' => ['imidacloprid', 'dimethoate'],
        'ticks'              => ['amitraz', 'cypermethrin', 'deltamethrin', 'acaricide'],
        'east coast fever'   => ['buparvaquone', 'amitraz', 'acaricide'],
        'newcastle disease'  => ['newcastle'],
    ];

    private static function db(): PDO { return getDbConnection(); }
    private static function may(array $u, string $action): bool { $r = AssistantActions::RIGHTS[$action]; return RBAC::allows($u['role'], $r[0], $r[1]); }

    /** The next day in the forecast fit for spraying, from today: [date, reason text]. */
    public static function sprayDay(int $farmId): array {
        $f = self::db()->prepare('SELECT latitude, longitude FROM farms WHERE id = ?');
        $f->execute([$farmId]);
        $farm = $f->fetch();
        $w = $farm ? WeatherService::forFarm($farmId, $farm['latitude'], $farm['longitude']) : ['available' => false];
        if (!($w['available'] ?? false)) return [date('Y-m-d', strtotime('+1 day')), 'No forecast is available, so tomorrow is suggested: check the weather before spraying.'];
        $today = date('Y-m-d');
        foreach (($w['daily'] ?? []) as $d) {
            if ($d['date'] < $today || $d['date'] > date('Y-m-d', strtotime('+5 days'))) continue;
            $rain = (float)$d['rain_mm']; $prob = (float)($d['rain_prob'] ?? 0); $wind = (float)$d['wind_kmh'];
            if ($rain < 1 && $prob < 40 && $wind < 20) {
                return [$d['date'], 'Forecast for ' . AssistantActions::nice($d['date']) . ': ' . AssistantActions::num($rain) . ' mm rain (' . (int)$prob . '% chance), wind up to ' . round($wind) . ' km/h, so the spray will not wash off or drift.'];
            }
        }
        return [date('Y-m-d', strtotime('+1 day')), 'No day in the next five looks dry and calm enough to spray. Tomorrow is pencilled in; move it when the weather allows.'];
    }

    /** A product in stock for this problem: the one used for it before on this farm, else one with a matching active ingredient. */
    private static function product(int $farmId, string $kbName, array $categories): ?array {
        $db = self::db();
        $in = implode(',', array_map(function ($c) use ($db) { return $db->quote($c); }, $categories));
        $st = $db->prepare("SELECT i.* FROM pest_disease_reports p JOIN inventory_items i ON i.id = p.item_id
                            WHERE i.farm_id = ? AND LOWER(p.name) = LOWER(?) AND i.category IN ({$in}) ORDER BY p.date DESC LIMIT 1");
        $st->execute([$farmId, $kbName]);
        if ($r = $st->fetch()) return $r + ['why' => 'used for ' . $kbName . ' on this farm before'];
        $keys = self::ACTIVE[strtolower($kbName)] ?? [];
        if (!$keys) return null;
        $items = $db->prepare("SELECT * FROM inventory_items WHERE farm_id = ? AND category IN ({$in}) ORDER BY quantity DESC");
        $items->execute([$farmId]);
        foreach ($items->fetchAll() as $it) {
            foreach ($keys as $k) if (stripos($it['item_name'], $k) !== false) return $it + ['why' => 'contains ' . $k . ', commonly registered for ' . $kbName];
        }
        return null;
    }

    /** How much of this product the farm used per hectare before (sprays and treatments): [kg or L per ha, uses] or null. */
    private static function ratePerHa(int $itemId): ?array {
        $db = self::db();
        $rows = [];
        $a = $db->prepare('SELECT a.quantity, COALESCE(c.area_ha, f.size_hectares) AS ha FROM crop_activities a JOIN crops c ON c.id = a.crop_id JOIN fields f ON f.id = c.field_id WHERE a.item_id = ? AND a.quantity > 0');
        $a->execute([$itemId]);
        foreach ($a->fetchAll() as $r) if ((float)$r['ha'] > 0) $rows[] = (float)$r['quantity'] / (float)$r['ha'];
        $p = $db->prepare('SELECT p.quantity_used AS quantity, f.size_hectares AS ha FROM pest_disease_reports p JOIN fields f ON f.id = p.field_id WHERE p.item_id = ? AND p.quantity_used > 0');
        $p->execute([$itemId]);
        foreach ($p->fetchAll() as $r) if ((float)$r['ha'] > 0) $rows[] = (float)$r['quantity'] / (float)$r['ha'];
        if (!$rows) return null;
        sort($rows);
        return [$rows[intdiv(count($rows), 2)], count($rows)];     // the median, so one odd entry does not skew it
    }

    private static function employees(int $farmId): array {
        $st = self::db()->prepare('SELECT id, name, role FROM employees WHERE farm_id = ? ORDER BY name');
        $st->execute([$farmId]);
        return array_map(function ($r) { return [(int)$r['id'], $r['name'] . ($r['role'] ? ' (' . $r['role'] . ')' : '')]; }, $st->fetchAll());
    }

    /**
     * Build the plan for a diagnosed photo. $kbId is the problem the person picked from the AI's suggestions.
     * Returns ['plan_id', 'cards', 'summary'] ready to show.
     */
    public static function fromPhoto(array $u, int $photoId, int $kbId, string $severity): array {
        $db = self::db();
        $ph = $db->prepare('SELECT * FROM photos WHERE id = ?');
        $ph->execute([$photoId]);
        $photo = $ph->fetch();
        if (!$photo || !Scope::hasFarm($u, (int)$photo['farm_id'])) throw new RuntimeException('That photo was not found.');
        $kbq = $db->prepare('SELECT * FROM pest_knowledge_base WHERE id = ?');
        $kbq->execute([$kbId]);
        $kb = $kbq->fetch();
        if (!$kb) throw new RuntimeException('That pest or disease is not in the knowledge base.');
        $severity = in_array($severity, ['low', 'medium', 'high'], true) ? $severity : 'medium';
        $farmId = (int)$photo['farm_id'];
        $analysis = $photo['analysis'] ? json_decode($photo['analysis'], true) : [];
        $cand = null;
        foreach (($analysis['candidates'] ?? []) as $c) if ((int)$c['kb_id'] === $kbId) $cand = $c;
        $aiNote = $cand ? 'Suggested from a photo (AI, ' . $cand['confidence'] . ' confidence): ' . $cand['reason'] : 'Chosen from the photo diagnosis.';

        // Where: a field (crop) or an animal
        $field = null; $animal = null; $crop = null;
        if ($photo['field_id']) {
            $f = $db->prepare('SELECT f.*, fm.name AS farm_name FROM fields f JOIN farms fm ON fm.id = f.farm_id WHERE f.id = ?');
            $f->execute([(int)$photo['field_id']]);
            $field = $f->fetch();
            $c = $db->prepare("SELECT id, crop_name, area_ha FROM crops WHERE field_id = ? AND status IN ('growing','planned') ORDER BY (status = 'growing') DESC, planting_date DESC LIMIT 1");
            $c->execute([(int)$photo['field_id']]);
            $crop = $c->fetch() ?: null;
        } else {
            $a = $db->prepare('SELECT id, tag_number, species FROM animals WHERE id = ?');
            $a->execute([(int)$photo['animal_id']]);
            $animal = $a->fetch();
        }
        $where = $field ? $field['name'] : ('animal ' . ($animal['tag_number'] ?? '#' . $photo['animal_id']));
        $what = $crop ? $crop['crop_name'] . ' on ' . $field['name'] : $where;

        // The treatment the knowledge base puts first for this severity
        $advice = AssistantTools::call('PestDiseaseController', 'advice', ['name' => $kb['name'], 'severity' => $severity, 'type' => $kb['type'], 'field_id' => $field ? (int)$field['id'] : null]);
        $treatments = $advice['treatments'] ?? [];
        $primary = null;
        foreach ($treatments as $t) if (!empty($t['recommended'])) { $primary = $t; break; }
        if (!$primary && $treatments) $primary = $treatments[0];
        $chemicalOption = null;
        foreach ($treatments as $t) if (in_array($t['treatment_type'], ['chemical', 'organic', 'biological'], true) && empty($t['escalation'])) { $chemicalOption = $t; break; }
        $needsProduct = $primary && in_array($primary['treatment_type'], ['chemical', 'organic', 'biological'], true);
        if (!$needsProduct && $severity === 'high' && $chemicalOption) { $primary = $chemicalOption; $needsProduct = true; }

        [$sprayDate, $sprayWhy] = $needsProduct && $field ? self::sprayDay($farmId) : [date('Y-m-d', strtotime('+1 day')), ''];
        $followup = date('Y-m-d', strtotime(($needsProduct ? $sprayDate : date('Y-m-d')) . ' +' . max(1, (int)$kb['followup_days']) . ' days'));

        // The product and how much
        $item = null; $qty = null; $rateNote = null; $shortfall = null;
        if ($needsProduct) {
            $item = self::product($farmId, $kb['name'], $animal ? ['veterinary', 'chemical'] : ['chemical']);
            if ($item && $field) {
                $ha = (float)($crop['area_ha'] ?? 0) > 0 ? (float)$crop['area_ha'] : (float)$field['size_hectares'];
                $rate = self::ratePerHa((int)$item['id']);
                if ($rate && $ha > 0) {
                    $qty = round($rate[0] * $ha, 2);
                    $rateNote = 'Same rate as your last ' . ($rate[1] === 1 ? 'use' : $rate[1] . ' uses') . ' (about ' . AssistantActions::num(round($rate[0], 2)) . ' ' . $item['unit'] . '/ha over ' . AssistantActions::num($ha) . ' ha). Check it against the label.';
                }
            }
            if ($item && $qty !== null && $qty > (float)$item['quantity']) $shortfall = round($qty - (float)$item['quantity'], 2);
        }

        $steps = [];
        $canReport = self::may($u, 'pest_report');
        $canStock = RBAC::allows($u['role'], 'inventory', 'stock_movement');

        // 1. Record the problem (and issue the product from stock with it)
        if ($canReport) {
            $args = ['type' => $kb['type'], 'name' => $kb['name'], 'severity' => $severity, 'date' => date('Y-m-d'),
                     'field_id' => $field ? (int)$field['id'] : null, 'animal_id' => $animal ? (int)$animal['id'] : null,
                     'control_measure' => mb_substr($aiNote, 0, 255), 'treatment_type' => $primary['treatment_type'] ?? null,
                     'treatment_details' => $primary ? mb_substr($primary['title'] . ($item ? ' — ' . $item['item_name'] : ''), 0, 255) : null,
                     'treatment_date' => $needsProduct ? $sprayDate : null, 'followup_date' => $followup, 'photo_id' => $photoId];
            $lines = [ucfirst($kb['type']) . ': ' . $kb['name'] . ' on ' . $what . ' · severity ' . $severity, 'Photo attached · follow-up check on ' . AssistantActions::nice($followup)];
            if ($primary) $lines[] = 'Treatment: ' . $primary['title'];
            if ($item && $canStock) {
                $args['item_id'] = (int)$item['id']; $args['quantity_used'] = $qty;
                $args['_editable'] = ['quantity_used' => ['type' => 'number', 'label' => 'Quantity of ' . $item['item_name'] . ' (' . $item['unit'] . ')', 'min' => 0.01,
                    'max' => (float)$item['quantity'], 'unit' => $item['unit'], 'hint' => $rateNote ?: 'No earlier use on record: enter the label rate for this area.']];
                $lines[] = 'Issues ' . ($qty !== null ? AssistantActions::num(min($qty, (float)$item['quantity'])) . ' ' . $item['unit'] : 'the quantity you enter') . ' of ' . $item['item_name'] . ' from stock (' . AssistantActions::num((float)$item['quantity']) . ' ' . $item['unit'] . ' in stock; ' . $item['why'] . ')';
                if ($qty !== null && $shortfall) $args['quantity_used'] = (float)$item['quantity'];
            } elseif ($needsProduct && !$item) {
                $lines[] = 'No matching product is in stock: see the buying step.';
            }
            $steps[] = ['action' => 'pest_report', 'title' => 'Record ' . $kb['name'] . ' on ' . $where, 'lines' => $lines, 'args' => $args, 'reason' => $aiNote];
        }

        // 2. Buy what is missing
        if ($needsProduct && ($shortfall || !$item)) {
            $need = $item ? $item['item_name'] : 'a product registered for ' . $kb['name'] . ($crop ? ' on ' . $crop['crop_name'] : '');
            $lp = AssistantActions::lastPrice($farmId, $item ? $item['item_name'] : (self::ACTIVE[strtolower($kb['name'])][0] ?? $kb['name']));
            if ($lp && $shortfall && self::may($u, 'purchase_order')) {
                $sup = $db->prepare('SELECT name FROM suppliers WHERE id = ?'); $sup->execute([$lp[1]]);
                $supName = (string)$sup->fetchColumn();
                $orderQty = ceil($shortfall);
                $steps[] = ['action' => 'purchase_order', 'title' => 'Order ' . $need,
                    'lines' => ['Order ' . AssistantActions::num($orderQty) . ' ' . $item['unit'] . ' of ' . $need . ' from ' . $supName, 'At K ' . number_format($lp[0], 2) . ' each, the price you last paid = K ' . number_format($orderQty * $lp[0], 2), 'Short by ' . AssistantActions::num($shortfall) . ' ' . $item['unit'] . ' for this treatment'],
                    'args' => ['supplier_id' => $lp[1], 'item_description' => $need, 'quantity' => $orderQty, 'unit_cost' => $lp[0], 'order_date' => date('Y-m-d'), 'supplier_name' => $supName,
                               '_editable' => ['quantity' => ['type' => 'number', 'label' => 'Quantity to order (' . $item['unit'] . ')', 'min' => 0, 'max' => 100000]]],
                    'reason' => 'Stock covers only part of the treatment.'];
            } elseif (self::may($u, 'reminder')) {
                $steps[] = ['action' => 'reminder', 'title' => 'Buy ' . $need,
                    'lines' => ['Reminder today: buy ' . ($shortfall ? AssistantActions::num(ceil($shortfall)) . ' ' . $item['unit'] . ' of ' : '') . $need, $lp ? 'Ask a manager or owner to raise the order.' : 'There is no earlier purchase to copy a supplier and price from.'],
                    'args' => ['farm_id' => $farmId, 'type' => 'other', 'title' => mb_substr('Buy ' . $need, 0, 150), 'due_date' => date('Y-m-d'), 'crop_id' => $crop ? (int)$crop['id'] : null, 'field_id' => $field ? (int)$field['id'] : null],
                    'reason' => $item ? 'Stock covers only part of the treatment.' : 'Nothing suitable is in stock.'];
            }
        }

        // 3. Book the work on the right day
        if ($primary && self::may($u, 'reminder')) {
            $verb = $needsProduct ? ($animal ? 'Treat' : 'Spray') : 'Do';
            $title = $needsProduct ? $verb . ' ' . $what . ' for ' . $kb['name'] . ($item ? ' (' . $item['item_name'] . ')' : '') : $primary['title'] . ' — ' . $what;
            $date = $needsProduct ? $sprayDate : date('Y-m-d');
            $lines = [$title, 'On the calendar for ' . AssistantActions::nice($date)];
            if ($sprayWhy) $lines[] = $sprayWhy;
            $steps[] = ['action' => 'reminder', 'title' => $verb . ' on ' . AssistantActions::nice($date),
                'lines' => $lines,
                'args' => ['farm_id' => $farmId, 'type' => $needsProduct && !$animal ? 'spray' : 'other', 'title' => mb_substr($title, 0, 150), 'due_date' => $date, 'crop_id' => $crop ? (int)$crop['id'] : null, 'field_id' => $field ? (int)$field['id'] : null],
                'reason' => $sprayWhy ?: 'The recommended first step for this severity.'];
        }

        // 4. Someone to do it
        $team = self::employees($farmId);
        if ($primary && $team && self::may($u, 'task')) {
            $date = $needsProduct ? $sprayDate : date('Y-m-d');
            $desc = ($needsProduct ? ($animal ? 'Treat ' : 'Spray ') . $what . ' for ' . $kb['name'] . ($item ? ' with ' . $item['item_name'] : '') : $primary['title'] . ' (' . $what . ')') . '. Follow the label and wear protective gear.';
            $steps[] = ['action' => 'task', 'title' => 'Assign the work',
                'lines' => ['Task: ' . mb_substr($desc, 0, 160), 'Due ' . AssistantActions::nice($date) . ' · choose who does it'],
                'args' => ['employee_id' => null, 'employee_name' => null, 'date' => $date, 'description' => mb_substr($desc, 0, 200),
                           '_editable' => ['employee_id' => ['type' => 'select', 'label' => 'Who does it?', 'options' => $team, 'name_key' => 'employee_name']]],
                'reason' => 'Nobody is assigned until you choose. Leave it empty to skip this step.'];
        }

        // 5. Serious cases: get an expert in
        if (!empty($analysis['see_expert']) && self::may($u, 'reminder')) {
            $who = $animal ? 'the vet' : 'an agronomist or extension officer';
            $steps[] = ['action' => 'reminder', 'title' => 'Call ' . $who,
                'lines' => ['Reminder today: show this case to ' . $who, 'The photo check flagged it as serious or hard to judge from a photo.'],
                'args' => ['farm_id' => $farmId, 'type' => $animal ? 'vaccination' : 'other', 'title' => mb_substr('Call ' . $who . ' about ' . $kb['name'] . ' (' . $where . ')', 0, 150), 'due_date' => date('Y-m-d'), 'field_id' => $field ? (int)$field['id'] : null],
                'reason' => 'Flagged by the photo check.'];
        }

        if (!$steps) throw new RuntimeException('Your role cannot record or plan this work. Ask a manager or the farm owner.');

        // Store as one plan
        $planId = null; $ids = [];
        foreach ($steps as $s) {
            $id = AssistantActions::store(['farm_id' => $farmId, 'source' => 'photo', 'plan_id' => $planId, 'action' => $s['action'], 'title' => $s['title'],
                                           'lines' => $s['lines'], 'args' => $s['args'], 'reason' => $s['reason'] ?? null, 'expires_at' => date('Y-m-d 23:59:59', strtotime('+3 days'))]);
            if ($planId === null) { $planId = $id; $db->prepare('UPDATE assistant_actions SET plan_id = ? WHERE id = ?')->execute([$id, $id]); }
            $ids[] = $id;
        }
        Middleware::logAudit($u['id'], 'PHOTO_PLAN', $planId, 'Plan prepared from photo ' . $photoId . ' for ' . $kb['name'] . ' on ' . $where . ' (' . count($ids) . ' steps)');

        $st = $db->query('SELECT a.*, f.name AS farm_name FROM assistant_actions a LEFT JOIN farms f ON f.id = a.farm_id WHERE a.id IN (' . implode(',', $ids) . ') ORDER BY a.id');
        $cards = array_map([AssistantActions::class, 'card'], $st->fetchAll());
        return ['plan_id' => $planId, 'cards' => $cards, 'problem' => $kb['name'], 'where' => $what,
                'summary' => count($cards) . ' step' . (count($cards) === 1 ? '' : 's') . ' for ' . $kb['name'] . ' on ' . $what . '. Nothing is saved until you confirm.'];
    }
}
