/**
 * FFMS Agronomy — field scouting, what to plant where, seeds and the nursery, soil tests and crop growth.
 * Scouting and growth measurements can be entered by field staff; the advice and the seed and soil records
 * belong to the agronomist and management. None of this page shows money to a role that cannot see it.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page, esc = p.escHtml;

    // ── Field scouting ────────────────────────────────────────────────────────
    var SEV = [["0", "0 - none"], ["1", "1 - very light"], ["2", "2 - light"], ["3", "3 - moderate"], ["4", "4 - heavy"], ["5", "5 - severe"]];
    var LEVEL = { act: "Act now", watch: "Keep watching", ok: "Fine" };

    var scouting = {
        id: "scouting", title: "Scouting", resource: "scouting_observations", endpoint: "/scouting", newLabel: "Record findings", another: true,
        keep: ["field_id", "crop_id", "scout_date", "growth_stage"],
        searchPlaceholder: "Search field, crop or finding…", empty: "No scouting recorded yet.",
        emptyHelp: "Walk the field, check about 20 plants at each stop, and record what you find. 20% of plants affected, or severity 4 and above, is flagged \"Act now\".",
        formHint: "Use \"Save & add another\" to enter several findings from the same walk without choosing the field again.",
        savedMessage: "Finding saved.",
        filters: [{ name: "category", all: "All kinds", list: "scouting_category" }],
        summary: function (rows) {
            var week = new Date(); week.setDate(week.getDate() - 7); var since = week.toISOString().slice(0, 10);
            var recent = rows.filter(function (r) { return r.scout_date >= since; });
            var act = recent.filter(function (r) { return r.level === "act"; });
            return [{ label: "Findings this week", value: recent.length }, { label: "Need action", value: act.length, tone: act.length ? "bad" : "good" },
                    { label: "Fields walked", value: Object.keys(recent.reduce(function (o, r) { o[r.field_id] = 1; return o; }, {})).length }];
        },
        columns: [
            { label: "When", render: function (r) { return f.sub(f.date(r.scout_date), r.sample_point); } },
            { label: "Field", render: function (r) { return f.sub(r.field_name, [r.crop_name, r.growth_stage].filter(Boolean).join(" · ")); } },
            { label: "Finding", render: function (r) { return f.sub(r.finding, f.opt("scouting_category", r.category)); } },
            { label: "Plants affected", render: function (r) { return f.bar(r.incidence_pct, r.level === "act" ? "bad" : (r.level === "watch" ? "warn" : "")) + "<div class='cell-sub'>" + r.plants_affected + " of " + r.plants_checked + " · severity " + r.severity + "</div>"; } },
            { label: "Verdict", render: function (r) { return f.badge(LEVEL[r.level]); } },
            { label: "Action", render: function (r) { return f.badge(f.opt("scouting_action", r.action)); } }
        ],
        fields: [
            { name: "field_id", label: "Field", type: "select", source: src.fields, required: true, createOnly: true, wide: true },
            { name: "crop_id", label: "Crop", type: "select", source: src.crops, empty: "Not specified" },
            { name: "scout_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "growth_stage", label: "Growth stage", type: "text", placeholder: "e.g. flowering, 6 leaves" },
            { name: "sample_point", label: "Where in the field", type: "text", placeholder: "e.g. Point 3, north edge" },
            { name: "category", label: "Kind of finding", type: "select", required: true, default: "pest", list: "scouting_category" },
            { name: "finding", label: "What did you find?", type: "text", required: true, wide: true, placeholder: "e.g. Aphids on the growing tips" },
            { name: "plants_checked", label: "Plants checked", type: "number", step: "1", min: 1, required: true, default: 20 },
            { name: "plants_affected", label: "Plants affected", type: "number", step: "1", min: 0, default: 0 },
            { name: "severity", label: "How bad on the affected plants?", type: "select", options: SEV, default: "0" },
            { name: "action", label: "What will you do?", type: "select", default: "monitor", list: "scouting_action" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ],
        actions: [{
            label: "Set spray reminder", can: "reminders:create", when: function (r) { return r.level === "act" && r.action === "spray" && (r.category === "pest" || r.category === "disease"); },
            run: function (r, ctx) {
                var d = new Date(); d.setDate(d.getDate() + 1);
                FFMS.api.post("/reminders", { type: "spray", title: "Spray for " + r.finding + " on " + r.field_name, due_date: d.toISOString().slice(0, 10), field_id: r.field_id, crop_id: r.crop_id || null })
                    .then(function () { ctx.toast("Reminder set for tomorrow. Find it under Planning.", "success"); }).catch(function (e) { ctx.toast(e.message, "error"); });
            }
        }]
    };

    // ── What to plant ─────────────────────────────────────────────────────────
    var MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
    function suggestions(pane) {
        pane.innerHTML =
            "<p class='modal-hint'>Pick a field and the month you plan to plant. TNC Agri looks at that field's own weather records, soil test, irrigation and crop history, and compares them with what each crop needs. Every point in the score is explained.</p>" +
            "<div class='pick-bar'><div class='form-group'><label for='cpField'>Field</label><select id='cpField'><option value=''>Loading fields…</option></select></div>" +
            "<div class='form-group'><label for='cpMonth'>Planting month</label><select id='cpMonth'>" + MONTHS.map(function (m, i) { return "<option value='" + (i + 1) + "'" + (i === new Date().getMonth() ? " selected" : "") + ">" + m + "</option>"; }).join("") + "</select></div></div>" +
            "<div id='cpOut'></div>";
        var fieldSel = pane.querySelector("#cpField"), monthSel = pane.querySelector("#cpMonth"), out = pane.querySelector("#cpOut");
        S.allFields().then(function (list) {
            fieldSel.innerHTML = list.length ? list.map(function (x) { return "<option value='" + x.id + "'>" + esc(x.name + " · " + x.farm_name) + "</option>"; }).join("") : "<option value=''>No fields yet</option>";
            if (list.length) run();
        });
        function run() {
            if (!fieldSel.value) return;
            out.innerHTML = "<div class='state-loading'>Working it out…</div>";
            FFMS.api.get("/crop-selection?field_id=" + fieldSel.value + "&month=" + monthSel.value).then(function (d) {
                var c = d.context;
                var ctx = "<div class='crop-ctx'><span><strong>" + esc(c.field) + "</strong> · " + f.num(c.hectares, 1) + " ha" + (c.soil_type ? " · " + esc(c.soil_type) : "") + "</span>" +
                    "<span>Soil pH: <strong>" + (c.ph != null ? c.ph : "not tested") + "</strong></span>" +
                    "<span>Rain, last 12 months: <strong>" + f.num(c.rain_12m_mm, 0) + " mm</strong></span>" +
                    (c.month_temp_c != null ? "<span>Typical " + MONTHS[c.month - 1] + " temperature: <strong>" + c.month_temp_c + " °C</strong></span>" : "") +
                    "<span>Irrigation: <strong>" + (c.irrigation ? "yes" : "none registered") + "</strong></span>" +
                    "<span>Recent crops: <strong>" + (c.last_crops.length ? esc(c.last_crops.join(", ")) : "none recorded") + "</strong></span></div>";
                var cards = d.suggestions.map(function (s) {
                    var tone = s.verdict === "Good fit" ? "green" : (s.verdict === "Possible" ? "yellow" : "grey");
                    return "<article class='sugg" + (s.verdict === "Poor fit" ? " is-poor" : "") + "'><div class='sugg-head'><h4>" + esc(s.crop) + "</h4><span class='badge badge-" + tone + "'>" + s.verdict + "</span></div>" +
                        "<div class='sugg-score'>" + f.bar(s.score, s.score < 55 ? "warn" : "") + "<span>score " + s.score + " of 100</span></div>" +
                        "<div class='sugg-meta'><span>" + s.days_to_harvest + " days to harvest</span><span>Spacing " + esc(s.spacing) + "</span><span>Typical yield " + s.expected_yield_t_ha + " t/ha</span>" +
                        (s.seed_needed_kg ? "<span>Seed for this field about " + f.num(s.seed_needed_kg, 1) + " kg</span>" : "") +
                        (s.gross_per_ha != null ? "<span>Gross about " + f.money(s.gross_per_ha) + " per ha</span>" : "") + "</div>" +
                        "<ul>" + s.good.map(function (t) { return "<li class='g'>" + esc(t) + "</li>"; }).join("") + s.watch.map(function (t) { return "<li class='w'>" + esc(t) + "</li>"; }).join("") + "</ul></article>";
                }).join("");
                out.innerHTML = ctx + "<div class='sugg-grid' style='margin-top:16px'>" + cards + "</div><p class='panel-note' style='margin-top:14px'>" + esc(d.note) + "</p>";
            }).catch(function (e) { out.innerHTML = "<div class='wx-banner warn'>" + esc(e.message) + "</div>"; });
        }
        fieldSel.addEventListener("change", run); monthSel.addEventListener("change", run);
    }
    var choose = { id: "plant", title: "What to plant", resource: "crop_selection", custom: suggestions };

    // ── Seeds and nursery ─────────────────────────────────────────────────────
    var seeds = {
        id: "seeds", title: "Seeds", resource: "seed_lots", endpoint: "/seed-lots", newLabel: "Add seed lot", farmField: true,
        searchPlaceholder: "Search crop, variety, lot or supplier…", empty: "No seed lots recorded.", emptyHelp: "Record each lot with its germination test and expiry, so old or weak seed is caught before planting.",
        summary: function (rows) {
            var bad = rows.filter(function (r) { return r.state === "Expired" || r.state === "Low germination"; }), soon = rows.filter(function (r) { return r.state === "Expires soon"; });
            return [{ label: "Seed lots", value: rows.length }, { label: "Expired or weak", value: bad.length, tone: bad.length ? "bad" : "good" }, { label: "Expiring within 60 days", value: soon.length, tone: soon.length ? "warn" : "" }];
        },
        columns: [
            { label: "Seed", render: function (r) { return f.sub(r.crop_name + (r.variety ? " · " + r.variety : ""), r.lot_number ? "Lot " + r.lot_number : ""); } },
            { label: "Quantity", render: function (r) { return f.num(r.quantity, 2) + " " + esc(r.unit); } },
            { label: "Germination", render: function (r) { return r.germination_pct != null ? f.bar(r.germination_pct, r.germination_pct < 70 ? "bad" : (r.germination_pct < 85 ? "warn" : "")) + (r.germination_test_date ? "<div class='cell-sub'>tested " + f.date(r.germination_test_date) + "</div>" : "") : "<span class='cell-sub'>Not tested</span>"; } },
            { label: "Expiry", render: function (r) { return r.expiry_date ? f.sub(f.date(r.expiry_date), r.days_to_expiry < 0 ? Math.abs(r.days_to_expiry) + " days ago" : r.days_to_expiry + " days left") : "<span class='cell-sub'>—</span>"; } },
            { label: "Supplier", render: function (r) { return f.txt(r.supplier_name); } },
            { label: "State", render: function (r) { return f.badge(r.state); } }
        ],
        fields: [
            { name: "crop_name", label: "Crop", type: "text", required: true },
            { name: "variety", label: "Variety", type: "text", placeholder: "e.g. SC 403" },
            { name: "lot_number", label: "Lot number", type: "text" },
            { name: "supplier_id", label: "Supplier", type: "select", source: src.suppliers, empty: "Not recorded", when: function () { return p.can("suppliers"); } },
            { name: "quantity", label: "Quantity", type: "number", required: true, min: 0 },
            { name: "unit", label: "Unit", type: "text", required: true, default: "kg" },
            { name: "germination_pct", label: "Germination (%)", type: "number", min: 0, max: 100, step: "0.1", hint: "From the supplier's label or your own test" },
            { name: "germination_test_date", label: "Tested on", type: "date" },
            { name: "purchase_date", label: "Bought on", type: "date" },
            { name: "expiry_date", label: "Use by", type: "date" },
            { name: "treatment", label: "Seed treatment", type: "text", placeholder: "e.g. dressed with Thiram" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ]
    };

    var nursery = {
        id: "nursery", title: "Nursery", resource: "seedling_batches", endpoint: "/seedling-batches", newLabel: "Sow a batch", farmField: true,
        searchPlaceholder: "Search crop or field…", empty: "No seedling batches.", emptyHelp: "Record what you sow in trays or beds, how many came up, and how many were planted out.",
        filters: [{ name: "status", all: "All stages", options: [["sown", "Sown"], ["hardening", "Hardening off"], ["transplanted", "Transplanted"], ["failed", "Failed"]] }],
        summary: function (rows) {
            var done = rows.filter(function (r) { return r.survival_pct != null; }), avg = done.length ? Math.round(done.reduce(function (t, r) { return t + r.survival_pct; }, 0) / done.length) : null;
            return [{ label: "In the nursery", value: rows.filter(function (r) { return r.status === "sown" || r.status === "hardening"; }).length }, { label: "Average survival", value: avg != null ? avg + "%" : "—", tone: avg != null && avg < 75 ? "warn" : "good" }];
        },
        columns: [
            { label: "Batch", render: function (r) { return f.sub(r.crop_name + (r.variety ? " · " + r.variety : ""), "Sown " + f.date(r.sown_date) + (r.lot_number ? " · lot " + r.lot_number : "")); } },
            { label: "Sown", render: function (r) { return f.num(r.quantity_sown, 0); } },
            { label: "Came up", render: function (r) { return r.germination_pct != null ? f.bar(r.germination_pct, r.germination_pct < 70 ? "warn" : "") + "<div class='cell-sub'>" + f.num(r.germinated_qty, 0) + " seedlings</div>" : "<span class='cell-sub'>Not counted</span>"; } },
            { label: "Planted out", render: function (r) { return r.survival_pct != null ? f.bar(r.survival_pct, r.survival_pct < 70 ? "warn" : "") + "<div class='cell-sub'>" + f.num(r.transplanted_qty, 0) + (r.field_name ? " into " + esc(r.field_name) : "") + "</div>" : "<span class='cell-sub'>—</span>"; } },
            { label: "Days", render: function (r) { return r.days_in_nursery; } },
            { label: "Stage", render: function (r) { return f.badge(r.status); } }
        ],
        fields: [
            { name: "crop_name", label: "Crop", type: "text", required: true },
            { name: "variety", label: "Variety", type: "text" },
            { name: "seed_lot_id", label: "Seed lot", type: "select", source: src.seedLots, empty: "Not recorded", wide: true },
            { name: "sown_date", label: "Sown on", type: "date", required: true, default: S.today },
            { name: "quantity_sown", label: "Seeds sown", type: "number", step: "1", min: 1, required: true },
            { name: "germinated_qty", label: "Seedlings that came up", type: "number", step: "1", min: 0 },
            { name: "status", label: "Stage", type: "select", default: "sown", options: [["sown", "Sown"], ["hardening", "Hardening off"], ["transplanted", "Transplanted"], ["failed", "Failed"]] },
            { name: "transplant_date", label: "Planted out on", type: "date", showIf: { field: "status", in: ["transplanted"] } },
            { name: "transplanted_qty", label: "Seedlings planted out", type: "number", step: "1", min: 0, showIf: { field: "status", in: ["transplanted"] }, requiredIf: true },
            { name: "field_id", label: "Planted into", type: "select", source: src.fields, empty: "Not recorded", showIf: { field: "status", in: ["transplanted"] } },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ],
        actions: [{
            label: "Plant out", can: "seedling_batches:update", when: function (r) { return r.status === "sown" || r.status === "hardening"; },
            run: function (r, ctx) {
                ctx.openForm({
                    title: "Plant out " + r.crop_name, hint: r.germinated_qty != null ? f.num(r.germinated_qty, 0) + " seedlings came up." : "Count of seedlings that came up not recorded yet.",
                    fields: [
                        { name: "transplant_date", label: "Planted out on", type: "date", required: true, default: S.today },
                        { name: "transplanted_qty", label: "Seedlings planted out", type: "number", step: "1", min: 0, required: true, default: r.germinated_qty || "" },
                        { name: "field_id", label: "Into which field", type: "select", source: src.fields, empty: "Not recorded", wide: true }
                    ],
                    submitLabel: "Save",
                    onSubmit: function (v) { v.status = "transplanted"; return FFMS.api.put("/seedling-batches/" + r.id, v).then(function () { ctx.toast("Batch planted out.", "success"); return ctx.reload(); }); }
                });
            }
        }]
    };

    var soil = {
        id: "soil", title: "Soil tests", resource: "soil_tests", endpoint: "/soil-tests", newLabel: "Add soil test",
        searchPlaceholder: "Search field…", empty: "No soil tests recorded.", emptyHelp: "Record lab results or field pH kit readings to see how each field is changing.",
        columns: [
            { label: "Date", render: function (r) { return f.date(r.test_date); } },
            { label: "Field", render: function (r) { return f.sub(r.field_name, r.soil_type); } },
            { label: "pH", render: function (r) { return r.ph != null ? f.sub(f.num(r.ph, 1), r.ph_reading) : "—"; } },
            { label: "N / P / K (mg/kg)", render: function (r) { return [r.nitrogen_mgkg, r.phosphorus_mgkg, r.potassium_mgkg].map(function (v) { return v != null ? f.num(v, 0) : "–"; }).join(" / "); } },
            { label: "Organic matter", render: function (r) { return r.organic_matter_pct != null ? f.num(r.organic_matter_pct, 1) + "%" : "—"; } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "field_id", label: "Field", type: "select", source: src.fields, required: true, createOnly: true },
            { name: "test_date", label: "Test date", type: "date", required: true, default: S.today },
            { name: "ph", label: "pH", type: "number", min: 0, max: 14, step: "0.1" },
            { name: "organic_matter_pct", label: "Organic matter (%)", type: "number", min: 0, max: 100, step: "0.1" },
            { name: "nitrogen_mgkg", label: "Nitrogen (mg/kg)", type: "number", min: 0 },
            { name: "phosphorus_mgkg", label: "Phosphorus (mg/kg)", type: "number", min: 0 },
            { name: "potassium_mgkg", label: "Potassium (mg/kg)", type: "number", min: 0 },
            { name: "notes", label: "Notes", type: "text" }
        ]
    };

    var growth = {
        id: "growth", title: "Crop growth", resource: "crop_measurements", endpoint: "/crop-measurements", newLabel: "Add measurement",
        searchPlaceholder: "Search crop…", empty: "No measurements yet.", emptyHelp: "Measure a few plants now and then. Real measurements make growth tracking more than an estimate from dates.",
        columns: [
            { label: "Date", render: function (r) { return f.date(r.measure_date); } },
            { label: "Crop", render: function (r) {
                var planted = r.planting_date ? "Planted " + f.date(r.planting_date) : "";
                var history = p.can("crop_history") ? "<a href='crop-history.php?crop=" + encodeURIComponent(r.crop_name) + "'>Crop history</a>" : "";
                return "<strong>" + esc(r.crop_name) + "</strong><div class='cell-sub'>" + esc(planted) + (planted && history ? " · " : "") + history + "</div>";
            } },
            { label: "Height", render: function (r) { return r.height_cm != null ? f.num(r.height_cm, 1) + " cm" : "—"; } },
            { label: "Leaves", render: function (r) { return r.leaf_count != null ? r.leaf_count : "—"; } },
            { label: "Canopy cover", render: function (r) { return r.canopy_pct != null ? f.bar(r.canopy_pct) : "—"; } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "crop_id", label: "Crop", type: "select", source: src.crops, required: true, createOnly: true, wide: true },
            { name: "measure_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "height_cm", label: "Average height (cm)", type: "number", min: 0, step: "0.1" },
            { name: "leaf_count", label: "Leaves per plant", type: "number", step: "1", min: 0 },
            { name: "canopy_pct", label: "Canopy cover (%)", type: "number", min: 0, max: 100, step: "0.1" },
            { name: "notes", label: "Notes", type: "text" }
        ]
    };

    S.mount("secHost", [scouting, choose, seeds, nursery, soil, growth]);
})();
