<?php
/**
 * What-if: take the last N months of a farm's own income and costs, move a lever (crop prices, yield, a group of
 * costs) by a percentage, and show what happens to profit. No forecasting model and no invented numbers: the
 * baseline is what the books say, and the scenario is arithmetic on it, so every figure can be checked by hand.
 *
 * Income: crop sales (the part prices and yield act on), livestock sales and other income (held as they are).
 * Costs, grouped by the cost type recorded on each expense: inputs, labour, fuel, everything else.
 * Crop sales are split by crop using the sales orders, so one crop's price can be moved on its own.
 *
 * The same formulas are in js/whatif.js (instant feedback while a slider moves); tests/whatif_test.php pins them here.
 */

require_once __DIR__ . '/../scope.php';

final class WhatIf {
    public const GROUPS = ['inputs' => 'Inputs (seed, fertiliser, chemicals, feed)', 'labour' => 'Labour', 'fuel' => 'Fuel', 'other' => 'Everything else'];

    /** The baseline for one farm (or all the person's farms) over the last $months months. */
    public static function baseline(array $u, ?int $farmId, int $months = 12): array {
        $months = max(3, min(24, $months));
        $db = getDbConnection();
        if ($farmId !== null && !Scope::hasFarm($u, $farmId)) throw new RuntimeException('That farm is not available to this user.');
        $to = date('Y-m-d');
        $from = date('Y-m-d', strtotime("-{$months} months"));
        $scopeT = Scope::sql($u, 't.farm_id') . ($farmId ? ' AND t.farm_id = ' . (int)$farmId : '');
        $scopeF = Scope::sql($u, 'f.farm_id') . ($farmId ? ' AND f.farm_id = ' . (int)$farmId : '');

        $inc = ['crop_sales' => 0.0, 'livestock_sales' => 0.0, 'other' => 0.0];
        $st = $db->prepare("SELECT category, SUM(amount) a FROM finance_transactions t WHERE t.type = 'income' AND t.date BETWEEN ? AND ? AND {$scopeT} GROUP BY category");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            $k = $r['category'] === 'crop_sales' ? 'crop_sales' : ($r['category'] === 'livestock_sales' ? 'livestock_sales' : 'other');
            $inc[$k] += (float)$r['a'];
        }

