/**
 * FFMS Quotations — compare supplier quotes; accepting one raises the purchase order.
 * Managers may record quotes; only owners, accountants and admins accept or reject them.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;

    function decide(kind) {
        return function (r, ctx) {
            var msg = kind === "accept" ? "Accept this quote from " + r.supplier_name + " and raise a purchase order for " + f.money(r.total) + "?" : "Reject this quote?";
            if (!window.confirm(msg)) return;
            FFMS.api.post("/quotations/" + r.id + "/" + kind).then(function () { ctx.toast(kind === "accept" ? "Quote accepted. A purchase order was created." : "Quote rejected.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); });
        };
    }
    var open = function (r) { return r.status === "requested" || r.status === "received"; };

    var quotes = {
        id: "quotations", title: "Quotations", resource: "quotations", endpoint: "/quotations", newLabel: "Add quotation", farmField: true,
        searchPlaceholder: "Search item or supplier…", empty: "No quotations yet.", emptyHelp: "Record the quotes you get for an item so you can compare them side by side.",
        filters: [{ name: "status", all: "All statuses", options: [["requested", "Requested"], ["received", "Received"], ["accepted", "Accepted"], ["rejected", "Rejected"]] }],
        summary: function (rows) { var o = rows.filter(open); return [{ label: "Waiting for a decision", value: o.length, tone: o.length ? "warn" : "" }, { label: "Accepted", value: rows.filter(function (r) { return r.status === "accepted"; }).length, tone: "good" }]; },
        columns: [
            { label: "Item", render: function (r) { return f.sub(r.item_description, r.supplier_name); } },
            { label: "Quantity", render: function (r) { return f.num(r.quantity, 2); } },
            { label: "Unit price", align: "right", render: function (r) { return Number(r.unit_price) > 0 ? f.money(r.unit_price) : "<span class='cell-sub'>Awaiting</span>"; } },
            { label: "Total", align: "right", render: function (r) { return "<strong>" + f.money(r.total) + "</strong>"; } },
            { label: "Valid until", render: function (r) { return f.date(r.valid_until); } },
            { label: "Status", render: function (r) { return f.badge(r.status); } }
        ],
        fields: [
            { name: "supplier_id", label: "Supplier", type: "select", source: src.suppliers, required: true, createOnly: false },
            { name: "item_description", label: "Item", type: "text", required: true, placeholder: "e.g. Compound D fertiliser, 50 kg bags" },
            { name: "quantity", label: "Quantity", type: "number", required: true, min: 0, default: 1 },
            { name: "unit_price", label: "Quoted price per unit", type: "number", min: 0, default: 0, hint: "Leave 0 if you have only requested the quote." },
            { name: "valid_until", label: "Valid until", type: "date" },
            { name: "status", label: "Status", type: "select", options: [["requested", "Requested"], ["received", "Received"]], default: "received" },
            { name: "notes", label: "Notes", type: "textarea" }
        ],
        editWhen: open,
        actions: [
            { label: "Accept", can: "quotations:update", when: function (r) { return open(r) && Number(r.unit_price) > 0; }, run: decide("accept") },
            { label: "Reject", danger: true, can: "quotations:update", when: open, run: decide("reject") }
        ]
    };

    var perf = {
        id: "performance", title: "Supplier performance", resource: "supplier_performance", endpoint: "/supplier-performance", readOnly: true, search: false,
        empty: "No suppliers yet.",
        columns: [
            { label: "Supplier", render: function (r) { return f.sub(r.name, r.category); } },
            { label: "Rating", render: function (r) { return r.rating != null ? f.num(r.rating, 1) + " / 5" : "—"; } },
            { label: "Orders", render: function (r) { return f.num(r.orders, 0); } },
            { label: "Order value", align: "right", render: function (r) { return f.money(r.order_value); } },
            { label: "Delivered", render: function (r) { return f.bar(r.delivery_pct, r.delivery_pct != null && r.delivery_pct < 60 ? "warn" : ""); } },
            { label: "Quotes won", render: function (r) { return r.quotes > 0 ? r.quotes_won + " of " + r.quotes : "<span class='cell-sub'>No quotes</span>"; } }
        ]
    };

    S.mount("secHost", [quotes, perf]);
})();
