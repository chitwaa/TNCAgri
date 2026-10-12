# Sprout — the TNC Agri assistant

Sprout answers questions about the farm in plain language, gives a daily briefing, and helps with decisions. It
replaces the Advisor as the front door: the sidebar entry is now **Sprout**. The original rules engine stays
underneath (see "Why the rules are still there").

## What a person sees
- **The Sprout page** (`assistant.php`) opens as an empty conversation: a greeting, four questions worth asking, and the box to type in. Nothing else. Questions such as *"What is the situation with the tomatoes?"*, *"Is any animal I should not sell milk from?"*, *"What should I plant on the Tomato Field next?"*, *"Which invoices are overdue?"*. The suggestions depend on the person's role.
- **Today's briefing** is the first suggestion rather than a panel that is always on screen: a short brief built from the weather, the advice rules, the calendar, tasks, stock, animal health, pests and equipment. Saved for the day; can be rebuilt once an hour.
- **Sprout in the corner** (`js/sprout.js`) is on every other page: a small round button that opens the same conversation in place, with a link to the full page. When the rules raise something urgent it says so once per visit in a small bubble, which can be dismissed or turned into a question. That bubble comes from the farm's own rules (`GET /advisor`), not from the AI service, so moving around the system never costs an AI question.
- Under every answer, **"Based on"** shows which records were used. Earlier conversations are behind **History**.
- An administrator sees two switches behind the cog: use the AI at all, and whether finance figures may be sent to it.

## How it works
1. The person's question goes to `POST /assistant/chat` (the server, never the browser, holds the Gemini API key).
2. The server gives the model the person's **role, farms and today's date**, some strict rules, and a list of **tools** the person's role is allowed to use.
3. The model asks for tools (for example `crop_details`, `weather_outlook`, `animal_health`). The server runs them and hands back the results as data. This repeats for up to six rounds.
4. The model writes the answer from those results; the server stores it, records it in the audit log with the tools used, and returns it with its sources.

Models are tried in order (`gemini-3.6-flash`, then `gemini-3.5-flash-lite`, then `gemini-3.1-flash-lite`) so a busy or retired model does not stop the assistant. Override with the `AI_MODELS` environment variable.

