<?php
/**
 * FFMS Insights — read-only analysis built from the farm's own records.
 *
 *   /mortality-analysis   deaths by species, cause, month and age; clusters worth a vet's attention
 *   /yield-comparison     expected versus actual yield for every crop, with the factors that explain the gap
 *   /revenue-forecast     expected harvest and (finance roles only) expected revenue with a low / base / high range
 *   /crop-selection       what to plant on a field, with the reasoning behind each suggestion
 *
 * Every figure comes with its basis ("your previous crops" or "a typical guide value") so nobody has to guess how
 * much to trust it. Money never leaves this file for a role that cannot see finance: those fields are simply absent.
 */

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../advisor_core/CropKnowledge.php';

class InsightController extends BaseController {

    private function farmCond(array $user, string $col): string {
        $c = $this->scopeWhere($user, $col);
        if (!empty($_GET['farm_id'])) $c .= " AND {$col} = " . (int)$_GET['farm_id'];
        return $c;
    }
    private function q(string $sql, array $p = []): array { $s = $this->db->prepare($sql); $s->execute($p); return $s->fetchAll(); }
    private function one(string $sql, array $p = [], $d = null) { $r = $this->q($sql, $p); return $r ? array_values($r[0])[0] : $d; }
    private function canMoney(array $user): bool { return RBAC::allows($user['role'], 'finance_transactions', 'summary'); }

    // ── Mortality ────────────────────────────────────────────────────────────

