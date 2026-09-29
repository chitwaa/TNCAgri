/**
 * FFMS Post-harvest — handling and packaging, dispatch to buyers, and stock valued at cost.
 * Unit costs and stock value are visible to owners, accountants and admins only.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;

    function sum(rows, key) { return rows.reduce(function (t, r) { return t + Number(r[key] || 0); }, 0); }

    var handling = {
        id: "handling", title: "Handling & packaging", resource: "postharvest_records", endpoint: "/postharvest-records", newLabel: "Add record",
        searchPlaceholder: "Search crop or packaging…", empty: "No post-harvest records yet.", emptyHelp: "Note how each harvest was cleaned, sorted and packed.",
        filters: [{ name: "handling", all: "All handling", options: [["cleaning", "Cleaning"], ["sorting", "Sorting"], ["washing", "Washing"], ["drying", "Drying"], ["curing", "Curing"], ["cooling", "Cooling"], ["other", "Other"]] }],
        summary: function (rows) { return [{ label: "Records", value: rows.length }, { label: "Packed", value: f.num(sum(rows, "packed_kg"), 0) + " <small style='font-size:.75rem;color:var(--muted)'>kg</small>" }]; },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.record_date); } },
            { label: "Harvest", render: function (r) { return f.sub(r.crop_name, "Harvested " + f.date(r.harvest_date)); } },
            { label: "Handling", render: function (r) { return f.badge(f.title(r.handling)); } },
            { label: "Packaging", render: function (r) { return r.packaging ? f.sub(r.packaging, r.units ? r.units + " units" + (r.unit_weight_kg ? " × " + f.num(r.unit_weight_kg, 1) + " kg" : "") : "") : "<span class='cell-sub'>—</span>"; } },
            { label: "Packed", align: "right", render: function (r) { return Number(r.packed_kg) > 0 ? f.num(r.packed_kg, 0) + " kg" : "—"; } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "harvest_id", label: "Harvest", type: "select", source: src.harvests, required: true, createOnly: true, wide: true },
            { name: "record_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "handling", label: "Handling", type: "select", options: [["cleaning", "Cleaning"], ["sorting", "Sorting / grading"], ["washing", "Washing"], ["drying", "Drying"], ["curing", "Curing"], ["cooling", "Cooling"], ["other", "Other"]], default: "sorting", required: true },
            { name: "packaging", label: "Packaging", type: "text", placeholder: "e.g. 25 kg sack, 5 kg crate" },
            { name: "units", label: "Number of units", type: "number", step: "1", min: 0 },
            { name: "unit_weight_kg", label: "Weight per unit (kg)", type: "number", min: 0 },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ]
    };

    var quality = {
        id: "quality", title: "Grading & quality", resource: "quality_checks", endpoint: "/quality-checks", newLabel: "Add quality check",
        searchPlaceholder: "Search crop or defects…", empty: "No quality checks recorded.", emptyHelp: "Sample a load, record the share in each grade and the measurements. The harvest takes on the grade of its latest check.",
        formHint: "The four grade shares should add up to 100%. Recording a check sets the harvest's grade (Grade A when 60% or more is Grade A).",
        summary: function (rows) {
            var avg = rows.length ? rows.reduce(function (t, r) { return t + Number(r.usable_pct); }, 0) / rows.length : null;
            var poor = rows.filter(function (r) { return r.headline === "Reject" || Number(r.reject_pct) >= 20; });
            return [{ label: "Checks", value: rows.length }, { label: "Average usable share", value: avg != null ? f.num(avg, 0) + "%" : "—", tone: avg != null && avg < 85 ? "warn" : "good" }, { label: "High reject rate", value: poor.length, tone: poor.length ? "bad" : "good" }];
        },
        columns: [
            { label: "Checked", render: function (r) { return f.date(r.check_date); } },
            { label: "Harvest", render: function (r) { return f.sub(r.crop_name, f.num(r.harvested_kg, 0) + " kg harvested " + f.date(r.harvest_date)); } },
            { label: "Grade mix", render: function (r) { return "<div class='gbar' title='A " + r.grade_a_pct + "% / B " + r.grade_b_pct + "% / C " + r.grade_c_pct + "% / reject " + r.reject_pct + "%'><i class='ga' style='width:" + r.grade_a_pct + "%'></i><i class='gb' style='width:" + r.grade_b_pct + "%'></i><i class='gc' style='width:" + r.grade_c_pct + "%'></i><i class='gr' style='width:" + r.reject_pct + "%'></i></div><div class='glegend'>A " + f.num(r.grade_a_pct, 0) + " · B " + f.num(r.grade_b_pct, 0) + " · C " + f.num(r.grade_c_pct, 0) + " · reject " + f.num(r.reject_pct, 0) + "</div>"; } },
            { label: "Headline", render: function (r) { return f.badge(r.headline); } },
            { label: "Usable", align: "right", render: function (r) { return f.sub(f.num(r.usable_pct, 0) + "%", f.num(r.usable_kg, 0) + " kg"); } },
            { label: "Measurements", render: function (r) { var m = []; if (r.moisture_pct != null) m.push("moisture " + f.num(r.moisture_pct, 1) + "%"); if (r.brix != null) m.push("brix " + f.num(r.brix, 1)); if (r.avg_size_mm != null) m.push(f.num(r.avg_size_mm, 0) + " mm"); return m.length ? m.join(" · ") : "<span class='cell-sub'>—</span>"; } },
            { label: "Defects", render: function (r) { return f.txt(r.defects); } }
        ],
        fields: [
            { name: "harvest_id", label: "Harvest", type: "select", source: src.harvests, required: true, createOnly: true, wide: true },
            { name: "check_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "grade_a_pct", label: "Grade A (%)", type: "number", min: 0, max: 100, step: "0.1", default: 0 },
            { name: "grade_b_pct", label: "Grade B (%)", type: "number", min: 0, max: 100, step: "0.1", default: 0 },
            { name: "grade_c_pct", label: "Grade C (%)", type: "number", min: 0, max: 100, step: "0.1", default: 0 },
            { name: "reject_pct", label: "Reject (%)", type: "number", min: 0, max: 100, step: "0.1", default: 0 },
            { name: "moisture_pct", label: "Moisture (%)", type: "number", min: 0, max: 100, step: "0.1", hint: "For grain and groundnuts" },
            { name: "brix", label: "Sugar content (brix)", type: "number", min: 0, step: "0.1", hint: "For tomatoes and fruit" },
            { name: "avg_size_mm", label: "Average size (mm)", type: "number", min: 0, step: "0.1" },
            { name: "defects", label: "Defects seen", type: "text", placeholder: "e.g. blossom-end rot, cracking" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ]
    };

    var dispatch = {
        id: "dispatch", title: "Dispatch", resource: "dispatches", endpoint: "/dispatches", newLabel: "New dispatch", farmField: true,
        searchPlaceholder: "Search crop, buyer, vehicle or driver…", empty: "No dispatches yet.", emptyHelp: "Record each load that leaves the farm, and mark it delivered when it arrives.",
        filters: [{ name: "status", all: "All statuses", options: [["pending", "Pending"], ["in_transit", "In transit"], ["delivered", "Delivered"], ["returned", "Returned"]] }],
        summary: function (rows) {
            var moving = rows.filter(function (r) { return r.status === "in_transit" || r.status === "pending"; });
            return [{ label: "On the way / waiting", value: moving.length, tone: moving.length ? "warn" : "" }, { label: "Delivered", value: f.num(sum(rows.filter(function (r) { return r.status === "delivered"; }), "quantity_kg"), 0) + " <small style='font-size:.75rem;color:var(--muted)'>kg</small>", tone: "good" }];
        },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.dispatch_date); } },
            { label: "Load", render: function (r) { return f.sub(r.crop_name || "Produce", f.num(r.quantity_kg, 0) + " kg"); } },
            { label: "To", render: function (r) { return f.sub(r.customer_name || r.destination_name || "—", r.customer_name && r.destination_name ? r.destination_name : ""); } },
            { label: "Transport", render: function (r) { return r.vehicle || r.driver ? f.sub(r.vehicle || "—", r.driver) : "<span class='cell-sub'>—</span>"; } },
            { label: "From", render: function (r) { return f.txt(r.warehouse_name); } },
            { label: "Status", render: function (r) { return f.badge(r.status); } }
        ],
        fields: [
            { name: "crop_name", label: "Crop / product", type: "text", required: false },
            { name: "quantity_kg", label: "Quantity (kg)", type: "number", required: true, min: 0 },
            { name: "customer_id", label: "Buyer", type: "select", source: src.customers, empty: "Not specified", when: function () { return p.can("customers"); } },
            { name: "destination_id", label: "Destination", type: "select", source: src.destinations, empty: "Not specified", when: function () { return p.can("market_destinations"); } },
            { name: "contract_id", label: "Contract", type: "select", source: src.contracts, empty: "No contract", when: function () { return p.can("contracts"); } },
            { name: "warehouse_id", label: "Taken from", type: "select", source: src.warehouses, empty: "Not specified" },
            { name: "dispatch_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "status", label: "Status", type: "select", options: [["pending", "Pending"], ["in_transit", "In transit"], ["delivered", "Delivered"], ["returned", "Returned"]], default: "pending" },
            { name: "vehicle", label: "Vehicle", type: "text", placeholder: "Registration" },
            { name: "driver", label: "Driver", type: "text" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ],
        actions: [{
            label: "Mark delivered", can: "dispatches:update", when: function (r) { return r.status === "pending" || r.status === "in_transit"; },
            run: function (r, ctx) { FFMS.api.put("/dispatches/" + r.id, { status: "delivered" }).then(function () { ctx.toast("Marked delivered.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); }
        }]
    };

    var value = {
        id: "value", title: "Stock value", resource: "inventory_costs", endpoint: "/inventory-valuation", readOnly: true,
        searchPlaceholder: "Search…", search: false,
        hint: "What the stock on hand is worth, at the unit cost you set for each item.",
        empty: "No inventory items yet.",
        filters: [{ name: "category", all: "All categories", options: [["seed", "Seed"], ["fertilizer", "Fertiliser"], ["chemical", "Chemicals"], ["feed", "Feed"], ["veterinary", "Veterinary"], ["fuel", "Fuel"], ["tool", "Tools"], ["other", "Other"]] }],
        summary: function (rows) {
            var missing = rows.filter(function (r) { return Number(r.cost_missing) === 1; }).length;
            return [{ label: "Stock worth", value: f.money(sum(rows, "value")), tone: "good" }, { label: "Items", value: rows.length }, { label: "Without a cost", value: missing, tone: missing ? "warn" : "good" }];
        },
        columns: [
            { label: "Item", render: function (r) { return f.sub(r.item_name, f.title(r.category)); } },
            { label: "On hand", render: function (r) { return f.num(r.quantity, 2) + " " + p.escHtml(r.unit); } },
            { label: "Unit cost", align: "right", render: function (r) { return Number(r.cost_missing) === 1 ? "<span class='badge badge-yellow'>Not set</span>" : f.money(r.unit_cost); } },
            { label: "Value", align: "right", render: function (r) { return "<strong>" + f.money(r.value) + "</strong>"; } },
            { label: "Farm", render: function (r) { return f.txt(r.farm_name); } }
        ],
        actions: [{
            label: "Set cost", can: "inventory_costs:update",
            run: function (r, ctx) {
                ctx.openForm({
                    title: "Unit cost of " + r.item_name, hint: "Cost of one " + r.unit + ". Stock value = quantity on hand × this cost.",
                    fields: [{ name: "unit_cost", label: "Cost per " + r.unit, type: "number", required: true, min: 0, default: Number(r.unit_cost) || "" }],
                    onSubmit: function (v) { return FFMS.api.put("/inventory-valuation/" + r.id, v).then(function () { ctx.toast("Cost saved.", "success"); return ctx.reload(); }); }
                });
            }
        }]
    };

    S.mount("secHost", [handling, quality, dispatch, value]);
})();
