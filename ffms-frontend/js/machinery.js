/**
 * FFMS Machinery — faults (anyone on the farm can report one), who has which machine, pump readings,
 * and depreciation (finance roles only: purchase cost and book value never reach field staff).
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;

    function sum(rows, key) { return rows.reduce(function (t, r) { return t + Number(r[key] || 0); }, 0); }

    var faults = {
        id: "faults", title: "Faults", resource: "equipment_faults", endpoint: "/equipment-faults", newLabel: "Report a fault",
        searchPlaceholder: "Search machine or problem…", empty: "No faults reported.", emptyHelp: "If something breaks or behaves oddly, report it here and the manager is alerted.",
        formHint: "The farm owner and manager are notified as soon as you save.",
        savedMessage: "Fault reported. The manager has been alerted.",
        filters: [
            { name: "status", all: "Open and resolved", options: [["open", "Open"], ["resolved", "Resolved"]] },
            { name: "severity", all: "Any severity", options: [["high", "High"], ["medium", "Medium"], ["low", "Low"]] }
        ],
        summary: function (rows) {
            var open = rows.filter(function (r) { return r.status === "open"; });
            return [{ label: "Open faults", value: open.length, tone: open.length ? "warn" : "good" }, { label: "High severity", value: open.filter(function (r) { return r.severity === "high"; }).length, tone: "bad" }];
        },
        columns: [
            { label: "Reported", render: function (r) { return f.date(r.reported_date); } },
            { label: "Machine", render: function (r) { return f.sub(r.equipment_name, r.reported_by_name ? "by " + r.reported_by_name : ""); } },
            { label: "Problem", render: function (r) { return p.escHtml(r.description); } },
            { label: "Severity", render: function (r) { return f.badge(r.severity); } },
            { label: "Status", render: function (r) { return f.badge(r.status) + (r.resolved_date ? "<div class='cell-sub'>" + f.date(r.resolved_date) + "</div>" : ""); } }
        ],
        fields: [
            { name: "equipment_id", label: "Machine", type: "select", source: src.equipment, required: true, createOnly: true, wide: true },
            { name: "severity", label: "How serious?", type: "select", options: [["low", "Low - can keep working"], ["medium", "Medium - needs attention"], ["high", "High - stopped or unsafe"]], default: "medium", required: true },
            { name: "reported_date", label: "Date", type: "date", default: S.today },
            { name: "description", label: "What is wrong?", type: "textarea", required: true, wide: true },
            { name: "status", label: "Status", type: "select", options: [["open", "Open"], ["resolved", "Resolved"]], editOnly: true }
        ],
        noEdit: !p.can("equipment_faults", "update"),
        actions: [{
            label: "Mark resolved", can: "equipment_faults:update", when: function (r) { return r.status === "open"; },
            run: function (r, ctx) { FFMS.api.put("/equipment-faults/" + r.id, { status: "resolved" }).then(function () { ctx.toast("Marked resolved.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); }
        }]
    };

    var allocations = {
        id: "allocations", title: "Who has what", resource: "equipment_allocations", endpoint: "/equipment-allocations", newLabel: "Allocate machine",
        searchPlaceholder: "Search machine, field or person…", empty: "No allocations.", emptyHelp: "Record which machine is assigned to which field or person, and for how long.",
        columns: [
            { label: "Machine", render: function (r) { return "<strong>" + p.escHtml(r.equipment_name) + "</strong>"; } },
            { label: "Assigned to", render: function (r) { return f.sub(r.employee_name || "Not a specific person", r.field_name ? "Field: " + r.field_name : ""); } },
            { label: "From", render: function (r) { return f.date(r.from_date); } },
            { label: "Until", render: function (r) { return r.to_date ? f.date(r.to_date) : "<span class='cell-sub'>Ongoing</span>"; } },
            { label: "Purpose", render: function (r) { return f.txt(r.purpose); } }
        ],
        fields: [
            { name: "equipment_id", label: "Machine", type: "select", source: src.equipment, required: true, createOnly: true },
            { name: "employee_id", label: "Operator", type: "select", source: src.employees, empty: "Anyone", when: function () { return p.can("employees"); } },
            { name: "field_id", label: "Field", type: "select", source: src.fields, empty: "Not tied to a field" },
            { name: "from_date", label: "From", type: "date", required: true, default: S.today },
            { name: "to_date", label: "Until", type: "date", hint: "Leave blank while it is still allocated." },
            { name: "purpose", label: "Purpose", type: "text", wide: true, placeholder: "e.g. Ploughing north block" }
        ]
    };

    var pumps = {
        id: "pumps", title: "Pump readings", resource: "pump_readings", endpoint: "/pump-readings", newLabel: "Add reading",
        searchPlaceholder: "Search pump…", empty: "No readings yet.", emptyHelp: "Note flow, pressure and hours run now and then. A falling flow or pressure is often the first sign of a problem.",
        columns: [
            { label: "Date", render: function (r) { return f.date(r.reading_date); } },
            { label: "Pump / machine", render: function (r) { return "<strong>" + p.escHtml(r.equipment_name) + "</strong>"; } },
            { label: "Flow", render: function (r) { return r.flow_lpm != null ? f.num(r.flow_lpm, 1) + " L/min" : "—"; } },
            { label: "Pressure", render: function (r) { return r.pressure_bar != null ? f.num(r.pressure_bar, 2) + " bar" : "—"; } },
            { label: "Hours run", render: function (r) { return r.hours_run != null ? f.num(r.hours_run, 1) + " h" : "—"; } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "equipment_id", label: "Pump / machine", type: "select", source: src.equipment, required: true, createOnly: true, wide: true },
            { name: "reading_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "flow_lpm", label: "Flow (litres per minute)", type: "number", min: 0, step: "0.1" },
            { name: "pressure_bar", label: "Pressure (bar)", type: "number", min: 0 },
            { name: "hours_run", label: "Hours run", type: "number", min: 0, step: "0.1" },
            { name: "notes", label: "Notes", type: "text" }
        ]
    };

    var depreciation = {
        id: "depreciation", title: "Depreciation", resource: "equipment_assets", endpoint: "/equipment-assets", newLabel: "Add asset value",
        searchPlaceholder: "Search machine…", empty: "No machines valued yet.", emptyHelp: "Enter what a machine cost and how long it should last. TNC Agri works out what it is worth now, using straight-line depreciation.",
        formHint: "Straight-line: (cost - salvage value) is spread evenly over the useful life, counted from the purchase date on the equipment record.",
        summary: function (rows) { return [{ label: "Bought for", value: f.money(sum(rows, "purchase_cost")) }, { label: "Worth now", value: f.money(sum(rows, "book_value")), tone: "good" }, { label: "Lost per year", value: f.money(sum(rows, "annual_depreciation")) }]; },
        columns: [
            { label: "Machine", render: function (r) { return f.sub(r.equipment_name, r.equipment_type); } },
            { label: "Cost", align: "right", render: function (r) { return f.money(r.purchase_cost); } },
            { label: "Age / life", render: function (r) { return f.num(r.age_years, 1) + " of " + f.num(r.useful_life_years, 1) + " yrs"; } },
            { label: "Used up", render: function (r) { return f.bar(r.life_used_pct, r.life_used_pct >= 90 ? "warn" : ""); } },
            { label: "Per year", align: "right", render: function (r) { return f.money(r.annual_depreciation); } },
            { label: "Worth now", align: "right", render: function (r) { return "<strong>" + f.money(r.book_value) + "</strong>"; } }
        ],
        fields: [
            { name: "equipment_id", label: "Machine", type: "select", source: src.equipment, required: true, createOnly: true, wide: true },
            { name: "purchase_cost", label: "Purchase cost", type: "number", required: true, min: 0 },
            { name: "salvage_value", label: "Value at the end of its life", type: "number", min: 0, default: 0 },
            { name: "useful_life_years", label: "Useful life (years)", type: "number", min: 0.5, step: "0.5", default: 10, required: true }
        ]
    };

    S.mount("secHost", [faults, allocations, pumps, depreciation]);
})();
