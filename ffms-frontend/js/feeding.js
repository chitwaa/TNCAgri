/**
 * FFMS Feed and production — what the animals were fed (taken out of stock automatically) and what
 * they produced. No cost figures appear here; costs live with the finance roles.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;

    function daysAgo(n) { var d = new Date(); d.setDate(d.getDate() - n); return d.toISOString().slice(0, 10); }

    var feed = {
        id: "feed", title: "Feed given", resource: "feed_logs", endpoint: "/feed-logs", newLabel: "Log feeding", farmField: true,
        searchPlaceholder: "Search animal, group or feed…", empty: "No feeding recorded yet.", emptyHelp: "Log what you feed. If you pick a feed from stock, it is taken out of inventory for you.",
        formHint: "Feed taken from stock is deducted from Inventory and appears in its stock movements.",
        summary: function (rows) {
            var since = daysAgo(30), recent = rows.filter(function (r) { return r.log_date >= since; });
            return [{ label: "Feedings, last 30 days", value: recent.length }, { label: "Feed used, last 30 days", value: f.num(recent.reduce(function (t, r) { return t + Number(r.quantity || 0); }, 0), 0) }];
        },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.log_date); } },
            { label: "Fed to", render: function (r) { return r.tag_number ? f.sub("Animal " + r.tag_number, r.species) : f.sub(r.species || "Group", "Whole group"); } },
            { label: "Feed", render: function (r) { return f.txt(r.feed_name); } },
            { label: "Quantity", render: function (r) { return f.num(r.quantity, 2) + (r.feed_unit ? " " + p.escHtml(r.feed_unit) : ""); } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "log_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "quantity", label: "Quantity", type: "number", required: true, min: 0 },
            { name: "feed_item_id", label: "Feed from stock", type: "select", source: src.feedItems, empty: "Not from stock", wide: true, hint: "Quantity is in the unit shown for the item." },
            { name: "animal_id", label: "One animal", type: "select", source: src.animals, empty: "A whole group" },
            { name: "species", label: "Or a group", type: "text", placeholder: "e.g. Cattle, layers" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ]
    };

    var production = {
        id: "production", title: "Production", resource: "livestock_production", endpoint: "/livestock-production", newLabel: "Log production", farmField: true,
        searchPlaceholder: "Search animal or group…", empty: "No production recorded yet.", emptyHelp: "Record milk, eggs and other produce as they come in.",
        filters: [{ name: "product", all: "All products", options: [["milk", "Milk"], ["eggs", "Eggs"], ["meat", "Meat"], ["wool", "Wool"], ["other", "Other"]] }],
        summary: function (rows) {
            var since = daysAgo(30), t = {};
            rows.filter(function (r) { return r.log_date >= since; }).forEach(function (r) { var k = r.product + "|" + r.unit; t[k] = (t[k] || 0) + Number(r.quantity); });
            return Object.keys(t).slice(0, 4).map(function (k) { var a = k.split("|"); return { label: f.title(a[0]) + ", last 30 days", value: f.num(t[k], 0) + " <small style='font-size:.75rem;color:var(--muted)'>" + p.escHtml(a[1]) + "</small>" }; });
        },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.log_date); } },
            { label: "Product", render: function (r) { return f.badge(r.product); } },
            { label: "From", render: function (r) { return r.tag_number ? f.sub("Animal " + r.tag_number, r.species) : f.txt(r.species || "Group"); } },
            { label: "Quantity", render: function (r) { return "<strong>" + f.num(r.quantity, 2) + "</strong> " + p.escHtml(r.unit); } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "log_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "product", label: "Product", type: "select", options: [["milk", "Milk"], ["eggs", "Eggs"], ["meat", "Meat"], ["wool", "Wool"], ["other", "Other"]], default: "milk", required: true },
            { name: "quantity", label: "Quantity", type: "number", required: true, min: 0 },
            { name: "unit", label: "Unit", type: "text", required: true, default: "litres", placeholder: "litres, eggs, kg" },
            { name: "animal_id", label: "One animal", type: "select", source: src.animals, empty: "A whole group" },
            { name: "species", label: "Or a group", type: "text", placeholder: "e.g. Layers" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ]
    };

    S.mount("secHost", [feed, production]);
})();
