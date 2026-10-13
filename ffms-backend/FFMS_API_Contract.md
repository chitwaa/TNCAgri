# FFMS API Contract — Full System (21 Modules) — for Frontend

Base URL (dev): `http://localhost:8000/api`
Auth header on every protected request: `Authorization: Bearer <token>`

Standard envelope (same as before — build your fetch wrapper once against this):
```json
{ "success": true, "data": { ... } }
```
```json
{ "success": false, "error": { "code": "VALIDATION_ERROR", "message": "..." } }
```
HTTP codes: `200` ok · `201` created · `400` validation · `401` not authenticated · `403` role not allowed · `404` not found · `500` server error.

## The one pattern that covers all 21 modules

Every module below is basic CRUD on one or two tables. Same shape every time:

```
GET    /{resource}              → list (supports ?farm_id=, ?page=, ?search=)
GET    /{resource}/{id}         → single item
POST   /{resource}              → create
PUT    /{resource}/{id}         → update
DELETE /{resource}/{id}         → delete
```

Build **one generic API client function** (`apiGet`, `apiPost`, `apiPut`, `apiDelete`) and **one generic list/form component pattern** in your framework. Then each module below is just "plug new field names into the pattern" — not 21 separate builds. This is the only way one frontend person covers 21 modules in this timeframe.

Below: resource name, endpoint base, and the fields each module needs (create/update body — id, farm_id, timestamps are automatic, omitted for brevity).

---

## 1. Auth & Users *(foundation — build first)*

```
POST /auth/register   { name, email, password, role }
POST /auth/login      { email, password } → { token, user }
GET  /auth/me
POST /auth/logout
GET  /users                          (admin only)
PUT  /users/{id}                     { name, email, role, active }
DELETE /users/{id}                   (admin only)
```
`role`: `admin | farm_owner | manager | agronomist | worker | accountant`

---

## 2. Farm & Field Management
```
/farms            { name, location, latitude, longitude }
/farms/{id}/fields { name, size_hectares, soil_type, boundary_geojson }
```

## 3. Crop Management
```
/crops            { field_id, crop_name, variety, planting_date, planting_density, expected_harvest_date, status }
/crops/{id}/activities { type[fertilizer|spray|weeding], date, notes }
PUT /crops/{id}   { status[planned|growing|harvested|failed], actual_harvest_date, yield_kg }
```

## 4. Irrigation & Water Management
```
/irrigation-systems  { field_id, type[drip|sprinkler|flood], water_source, status }
/irrigation-schedules { system_id, scheduled_date, duration_minutes, water_used_liters, cost }
```

## 5. Livestock Management
```
/animals            { farm_id, tag_number, species, breed, dob, sex, status[alive|sold|dead] }
/animals/{id}/vaccinations { vaccine_name, target_disease, date, dose, next_due_date, notes }   GET: the history (oldest first), schedule, summary
/vaccinations/{id}   PUT: correct a record (it stays on its animal)   DELETE: owners and administrators
GET /animals?vaccinated=none|due   animals with no vaccination, or with a dose due within 14 days
/animals/{id}/weights       { date, weight_kg }
/animals/{id}/breeding      { date, type, outcome }
```

## 6. Farm Inventory & Inputs
```
/inventory          { farm_id, item_name, category[seed|fertilizer|chemical|feed|veterinary|fuel|tool|other], quantity, unit, reorder_level, expiry_date }
/inventory/{id}/stock-movement { type[stock_in|stock_out], quantity, note, date }
GET /inventory/low-stock
```

## 7. Farm Equipment & Machinery
```
/equipment          { farm_id, name, type, purchase_date, fuel_type }
/equipment/{id}/maintenance { date, description, cost, next_due_date }
/equipment/{id}/usage-logs  { date, hours_used, fuel_consumed_liters, operator_id }
```

## 8. Labour & Employee Management
```
/employees          { farm_id, name, role, phone, wage_rate, wage_type[daily|monthly] }
/employees/{id}/attendance { date, status[present|absent|half_day] }
/employees/{id}/tasks       { date, description, status[pending|done] }
```

## 9. Pest & Disease Management
```
/pest-disease-reports { field_id or animal_id, type[pest|disease], name, severity, date, control_measure, resolved }
```

## 10. Weather & Environmental Monitoring
```
GET /weather/current?farm_id=          (proxies external Weather API — see note below)
GET /weather/forecast?farm_id=
/weather-logs        { farm_id, date, rainfall_mm, temp_c, humidity_pct }   (manual logging, MVP fallback)
```
*Note: live weather API integration is optional/stretch — the manual `weather-logs` CRUD alone satisfies the module for grading purposes if the external API proves unreliable close to deadline.*

## 11. Harvest Management
```
/harvests            { crop_id, harvest_date, quantity_kg, grade, losses_kg, storage_location }
```

## 12. Market & Sales Management
```
/customers           { name, phone, location, type[individual|business] }
/sales-orders         { customer_id, harvest_id, quantity_kg, unit_price, total, status[pending|paid|delivered] }
```

## 13. Financial Management
```
/finance/transactions { farm_id, type[income|expense], category, amount, description, crop_id, date }
GET /finance/summary?farm_id=&from=&to=
```

## 14. Supplier & Procurement Management
```
/suppliers            { name, phone, category, rating }
/purchase-orders       { supplier_id, item_description, quantity, unit_cost, total, status[pending|received|paid] }
```

