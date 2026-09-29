<?php
/**
 * FFMS Advisor Rules — pure decision logic, no database and no network.
 *
 * evaluate($ctx) takes a plain-array description of one farm (built by Advisor.php from the database
 * and the weather service) and returns recommendations. Because it is pure, every rule can be tested
 * with hand-made scenarios whose right answer is known (tests/advisor_eval.php).
 *
 * Each recommendation carries: a rule id, category, priority, the template keys + numbers for its
 * text (Lang renders them), the facts it was based on ("why"), and a confidence level. Nothing here
 * acts on its own — it only advises.
 *
 * Agronomy used (deliberately simple and stated openly):
 *  - Irrigation: a daily soil-water bucket in the spirit of FAO-56. Crop water use = reference
 *    evaporation (ET0) x a crop factor (Kc) by growth stage. Rain of 2 mm or more counts at 80%.
 *    Irrigate when half of the plant-available water in the root zone is used up.
 *  - Weather alerts use fixed thresholds (heat >= 35C, frost <= 3C, rain >= 30 mm/day, wind >= 40 km/h).
 *  - Spraying needs a dry (<1 mm, <40% chance), calm day (peak wind under 20 km/h at 10 m, about 15 km/h at spray height).
 *  - Disease pressure is flagged after >= 3 rainy days in 5 with humidity >= 70%.
 *
 * ctx shape: see Advisor::buildContext().
 */

class AdvisorRules {
    // ── Tunable constants ────────────────────────────────────────────────
    const KC = ['establishment' => 0.5, 'vegetative' => 0.8, 'maturing' => 1.1, 'harvest' => 0.75];
    const ROOT_DEPTH_M = ['establishment' => 0.3, 'vegetative' => 0.5, 'maturing' => 0.7, 'harvest' => 0.7];
    /** Plant-available water per metre of soil (mm). */
    const AWC_PER_M = ['sandy' => 80, 'loamy' => 170, 'clay' => 180, 'silty' => 190, 'peaty' => 200, 'chalky' => 130];
    /** Typical yields (kg per hectare) used only when a farm has no harvest history of its own. */
    const BENCHMARK_YIELD = [
        'maize' => 3800, 'corn' => 3800, 'tomato' => 18000, 'wheat' => 3200, 'soybean' => 2400, 'potato' => 16000,
        'groundnut' => 1200, 'bean' => 1200, 'cabbage' => 25000, 'onion' => 20000,
    ];
    const DEFAULT_YIELD = 3000;
    const MAD = 0.5;                 // irrigate when 50% of available water is used
    const EFFECTIVE_RAIN_MIN = 2.0;  // mm/day below which rain is ignored
    const EFFECTIVE_RAIN_SHARE = 0.8;

    const HEAT_C = 35.0, HEAT_URGENT_C = 38.0, HEAT_LIVESTOCK_C = 32.0, FROST_C = 3.0, FROST_URGENT_C = 0.0;
    const HEAVY_RAIN_MM = 30.0, STRONG_WIND_KMH = 40.0;
    const SPRAY_MAX_RAIN_MM = 1.0, SPRAY_MAX_PROB = 40.0;
    /** Forecast wind is the daily peak at 10 m; at spray height it is roughly 30% lower, so 20 km/h here is about 15 km/h at the boom. */
    const SPRAY_MAX_WIND = 20.0;

    /** Crop keyword => diseases that thrive in wet, humid weather (names match the pest knowledge base). */
    const CROP_DISEASES = [
        'maize'  => ['Grey leaf spot'],
        'tomato' => ['Early blight', 'Late blight'],
        'potato' => ['Early blight', 'Late blight'],
    ];

    /** Roles for whom each rule is relevant. */
    const ROLES = [
        'irrigation'  => ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
        'weather'     => ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
        'spraying'    => ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
        'disease'     => ['admin', 'farm_owner', 'manager', 'agronomist'],
        'stock'       => ['admin', 'farm_owner', 'manager'],
        'harvest'     => ['admin', 'farm_owner', 'manager', 'agronomist', 'accountant'],
        'data'        => ['admin', 'farm_owner', 'manager', 'agronomist'],
    ];
    const PRIORITY_RANK = ['urgent' => 4, 'high' => 3, 'normal' => 2, 'info' => 1];

