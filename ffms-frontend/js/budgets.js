/**
 * FFMS Budgets and loans. Budgets are checked against real finance transactions in the same period,
 * so "actual" is never typed in. Loans use simple interest (principal x rate x years).
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt;

    function sum(rows, key) { return rows.reduce(function (t, r) { return t + Number(r[key] || 0); }, 0); }
    function tone(r) { return r.state === "Over budget" ? "bad" : (r.state === "Close to limit" ? "warn" : ""); }

    var budgets = {
        id: "budgets", title: "Budgets", resource: "budgets", endpoint: "/budgets", newLabel: "New budget", farmField: true,
        searchPlaceholder: "Search budgets…", empty: "No budgets yet.", emptyHelp: "Set what you plan to spend (or earn) for a period. Actual figures come from your Finance transactions.",
        filters: [{ name: "type", all: "Spending and income", options: [["expense", "Spending"], ["income", "Income"]] }],
        summary: function (rows) {
            var ex = rows.filter(function (r) { return r.type === "expense"; }), over = ex.filter(function (r) { return r.state === "Over budget"; });
            return [
                { label: "Planned spending", value: f.money(sum(ex, "amount")) },
                { label: "Spent so far", value: f.money(sum(ex, "actual")) },
                { label: "Over budget", value: over.length, tone: over.length ? "bad" : "good" }
            ];
        },
        columns: [
            { label: "Budget", render: function (r) { return f.sub(r.name, (r.category || "All " + r.type) + " · " + r.type); } },
            { label: "Period", render: function (r) { return f.date(r.period_start) + " – " + f.date(r.period_end); } },
            { label: "Budget", align: "right", render: function (r) { return f.money(r.amount); } },
            { label: "Actual", align: "right", render: function (r) { return f.money(r.actual); } },
            { label: "Used", render: function (r) { return f.bar(r.pct_used, tone(r)); } },
            { label: "State", render: function (r) { return f.badge(r.state); } }
        ],
        fields: [
            { name: "name", label: "Name", type: "text", required: true, placeholder: "e.g. Fuel, dry season", wide: true },
            { name: "type", label: "Type", type: "select", options: [["expense", "Spending limit"], ["income", "Income target"]], default: "expense", required: true },
            { name: "category", label: "Category", type: "text", hint: "Match a finance category or cost type (e.g. fuel). Blank means everything." },
            { name: "period_start", label: "From", type: "date", required: true },
            { name: "period_end", label: "To", type: "date", required: true },
            { name: "amount", label: "Amount", type: "number", required: true, min: 0 },
            { name: "notes", label: "Notes", type: "textarea" }
        ]
    };

    var loans = {
        id: "loans", title: "Loans", resource: "loans", endpoint: "/loans", newLabel: "New loan", farmField: true,
        searchPlaceholder: "Search lender or purpose…", empty: "No loans recorded.", emptyHelp: "Record a loan to track what is still owed.",
        filters: [{ name: "status", all: "All statuses", options: [["active", "Active"], ["paid_off", "Paid off"], ["defaulted", "Defaulted"]] }],
        summary: function (rows) {
            var act = rows.filter(function (r) { return r.status === "active"; });
            return [{ label: "Borrowed", value: f.money(sum(rows, "principal")) }, { label: "Still owed", value: f.money(sum(act, "outstanding")), tone: act.length ? "warn" : "good" }, { label: "Active loans", value: act.length }];
        },
        columns: [
            { label: "Loan", render: function (r) { return f.sub(r.lender, r.purpose); } },
            { label: "Principal", align: "right", render: function (r) { return f.money(r.principal); } },
            { label: "Terms", render: function (r) { return f.num(r.interest_rate_pct, 2) + "% · " + r.term_months + " mo"; } },
            { label: "Total due", align: "right", render: function (r) { return f.money(r.total_due); } },
            { label: "Repaid", render: function (r) { return f.bar(Number(r.total_due) > 0 ? Number(r.repaid) / Number(r.total_due) * 100 : 0); } },
            { label: "Outstanding", align: "right", render: function (r) { return "<strong>" + f.money(r.outstanding) + "</strong>"; } },
            { label: "Ends", render: function (r) { return f.date(r.end_date); } },
            { label: "Status", render: function (r) { return f.badge(r.status); } }
        ],
        fields: [
            { name: "lender", label: "Lender", type: "text", required: true },
            { name: "purpose", label: "Purpose", type: "text", placeholder: "e.g. Tractor purchase" },
            { name: "principal", label: "Amount borrowed", type: "number", required: true, min: 0 },
            { name: "interest_rate_pct", label: "Interest per year (%)", type: "number", min: 0, default: 0, hint: "Simple interest" },
            { name: "term_months", label: "Term (months)", type: "number", step: "1", min: 1, required: true, default: 12 },
            { name: "start_date", label: "Start date", type: "date", required: true },
            { name: "status", label: "Status", type: "select", options: [["active", "Active"], ["paid_off", "Paid off"], ["defaulted", "Defaulted"]], default: "active", editOnly: true }
        ],
        actions: [{
            label: "Record repayment", can: "loan_repayments:create", when: function (r) { return r.status === "active"; },
            run: function (r, ctx) {
                ctx.openForm({
                    title: "Repayment on " + r.lender, hint: "Still owed: " + f.money(r.outstanding),
                    fields: [
                        { name: "amount", label: "Amount paid", type: "number", required: true, min: 0 },
                        { name: "paid_date", label: "Date paid", type: "date", required: true, default: S.today },
                        { name: "notes", label: "Notes", type: "text", wide: true }
                    ],
                    submitLabel: "Record repayment",
                    onSubmit: function (v) { v.loan_id = r.id; return FFMS.api.post("/loan-repayments", v).then(function () { ctx.toast("Repayment recorded.", "success"); return ctx.reload(); }); }
                });
            }
        }]
    };

    var repayments = {
        id: "repayments", title: "Repayments", resource: "loan_repayments", endpoint: "/loan-repayments", noAdd: true, noEdit: true, searchPlaceholder: "Search by lender…",
        empty: "No repayments recorded yet.", deleteLabel: function () { return "this repayment"; },
        summary: function (rows) { return [{ label: "Repaid in total", value: f.money(sum(rows, "amount")), tone: "good" }]; },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.paid_date); } },
            { label: "Loan", render: function (r) { return "<strong>" + FFMS.page.escHtml(r.lender) + "</strong>"; } },
            { label: "Amount", align: "right", render: function (r) { return f.money(r.amount); } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } }
        ]
    };

    S.mount("secHost", [budgets, loans, repayments]);
})();
