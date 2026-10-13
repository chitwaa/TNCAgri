# Advisor evaluation results

Generated 2026-10-13 22:11 by `tests/advisor_eval.php`. 46 of 46 scenarios passed.

| Group | Scenario | Expected | Advisor said | Result |
|---|---|---|---|---|
| Irrigation | Hot dry spell, tomatoes flowering, drip system → irrigate now | irrigation.now (high/urgent) | irrigation.now, alert.dry_spell | ✅ pass |
| Irrigation | Dry soil but 20 mm rain very likely tomorrow → hold off | irrigation.hold_rain, not .now | irrigation.hold_rain | ✅ pass |
| Irrigation | Good rain 2 days ago (30 mm), normal weather → soil fine | irrigation.ok | irrigation.ok | ✅ pass |
| Irrigation | Dry but no irrigation system on the field → advise, do not pretend a system exists | irrigation.now_no_system | irrigation.now_no_system, alert.dry_spell | ✅ pass |
| Irrigation | Irrigation recorded yesterday (40 mm) → does not ask to irrigate again | no irrigation.now | alert.dry_spell, irrigation.ok | ✅ pass |
| Irrigation | Same weather: sandy soil needs water sooner than clay | sandy is more urgent than clay | irrigation.now, alert.dry_spell | ✅ pass |
| Irrigation | A large shortfall is refilled in stages: one application never exceeds the trigger depth | apply_mm ≤ trigger depth | irrigation.now, alert.dry_spell | ✅ pass |
| Irrigation | No crop growing on the field → no irrigation advice | no irrigation recs | (none) | ✅ pass |
| Irrigation | Water balance stays within physical limits (0 ≤ deficit ≤ soil capacity) | 0 ≤ deficit ≤ TAW | irrigation.now, alert.dry_spell | ✅ pass |
| Weather alerts | Ordinary mild week with normal rain → no weather alerts | no alerts | irrigation.ok | ✅ pass |
| Weather alerts | Frost forecast (1 °C) → high-priority frost alert | alert.frost (high) | irrigation.now, alert.frost, alert.dry_spell | ✅ pass |
| Weather alerts | Hard frost (-1 °C) → urgent | alert.frost (urgent) | alert.frost, irrigation.now, alert.dry_spell | ✅ pass |
| Weather alerts | Heat wave (39 °C) → urgent heat alert | alert.heat (urgent) | alert.heat, irrigation.now, alert.dry_spell | ✅ pass |
| Weather alerts | 33 °C with cattle on the farm → livestock heat-stress advice, but not a crop heat alert | alert.heat_livestock only | irrigation.now, alert.heat_livestock, alert.dry_spell | ✅ pass |
| Weather alerts | 45 mm rain in a day → heavy rain alert | alert.heavy_rain | irrigation.now, alert.heavy_rain | ✅ pass |
| Weather alerts | Gale (55 km/h) → wind alert | alert.wind | irrigation.now, alert.wind, alert.dry_spell | ✅ pass |
| Weather alerts | 10 dry days and none forecast, crops planted → dry-spell alert | alert.dry_spell | irrigation.now, alert.dry_spell | ✅ pass |
| Weather alerts | Dry spell but nothing planted → no dry-spell alert | no dry-spell | (none) | ✅ pass |
| Spraying | Open pest reports, dry and calm today → good spraying weather | spray.window | irrigation.now, spray.window, alert.dry_spell | ✅ pass |
| Spraying | Rain today, dry tomorrow → hold off, name tomorrow | spray.hold (tomorrow) | spray.hold, irrigation.hold_rain | ✅ pass |
| Spraying | Windy every day for 3 days → no good window | spray.none | irrigation.now, spray.none, alert.dry_spell | ✅ pass |
| Spraying | No open pest reports → no spraying advice | no spraying recs | irrigation.now, alert.dry_spell | ✅ pass |
| Spraying | A high-severity open report makes the advice high priority | priority high | irrigation.now, spray.window, alert.dry_spell | ✅ pass |
| Harvest | Benchmark lookup understands plurals and varieties (Tomatoes → tomato, Groundnuts, Maize hybrid) | correct benchmarks, default for unknown | irrigation.now, alert.dry_spell | ✅ pass |
| Spraying | Breezy day (peak 18 km/h at 10 m) is still acceptable to spray; 25 km/h is not | spray.window today | irrigation.now, spray.window, alert.dry_spell | ✅ pass |
| Disease risk | 4 wet humid days in 5, tomatoes → disease pressure high | disease.high (blight) | disease.high, irrigation.ok | ✅ pass |
| Disease risk | Dry weather → no disease-pressure alert | none | irrigation.now, alert.dry_spell | ✅ pass |
| Disease risk | Wet weather but the only crop is beans (no mapped disease) → no alert | none | irrigation.ok | ✅ pass |
| Disease risk | Wet spell forecast ahead, maize → rising-risk notice | disease.rising | disease.rising, irrigation.hold_rain | ✅ pass |
| Stock | Uses ~10 kg/day, only 20 kg left → runs out in ~2 days, high priority | stock.runout (high, ≤3 days) | irrigation.now, stock.runout, alert.dry_spell | ✅ pass |
| Stock | Plenty of stock for the usage rate → no alert | none | irrigation.now, alert.dry_spell | ✅ pass |
| Stock | Only one withdrawal → too little evidence, no prediction | none | irrigation.now, alert.dry_spell | ✅ pass |
| Stock | Few withdrawals → flagged low confidence | confidence low | irrigation.now, stock.runout, alert.dry_spell | ✅ pass |
| Harvest | 180 t expected but only 50 t of storage free → storage shortfall | harvest.storage_short | harvest.storage_short, irrigation.now, alert.dry_spell | ✅ pass |
| Harvest | Plenty of storage → plan, not shortfall | harvest.plan | irrigation.now, harvest.plan, alert.dry_spell | ✅ pass |
| Harvest | No warehouse registered → plan message without inventing a storage figure | plan_nostorage | irrigation.now, harvest.plan, alert.dry_spell | ✅ pass |
| Harvest | Benchmark yield → low confidence; own history → medium | low vs medium | irrigation.now, harvest.plan, alert.dry_spell | ✅ pass |
| Data quality | No coordinates → asks for them and gives no weather-based advice | data.no_coordinates only | data.no_coordinates | ✅ pass |
| Data quality | Weather served from cache after an outage → says so | data.weather_stale | irrigation.now, alert.dry_spell, data.weather_stale | ✅ pass |
| Data quality | Farm placed in the Arctic (65°N) → flags suspicious GPS and pauses weather advice | data.odd_location, weather advice paused | data.odd_location | ✅ pass |
| Data quality | Farm at (23, -14) - the Sahara, not Zambia -> flagged, weather advice paused | data.odd_location naming Zambia | data.odd_location | ✅ pass |
| Data quality | Swapped latitude/longitude (28.3, -15.4) -> flagged | data.odd_location | data.odd_location | ✅ pass |
| Data quality | Real Zambian positions (Lusaka, Kitwe, Livingstone) are accepted | no odd_location | irrigation.now, alert.dry_spell | ✅ pass |
| Data quality | Region check switched off -> only impossible polar positions are flagged | not flagged | irrigation.now, alert.dry_spell | ✅ pass |
| Quality | Urgent items are listed before information | sorted by priority | alert.heat, irrigation.now, alert.dry_spell | ✅ pass |
| Quality | Every generated sentence renders completely in en and bem (no unfilled {placeholders}) | no unfilled placeholders | ok | ✅ pass |