    // ── Entry point ──────────────────────────────────────────────────────
    public static function evaluate(array $ctx): array {
        // Coordinates in a polar region are almost certainly a data-entry error. Weather advice built on
        // them would look plausible and be wrong, so pause it and show only the warning.
        if (self::implausibleLocation($ctx)) {
            $ctx['weather'] = ['available' => false, 'reason' => 'odd_location'];
        }
        $recs = array_merge(
            self::dataQuality($ctx),
            self::weatherAlerts($ctx),
            self::irrigation($ctx),
            self::spraying($ctx),
            self::diseasePressure($ctx),
            self::stockRunout($ctx),
            self::harvestPlanning($ctx)
        );
        usort($recs, function ($a, $b) {
            $d = self::PRIORITY_RANK[$b['priority']] <=> self::PRIORITY_RANK[$a['priority']];
            return $d !== 0 ? $d : strcmp($a['category'], $b['category']);
        });
        return $recs;
    }

    /** Benchmark yield for a crop name; understands plurals ("Tomatoes" → tomato) and varieties. */
    public static function benchmarkYield(string $cropName): float {
        $first = strtolower(explode(' ', trim($cropName))[0]);
        foreach (self::BENCHMARK_YIELD as $key => $yph) {
            if (strpos($first, $key) === 0) return (float)$yph;
        }
        return (float)self::DEFAULT_YIELD;
    }

    // ── Helpers ──────────────────────────────────────────────────────────
    private static function rec(array $ctx, string $rule, string $cat, string $prio, array $params, array $why, string $conf, array $o = []): array {
        return [
            'id'         => $rule . ':' . ($o['entity'] ?? $ctx['farm']['id']),
            'rule'       => $rule,
            'category'   => $cat,
            'priority'   => $prio,
            'title_key'  => $rule . '.title',
            'body_key'   => $o['body_key'] ?? ($rule . '.body'),
            'params'     => $params,
            'why'        => $why,
            'confidence' => $conf,
            'conf_key'   => $o['conf_key'] ?? null,
            'farm_id'    => $ctx['farm']['id'],
            'farm_name'  => $ctx['farm']['name'],
            'field_id'   => $o['field_id'] ?? null,
            'field_name' => $o['field_name'] ?? null,
            'actions'    => $o['actions'] ?? [],
            'roles'      => self::ROLES[$cat === 'data' ? 'data' : $cat] ?? self::ROLES['weather'],
        ];
    }

    private static function implausibleLocation(array $ctx): bool {
        $lat = $ctx['farm']['lat'] ?? null;
        $lng = $ctx['farm']['lng'] ?? null;
        if ($lat === null || $lat === '' || $lng === null || $lng === '') return false;
        $region = $ctx['region'] ?? null;
        if ($region) {
            [$latMin, $latMax, $lngMin, $lngMax] = $region['bbox'];
            return (float)$lat < $latMin || (float)$lat > $latMax || (float)$lng < $lngMin || (float)$lng > $lngMax;
        }
        return abs((float)$lat) > 60;   // no region configured: only catch the obviously impossible (polar) positions
    }

    private static function w(array $ctx): array {
        return $ctx['weather'] ?? ['available' => false];
    }

    private static function stageFor(?float $progress): string {
        if ($progress === null) return 'vegetative';
        if ($progress < 25) return 'establishment';
        if ($progress < 60) return 'vegetative';
        if ($progress < 90) return 'maturing';
        return 'harvest';
    }

    /** Daily rows split into past (before today) and today-onwards. */
    private static function split(array $ctx): array {
        $today = $ctx['today'];
        $past = $future = [];
        foreach (self::w($ctx)['daily'] ?? [] as $d) {
            if ($d['date'] < $today) $past[] = $d; else $future[] = $d;
        }
        return [$past, $future];
    }

