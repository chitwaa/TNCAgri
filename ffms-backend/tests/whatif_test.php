<?php
/**
 * What-if checks: php tests/whatif_test.php
 * Pins the arithmetic in services/WhatIf.php (the same formulas as js/whatif.js) and checks the real baseline adds up.
 */
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/scope.php';
require_once __DIR__ . '/../api/services/WhatIf.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name $detail\n"; }
}
function near(float $a, float $b, float $tol = 0.01): bool { return abs($a - $b) <= $tol; }

// A small made-up farm: crop sales 1000 (maize 600, tomatoes 400), livestock 100, other 0; costs 300 inputs, 200 labour, 100 fuel, 150 other
$b = ['income' => ['crop_sales' => 1000.0, 'livestock_sales' => 100.0, 'other' => 0.0, 'total' => 1100.0],
      'expenses' => ['inputs' => 300.0, 'labour' => 200.0, 'fuel' => 100.0, 'other' => 150.0, 'total' => 750.0],
      'profit' => 350.0, 'margin_pct' => 31.8,
      'crops' => [['name' => 'Maize', 'revenue' => 600.0, 'kg' => 1000, 'price_per_kg' => 0.6, 'share_pct' => 60], ['name' => 'Tomatoes', 'revenue' => 400.0, 'kg' => 500, 'price_per_kg' => 0.8, 'share_pct' => 40]]];

$r = WhatIf::simulate($b, []);
check('no lever moved: profit equals the baseline', near($r['profit'], 350) && near($r['income'], 1100) && near($r['costs'], 750) && near($r['change'], 0));

$r = WhatIf::simulate($b, ['price_pct' => -10]);
check('prices -10%: crop sales fall by 100, profit 250', near($r['income'], 1000) && near($r['profit'], 250), json_encode($r));

$r = WhatIf::simulate($b, ['yield_pct' => 20]);
check('yield +20%: income 1300, profit 550', near($r['income'], 1300) && near($r['profit'], 550));

$r = WhatIf::simulate($b, ['price_pct' => -10, 'yield_pct' => 20]);
check('price and yield multiply: 1000 x 0.9 x 1.2 + 100 = 1180', near($r['income'], 1180));

$r = WhatIf::simulate($b, ['inputs_pct' => 30, 'labour_pct' => 10, 'fuel_pct' => 0, 'other_pct' => -10]);
check('costs move by group: 390 + 220 + 100 + 135 = 845', near($r['costs'], 845) && near($r['profit'], 255));

$r = WhatIf::simulate($b, ['crop_price_pct' => ['maize' => -50]]);
check("one crop's price alone (case-insensitive): maize 600 -> 300, income 800", near($r['income'], 800), json_encode($r['crops']));

$r = WhatIf::simulate($b, []);
$x = $r['break_even_price_change_pct'];
$check = WhatIf::simulate($b, ['price_pct' => $x]);
check('break-even price change gives zero profit (' . $x . '%)', abs($check['profit']) < 5, json_encode($check['profit']));

$y = $r['break_even_yield_change_pct'];
$check = WhatIf::simulate($b, ['yield_pct' => $y]);
check('break-even yield change gives zero profit (' . $y . '%)', abs($check['profit']) < 5, json_encode($check['profit']));

$r = WhatIf::simulate($b, ['price_pct' => 10]);
check('sensitivity: +10% on prices is worth 10% of crop sales', near($r['sensitivity_10pct']['Crop prices'], 110));
check('sensitivity: +10% on inputs costs 30', near($r['sensitivity_10pct']['Input costs'], -30));

// The real books: the baseline must add up and an empty scenario must reproduce it
$db = getDbConnection();
$admin = $db->query("SELECT id, role FROM users WHERE role = 'admin' AND active = 1 ORDER BY id LIMIT 1")->fetch();
$u = ['id' => (int)$admin['id'], 'role' => 'admin'];
$real = WhatIf::baseline($u, null, 12);
check('real baseline: income parts add up', near(array_sum([$real['income']['crop_sales'], $real['income']['livestock_sales'], $real['income']['other']]), $real['income']['total']));
check('real baseline: cost groups add up', near($real['expenses']['inputs'] + $real['expenses']['labour'] + $real['expenses']['fuel'] + $real['expenses']['other'], $real['expenses']['total']));
check('real baseline: profit = income - costs', near($real['profit'], $real['income']['total'] - $real['expenses']['total']));
check('real baseline: crop shares add up to the crop sales', !$real['crops'] || near(array_sum(array_column($real['crops'], 'revenue')), $real['income']['crop_sales'], 1));
$none = WhatIf::simulate($real, []);
check('real baseline: an empty scenario reproduces profit', near($none['profit'], $real['profit'], 0.05), $none['profit'] . ' vs ' . $real['profit']);

// A worker has no farm access through this role set; an outsider cannot read another farm
$threw = false; try { WhatIf::baseline(['id' => 999999, 'role' => 'worker'], 4, 12); } catch (Throwable $e) { $threw = true; }
check('a user with no access to the farm is refused', $threw);

echo "\n", $fail ? "$fail FAILED" : "all $pass passed", "\n";
exit($fail ? 1 : 0);
