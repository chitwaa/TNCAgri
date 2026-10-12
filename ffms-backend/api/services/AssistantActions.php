<?php
/**
 * Prepared work: a change the system has worked out, waiting for a person to confirm it.
 *
 * Three things prepare work, and all of them end up here:
 *   - Sprout, when someone asks it to do something ("we sprayed the tomatoes with 2 kg of Mancozeb"). The model may only call
 *     the propose_* tools below; the proposal belongs to that person and that conversation.
 *   - The Autopilot (services/Autopilot.php), when the farm's rules find something to act on (irrigate now, stock running out,
 *     a good spraying day). These belong to the farm: anyone on it whose role may do that kind of thing can confirm them.
 *   - Photo diagnosis (services/ActionPlans.php), which turns a diagnosed photo into a plan of several steps.
 *
 * Nothing is saved when work is prepared. A proposal is checked (names resolve to exactly one record the person can reach,
 * quantities make sense, the role allows it), stored in assistant_actions and shown as a card saying exactly what would
 * happen. Only Confirm runs it, through the same controllers as the normal pages, so the role check and the farm scope
 * apply again for whoever confirms. Every confirmed change is written to the audit log. Chat proposals expire after
 * 30 minutes; farm proposals carry their own expiry (yesterday's "irrigate now" is no use today). There is no edit and no delete.
 */

require_once __DIR__ . '/AssistantTools.php';
foreach (['Supplier', 'Irrigation', 'Vision'] as $c) {
    require_once __DIR__ . "/../controllers/{$c}Controller.php";
}

final class AssistantActions {
    private const EXPIRES_MINUTES = 30;
    private const MAX_PER_TURN = 5;

    /** What a person needs to be allowed to do for each kind of change: [RBAC resource, action]. */
    public const RIGHTS = [
        'crop_activity'  => ['crop_activities', 'create'],
        'task'           => ['employee_tasks', 'create'],
        'stock_change'   => ['inventory', 'stock_movement'],
        'harvest'        => ['harvests', 'create'],
        'expense'        => ['finance_transactions', 'create'],
        'reminder'       => ['reminders', 'create'],
        'purchase_order' => ['purchase_orders', 'create'],
        'pest_report'    => ['pest_disease_reports', 'create'],
        'irrigation'     => ['irrigation_schedules', 'create'],
    ];

    /** Proposals made while answering the current request; the controller turns them into cards. */
    public static array $made = [];
    public static ?int $conversationId = null;

    private const TYPE_LABEL = ['spray' => 'Spray', 'fertilizer' => 'Fertiliser', 'weeding' => 'Weeding', 'other' => 'Activity'];
    private const REMINDER_TYPES = ['planting', 'fertilizer', 'spray', 'irrigation', 'vaccination', 'other'];

    // ── The tools offered to the model ───────────────────────────────────────

    /** Same shape as AssistantTools::all(): name => [resource, action, description, params, money?, handler]. */
    public static function tools(): array {
        $farm = ['type' => 'string', 'description' => 'Optional farm name, only needed when the person has more than one farm.'];
        $date = ['type' => 'string', 'description' => 'Date as YYYY-MM-DD. Leave out for today.'];
        $note = 'Prepares the change only: nothing is saved until the person taps Confirm on the card. ';
        return [
            'propose_crop_activity' => ['crop_activities', 'create',
                $note . 'Record a spray, fertiliser application, weeding or other activity on a crop, optionally using stock (for example "we sprayed the tomatoes with Mancozeb, 2 litres").',
                ['type' => 'object', 'properties' => [
                    'crop' => ['type' => 'string', 'description' => 'Crop name, e.g. tomatoes'],
                    'type' => ['type' => 'string', 'enum' => ['spray', 'fertilizer', 'weeding', 'other']],
                    'date' => $date,
                    'notes' => ['type' => 'string', 'description' => 'Short note, e.g. the product and rate'],
                    'product' => ['type' => 'string', 'description' => 'Optional inventory item used (name or part of it)'],
                    'quantity' => ['type' => 'number', 'description' => 'Amount of the product used, in the stock unit. Required when a product is given.'],
                    'farm' => $farm], 'required' => ['crop', 'type']], false,
                function ($u, $a) { return self::propose($u, 'crop_activity', $a); }],

            'propose_task' => ['employee_tasks', 'create',
                $note . 'Assign a task to a team member (for example "ask Agnes to weed the home plot on Friday").',
                ['type' => 'object', 'properties' => [
                    'employee' => ['type' => 'string', 'description' => 'Employee name (part of it is enough)'],
                    'description' => ['type' => 'string', 'description' => 'What needs doing'],
                    'date' => ['type' => 'string', 'description' => 'Due date as YYYY-MM-DD. Leave out for today.'],
                    'farm' => $farm], 'required' => ['employee', 'description']], false,
                function ($u, $a) { return self::propose($u, 'task', $a); }],

            'propose_stock_change' => ['inventory', 'stock_movement',
                $note . 'Record stock being used up, or stock received, for an inventory item.',
                ['type' => 'object', 'properties' => [
                    'item' => ['type' => 'string', 'description' => 'Inventory item name (part of it is enough)'],
                    'direction' => ['type' => 'string', 'enum' => ['use', 'restock']],
                    'quantity' => ['type' => 'number', 'description' => 'Amount in the stock unit'],
                    'note' => ['type' => 'string'],
                    'date' => $date,
                    'farm' => $farm], 'required' => ['item', 'direction', 'quantity']], false,
                function ($u, $a) { return self::propose($u, 'stock_change', $a); }],

            'propose_harvest' => ['harvests', 'create',
                $note . 'Record a harvest of a crop. By default this marks the crop as harvested; set final to false for one pick of several (e.g. weekly tomato picks). A store can be named to put the produce straight into it.',
                ['type' => 'object', 'properties' => [
                    'crop' => ['type' => 'string', 'description' => 'Crop name, e.g. maize'],
                    'quantity_kg' => ['type' => 'number', 'description' => 'Kilograms harvested'],
                    'losses_kg' => ['type' => 'number', 'description' => 'Kilograms lost, if mentioned'],
                    'grade' => ['type' => 'string', 'description' => 'Grade, if mentioned (default Grade A)'],
                    'store' => ['type' => 'string', 'description' => 'Optional store (warehouse) name to put the produce in'],
                    'final' => ['type' => 'boolean', 'description' => 'False when more picks of this crop are still to come'],
                    'date' => $date,
                    'farm' => $farm], 'required' => ['crop', 'quantity_kg']], false,
                function ($u, $a) { return self::propose($u, 'harvest', $a); }],

            'propose_expense' => ['finance_transactions', 'create',
                $note . 'Log an expense (for example "we paid K450 for fuel").',
                ['type' => 'object', 'properties' => [
                    'description' => ['type' => 'string', 'description' => 'What it was for'],
                    'amount' => ['type' => 'number', 'description' => 'Amount in Zambian kwacha'],
                    'category' => ['type' => 'string', 'description' => 'Short category such as fuel, labour, seed, fertiliser, transport, repairs, other'],
                    'date' => $date,
                    'crop' => ['type' => 'string', 'description' => 'Optional crop this cost belongs to'],
                    'farm' => $farm], 'required' => ['description', 'amount']], true,
                function ($u, $a) { return self::propose($u, 'expense', $a); }],

            'propose_reminder' => ['reminders', 'create',
                $note . 'Put a reminder on the farm calendar (for example "remind me to top-dress the maize with urea next Monday", "spray the tomatoes every 7 days").',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string', 'description' => 'What to remember, in a few words'],
                    'type' => ['type' => 'string', 'enum' => self::REMINDER_TYPES],
                    'date' => ['type' => 'string', 'description' => 'Due date as YYYY-MM-DD'],
                    'repeat_days' => ['type' => 'integer', 'description' => 'Repeat every N days, if asked'],
                    'crop' => ['type' => 'string', 'description' => 'The crop it is about, when it is about one (this also settles which farm)'],
                    'farm' => $farm], 'required' => ['title', 'date']], false,
                function ($u, $a) { return self::propose($u, 'reminder', $a); }],