    private static function soilKey(?string $soil): string {
        $k = strtolower(trim((string)$soil));
        return isset(self::AWC_PER_M[$k]) ? $k : 'loamy';
    }

    private static function whenParam(int $n): array {
        if ($n <= 0) return ['key' => 'when.today'];
        if ($n === 1) return ['key' => 'when.tomorrow'];
        return ['key' => 'when.in_days', 'n' => $n];
    }

    // ── 1. Data quality: tell the user when advice can't be trusted ──────
    private static function dataQuality(array $ctx): array {
        $out = [];
        $f = $ctx['farm'];
        $w = self::w($ctx);
        $act = [['label_key' => 'action.edit_farm', 'url' => 'farms.php']];
        if (!($w['available'] ?? false)) {
            $reason = $w['reason'] ?? 'service_unreachable';
            if ($reason === 'odd_location') {
                $out[] = self::rec($ctx, 'data.odd_location', 'data', 'high', ['farm' => $f['name'], 'lat_raw' => round((float)$f['lat'], 4), 'lng_raw' => round((float)$f['lng'], 4), 'region' => $ctx['region']['name'] ?? 'the expected region'], [], 'high', ['actions' => $act]);
            } elseif ($reason === 'no_coordinates') {
                $out[] = self::rec($ctx, 'data.no_coordinates', 'data', 'high', ['farm' => $f['name']], [], 'high', ['actions' => $act]);
            } elseif ($reason === 'bad_coordinates') {
                $out[] = self::rec($ctx, 'data.bad_coordinates', 'data', 'high', ['farm' => $f['name']], [], 'high', ['actions' => $act]);
            } else {
                $out[] = self::rec($ctx, 'data.weather_unavailable', 'data', 'normal', ['farm' => $f['name']], [], 'high');
            }
            return $out;
        }
        if (!empty($w['stale'])) {
            $out[] = self::rec($ctx, 'data.weather_stale', 'data', 'info', ['farm' => $f['name'], 'when' => substr((string)($w['fetched_at'] ?? ''), 0, 16)], [], 'high');
        }
        return $out;
    }

