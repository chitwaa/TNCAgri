<?php
/**
 * Dropdown lists that grow as people use them.
 *
 * Every dropdown with an "Other" choice reads its options from the dropdown_options table. Choosing "Other" and typing
 * a name adds that name to the list, so the next person (on any farm) can simply pick it. A name that is already on
 * the list is reused rather than added again: "Rain gun", "rain gun", " RAIN  GUN " and "rain-gun" are one option, and
 * typing the name of a built-in option ("Drip") picks that option.
 *
 * Records keep the option's value (a short key such as "drip" or "rain_gun"); screens show its label.
 * "other" always stays valid, so older records and the assistant's own records keep working.
 *
 * A new option is only written once the record that introduced it has been saved: resolve() queues it, and
 * BaseController::sendSuccess() calls flush(). A record that fails validation therefore leaves no stray option behind.
 */
class OptionLists {
    /**
     * key => noun (what one option is called on screen), table and column that store it, resource whose records use it,
     * built-in options [value, label] in the order they are shown.
     */
    public const LISTS = [
        'crop_activity_type' => ['noun' => 'activity type', 'table' => 'crop_activities', 'column' => 'type', 'resource' => 'crop_activities',
            'options' => [['land_prep', 'Soil preparation (ploughing, ridging)'], ['planting', 'Planting / sowing'], ['fertilizer', 'Fertilizer / manure'],
                          ['spray', 'Spraying (crop protection)'], ['irrigation', 'Irrigation'], ['weeding', 'Weeding']]],
        'crop_failure_reason' => ['noun' => 'reason the crop failed', 'table' => 'crops', 'column' => 'failure_reason', 'resource' => 'crops',
            'options' => [['drought', 'Drought / too little rain'], ['flood', 'Flooding or waterlogging'], ['pest', 'Pests'], ['disease', 'Disease'], ['hail', 'Hail or storm'],
                          ['poor_germination', 'Poor germination'], ['frost', 'Frost'], ['animals', 'Animals or theft']]],
        'cost_type' => ['noun' => 'cost type', 'table' => 'finance_transactions', 'column' => 'cost_type', 'resource' => 'finance_transactions',
            'options' => [['production', 'Production'], ['input', 'Inputs (seed, fertiliser, chemicals, feed)'], ['labour', 'Labour'], ['fuel', 'Fuel'], ['equipment', 'Equipment and repairs']]],
        'inventory_category' => ['noun' => 'stock category', 'table' => 'inventory_items', 'column' => 'category', 'resource' => 'inventory',
            'options' => [['seed', 'Seed'], ['fertilizer', 'Fertilizer'], ['chemical', 'Chemical'], ['feed', 'Feed'], ['veterinary', 'Veterinary'], ['fuel', 'Fuel'], ['tool', 'Tool']]],
        'irrigation_type' => ['noun' => 'irrigation type', 'table' => 'irrigation_systems', 'column' => 'type', 'resource' => 'irrigation_systems',
            'options' => [['drip', 'Drip'], ['sprinkler', 'Sprinkler'], ['flood', 'Flood']]],
        'scouting_category' => ['noun' => 'kind of finding', 'table' => 'scouting_observations', 'column' => 'category', 'resource' => 'scouting_observations',
            'options' => [['pest', 'Pest'], ['disease', 'Disease'], ['weed', 'Weeds'], ['nutrient', 'Nutrient problem'], ['water', 'Water stress']]],
        'scouting_action' => ['noun' => 'action', 'table' => 'scouting_observations', 'column' => 'action', 'resource' => 'scouting_observations',
            'options' => [['none', 'Nothing'], ['monitor', 'Keep watching'], ['spray', 'Spray'], ['remove', 'Remove plants'], ['irrigate', 'Irrigate'], ['fertilise', 'Fertilise']]],
        'market_type' => ['noun' => 'market type', 'table' => 'market_destinations', 'column' => 'type', 'resource' => 'market_destinations',
            'options' => [['local_market', 'Local market'], ['wholesaler', 'Wholesaler'], ['retailer', 'Retailer'], ['processor', 'Processor'], ['export', 'Export']]],
        'livestock_product' => ['noun' => 'product', 'table' => 'livestock_production', 'column' => 'product', 'resource' => 'livestock_production',
            'options' => [['milk', 'Milk'], ['eggs', 'Eggs'], ['meat', 'Meat'], ['wool', 'Wool']]],
        'treatment_route' => ['noun' => 'way of giving it', 'table' => 'animal_treatments', 'column' => 'route', 'resource' => 'animal_treatments',
            'options' => [['injection', 'Injection'], ['oral', 'By mouth'], ['topical', 'On the skin'], ['dip', 'Dip or spray'], ['pour_on', 'Pour-on']]],
        'death_cause' => ['noun' => 'cause', 'table' => 'animal_events', 'column' => 'cause', 'resource' => 'animal_events',
            'options' => [['disease', 'Disease'], ['injury', 'Injury'], ['predator', 'Predator'], ['old_age', 'Old age'], ['birth_complication', 'Birth complication'],
                          ['poisoning', 'Poisoning'], ['theft', 'Theft'], ['slaughter', 'Slaughter'], ['unknown', 'Unknown']]],
        'payment_method' => ['noun' => 'payment method', 'table' => 'invoice_payments', 'column' => 'method', 'resource' => 'invoice_payments',
            'options' => [['cash', 'Cash'], ['mobile_money', 'Mobile money'], ['bank', 'Bank transfer'], ['cheque', 'Cheque']]],
        'reminder_type' => ['noun' => 'kind of reminder', 'table' => 'reminders', 'column' => 'type', 'resource' => 'reminders',
            'options' => [['planting', 'Planting'], ['fertilizer', 'Fertiliser'], ['spray', 'Spraying'], ['irrigation', 'Irrigation'], ['vaccination', 'Vaccination']]],
        'land_use' => ['noun' => 'land use', 'table' => 'land_use_plans', 'column' => 'planned_use', 'resource' => 'land_use_plans',
            'options' => [['crop', 'Crop'], ['pasture', 'Pasture'], ['fallow', 'Fallow (resting)'], ['livestock', 'Livestock']]],
        'postharvest_handling' => ['noun' => 'kind of handling', 'table' => 'postharvest_records', 'column' => 'handling', 'resource' => 'postharvest_records',
            'options' => [['cleaning', 'Cleaning'], ['sorting', 'Sorting / grading'], ['washing', 'Washing'], ['drying', 'Drying'], ['curing', 'Curing'], ['cooling', 'Cooling']]],
    ];

