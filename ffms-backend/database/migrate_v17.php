<?php
/**
 * Migration v17: plant pests and animal pests are kept apart. Works on XAMPP's MariaDB and on a hosted MySQL 8, and
 * is safe to run more than once:
 *   php database/migrate_v17.php
 *
 *  1. pest_knowledge_base.host and pest_disease_reports.host: 'plant' or 'animal'. Existing guide entries are sorted by
 *     what they affect (livestock words mean animal); existing reports by what they were recorded against (an animal
 *     means animal, a field means plant). Nothing else in an existing record changes.
 *  2. Stock plainly meant for livestock (cattle dip, acaricide, pour-on) filed under chemicals moves to veterinary.
 *  3. The guide gains the common pests it was missing on each side, each with treatments that fit that side:
 *     plants: whiteflies, diamondback moth, cutworms; animals: fleas, lice, mange mites, internal parasites (worms).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run from the command line.'); }
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';

$db = getDbConnection();
$schema = $db->query('SELECT DATABASE()')->fetchColumn();
$hasCol = function (string $t, string $c) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'); $s->execute([$schema, $t, $c]); return (bool)$s->fetchColumn();
};
$hasIdx = function (string $t, string $i) use ($db, $schema): bool {
    $s = $db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?'); $s->execute([$schema, $t, $i]); return (bool)$s->fetchColumn();
};
$done = [];

// 1. The plant / animal flag
if (!$hasCol('pest_knowledge_base', 'host')) {
    $db->exec("ALTER TABLE pest_knowledge_base ADD COLUMN host enum('plant','animal') NOT NULL DEFAULT 'plant' AFTER type");
    $done[] = 'pest_knowledge_base.host';
}
$n = $db->exec("UPDATE pest_knowledge_base SET host = 'animal'
                WHERE host = 'plant' AND affects REGEXP 'cattle|goat|sheep|pig|poultry|chicken|livestock|dog|cat|rabbit'");
if ($n) $done[] = "{$n} guide entr" . ($n === 1 ? 'y' : 'ies') . ' marked as animal';

if (!$hasCol('pest_disease_reports', 'host')) {
    $db->exec("ALTER TABLE pest_disease_reports ADD COLUMN host enum('plant','animal') NOT NULL DEFAULT 'plant' AFTER type");
    $done[] = 'pest_disease_reports.host';
}
$n = $db->exec("UPDATE pest_disease_reports SET host = 'animal' WHERE animal_id IS NOT NULL AND host = 'plant'");
if ($n) $done[] = "{$n} report" . ($n === 1 ? '' : 's') . ' marked as animal';
if (!$hasIdx('pest_disease_reports', 'idx_pdr_host')) { $db->exec('ALTER TABLE pest_disease_reports ADD INDEX idx_pdr_host (host, resolved)'); $done[] = 'index idx_pdr_host'; }

// 2. Guide entries each side was missing
$entries = [
    ['Whiteflies', 'pest', 'plant', 'Bemisia tabaci,whitefly,white flies', 'Tomatoes, beans, cabbage, cassava, cotton',
     'Tiny white winged insects fly up when the plant is shaken; they and their scales sit under the leaves. Sticky honeydew, black sooty mould and yellowing leaves. They spread viruses such as cassava mosaic and tomato leaf curl.',
     'Use clean seedlings, remove weeds and old crops that host them, do not plant next to an infested crop, and hang yellow sticky traps to see them early.',
     'Hot dry season', 5, [
        ['manual', 'Yellow sticky traps and remove badly infested leaves', 'Hang yellow sticky cards just above the crop (about 20 per hectare) and remove the worst leaves into a bag.', 'low', 'low', 'medium'],
        ['organic', 'Neem or soap spray under the leaves', 'Spray the undersides of the leaves, where they live, every 5 to 7 days while they are present.', 'low', 'low', 'medium'],
        ['chemical', 'Registered insecticide, rotating modes of action', 'Use a product registered for whiteflies on that crop and change the active ingredient each spray; they become resistant quickly.', 'medium', 'medium', 'low'],
    ]],
    ['Diamondback moth', 'pest', 'plant', 'Plutella xylostella,DBM,cabbage caterpillar,caterpillars', 'Cabbage, rape, kale and other brassicas',
     'Small pale green caterpillars that wriggle backwards and drop on a thread when touched; "windowpane" holes where only the thin top skin of the leaf is left; damage in the heart of young cabbages.',
     'Rotate away from brassicas, destroy crop remains straight after harvest, and intercrop with onions, garlic or tomatoes.',
     'Dry season', 5, [
        ['manual', 'Hand-pick caterpillars and destroy crop remains', 'Check 10 plants in different places twice a week, crush caterpillars and plough in old leaves after harvest.', 'low', 'low', 'medium'],
        ['biological', 'Bacillus thuringiensis (Bt) spray', 'Bt kills the caterpillars only and spares their natural enemies; spray in the late afternoon.', 'low', 'medium', 'low'],
        ['chemical', 'Registered insecticide when many plants are hit', 'Rotate active ingredients; diamondback moth resists insecticides that are used again and again.', 'medium', 'medium', 'low'],
    ]],
    ['Cutworms', 'pest', 'plant', 'Agrotis,cutworm,black cutworm', 'Maize, beans, tomatoes, cabbage and other seedlings',
     'Young plants are cut off at soil level overnight. Grey-brown caterpillars lie curled in a C shape in the soil next to the stem.',
     'Plough early and keep the field weed-free for two weeks before planting; put a collar of paper or a cut bottle around transplants.',
     'Early season, just after planting', 3, [
        ['manual', 'Dig around cut plants and destroy the caterpillars', 'Search the soil within 10 cm of each cut plant in the early morning and replant the gaps.', 'low', 'low', 'medium'],
        ['chemical', 'Registered bait or soil insecticide along the rows', 'Apply in the evening along the rows where plants are being cut.', 'medium', 'medium', 'low'],
    ]],
    ['Fleas', 'pest', 'animal', 'Ctenocephalides,flea,flea infestation', 'Dogs, cats, pigs, poultry, goats',
     'Constant scratching and biting at the skin, hair loss, small dark insects that jump in the coat, black specks of flea dirt; young animals can become weak and pale.',
     'Keep housing and bedding clean and dry, treat all the animals in a group at the same time, and treat the housing as well as the animals.',
     'All year, worst in warm weather', 14, [
        ['manual', 'Clean out bedding and treat the housing', 'Remove and burn old bedding, sweep and wash the floor, and give fresh bedding; most fleas live in the housing, not on the animal.', 'low', 'low', 'medium'],
        ['chemical', 'Registered flea powder, spray or pour-on for that species', 'Use a product labelled for the species and repeat as the label says, because eggs keep hatching. Keep to the withdrawal period for meat and eggs.', 'low', 'medium', 'low'],
    ]],
    ['Lice', 'pest', 'animal', 'Pediculosis,biting lice,sucking lice,louse', 'Cattle, goats, sheep, pigs, poultry',
     'Rubbing against posts, scratching, a rough coat with bald patches, lice and their white eggs at the base of the hair, poor weight gain; heavy infestations cause anaemia.',
     'Good feeding, check and treat new animals before they join the herd, and avoid overcrowding, especially in the cold season.',
     'Cool dry season', 14, [
        ['manual', 'Separate the worst animals and clip matted hair', 'Keep badly affected animals apart, clip matted hair and improve feeding.', 'low', 'low', 'medium'],
        ['chemical', 'Registered pour-on or spray, repeated after 14 days', 'Treat every animal in the group; repeat after 14 days to kill the lice that hatch from eggs. Keep to the withdrawal period.', 'low', 'medium', 'low'],
    ]],
    ['Mange mites', 'pest', 'animal', 'Sarcoptic mange,Demodex,scabies,mange,mites', 'Pigs, goats, sheep, cattle, dogs, rabbits',
     'Intense itching, thick crusty skin and hair loss, often starting on the ears, face and legs; animals lose condition.',
     'Isolate and check new animals, clean and disinfect pens, and do not share equipment between affected and healthy groups.',
     'All year', 14, [
        ['manual', 'Isolate affected animals and disinfect the pen', 'Keep them apart until treated and clean the pen and equipment.', 'low', 'low', 'medium'],
        ['chemical', 'Ivermectin injection or a registered acaricide wash, as the vet advises', 'Follow the dose for the animal\'s weight and the withdrawal period for meat and milk; repeat if the vet says so.', 'medium', 'medium', 'low'],
    ]],
    ['Internal parasites (worms)', 'pest', 'animal', 'worms,roundworms,wireworm,Haemonchus,tapeworm,liver fluke,internal parasites', 'Cattle, goats, sheep, pigs, poultry',
     'Weight loss, diarrhoea, pale gums and eyelids (anaemia), swelling under the jaw ("bottle jaw") and a rough coat, worst in young animals.',
     'Rotate grazing, avoid wet low-lying pasture, deworm on a plan (ideally after a dung test) rather than all the time, and check eyelid colour regularly.',
     'Rainy season', 14, [
        ['manual', 'Move the animals to clean pasture', 'Move them after treatment to grazing not used by the herd for some weeks, so they are not reinfected.', 'low', 'low', 'medium'],
        ['chemical', 'Dewormer (anthelmintic) at the right dose for the weight', 'Weigh or estimate weight so the dose is right, rotate dewormer classes each year, and keep to the withdrawal period.', 'low', 'low', 'low'],
    ]],
];
$insKb = $db->prepare('INSERT INTO pest_knowledge_base (name, type, host, aliases, affects, symptoms, prevention, season, followup_days) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$find = $db->prepare('SELECT id FROM pest_knowledge_base WHERE name = ?');
$insT = $db->prepare('INSERT INTO pest_treatments (kb_id, treatment_type, title, description, min_severity, cost_level, labour_level) VALUES (?, ?, ?, ?, ?, ?, ?)');
$added = [];
foreach ($entries as [$name, $type, $host, $aliases, $affects, $symptoms, $prevention, $season, $days, $treatments]) {
    $find->execute([$name]);
    if ($find->fetchColumn()) continue;
    $insKb->execute([$name, $type, $host, $aliases, $affects, $symptoms, $prevention, $season, $days]);
    $kbId = (int)$db->lastInsertId();
    foreach ($treatments as [$tt, $title, $desc, $sev, $cost, $labour]) $insT->execute([$kbId, $tt, $title, $desc, $sev, $cost, $labour]);
    $added[] = "{$name} ({$host})";
}
if ($added) $done[] = 'guide entries added: ' . implode(', ', $added);

// Stock that is plainly for livestock (a cattle dip, an acaricide, a pour-on) belongs with veterinary products, so an
// animal treatment can use it and a crop treatment cannot. Only the category changes.
$moved = $db->query("SELECT item_name FROM inventory_items WHERE category = 'chemical' AND LOWER(item_name) REGEXP 'cattle|livestock|dip|acaricide|pour-on|pour on|tick'")->fetchAll(PDO::FETCH_COLUMN);
if ($moved) {
    $db->exec("UPDATE inventory_items SET category = 'veterinary' WHERE category = 'chemical' AND LOWER(item_name) REGEXP 'cattle|livestock|dip|acaricide|pour-on|pour on|tick'");
    $done[] = 'moved to veterinary stock: ' . implode(', ', array_unique($moved));
}

// Names farmers use that the guide did not know, so a report finds the right entry on its own side
$alias = $db->prepare("UPDATE pest_knowledge_base SET aliases = CONCAT(COALESCE(aliases, ''), ?) WHERE name = ? AND FIND_IN_SET(?, REPLACE(LOWER(COALESCE(aliases, '')), ', ', ',')) = 0");
foreach ([['Stalk borer', 'stem borer'], ['Red spider mite', 'spider mites'], ['Red spider mite', 'mites'], ['Fall armyworm', 'caterpillars']] as [$name, $a]) {
    $alias->execute([',' . $a, $name, $a]);
    if ($alias->rowCount()) $done[] = "alias \"{$a}\" for {$name}";
}

$count = $db->query("SELECT host, COUNT(*) AS n FROM pest_knowledge_base GROUP BY host")->fetchAll(PDO::FETCH_KEY_PAIR);
echo "Migration v17 on '{$schema}':\n  " . ($done ? implode("\n  ", $done) : 'nothing to do') . "\n";
echo "Guide: " . ($count['plant'] ?? 0) . " plant entries, " . ($count['animal'] ?? 0) . " animal entries.\n";
