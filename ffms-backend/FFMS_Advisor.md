# FFMS Farm Advisor

The advisor turns a farm's own records plus a weather forecast into **plain-language, explainable suggestions**: when to irrigate, when not to spray, what weather to prepare for, what is about to run out, and whether storage will cope with the coming harvest.

It is deliberately **rules and statistics, not machine learning**. The system does not yet have enough history to train a model honestly, and a rules engine can be explained, tested and trusted from day one. Nothing it says is automatic: it advises, a person decides.

---

## 1. What it does

| Advice | Based on | Shown to |
|---|---|---|
| **Irrigation**: irrigate now / hold off (rain coming) / plan to irrigate / soil fine | Daily soil-water balance per field: crop water use vs rain vs irrigation you recorded | everyone on the farm |
| **Weather alerts**: heat, frost, heavy rain, strong wind, dry spell, livestock heat stress | 5-day forecast against fixed thresholds | everyone on the farm |
| **Spraying window**: good day / wait until / no good window | Open pest reports + forecast rain and wind | everyone on the farm |
| **Disease pressure**: wet, humid weather raising blight / leaf-spot risk | Rain days + humidity, matched to growing crops | owner, manager, agronomist |
| **Stock run-out**: "will run out in ~3 days, order X" | Your recent stock withdrawals | owner, manager |
| **Harvest & storage**: expected yield, revenue, storage shortfall | Field size, your harvest history (or a benchmark), warehouse capacity | owner, manager, agronomist, accountant |
| **Data quality**: missing / wrong GPS, weather service down | The farm record itself | owner, manager, agronomist |

Urgent items (and "irrigate now", and critical weather) also arrive as **Alerts** for the right people. The dashboard shows the top four; the **Advisor** page shows everything with its reasoning.

Every recommendation carries:
- **Why this advice?** The facts and numbers it was based on.
- **A confidence level** and a one-line reason for it.
- **Feedback buttons** (useful / not useful), stored so the advice can be evaluated and improved.

---

## 2. How it decides (the rules, in the open)

### Irrigation: a simplified FAO-56 water balance
For each field with a growing crop, a "soil bucket" is simulated day by day over the last 10 days:

- **Crop water use** = reference evaporation (ET0, from the forecast model) × a crop factor by growth stage
  (establishment 0.5, vegetative 0.8, flowering/fruiting 1.1, ready to harvest 0.75).
- **Rain** of 2 mm or more counts at 80%; smaller showers are ignored.
- **Irrigation** you recorded is added back (litres ÷ field area → mm; 1 mm on 1 ha = 10,000 L).
- **Bucket size** = soil water capacity (sandy 80, loamy 170, clay 180, silty 190, peaty 200, chalky 130 mm per metre) × root depth by stage (0.3 / 0.5 / 0.7 / 0.7 m).
- **Trigger**: irrigate when half of the available water is used up.
- If **≥ 8 mm of rain** is likely in the next 2 days, it says **hold off**. If the trigger will be reached within 2 days it says **plan to irrigate**. A single application is capped at the trigger depth, and big shortfalls are refilled in stages.

### Weather alerts (next 5 days)
Heat ≥ 35 °C (urgent ≥ 38), livestock heat stress ≥ 32 °C, frost ≤ 3 °C (urgent ≤ 0), rain ≥ 30 mm in a day, wind ≥ 40 km/h, and a dry spell (under 5 mm in the last ≥ 7 days and under 5 mm forecast) when crops are planted.

### Spraying
A day is suitable with **< 1 mm rain, < 40% chance of rain, and peak wind < 20 km/h** (forecast wind is measured at 10 m and is a daily peak; at spraying height it is about 30% lower, so 20 km/h here is roughly 15 km/h at the boom). Advice appears only when there are open pest or disease reports.

### Disease pressure
Flagged when **3 or more of the last 5 days had rain (≥ 1 mm) and average humidity ≥ 70%**, or when the next 3 days look the same. Matched to growing crops: maize → grey leaf spot; tomato and potato → early and late blight. It is a weather-based *risk indicator*, not a diagnosis.