## 15. Storage & Post-Harvest Management
```
/warehouses           { farm_id, name, capacity_kg, type[dry|cold] }
/warehouses/{id}/stock { harvest_id, quantity_kg, date_in, date_out, spoilage_kg }
```

## 16-17. Yield & Revenue Prediction *(simple version — not full ML)*
```
GET /crops/{id}/prediction
→ { expected_yield_kg, expected_revenue, based_on: "3-season average for this crop+field" }
```
Basic version: average of the crop's own historical `yield_kg` records for that field. No ML model needed to satisfy the brief at this scope — note this as a deliberate simplification in the report.

## 18. Farm Dashboard & Analytics
```
GET /dashboard?farm_id=
→ { total_acreage, active_crops, livestock_count, inventory_alerts, finance: {income, expense, profit}, recent_activity: [...] }
```
One aggregate endpoint — don't make frontend call 10 endpoints and stitch client-side.

## 19. Notifications & Alerts
```
GET /notifications?user_id=          → [{ id, type, message, read, created_at }]
PUT /notifications/{id}/read
```
Populate server-side automatically when: inventory hits reorder_level, vaccination/maintenance next_due_date is near, crop expected_harvest_date is near. No separate CRUD needed from the user's side — it's system-generated.

## 20. Reports & Analytics
```
GET /reports/{type}?farm_id=&from=&to=
```
`type`: `crop-production | livestock | financial | inventory | labour | equipment`
Each returns a summarized JSON the frontend renders as a table/chart — no new database tables needed, these are just queries over data from modules 2-15.

## 21. Security & User Management
Covered under Auth & Users above, plus role-based access — see the Security Spec doc for the middleware contract.

## Crop history (growing cycles)
```
GET  /crop-history                                  crops with their number of cycles
GET  /crop-history/cycles?crop=Maize[&ids=1,2][&farm_id=]   every cycle as figures + the rule-based comparison
POST /crop-history/analyse { crop, ids?, farm_id?, refresh? }   grounded analysis (AI, or rules), saved
GET  /crop-history/analyses?crop=  /crop-history/analyses/{id}  earlier analyses
PUT  /crop-activities/{id} { target, rate, interval_days, outcome, notes }   add a spray's result later
```
Activities also accept `target`, `rate`, `interval_days` and `outcome` (spraying; rate and interval also fertiliser).

## Plant pests and animal pests
`host` is `plant` or `animal` on guide entries and on reports.
```
GET  /pest-knowledge?host=plant|animal           only that side's pests and diseases
GET  /pest-knowledge/advice?name=&host=&field_id=|animal_id=   advice from that side of the guide only
GET  /pest-disease-reports?host=plant|animal     and  /pest-disease-reports/insights?host=...
POST /pest-disease-reports  { host, type, name, date, field_id (plant) | animal_id (animal), ... }
```
A plant report needs a field and takes no animal; an animal report needs an animal and takes no field or crop. Without
`host`, a report naming an animal is an animal report (older callers keep working). A name the guide knows only on the
other side is refused, and so is stock that does not suit the side (veterinary for crops, anything but veterinary for animals).

## Status decides which details apply
`POST/PUT /crops`: `status` is `planned | growing | harvested | failed` (anything else is refused).
- `harvested` needs `actual_harvest_date` and `yield_kg` (> 0; with harvest records the yield is their total and cannot be overridden).
- `failed` needs `failed_date` and `failure_reason` (a list that grows: `"other"` + `failure_reason_other`); no yield, no harvest date, no harvest records.
- `growing`, `harvested` and `failed` need a `planting_date` that is not in the future; `growing` takes no typed yield.
- A detail that does not fit the status is refused with 400 when sent with a value, and cleared when left over from the old status.

`POST /harvests` is refused for a Planned or Failed crop, before its planting date, or in the future. Records handled by the
generic resources follow the same rule through their `depends` settings (animal events, nursery batches, contracts, land use,
treatments), and `cost_type` is refused on income.

## Dropdown lists that grow ("Other")
```
GET    /options              every list: { list_key: { noun, options: [{ id, value, label, builtin }] } }   (?usage=1: + used, administrators)
PUT    /options/{id}         { label }   administrator: correct the spelling of an option people added
DELETE /options/{id}         administrator: remove an option people added that no record uses
```
A record field backed by a list (e.g. `type` on `/irrigation-systems`) takes an option's `value`. To add a new option,
send `"type": "other", "type_other": "Centre pivot"`: the record is saved with the new option, and the option joins the
list for everyone. A name already on the list (any case or spelling) is reused. A value that is not on the list is
refused with 400. Plain `"other"` without a name is still accepted.

---

## Build order recommendation (so frontend isn't blocked)

1. Auth (needed by everything)
2. Farm/Field, Crop, Inventory, Finance, Dashboard — get these fully working first (this was the original 6-module MVP — still your critical path even though the other 15 exist)
3. Then Livestock, Equipment, Labour, Storage, Suppliers, Sales — same CRUD pattern, faster to build once 1-2 are done
4. Irrigation, Pest/Disease, Weather-logs, Harvest, Notifications, Reports, Yield Prediction last — smallest modules, mostly reuse existing components

Mock every module the same way as before (`json-server` / static JSON per resource) so you're never waiting on backend for any of the 21.