    // ── 2. Weather alerts (next 5 days) ──────────────────────────────────
    private static function weatherAlerts(array $ctx): array {
        $w = self::w($ctx);
        if (!($w['available'] ?? false)) return [];
        [$past, $future] = self::split($ctx);
        $next = array_slice($future, 0, 5);
        $out = [];
        $crops = array_values(array_unique(array_map(function ($c) { return $c['crop']; }, $ctx['crops'] ?? [])));
        $animals = (int)($ctx['animals'] ?? 0);
        $open = [['label_key' => 'action.open_weather', 'url' => 'weather.php']];
        $whyCrops = $crops ? [['why.growing_crops', ['crops' => implode(', ', $crops)]]] : [];

        $dayWhy = function (array $d): array {
            return ['why.forecast_day', ['date' => $d['date'], 'tmax' => $d['tmax'], 'tmin' => $d['tmin'], 'rain_mm' => (float)$d['rain_mm'], 'wind' => (float)$d['wind_kmh']]];
        };
        $firstWhere = function (callable $test) use ($next) {
            foreach ($next as $d) { if ($test($d)) return $d; }
            return null;
        };

        if ($d = $firstWhere(function ($d) { return $d['tmax'] !== null && $d['tmax'] >= self::HEAT_C; })) {
            $prio = $d['tmax'] >= self::HEAT_URGENT_C ? 'urgent' : 'high';
            $out[] = self::rec($ctx, 'alert.heat', 'weather', $prio, ['tmax' => $d['tmax'], 'date' => $d['date']], array_merge([$dayWhy($d)], $whyCrops), 'medium', ['conf_key' => 'conf.weather.medium', 'actions' => $open]);
        }
        if ($animals > 0 && ($d = $firstWhere(function ($d) { return $d['tmax'] !== null && $d['tmax'] >= self::HEAT_LIVESTOCK_C; }))) {
            $out[] = self::rec($ctx, 'alert.heat_livestock', 'weather', 'high', ['tmax' => $d['tmax'], 'date' => $d['date']], [$dayWhy($d), ['why.animals', ['n' => $animals]]], 'medium', ['conf_key' => 'conf.weather.medium']);
        }
        if ($d = $firstWhere(function ($d) { return $d['tmin'] !== null && $d['tmin'] <= self::FROST_C; })) {
            $prio = $d['tmin'] <= self::FROST_URGENT_C ? 'urgent' : 'high';
            $out[] = self::rec($ctx, 'alert.frost', 'weather', $prio, ['tmin' => $d['tmin'], 'date' => $d['date']], array_merge([$dayWhy($d)], $whyCrops), 'medium', ['conf_key' => 'conf.weather.medium', 'actions' => $open]);
        }
        if ($d = $firstWhere(function ($d) { return ($d['rain_mm'] ?? 0) >= self::HEAVY_RAIN_MM; })) {
            $out[] = self::rec($ctx, 'alert.heavy_rain', 'weather', 'high', ['rain_mm' => (float)$d['rain_mm'], 'date' => $d['date']], [$dayWhy($d)], 'medium', ['conf_key' => 'conf.weather.medium', 'actions' => $open]);
        }
        if ($d = $firstWhere(function ($d) { return ($d['wind_kmh'] ?? 0) >= self::STRONG_WIND_KMH; })) {
            $out[] = self::rec($ctx, 'alert.wind', 'weather', 'high', ['wind' => (float)$d['wind_kmh'], 'date' => $d['date']], [$dayWhy($d)], 'medium', ['conf_key' => 'conf.weather.medium']);
        }

        // Dry spell: little rain over the last 14 days (use what we have) and none forecast, with crops in the ground
        if ($crops) {
            $pastRain = array_sum(array_map(function ($d) { return (float)$d['rain_mm']; }, $past));
            $nextRain = array_sum(array_map(function ($d) { return (float)$d['rain_mm']; }, $next));
            $days = count($past);
            if ($days >= 7 && $pastRain < 5 && $nextRain < 5) {
                $out[] = self::rec($ctx, 'alert.dry_spell', 'weather', 'normal', ['days' => $days, 'rain_mm' => round($pastRain, 1)],
                    [['why.rain_window', ['days' => $days, 'rain_mm' => round($pastRain, 1), 'next_mm' => round($nextRain, 1)]], ['why.growing_crops', ['crops' => implode(', ', $crops)]]],
                    'medium', ['conf_key' => 'conf.weather.medium']);
            }
        }
        return $out;
    }