            'propose_purchase_order' => ['purchase_orders', 'create',
                $note . 'Raise a purchase order with a supplier (for example "order 50 kg of urea from Agro Supplies at K28 a kg"). The supplier must already be registered.',
                ['type' => 'object', 'properties' => [
                    'supplier' => ['type' => 'string', 'description' => 'Supplier name (part of it is enough)'],
                    'item' => ['type' => 'string', 'description' => 'What is being bought'],
                    'quantity' => ['type' => 'number'],
                    'unit_cost' => ['type' => 'number', 'description' => 'Price per unit in kwacha. If not given, the last price paid to this supplier for this item is used, if there is one.'],
                    'farm' => $farm], 'required' => ['supplier', 'item', 'quantity']], false,
                function ($u, $a) { return self::propose($u, 'purchase_order', $a); }],

            'propose_pest_report' => ['pest_disease_reports', 'create',
                $note . 'Report a pest or disease seen on a field (for example "there is fall armyworm on Maize Block A, quite bad"). A follow-up check is set from the knowledge base.',
                ['type' => 'object', 'properties' => [
                    'field' => ['type' => 'string', 'description' => 'Field name (part of it is enough)'],
                    'name' => ['type' => 'string', 'description' => 'Pest or disease name'],
                    'type' => ['type' => 'string', 'enum' => ['pest', 'disease']],
                    'severity' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
                    'date' => $date,
                    'note' => ['type' => 'string']], 'required' => ['field', 'name', 'type']], false,
                function ($u, $a) { return self::propose($u, 'pest_report', $a); }],
        ];
    }

    // ── Resolving names to exactly one record ──────────────────────────────────

    private static function date($v): string {
        $v = trim((string)$v);
        if ($v === '') return date('Y-m-d');
        $d = DateTime::createFromFormat('Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new RuntimeException('The date must be given as YYYY-MM-DD.');
        return $v;
    }
    public static function nice(string $ymd): string {
        if ($ymd === date('Y-m-d')) return 'today (' . date('j M') . ')';
        if ($ymd === date('Y-m-d', strtotime('+1 day'))) return 'tomorrow (' . date('j M', strtotime($ymd)) . ')';
        return date('D j M Y', strtotime($ymd));
    }
    public static function num(float $n): string { return rtrim(rtrim(number_format($n, 2, '.', ','), '0'), '.'); }

    /** Exactly one record, or an error that tells the model what to ask. $prefer is a list of tie-breakers tried in order. */
    private static function pick(array $rows, string $what, string $name, callable $label, array $prefer = []): array {
        if (!$rows) throw new RuntimeException("No {$what} matching \"{$name}\" was found among this person's records.");
        foreach ($prefer as $fn) {
            if (count($rows) === 1) break;
            $kept = array_values(array_filter($rows, $fn));
            if ($kept) $rows = $kept;
        }
        if (count($rows) > 1) {
            $options = implode('; ', array_map($label, array_slice($rows, 0, 6)));
            throw new RuntimeException("More than one {$what} matches \"{$name}\": {$options}. Ask the person which one they mean.");
        }
        return $rows[0];
    }

    private static function cropRow(array $u, string $name, ?string $farm): array {
        $rows = AssistantTools::call('CropController', 'listCrops', ['search' => $name, 'farm_id' => AssistantTools::farmId($u, $farm)]) ?: [];
        return self::pick($rows, 'crop', $name,
            function ($r) { return $r['crop_name'] . ' in ' . $r['field_name'] . ' (' . $r['status'] . ')'; },
            [function ($r) { return $r['status'] === 'growing'; }, function ($r) { return $r['status'] === 'planned'; }]);
    }
    private static function itemRow(array $u, string $name, ?int $farmId): array {
        $rows = AssistantTools::call('InventoryController', 'listInventory', ['search' => $name, 'farm_id' => $farmId]) ?: [];
        return self::pick($rows, 'stock item', $name, function ($r) { return $r['item_name'] . ' (' . self::num((float)$r['quantity']) . ' ' . $r['unit'] . ')'; },
            [function ($r) use ($name) { return strcasecmp($r['item_name'], $name) === 0; }, function ($r) use ($name) { return stripos($r['item_name'], $name) === 0; }]);
    }
    private static function employeeRow(array $u, string $name, ?string $farm): array {
        $rows = AssistantTools::call('LabourController', 'listEmployees', ['search' => $name, 'farm_id' => AssistantTools::farmId($u, $farm)]) ?: [];
        return self::pick($rows, 'team member', $name, function ($r) { return $r['name'] . (!empty($r['role']) ? ' (' . $r['role'] . ')' : ''); },
            [function ($r) use ($name) { return stripos($r['name'], $name) === 0; }]);
    }
    private static function supplierRow(array $u, string $name, ?string $farm): array {
        $rows = AssistantTools::call('SupplierController', 'listSuppliers', ['search' => $name, 'farm_id' => AssistantTools::farmId($u, $farm)]) ?: [];
        return self::pick($rows, 'supplier', $name, function ($r) { return $r['name']; },
            [function ($r) use ($name) { return strcasecmp($r['name'], $name) === 0; }, function ($r) use ($name) { return stripos($r['name'], $name) === 0; }]);
    }
    private static function fieldRow(array $u, string $name): array {
        $st = getDbConnection()->prepare('SELECT f.id, f.name, f.farm_id, fm.name AS farm_name FROM fields f JOIN farms fm ON fm.id = f.farm_id WHERE f.name LIKE ? AND ' . Scope::sql($u, 'f.farm_id') . ' ORDER BY f.name LIMIT 8');
        $st->execute(['%' . $name . '%']);
        return self::pick($st->fetchAll(), 'field', $name, function ($r) { return $r['name'] . ' (' . $r['farm_name'] . ')'; },
            [function ($r) use ($name) { return strcasecmp($r['name'], $name) === 0; }]);
    }
    private static function warehouseRow(array $u, string $name, int $farmId): array {
        $st = getDbConnection()->prepare('SELECT id, name, capacity_kg FROM warehouses WHERE farm_id = ? AND name LIKE ? ORDER BY name');
        $st->execute([$farmId, '%' . $name . '%']);
        return self::pick($st->fetchAll(), 'store', $name, function ($r) { return $r['name']; }, [function ($r) use ($name) { return strcasecmp($r['name'], $name) === 0; }]);
    }
    /** The one farm a change belongs to: the crop's, the named one, or the person's only farm. */
    private static function expenseFarm(array $u, ?string $farm, ?array $crop): array {
        if ($crop) { $fid = Scope::farmOf('crop', (int)$crop['id']); if ($fid) return [$fid, $crop['farm_name'] ?? '']; }
        $rows = getDbConnection()->query('SELECT id, name FROM farms WHERE ' . Scope::sql($u, 'id') . ' ORDER BY name')->fetchAll();
        if ($farm) { foreach ($rows as $r) if (stripos($r['name'], $farm) !== false) return [(int)$r['id'], $r['name']]; }
        if (count($rows) === 1) return [(int)$rows[0]['id'], $rows[0]['name']];
        throw new RuntimeException('Which farm is this for? ' . implode(' or ', array_column($rows, 'name')) . '. If it is about a crop, give the crop and the farm follows from it; otherwise look it up or ask.');
    }
    /** The last price this farm paid for something like this item, from earlier purchase orders: [unit cost, supplier id] or null. */
    public static function lastPrice(int $farmId, string $item, ?int $supplierId = null): ?array {
        $words = array_values(array_filter(preg_split('/[^a-z0-9]+/i', strtolower($item)), function ($w) { return strlen($w) >= 4; }));
        if (!$words) return null;
        $st = getDbConnection()->prepare('SELECT unit_cost, supplier_id, item_description FROM purchase_orders WHERE farm_id = ? AND LOWER(item_description) LIKE ?' . ($supplierId ? ' AND supplier_id = ' . (int)$supplierId : '') . ' ORDER BY order_date DESC, id DESC LIMIT 1');
        $st->execute([$farmId, '%' . $words[0] . '%']);
        $r = $st->fetch();
        return $r ? [(float)$r['unit_cost'], (int)$r['supplier_id']] : null;
    }

    // ── Preparing a proposal from a conversation ───────────────────────────────

    private static function propose(array $u, string $action, array $a): array {
        if (count(self::$made) >= self::MAX_PER_TURN) throw new RuntimeException('Only a few changes can be prepared at a time. Ask the person to confirm these first.');
        if (!self::$conversationId) throw new RuntimeException('Changes cannot be prepared from here.');
        [$title, $lines, $args, $farmId] = self::prepare($u, $action, $a) + [3 => null];

        $id = self::store(['user_id' => $u['id'], 'conversation_id' => self::$conversationId, 'farm_id' => $farmId, 'source' => 'sprout',
                           'action' => $action, 'title' => $title, 'lines' => $lines, 'args' => $args]);
        self::$made[] = ['id' => $id, 'action' => $action, 'title' => $title, 'lines' => $lines, 'status' => 'pending'];
        return ['proposal_id' => $id, 'title' => $title, 'would_do' => $lines, 'status' => 'awaiting_confirmation',
                'instruction' => 'NOT SAVED YET. The person must tap Confirm on the card shown under your reply (or Confirm all when there are several). Say in one or two sentences what you prepared and ask them to confirm. Never say it is done or saved.'];
    }

    /** @return array [title, preview lines, args to run on confirm, farm id] */
    private static function prepare(array $u, string $action, array $a): array {
        $date = self::date($a['date'] ?? '');
        switch ($action) {
            case 'crop_activity':
                $crop = self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null);
                $farmId = Scope::farmOf('crop', (int)$crop['id']);
                $type = array_key_exists($a['type'] ?? '', self::TYPE_LABEL) ? $a['type'] : 'other';
                $notes = trim((string)($a['notes'] ?? ''));
                $title = self::TYPE_LABEL[$type] . ' on ' . $crop['crop_name'];
                $lines = [self::TYPE_LABEL[$type] . ' on ' . $crop['crop_name'] . ' (' . $crop['field_name'] . ', ' . $crop['farm_name'] . ')', 'Date: ' . self::nice($date)];
                $args = ['crop_id' => (int)$crop['id'], 'type' => $type, 'date' => $date, 'notes' => $notes ?: null, 'crop_name' => $crop['crop_name']];
                if (trim((string)($a['product'] ?? '')) !== '') {
                    if (!RBAC::allows($u['role'], 'inventory', 'stock_movement')) throw new RuntimeException('This person may not record stock use, so the product cannot be deducted. Prepare the activity without a product.');
                    $item = self::itemRow($u, trim((string)$a['product']), $farmId);
                    $qty = (float)($a['quantity'] ?? 0);
                    if ($qty <= 0) throw new RuntimeException('How much of ' . $item['item_name'] . ' was used? A quantity is needed.');
                    if ($qty > (float)$item['quantity']) throw new RuntimeException('Only ' . self::num((float)$item['quantity']) . ' ' . $item['unit'] . ' of ' . $item['item_name'] . ' is in stock.');
                    $args += ['item_id' => (int)$item['id'], 'quantity' => $qty];
                    $lines[] = 'Uses ' . self::num($qty) . ' ' . $item['unit'] . ' of ' . $item['item_name'] . ': stock ' . self::num((float)$item['quantity']) . ' → ' . self::num((float)$item['quantity'] - $qty) . ' ' . $item['unit'];
                }
                if ($notes !== '') $lines[] = 'Note: ' . $notes;
                return [$title, $lines, $args, $farmId];

            case 'task':
                $emp = self::employeeRow($u, trim((string)$a['employee']), $a['farm'] ?? null);
                $desc = trim((string)$a['description']);
                if ($desc === '') throw new RuntimeException('What is the task?');
                return ['Task for ' . $emp['name'], ['Task for ' . $emp['name'] . ': ' . $desc, 'Due: ' . self::nice($date)],
                        ['employee_id' => (int)$emp['id'], 'date' => $date, 'description' => mb_substr($desc, 0, 200), 'employee_name' => $emp['name']], Scope::farmOf('employee', (int)$emp['id'])];

            case 'stock_change':
                $item = self::itemRow($u, trim((string)$a['item']), AssistantTools::farmId($u, $a['farm'] ?? null));
                $qty = (float)($a['quantity'] ?? 0);
                if ($qty <= 0) throw new RuntimeException('The quantity must be more than zero.');
                $use = ($a['direction'] ?? '') === 'use';
                $now = (float)$item['quantity'];
                if ($use && $qty > $now) throw new RuntimeException('Only ' . self::num($now) . ' ' . $item['unit'] . ' of ' . $item['item_name'] . ' is in stock.');
                $after = $use ? $now - $qty : $now + $qty;
                $note = trim((string)($a['note'] ?? ''));
                $lines = [($use ? 'Use ' : 'Add ') . self::num($qty) . ' ' . $item['unit'] . ' of ' . $item['item_name'], 'Stock: ' . self::num($now) . ' → ' . self::num($after) . ' ' . $item['unit'], 'Date: ' . self::nice($date)];
                if ($note !== '') $lines[] = 'Note: ' . $note;
                return [($use ? 'Use ' : 'Add ') . $item['item_name'], $lines,
                        ['item_id' => (int)$item['id'], 'type' => $use ? 'stock_out' : 'stock_in', 'quantity' => $qty, 'date' => $date, 'note' => ($note ?: ($use ? 'Used' : 'Received')) . ' (recorded by Sprout)', 'item_name' => $item['item_name']],
                        (int)$item['farm_id']];

            case 'harvest':
                $crop = self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null);
                $farmId = Scope::farmOf('crop', (int)$crop['id']);
                $kg = (float)($a['quantity_kg'] ?? 0);
                if ($kg <= 0) throw new RuntimeException('How many kilograms were harvested?');
                $loss = max(0, (float)($a['losses_kg'] ?? 0));
                $grade = trim((string)($a['grade'] ?? '')) ?: 'Grade A';
                $final = !array_key_exists('final', $a) || !empty($a['final']);
                $args = ['crop_id' => (int)$crop['id'], 'harvest_date' => $date, 'quantity_kg' => $kg, 'losses_kg' => $loss, 'grade' => $grade, 'crop_name' => $crop['crop_name'], 'final' => $final];
                $lines = ['Harvest of ' . $crop['crop_name'] . ' (' . $crop['field_name'] . ', ' . $crop['farm_name'] . ')', self::num($kg) . ' kg · ' . $grade . ($loss > 0 ? ' · losses ' . self::num($loss) . ' kg' : ''), 'Date: ' . self::nice($date)];
                if (trim((string)($a['store'] ?? '')) !== '') {
                    $w = self::warehouseRow($u, trim((string)$a['store']), (int)$farmId);
                    $args['warehouse_id'] = (int)$w['id'];
                    $lines[] = self::num($kg - $loss) . ' kg goes into ' . $w['name'];
                }
                if (($crop['status'] ?? '') !== 'growing') $lines[] = 'Note: this crop is currently marked "' . $crop['status'] . '".';
                $lines[] = $final ? 'This also marks the crop as harvested.' : 'More picks are expected, so the crop stays growing.';
                return ['Harvest ' . $crop['crop_name'], $lines, $args, $farmId];

            case 'expense':
                $amount = (float)($a['amount'] ?? 0);
                if ($amount <= 0) throw new RuntimeException('The amount must be more than zero.');
                $desc = trim((string)$a['description']);
                if ($desc === '') throw new RuntimeException('What was the expense for?');
                $crop = !empty($a['crop']) ? self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null) : null;
                [$farmId, $farmName] = self::expenseFarm($u, $a['farm'] ?? null, $crop);
                $cat = mb_strtolower(trim((string)($a['category'] ?? ''))) ?: 'other';
                $lines = ['Expense of K ' . number_format($amount, 2) . ': ' . $desc, 'Category: ' . $cat . ' · Farm: ' . $farmName . ($crop ? ' · Crop: ' . $crop['crop_name'] : ''), 'Date: ' . self::nice($date)];
                return ['Expense: K ' . self::num($amount), $lines, ['farm_id' => $farmId, 'type' => 'expense', 'category' => mb_substr($cat, 0, 60), 'amount' => $amount, 'date' => $date, 'description' => mb_substr($desc, 0, 250), 'crop_id' => $crop ? (int)$crop['id'] : null], $farmId];

            case 'reminder':
                $title = trim((string)($a['title'] ?? ''));
                if ($title === '') throw new RuntimeException('What should the reminder say?');
                $crop = !empty($a['crop']) ? self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null) : null;
                [$farmId, $farmName] = self::expenseFarm($u, $a['farm'] ?? null, $crop);
                $type = in_array($a['type'] ?? '', self::REMINDER_TYPES, true) ? $a['type'] : 'other';
                $repeat = !empty($a['repeat_days']) ? max(1, min(730, (int)$a['repeat_days'])) : null;
                $lines = ['Reminder: ' . $title, 'Due: ' . self::nice($date) . ($repeat ? ' · repeats every ' . $repeat . ' days' : ''), 'Farm: ' . $farmName . ($crop ? ' · Crop: ' . $crop['crop_name'] : '')];
                return ['Reminder: ' . mb_substr($title, 0, 60), $lines, ['farm_id' => $farmId, 'type' => $type, 'title' => mb_substr($title, 0, 150), 'due_date' => $date, 'crop_id' => $crop ? (int)$crop['id'] : null, 'field_id' => $crop ? (int)$crop['field_id'] : null, 'repeat_days' => $repeat], $farmId];

            case 'purchase_order':
                $sup = self::supplierRow($u, trim((string)$a['supplier']), $a['farm'] ?? null);
                $farmId = Scope::farmOf('supplier', (int)$sup['id']);
                $item = trim((string)($a['item'] ?? ''));
                if ($item === '') throw new RuntimeException('What is being ordered?');
                $qty = (float)($a['quantity'] ?? 0);
                if ($qty <= 0) throw new RuntimeException('How much should be ordered?');
                $cost = isset($a['unit_cost']) && (float)$a['unit_cost'] > 0 ? (float)$a['unit_cost'] : null;
                $basis = 'as given';
                if ($cost === null) { $lp = self::lastPrice((int)$farmId, $item, (int)$sup['id']); if (!$lp) throw new RuntimeException('What price per unit? There is no earlier order of this item from ' . $sup['name'] . ' to copy the price from.'); $cost = $lp[0]; $basis = 'last price paid'; }
                $lines = ['Order ' . self::num($qty) . ' × ' . $item . ' from ' . $sup['name'], 'At K ' . number_format($cost, 2) . ' each (' . $basis . ') = K ' . number_format($qty * $cost, 2), 'Status: pending (nothing is paid until the order is marked paid)'];
                return ['Order ' . mb_substr($item, 0, 50), $lines, ['supplier_id' => (int)$sup['id'], 'item_description' => mb_substr($item, 0, 255), 'quantity' => $qty, 'unit_cost' => round($cost, 2), 'order_date' => date('Y-m-d'), 'supplier_name' => $sup['name']], $farmId];

            case 'pest_report':
                $field = self::fieldRow($u, trim((string)$a['field']));
                $name = trim((string)($a['name'] ?? ''));
                if ($name === '') throw new RuntimeException('Which pest or disease?');
                $sev = in_array($a['severity'] ?? '', ['low', 'medium', 'high'], true) ? $a['severity'] : 'medium';
                $type = ($a['type'] ?? '') === 'disease' ? 'disease' : 'pest';
                $lines = [ucfirst($type) . ': ' . $name . ' on ' . $field['name'] . ' (' . $field['farm_name'] . ')', 'Severity: ' . $sev . ' · seen ' . self::nice($date), 'A follow-up check is set from the knowledge base' . ($sev === 'high' ? ' · the owner, managers and agronomists are alerted' : '')];
                $note = trim((string)($a['note'] ?? ''));
                if ($note !== '') $lines[] = 'Note: ' . $note;
                return ['Report ' . mb_substr($name, 0, 50), $lines, ['type' => $type, 'name' => mb_substr($name, 0, 150), 'severity' => $sev, 'date' => $date, 'field_id' => (int)$field['id'], 'control_measure' => $note ?: null, 'set_followup' => 1], (int)$field['farm_id']];
        }
        throw new RuntimeException('Unknown action.');
    }

    // ── Storing prepared work (from any source) ────────────────────────────────

    /**
     * Store one proposal. $p: action, title, lines, args, and optionally user_id + conversation_id (a person's chat proposal)
     * or farm_id alone (farm work anyone entitled may confirm), source, plan_id, dedupe_key, reason, expires_at.
     */
    public static function store(array $p): int {
        $db = getDbConnection();
        $db->prepare('INSERT INTO assistant_actions (user_id, conversation_id, farm_id, source, plan_id, dedupe_key, action, title, args, preview, reason, expires_at)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$p['user_id'] ?? null, $p['conversation_id'] ?? null, $p['farm_id'] ?? null, $p['source'] ?? 'sprout', $p['plan_id'] ?? null, $p['dedupe_key'] ?? null,
                       $p['action'], mb_substr((string)$p['title'], 0, 160), json_encode($p['args'], JSON_UNESCAPED_UNICODE), json_encode(array_values($p['lines']), JSON_UNESCAPED_UNICODE),
                       isset($p['reason']) ? mb_substr((string)$p['reason'], 0, 600) : null, $p['expires_at'] ?? null]);
        return (int)$db->lastInsertId();
    }

    /** Was this exact piece of work already prepared (whatever became of it)? Dismissed work does not come back. */
    public static function exists(string $dedupeKey): bool {
        $st = getDbConnection()->prepare('SELECT 1 FROM assistant_actions WHERE dedupe_key = ? LIMIT 1');
        $st->execute([$dedupeKey]);
        return (bool)$st->fetchColumn();
    }

    /** Mark farm work whose moment has passed as expired. */
    public static function expireOld(): int {
        return (int)getDbConnection()->exec("UPDATE assistant_actions SET status = 'expired', decided_at = NOW() WHERE status = 'pending' AND expires_at IS NOT NULL AND expires_at < NOW()");
    }

    // ── Confirming, cancelling, showing ────────────────────────────────────────

    private static function run(string $class, string $method, array $body, array $args = []) {
        $o = new $class();
        $o->internal = true;
        $o->bodyOverride = $body;
        try { $o->$method(...$args); }
        catch (InternalResult $r) { if ($r->isError()) throw new RuntimeException($r->getMessage()); return $r->data; }
        return null;
    }

    private static function isExpired(array $row): bool {
        if ($row['status'] !== 'pending') return false;
        if (!empty($row['expires_at'])) return strtotime($row['expires_at']) < time();
        return strtotime($row['created_at']) < time() - self::EXPIRES_MINUTES * 60;
    }

    /** May this person act on this proposal? Their own chat proposal, or farm work on a farm they belong to that their role may do. */
    private static function mayDecide(array $u, array $row): bool {
        if ($row['user_id'] !== null) return (int)$row['user_id'] === (int)$u['id'];
        if (!$row['farm_id'] || !Scope::hasFarm($u, (int)$row['farm_id'])) return false;
        $r = self::RIGHTS[$row['action']] ?? null;
        return $r && RBAC::allows($u['role'], $r[0], $r[1]);
    }

    private static function load(array $u, int $id): array {
        $st = getDbConnection()->prepare('SELECT * FROM assistant_actions WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row || !self::mayDecide($u, $row)) throw new RuntimeException('That change was not found.');
        if (self::isExpired($row)) {
            getDbConnection()->prepare("UPDATE assistant_actions SET status = 'expired', decided_at = NOW() WHERE id = ?")->execute([$id]);
            $row['status'] = 'expired';
        }
        return $row;
    }

    /**
     * The values a person may adjust on a card before confirming (a quantity, who does the work), declared by whoever
     * prepared it in args['_editable']. Anything else in $override is ignored; numbers are checked against their limits.
     */
    private static function applyOverride(array $a, array $override): array {
        foreach ($a['_editable'] ?? [] as $key => $spec) {
            if (!array_key_exists($key, $override)) continue;
            $v = $override[$key];
            if (($spec['type'] ?? '') === 'number') {
                if ($v === '' || $v === null) { if (!empty($spec['required'])) throw new RuntimeException(($spec['label'] ?? $key) . ' is needed.'); $a[$key] = null; continue; }
                if (!is_numeric($v)) throw new RuntimeException(($spec['label'] ?? $key) . ' must be a number.');
                $v = (float)$v;
                if (isset($spec['min']) && $v < (float)$spec['min']) throw new RuntimeException(($spec['label'] ?? $key) . ' must be at least ' . self::num((float)$spec['min']) . '.');
                if (isset($spec['max']) && $v > (float)$spec['max']) throw new RuntimeException(($spec['label'] ?? $key) . ' can be at most ' . self::num((float)$spec['max']) . '.');
                $a[$key] = $v;
            } elseif (($spec['type'] ?? '') === 'select') {
                $ids = array_map(function ($o) { return (string)$o[0]; }, $spec['options'] ?? []);
                if ($v === '' || $v === null) { $a[$key] = null; continue; }
                if (!in_array((string)$v, $ids, true)) throw new RuntimeException('That choice is not available.');
                $a[$key] = (int)$v;
                foreach ($spec['options'] as $o) if ((string)$o[0] === (string)$v && isset($spec['name_key'])) $a[$spec['name_key']] = $o[1];
            } elseif (($spec['type'] ?? '') === 'date') {
                $a[$key] = self::date((string)$v);
            }
        }
        return $a;
    }

    /** Carry out one change through the normal controllers. Returns the summary lines, or null when the step was skipped. */
    private static function execute(string $action, array $a): ?array {
        switch ($action) {
            case 'crop_activity':
                $body = ['type' => $a['type'], 'date' => $a['date'], 'notes' => $a['notes'] ?? null];
                if (!empty($a['item_id'])) { $body['item_id'] = $a['item_id']; $body['quantity'] = $a['quantity'] ?? null; }
                self::run('CropController', 'createActivity', $body, [(int)$a['crop_id']]);
                return ['Activity recorded on ' . $a['crop_name'] . (!empty($a['item_id']) ? ', stock updated' : '')];
            case 'task':
                if (empty($a['employee_id'])) return null;                 // a plan step nobody was chosen for
                self::run('LabourController', 'createTask', ['employee_id' => $a['employee_id'], 'date' => $a['date'], 'description' => $a['description']]);
                return ['Task assigned to ' . ($a['employee_name'] ?? 'the team member')];
            case 'stock_change':
                self::run('InventoryController', 'stockMovement', ['type' => $a['type'], 'quantity' => $a['quantity'], 'date' => $a['date'], 'note' => $a['note']], [(int)$a['item_id']]);
                return ['Stock updated for ' . $a['item_name']];
            case 'harvest':
                $body = ['crop_id' => $a['crop_id'], 'harvest_date' => $a['harvest_date'], 'quantity_kg' => $a['quantity_kg'], 'losses_kg' => $a['losses_kg'], 'grade' => $a['grade'], 'final' => $a['final'] ?? true];
                if (!empty($a['warehouse_id'])) $body['warehouse_id'] = $a['warehouse_id'];
                $r = self::run('HarvestController', 'createHarvest', $body);
                return ['Harvest recorded for ' . $a['crop_name'] . (!empty($r['stored']) ? ', ' . self::num((float)$r['stored']['kg']) . ' kg into ' . $r['stored']['warehouse'] : '')];
            case 'expense':
                self::run('FinanceController', 'createTransaction', $a);
                return ['Expense logged'];
            case 'reminder':
                self::run('ExtraController', 'dispatch', array_filter(['farm_id' => $a['farm_id'], 'type' => $a['type'], 'title' => $a['title'], 'due_date' => $a['due_date'],
                    'crop_id' => $a['crop_id'] ?? null, 'field_id' => $a['field_id'] ?? null, 'repeat_days' => $a['repeat_days'] ?? null, 'status' => 'open'], function ($v) { return $v !== null; }), ['reminders', null, null, 'POST']);
                return ['On the calendar for ' . self::nice($a['due_date'])];
            case 'purchase_order':
                if (empty($a['quantity']) || (float)$a['quantity'] <= 0) return null;
                $r = self::run('SupplierController', 'createPurchaseOrder', ['supplier_id' => $a['supplier_id'], 'item_description' => $a['item_description'], 'quantity' => $a['quantity'],
                    'unit_cost' => $a['unit_cost'], 'order_date' => $a['order_date'] ?? date('Y-m-d'), 'status' => 'pending']);
                return ['Purchase order #' . ($r['id'] ?? '') . ' raised with ' . ($a['supplier_name'] ?? 'the supplier')];
            case 'pest_report':
                $body = array_intersect_key($a, array_flip(['type', 'name', 'severity', 'date', 'field_id', 'animal_id', 'control_measure', 'treatment_type', 'treatment_details', 'treatment_date', 'followup_date', 'set_followup']));
                if (!empty($a['item_id']) && !empty($a['quantity_used'])) { $body['item_id'] = $a['item_id']; $body['quantity_used'] = $a['quantity_used']; }
                $r = self::run('PestDiseaseController', 'createReport', $body);
                $out = ['Report #' . ($r['id'] ?? '') . ' saved' . (!empty($body['item_id']) ? ', product issued from stock' : '')];
                if (!empty($a['photo_id']) && !empty($r['id'])) {
                    try { self::run('VisionController', 'link', ['report_id' => (int)$r['id']], [(int)$a['photo_id']]); $out[] = 'photo attached'; } catch (RuntimeException $e) {}
                }
                return [implode(', ', $out)];
            case 'irrigation':
                self::run('IrrigationController', 'createScheduleForSystem', array_filter(['scheduled_date' => $a['scheduled_date'], 'water_used_liters' => $a['water_used_liters'] ?? null,
                    'duration_minutes' => $a['duration_minutes'] ?? null], function ($v) { return $v !== null; }), [(int)$a['system_id']]);
                return ['Irrigation recorded on ' . ($a['field_name'] ?? 'the field') . ' for ' . self::nice($a['scheduled_date'])];
        }
        throw new RuntimeException('Unknown action.');
    }

    /** Run a proposal the person has confirmed. Returns the card's new state. */
    public static function confirm(array $u, int $id, array $override = []): array {
        $row = self::load($u, $id);
        if ($row['status'] !== 'pending') throw new RuntimeException($row['status'] === 'expired' ? 'This change expired. Ask again if you still want it.' : 'This change was already ' . $row['status'] . '.');
        $a = self::applyOverride(json_decode($row['args'], true) ?: [], $override);
        $done = self::execute($row['action'], $a);
        $status = $done === null ? 'skipped' : 'done';
        $done = $done ?? ['Skipped: nobody was chosen for this step.'];
        getDbConnection()->prepare("UPDATE assistant_actions SET status = ?, decided_at = NOW(), decided_by = ?, result = ? WHERE id = ?")->execute([$status, $u['id'], json_encode($done), $id]);
        $label = ['sprout' => 'AI_WRITE', 'photo' => 'AI_WRITE', 'autopilot' => 'AUTOPILOT_CONFIRMED'][$row['source']] ?? 'AI_WRITE';
        Middleware::logAudit($u['id'], $label, $id, ucfirst($row['source']) . ' action ' . $status . ': ' . $row['title'] . ' | ' . implode('; ', json_decode($row['preview'], true) ?: []));
        return ['id' => $id, 'status' => $status, 'summary' => $done];
    }

    public static function cancel(array $u, int $id): array {
        $row = self::load($u, $id);
        if ($row['status'] !== 'pending') throw new RuntimeException('This change was already ' . $row['status'] . '.');
        getDbConnection()->prepare("UPDATE assistant_actions SET status = 'cancelled', decided_at = NOW(), decided_by = ? WHERE id = ?")->execute([$u['id'], $id]);
        if ($row['user_id'] === null) Middleware::logAudit($u['id'], 'PREPARED_DISMISSED', $id, ucfirst($row['source']) . ' suggestion dismissed: ' . $row['title']);
        return ['id' => $id, 'status' => 'cancelled', 'summary' => ['Dismissed. Nothing was changed.']];
    }

    /**
     * Confirm every step of a plan, in order. $overrides is keyed by proposal id. It stops at the first step that cannot be
     * done and says why; the steps already done stay done (each is a complete, valid record on its own) and the rest wait.
     */
    public static function confirmPlan(array $u, int $planId, array $overrides = []): array {
        $st = getDbConnection()->prepare("SELECT id FROM assistant_actions WHERE (plan_id = ? OR id = ?) AND status = 'pending' ORDER BY id ASC");
        $st->execute([$planId, $planId]);
        $results = []; $failed = null;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try { $results[] = self::confirm($u, (int)$id, (array)($overrides[$id] ?? $overrides[(string)$id] ?? [])); }
            catch (RuntimeException $e) { $failed = ['id' => (int)$id, 'message' => $e->getMessage()]; break; }
        }
        if (!$results && !$failed) throw new RuntimeException('There is nothing left to confirm in this plan.');
        return ['plan_id' => $planId, 'results' => $results, 'failed' => $failed];
    }

    public static function cancelPlan(array $u, int $planId): array {
        $st = getDbConnection()->prepare("SELECT id FROM assistant_actions WHERE (plan_id = ? OR id = ?) AND status = 'pending' ORDER BY id ASC");
        $st->execute([$planId, $planId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { try { $out[] = self::cancel($u, (int)$id); } catch (RuntimeException $e) {} }
        return ['plan_id' => $planId, 'results' => $out];
    }

    /** One stored proposal as a card. */
    public static function card(array $r): array {
        $status = self::isExpired($r) ? 'expired' : $r['status'];
        $args = json_decode($r['args'], true) ?: [];
        // Each adjustable value starts at what was prepared
        foreach ($args['_editable'] ?? [] as $k => $spec) if (array_key_exists($k, $args) && $args[$k] !== null) $args['_editable'][$k]['value'] = $args[$k];
        return ['id' => (int)$r['id'], 'plan_id' => $r['plan_id'] !== null ? (int)$r['plan_id'] : null, 'action' => $r['action'], 'source' => $r['source'],
                'title' => $r['title'], 'lines' => json_decode($r['preview'], true) ?: [], 'reason' => $r['reason'], 'status' => $status,
                'editable' => $args['_editable'] ?? null, 'farm_id' => $r['farm_id'] !== null ? (int)$r['farm_id'] : null, 'farm_name' => $r['farm_name'] ?? null,
                'created_at' => $r['created_at'], 'expires_at' => $r['expires_at'], 'summary' => !empty($r['result']) ? json_decode($r['result'], true) : []];
    }

    /**
     * Work prepared for the farms this person belongs to, that their role may confirm, still waiting: the "Ready for you"
     * list. Plans come back as one group with their steps in order.
     */
    public static function inbox(array $u, ?int $farmId = null, int $limit = 40): array {
        self::expireOld();
        $sql = "SELECT a.*, f.name AS farm_name FROM assistant_actions a LEFT JOIN farms f ON f.id = a.farm_id
                WHERE a.user_id IS NULL AND a.status = 'pending' AND (a.expires_at IS NULL OR a.expires_at > NOW()) AND " . Scope::sql($u, 'a.farm_id')
             . ($farmId ? ' AND a.farm_id = ' . (int)$farmId : '') . ' ORDER BY a.id DESC LIMIT 300';
        $groups = [];
        foreach (getDbConnection()->query($sql)->fetchAll() as $r) {
            if (!self::mayDecide($u, $r)) continue;
            $key = $r['plan_id'] !== null ? (int)$r['plan_id'] : (int)$r['id'];
            $groups[$key][] = self::card($r);
        }
        $out = [];
        foreach ($groups as $key => $cards) {
            usort($cards, function ($a, $b) { return $a['id'] <=> $b['id']; });
            $out[] = ['plan_id' => $key, 'is_plan' => count($cards) > 1 || $cards[0]['plan_id'] !== null, 'source' => $cards[0]['source'], 'farm_name' => $cards[0]['farm_name'],
                      'created_at' => $cards[0]['created_at'], 'cards' => $cards];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Link this request's proposals to the assistant message that introduced them. */
    public static function attach(int $messageId): void {
        if (!self::$made) return;
        $in = implode(',', array_map('intval', array_column(self::$made, 'id')));
        getDbConnection()->exec("UPDATE assistant_actions SET message_id = " . (int)$messageId . " WHERE id IN ({$in})");
    }

    /** The cards for this request's proposals. */
    public static function cards(): array { return self::$made; }

    /** Cards for a stored conversation, keyed by message id (with each one's current state). */
    public static function forConversation(int $conversationId): array {
        $st = getDbConnection()->prepare('SELECT * FROM assistant_actions WHERE conversation_id = ? AND message_id IS NOT NULL ORDER BY id');
        $st->execute([$conversationId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $c = self::card($r);
            $out[(int)$r['message_id']][] = ['id' => $c['id'], 'action' => $c['action'], 'title' => $c['title'], 'lines' => $c['lines'], 'status' => $c['status'], 'summary' => $c['summary']];
        }
        return $out;
    }
}