    /** The catch-all value every list accepts. */
    public const OTHER = 'other';
    public const MAX_LABEL = 60;

    private static array $pending = [];
    private static array $cache = [];

    public static function exists(string $list): bool { return isset(self::LISTS[$list]); }

    /** "  Rain-gun  " -> "rain_gun": the key a label is stored under, also used to spot duplicates. */
    public static function key(string $label): string {
        $k = mb_strtolower(trim($label));
        $k = preg_replace('/[^\p{L}\p{N}]+/u', '_', $k);
        return mb_substr(trim($k, '_'), 0, 50);
    }

    /** A typed label tidied up: single spaces, first letter capital, no longer than MAX_LABEL. */
    public static function tidy(string $label): string {
        $l = trim(preg_replace('/\s+/u', ' ', $label));
        $l = mb_substr($l, 0, self::MAX_LABEL);
        return mb_strtoupper(mb_substr($l, 0, 1)) . mb_substr($l, 1);
    }

    /** All options of one list (built-in first, then those people added, alphabetically): [['value','label','builtin','id'], ...]. */
    public static function options(PDO $db, string $list): array {
        if (isset(self::$cache[$list])) return self::$cache[$list];
        $rows = [];
        try {
            $stmt = $db->prepare('SELECT id, value, label, is_builtin FROM dropdown_options WHERE list_key = ? ORDER BY is_builtin DESC, sort_order, label');
            $stmt->execute([$list]);
            $rows = array_map(function ($r) { return ['id' => (int)$r['id'], 'value' => $r['value'], 'label' => $r['label'], 'builtin' => (bool)$r['is_builtin']]; }, $stmt->fetchAll());
        } catch (PDOException $e) {
            if (!self::missingTable($e)) throw $e;
        }
        // A database that has not been migrated yet still offers the built-in options
        if (!$rows) foreach (self::LISTS[$list]['options'] as [$v, $l]) $rows[] = ['id' => null, 'value' => $v, 'label' => $l, 'builtin' => true];
        return self::$cache[$list] = $rows;
    }

    /** Every list at once, for the screens: list => ['noun' => ..., 'options' => [[value, label], ...]]. */
    public static function all(PDO $db): array {
        $out = [];
        $have = [];
        try {
            foreach ($db->query('SELECT list_key, id, value, label, is_builtin FROM dropdown_options ORDER BY is_builtin DESC, sort_order, label')->fetchAll() as $r) {
                $have[$r['list_key']][] = ['id' => (int)$r['id'], 'value' => $r['value'], 'label' => $r['label'], 'builtin' => (bool)$r['is_builtin']];
            }
        } catch (PDOException $e) {
            if (!self::missingTable($e)) throw $e;
        }
        foreach (self::LISTS as $key => $def) {
            $rows = $have[$key] ?? array_map(function ($o) { return ['id' => null, 'value' => $o[0], 'label' => $o[1], 'builtin' => true]; }, $def['options']);
            $out[$key] = ['noun' => $def['noun'], 'options' => $rows];
        }
        return $out;
    }