    // ── 3. Irrigation: soil-water balance per field ──────────────────────
    /** Simulate the soil-water bucket. Public so tests (and the UI's "why") can inspect the numbers. */
    public static function waterBalance(array $field, array $crop, array $ctx): array {
        [$past, $future] = self::split($ctx);
        $stage = self::stageFor($crop['progress_pct'] ?? null);
        $kc = self::KC[$stage];
        $taw = self::AWC_PER_M[self::soilKey($field['soil_type'] ?? null)] * self::ROOT_DEPTH_M[$stage];
        $raw = $taw * self::MAD;
        $applied = $field['irrigation']['applied_mm'] ?? [];

        $soil = $taw;             // assume full at the start of the window
        $rainPast = $irrPast = 0.0;
        foreach ($past as $d) {
            $etc = ((float)$d['et0_mm']) * $kc;
            $rain = (float)$d['rain_mm'];
            $eff = $rain >= self::EFFECTIVE_RAIN_MIN ? $rain * self::EFFECTIVE_RAIN_SHARE : 0.0;
            $irr = (float)($applied[$d['date']] ?? 0);
            $soil = max(0.0, min($taw, $soil - $etc + $eff + $irr));
            $rainPast += $rain;
            $irrPast += $irr;
        }
        $deficitNow = $taw - $soil;

        // Forecast: today, +1, +2 (expected rain weighted by its probability)
        $depletion = [];
        $projected = $soil;
        $rainNext2 = 0.0;
        $etcToday = null;
        $et0Today = null;
        foreach (array_slice($future, 0, 3) as $i => $d) {
            $etc = ((float)$d['et0_mm']) * $kc;
            if ($i === 0) { $etcToday = $etc; $et0Today = (float)$d['et0_mm']; }
            $prob = $d['rain_prob'] === null ? 50.0 : (float)$d['rain_prob'];
            $expected = ((float)$d['rain_mm']) * $prob / 100.0;
            if ($i < 2) $rainNext2 += $expected;
            $eff = ((float)$d['rain_mm']) >= self::EFFECTIVE_RAIN_MIN ? $expected * self::EFFECTIVE_RAIN_SHARE : 0.0;
            $projected = max(0.0, min($taw, $projected - $etc + $eff));
            $depletion[] = ['date' => $d['date'], 'depletion' => $taw - $projected];
        }
        $trigger = null;
        foreach ($depletion as $i => $d) {
            if ($d['depletion'] >= $raw) { $trigger = ['index' => $i, 'date' => $d['date']]; break; }
        }
        return [
            'stage' => $stage, 'kc' => $kc, 'taw' => $taw, 'raw' => $raw, 'deficit_now' => $deficitNow,
            'rain_past' => $rainPast, 'irr_past' => $irrPast, 'days' => count($past),
            'rain_next2' => $rainNext2, 'etc_today' => $etcToday, 'et0_today' => $et0Today, 'trigger' => $trigger,
        ];
    }

    private static function irrigation(array $ctx): array {
        $w = self::w($ctx);
        if (!($w['available'] ?? false)) return [];
        $out = [];
        foreach ($ctx['fields'] ?? [] as $field) {
            $crops = array_values(array_filter($ctx['crops'] ?? [], function ($c) use ($field) { return (int)$c['field_id'] === (int)$field['id']; }));
            if (!$crops) continue;
            // The thirstiest crop on the field drives the advice
            usort($crops, function ($a, $b) { return self::KC[self::stageFor($b['progress_pct'] ?? null)] <=> self::KC[self::stageFor($a['progress_pct'] ?? null)]; });
            $crop = $crops[0];
            $names = implode(', ', array_values(array_unique(array_map(function ($c) { return $c['crop']; }, $crops))));
            $b = self::waterBalance($field, $crop, $ctx);
            $hasSystem = (int)($field['irrigation']['systems'] ?? 0) > 0;
            $records = (int)($field['irrigation']['records'] ?? 0);

            $why = [
                ['why.soil', ['soil' => $field['soil_type'] ?: 'Loamy', 'taw_mm' => round($b['taw']), 'raw_mm' => round($b['raw'])]],
                ['why.crop_use', ['stage' => ['key' => 'stage.' . $b['stage']], 'etc_mm' => round((float)$b['etc_today'], 1), 'et0_mm' => round((float)$b['et0_today'], 1), 'kc' => $b['kc']]],
                ['why.rain_past', ['days' => $b['days'], 'rain_mm' => round($b['rain_past'], 1)]],
            ];
            if ($b['irr_past'] > 0) $why[] = ['why.irrigated_past', ['days' => $b['days'], 'mm' => round($b['irr_past'], 1)]];
            $why[] = ['why.rain_forecast', ['rain_mm' => round($b['rain_next2'], 1)]];
            $why[] = ['why.deficit', ['deficit_mm' => round($b['deficit_now'], 1)]];
            if ($records === 0) $why[] = ['why.assumption_full', ['days' => $b['days']]];
            $conf = $records === 0 ? 'low' : 'medium';
            $o = ['entity' => 'field' . $field['id'], 'field_id' => $field['id'], 'field_name' => $field['name'],
                  'conf_key' => 'conf.irrigation.' . $conf,
                  'actions' => $hasSystem ? [['label_key' => 'action.record_irrigation', 'url' => 'irrigation.php']] : []];

            $deficit = round($b['deficit_now'], 1);
            $common = ['field' => $field['name'], 'crop' => $names, 'deficit_mm' => $deficit, 'raw_mm' => round($b['raw'])];

            if ($b['deficit_now'] >= $b['raw']) {
                if ($b['rain_next2'] >= 8.0) {
                    $out[] = self::rec($ctx, 'irrigation.hold_rain', 'irrigation', 'normal', $common + ['rain_mm' => round($b['rain_next2'], 1)], $why, $conf, $o);
                } elseif (!$hasSystem) {
                    $out[] = self::rec($ctx, 'irrigation.now_no_system', 'irrigation', 'high', $common, $why, $conf, $o);
                } else {
                    $prio = $b['deficit_now'] >= 0.85 * $b['taw'] ? 'urgent' : 'high';
                    // Refill in stages: one application never exceeds the trigger depth (drip/sprinkler can't usefully apply more)
                    $apply = min($b['deficit_now'], $b['raw']);
                    $litres = (int)round($apply * 10000 * (float)$field['size_ha']);
                    $out[] = self::rec($ctx, 'irrigation.now', 'irrigation', $prio, $common + ['apply_mm' => round($apply, 1), 'm3_per_ha' => round($apply * 10), 'litres' => $litres], $why, $conf, $o);
                }
            } elseif ($b['trigger'] !== null) {
                $out[] = self::rec($ctx, 'irrigation.soon', 'irrigation', 'normal', $common + ['when' => self::whenParam($b['trigger']['index'])], $why, $conf, $o);
            } else {
                $out[] = self::rec($ctx, 'irrigation.ok', 'irrigation', 'info', $common, $why, $conf, $o);
            }
        }
        return $out;
    }