        $exp = ['inputs' => 0.0, 'labour' => 0.0, 'fuel' => 0.0, 'other' => 0.0];
        $st = $db->prepare("SELECT cost_type, SUM(amount) a FROM finance_transactions t WHERE t.type = 'expense' AND t.date BETWEEN ? AND ? AND {$scopeT} GROUP BY cost_type");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            $k = $r['cost_type'] === 'input' ? 'inputs' : ($r['cost_type'] === 'labour' ? 'labour' : ($r['cost_type'] === 'fuel' ? 'fuel' : 'other'));
            $exp[$k] += (float)$r['a'];
        }

        // Crop sales by crop, from the sales orders (paid or delivered), scaled to the crop sales in the books
        $st = $db->prepare("SELECT c.crop_name AS name, SUM(so.quantity_kg * so.unit_price) revenue, SUM(so.quantity_kg) kg
            FROM sales_orders so JOIN harvests h ON so.harvest_id = h.id JOIN crops c ON h.crop_id = c.id JOIN fields f ON c.field_id = f.id
            WHERE so.order_date BETWEEN ? AND ? AND so.status IN ('paid','delivered') AND {$scopeF}
            GROUP BY c.crop_name HAVING revenue > 0 ORDER BY revenue DESC");
        $st->execute([$from, $to]);
        $rows = $st->fetchAll();
        $sum = array_sum(array_map(function ($r) { return (float)$r['revenue']; }, $rows));
        $crops = [];
        foreach ($rows as $r) {
            $rev = $sum > 0 ? $inc['crop_sales'] * (float)$r['revenue'] / $sum : 0.0;
            $kg = (float)$r['kg'];
            $crops[] = ['name' => $r['name'], 'revenue' => round($rev, 2), 'kg' => round($kg, 1), 'price_per_kg' => $kg > 0 ? round((float)$r['revenue'] / $kg, 2) : null,
                        'share_pct' => $inc['crop_sales'] > 0 ? round(100 * $rev / $inc['crop_sales'], 1) : 0];
        }

        $name = 'All your farms';
        if ($farmId) { $q = $db->prepare('SELECT name FROM farms WHERE id = ?'); $q->execute([$farmId]); $name = $q->fetchColumn() ?: $name; }
        $income = array_sum($inc); $costs = array_sum($exp);
        return [
            'period' => ['from' => $from, 'to' => $to, 'months' => $months], 'farm' => $name,
            'income' => $inc + ['total' => $income], 'expenses' => $exp + ['total' => $costs],
            'profit' => $income - $costs, 'margin_pct' => $income > 0 ? round(100 * ($income - $costs) / $income, 1) : null,
            'crops' => $crops,
        ];
    }

    /**
     * The scenario. $s: price_pct, yield_pct, inputs_pct, labour_pct, fuel_pct, other_pct (all crops / each cost group),
     * crop_price_pct (crop name => extra price change for that crop alone). Percentages, e.g. -15 for "15% lower".
     */
    public static function simulate(array $b, array $s): array {
        $f = function ($k) use ($s) { return 1 + (float)($s[$k] ?? 0) / 100; };
        $per = is_array($s['crop_price_pct'] ?? null) ? array_change_key_case($s['crop_price_pct'], CASE_LOWER) : [];
        $price = $f('price_pct'); $yield = $f('yield_pct');

        // crop sales with prices left as they are, then with the price levers applied
        $cropBase = 0.0; $cropFlat = 0.0; $cropNow = 0.0; $perCrop = [];
        if ($b['crops']) {
            foreach ($b['crops'] as $c) {
                $own = 1 + (float)($per[strtolower($c['name'])] ?? 0) / 100;
                $cropBase += $c['revenue'] * $own;
                $flat = $c['revenue'] * $own * $yield;
                $now = $flat * $price;
                $cropFlat += $flat; $cropNow += $now;
                $perCrop[] = ['name' => $c['name'], 'now' => $c['revenue'], 'scenario' => round($now, 2)];
            }
        } else {
            $cropBase = $b['income']['crop_sales'];
            $cropFlat = $cropBase * $yield; $cropNow = $cropFlat * $price;
        }
        $held = $b['income']['livestock_sales'] + $b['income']['other'];
        $income = $cropNow + $held;
        $exp = ['inputs' => $b['expenses']['inputs'] * $f('inputs_pct'), 'labour' => $b['expenses']['labour'] * $f('labour_pct'),
                'fuel' => $b['expenses']['fuel'] * $f('fuel_pct'), 'other' => $b['expenses']['other'] * $f('other_pct')];
        $costs = array_sum($exp);
        $profit = $income - $costs;

        // Prices (or yield) at which profit is zero, as a change against today's: negative = they can fall that far first
        $be = function (float $flatBase) use ($costs, $held) { return $flatBase > 0 ? round(100 * (($costs - $held) / $flatBase - 1), 1) : null; };
        $beYield = $price > 0 && $cropBase > 0 ? round(100 * (($costs - $held) / ($cropBase * $price) - 1), 1) : null;

        // Which lever matters most: profit change for 10% more of each, from this scenario
        $sens = [
            'Crop prices' => round($cropNow * 0.10, 2), 'Yield' => round($cropNow * 0.10, 2),
            'Input costs' => -round($exp['inputs'] * 0.10, 2), 'Labour' => -round($exp['labour'] * 0.10, 2),
            'Fuel' => -round($exp['fuel'] * 0.10, 2), 'Other costs' => -round($exp['other'] * 0.10, 2),
        ];
        $base = $b['profit'];
        return [
            'income' => round($income, 2), 'costs' => round($costs, 2), 'profit' => round($profit, 2),
            'margin_pct' => $income > 0 ? round(100 * $profit / $income, 1) : null,
            'change' => round($profit - $base, 2), 'change_pct' => abs($base) > 0.005 ? round(100 * ($profit - $base) / abs($base), 1) : null,
            'expenses' => array_map(function ($v) { return round($v, 2); }, $exp), 'crops' => $perCrop,
            'break_even_price_change_pct' => $be($cropFlat), 'break_even_yield_change_pct' => $beYield,
            'sensitivity_10pct' => $sens,
        ];
    }

    // ── For Sprout ──────────────────────────────────────────────────────────

    /** Same shape as the other assistant tools. */
    public static function tool(): array {
        return ['what_if' => ['whatif', 'view',
            'A profit what-if for the last 12 months of the farm\'s own books: change crop prices, yield or a group of costs by a percentage and see income, costs, profit, margin, how far prices could fall before profit reaches zero, and which lever matters most. Use it for questions like "what if the maize price drops 15%" or "what if fertiliser costs go up 30%". Percentages are signed: -15 means 15% lower. Only changes that the person mentioned; leave the rest at 0.',
            ['type' => 'object', 'properties' => [
                'price_change_pct' => ['type' => 'number', 'description' => 'Change in selling prices of all crops, in percent'],
                'yield_change_pct' => ['type' => 'number', 'description' => 'Change in harvest volume, in percent'],
                'input_cost_change_pct' => ['type' => 'number', 'description' => 'Change in seed, fertiliser, chemical and feed costs'],
                'labour_cost_change_pct' => ['type' => 'number'], 'fuel_cost_change_pct' => ['type' => 'number'], 'other_cost_change_pct' => ['type' => 'number'],
                'crop' => ['type' => 'string', 'description' => 'A crop whose price alone changes, e.g. maize'], 'crop_price_change_pct' => ['type' => 'number', 'description' => 'Price change for that crop only, in percent'],
                'months' => ['type' => 'integer', 'description' => 'Months of history to use (3 to 24, default 12)'],
                'farm' => ['type' => 'string', 'description' => 'Optional farm name']]], true,
            function ($u, $a) {
                $farm = AssistantTools::farmId($u, $a['farm'] ?? null);
                $b = self::baseline($u, $farm, (int)($a['months'] ?? 12));
                $s = ['price_pct' => $a['price_change_pct'] ?? 0, 'yield_pct' => $a['yield_change_pct'] ?? 0, 'inputs_pct' => $a['input_cost_change_pct'] ?? 0,
                      'labour_pct' => $a['labour_cost_change_pct'] ?? 0, 'fuel_pct' => $a['fuel_cost_change_pct'] ?? 0, 'other_pct' => $a['other_cost_change_pct'] ?? 0];
                $note = null;
                if (!empty($a['crop'])) {
                    $hit = null; foreach ($b['crops'] as $c) if (stripos($c['name'], (string)$a['crop']) !== false) { $hit = $c['name']; break; }
                    if ($hit) $s['crop_price_pct'] = [$hit => (float)($a['crop_price_change_pct'] ?? 0)];
                    else $note = 'No sales were recorded for "' . $a['crop'] . '" in this period, so its own price change could not be applied.';
                }
                $r = self::simulate($b, $s);
                return ['farm' => $b['farm'], 'period' => $b['period'], 'based_on' => 'the farm\'s recorded income and expenses (K, Zambian kwacha)',
                    'now' => ['income' => round($b['income']['total']), 'costs' => round($b['expenses']['total']), 'profit' => round($b['profit']), 'margin_pct' => $b['margin_pct']],
                    'scenario' => ['income' => round($r['income']), 'costs' => round($r['costs']), 'profit' => round($r['profit']), 'margin_pct' => $r['margin_pct']],
                    'profit_change' => round($r['change']), 'profit_change_pct' => $r['change_pct'],
                    'price_change_vs_today_at_which_profit_is_zero_pct' => $r['break_even_price_change_pct'],
                    'break_even_meaning' => 'Negative: crop prices can fall by that much (given the other changes) before profit reaches zero. Positive: prices would have to RISE by that much just to break even.',
                    'profit_gain_or_loss_for_10pct_more_of_each_lever' => $r['sensitivity_10pct'],
                    'biggest_crops_by_sales' => array_slice(array_map(function ($c) { return ['crop' => $c['name'], 'share_of_crop_sales_pct' => $c['share_pct']]; }, $b['crops']), 0, 5),
                    'note' => $note];
            }]];
    }
}
