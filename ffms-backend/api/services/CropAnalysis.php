<?php
/**
 * AI-assisted analysis of a crop's growing cycles, grounded in the records.
 *
 * The figures come from CropCycles::facts() and the comparison from CropCycles::compare(); the AI only explains them in
 * plain words. Its answer is then checked before anyone sees it:
 *   - every number in every statement must be one of the recorded figures (or a rounding, a kg-to-tonnes conversion,
 *     or a difference between two of them); a statement with any other number is removed and counted;
 *   - with fewer cycles than CropCycles::MIN_FOR_PATTERN, a claim about a pattern or a cause is marked a hypothesis;
 *   - a suggestion about spraying or a product is marked so the screen shows the label and safety reminder.
 * Without an AI key, or when the AI cannot answer, the rule-based comparison is returned instead (method "rules"),
 * so the page always works.
 */
require_once __DIR__ . '/CropCycles.php';
require_once __DIR__ . '/GeminiService.php';

class CropAnalysis {
    private const CAUSAL = '/\b(pattern|correlat\w*|associated|tends? to|led to|leads? to|because|due to|caused?|causes|resulted in|results? in|explains?|drove|driven)\b/i';
    private const PROTECTION = '/\b(spray\w*|fungicide|insecticide|pesticide|herbicide|acaricide|product|dose|dosage|rate|chemical|apply|application)\b/i';

    /** Analyse the cycles in $facts. Returns the result to show and to save. */
    public static function run(array $facts, array $comparison): array {
        if (!$facts['cycles']) return self::rules($facts, $comparison, 'There are no cycles to analyse.');
        // FFMS_NO_AI=1 (tests, or a server that must not send farm data out) always uses the rules
        if (getenv('FFMS_NO_AI') || !GeminiService::configured()) return self::rules($facts, $comparison, 'AI is not set up on this server, so this analysis comes from the built-in rules.');
        try {
            $resp = GeminiService::generate(self::request($facts, $comparison));
            $text = $resp['data']['candidates'][0]['content']['parts'][0]['text'] ?? '';
            $ai = json_decode($text, true);
            if (!is_array($ai) || !isset($ai['findings'])) throw new AiUnavailable('bad_answer', 'The AI answer could not be read.');
            $out = self::ground($facts, $comparison, $ai);
            $out['method'] = 'ai';
            $out['model'] = $resp['model'];
            return $out;
        } catch (AiUnavailable $e) {
            return self::rules($facts, $comparison, $e->getMessage() . ' This analysis comes from the built-in rules instead.');
        }
    }

    /** The analysis made only from the rule-based comparison (no AI). */
    public static function rules(array $facts, array $cmp, string $reason = ''): array {
        $n = count($facts['cycles']); $y = $cmp['cycles_with_yield'];
        $summary = "{$n} cycle" . ($n === 1 ? '' : 's') . " of {$facts['crop']} on record, {$y} with a yield per hectare. ";
        $best = null;
        foreach ($cmp['findings'] as $f) if (strpos($f['text'], 'The best cycle') === 0) $best = $f['text'];
        $summary .= $best ?: ($y < 2 ? 'There is not enough harvested data yet to compare cycles.' : '');
        return [
            'method' => 'rules', 'model' => null, 'reason' => $reason,
            'summary' => trim($summary),
            'findings' => array_map(function ($f) { return ['text' => $f['text'], 'kind' => $f['kind'], 'cycle_ids' => $f['cycles'] ?? []]; }, $cmp['findings']),
            'suggestions' => array_map(function ($s) { return ['text' => $s['text'], 'basis' => $s['basis'], 'safety' => $s['basis'] === 'safety']; }, $cmp['suggestions']),
            'data_gaps' => $cmp['gaps'], 'removed' => [],
        ];
    }