### Stock run-out
Usage rate = withdrawals over the last 14 to 60 days ÷ that window. Needs at least 2 withdrawals; flags when 14 days or fewer remain. Confidence is "low" with fewer than 4 withdrawals.

### Harvest & storage
Expected yield = field hectares × yield per hectare, using **your own harvest history** for that crop if you have any, otherwise a typical benchmark (maize 3,800, tomato 18,000, potato 16,000 kg/ha …). Compared with free warehouse capacity.

---

## 3. Data quality: refusing to guess

- **GPS in the wrong country is the most likely error in real data**, and weather advice built on it looks plausible and is wrong. If a farm's coordinates fall outside the configured region (Zambia by default), all weather-based advice for that farm is **paused** and a warning asks for the coordinates to be corrected. No weather observations are saved for it either. (Set `EXPECTED_REGION=none` to turn this off, or `EXPECTED_REGION_NAME`/`EXPECTED_REGION_BBOX` in `api/config.php` for another country.)
- No coordinates → the advisor says so and asks for them.
- Weather service unreachable → the **last saved forecast** is used and clearly marked; the service is not retried for 10 minutes so pages stay fast.

---

## 4. Evaluation

`php tests/advisor_eval.php` runs the rules against **46 hand-made scenarios** with known correct answers and writes [`tests/advisor_eval_results.md`](tests/advisor_eval_results.md). Examples: *hot dry spell, tomatoes flowering → irrigate now*; *dry soil but 20 mm rain very likely tomorrow → hold off*; *sandy soil needs water sooner than clay*; *irrigation recorded yesterday → don't ask again*; *frost at −1 °C → urgent*; *only one stock withdrawal → too little evidence, no prediction*; *farm in the Sahara → flagged, weather advice paused*. It also checks that **every generated sentence renders completely** in each language (no unfilled placeholders), which caught a real bug during development.

The rules are pure functions with no database or network access, which is what makes them testable this way. The API-level checks (roles, farm isolation, feedback) are in `tests/rbac_isolation_test.py`.

**Honest limits**
- Generic crop factors and soil values, not calibrated to your fields; irrigation advice is medium confidence at best, and low when no irrigation has been recorded (the soil is assumed full 10 days ago).
- The forecast is a weather model, not a measurement. Recording rain from your own gauge (Weather → Log) improves your history.
- Benchmarks are typical values, not local guarantees.
- It cannot see what is actually happening in the field. The feedback buttons exist so users can tell it when it is wrong.

---

## 5. Data and privacy
- The only thing sent outside is the **farm's latitude/longitude** (to Open-Meteo, a free service that needs no account or key). No names, records or amounts leave the system.
- Observed weather is stored per farm (Weather page → history), building a record for seasonal analysis and any later machine learning.
- Advice is computed per request from the same scoped data every other page uses, so a user only ever gets advice about farms they can access, and only the kinds their role acts on.

---

## 6. Languages (Bemba later)
Every sentence lives in `api/advisor_core/lang/en.php` as a keyed template with `{placeholders}`; the rules only choose keys and supply numbers. To add Bemba, fill in `api/advisor_core/lang/bem.php` with the same keys. Missing keys fall back to English one by one, so it can be translated gradually, and `GET /advisor?lang=bem` selects it.

Please have the agronomic sentences (irrigation, spraying, disease, stock) **written or reviewed by a fluent Bemba speaker** who understands the subject; do not machine-translate them: a wrong word in a spraying instruction is a safety problem.

## 7. Adding a rule
1. Add a method to `api/advisor_core/Rules.php` that reads the context and returns recommendations (use `self::rec(...)`).
2. Add its `*.title` / `*.body` / `why.*` sentences to `lang/en.php`.
3. Add scenarios to `tests/advisor_eval.php`, including a case where it must stay silent.

## 8. Not built yet
A language-model assistant ("ask your farm"), photo diagnosis, and price/demand forecasting. Those are the next phase; this engine is the foundation they will call.