    /** The option of $list that $text means (by value or by label, ignoring case and punctuation), or null. */
    public static function find(PDO $db, string $list, string $text): ?array {
        $k = self::key($text);
        if ($k === '') return null;
        foreach (self::options($db, $list) as $o) {
            if ($o['value'] === $k || self::key($o['value']) === $k || self::key($o['label']) === $k) return $o;
        }
        foreach (self::$pending as $p) {
            if ($p['list'] === $list && $p['value'] === $k) return ['id' => null, 'value' => $p['value'], 'label' => $p['label'], 'builtin' => false];
        }
        return null;
    }

    /**
     * The value to store for one dropdown answer.
     *   $value  what was chosen: an option's value, or "other"
     *   $typed  the name typed after choosing "Other" (may be empty)
     * Returns the stored value, or throws InvalidArgumentException with a message meant for the person.
     */
    public static function resolve(PDO $db, string $list, $value, $typed, ?int $userId): string {
        if (!self::exists($list)) throw new InvalidArgumentException("Unknown list {$list}.");
        $value = trim((string)$value);
        $typed = trim((string)$typed);
        $noun = self::LISTS[$list]['noun'];

        if ($value === self::OTHER || ($value === '' && $typed !== '')) {
            if ($typed === '' || self::key($typed) === self::OTHER) return self::OTHER;          // plain "Other", as before
            $label = self::tidy($typed);
            $key = self::key($label);
            if ($key === '' || mb_strlen($key) < 2) throw new InvalidArgumentException("Type a name for the new {$noun} (at least 2 letters).");
            $hit = self::find($db, $list, $label);
            if ($hit) return $hit['value'];                                                      // already on the list: reuse it
            self::$pending[] = ['list' => $list, 'value' => $key, 'label' => $label, 'user' => $userId];
            return $key;
        }
        $hit = null;
        foreach (self::options($db, $list) as $o) if ($o['value'] === $value) { $hit = $o; break; }
        if (!$hit) $hit = self::find($db, $list, $value);                                        // "Drip" or "DRIP" for "drip"
        if (!$hit) throw new InvalidArgumentException("\"{$value}\" is not on the {$noun} list. Choose Other to add it.");
        return $hit['value'];
    }

    /** Save the options that records saved in this request introduced. Safe to call more than once. */
    public static function flush(?PDO $db = null): void {
        if (!self::$pending) return;
        $db = $db ?: getDbConnection();
        $ins = $db->prepare('INSERT INTO dropdown_options (list_key, value, label, is_builtin, sort_order, created_by) VALUES (?, ?, ?, 0, 1000, ?)');
        foreach (self::$pending as $p) {
            try {
                $ins->execute([$p['list'], $p['value'], $p['label'], $p['user']]);
                if (class_exists('Middleware') && $p['user']) {
                    Middleware::logAudit($p['user'], 'OPTION_ADD', (int)$db->lastInsertId(), "Added \"{$p['label']}\" to the " . self::LISTS[$p['list']]['noun'] . ' list');
                }
            } catch (PDOException $e) {
                // Someone added the same option a moment earlier (the unique keys caught it): theirs is the same option
                if ($e->getCode() !== '23000') throw $e;
            }
        }
        self::$pending = [];
        self::$cache = [];
    }

    /** A database that has not had migration v15 yet: the built-in options still work, nothing can be added. */
    private static function missingTable(PDOException $e): bool { return $e->getCode() === '42S02'; }

    /** Forget queued options (a request that failed after resolving). */
    public static function discard(): void { self::$pending = []; }

    /** How many records use one option, so an option in use is never removed. */
    public static function usage(PDO $db, string $list, string $value): int {
        $d = self::LISTS[$list];
        $stmt = $db->prepare("SELECT COUNT(*) FROM `{$d['table']}` WHERE `{$d['column']}` = ?");
        $stmt->execute([$value]);
        return (int)$stmt->fetchColumn();
    }

    /** Put the built-in options in the table (and leave anything people added alone). Used by the migration. */
    public static function seed(PDO $db): int {
        $ins = $db->prepare('INSERT IGNORE INTO dropdown_options (list_key, value, label, is_builtin, sort_order) VALUES (?, ?, ?, 1, ?)');
        $n = 0;
        foreach (self::LISTS as $key => $def) {
            foreach ($def['options'] as $i => [$v, $l]) { $ins->execute([$key, $v, $l, ($i + 1) * 10]); $n += $ins->rowCount(); }
        }
        self::$cache = [];
        return $n;
    }
}
