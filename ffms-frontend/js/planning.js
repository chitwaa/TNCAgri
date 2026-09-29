/**
 * FFMS Planning — a forward calendar of what is due, reminders (including repeating ones such as a
 * fortnightly spray), land-use plans, the harvest schedule, and expected versus actual yield and revenue.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;
    var role = (p.currentUser() || {}).role;

    function inDays(d) {
        var n = Math.round((new Date(d + "T12:00:00") - new Date(new Date().toISOString().slice(0, 10) + "T12:00:00")) / 86400000);
        return n === 0 ? "Today" : (n === 1 ? "Tomorrow" : (n < 0 ? Math.abs(n) + " days ago" : "In " + n + " days"));
    }

    var calendar = {
        id: "calendar", title: "Calendar", resource: "calendar", endpoint: "/calendar", readOnly: true, search: false,
        hint: "Everything due in the next 60 days, and the last week, drawn from your records: reminders, harvests, planting, vaccinations, servicing and follow-ups.",
        empty: "Nothing due in this period.", emptyHelp: "Add a reminder on the next tab to see it here.",
        pick: function (rows) { return (rows || []).map(function (r, i) { r.id = i + 1; return r; }); },
        filters: [{ name: "kind", all: "Everything", options: [["reminder", "Reminders"], ["harvest", "Harvests"], ["planting", "Planting"], ["vaccination", "Vaccinations"], ["maintenance", "Servicing"], ["pest", "Pest follow-ups"], ["task", "Tasks"], ["invoice", "Invoices due"], ["contract", "Contracts ending"]] }],
        // The API returns the whole window; the kind filter is applied here
        query: function () { return []; },
        columns: [
            { label: "When", render: function (r) { var late = r.date < new Date().toISOString().slice(0, 10); return "<strong>" + f.date(r.date) + "</strong><div class='cell-sub'" + (late ? " style='color:var(--danger)'" : "") + ">" + inDays(r.date) + "</div>"; } },
            { label: "What", render: function (r) { return f.sub(r.title, r.detail); } },
            { label: "Type", render: function (r) { return "<span class='badge badge-grey'>" + p.escHtml(r.kind_label) + "</span>"; } },
            { label: "Farm", render: function (r) { return f.txt(r.farm_name); } }
        ]
    };
    // Client-side kind filter over the calendar rows
    var kindPick = calendar.pick;
    calendar.pick = function (rows) {
        var sel = document.querySelector("[data-pane='0'] .sec-tools select");
        var kind = sel ? sel.value : "";
        return kindPick(rows).filter(function (r) { return !kind || r.kind === kind; });
    };
    calendar.filters = [{ name: "kind", all: "Everything", options: calendar.filters[0].options }];

    var reminders = {
        id: "reminders", title: "Reminders", resource: "reminders", endpoint: "/reminders", newLabel: "Add reminder", farmField: true,
        searchPlaceholder: "Search reminders…", empty: "No reminders.", emptyHelp: "Set one for planting dates, fertiliser, spraying or anything that repeats.",
        formHint: "Reminders show on the calendar and become alerts when they fall due.",
        filters: [
            { name: "status", all: "Open and done", options: [["open", "Open"], ["done", "Done"]] },
            { name: "type", all: "All kinds", options: [["planting", "Planting"], ["fertilizer", "Fertiliser"], ["spray", "Spraying"], ["irrigation", "Irrigation"], ["vaccination", "Vaccination"], ["other", "Other"]] }
        ],
        summary: function (rows) {
            var t = new Date().toISOString().slice(0, 10), open = rows.filter(function (r) { return r.status === "open"; });
            var late = open.filter(function (r) { return r.due_date < t; });
            return [{ label: "Open", value: open.length }, { label: "Overdue", value: late.length, tone: late.length ? "bad" : "good" }];
        },
        columns: [
            { label: "Due", render: function (r) { return "<strong>" + f.date(r.due_date) + "</strong>" + (r.status === "open" ? "<div class='cell-sub'>" + inDays(r.due_date) + "</div>" : ""); } },
            { label: "Reminder", render: function (r) { return f.sub(r.title, [r.crop_name, r.field_name].filter(Boolean).join(" · ")); } },
            { label: "Kind", render: function (r) { return f.badge(f.title(r.type)); } },
            { label: "Repeats", render: function (r) { return r.repeat_days ? "Every " + r.repeat_days + " days" : "<span class='cell-sub'>Once</span>"; } },
            { label: "Status", render: function (r) { return f.badge(r.status); } }
        ],
        fields: [
            { name: "title", label: "What needs doing?", type: "text", required: true, wide: true, placeholder: "e.g. Spray tomatoes for blight" },
            { name: "type", label: "Kind", type: "select", options: [["planting", "Planting"], ["fertilizer", "Fertiliser"], ["spray", "Spraying"], ["irrigation", "Irrigation"], ["vaccination", "Vaccination"], ["other", "Other"]], default: "other", required: true },
            { name: "due_date", label: "Due date", type: "date", required: true },
            { name: "crop_id", label: "Crop", type: "select", source: src.crops, empty: "Any" },
            { name: "field_id", label: "Field", type: "select", source: src.fields, empty: "Any" },
            { name: "repeat_days", label: "Repeat every (days)", type: "number", step: "1", min: 1, hint: "e.g. 14 for every fortnight. The next one is created when you tick this off." },
            { name: "status", label: "Status", type: "select", options: [["open", "Open"], ["done", "Done"]], editOnly: true }
        ],
        // Field staff can tick reminders off but not rewrite them
        editWhen: function () { return role !== "worker"; },
        actions: [{
            label: "Mark done", can: "reminders:update", when: function (r) { return r.status === "open"; },
            run: function (r, ctx) { FFMS.api.put("/reminders/" + r.id, { status: "done" }).then(function () { ctx.toast(r.repeat_days ? "Done. The next one is scheduled." : "Marked done.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); }
        }]
    };

    var land = {
        id: "land", title: "Land use", resource: "land_use_plans", endpoint: "/land-use-plans", newLabel: "Add plan",
        searchPlaceholder: "Search field, season or crop…", empty: "No land-use plans.", emptyHelp: "Plan what each field will be used for in each season.",
        filters: [{ name: "status", all: "All statuses", options: [["planned", "Planned"], ["active", "Active"], ["done", "Done"]] }],
        columns: [
            { label: "Field", render: function (r) { return f.sub(r.field_name, r.size_hectares ? f.num(r.size_hectares, 1) + " ha" : ""); } },
            { label: "Season", render: function (r) { return p.escHtml(r.season); } },
            { label: "Planned use", render: function (r) { return f.sub(f.title(r.planned_use), r.planned_crop); } },
            { label: "Area", render: function (r) { return r.area_ha != null ? f.num(r.area_ha, 1) + " ha" : "—"; } },
            { label: "Status", render: function (r) { return f.badge(r.status); } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "field_id", label: "Field", type: "select", source: src.fields, required: true, createOnly: true, wide: true },
            { name: "season", label: "Season", type: "text", required: true, placeholder: "e.g. 2026/27 rainy" },
            { name: "planned_use", label: "Planned use", type: "select", options: [["crop", "Crop"], ["pasture", "Pasture"], ["fallow", "Fallow (resting)"], ["livestock", "Livestock"], ["other", "Other"]], default: "crop", required: true },
            { name: "planned_crop", label: "Crop (if any)", type: "text" },
            { name: "area_ha", label: "Area used (ha)", type: "number", min: 0 },
            { name: "status", label: "Status", type: "select", options: [["planned", "Planned"], ["active", "Active"], ["done", "Done"]], default: "planned" },
            { name: "notes", label: "Notes", type: "textarea" }
        ]
    };

    // ── Harvest schedule ──────────────────────────────────────────────────────
    var schedule = {
        id: "harvest", title: "Harvest schedule", resource: "harvest_plans", endpoint: "/harvest-plans", newLabel: "Plan a harvest",
        searchPlaceholder: "Search crop or field…", empty: "No harvests planned.",
        emptyHelp: "Plan when each crop will be picked, who and what it needs, and where it goes. TNC Agri warns if a vehicle is double-booked or the store will be full.",
        formHint: "The target starts as your own estimate. See Expected revenue for what the records suggest.",
        filters: [{ name: "status", all: "All plans", options: [["planned", "Planned"], ["in_progress", "In progress"], ["done", "Done"], ["postponed", "Postponed"]] }],
        summary: function (rows) {
            var open = rows.filter(function (r) { return r.status === "planned" || r.status === "in_progress"; });
            var warn = open.filter(function (r) { return r.warnings && r.warnings.length; });
            var soon = open.filter(function (r) { return r.days_until >= 0 && r.days_until <= 14; });
            return [{ label: "Planned harvests", value: open.length }, { label: "Starting within 2 weeks", value: soon.length, tone: soon.length ? "warn" : "" }, { label: "With warnings", value: warn.length, tone: warn.length ? "bad" : "good" },
                    { label: "Planned amount", value: f.num(open.reduce(function (t, r) { return t + Number(r.target_kg || 0); }, 0), 0) + " <small style='font-size:.75rem;color:var(--muted)'>kg</small>" }];
        },
        columns: [
            { label: "When", render: function (r) { return f.sub(f.date(r.planned_start) + " – " + f.date(r.planned_end), r.status === "planned" || r.status === "in_progress" ? (r.days_until < 0 ? "Started " + Math.abs(r.days_until) + " days ago" : (r.days_until === 0 ? "Starts today" : "In " + r.days_until + " days")) : ""); } },
            { label: "Crop", render: function (r) { return f.sub(r.crop_name, r.field_name); } },
            { label: "Target", align: "right", render: function (r) { return f.num(r.target_kg, 0) + " kg"; } },
            { label: "Crew and machine", render: function (r) { return f.sub(r.crew_size ? r.crew_size + " people" : "Crew not set", r.equipment_name); } },
            { label: "Goes to", render: function (r) { return f.txt(r.warehouse_name); } },
            { label: "Status", render: function (r) { return f.badge(r.status); } },
            { label: "Warnings", render: function (r) { return r.warnings && r.warnings.length ? "<ul class='why-list risk-list'>" + r.warnings.map(function (w) { return "<li>" + p.escHtml(w) + "</li>"; }).join("") + "</ul>" : "<span class='cell-sub'>None</span>"; } }
        ],
        fields: [
            { name: "crop_id", label: "Crop", type: "select", source: src.crops, required: true, createOnly: true, wide: true },
            { name: "planned_start", label: "Starts", type: "date", required: true },
            { name: "planned_end", label: "Ends", type: "date", required: true },
            { name: "target_kg", label: "Expected amount (kg)", type: "number", required: true, min: 0 },
            { name: "crew_size", label: "People needed", type: "number", step: "1", min: 1 },
            { name: "equipment_id", label: "Vehicle or machine", type: "select", source: src.equipment, empty: "None" },
            { name: "warehouse_id", label: "Goes to store", type: "select", source: src.warehouses, empty: "Straight to buyer" },
            { name: "status", label: "Status", type: "select", default: "planned", options: [["planned", "Planned"], ["in_progress", "In progress"], ["done", "Done"], ["postponed", "Postponed"]] },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ],
        actions: [
            { label: "Start", can: "harvest_plans:update", when: function (r) { return r.status === "planned"; }, run: function (r, ctx) { FFMS.api.put("/harvest-plans/" + r.id, { status: "in_progress" }).then(function () { ctx.toast("Harvest started.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); } },
            { label: "Mark done", can: "harvest_plans:update", when: function (r) { return r.status === "in_progress"; }, run: function (r, ctx) { FFMS.api.put("/harvest-plans/" + r.id, { status: "done" }).then(function () { ctx.toast("Harvest marked done. Record the amounts under Harvest.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); } }
        ]
    };

    // ── Expected versus actual yield ──────────────────────────────────────────
    var yieldCmp = {
        id: "yield", title: "Yield: expected vs actual", resource: "yield_comparison", endpoint: "/yield-comparison", readOnly: true, search: false,
        pick: function (d) { return (d.crops || []).map(function (c) { c.id = c.crop_id; return c; }); },
        hint: "Expected yield is what your own earlier crops of the same kind produced per hectare (or a typical guide value if there is no history), compared with what actually came off the field.",
        empty: "No crops to compare yet.",
        filters: [{ name: "status", all: "All crops", options: [["harvested", "Harvested"], ["growing", "Still growing"], ["failed", "Failed"]] }],
        summary: function (rows, data) {
            var s = (data && data.summary) || {};
            return [{ label: "Crops compared", value: s.compared != null ? s.compared : 0 }, { label: "Average miss", value: s.avg_error_pct != null ? s.avg_error_pct + "%" : "—", tone: s.avg_error_pct != null && s.avg_error_pct > 20 ? "warn" : "good" },
                    { label: "Above expectation", value: s.above || 0, tone: "good" }, { label: "Below expectation", value: s.below || 0, tone: s.below ? "warn" : "" }];
        },
        columns: [
            { label: "Crop", render: function (r) { return f.sub(r.crop_name, r.field_name + " · planted " + f.date(r.planting_date)); } },
            { label: "Expected", render: function (r) { return r.expected_kg != null ? f.sub(f.num(r.expected_kg, 0) + " kg", f.num(r.expected_per_ha, 0) + " kg/ha on " + f.num(r.hectares, 1) + " ha (" + r.area_basis + ") · " + r.basis) : "<span class='cell-sub'>No estimate</span>"; } },
            { label: "Actual", render: function (r) { return r.actual_kg != null ? f.sub(f.num(r.actual_kg, 0) + " kg", r.actual_per_ha != null ? f.num(r.actual_per_ha, 0) + " kg/ha" : "") : "<span class='cell-sub'>Not harvested</span>"; } },
            { label: "Difference", render: function (r) { return r.variance_pct != null ? "<strong style='color:" + (r.variance_pct >= -10 ? "var(--brand-600)" : "var(--danger)") + "'>" + (r.variance_pct > 0 ? "+" : "") + f.num(r.variance_pct, 1) + "%</strong><div>" + f.badge(r.verdict) + "</div>" : (r.verdict ? f.badge(r.verdict) : "<span class='cell-sub'>—</span>"); } },
            { label: "Why", render: function (r) { return r.factors && r.factors.length ? "<ul class='why-list'>" + r.factors.map(function (x) { return "<li>" + p.escHtml(x) + "</li>"; }).join("") + "</ul>" : "<span class='cell-sub'>—</span>"; } }
        ]
    };
    var moneySee = function () { return p.can("finance_transactions", "summary"); };

    // ── Expected harvest and revenue ──────────────────────────────────────────
    var forecast = {
        id: "forecast", title: "Expected revenue", resource: "revenue_forecast", endpoint: "/revenue-forecast", readOnly: true, search: false,
        pick: function (d) { return d.crops || []; },
        hint: "A forecast, not a promise. It scales your own past yields to each field and (for finance roles) prices the harvest from your market price log. The range shows a 15% lower to 10% higher price.",
        empty: "No crops are growing or planned.",
        summary: function (rows, data) {
            var s = (data && data.summary) || {};
            var out = [{ label: "Crops in the ground", value: s.crops || 0 }, { label: "Expected harvest", value: f.num(s.expected_kg, 0) + " <small style='font-size:.75rem;color:var(--muted)'>kg</small>" }];
            if (s.revenue_base != null) out.push({ label: "Expected revenue", value: f.money(s.revenue_base), tone: "good" }, { label: "Range", value: f.money(s.revenue_low) + " – " + f.money(s.revenue_high) });
            return out;
        },
        columns: [
            { label: "Crop", render: function (r) { return f.sub(r.crop_name, r.field_name + (r.expected_harvest_date ? " · harvest " + f.date(r.expected_harvest_date) : "")); } },
            { label: "Expected harvest", render: function (r) { return r.expected_kg != null ? f.sub(f.num(r.expected_kg, 0) + " kg", f.num(r.expected_per_ha, 0) + " kg/ha on " + f.num(r.hectares, 1) + " ha (" + r.area_basis + ") · " + r.yield_basis) + "<div><span class='badge badge-" + (r.confidence === "high" ? "green" : (r.confidence === "medium" ? "yellow" : "grey")) + "'>" + r.confidence + " confidence</span></div>" : "<span class='cell-sub'>No estimate (no history or guide value)</span>"; } },
            { label: "Price per kg", when: moneySee, render: function (r) { return r.price_per_kg != null ? f.sub(f.money(r.price_per_kg), f.money(r.price_low) + " – " + f.money(r.price_high) + (r.price_trend_pct != null ? " · " + (r.price_trend_pct >= 0 ? "+" : "") + r.price_trend_pct + "% recently" : "")) : "—"; } },
            { label: "Contracted", when: moneySee, render: function (r) { return r.contracted_kg > 0 ? f.sub(f.num(r.contracted_kg, 0) + " kg", "at " + f.money(r.contract_price) + "/kg") : "<span class='cell-sub'>None</span>"; } },
            { label: "Revenue", when: moneySee, align: "right", render: function (r) { return r.revenue_base != null ? "<strong>" + f.money(r.revenue_base) + "</strong><div class='cell-sub'>" + f.money(r.revenue_low) + " – " + f.money(r.revenue_high) + "</div>" : "—"; } },
            { label: "Storage", render: function (r) { return r.storage_ok == null ? "—" : (r.storage_ok ? "<span class='badge badge-green'>Room for it</span>" : "<span class='badge badge-red'>Short</span>") + "<div class='cell-sub'>" + f.num(r.storage_free_kg, 0) + " kg free</div>"; } },
            { label: "Best time to sell", render: function (r) { return r.best_selling_month ? f.sub(r.best_selling_month.month, r.best_selling_month.premium_pct != null ? "+" + r.best_selling_month.premium_pct + "% on average" : "") : "<span class='cell-sub'>Not enough price history</span>"; } },
            { label: "Watch out for", render: function (r) { return r.risks && r.risks.length ? "<ul class='why-list risk-list'>" + r.risks.map(function (x) { return "<li>" + p.escHtml(x) + "</li>"; }).join("") + "</ul>" : "<span class='cell-sub'>Nothing flagged</span>"; } }
        ]
    };

    S.mount("secHost", [calendar, reminders, land, schedule, yieldCmp, forecast]);
})();
