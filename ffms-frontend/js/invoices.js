/**
 * FFMS Invoices — invoices and the payments recorded against them.
 * Money pages are limited to owners, accountants and administrators by the RBAC matrix.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;

    function sum(rows, key) { return rows.reduce(function (t, r) { return t + Number(r[key] || 0); }, 0); }
    function live(rows) { return rows.filter(function (r) { return r.status !== "void" && r.status !== "draft"; }); }

    function printInvoice(r) {
        var w = window.open("", "_blank");
        if (!w) { S.toast("Allow pop-ups to print the invoice.", "warning"); return; }
        var e = p.escHtml;
        w.document.write("<!DOCTYPE html><html><head><title>" + e(r.invoice_number) + "</title><style>body{font-family:Inter,Arial,sans-serif;color:#15201a;max-width:640px;margin:40px auto;padding:0 24px}" +
            "h1{font-size:28px;margin:0 0 4px}.m{color:#6b766e}table{width:100%;border-collapse:collapse;margin-top:28px}td{padding:12px 0;border-bottom:1px solid #e6e9e3}td:last-child{text-align:right}.t td{font-weight:700;border-bottom:0}</style></head><body>" +
            "<h1>Invoice " + e(r.invoice_number) + "</h1><div class='m'>" + e(r.farm_name) + "</div>" +
            "<p><strong>Billed to</strong><br>" + e(r.customer_name || "—") + "</p>" +
            "<p class='m'>Issued " + e(f.date(r.issue_date)) + (r.due_date ? " · Due " + e(f.date(r.due_date)) : "") + "</p>" +
            "<table><tr><td>Invoice total</td><td>" + e(f.money(r.amount)) + "</td></tr><tr><td>Paid so far</td><td>" + e(f.money(r.paid)) + "</td></tr><tr class='t'><td>Balance due</td><td>" + e(f.money(r.balance)) + "</td></tr></table>" +
            (r.notes ? "<p class='m'>" + e(r.notes) + "</p>" : "") + "<script>window.onload=function(){window.print()}<\/script></body></html>");
        w.document.close();
    }

    var invoices = {
        id: "invoices", title: "Invoices", resource: "invoices", endpoint: "/invoices", newLabel: "New invoice", farmField: true,
        searchPlaceholder: "Search invoice number or customer…", empty: "No invoices yet.", emptyHelp: "Create one when you sell produce, then record payments as they come in.",
        filters: [{ name: "status", all: "All statuses", options: [["draft", "Draft"], ["sent", "Sent"], ["partial", "Part-paid"], ["paid", "Paid"], ["void", "Void"]] }],
        summary: function (rows) {
            var l = live(rows), over = rows.filter(function (r) { return r.display_status === "overdue"; });
            return [
                { label: "Invoiced", value: f.money(sum(l, "amount")) },
                { label: "Collected", value: f.money(sum(l, "paid")), tone: "good" },
                { label: "Outstanding", value: f.money(sum(l, "balance")) },
                { label: "Overdue", value: f.money(sum(over, "balance")) + (over.length ? " · " + over.length : ""), tone: over.length ? "bad" : "" }
            ];
        },
        columns: [
            { label: "Invoice", render: function (r) { return f.sub(r.invoice_number, r.customer_name || "No customer"); } },
            { label: "Issued", render: function (r) { return f.date(r.issue_date); } },
            { label: "Due", render: function (r) { return f.date(r.due_date); } },
            { label: "Amount", align: "right", render: function (r) { return f.money(r.amount); } },
            { label: "Paid", align: "right", render: function (r) { return f.money(r.paid); } },
            { label: "Balance", align: "right", render: function (r) { return "<strong>" + f.money(r.balance) + "</strong>"; } },
            { label: "Status", render: function (r) { return f.badge(r.display_status); } }
        ],
        fields: [
            { name: "customer_id", label: "Customer", type: "select", source: src.customers, empty: "No customer" },
            { name: "sales_order_id", label: "For sale", type: "select", source: src.orders, empty: "Not linked to a sale", hint: "Optional" },
            { name: "invoice_number", label: "Invoice number", type: "text", placeholder: "Leave blank to number automatically" },
            { name: "amount", label: "Amount", type: "number", required: true, min: 0 },
            { name: "issue_date", label: "Issue date", type: "date", required: true, default: S.today },
            { name: "due_date", label: "Due date", type: "date" },
            { name: "status", label: "Status", type: "select", options: [["draft", "Draft"], ["sent", "Sent"]], default: "sent", hint: "Paid and part-paid follow from the payments you record." },
            { name: "notes", label: "Notes", type: "textarea" }
        ],
        editWhen: function (r) { return r.status !== "void"; },
        deleteLabel: function (r) { return "invoice " + r.invoice_number + " and its payments"; },
        actions: [
            {
                label: "Record payment", can: "invoice_payments:create",
                when: function (r) { return ["paid", "void", "draft"].indexOf(r.display_status) === -1; },
                run: function (r, ctx) {
                    ctx.openForm({
                        title: "Payment for " + r.invoice_number, hint: "Balance owed: " + f.money(r.balance),
                        fields: [
                            { name: "amount", label: "Amount received", type: "number", required: true, min: 0, default: r.balance },
                            { name: "paid_date", label: "Date received", type: "date", required: true, default: S.today },
                            { name: "method", label: "Method", type: "select", options: [["cash", "Cash"], ["mobile_money", "Mobile money"], ["bank", "Bank transfer"], ["cheque", "Cheque"], ["other", "Other"]], default: "cash" },
                            { name: "reference", label: "Reference", type: "text", placeholder: "Receipt or transaction number" }
                        ],
                        submitLabel: "Record payment",
                        onSubmit: function (v) { v.invoice_id = r.id; return FFMS.api.post("/invoice-payments", v).then(function () { ctx.toast("Payment recorded.", "success"); return ctx.reload(); }); }
                    });
                }
            },
            { label: "Print", run: function (r) { printInvoice(r); } },
            {
                label: "Void", danger: true, can: "invoices:update", when: function (r) { return r.status !== "void" && !(Number(r.paid) > 0); },
                run: function (r, ctx) { if (window.confirm("Void invoice " + r.invoice_number + "? It stops counting as money owed.")) FFMS.api.put("/invoices/" + r.id, { status: "void" }).then(function () { ctx.toast("Invoice voided.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); }
            }
        ]
    };

    var payments = {
        id: "payments", title: "Payments received", resource: "invoice_payments", endpoint: "/invoice-payments", noAdd: true, noEdit: true, searchPlaceholder: "Search by invoice…",
        empty: "No payments recorded yet.", deleteLabel: function (r) { return "this payment on " + r.invoice_number; },
        summary: function (rows) { return [{ label: "Received", value: f.money(sum(rows, "amount")), tone: "good" }, { label: "Payments", value: rows.length }]; },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.paid_date); } },
            { label: "Invoice", render: function (r) { return "<strong>" + p.escHtml(r.invoice_number) + "</strong>"; } },
            { label: "Amount", align: "right", render: function (r) { return f.money(r.amount); } },
            { label: "Method", render: function (r) { return f.badge(r.method); } },
            { label: "Reference", render: function (r) { return f.txt(r.reference); } }
        ]
    };

    S.mount("secHost", [invoices, payments]);
})();
