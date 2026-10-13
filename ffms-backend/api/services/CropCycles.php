<?php
/**
 * Crop growing cycles and their history.
 *
 * A growing cycle is one planting of a crop on a field: one row of `crops`. Planting maize again in October starts a
 * new cycle (a new row); the earlier cycles keep everything that was recorded against them. Records belong to a cycle:
 *   by crop_id   crop_activities (soil preparation, planting, fertiliser, spraying, irrigation, weeding ...), harvests,
 *                pest and disease reports and scouting findings (linked when they are recorded, see cropOnField),
 *                growth measurements, expenses tagged to the crop;
 *   by field and dates  irrigation schedules on the field's systems, soil tests on the field, and the farm's weather
 *                log, between planting and the end of the cycle (harvest, failure, or today while it grows).
 *
 * facts() turns all of that into figures per cycle, using only what is stored: nothing is estimated or filled in, and
 * what is missing is listed as a gap. compare() states what differs between cycles, and keeps what the data shows
 * apart from what it merely suggests (a pattern over a handful of seasons is a hypothesis, not a finding).
 */
require_once __DIR__ . '/../advisor_core/CropKnowledge.php';

class CropCycles {
    /** Fewer cycles with a yield than this, and a pattern between them is only a hypothesis. */
    public const MIN_FOR_PATTERN = 4;

    /** Zambia's seasons: planted October to March is the rainy season ("2025/26 rainy"), April to September the dry, irrigated season. */
    public static function season(?string $date): ?string {
        if (!$date) return null;
        $y = (int)substr($date, 0, 4); $m = (int)substr($date, 5, 2);
        if ($m >= 10) return $y . '/' . substr((string)($y + 1), 2) . ' rainy';
        if ($m <= 3) return ($y - 1) . '/' . substr((string)$y, 2) . ' rainy';
        return $y . ' dry';
    }

    /** The crop growing on a field on a date (planted by then and not yet finished), or null when there is none or more than one. */
    public static function cropOnField(PDO $db, int $fieldId, string $date): ?int {
        $s = $db->prepare("SELECT id FROM crops WHERE field_id = ? AND status <> 'planned' AND planting_date IS NOT NULL AND planting_date <= ?
                             AND ? <= COALESCE(actual_harvest_date, failed_date, CURDATE())");
        $s->execute([$fieldId, $date, $date]);
        $ids = $s->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int)$ids[0] : null;
    }

    /** The last day of a cycle: its harvest, the day it failed, or today while it is still growing. */
    public static function endDate(array $c): ?string {
        if (!empty($c['actual_harvest_date'])) return $c['actual_harvest_date'];
        if (!empty($c['failed_date'])) return $c['failed_date'];
        if ($c['status'] === 'planned' || empty($c['planting_date'])) return null;
        return date('Y-m-d');
    }