    /** The request to the AI: the figures as JSON, and the rules for using them. */
    private static function request(array $facts, array $cmp): array {
        $system = "You are an agronomy analyst for small and commercial farms in Zambia. You explain how one crop performed across its growing cycles, "
            . "using ONLY the figures in the DATA you are given. Rules:\n"
            . "1. Every number you write must appear in DATA (you may round it, convert kg to tonnes, or give the difference or percentage between two DATA figures). Never estimate, average beyond DATA, or invent a figure. If a figure you would need is missing, say it is missing.\n"
            . "2. Label every finding. kind \"data\": a measured fact or a measured difference between cycles. kind \"hypothesis\": a possible reason, pattern or relationship. "
            . "With fewer than " . CropCycles::MIN_FOR_PATTERN . " cycles that have a yield, every pattern or cause is a hypothesis. Correlation is never proof of cause.\n"
            . "3. Name cycles by their label (planting month and field). Refer to cycles by their id in cycle_ids.\n"
            . "4. Suggestions are for the next cycle. Never tell the farmer to repeat a past spray programme or give a product, dose or rate. Past programmes are references only: any treatment must be chosen for the pest or disease found now, the current crop stage, and the product label (rate, interval, pre-harvest interval, protective equipment).\n"
            . "5. List the data that is missing and would make the comparison reliable. If fewer than 2 cycles have a yield, say plainly that cycles cannot yet be compared and keep findings to what one cycle shows.\n"
            . "6. Plain, short English a farmer understands. No markdown.";
        $data = ['crop' => $facts['crop'], 'reference_for_this_crop' => $facts['reference'], 'cycles' => array_map([self::class, 'compact'], $facts['cycles']),
                 'rule_based_comparison' => ['findings' => $cmp['findings'], 'differences_best_vs_weakest' => $cmp['differences'], 'gaps' => $cmp['gaps']],
                 'cycles_with_yield' => $cmp['cycles_with_yield']];
        return [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => "DATA:\n" . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . "\n\nWrite: summary (2-4 sentences), findings (most important first, at most 8), suggestions (at most 5) and data_gaps."]]]],
            'generationConfig' => [
                'temperature' => 0.2, 'maxOutputTokens' => 3000, 'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'summary' => ['type' => 'STRING'],
                        'findings' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                            'text' => ['type' => 'STRING'], 'kind' => ['type' => 'STRING', 'enum' => ['data', 'hypothesis']],
                            'cycle_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']]], 'required' => ['text', 'kind']]],
                        'suggestions' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                            'text' => ['type' => 'STRING'], 'basis' => ['type' => 'STRING', 'enum' => ['data', 'hypothesis', 'gap']]], 'required' => ['text', 'basis']]],
                        'data_gaps' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    ],
                    'required' => ['summary', 'findings', 'suggestions', 'data_gaps'],
                ],
            ],
        ];
    }

    /** One cycle, without the long lists the AI does not need. */
    private static function compact(array $c): array {
        unset($c['spray_program'], $c['fertilizer_program']);
        $c['pests']['list'] = array_slice($c['pests']['list'], 0, 8);
        return $c;
    }

    /**
     * Check the AI's answer against the figures: drop statements with a number that is not on record, mark causal claims
     * as hypotheses when there are too few cycles, flag crop-protection advice, and keep only real cycle ids.
     */
    public static function ground(array $facts, array $cmp, array $ai): array {
        $allowed = self::allowedNumbers($facts, $cmp);
        $ids = array_column($facts['cycles'], 'id');
        $few = $cmp['cycles_with_yield'] < CropCycles::MIN_FOR_PATTERN;
        $removed = [];
        $check = function (string $text) use ($allowed): ?string {
            foreach (self::numbersIn($text) as $x) if (!self::isAllowed($x, $allowed)) return (string)$x;
            return null;
        };
        $findings = [];
        foreach ($ai['findings'] ?? [] as $f) {
            $t = trim((string)($f['text'] ?? ''));
            if ($t === '') continue;
            if (($bad = $check($t)) !== null) { $removed[] = ['text' => $t, 'why' => "{$bad} is not a recorded figure"]; continue; }
            $kind = ($f['kind'] ?? 'hypothesis') === 'data' ? 'data' : 'hypothesis';
            if ($kind === 'data' && $few && preg_match(self::CAUSAL, $t)) $kind = 'hypothesis';
            $findings[] = ['text' => $t, 'kind' => $kind, 'cycle_ids' => array_values(array_intersect(array_map('intval', $f['cycle_ids'] ?? []), $ids))];
        }
        $suggestions = [];
        foreach ($ai['suggestions'] ?? [] as $s) {
            $t = trim((string)($s['text'] ?? ''));
            if ($t === '') continue;
            if (($bad = $check($t)) !== null) { $removed[] = ['text' => $t, 'why' => "{$bad} is not a recorded figure"]; continue; }
            $basis = in_array($s['basis'] ?? '', ['data', 'hypothesis', 'gap'], true) ? $s['basis'] : 'hypothesis';
            $suggestions[] = ['text' => $t, 'basis' => $basis, 'safety' => (bool)preg_match(self::PROTECTION, $t)];
        }
        // The fixed reminder about spray programmes is always there, whatever the AI wrote
        $suggestions[] = ['text' => $cmp['suggestions'][count($cmp['suggestions']) - 1]['text'], 'basis' => 'safety', 'safety' => true];
        $summary = trim((string)($ai['summary'] ?? ''));
        if (($bad = $check($summary)) !== null) { $removed[] = ['text' => $summary, 'why' => "{$bad} is not a recorded figure"]; $summary = self::rules($facts, $cmp)['summary']; }
        // The AI's list and the overall gaps; each cycle's own gaps are already in the comparison table ("Missing from the records")
        $overall = array_filter($cmp['gaps'], function ($g) { return strpos($g, ' · ') === false; });
        $gaps = array_values(array_unique(array_merge(array_map('strval', $ai['data_gaps'] ?? []), $overall)));
        return ['summary' => $summary, 'findings' => $findings, 'suggestions' => $suggestions, 'data_gaps' => $gaps, 'removed' => $removed, 'reason' => ''];
    }

    /** Numbers written in a text ("13,567.3", "27", "14%"); dates and labels count too, so their parts are allowed figures. */
    public static function numbersIn(string $text): array {
        preg_match_all('/(?<![\w.])\d[\d,]*(?:\.\d+)?/u', $text, $m);
        return array_map(function ($s) { return (float)str_replace(',', '', $s); }, $m[0]);
    }

    private static function isAllowed(float $x, array $allowed): bool {
        if ($x <= 12 && floor($x) == $x) return true;               // small counts and months ("3 cycles", "two sprays")
        $k = number_format($x, 2, '.', '');
        return isset($allowed[$k]);
    }

    /** Every figure on record, with its roundings, tonnes for kilograms, and the differences and ratios within each kind of figure. */
    private static function allowedNumbers(array $facts, array $cmp): array {
        $byKey = [];
        $walk = function ($v, string $key) use (&$walk, &$byKey) {
            if (is_array($v)) { foreach ($v as $k => $x) $walk($x, is_int($k) ? $key : (string)$k); return; }
            if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) { $byKey[$key][] = (float)$v; return; }
            if (is_string($v)) {
                foreach (self::numbersIn($v) as $n) $byKey['_text'][] = $n;
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $d)) { $byKey['_date'][] = (float)$d[1]; $byKey['_date'][] = (float)$d[3]; }
            }
        };
        $walk($facts, 'facts'); $walk($cmp, 'cmp');
        $set = [];
        $add = function (float $v) use (&$set) {
            foreach ([0, 1, 2] as $p) $set[number_format(round($v, $p), 2, '.', '')] = true;
            $set[number_format(round($v / 1000, 1), 2, '.', '')] = true;   // kg -> t
            $set[number_format(round($v / 1000, 2), 2, '.', '')] = true;
        };
        foreach ($byKey as $key => $vals) {
            foreach ($vals as $v) $add($v);
            $vals = array_values(array_unique($vals));
            if (count($vals) > 30) continue;
            foreach ($vals as $a) foreach ($vals as $b) {
                if ($a == $b) continue;
                $add(abs($a - $b));
                if ($b != 0) { $add(abs($a - $b) / abs($b) * 100); $add($a / $b * 100); $add($a / $b); }
            }
        }
        return $set;
    }
}
