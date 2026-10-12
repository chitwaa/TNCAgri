# The Autopilot: the part of TNC Agri that works when nobody is looking

Most farm systems only store what people type in and show it back. The Autopilot is what makes TNC Agri act on its
records: on a schedule it looks at every farm, then **acts**, **prepares** work for a person to confirm, or **alerts** the
right people, and it records everything it did and why.

Page: **Autopilot** (bottom bar, next to Sprout). Code: `api/services/Autopilot.php`, `api/controllers/AutopilotController.php`.

## What it does

| Kind | When | What happens |
|---|---|---|
| **Acts** · Rain guard | Expected rain over today and tomorrow (mm × probability, the Advisor's own measure) reaches the threshold (8 mm by default) | Planned watering in the rain window is moved to the first dry day. Owner, managers and agronomists are told (in the app, and by email/SMS if they opted in). **Undo** puts it back. Today's watering is only moved before 10:00, in case it was already done. |
| **Prepares** · Irrigate now | The Advisor's soil-water balance says a field has used half its available water and no heavy rain is coming | "Water Tomato Field today: 425 m³" with the volume worked out from the field size, through the field's irrigation system. Confirm records it. |
| **Prepares** · Stock running out | Recent use says an item lasts 14 days or less | A purchase order to the supplier last used for that item, at the last price paid, for 30 days of use (the quantity can be changed before confirming). Without an earlier order: a reminder. |
| **Prepares** · Spraying day | Open pest reports and a dry, calm day in the next three (under 1 mm rain, 40% chance, 20 km/h wind) | A spraying reminder on that day. |
| **Prepares** · Disease pressure, storage shortfall | Wet humid weather with susceptible crops; a harvest bigger than the free storage | A scouting reminder for tomorrow; a reminder to arrange storage or a sale before the harvest. |
| **Alerts** + prepares · Storage life | Produce kept 75% or more of its usual storage life (dry or cold store) | "Sell soon" / "Spoilage risk", grouped per store and crop, with a tip when a cold store has room; a reminder to sell or move it. |
| **Alerts** · Humid days for grain | Grain or legumes in a dry store and average humidity of 75% or more over the next three days | Air the store, check grain moisture. |
| **Alerts** + prepares · Good time to sell | A price recorded in the last 14 days, after transport to that market, is 10% or more above the four-month average, and that crop is in store | "Good time to sell maize: Soweto paid K 7.20/kg, 14% above your average; 12,000 kg in store, worth about K 86,400." |
| **Alerts** · Animal deaths | Three or more deaths of one species within 14 days, the last within 3 days | Possible outbreak: isolate sick animals, call the vet. |
| **Alerts** + prepares · Servicing by hours | A machine has run 90% of its service interval (hours since its last service) | A reminder to book the service. Logging usage also alerts the moment the threshold is crossed. |
| Everyone's alerts | Every full pass | Each active person's alerts are built (the same rules as the bell), so email/SMS go out even if nobody opens the app. Several new alerts go out as one message. |
| Morning summary | Once a day, for people who switched email or SMS on | What is waiting to be confirmed, what was done automatically, how many alerts are unread. |
| Audit anchor | Once a day | The newest audit hash is written down, so removing entries from the end of the audit trail is noticed. |

Nothing it prepares is saved until a person confirms it in **Ready for you** (the Autopilot page, the dashboard, or the line
on Sprout's welcome screen). Who may confirm a step is decided by the step itself: a purchase order needs a role that may
raise purchase orders, a reminder a role that may add reminders, and the person must belong to that farm. The controllers
check the role and farm again when the step runs, exactly as if it had been entered by hand. Each piece of work is
prepared once (dismissed work does not come back) and expires when its moment has passed.

## When it runs

1. **The scheduler** (recommended): once an hour.
   - Windows/XAMPP, once, in a terminal:
     `schtasks /Create /SC HOURLY /TN "TNC Agri Autopilot" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\projects\ffms-backend\api\cron\autopilot.php"`
   - Linux: `0 * * * * php /path/to/ffms-backend/api/cron/autopilot.php`
   - Hosted without a shell (Render): set `AUTOPILOT_TOKEN` and call `GET /api/autopilot/cron?token=...` from any free
     scheduler (cron-job.org, a router). The token is compared in constant time; without it the endpoint is closed.
2. **Run now** on the Autopilot page (owners, managers, administrators). An owner's run covers their own farms.
3. **Catch-up**: when it has not run for 3 hours, the next page that loads asks it to catch up in a separate request
   (`POST /autopilot/tick`), so nobody waits for it. This light pass checks the farms but leaves the per-person work to the scheduler.

A named database lock stops two passes running at once. A pass over the demo data takes about 2 seconds.

## Switches (administrators)

Autopilot on/off, whether the rain guard may move watering (off: it only reports), whether work is prepared (off: alerts
only), the morning summary, and the rain threshold in mm. Stored in `app_settings` (`autopilot_*`).

## Why it can be trusted

- It only **acts** where acting is safe, reversible and obviously right (moving a watering out of the rain), and every such
  action has an **Undo** that refuses if the record was changed since.
- Everything else is **prepared** for a person, with the reason shown under **Why?**, and runs through the normal controllers.
- Every pass is recorded (`autopilot_runs`), every action, preparation and alert too (`autopilot_events`), and every
  automatic change and confirmation is in the hash-chained audit trail (`AUTOPILOT_ACT`, `AUTOPILOT_CONFIRMED`, `AUTOPILOT_UNDO`).
- It uses the farm's own records and the free weather forecast with fixed rules: no AI service, no cost, the same answer
  for the same data. Typical values (storage life, thresholds) are stated in the alerts as typical values.

## Tests

`php tests/living_system_test.php` (44 checks) includes the rain guard: heavy rain moves tomorrow's watering past the rain
and tells the field team, a second pass does not move it twice, a dry forecast leaves it alone, a worker cannot undo it,
a manager can, and it cannot be undone twice; and prepared work: who sees and may confirm a purchase order, limits on
adjusted quantities, dedupe, and the audit record.
