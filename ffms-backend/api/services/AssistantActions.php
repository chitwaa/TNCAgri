<?php
/**
 * Sprout's actions: prepare a change, let the person confirm it.
 *
 * Sprout never saves anything on its own. The model may only call the propose_* tools below. A proposal is checked
 * (the names resolve to exactly one record the person can reach, the quantities make sense, their role allows the
 * action), stored in assistant_actions and shown as a card saying exactly what would happen. Nothing is written until
 * the person taps Confirm; then confirm() runs it through the same controllers as the normal pages, so the role check
 * and the farm scope apply again, and the audit log records it as AI_WRITE. Proposals expire after 30 minutes.
 *
 * Actions: log a crop activity (optionally using stock), assign a task, record stock use or a purchase, record a
 * harvest, log an expense. There is deliberately no edit and no delete.
 */

require_once __DIR__ . '/AssistantTools.php';

final class AssistantActions {
    private const EXPIRES_MINUTES = 30;
    private const MAX_PER_TURN = 3;

    /** Proposals made while answering the current request; the controller turns them into cards. */
    public static array $made = [];
    public static ?int $conversationId = null;

    private const TYPE_LABEL = ['spray' => 'Spray', 'fertilizer' => 'Fertiliser', 'weeding' => 'Weeding', 'other' => 'Activity'];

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
                $note . 'Record a harvest of a crop. This marks the crop as harvested.',
                ['type' => 'object', 'properties' => [
                    'crop' => ['type' => 'string', 'description' => 'Crop name, e.g. maize'],
                    'quantity_kg' => ['type' => 'number', 'description' => 'Kilograms harvested'],
                    'losses_kg' => ['type' => 'number', 'description' => 'Kilograms lost, if mentioned'],
                    'grade' => ['type' => 'string', 'description' => 'Grade, if mentioned (default Grade A)'],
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
    private static function nice(string $ymd): string {
        return $ymd === date('Y-m-d') ? 'today (' . date('j M Y') . ')' : date('j M Y', strtotime($ymd));
    }
    private static function num(float $n): string { return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'); }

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
    /** The one farm an expense belongs to: the crop's, the named one, or the person's only farm. */
    private static function expenseFarm(array $u, ?string $farm, ?array $crop): array {
        if ($crop) { $fid = Scope::farmOf('crop', (int)$crop['id']); if ($fid) return [$fid, $crop['farm_name'] ?? '']; }
        $rows = getDbConnection()->query('SELECT id, name FROM farms WHERE ' . Scope::sql($u, 'id') . ' ORDER BY name')->fetchAll();
        if ($farm) { foreach ($rows as $r) if (stripos($r['name'], $farm) !== false) return [(int)$r['id'], $r['name']]; }
        if (count($rows) === 1) return [(int)$rows[0]['id'], $rows[0]['name']];
        throw new RuntimeException('Which farm is this expense for? ' . implode(' or ', array_column($rows, 'name')) . '.');
    }

    // ── Preparing a proposal ───────────────────────────────────────────────────

    private static function propose(array $u, string $action, array $a): array {
        if (count(self::$made) >= self::MAX_PER_TURN) throw new RuntimeException('Only a few changes can be prepared at a time. Ask the person to confirm these first.');
        if (!self::$conversationId) throw new RuntimeException('Changes cannot be prepared from here.');
        [$title, $lines, $args] = self::prepare($u, $action, $a);

        $db = getDbConnection();
        $db->prepare('INSERT INTO assistant_actions (user_id, conversation_id, action, title, args, preview) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$u['id'], self::$conversationId, $action, $title, json_encode($args, JSON_UNESCAPED_UNICODE), json_encode($lines, JSON_UNESCAPED_UNICODE)]);
        $id = (int)$db->lastInsertId();
        self::$made[] = ['id' => $id, 'action' => $action, 'title' => $title, 'lines' => $lines, 'status' => 'pending'];
        return ['proposal_id' => $id, 'title' => $title, 'would_do' => $lines, 'status' => 'awaiting_confirmation',
                'instruction' => 'NOT SAVED YET. The person must tap Confirm on the card shown under your reply. Say in one or two sentences what you prepared and ask them to confirm. Never say it is done or saved.'];
    }

    /** @return array [title, preview lines, args to run on confirm] */
    private static function prepare(array $u, string $action, array $a): array {
        $date = self::date($a['date'] ?? '');
        switch ($action) {
            case 'crop_activity':
                $crop = self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null);
                $type = array_key_exists($a['type'] ?? '', self::TYPE_LABEL) ? $a['type'] : 'other';
                $notes = trim((string)($a['notes'] ?? ''));
                $title = self::TYPE_LABEL[$type] . ' on ' . $crop['crop_name'];
                $lines = [self::TYPE_LABEL[$type] . ' on ' . $crop['crop_name'] . ' (' . $crop['field_name'] . ', ' . $crop['farm_name'] . ')', 'Date: ' . self::nice($date)];
                $args = ['crop_id' => (int)$crop['id'], 'type' => $type, 'date' => $date, 'notes' => $notes ?: null, 'crop_name' => $crop['crop_name']];
                if (trim((string)($a['product'] ?? '')) !== '') {
                    if (!RBAC::allows($u['role'], 'inventory', 'stock_movement')) throw new RuntimeException('This person may not record stock use, so the product cannot be deducted. Prepare the activity without a product.');
                    $item = self::itemRow($u, trim((string)$a['product']), Scope::farmOf('crop', (int)$crop['id']));
                    $qty = (float)($a['quantity'] ?? 0);
                    if ($qty <= 0) throw new RuntimeException('How much of ' . $item['item_name'] . ' was used? A quantity is needed.');
                    if ($qty > (float)$item['quantity']) throw new RuntimeException('Only ' . self::num((float)$item['quantity']) . ' ' . $item['unit'] . ' of ' . $item['item_name'] . ' is in stock.');
                    $args += ['item_id' => (int)$item['id'], 'quantity' => $qty];
                    $lines[] = 'Uses ' . self::num($qty) . ' ' . $item['unit'] . ' of ' . $item['item_name'] . ': stock ' . self::num((float)$item['quantity']) . ' → ' . self::num((float)$item['quantity'] - $qty) . ' ' . $item['unit'];
                }
                if ($notes !== '') $lines[] = 'Note: ' . $notes;
                return [$title, $lines, $args];

            case 'task':
                $emp = self::employeeRow($u, trim((string)$a['employee']), $a['farm'] ?? null);
                $desc = trim((string)$a['description']);
                if ($desc === '') throw new RuntimeException('What is the task?');
                return ['Task for ' . $emp['name'], ['Task for ' . $emp['name'] . ': ' . $desc, 'Due: ' . self::nice($date)],
                        ['employee_id' => (int)$emp['id'], 'date' => $date, 'description' => mb_substr($desc, 0, 200), 'employee_name' => $emp['name']]];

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
                        ['item_id' => (int)$item['id'], 'type' => $use ? 'stock_out' : 'stock_in', 'quantity' => $qty, 'date' => $date, 'note' => ($note ?: ($use ? 'Used' : 'Received')) . ' (recorded by Sprout)', 'item_name' => $item['item_name']]];

            case 'harvest':
                $crop = self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null);
                $kg = (float)($a['quantity_kg'] ?? 0);
                if ($kg <= 0) throw new RuntimeException('How many kilograms were harvested?');
                $loss = max(0, (float)($a['losses_kg'] ?? 0));
                $grade = trim((string)($a['grade'] ?? '')) ?: 'Grade A';
                $lines = ['Harvest of ' . $crop['crop_name'] . ' (' . $crop['field_name'] . ', ' . $crop['farm_name'] . ')', self::num($kg) . ' kg · ' . $grade . ($loss > 0 ? ' · losses ' . self::num($loss) . ' kg' : ''), 'Date: ' . self::nice($date)];
                if (($crop['status'] ?? '') !== 'growing') $lines[] = 'Note: this crop is currently marked "' . $crop['status'] . '".';
                $lines[] = 'This also marks the crop as harvested.';
                return ['Harvest ' . $crop['crop_name'], $lines, ['crop_id' => (int)$crop['id'], 'harvest_date' => $date, 'quantity_kg' => $kg, 'losses_kg' => $loss, 'grade' => $grade, 'crop_name' => $crop['crop_name']]];

            case 'expense':
                $amount = (float)($a['amount'] ?? 0);
                if ($amount <= 0) throw new RuntimeException('The amount must be more than zero.');
                $desc = trim((string)$a['description']);
                if ($desc === '') throw new RuntimeException('What was the expense for?');
                $crop = !empty($a['crop']) ? self::cropRow($u, trim((string)$a['crop']), $a['farm'] ?? null) : null;
                [$farmId, $farmName] = self::expenseFarm($u, $a['farm'] ?? null, $crop);
                $cat = mb_strtolower(trim((string)($a['category'] ?? ''))) ?: 'other';
                $lines = ['Expense of K ' . number_format($amount, 2) . ': ' . $desc, 'Category: ' . $cat . ' · Farm: ' . $farmName . ($crop ? ' · Crop: ' . $crop['crop_name'] : ''), 'Date: ' . self::nice($date)];
                return ['Expense: K ' . self::num($amount), $lines, ['farm_id' => $farmId, 'type' => 'expense', 'category' => mb_substr($cat, 0, 60), 'amount' => $amount, 'date' => $date, 'description' => mb_substr($desc, 0, 250), 'crop_id' => $crop ? (int)$crop['id'] : null]];
        }
        throw new RuntimeException('Unknown action.');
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

    private static function load(array $u, int $id): array {
        $st = getDbConnection()->prepare('SELECT * FROM assistant_actions WHERE id = ? AND user_id = ?');
        $st->execute([$id, $u['id']]);
        $row = $st->fetch();
        if (!$row) throw new RuntimeException('That change was not found.');
        if ($row['status'] === 'pending' && strtotime($row['created_at']) < time() - self::EXPIRES_MINUTES * 60) {
            getDbConnection()->prepare("UPDATE assistant_actions SET status = 'expired', decided_at = NOW() WHERE id = ?")->execute([$id]);
            $row['status'] = 'expired';
        }
        return $row;
    }

    /** Run a proposal the person has confirmed. Returns the card's new state. */
    public static function confirm(array $u, int $id): array {
        $row = self::load($u, $id);
        if ($row['status'] !== 'pending') throw new RuntimeException($row['status'] === 'expired' ? 'This change expired. Ask Sprout again.' : 'This change was already ' . $row['status'] . '.');
        $a = json_decode($row['args'], true) ?: [];
        $done = [];
        try {
            switch ($row['action']) {
                case 'crop_activity':
                    if (!empty($a['item_id'])) {
                        self::run('InventoryController', 'stockMovement', ['type' => 'stock_out', 'quantity' => $a['quantity'], 'date' => $a['date'],
                            'note' => 'Used on ' . $a['crop_name'] . ' (' . $a['type'] . '), recorded by Sprout'], [(int)$a['item_id']]);
                        $done[] = 'Stock updated';
                    }
                    try {
                        self::run('CropController', 'createActivity', ['type' => $a['type'], 'date' => $a['date'], 'notes' => $a['notes']], [(int)$a['crop_id']]);
                    } catch (RuntimeException $e) {
                        // the stock was already deducted: put it back so a failed confirm leaves nothing half done
                        if (!empty($a['item_id'])) self::run('InventoryController', 'stockMovement', ['type' => 'stock_in', 'quantity' => $a['quantity'], 'date' => $a['date'], 'note' => 'Reversed: the activity could not be recorded'], [(int)$a['item_id']]);
                        throw $e;
                    }
                    $done[] = 'Activity recorded on ' . $a['crop_name'];
                    break;
                case 'task':
                    self::run('LabourController', 'createTask', ['employee_id' => $a['employee_id'], 'date' => $a['date'], 'description' => $a['description']]);
                    $done[] = 'Task assigned to ' . $a['employee_name'];
                    break;
                case 'stock_change':
                    self::run('InventoryController', 'stockMovement', ['type' => $a['type'], 'quantity' => $a['quantity'], 'date' => $a['date'], 'note' => $a['note']], [(int)$a['item_id']]);
                    $done[] = 'Stock updated for ' . $a['item_name'];
                    break;
                case 'harvest':
                    self::run('HarvestController', 'createHarvest', ['crop_id' => $a['crop_id'], 'harvest_date' => $a['harvest_date'], 'quantity_kg' => $a['quantity_kg'], 'losses_kg' => $a['losses_kg'], 'grade' => $a['grade']]);
                    $done[] = 'Harvest recorded for ' . $a['crop_name'];
                    break;
                case 'expense':
                    self::run('FinanceController', 'createTransaction', $a);
                    $done[] = 'Expense logged';
                    break;
                default:
                    throw new RuntimeException('Unknown action.');
            }
        } catch (RuntimeException $e) {
            // Nothing is marked done; the person can fix the cause (for example stock) and confirm again, or cancel
            throw new RuntimeException($e->getMessage());
        }
        getDbConnection()->prepare("UPDATE assistant_actions SET status = 'done', decided_at = NOW(), result = ? WHERE id = ?")->execute([json_encode($done), $id]);
        Middleware::logAudit($u['id'], 'AI_WRITE', $id, 'Sprout action confirmed: ' . $row['title'] . ' | ' . implode('; ', json_decode($row['preview'], true) ?: []));
        return ['id' => $id, 'status' => 'done', 'summary' => $done];
    }

    public static function cancel(array $u, int $id): array {
        $row = self::load($u, $id);
        if ($row['status'] !== 'pending') throw new RuntimeException('This change was already ' . $row['status'] . '.');
        getDbConnection()->prepare("UPDATE assistant_actions SET status = 'cancelled', decided_at = NOW() WHERE id = ?")->execute([$id]);
        return ['id' => $id, 'status' => 'cancelled', 'summary' => ['Cancelled. Nothing was changed.']];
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
        $st = getDbConnection()->prepare('SELECT id, message_id, action, title, preview, status, result, created_at FROM assistant_actions WHERE conversation_id = ? AND message_id IS NOT NULL ORDER BY id');
        $st->execute([$conversationId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $status = $r['status'];
            if ($status === 'pending' && strtotime($r['created_at']) < time() - self::EXPIRES_MINUTES * 60) $status = 'expired';
            $out[(int)$r['message_id']][] = ['id' => (int)$r['id'], 'action' => $r['action'], 'title' => $r['title'], 'lines' => json_decode($r['preview'], true) ?: [],
                'status' => $status, 'summary' => $r['result'] ? json_decode($r['result'], true) : []];
        }
        return $out;
    }
}
