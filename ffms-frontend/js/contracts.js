/**
 * FFMS Contracts and markets — buyer / supplier / contract-farming agreements, where produce goes,
 * and the prices seen at each market (entered by hand: no paid external feed is used).
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src;

    var TYPE = { buyer: "Buyer", supplier: "Supplier", contract_farming: "Contract farming" };

    var contracts = {
        id: "contracts", title: "Contracts", resource: "contracts", endpoint: "/contracts", newLabel: "New contract", farmField: true,
        searchPlaceholder: "Search contracts…", empty: "No contracts yet.", emptyHelp: "Record agreements with buyers and suppliers, including the volume and price agreed.",
        filters: [
            { name: "status", all: "All statuses", options: [["draft", "Draft"], ["active", "Active"], ["completed", "Completed"], ["cancelled", "Cancelled"]] },
            { name: "contract_type", all: "All types", options: [["buyer", "Buyer"], ["supplier", "Supplier"], ["contract_farming", "Contract farming"]] }
        ],
        summary: function (rows) {
            var act = rows.filter(function (r) { return r.status === "active"; });
            var ending = act.filter(function (r) { return r.days_left != null && r.days_left <= 30; });
            var value = act.reduce(function (t, r) { return t + Number(r.value || 0); }, 0);
            return [{ label: "Active contracts", value: act.length }, { label: "Contract value", value: f.money(value) }, { label: "Ending within 30 days", value: ending.length, tone: ending.length ? "warn" : "" }];
        },
        columns: [
            { label: "Contract", render: function (r) { return f.sub(r.title, r.customer_name || r.supplier_name || TYPE[r.contract_type]); } },
            { label: "Type", render: function (r) { return f.badge(TYPE[r.contract_type]); } },
            { label: "Crop and volume", render: function (r) { return r.crop_name ? f.sub(r.crop_name, r.quantity_kg ? f.num(r.quantity_kg, 0) + " kg" : "") : "<span class='cell-sub'>—</span>"; } },
            { label: "Price / kg", align: "right", render: function (r) { return f.money(r.price_per_kg); } },
            { label: "Delivered", render: function (r) { return f.bar(r.progress_pct); } },
            { label: "Ends", render: function (r) { return r.end_date ? f.sub(f.date(r.end_date), r.days_left == null ? "" : (r.days_left < 0 ? Math.abs(r.days_left) + " days ago" : r.days_left + " days left")) : "<span class='cell-sub'>Open-ended</span>"; } },
            { label: "Status", render: function (r) { return f.badge(r.status); } }
        ],
        fields: [
            { name: "title", label: "Title", type: "text", required: true, wide: true, placeholder: "e.g. Weekly tomatoes for Shoprite" },
            { name: "contract_type", label: "Type", type: "select", options: [["buyer", "Buyer (we supply)"], ["supplier", "Supplier (we buy)"], ["contract_farming", "Contract farming"]], default: "buyer", required: true },
            { name: "status", label: "Status", type: "select", options: [["draft", "Draft"], ["active", "Active"], ["completed", "Completed"], ["cancelled", "Cancelled"]], default: "active" },
            { name: "customer_id", label: "Buyer", type: "select", source: src.customers, empty: "Not applicable" },
            { name: "supplier_id", label: "Supplier", type: "select", source: src.suppliers, empty: "Not applicable" },
            { name: "crop_name", label: "Crop / product", type: "text" },
            { name: "quantity_kg", label: "Agreed volume (kg)", type: "number", min: 0 },
            { name: "price_per_kg", label: "Agreed price per kg", type: "number", min: 0 },
            { name: "start_date", label: "Starts", type: "date", required: true },
            { name: "end_date", label: "Ends", type: "date" },
            { name: "terms", label: "Terms", type: "textarea", hint: "Quality, payment terms, penalties, anything agreed." }
        ]
    };

    var destinations = {
        id: "markets", title: "Market destinations", resource: "market_destinations", endpoint: "/market-destinations", newLabel: "Add destination", farmField: true,
        searchPlaceholder: "Search markets…", empty: "No destinations yet.", emptyHelp: "List where your produce is sold, so dispatches and prices can point to them.",
        filters: [{ name: "type", all: "All types", options: [["local_market", "Local market"], ["wholesaler", "Wholesaler"], ["retailer", "Retailer"], ["processor", "Processor"], ["export", "Export"], ["other", "Other"]] }],
        columns: [
            { label: "Destination", render: function (r) { return f.sub(r.name, r.location); } },
            { label: "Type", render: function (r) { return f.badge(f.title(r.type)); } },
            { label: "Distance", render: function (r) { return r.distance_km != null ? f.num(r.distance_km, 1) + " km" : "—"; } },
            { label: "Transport / kg", align: "right", render: function (r) { return f.money(r.transport_cost_per_kg); } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ],
        fields: [
            { name: "name", label: "Name", type: "text", required: true },
            { name: "type", label: "Type", type: "select", options: [["local_market", "Local market"], ["wholesaler", "Wholesaler"], ["retailer", "Retailer"], ["processor", "Processor"], ["export", "Export"], ["other", "Other"]], default: "local_market", required: true },
            { name: "location", label: "Location", type: "text" },
            { name: "distance_km", label: "Distance from the farm (km)", type: "number", min: 0, step: "0.1" },
            { name: "transport_cost_per_kg", label: "Transport cost per kg", type: "number", min: 0 },
            { name: "notes", label: "Notes", type: "textarea" }
        ]
    };

    var prices = {
        id: "prices", title: "Market prices", resource: "market_prices", endpoint: "/market-prices", newLabel: "Record price", farmField: true,
        searchPlaceholder: "Search crop or market…", empty: "No prices recorded.", emptyHelp: "Note the price you see at a market or hear from a buyer. Over time this shows the trend.",
        summary: function (rows) {
            // Latest price per crop, and the change from the one before it
            var seen = {}, out = [];
            rows.forEach(function (r) {
                var k = r.crop_name.toLowerCase();
                if (!seen[k]) seen[k] = { latest: r, prev: null };
                else if (!seen[k].prev) seen[k].prev = r;
            });
            Object.keys(seen).slice(0, 4).forEach(function (k) {
                var s = seen[k], ch = s.prev && Number(s.prev.price_per_kg) > 0 ? (Number(s.latest.price_per_kg) - Number(s.prev.price_per_kg)) / Number(s.prev.price_per_kg) * 100 : null;
                out.push({ label: s.latest.crop_name + " per kg", value: f.money(s.latest.price_per_kg) + (ch != null ? " <small style='font-size:.75rem;color:var(--muted)'>" + (ch >= 0 ? "+" : "") + f.num(ch, 0) + "%</small>" : ""), tone: ch != null ? (ch >= 0 ? "good" : "bad") : "" });
            });
            return out;
        },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.price_date); } },
            { label: "Crop", render: function (r) { return "<strong>" + FFMS.page.escHtml(r.crop_name) + "</strong>"; } },
            { label: "Market", render: function (r) { return f.txt(r.destination_name); } },
            { label: "Price / kg", align: "right", render: function (r) { return f.money(r.price_per_kg); } },
            { label: "Source", render: function (r) { return f.txt(r.source); } }
        ],
        fields: [
            { name: "crop_name", label: "Crop", type: "text", required: true },
            { name: "price_per_kg", label: "Price per kg", type: "number", required: true, min: 0 },
            { name: "destination_id", label: "Market", type: "select", source: src.destinations, empty: "Not specified", when: function () { return FFMS.page.can("market_destinations"); } },
            { name: "price_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "source", label: "Source", type: "text", placeholder: "e.g. Soweto market, buyer quote" }
        ]
    };

    S.mount("secHost", [contracts, destinations, prices]);
})();