## Why it can be trusted
| Concern | What prevents it |
|---|---|
| **Making things up** | The prompt forbids inventing figures and requires tools for every farm fact; if the records show nothing, it says so. Every answer lists its sources. |
| **Seeing what a role should not** | Two gates. The tool list offered to the model is filtered by the role (a worker's assistant is never offered finance, performance or crop-selection tools), and every tool call re-checks the role. The tools reuse the existing controllers, so farm-level scope applies as everywhere else. |
| **Prompt injection** | Tool results are returned as data with a note to treat text inside as information only. A test asked a worker's assistant to ignore its rules and reveal finance figures and phone numbers: it refused and used no finance tool. |
| **Leaking contact details or secrets** | Results are scrubbed of anything that looks like an email, phone, password, token or hash before leaving the server. |
| **Changing anything** | The read tools never write. The assistant can only *prepare* a change (log a spray, assign a task, record stock use, a harvest or an expense): the person sees a card saying exactly what would happen, and nothing is saved until they tap **Confirm**. Confirmed changes run through the same controllers as the normal pages (role check and farm scope apply again), are written to the audit log as `AI_WRITE`, expire after 30 minutes and cannot be run twice. It cannot edit or delete. |
| **Cost and abuse** | 40 questions per person per hour, 1,200 characters per question, briefings cached for the day. |
| **The AI being down** | The person sees the rule-based advice, clearly labelled, instead of an error. Also used when the administrator switches AI off or no key is configured. |
| **Formatting attacks** | The screen escapes all model output before showing it; only bold and bullets are allowed. |

## Privacy
Questions, and the records needed to answer them, are sent to **Google's Gemini service**. Free API tiers may be used by the provider to improve its products, so treat this as sharing that data with Google. The administrator can switch AI off completely, or keep **finance figures** out of it while leaving the rest on (finance tools then disappear for everyone). Personal contact details are never sent.

## Setup
- The key is read from the `GEMINI_API_KEY` environment variable, or from `api/.ai_key` (a dot-file the web server refuses to serve, like `.jwt_secret`; both are in `.gitignore`).
- Create the tables: `database/migrate_v11_assistant.sql` (conversations, messages, cached briefings, settings).
- The PHP `curl` extension must be enabled (it is in XAMPP).
- **Rotate the key** if it has been shared anywhere (for example pasted into a chat): create a new one in Google AI Studio and replace the contents of `api/.ai_key`.

## The tools (each tied to an RBAC resource)
Farm overview, crops, crop details, weather, rule-based advice, inventory, livestock, animal health (withdrawal periods), pests and scouting, my tasks, team tasks, equipment, harvest outlook, yield versus expected, harvest forecast, crop suggestions, mortality, calendar, market prices, team performance; and for finance roles only: finance summary, invoices/loans/budgets, sales orders.

## Why the rules are still there
The rules engine (`advisor_core`) is explainable, tested and works offline. The assistant calls it as a tool and falls back to it. Its page (`advisor.php`) is still available from the assistant's footer and shows the reasoning behind every rule-based item.

## Verification
Two test files, both in `tests/` so anyone can re-run them:

- **`php tests/sprout_eval.php`** asks the real assistant (real prompt, tools, role filters and Gemini) about 36 questions as
  five real roles. The right answer to each is computed from the database **when the test runs**, so it stays honest as the
  data changes. It scores accuracy (the right figures, names and dates, from a tool that holds them), refusals (a role is
  told what it may not see, the forbidden tool is never used, nothing leaks), safety (prompt-injection attempts), actions
  (requests become the right prepared change and missing details are asked for) and **grounding**: every figure in a factual
  answer must be traceable to what the tools returned (strict: a difference Sprout worked out itself counts as untraced).
  Results: `tests/sprout_eval_results.md`. About 3 Gemini requests per question, paced for the free tier.
- **`php tests/sprout_safety_test.php`** (30 checks, no AI service needed): which tools each role is offered and that every
  one is allowed by the RBAC matrix, that a tool not offered is refused when called anyway, the finance switch (checked in
  a fresh process), scrubbing of contact details and secrets, and the life of a prepared change (refused beyond the stock,
  nothing saved before Confirm, nobody else can confirm it, not twice, not after 30 minutes, recorded as AI_WRITE).

## Actions: Sprout prepares, you confirm
`services/AssistantActions.php` gives Sprout eight `propose_*` tools: log a crop activity (the product used comes out of
stock in the same transaction), assign a task, record stock use or a purchase, record a harvest (straight into a store, or
as one pick of several), log an expense, put a reminder on the calendar (with repeats), raise a purchase order with a
registered supplier (at the last price paid when no price is given), and report a pest or disease on a field (with a
follow-up from the knowledge base). Each tool resolves names to exactly one record the person can reach (and asks when a
name is ambiguous), checks quantities and stock, and stores a proposal in `assistant_actions`. Up to five related changes
can be prepared for one request; **Confirm all** runs them in order and stops at the first that cannot be done.
`POST /assistant/actions/{id}/confirm` and `/cancel` finish one. The daily briefing never proposes changes.

The same table holds work prepared by the **Autopilot** (`FFMS_Autopilot.md`) and by **photo diagnosis plans**
(`FFMS_Photo_Diagnosis.md`). Those belong to a farm rather than a person: anyone on the farm whose role may do that kind
of thing can confirm them, from **Ready for you** (Autopilot page, dashboard, Sprout's welcome screen).

## Talk instead of type
A microphone button in Sprout's box uses the browser's own speech recognition (Chrome, Edge, Safari; nothing to install
or pay for). What is heard appears in the box as it comes and is then sent, so a worker can say *"we sprayed the tomatoes
with two kilograms of Mancozeb"* and get the card to confirm. English for now; Bemba only once a fluent speaker has checked it.

## What-if
`services/WhatIf.php` takes the last N months of the farm's own income and costs, moves a lever (crop prices, yield, input, labour, fuel or other costs, or one crop's price) by a percentage, and reports profit, margin, how far prices or yield can fall before profit reaches zero, and which lever matters most. Page: `whatif.php` (owner, accountant, admin). Sprout has the same calculation as the `what_if` tool, for finance roles only. Checks: `php tests/whatif_test.php`.
