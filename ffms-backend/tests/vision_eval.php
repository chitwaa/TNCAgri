<?php
/**
 * How good is photo diagnosis on REAL photos?   php tests/vision_eval.php [--pace=4]
 *
 * Put labelled photos in tests/vision_eval/photos/<label>/ (JPEG, under 3 MB each), where <label> is a problem from the
 * pest knowledge base written with dashes (late-blight, early-blight, grey-leaf-spot, fall-armyworm, ...) or "healthy"
 * for leaves with no problem. Optionally add tests/vision_eval/photos/<label>/crop.txt with the crop name (default: the
 * first crop the knowledge base says the problem affects).
 *
 * Each photo goes through the real analysis (the same prompt, knowledge-base restriction and answer cleaning as the app)
 * and is scored:
 *   top-1      the right problem is the first suggestion
 *   top-3      the right problem is among the (up to three) suggestions
 *   healthy    a healthy leaf gets no suggestion (no false alarm)
 *   calibration  how often "high", "medium" and "low" confidence suggestions were right
 * Writes tests/vision_eval_results.md. About one Gemini request per photo.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/controllers/VisionController.php';

$pace = 4;
foreach ($argv as $a) if (preg_match('/^--pace=(\d+)$/', $a, $m)) $pace = (int)$m[1];
$dir = __DIR__ . '/vision_eval/photos';
$db = getDbConnection();
$kb = [];
foreach ($db->query('SELECT id, name, type, affects FROM pest_knowledge_base')->fetchAll() as $k) $kb[strtolower(str_replace(' ', '-', $k['name']))] = $k;

$labels = is_dir($dir) ? array_values(array_filter(scandir($dir), function ($d) use ($dir) { return $d[0] !== '.' && is_dir("$dir/$d"); })) : [];
if (!$labels) { echo "No photos yet. Add folders under tests/vision_eval/photos/<label>/ (see the top of this file).\n"; exit(2); }

$vc = new VisionController();
$analyse = new ReflectionMethod('VisionController', 'analyse'); $analyse->setAccessible(true);
$rows = []; $n = 0; $top1 = 0; $top3 = 0; $healthyN = 0; $healthyOk = 0; $cal = []; $skipped = 0; $per = [];
foreach ($labels as $label) {
    $isHealthy = $label === 'healthy';
    if (!$isHealthy && !isset($kb[$label])) { echo "Skipping folder '{$label}': not a knowledge-base problem (or 'healthy').\n"; continue; }
    $crop = is_file("$dir/$label/crop.txt") ? trim(file_get_contents("$dir/$label/crop.txt")) : ($isHealthy ? 'Tomatoes' : trim(explode(',', (string)$kb[$label]['affects'])[0]));
    foreach (glob("$dir/$label/*.{jpg,jpeg,JPG,JPEG}", GLOB_BRACE) as $file) {
        $bin = file_get_contents($file);
        if (strlen($bin) > 3145728) { echo "skip " . basename($file) . " (over 3 MB)\n"; $skipped++; continue; }
        $ctx = "The photo is of a field. Crops recorded there now: {$crop}.";
        $t0 = microtime(true);
        try { $r = $analyse->invoke($vc, $bin, null, null, '', $ctx)['result']; }
        catch (Throwable $e) { echo "skip " . basename($file) . ": " . $e->getMessage() . "\n"; $skipped++; sleep($pace); continue; }
        $sec = round(microtime(true) - $t0, 1);
        $names = array_map(function ($c) { return strtolower(str_replace(' ', '-', $c['name'])); }, $r['candidates']);
        $first = $r['candidates'][0] ?? null;
        if ($isHealthy) {
            $healthyN++; $ok = !$r['candidates']; if ($ok) $healthyOk++;
            $res = $ok ? 'no false alarm' : 'false alarm: ' . $first['name'];
        } else {
            $n++; $per[$label] = $per[$label] ?? [0, 0, 0]; $per[$label][0]++;
            $h1 = $names && $names[0] === $label; $h3 = in_array($label, $names, true);
            if ($h1) { $top1++; $per[$label][1]++; } if ($h3) { $top3++; $per[$label][2]++; }
            $res = $h1 ? 'top-1' : ($h3 ? 'top-3' : ($names ? 'wrong: ' . $first['name'] : 'no match'));
        }
        if ($first) { $c = $first['confidence']; $cal[$c] = $cal[$c] ?? [0, 0]; $cal[$c][0]++; if (!$isHealthy && $names[0] === $label) $cal[$c][1]++; }
        $rows[] = [$label, basename($file), $res, $first ? $first['name'] . ' (' . $first['confidence'] . ')' : '—', $sec, $r['quality']];
        echo str_pad($label, 18) . ' ' . str_pad(basename($file), 28) . " {$res} ({$sec}s)\n";
        sleep($pace);
    }
}
$pct = function ($a, $b) { return $b ? round(100 * $a / $b) . '%' : 'n/a'; };
$md = "# Photo diagnosis on real photos\n\nRun " . date('j F Y H:i') . ". " . ($n + $healthyN) . " photos" . ($skipped ? " ({$skipped} skipped)" : '') . ", through the same analysis as the app (knowledge-base names only, answer cleaning included).\n\n"
    . "| Measure | Result |\n|---|---|\n| Right problem first (top-1) | {$top1} / {$n} ({$pct($top1, $n)}) |\n| Right problem in the suggestions (top-3) | {$top3} / {$n} ({$pct($top3, $n)}) |\n"
    . "| Healthy leaves with no false alarm | {$healthyOk} / {$healthyN} ({$pct($healthyOk, $healthyN)}) |\n\n"
    . "Confidence calibration (how often the first suggestion was right, by the confidence it was given):\n\n| Confidence | Right / given |\n|---|---|\n";
foreach (['high', 'medium', 'low'] as $c) if (isset($cal[$c])) $md .= "| {$c} | {$cal[$c][1]} / {$cal[$c][0]} ({$pct($cal[$c][1], $cal[$c][0])}) |\n";
$md .= "\nPer problem:\n\n| Problem | Photos | Top-1 | Top-3 |\n|---|---|---|---|\n";
foreach ($per as $l => $p) $md .= "| {$l} | {$p[0]} | {$p[1]} | {$p[2]} |\n";
$md .= "\nEvery photo:\n\n| Label | File | Result | First suggestion | Time | Photo quality |\n|---|---|---|---|---|---|\n";
foreach ($rows as $r) $md .= '| ' . implode(' | ', $r) . " |\n";
$md .= "\nLimits: lab or web photos are cleaner than field photos, so field accuracy is usually lower. The app always asks a person to confirm, and advises an agronomist or vet for serious cases.\n";
file_put_contents(__DIR__ . '/vision_eval_results.md', $md);
echo "\nTop-1 {$top1}/{$n}, top-3 {$top3}/{$n}, healthy {$healthyOk}/{$healthyN}. Written to tests/vision_eval_results.md\n";