    // ── 4. Spraying window ───────────────────────────────────────────────
    private static function sprayReason(array $d): ?array {
        $rain = (float)$d['rain_mm'];
        $wind = (float)$d['wind_kmh'];
        $wet = $rain >= self::SPRAY_MAX_RAIN_MM || (float)($d['rain_prob'] ?? 0) >= self::SPRAY_MAX_PROB;
        $windy = $wind >= self::SPRAY_MAX_WIND;
        if ($wet && $windy) return ['key' => 'reason.rain_wind', 'rain_mm' => $rain, 'wind' => $wind];
        if ($wet) return ['key' => 'reason.rain', 'rain_mm' => $rain];
        if ($windy) return ['key' => 'reason.wind', 'wind' => $wind];
        return null;
    }

    private static function spraying(array $ctx): array {
        $w = self::w($ctx);
        $open = $ctx['pests_open'] ?? [];
        if (!($w['available'] ?? false) || !$open) return [];
        [, $future] = self::split($ctx);
        $days = array_slice($future, 0, 3);
        if (!$days) return [];

        usort($open, function ($a, $b) { return self::PRIORITY_RANK[$b['severity'] === 'high' ? 'high' : 'normal'] <=> self::PRIORITY_RANK[$a['severity'] === 'high' ? 'high' : 'normal']; });
        $names = implode(', ', array_values(array_unique(array_map(function ($p) { return $p['name']; }, array_slice($open, 0, 4)))));
        $prio = in_array('high', array_column($open, 'severity'), true) ? 'high' : 'normal';
        $why = [['why.open_reports', ['names' => $names]]];
        foreach ($days as $d) {
            $why[] = ['why.day_check', ['date' => $d['date'], 'rain_mm' => (float)$d['rain_mm'], 'prob' => (int)($d['rain_prob'] ?? 0), 'wind' => (float)$d['wind_kmh']]];
        }
        $why[] = ['why.spray_rule', []];
        $o = ['conf_key' => 'conf.spray.medium', 'actions' => [['label_key' => 'action.open_pests', 'url' => 'pests.php']]];

        $ok = [];
        foreach ($days as $i => $d) { if (self::sprayReason($d) === null) $ok[] = $i; }
        if ($ok && $ok[0] === 0) {
            return [self::rec($ctx, 'spray.window', 'spraying', $prio, ['names' => $names, 'when' => self::whenParam(0)], $why, 'medium', $o)];
        }
        if ($ok) {
            return [self::rec($ctx, 'spray.hold', 'spraying', $prio, ['names' => $names, 'when' => self::whenParam($ok[0]), 'reason' => self::sprayReason($days[0])], $why, 'medium', $o)];
        }
        return [self::rec($ctx, 'spray.none', 'spraying', $prio, ['names' => $names], $why, 'medium', $o)];
    }