    public function mortality(): void {
        $user = Middleware::authorize('mortality_analysis', 'view');
        $from = !empty($_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-12 months'));
        $to = !empty($_GET['to']) ? $_GET['to'] : date('Y-m-d');
        $cond = $this->farmCond($user, 'a.farm_id');

        $deaths = $this->q("
            SELECT e.id, e.event_date, COALESCE(e.cause, 'unknown') AS cause, a.species, a.dob, a.tag_number
            FROM animal_events e JOIN animals a ON a.id = e.animal_id
            WHERE e.event_type = 'death' AND e.event_date BETWEEN ? AND ? AND {$cond} ORDER BY e.event_date", [$from, $to]);
        $alive = []; foreach ($this->q("SELECT a.species, COUNT(*) n FROM animals a WHERE a.status = 'alive' AND {$cond} GROUP BY a.species") as $r) $alive[$r['species']] = (int)$r['n'];
        $births = []; foreach ($this->q("
            SELECT a.species, SUM(GREATEST(COALESCE(e.litter_size, 1) - COALESCE(e.stillborn, 0), 1)) n
            FROM animal_events e JOIN animals a ON a.id = e.animal_id
            WHERE e.event_type = 'birth' AND e.event_date BETWEEN ? AND ? AND {$cond} GROUP BY a.species", [$from, $to]) as $r) $births[$r['species']] = (int)$r['n'];
        $unrecorded = (int)$this->one("SELECT COUNT(*) FROM animals a WHERE a.status = 'dead' AND NOT EXISTS (SELECT 1 FROM animal_events e WHERE e.animal_id = a.id AND e.event_type = 'death') AND {$cond}", [], 0);

        $bySpecies = []; $byCause = []; $byMonth = []; $byAge = ['Under 1 month' => 0, '1 to 6 months' => 0, '6 to 12 months' => 0, 'Over 1 year' => 0, 'Age unknown' => 0];
        $young = 0;
        foreach ($deaths as $d) {
            $sp = $d['species'];
            $bySpecies[$sp] = ($bySpecies[$sp] ?? 0) + 1;
            $byCause[$d['cause']] = ($byCause[$d['cause']] ?? 0) + 1;
            $m = substr($d['event_date'], 0, 7); $byMonth[$m] = ($byMonth[$m] ?? 0) + 1;
            if (!$d['dob']) { $byAge['Age unknown']++; continue; }
            $months = (strtotime($d['event_date']) - strtotime($d['dob'])) / (30.44 * 86400);
            if ($months < 1) $byAge['Under 1 month']++; elseif ($months < 6) $byAge['1 to 6 months']++; elseif ($months < 12) $byAge['6 to 12 months']++; else $byAge['Over 1 year']++;
            if ($months < 6) $young++;
        }

        $species = array_unique(array_merge(array_keys($alive), array_keys($bySpecies), array_keys($births)));
        $rows = [];
        foreach ($species as $sp) {
            $dead = $bySpecies[$sp] ?? 0; $risk = ($alive[$sp] ?? 0) + $dead;
            $causes = array_filter($deaths, function ($x) use ($sp) { return $x['species'] === $sp; });
            $cc = []; foreach ($causes as $x) $cc[$x['cause']] = ($cc[$x['cause']] ?? 0) + 1; arsort($cc);
            $rows[] = ['species' => $sp, 'alive' => $alive[$sp] ?? 0, 'births' => $births[$sp] ?? 0, 'deaths' => $dead, 'at_risk' => $risk,
                       'rate_pct' => $risk > 0 ? round($dead / $risk * 100, 1) : null, 'top_cause' => $cc ? array_key_first($cc) : null];
        }
        usort($rows, function ($a, $b) { return $b['deaths'] <=> $a['deaths']; });

        // Clusters: three or more deaths of one species inside any 14-day window deserve a vet's attention
        $clusters = [];
        foreach (array_keys($bySpecies) as $sp) {
            $dates = array_values(array_map(function ($x) { return $x['event_date']; }, array_filter($deaths, function ($x) use ($sp) { return $x['species'] === $sp; })));
            for ($i = 0; $i < count($dates); $i++) {
                $j = $i; while ($j + 1 < count($dates) && (strtotime($dates[$j + 1]) - strtotime($dates[$i])) <= 14 * 86400) $j++;
                if ($j - $i + 1 >= 3) {
                    $clusters[$sp . $dates[$i]] = ['species' => $sp, 'from' => $dates[$i], 'to' => $dates[$j], 'count' => $j - $i + 1];
                    $i = $j;
                }
            }
        }
        $totalBirths = array_sum($births); $totalDead = count($deaths); $totalAlive = array_sum($alive);
        arsort($byCause); ksort($byMonth);
        $this->sendSuccess([
            'period' => ['from' => $from, 'to' => $to],
            'summary' => [
                'deaths' => $totalDead, 'alive' => $totalAlive, 'births' => $totalBirths, 'unrecorded_deaths' => $unrecorded,
                'rate_pct' => ($totalAlive + $totalDead) > 0 ? round($totalDead / ($totalAlive + $totalDead) * 100, 1) : null,
                'young_deaths' => $young, 'pre_weaning_pct' => $totalBirths > 0 ? round($young / $totalBirths * 100, 1) : null,
                'top_cause' => $byCause ? array_key_first($byCause) : null, 'worst_species' => $rows && $rows[0]['deaths'] > 0 ? $rows[0]['species'] : null,
            ],
            'by_species' => $rows,
            'by_cause' => array_map(function ($k, $v) use ($totalDead) { return ['cause' => $k, 'deaths' => $v, 'pct' => $totalDead ? round($v / $totalDead * 100, 1) : 0]; }, array_keys($byCause), array_values($byCause)),
            'by_month' => array_map(function ($k, $v) { return ['month' => $k, 'deaths' => $v]; }, array_keys($byMonth), array_values($byMonth)),
            'by_age' => array_map(function ($k, $v) { return ['age' => $k, 'deaths' => $v]; }, array_keys($byAge), array_values($byAge)),
            'clusters' => array_values($clusters),
            'note' => 'Rates use animals alive now plus deaths in the period as the headcount at risk. Deaths recorded only as a status (no event) cannot be placed in time and are counted separately as "unrecorded".',
        ]);
    }

    // ── Yield: expected, actual and why ──────────────────────────────────────

    /** Expected yield per hectare for a crop: the farm's own earlier crops of the same name, else the guide value. */
    private function expectedPerHa(array $history, int $farm, string $name, string $before): array {
        $key = $farm . '|' . strtolower($name);
        $list = array_filter($history[$key] ?? [], function ($h) use ($before) { return $h['date'] < $before; });
        if ($list) {
            $vals = array_column($list, 'per_ha');
            return ['per_ha' => array_sum($vals) / count($vals), 'basis' => 'your previous ' . count($vals) . ' crop' . (count($vals) === 1 ? '' : 's'), 'own' => count($vals)];
        }
        $k = CropKnowledge::find($name);
        if ($k) return ['per_ha' => $k['yield_t_ha'] * 1000, 'basis' => 'a typical guide value for this crop', 'own' => 0];
        return ['per_ha' => null, 'basis' => 'no history and no guide value', 'own' => 0];
    }

    /** All the farm's crops with the fields they need, oldest first, plus the per-hectare yield of each harvested one. */
    private function cropRows(array $user): array {
        $rows = $this->q("
            SELECT c.id, c.crop_name, c.variety, c.status, c.planting_date, c.expected_harvest_date, c.actual_harvest_date, c.yield_kg,
                   f.id AS field_id, f.name AS field_name, f.farm_id, fm.name AS farm_name,
                   COALESCE(c.area_ha, (SELECT lp.area_ha FROM land_use_plans lp WHERE lp.field_id = f.id AND lp.area_ha IS NOT NULL AND lp.area_ha > 0 AND LOWER(lp.planned_crop) LIKE CONCAT('%', LOWER(c.crop_name), '%')
                             ORDER BY lp.id DESC LIMIT 1), f.size_hectares) AS size_hectares, (c.area_ha IS NOT NULL) AS area_on_crop,
                   (SELECT COUNT(*) FROM land_use_plans lp WHERE lp.field_id = f.id AND lp.area_ha IS NOT NULL AND lp.area_ha > 0 AND LOWER(lp.planned_crop) LIKE CONCAT('%', LOWER(c.crop_name), '%')) AS area_from_plan,
                   COALESCE((SELECT SUM(h.quantity_kg) FROM harvests h WHERE h.crop_id = c.id), 0) AS harvested_kg,
                   COALESCE((SELECT SUM(h.losses_kg) FROM harvests h WHERE h.crop_id = c.id), 0) AS losses_kg
            FROM crops c JOIN fields f ON f.id = c.field_id JOIN farms fm ON fm.id = f.farm_id
            WHERE " . $this->farmCond($user, 'f.farm_id') . " ORDER BY c.planting_date ASC, c.id ASC");
        foreach ($rows as &$r) {
            $r['actual_kg'] = (float)$r['harvested_kg'] > 0 ? (float)$r['harvested_kg'] : (float)$r['yield_kg'];
        }
        return $rows;
    }

    private function history(array $crops): array {
        $h = [];
        foreach ($crops as $c) {
            $ha = (float)$c['size_hectares'];
            if ($c['status'] === 'harvested' && $c['actual_kg'] > 0 && $ha > 0) {
                $h[$c['farm_id'] . '|' . strtolower($c['crop_name'])][] = ['date' => $c['planting_date'], 'per_ha' => $c['actual_kg'] / $ha];
            }
        }
        return $h;
    }

    public function yieldComparison(): void {
        $user = Middleware::authorize('yield_comparison', 'view');
        $crops = $this->cropRows($user);
        $hist = $this->history($crops);
        $out = []; $errs = []; $above = 0; $below = 0; $totExp = 0.0; $totAct = 0.0;
        foreach (array_reverse($crops) as $c) {
            $ha = (float)$c['size_hectares'];
            $exp = $this->expectedPerHa($hist, (int)$c['farm_id'], $c['crop_name'], (string)$c['planting_date']);
            $expKg = ($exp['per_ha'] !== null && $ha > 0) ? $exp['per_ha'] * $ha : null;
            $done = in_array($c['status'], ['harvested', 'failed'], true);
            $row = ['crop_id' => (int)$c['id'], 'crop_name' => $c['crop_name'], 'variety' => $c['variety'], 'field_name' => $c['field_name'], 'farm_name' => $c['farm_name'], 'hectares' => $ha,
                    'status' => $c['status'], 'planting_date' => $c['planting_date'], 'harvest_date' => $c['actual_harvest_date'] ?: $c['expected_harvest_date'],
                    'area_basis' => (int)$c['area_on_crop'] ? 'area recorded on the crop' : ((int)$c['area_from_plan'] > 0 ? 'area from the land-use plan' : 'the whole field, no crop area recorded'),
                    'expected_kg' => $expKg !== null ? round($expKg) : null, 'expected_per_ha' => $exp['per_ha'] !== null ? round($exp['per_ha']) : null, 'basis' => $exp['basis'],
                    'actual_kg' => $done || $c['actual_kg'] > 0 ? round($c['actual_kg']) : null, 'actual_per_ha' => ($c['actual_kg'] > 0 && $ha > 0) ? round($c['actual_kg'] / $ha) : null,
                    'losses_kg' => round((float)$c['losses_kg']), 'variance_pct' => null, 'verdict' => null, 'factors' => []];
            if ($done && $expKg) {
                $var = ($c['actual_kg'] - $expKg) / $expKg * 100;
                $row['variance_pct'] = round($var, 1);
                $row['verdict'] = $c['status'] === 'failed' ? 'Failed crop' : (abs($var) <= 10 ? 'On target' : ($var > 0 ? 'Above expectation' : 'Below expectation'));
                $errs[] = abs($var); $totExp += $expKg; $totAct += $c['actual_kg'];
                if ($var > 10) $above++; elseif ($var < -10) $below++;
                $row['factors'] = $this->yieldFactors($c, $var);
            } elseif (!$done) { $row['verdict'] = 'Still growing'; }
            $out[] = $row;
        }
        $this->sendSuccess([
            'summary' => ['compared' => count($errs), 'avg_error_pct' => $errs ? round(array_sum($errs) / count($errs), 1) : null, 'above' => $above, 'below' => $below,
                          'expected_kg' => round($totExp), 'actual_kg' => round($totAct)],
            'crops' => $out,
            'note' => 'Expected yield is what the farm\'s own earlier crops of the same kind produced per hectare; where there is no history it is a typical guide value. It is judged against what actually came off the field.',
        ]);
    }

    /** Plain-language reasons a season came in above or below expectation (rain, dry spell, pests, losses). */
    private function yieldFactors(array $c, float $var): array {
        $out = [];
        $end = $c['actual_harvest_date'] ?: ($c['expected_harvest_date'] ?: date('Y-m-d'));
        $days = $this->q('SELECT date, rainfall_mm FROM weather_logs WHERE farm_id = ? AND date BETWEEN ? AND ? ORDER BY date', [$c['farm_id'], $c['planting_date'], $end]);
        $k = CropKnowledge::find($c['crop_name']);
        if (count($days) > 20) {
            $rain = 0.0; $run = 0; $best = 0;
            foreach ($days as $d) { $r = (float)$d['rainfall_mm']; $rain += $r; if ($r < 1.0) { $run++; $best = max($best, $run); } else $run = 0; }
            if ($k && !$k['irrigated']) {
                if ($rain < $k['water_mm'][0]) $out[] = 'Rain during the season was ' . round($rain) . ' mm, below the roughly ' . $k['water_mm'][0] . ' mm this crop needs.';
                elseif ($rain > $k['water_mm'][1] * 1.3) $out[] = 'It was a very wet season (' . round($rain) . ' mm), which can cause waterlogging and disease.';
                else $out[] = 'Rain was ' . round($rain) . ' mm, within what this crop normally needs.';
            } else $out[] = 'Rain during the season was ' . round($rain) . ' mm' . ($k && $k['irrigated'] ? ' (this crop relies on irrigation)' : '') . '.';
            if ($best >= 14) $out[] = 'The longest dry spell was ' . $best . ' days, long enough to stress the crop.';
        }
        $pests = $this->q("SELECT COUNT(*) n, SUM(severity = 'high') hi FROM pest_disease_reports WHERE field_id = ? AND date BETWEEN ? AND ?", [$c['field_id'], $c['planting_date'], $end])[0];
        if ((int)$pests['n'] > 0) $out[] = (int)$pests['n'] . ' pest or disease report' . ((int)$pests['n'] === 1 ? '' : 's') . ' on this field during the season' . ((int)$pests['hi'] > 0 ? ' (' . (int)$pests['hi'] . ' high severity)' : '') . '.';
        if ((float)$c['losses_kg'] > 0 && $c['actual_kg'] > 0) $out[] = 'Losses at harvest were ' . round((float)$c['losses_kg'] / ($c['actual_kg'] + (float)$c['losses_kg']) * 100, 1) . '% of what was picked.';
        if ($c['status'] === 'failed') $out[] = 'The crop was recorded as failed.';
        if (!$out) $out[] = $var < 0 ? 'No weather or pest records explain the shortfall; check inputs and planting date.' : 'No unusual conditions were recorded.';
        return $out;
    }

    // ── Expected revenue ─────────────────────────────────────────────────────

    public function revenueForecast(): void {
        $user = Middleware::authorize('revenue_forecast', 'view');
        $money = $this->canMoney($user);
        $crops = $this->cropRows($user); $hist = $this->history($crops);
        $rows = []; $sum = ['expected_kg' => 0.0, 'low' => 0.0, 'base' => 0.0, 'high' => 0.0];
        foreach ($crops as $c) {
            if (!in_array($c['status'], ['growing', 'planned'], true)) continue;
            $farm = (int)$c['farm_id']; $ha = (float)$c['size_hectares'];
            $exp = $this->expectedPerHa($hist, $farm, $c['crop_name'], '9999-12-31');
            $expKg = ($exp['per_ha'] !== null && $ha > 0) ? $exp['per_ha'] * $ha : null;
            $know = CropKnowledge::find($c['crop_name']);
            $harvest = $c['expected_harvest_date'];

            // Price evidence: the farm's own price log first, then what it achieved selling, then a guide value
            $mp = $this->q("SELECT MIN(price_per_kg) lo, AVG(price_per_kg) av, MAX(price_per_kg) hi, COUNT(*) n FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) AND price_date >= DATE_SUB(CURDATE(), INTERVAL 120 DAY)", [$farm, $c['crop_name']])[0];
            $recent = (float)$this->one("SELECT AVG(price_per_kg) FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) AND price_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)", [$farm, $c['crop_name']], 0);
            $prior = (float)$this->one("SELECT AVG(price_per_kg) FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) AND price_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 120 DAY) AND DATE_SUB(CURDATE(), INTERVAL 60 DAY)", [$farm, $c['crop_name']], 0);
            $trend = ($recent > 0 && $prior > 0) ? round(($recent - $prior) / $prior * 100, 1) : null;
            if ((int)$mp['n'] > 0) { $base = $recent > 0 ? $recent : (float)$mp['av']; $lo = min((float)$mp['lo'], $base * 0.85); $hi = max((float)$mp['hi'], $base * 1.1); $pbasis = 'your market price log (' . (int)$mp['n'] . ' readings)'; }
            else {
                $ach = (float)$this->one("SELECT AVG(so.unit_price) FROM sales_orders so JOIN harvests h ON h.id = so.harvest_id JOIN crops cc ON cc.id = h.crop_id WHERE so.farm_id = ? AND LOWER(cc.crop_name) = LOWER(?)", [$farm, $c['crop_name']], 0);
                if ($ach > 0) { $base = $ach; $pbasis = 'the average you achieved selling this crop'; }
                elseif ($know) { $base = (float)$know['price_kg']; $pbasis = 'a typical guide price'; }
                else { $base = 0; $pbasis = 'no price information'; }
                $lo = $base * 0.85; $hi = $base * 1.1;
            }

            // Best selling period from the price log (needs readings from at least three different months)
            $months = $this->q("SELECT MONTH(price_date) m, AVG(price_per_kg) av FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) GROUP BY MONTH(price_date)", [$farm, $c['crop_name']]);
            $best = null;
            if (count($months) >= 3) {
                $all = array_sum(array_column($months, 'av')) / count($months);
                usort($months, function ($a, $b) { return $b['av'] <=> $a['av']; });
                $best = ['month' => date('F', mktime(0, 0, 0, (int)$months[0]['m'], 1)), 'premium_pct' => $all > 0 ? round(($months[0]['av'] - $all) / $all * 100) : null];
            }

            // Storage: free space in the farm's stores of the right kind
            $cold = in_array($c['crop_name'], ['Tomatoes', 'Cabbage', 'Onions', 'Rape'], true);
            $free = (float)$this->one("SELECT COALESCE(SUM(w.capacity_kg - COALESCE((SELECT SUM(ws.quantity_kg) FROM warehouse_stock ws WHERE ws.warehouse_id = w.id AND ws.date_out IS NULL), 0)), 0) FROM warehouses w WHERE w.farm_id = ? AND w.type = ?", [$farm, $cold ? 'cold' : 'dry'], 0);
            $risks = [];
            if ($expKg && $free < $expKg) $risks[] = 'Expected harvest (' . number_format($expKg, 0) . ' kg) is more than the free ' . ($cold ? 'cold' : 'dry') . ' storage (' . number_format(max(0, $free), 0) . ' kg). Plan dispatch straight from the field or arrange extra space.';
            if ($trend !== null && $trend <= -8) $risks[] = 'Prices for this crop have fallen ' . abs($trend) . '% over the last two months.';
            $wholeField = !(int)$c['area_on_crop'] && !(int)$c['area_from_plan'];
            if ($wholeField) $risks[] = 'No planted area is recorded for this crop, so the whole field (' . number_format($ha, 1) . ' ha) is assumed. Enter the area planted on the Crops page for a realistic figure.';
            if ($exp['own'] === 0) $risks[] = 'No earlier crop of this kind on this farm, so the yield is a general guide value and could be well off.';
            if ($harvest && strtotime($harvest) <= strtotime('+14 days')) $risks[] = 'Harvest is due within two weeks: line up labour, packaging and buyers now.';

            $row = ['crop_id' => (int)$c['id'], 'crop_name' => $c['crop_name'], 'field_name' => $c['field_name'], 'farm_name' => $c['farm_name'], 'hectares' => $ha, 'status' => $c['status'],
                    'area_basis' => (int)$c['area_on_crop'] ? 'area recorded on the crop' : ((int)$c['area_from_plan'] > 0 ? 'area from the land-use plan' : 'the whole field, no crop area recorded'),
                    'expected_harvest_date' => $harvest, 'expected_kg' => $expKg !== null ? round($expKg) : null, 'expected_per_ha' => $exp['per_ha'] !== null ? round($exp['per_ha']) : null,
                    'yield_basis' => $exp['basis'], 'storage_free_kg' => round(max(0, $free)), 'storage_ok' => $expKg === null ? null : $free >= $expKg,
                    'best_selling_month' => $best, 'risks' => $risks,
                    'confidence' => $wholeField ? 'low' : (($exp['own'] >= 2 && (int)$mp['n'] >= 3) ? 'high' : (($exp['own'] >= 1 || (int)$mp['n'] >= 3) ? 'medium' : 'low'))];
            if ($money) {
                // Contracts already agreed for this crop cover part of the harvest at their own price
                $ct = $this->q("SELECT SUM(GREATEST(c2.quantity_kg - COALESCE((SELECT SUM(d.quantity_kg) FROM dispatches d WHERE d.contract_id = c2.id AND d.status IN ('in_transit','delivered')), 0), 0)) AS remaining,
                                       SUM(c2.price_per_kg * GREATEST(c2.quantity_kg - COALESCE((SELECT SUM(d.quantity_kg) FROM dispatches d WHERE d.contract_id = c2.id AND d.status IN ('in_transit','delivered')), 0), 0)) AS worth
                                FROM contracts c2 WHERE c2.farm_id = ? AND c2.status = 'active' AND c2.contract_type = 'buyer' AND LOWER(c2.crop_name) = LOWER(?) AND (c2.end_date IS NULL OR c2.end_date >= CURDATE())", [$farm, $c['crop_name']])[0];
                $contracted = $expKg ? min((float)$ct['remaining'], $expKg) : 0;
                $cprice = (float)$ct['remaining'] > 0 ? (float)$ct['worth'] / (float)$ct['remaining'] : 0;
                $open = max(0, ($expKg ?: 0) - $contracted);
                $rev = ['low' => $contracted * $cprice + $open * $lo, 'base' => $contracted * $cprice + $open * $base, 'high' => $contracted * $cprice + $open * $hi];
                $priced = $base > 0 && $expKg;
                $row += ['price_per_kg' => $priced ? round($base, 2) : null, 'price_low' => $priced ? round($lo, 2) : null, 'price_high' => $priced ? round($hi, 2) : null, 'price_basis' => $pbasis,
                         'price_trend_pct' => $trend, 'contracted_kg' => round($contracted), 'contract_price' => $cprice > 0 ? round($cprice, 2) : null,
                         'revenue_low' => $priced ? round($rev['low']) : null, 'revenue_base' => $priced ? round($rev['base']) : null, 'revenue_high' => $priced ? round($rev['high']) : null];
                if ($priced) foreach (['low', 'base', 'high'] as $k2) $sum[$k2] += $rev[$k2];
                if ($expKg && $contracted <= 0 && $expKg > 5000) $row['risks'][] = 'No buyer contract covers this harvest; all of it depends on the open market price.';
            }
            $sum['expected_kg'] += $expKg ?: 0;
            $rows[] = $row;
        }
        usort($rows, function ($a, $b) { return strcmp((string)$a['expected_harvest_date'], (string)$b['expected_harvest_date']); });
        $summary = ['crops' => count($rows), 'expected_kg' => round($sum['expected_kg'])];
        if ($money) $summary += ['revenue_low' => round($sum['low']), 'revenue_base' => round($sum['base']), 'revenue_high' => round($sum['high'])];
        $this->sendSuccess(['summary' => $summary, 'includes_money' => $money, 'crops' => $rows,
            'note' => 'A forecast, not a promise: it scales the farm\'s own past yields (or a guide value) to each field and prices it from your price log. The range shows what a 15% lower or 10% higher price would do.' . ($money ? '' : ' Revenue figures are left out for your role.')]);
    }

    // ── What to plant ────────────────────────────────────────────────────────

    public function cropSelection(): void {
        $user = Middleware::authorize('crop_selection', 'view');
        $fieldId = (int)($_GET['field_id'] ?? 0);
        $farm = $fieldId ? Scope::farmOf('field', $fieldId) : null;
        if ($farm === null || !Scope::hasFarm($user, $farm)) $this->sendError('NOT_FOUND', 'Choose one of your fields.', 404);
        $month = !empty($_GET['month']) ? max(1, min(12, (int)$_GET['month'])) : (int)date('n');
        $field = $this->q('SELECT f.name, f.size_hectares, f.soil_type, fm.name AS farm_name FROM fields f JOIN farms fm ON fm.id = f.farm_id WHERE f.id = ?', [$fieldId])[0];
        $ha = (float)$field['size_hectares'];

        $rain = $this->q("SELECT COALESCE(SUM(rainfall_mm), 0) AS mm, COUNT(*) AS n FROM weather_logs WHERE farm_id = ? AND date >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)", [$farm])[0];
        $rain12 = (float)$rain['mm']; $logged = (int)$rain['n'];
        $mTemp = $this->one("SELECT AVG(temp_c) FROM weather_logs WHERE farm_id = ? AND MONTH(date) = ? AND temp_c IS NOT NULL", [$farm, $month], null);
        if ($mTemp === null) $mTemp = $this->one("SELECT AVG(temp_c) FROM weather_logs WHERE farm_id = ? AND temp_c IS NOT NULL", [$farm], null);
        $irrig = (int)$this->one("SELECT COUNT(*) FROM irrigation_systems WHERE field_id = ? AND status = 'active'", [$fieldId], 0);
        $ph = $this->one("SELECT ph FROM soil_tests WHERE field_id = ? AND ph IS NOT NULL ORDER BY test_date DESC, id DESC LIMIT 1", [$fieldId], null);
        $last = array_column($this->q("SELECT crop_name FROM crops WHERE field_id = ? ORDER BY planting_date DESC, id DESC LIMIT 3", [$fieldId]), 'crop_name');
        $lastFam = array_map(function ($n) { return CropKnowledge::family($n); }, $last);
        $money = $this->canMoney($user); $seesContracts = RBAC::allows($user['role'], 'contracts', 'list');

        $out = [];
        foreach (CropKnowledge::all() as $name => $k) {
            $good = []; $warn = []; $score = 0;

            // Planting window (25)
            $in = in_array($month, $k['plant_months'], true);
            $near = in_array(($month % 12) + 1, $k['plant_months'], true) || in_array((($month + 10) % 12) + 1, $k['plant_months'], true);
            if ($in) { $score += 25; $good[] = 'This is a normal planting month for ' . strtolower($name) . '.'; }
            elseif ($near) { $score += 12; $warn[] = 'Just outside the usual planting window; it can still work with care.'; }
            else $warn[] = 'Not a normal planting month for this crop.';

            // Water (20)
            if ($k['irrigated']) {
                if ($irrig > 0) { $score += 20; $good[] = 'It needs irrigation and this field has an active system.'; }
                else $warn[] = 'It needs irrigation and no active system is registered on this field.';
            } elseif ($logged < 200) { $score += 10; $warn[] = 'Not enough rainfall records to judge whether the rain is enough.'; }
            elseif ($rain12 >= $k['water_mm'][0] && $rain12 <= $k['water_mm'][1] * 1.4) { $score += 20; $good[] = 'Rain over the last year (' . round($rain12) . ' mm) covers its need of about ' . $k['water_mm'][0] . ' to ' . $k['water_mm'][1] . ' mm.'; }
            elseif ($rain12 >= $k['water_mm'][0] * 0.8) { $score += 12; $warn[] = 'Rain over the last year (' . round($rain12) . ' mm) is slightly under its need of ' . $k['water_mm'][0] . ' mm+; supplementary water would help.'; }
            elseif ($irrig > 0) { $score += 12; $warn[] = 'Rain is low (' . round($rain12) . ' mm) but the field has irrigation to make up the difference.'; }
            else { $score += 4; $warn[] = 'Rain over the last year (' . round($rain12) . ' mm) is well under its need of ' . $k['water_mm'][0] . ' mm+.'; }

            // Temperature (15)
            if ($mTemp === null) { $score += 8; }
            elseif ($mTemp >= $k['temp_c'][0] && $mTemp <= $k['temp_c'][1]) { $score += 15; $good[] = 'Typical temperature this month (' . round((float)$mTemp) . ' °C) suits it.'; }
            elseif ($mTemp >= $k['temp_c'][0] - 3 && $mTemp <= $k['temp_c'][1] + 3) { $score += 8; $warn[] = 'Temperature this month (' . round((float)$mTemp) . ' °C) is a little outside its comfortable ' . $k['temp_c'][0] . ' to ' . $k['temp_c'][1] . ' °C.'; }
            else $warn[] = 'Temperature this month (' . round((float)$mTemp) . ' °C) is well outside its comfortable ' . $k['temp_c'][0] . ' to ' . $k['temp_c'][1] . ' °C.';

            // Soil pH (15)
            if ($ph === null) { $score += 8; $warn[] = 'No soil test on this field yet, so pH is unknown. Add one under Soil tests.'; }
            elseif ($ph >= $k['ph'][0] && $ph <= $k['ph'][1]) { $score += 15; $good[] = 'Soil pH ' . $ph . ' is in its range of ' . $k['ph'][0] . ' to ' . $k['ph'][1] . '.'; }
            elseif ($ph >= $k['ph'][0] - 0.5 && $ph <= $k['ph'][1] + 0.5) { $score += 8; $warn[] = 'Soil pH ' . $ph . ' is close to but outside its range of ' . $k['ph'][0] . ' to ' . $k['ph'][1] . '.'; }
            else $warn[] = 'Soil pH ' . $ph . ' is outside its range of ' . $k['ph'][0] . ' to ' . $k['ph'][1] . ($ph < $k['ph'][0] ? '; liming would be needed.' : '; the soil is too alkaline for it.');

            // Rotation (15)
            if (!$last) { $score += 12; }
            elseif ($lastFam[0] === $k['family']) { $warn[] = 'Same crop family as the last crop here (' . $last[0] . '): pests and disease build up when a family follows itself.'; }
            elseif (in_array($k['family'], array_slice($lastFam, 0, 2), true)) { $score += 6; $warn[] = 'This family was grown here within the last two crops; a longer break is better.'; }
            else { $score += 15; $good[] = 'Good rotation after ' . $last[0] . ' (a different crop family).'; if ($lastFam[0] === 'legume' && $k['family'] === 'cereal') $good[] = 'A cereal after a legume benefits from the nitrogen the legume left behind.'; }

            // Market (10)
            $rec = (float)$this->one("SELECT AVG(price_per_kg) FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) AND price_date >= DATE_SUB(CURDATE(), INTERVAL 60 DAY)", [$farm, $name], 0);
            $pri = (float)$this->one("SELECT AVG(price_per_kg) FROM market_prices WHERE farm_id = ? AND LOWER(crop_name) = LOWER(?) AND price_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 120 DAY) AND DATE_SUB(CURDATE(), INTERVAL 60 DAY)", [$farm, $name], 0);
            if ($rec > 0 && $pri > 0) {
                $t = ($rec - $pri) / $pri * 100;
                if ($t > 5) { $score += 10; $good[] = 'Market prices have risen ' . round($t) . '% recently.'; } elseif ($t >= -5) { $score += 7; } else { $score += 3; $warn[] = 'Market prices have fallen ' . abs(round($t)) . '% recently.'; }
            } else { $score += 6; }
            if ($seesContracts && (int)$this->one("SELECT COUNT(*) FROM contracts WHERE farm_id = ? AND status IN ('active','draft') AND LOWER(crop_name) = LOWER(?)", [$farm, $name], 0) > 0) { $score = min(100, $score + 3); $good[] = 'A buyer contract already exists for this crop.'; }

            $item = ['crop' => $name, 'score' => min(100, $score), 'verdict' => $score >= 75 ? 'Good fit' : ($score >= 55 ? 'Possible' : 'Poor fit'), 'plant_now' => $in,
                     'days_to_harvest' => $k['days'], 'spacing' => $k['spacing'], 'expected_yield_t_ha' => $k['yield_t_ha'], 'seed_needed_kg' => ($k['seed_kg_ha'] > 0 && $ha > 0) ? round($k['seed_kg_ha'] * $ha, 1) : null,
                     'good' => $good, 'watch' => $warn];
            if ($money) { $p = $rec > 0 ? $rec : (float)$k['price_kg']; $item['gross_per_ha'] = round($k['yield_t_ha'] * 1000 * $p); }
            $out[] = $item;
        }
        usort($out, function ($a, $b) { return $b['score'] <=> $a['score']; });
        $this->sendSuccess([
            'context' => ['field' => $field['name'], 'farm' => $field['farm_name'], 'hectares' => $ha, 'soil_type' => $field['soil_type'], 'ph' => $ph !== null ? (float)$ph : null,
                          'rain_12m_mm' => round($rain12), 'rain_days_logged' => $logged, 'month' => $month, 'month_temp_c' => $mTemp !== null ? round((float)$mTemp, 1) : null,
                          'irrigation' => $irrig > 0, 'last_crops' => $last],
            'suggestions' => $out,
            'note' => 'A starting point built from this field\'s own weather, soil test, irrigation and crop history, and typical requirements for each crop. Check it against local extension advice and a fresh soil test before committing seed.',
        ]);
    }
}
