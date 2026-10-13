# Crop history: growing cycles, spray programmes and grounded analysis

## The growing cycle
Every planting of a crop is one **growing cycle**: one row of `crops` (the crop, its field, planting date, season,
status, harvest and yield). Planting maize again in October creates a new row; the earlier cycles keep every record
made against them. The season is stored with the cycle (`crops.season`): planted October to March is the rainy season
(`2025/26 rainy`), April to September the dry, irrigated season (`2026 dry`).

How each kind of record belongs to a cycle:

| Record | Link to the cycle |
|---|---|
| Soil preparation, planting, fertiliser, spraying, irrigation, weeding (`crop_activities`) | `crop_id`; the date must fall between 60 days before planting (soil preparation) and 30 days after the cycle ended |
| Spray and fertiliser details: product (from stock or in the notes), rate/dosage, target pest or disease, interval, observed result | columns of the activity; the result can be added later (Crops > Activities > Add result) |
| Harvests and yield | `harvests.crop_id`; the cycle's yield is the sum of its harvests |
| Pest and disease reports, scouting findings | `crop_id`: the crop chosen, or else the crop growing on that field on that date. A report on a field with no crop (or two) growing stays unlinked |
| Growth measurements, expenses tagged to the crop | `crop_id` |
| Irrigation, soil tests, weather | the cycle's field and farm, between planting and the end of the cycle (harvest, failure, or today) |

Migration v19 linked the existing pest reports (15 of 16) and scouting findings to their cycles in the same way.

## What is compared (`api/services/CropCycles.php`)
`facts()` works out, per cycle and only from stored records: yield (kg and t/ha, using the area planted or, flagged, the
whole field), harvest records and losses, every activity by type, the spray programme (each application with its day
after planting, product, rate, target, days since the previous spray and result), fertiliser applications, pest reports
by severity and scouting findings, growth measurements, irrigation (mm recorded, or litres used over the field), rain,
longest dry spell and temperature from the farm's weather log, the soil test before planting, and (for finance roles)
costs per ha and per kg. Quantities are only added up within the same unit. Whatever is missing is listed as a gap.

`compare()` then states:
- **data**: measured facts and measured differences (yield per cycle, best against weakest, factor by factor);
- **hypothesis**: possible reasons and patterns. A pattern needs the factor and the yield to move together across every
  cycle (rank correlation of at least 0.8), and it is only reported as data from 4 cycles with a yield; below that it is a
  hypothesis to test. Correlation is never presented as cause.

It also refuses comparisons the data cannot support: fewer than two cycles with a yield means "not enough to compare";
rain is not compared with yield for an irrigated crop unless the watering of every cycle is on record; weather is only
used where it was logged for at least 70% of the season.

## The AI layer (`api/services/CropAnalysis.php`)
The AI (Gemini, through the same `GeminiService` as Sprout and photo diagnosis) receives the figures as JSON and is told
to use only them, to label each finding data or hypothesis, and never to prescribe a product, dose or a past programme.
Its answer is then checked on the server:
- every number in every statement must be one of the recorded figures (or a rounding, a kg-to-tonnes conversion, or a
  difference or ratio between two of them); a statement with any other number is removed, and the page says how many
  were removed;
- with fewer than 4 cycles, a statement claiming a cause or pattern ("led to", "because", "correlated") is marked a
  hypothesis whatever the AI said;
- a suggestion about spraying or a product is flagged, and the fixed reminder (past programmes are references; choose a
  treatment for the pest found now, the crop's stage and the label, including the pre-harvest interval and protective
  equipment) is always added.
Without an AI key, or when the AI cannot answer, the same page shows the rule-based analysis and says so.
Analyses are saved (`crop_cycle_analyses`) and reused while the records are unchanged; earlier ones can be reopened
and printed as a report.

## On screen
**Crop History** (Fields & crops): choose a crop, tick the cycles to compare, and see yield per cycle (t/ha, with the
typical yield), fertiliser and spray applications (and input cost per ha for finance roles), pest and disease reports,
water (rain and irrigation) against yield, a planting-to-harvest timeline, and every spray on a days-after-planting
chart coloured by its result. Below: the cycles side by side (25+ figures, with what is missing per cycle), every spray
and fertiliser programme (under a banner saying they are records, not recommendations), and the analysis. Each crop on
the Crops page links to its history, and adding a crop that was grown before points to its earlier cycles.
Sprout can answer the same questions through its `crop_history` tool.

## Checks
`php tests/crop_cycles_test.php` (39 checks): records land on the right cycle, a new cycle leaves the old ones as they
were, every figure equals what was recorded, patterns over 3 cycles are hypotheses and over 4 are data-backed
associations, invented figures are removed from AI answers, causal claims become hypotheses, and roles see what they may.