    // ── 5. Disease pressure from wet, humid weather ──────────────────────
    private static function diseasePressure(array $ctx): array {
        $w = self::w($ctx);
        if (!($w['available'] ?? false)) return [];
        [$past, $future] = self::split($ctx);
        $last5 = array_slice($past, -5);
        $next3 = array_slice($future, 0, 3);

        // Which growing crops have a known weather-driven disease?
        $hit = [];   // crop keyword => ['crop names', 'field names', 'diseases']
        foreach ($ctx['crops'] ?? [] as $c) {
            $name = strtolower($c['crop']);
            foreach (self::CROP_DISEASES as $kw => $diseases) {
                if (strpos($name, $kw) !== false) {
                    $hit[$kw]['crops'][$c['crop']] = true;
                    $hit[$kw]['fields'][$c['field_name']] = true;
                    $hit[$kw]['diseases'] = $diseases;
                }
            }
        }
        if (!$hit) return [];
        $crops = $fields = $diseases = [];
        foreach ($hit as $h) {
            $crops = array_merge($crops, array_keys($h['crops']));
            $fields = array_merge($fields, array_keys($h['fields']));
            $diseases = array_merge($diseases, $h['diseases']);
        }
        $crops = array_values(array_unique($crops));
        $fields = array_values(array_unique($fields));
        $diseases = array_values(array_unique($diseases));

        $rainy5 = count(array_filter($last5, function ($d) { return (float)$d['rain_mm'] >= 1.0; }));
        $rh5 = $last5 ? array_sum(array_map(function ($d) { return (float)$d['rh_mean']; }, $last5)) / count($last5) : 0;
        $rainy3 = count(array_filter($next3, function ($d) { return (float)$d['rain_mm'] >= 1.0 && (float)($d['rain_prob'] ?? 0) >= 50; }));
        $rh3 = $next3 ? array_sum(array_map(function ($d) { return (float)$d['rh_mean']; }, $next3)) / count($next3) : 0;
        $o = ['conf_key' => 'conf.disease.medium', 'actions' => [['label_key' => 'action.open_pests', 'url' => 'pests.php']]];

        if ($rainy5 >= 3 && $rh5 >= 70) {
            $prio = $rainy5 >= 4 ? 'high' : 'normal';
            return [self::rec($ctx, 'disease.high', 'disease', $prio,
                ['crops' => implode(', ', $crops), 'rainy_days' => $rainy5, 'rh' => round($rh5), 'diseases' => implode(' and ', $diseases), 'fields' => implode(', ', $fields)],
                [['why.rain_days', ['n' => $rainy5]], ['why.humidity', ['rh' => round($rh5)]], ['why.growing_crops', ['crops' => implode(', ', $crops)]]], 'medium', $o)];
        }
        if ($rainy3 >= 2 && $rh3 >= 70) {
            return [self::rec($ctx, 'disease.rising', 'disease', 'normal',
                ['crops' => implode(', ', $crops), 'rainy_days' => $rainy3, 'diseases' => implode(' and ', $diseases)],
                [['why.rain_days_next', ['n' => $rainy3]], ['why.humidity', ['rh' => round($rh3)]], ['why.growing_crops', ['crops' => implode(', ', $crops)]]], 'medium', $o)];
        }
        return [];
    }