    /** Crop names with how many cycles each has, for the crop picker. $scope is the farm condition on f.farm_id. */
    public static function crops(PDO $db, string $scope): array {
        return $db->query("SELECT c.crop_name, COUNT(*) AS cycles, SUM(c.status = 'harvested') AS harvested, MIN(c.planting_date) AS first_planted, MAX(c.planting_date) AS last_planted
                           FROM crops c JOIN fields f ON f.id = c.field_id WHERE {$scope}
                           GROUP BY c.crop_name ORDER BY cycles DESC, c.crop_name")->fetchAll();
    }

    /**
     * Everything stored about every cycle of one crop, as figures.
     *   $scope   farm condition on f.farm_id (the person's farms)     $ids   only these cycles (null: all of them)
     *   $money   include costs (only for roles that may see finance)
     */
    public static function facts(PDO $db, string $scope, string $cropName, ?array $ids = null, bool $money = false): array {
        $q = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(); };
        $sql = "SELECT c.*, f.name AS field_name, f.size_hectares, f.farm_id, fm.name AS farm_name, f.soil_type
                FROM crops c JOIN fields f ON f.id = c.field_id JOIN farms fm ON fm.id = f.farm_id
                WHERE LOWER(TRIM(c.crop_name)) = LOWER(TRIM(?)) AND {$scope}";
        $p = [$cropName];
        if ($ids) { $sql .= ' AND c.id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
        $rows = $q($sql . ' ORDER BY c.planting_date IS NULL, c.planting_date, c.id', $p);

        $cycles = [];
        foreach ($rows as $c) {
            $id = (int)$c['id'];
            $start = $c['planting_date'];
            $end = self::endDate($c);
            $areaRecorded = (float)$c['area_ha'] > 0;
            $area = $areaRecorded ? (float)$c['area_ha'] : ((float)$c['size_hectares'] > 0 ? (float)$c['size_hectares'] : null);
            $gaps = [];
            $cy = [
                'id' => $id, 'crop_name' => $c['crop_name'], 'variety' => $c['variety'], 'status' => $c['status'],
                'season' => $c['season'] ?: self::season($start), 'field_id' => (int)$c['field_id'], 'field_name' => $c['field_name'],
                'farm_id' => (int)$c['farm_id'], 'farm_name' => $c['farm_name'], 'soil_type' => $c['soil_type'],
                'planting_date' => $start, 'planting_month' => $start ? date('M', strtotime($start)) : null,
                'expected_harvest_date' => $c['expected_harvest_date'], 'harvest_date' => $c['actual_harvest_date'],
                'failed_date' => $c['failed_date'] ?? null, 'failure_reason' => $c['failure_reason'] ?? null, 'end_date' => $end,
                'duration_days' => ($start && $end) ? (int)round((strtotime($end) - strtotime($start)) / 86400) : null,
                'area_ha' => $area, 'area_source' => $areaRecorded ? 'recorded' : ($area ? 'whole field' : null),
            ];
            // "Oct 2025 · Lilayi Home Plot": the planting month tells two cycles of the same season and field apart
            $cy['label'] = ($start ? date('M Y', strtotime($start)) : 'Not planted') . ' · ' . $c['field_name'];
            if (!$start) $gaps[] = 'No planting date';
            if (!$areaRecorded) $gaps[] = $area ? 'Area planted not recorded (the whole field, ' . self::num($area) . ' ha, is used)' : 'No area: yield per hectare cannot be worked out';

            // Harvest and yield
            $h = $q('SELECT COUNT(*) AS n, COALESCE(SUM(quantity_kg), 0) AS kg, COALESCE(SUM(losses_kg), 0) AS lost, MIN(harvest_date) AS first, MAX(harvest_date) AS last FROM harvests WHERE crop_id = ?', [$id])[0];
            $yield = (int)$h['n'] ? (float)$h['kg'] : ((float)$c['yield_kg'] > 0 ? (float)$c['yield_kg'] : null);
            $cy['harvest_records'] = (int)$h['n'];
            $cy['yield_kg'] = $yield !== null ? round($yield, 1) : null;
            $cy['yield_t_ha'] = ($yield !== null && $area) ? round($yield / 1000 / $area, 2) : null;
            $cy['losses_kg'] = (int)$h['n'] ? round((float)$h['lost'], 1) : null;
            $cy['loss_pct'] = ((int)$h['n'] && $yield > 0) ? round((float)$h['lost'] / $yield * 100, 1) : null;
            $cy['first_harvest'] = $h['first']; $cy['last_harvest'] = $h['last'];
            if ($c['status'] === 'harvested' && $yield === null) $gaps[] = 'Harvested, but no yield recorded';
            if ($c['status'] === 'harvested' && !(int)$h['n']) $gaps[] = 'No harvest records (only a total yield)';
            $knowledge = CropKnowledge::find((string)$c['crop_name']);

            // Activities: every kind, then the spray programme and fertiliser in detail
            $acts = $q('SELECT a.*, i.item_name, i.category AS item_category FROM crop_activities a LEFT JOIN inventory_items i ON i.id = a.item_id WHERE a.crop_id = ? ORDER BY a.date, a.id', [$id]);
            $byType = [];
            foreach ($acts as $a) $byType[$a['type']] = ($byType[$a['type']] ?? 0) + 1;
            $cy['activities'] = $byType;
            $cy['activity_count'] = count($acts);
            $sprays = []; $fert = []; $prevSpray = null; $inputCost = 0.0;
            foreach ($acts as $a) {
                $inputCost += (float)$a['cost'];
                $row = ['id' => (int)$a['id'], 'date' => $a['date'], 'dap' => $start ? (int)round((strtotime($a['date']) - strtotime($start)) / 86400) : null,
                        'product' => $a['item_name'] ?: self::productFromNotes((string)$a['notes']), 'from_stock' => (bool)$a['item_id'],
                        'quantity' => $a['quantity'] !== null ? (float)$a['quantity'] : null, 'unit' => $a['unit'], 'rate' => $a['rate'] ?? null,
                        'target' => $a['target'] ?? null, 'interval_days' => isset($a['interval_days']) ? ($a['interval_days'] !== null ? (int)$a['interval_days'] : null) : null,
                        'outcome' => $a['outcome'] ?? null, 'notes' => $a['notes']];
                if ($money) $row['cost'] = $a['cost'] !== null ? (float)$a['cost'] : null;
                if ($a['type'] === 'spray') {
                    $row['days_since_last'] = $prevSpray ? (int)round((strtotime($a['date']) - strtotime($prevSpray)) / 86400) : null;
                    $prevSpray = $a['date'];
                    $sprays[] = $row;
                } elseif ($a['type'] === 'fertilizer') {
                    $fert[] = $row;
                }
            }
            $gapsBetween = array_values(array_filter(array_column($sprays, 'days_since_last'), function ($v) { return $v !== null; }));
            $outcomes = array_count_values(array_filter(array_column($sprays, 'outcome')));
            $cy['spray_program'] = $sprays;
            $cy['sprays'] = [
                'applications' => count($sprays),
                'products' => array_values(array_unique(array_filter(array_column($sprays, 'product')))),
                'targets' => array_values(array_unique(array_filter(array_column($sprays, 'target')))),
                'first_dap' => $sprays ? $sprays[0]['dap'] : null,
                'avg_days_between' => $gapsBetween ? round(array_sum($gapsBetween) / count($gapsBetween), 1) : null,
                'quantity_by_unit' => self::sumByUnit($sprays),
                'outcomes' => $outcomes, 'outcomes_recorded' => array_sum($outcomes),
            ];
            $cy['fertilizer_program'] = $fert;
            $cy['fertilizer'] = ['applications' => count($fert), 'products' => array_values(array_unique(array_filter(array_column($fert, 'product')))), 'quantity_by_unit' => self::sumByUnit($fert)];
            if (!$sprays) $gaps[] = 'No spraying recorded';
            elseif (!$outcomes) $gaps[] = 'Spray results not recorded';
            if (!$fert) $gaps[] = 'No fertiliser recorded';
            if (!$acts) $gaps[] = 'No field activities recorded at all';

            // Pests and diseases: reports on this cycle, and scouting findings
            $pr = $q("SELECT name, type, severity, date, outcome FROM pest_disease_reports WHERE crop_id = ? AND host = 'plant' ORDER BY date", [$id]);
            $sevs = array_count_values(array_column($pr, 'severity'));
            $sc = $q("SELECT category, finding, plants_checked, plants_affected, severity, scout_date FROM scouting_observations WHERE crop_id = ? ORDER BY scout_date", [$id]);
            $act = 0; $inc = [];
            foreach ($sc as $s) {
                $pct = (int)$s['plants_checked'] > 0 ? (int)$s['plants_affected'] / (int)$s['plants_checked'] * 100 : 0;
                $inc[] = $pct;
                if ($pct >= 20 || (int)$s['severity'] >= 4) $act++;
            }
            $cy['pests'] = [
                'reports' => count($pr), 'high' => $sevs['high'] ?? 0, 'medium' => $sevs['medium'] ?? 0, 'low' => $sevs['low'] ?? 0,
                'names' => array_values(array_unique(array_column($pr, 'name'))),
                'list' => array_map(function ($r) use ($start) { return ['date' => $r['date'], 'name' => $r['name'], 'type' => $r['type'], 'severity' => $r['severity'], 'outcome' => $r['outcome'],
                                                                      'dap' => $start ? (int)round((strtotime($r['date']) - strtotime($start)) / 86400) : null]; }, $pr),
                'scouting_findings' => count($sc), 'scouting_act_now' => $act, 'avg_incidence_pct' => $inc ? round(array_sum($inc) / count($inc), 1) : null,
            ];
            if (!$pr && !$sc && $c['status'] !== 'planned') $gaps[] = 'No pest or scouting records (unknown whether pests were absent or not recorded)';

            // Growth
            $m = $q('SELECT COUNT(*) AS n, MAX(height_cm) AS h, MAX(canopy_pct) AS cp FROM crop_measurements WHERE crop_id = ?', [$id])[0];
            $cy['growth'] = ['measurements' => (int)$m['n'], 'max_height_cm' => $m['h'] !== null ? (float)$m['h'] : null, 'max_canopy_pct' => $m['cp'] !== null ? (float)$m['cp'] : null];
            if (!(int)$m['n']) $gaps[] = 'No growth measurements';

            // Irrigation on the field during the cycle (the field's systems; shared if two crops share the field)
            $cy['irrigation'] = ['events' => 0, 'applied_mm' => null, 'water_l' => null];
            if ($start && $end) {
                $ir = $q('SELECT COUNT(*) AS n, SUM(s.applied_mm) AS mm, SUM(s.water_used_liters) AS l FROM irrigation_schedules s JOIN irrigation_systems i ON i.id = s.system_id
                          WHERE i.field_id = ? AND s.scheduled_date BETWEEN ? AND ? AND s.scheduled_date <= CURDATE()', [$c['field_id'], $start, $end])[0];
                $mm = $ir['mm'] !== null ? round((float)$ir['mm'], 1) : null; $source = $mm !== null ? 'recorded' : null;
                if ($mm === null && $ir['l'] !== null && (float)$c['size_hectares'] > 0) {
                    $mm = round((float)$ir['l'] / ((float)$c['size_hectares'] * 10000), 1); $source = 'from litres used over the field';
                }
                $cy['irrigation'] = ['events' => (int)$ir['n'], 'applied_mm' => $mm, 'mm_source' => $source, 'water_l' => $ir['l'] !== null ? round((float)$ir['l']) : null];
            }
            $irrigatedCrop = $knowledge && $knowledge['irrigated'];
            if ($start && $c['status'] !== 'planned' && !$cy['irrigation']['events'] && $irrigatedCrop) $gaps[] = 'No irrigation recorded for a crop that is normally irrigated';

            // Weather on the farm during the cycle
            $cy['weather'] = ['days_logged' => 0, 'coverage_pct' => 0, 'rain_mm' => null, 'rain_days' => null, 'longest_dry_spell' => null, 'avg_temp_c' => null];
            if ($start && $end) {
                $days = $q('SELECT date, rainfall_mm, temp_c FROM weather_logs WHERE farm_id = ? AND date BETWEEN ? AND ? ORDER BY date', [$c['farm_id'], $start, $end]);
                $rain = 0.0; $rainDays = 0; $run = 0; $best = 0; $temps = [];
                foreach ($days as $d) {
                    $r = (float)$d['rainfall_mm']; $rain += $r;
                    if ($r >= 1.0) { $rainDays++; $run = 0; } else { $run++; $best = max($best, $run); }
                    if ($d['temp_c'] !== null) $temps[] = (float)$d['temp_c'];
                }
                $span = max(1, (int)$cy['duration_days'] + 1);
                $cov = round(count($days) / $span * 100);
                $cy['weather'] = ['days_logged' => count($days), 'coverage_pct' => min(100, $cov), 'rain_mm' => $days ? round($rain) : null, 'rain_days' => $days ? $rainDays : null,
                                  'longest_dry_spell' => $days ? $best : null, 'avg_temp_c' => $temps ? round(array_sum($temps) / count($temps), 1) : null];
                if ($cov < 70) $gaps[] = $days ? "Weather logged for only {$cov}% of the season" : 'No weather records for the season';
            }

            // Soil: the test closest before planting (or within 60 days after)
            $cy['soil'] = null;
            if ($start) {
                $st = $q('SELECT test_date, ph, nitrogen_mgkg, phosphorus_mgkg, potassium_mgkg, organic_matter_pct FROM soil_tests WHERE field_id = ? AND test_date <= DATE_ADD(?, INTERVAL 60 DAY) ORDER BY test_date DESC LIMIT 1', [$c['field_id'], $start]);
                if ($st) $cy['soil'] = array_map(function ($v) { return is_numeric($v) ? (float)$v : $v; }, $st[0]);
            }
            if (!$cy['soil']) $gaps[] = 'No soil test for the field before planting';

            if ($money) {
                $ex = $q("SELECT COALESCE(SUM(amount), 0) AS t FROM finance_transactions WHERE crop_id = ? AND type = 'expense'", [$id])[0];
                $total = round($inputCost + (float)$ex['t'], 2);
                $cy['costs'] = ['inputs_used' => round($inputCost, 2), 'tagged_expenses' => round((float)$ex['t'], 2), 'total' => $total,
                                'per_ha' => $area && $total ? round($total / $area, 2) : null, 'per_kg' => $yield && $total ? round($total / $yield, 2) : null];
            }

            $cy['gaps'] = $gaps;
            $cycles[] = $cy;
        }

        // Cycle number per crop (1 = first planting on record), in planting order
        foreach ($cycles as $i => &$cy) $cy['cycle_no'] = $i + 1;
        unset($cy);
        $withYield = array_values(array_filter($cycles, function ($c) { return $c['yield_t_ha'] !== null; }));
        $k = CropKnowledge::find($cropName);
        return [
            'crop' => $rows ? $rows[0]['crop_name'] : $cropName,
            'reference' => $k ? ['typical_yield_t_ha' => $k['yield_t_ha'], 'water_need_mm' => $k['water_mm'], 'days_to_harvest' => $k['days'], 'irrigated' => $k['irrigated']] : null,
            'cycles' => $cycles,
            'cycles_with_yield' => count($withYield),
            'money' => $money,
            'generated_at' => date('c'),
        ];
    }

    /**
     * What differs between the cycles, worked out from the figures only. Each finding says whether the data shows it
     * ('data': a measured difference) or only suggests it ('hypothesis': a pattern over too few seasons to be sure, or
     * a possible reason). Returns findings, differences between the best and weakest cycle, suggestions and gaps.
     */
    public static function compare(array $facts): array {
        $cycles = $facts['cycles'];
        $y = array_values(array_filter($cycles, function ($c) { return $c['yield_t_ha'] !== null; }));
        $n = count($y);
        $out = ['findings' => [], 'differences' => [], 'suggestions' => [], 'gaps' => [], 'sufficient' => $n >= 2,
                'pattern_threshold' => self::MIN_FOR_PATTERN, 'cycles_with_yield' => $n];

        if (!$cycles) { $out['gaps'][] = 'No cycles of this crop are recorded on your farms.'; return $out; }
        if ($n === 0) $out['gaps'][] = 'None of these cycles has both a yield and an area, so their performance cannot be compared yet.';
        elseif ($n === 1) $out['gaps'][] = 'Only one cycle has a yield per hectare. Comparisons need at least two harvested cycles.';
        elseif ($n < self::MIN_FOR_PATTERN) $out['gaps'][] = "Only {$n} cycles have a yield. Differences between them are facts, but any pattern across seasons is a hypothesis until there are at least " . self::MIN_FOR_PATTERN . '.';

        if ($n >= 1) {
            usort($y, function ($a, $b) { return $b['yield_t_ha'] <=> $a['yield_t_ha']; });
            $best = $y[0]; $worst = $y[$n - 1];
            $ref = $facts['reference']['typical_yield_t_ha'] ?? null;
            foreach ($y as $c) {
                $txt = "{$c['label']}: " . self::num($c['yield_t_ha']) . ' t/ha (' . self::num($c['yield_kg']) . ' kg on ' . self::num($c['area_ha']) . ' ha' . ($c['area_source'] === 'whole field' ? ', whole field' : '') . ')';
                if ($ref) $txt .= ', ' . ($c['yield_t_ha'] >= $ref ? 'at or above' : 'below') . ' the typical ' . self::num($ref) . ' t/ha';
                $out['findings'][] = ['text' => $txt . '.', 'kind' => 'data', 'cycles' => [$c['id']]];
            }
            if ($n >= 2 && $best['id'] !== $worst['id']) {
                $gap = $worst['yield_t_ha'] > 0 ? round(($best['yield_t_ha'] - $worst['yield_t_ha']) / $worst['yield_t_ha'] * 100) : null;
                $out['findings'][] = ['text' => "The best cycle ({$best['label']}) yielded " . self::num($best['yield_t_ha']) . ' t/ha, ' . ($gap !== null ? $gap . '% more than' : 'against')
                    . " the weakest ({$worst['label']}, " . self::num($worst['yield_t_ha']) . ' t/ha).', 'kind' => 'data', 'cycles' => [$best['id'], $worst['id']]];
                foreach (self::factors() as $key => [$label, $unit, $get]) {
                    $a = $get($best); $b = $get($worst);
                    if ($a === null || $b === null || $a == $b) continue;
                    $out['differences'][] = ['factor' => $key, 'label' => $label, 'best' => $a, 'weakest' => $b, 'unit' => $unit,
                        'text' => "{$label}: " . self::num($a) . "{$unit} in the best cycle against " . self::num($b) . "{$unit} in the weakest."];
                }
                // A pattern needs the factor and the yield to move together across every cycle, and enough cycles.
                // For a crop that is normally irrigated, rain says little unless the watering of every cycle is on record.
                $irrigated = !empty($facts['reference']['irrigated']);
                $wateringUnknown = $irrigated && array_filter($y, function ($c) { return !$c['irrigation']['events']; });
                if ($wateringUnknown) $out['gaps'][] = 'Watering is not recorded for every cycle of this irrigated crop, so rain cannot be compared with yield.';
                foreach (self::factors() as $key => [$label, $unit, $get]) {
                    if ($wateringUnknown && in_array($key, ['rain', 'dry_spell'], true)) continue;
                    $pairs = [];
                    foreach ($y as $c) { $v = $get($c); if ($v !== null) $pairs[] = [$v, $c['yield_t_ha']]; }
                    if (count($pairs) < 3) continue;
                    $rho = self::spearman($pairs);
                    if ($rho === null || abs($rho) < 0.8) continue;
                    $dir = $rho > 0 ? 'higher' : 'lower';
                    $kind = count($pairs) >= self::MIN_FOR_PATTERN ? 'data' : 'hypothesis';
                    $out['findings'][] = ['text' => "Across " . count($pairs) . " cycles, the cycles with {$dir} " . lcfirst($label) . " yielded more (rank correlation " . number_format($rho, 2) . ')'
                        . ($kind === 'hypothesis' ? '. With so few seasons this may be chance or another cause, so treat it as a hypothesis to test.' : '. This is an association, not proof of cause.'),
                        'kind' => $kind, 'cycles' => array_column($y, 'id'), 'factor' => $key];
                }
            }
        }

        // Possible reasons for a weak cycle: stated as hypotheses, only from what was recorded
        foreach ($y as $c) {
            if ($n < 2 || $c['id'] !== ($y[$n - 1]['id'] ?? null)) continue;
            $why = [];
            if ($c['pests']['high'] > 0) $why[] = $c['pests']['high'] . ' high-severity pest or disease report' . ($c['pests']['high'] === 1 ? '' : 's');
            if (($c['weather']['longest_dry_spell'] ?? 0) >= 14 && !$c['irrigation']['events']) $why[] = 'a ' . $c['weather']['longest_dry_spell'] . '-day dry spell without irrigation';
            if (($c['loss_pct'] ?? 0) >= 10) $why[] = self::num($c['loss_pct']) . '% of the harvest lost';
            $need = $facts['reference']['water_need_mm'] ?? null;
            $waterKnown = $c['weather']['rain_mm'] !== null && $c['weather']['coverage_pct'] >= 70 && (empty($facts['reference']['irrigated']) || $c['irrigation']['applied_mm'] !== null);
            if ($need && $waterKnown && $c['weather']['rain_mm'] + (float)$c['irrigation']['applied_mm'] < $need[0]) {
                $why[] = 'rain and irrigation together (' . self::num($c['weather']['rain_mm'] + (float)$c['irrigation']['applied_mm']) . ' mm) below the ' . $need[0] . ' mm the crop needs';
            }
            if ($why) $out['findings'][] = ['text' => "Possible reasons the {$c['label']} cycle did worst: " . implode('; ', $why) . '. These are recorded conditions, not proven causes.', 'kind' => 'hypothesis', 'cycles' => [$c['id']]];
        }

        // Suggestions: always about the next cycle, never a copy of an old spray programme
        $all = $cycles;
        $noResults = array_filter($all, function ($c) { return $c['sprays']['applications'] && !$c['sprays']['outcomes_recorded']; });
        if ($noResults) $out['suggestions'][] = ['text' => 'Record whether each spray worked (Crops > Activities > result). Without results, the spray programmes of different seasons cannot be compared on effect, only on timing.', 'basis' => 'gap'];
        if (array_filter($all, function ($c) { return !$c['soil']; })) $out['suggestions'][] = ['text' => 'Test the soil before the next planting, so fertiliser can be compared against what the soil actually had.', 'basis' => 'gap'];
        if (array_filter($all, function ($c) { return $c['area_source'] !== 'recorded'; })) $out['suggestions'][] = ['text' => 'Record the area planted on each crop. Where it is missing the whole field is assumed, which understates the yield per hectare of a part-field planting.', 'basis' => 'gap'];
        if (array_filter($all, function ($c) { return $c['growth']['measurements'] === 0 && $c['status'] !== 'planned'; })) $out['suggestions'][] = ['text' => 'Take a few growth measurements each cycle (height, canopy) so slow growth shows up before harvest.', 'basis' => 'gap'];
        foreach ($out['findings'] as $f) {
            if (($f['factor'] ?? null) && $f['kind'] === 'hypothesis') {
                $out['suggestions'][] = ['text' => 'Test the hypothesis about ' . lcfirst(self::factors()[$f['factor']][0]) . ' in the next cycle: keep everything else as close to your best season as you can and record the result.', 'basis' => 'hypothesis'];
            }
        }
        $out['suggestions'][] = ['text' => 'Past spray programmes are a record of what was done, not a prescription. Choose any treatment for the pest actually found now, the crop\'s current stage and the product label (rate, interval, pre-harvest interval, protective equipment).', 'basis' => 'safety'];

        foreach ($cycles as $c) foreach ($c['gaps'] as $g) $out['gaps'][] = $c['label'] . ': ' . $g;
        return $out;
    }

    /** The factors compared between cycles: key => [label, unit, value getter]. */
    public static function factors(): array {
        return [
            'sprays'      => ['Number of sprays', '', function ($c) { return $c['sprays']['applications']; }],
            'fertilizer'  => ['Number of fertiliser applications', '', function ($c) { return $c['fertilizer']['applications']; }],
            'pests'       => ['Pest and disease reports', '', function ($c) { return $c['pests']['reports']; }],
            'pests_high'  => ['High-severity pest reports', '', function ($c) { return $c['pests']['high']; }],
            'rain'        => ['Rain during the season', ' mm', function ($c) { return $c['weather']['coverage_pct'] >= 70 ? $c['weather']['rain_mm'] : null; }],
            'dry_spell'   => ['Longest dry spell', ' days', function ($c) { return $c['weather']['coverage_pct'] >= 70 ? $c['weather']['longest_dry_spell'] : null; }],
            'irrigation'  => ['Irrigation applied', ' mm', function ($c) { return $c['irrigation']['applied_mm']; }],
            'duration'    => ['Days from planting to harvest', ' days', function ($c) { return $c['status'] === 'harvested' ? $c['duration_days'] : null; }],
            'losses'      => ['Harvest losses', '%', function ($c) { return $c['loss_pct']; }],
        ];
    }

    /** Spearman rank correlation of [x, y] pairs; null when either side does not vary. */
    public static function spearman(array $pairs): ?float {
        $rank = function (array $v) { $s = $v; asort($s); $r = []; $i = 0; $vals = array_values($s); $keys = array_keys($s);
            while ($i < count($vals)) { $j = $i; while ($j + 1 < count($vals) && $vals[$j + 1] == $vals[$i]) $j++; for ($k = $i; $k <= $j; $k++) $r[$keys[$k]] = ($i + $j) / 2 + 1; $i = $j + 1; }
            ksort($r); return array_values($r); };
        $x = $rank(array_column($pairs, 0)); $y = $rank(array_column($pairs, 1));
        $n = count($x); $mx = array_sum($x) / $n; $my = array_sum($y) / $n;
        $sxy = 0; $sx = 0; $sy = 0;
        for ($i = 0; $i < $n; $i++) { $sxy += ($x[$i] - $mx) * ($y[$i] - $my); $sx += ($x[$i] - $mx) ** 2; $sy += ($y[$i] - $my) ** 2; }
        return ($sx > 0 && $sy > 0) ? $sxy / sqrt($sx * $sy) : null;
    }

    /** Quantities added up per unit (kg, L ...), so different units are never mixed. */
    private static function sumByUnit(array $rows): array {
        $t = [];
        foreach ($rows as $r) if ($r['quantity'] !== null && $r['unit']) $t[$r['unit']] = round(($t[$r['unit']] ?? 0) + $r['quantity'], 2);
        return $t;
    }

    /** "Mancozeb 2.5 kg/ha, rain expected" -> "Mancozeb": the product named at the start of a free-text note, if any. */
    private static function productFromNotes(string $notes): ?string {
        $n = trim($notes);
        if ($n === '') return null;
        $first = preg_split('/[,;(\-]| at | \d/u', $n)[0];
        $first = trim($first);
        return $first !== '' && mb_strlen($first) <= 60 ? $first : null;
    }

    public static function num($v): string {
        if ($v === null) return '—';
        $f = (float)$v;
        return abs($f - round($f)) < 0.005 ? number_format($f, 0, '.', ',') : number_format($f, abs($f) < 1 ? 2 : 1, '.', ',');
    }
}