    // ── 6. Stock run-out from the recent usage rate ──────────────────────
    private static function stockRunout(array $ctx): array {
        $out = [];
        $today = strtotime($ctx['today']);
        foreach ($ctx['inventory'] ?? [] as $it) {
            $flow = $it['outflow'] ?? null;
            if (!$flow || (int)$flow['n'] < 2 || (float)$it['quantity'] <= 0) continue;
            $sinceFirst = max(1, (int)round(($today - strtotime($flow['first_date'])) / 86400));
            $window = max(14, min(60, $sinceFirst));
            $rate = (float)$flow['total_out'] / $window;
            if ($rate <= 0) continue;
            $daysLeft = (int)floor((float)$it['quantity'] / $rate);
            if ($daysLeft > 14) continue;
            $orderQty = max(0.0, $rate * 30 - (float)$it['quantity']);
            $out[] = self::rec($ctx, 'stock.runout', 'stock', $daysLeft <= 7 ? 'high' : 'normal',
                ['item' => $it['name'], 'days' => $daysLeft, 'qty' => (float)$it['quantity'], 'unit' => $it['unit'], 'rate' => round($rate, 1), 'order_qty' => round($orderQty)],
                [['why.stock_level', ['qty' => (float)$it['quantity'], 'unit' => $it['unit']]],
                 ['why.stock_rate', ['used' => round((float)$flow['total_out'], 1), 'unit' => $it['unit'], 'window' => $window, 'n' => (int)$flow['n']]]],
                (int)$flow['n'] >= 4 ? 'medium' : 'low',
                ['entity' => 'item' . $it['id'], 'conf_key' => (int)$flow['n'] >= 4 ? 'conf.stock.medium' : 'conf.stock.low',
                 'actions' => [['label_key' => 'action.open_inventory', 'url' => 'inventory.php']]]);
        }
        return $out;
    }

    // ── 7. Harvest and storage planning ──────────────────────────────────
    private static function harvestPlanning(array $ctx): array {
        $out = [];
        $st = $ctx['storage'] ?? ['capacity_kg' => 0, 'stored_kg' => 0];
        $free = max(0.0, (float)$st['capacity_kg'] - (float)$st['stored_kg']);
        foreach ($ctx['harvests_soon'] ?? [] as $h) {
            $kg = (float)$h['expected_kg'];
            if ($kg <= 0) continue;
            $why = [['why.field_size', ['field' => $h['field_name'], 'ha' => (float)$h['size_ha']]]];
            $why[] = $h['basis'] === 'history'
                ? ['why.yield_history', ['n' => (int)$h['history_n'], 'yph' => round((float)$h['yield_per_ha'])]]
                : ['why.yield_benchmark', ['yph' => round((float)$h['yield_per_ha'])]];
            if ($st['capacity_kg'] > 0) $why[] = ['why.storage', ['cap' => (float)$st['capacity_kg'], 'stored' => (float)$st['stored_kg']]];
            $revenue = '';
            if (!empty($h['avg_price'])) {
                $why[] = ['why.price', ['price' => round((float)$h['avg_price'], 2)]];
                $revenue = Lang::t('revenue.text', ['revenue' => round($kg * (float)$h['avg_price'])], $ctx['lang'] ?? 'en');
            }
            $conf = $h['basis'] === 'history' ? 'medium' : 'low';
            $o = ['entity' => 'crop' . $h['crop_id'], 'field_id' => $h['field_id'], 'field_name' => $h['field_name'],
                  'conf_key' => 'conf.harvest.' . $conf, 'actions' => [['label_key' => 'action.open_harvest', 'url' => 'harvest.php']]];
            $p = ['crop' => $h['crop'], 'date' => $h['expected_date'], 'kg' => round($kg), 'free' => round($free), 'revenue' => $revenue];
            if ($st['capacity_kg'] > 0 && $kg > $free) {
                $out[] = self::rec($ctx, 'harvest.storage_short', 'harvest', 'high', $p, $why, $conf, $o);
            } else {
                $o['body_key'] = $st['capacity_kg'] > 0 ? 'harvest.plan.body' : 'harvest.plan_nostorage.body';
                $out[] = self::rec($ctx, 'harvest.plan', 'harvest', 'normal', $p, $why, $conf, $o);
            }
        }
        return $out;
    }
}
