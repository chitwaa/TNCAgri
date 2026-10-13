/**
 * FFMS Finance Page
 * API: /finance/transactions, /finance/summary
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var txStore = {};

    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("txFarmId", farms || [], "id", "name", "Select farm…");
        }).catch(function () {});
    }

    function buildQS() {
        var parts  = [];
        var search = document.getElementById("txSearch").value.trim();
        var type   = document.getElementById("txType").value;
        var from   = document.getElementById("txFrom").value;
        var to     = document.getElementById("txTo").value;
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        if (search) parts.push("search=" + encodeURIComponent(search));
        if (type)   parts.push("type="   + encodeURIComponent(type));
        if (from)   parts.push("from="   + encodeURIComponent(from));
        if (to)     parts.push("to="     + encodeURIComponent(to));
        if (farmId) parts.push("farm_id="+ encodeURIComponent(farmId));
        return parts.length ? "?" + parts.join("&") : "";
    }

    function loadSummary() {
        var parts  = [];
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        var from   = document.getElementById("txFrom").value;
        var to     = document.getElementById("txTo").value;
        if (farmId) parts.push("farm_id=" + encodeURIComponent(farmId));
        if (from)   parts.push("from="    + encodeURIComponent(from));
        if (to)     parts.push("to="      + encodeURIComponent(to));
        var qs = parts.length ? "?" + parts.join("&") : "";

        FFMS.api.get("/finance/summary" + qs).then(function (s) {
            document.getElementById("sumIncome").textContent  = p.fmtCurrency(s.total_income);
            document.getElementById("sumExpense").textContent = p.fmtCurrency(s.total_expense);
            document.getElementById("sumProfit").textContent  = p.fmtCurrency(s.net_profit);
            document.getElementById("sumMargin").textContent  = (s.profit_margin_pct || 0) + "%";
            document.getElementById("sumProfit").style.color  = (s.net_profit || 0) >= 0 ? "" : "#b71c1c";
            document.getElementById("sumCostHa").textContent = s.cost_per_hectare != null ? p.fmtCurrency(s.cost_per_hectare) : "—";
            document.getElementById("sumCostKg").textContent = s.cost_per_kg != null ? p.fmtCurrency(s.cost_per_kg) : "—";
            document.getElementById("sumRoi").textContent    = s.roi_pct != null ? s.roi_pct + "%" : "—";
        }).catch(function () {});
    }

    function loadTransactions() {
        FFMS.api.get("/finance/transactions" + buildQS()).then(function (txs) {
            txStore = {};
            (txs || []).forEach(function (t) { txStore[t.id] = t; });
            renderTransactions(txs || []);
            if (FFMS.charts) {
                var byMonth = {};
                (txs || []).forEach(function (t) {
                    var m = String(t.date || "").slice(0, 7);
                    if (!m) return;
                    byMonth[m] = byMonth[m] || { income: 0, expense: 0 };
                    byMonth[m][t.type === "income" ? "income" : "expense"] += parseFloat(t.amount) || 0;
                });
                var months = Object.keys(byMonth).sort().slice(-12);
                var names = months.map(function (m) { return new Date(m + "-01T00:00:00").toLocaleDateString("en-GB", { month: "short", year: "2-digit" }); });
                FFMS.charts.bar("financeMonthChart", names, [
                    FFMS.charts.dataset("Income", months.map(function (m) { return byMonth[m].income; }), "#3d6f55"),
                    FFMS.charts.dataset("Expenses", months.map(function (m) { return byMonth[m].expense; }), "#c65a1e")
                ], { plugins: { legend: { display: false } } });
            }
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("txBody").innerHTML =
                "<tr><td colspan='8' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderTransactions(txs) {
        var body = document.getElementById("txBody");
        if (!txs.length) {
            body.innerHTML = "<tr><td colspan='8' class='state-empty'>No transactions found.</td></tr>";
            return;
        }
        var canEdit = p.can("finance_transactions", "update");
        body.innerHTML = txs.map(function (t) {
            var typeBadge = t.type === "income"
                ? "<span class='badge badge-green'>Income</span>"
                : "<span class='badge badge-red'>Expense</span>";
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editTx(" + t.id + ")'>Edit</button>";
                if (p.can("finance_transactions", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteTx(" + t.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td>" + p.fmtDate(t.date) + "</td>" +
                "<td>" + typeBadge + "</td>" +
                "<td>" + p.escHtml(t.category) + "</td>" +
                "<td>" + p.escHtml(t.description || "—") + "</td>" +
                "<td style='font-weight:600;'>" + parseFloat(t.amount).toLocaleString("en-GB", {minimumFractionDigits:2}) + "</td>" +
                "<td>" + p.escHtml(t.currency || "ZMW") + "</td>" +
                "<td>" + p.escHtml(t.farm_name || "—") + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    // Cost type: a list people can add to (Other + a new name)
    var costSel = document.getElementById("txCostType");
    FFMS.lists.ready().then(function () { FFMS.lists.setup(costSel, "cost_type", { empty: "Not classified" }); });
    // Only spending has a cost type: the box is shown for an expense and hidden (and sent empty) for income
    var typeSel = document.getElementById("txTypeSel");
    function applyType() { costSel.closest(".form-group").hidden = typeSel.value !== "expense"; }
    typeSel.addEventListener("change", applyType);

    document.getElementById("btnAddTx").addEventListener("click", function () {
        clearForm();
        document.getElementById("txModalTitle").textContent = "Add Transaction";
        applyType();
        document.getElementById("txDate").value = new Date().toISOString().split("T")[0];
        p.openModal("txModal");
    });

    window.editTx = function (id) {
        var t = txStore[id]; if (!t) return;
        document.getElementById("txId").value       = t.id;
        document.getElementById("txFarmId").value   = t.farm_id;
        document.getElementById("txTypeSel").value  = t.type;
        document.getElementById("txCategory").value = t.category;
        FFMS.lists.set(costSel, t.cost_type || "");
        applyType();
        document.getElementById("txAmount").value   = t.amount;
        document.getElementById("txDate").value     = t.date;
        document.getElementById("txCurrency").value = t.currency || "ZMW";
        document.getElementById("txDesc").value     = t.description || "";
        document.getElementById("txModalTitle").textContent = "Edit Transaction";
        p.openModal("txModal");
    };

    document.getElementById("txForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("txId").value;
        var expense = document.getElementById("txTypeSel").value === "expense";
        var problem = expense ? FFMS.lists.problem(costSel) : null;
        if (problem) { p.showAlert("pageAlert", problem, "error"); return; }
        var payload = {
            farm_id:     parseInt(document.getElementById("txFarmId").value),
            type:        document.getElementById("txTypeSel").value,
            category:    document.getElementById("txCategory").value.trim(),
            cost_type:   null,
            amount:      parseFloat(document.getElementById("txAmount").value),
            date:        document.getElementById("txDate").value,
            currency:    document.getElementById("txCurrency").value.trim() || "ZMW",
            description: document.getElementById("txDesc").value.trim() || null
        };
        if (expense) Object.assign(payload, FFMS.lists.values(costSel, "cost_type"));
        var req = id ? FFMS.api.put("/finance/transactions/" + id, payload) : FFMS.api.post("/finance/transactions", payload);
        req.then(function () {
            if (payload.cost_type_other) FFMS.lists.refresh();
            p.closeModal("txModal");
            p.showAlert("pageAlert", "Transaction saved.", "success");
            loadTransactions();
            loadSummary();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteTx = function (id) {
        p.confirmDelete("this transaction", function () {
            FFMS.api.delete("/finance/transactions/" + id).then(function () {
                p.showAlert("pageAlert", "Transaction deleted.", "success");
                loadTransactions();
                loadSummary();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearForm() {
        ["txId","txFarmId","txCategory","txAmount","txDate","txDesc"].forEach(function (i) { document.getElementById(i).value = ""; });
        FFMS.lists.set(costSel, "");
        document.getElementById("txTypeSel").value  = "income";
        document.getElementById("txCurrency").value = "ZMW";
    }

    document.getElementById("btnLoadTx").addEventListener("click", function () { loadTransactions(); loadSummary(); });
    document.getElementById("txSearch").addEventListener("input", loadTransactions);
    document.getElementById("txType").addEventListener("change", loadTransactions);

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFarms();
    loadSummary();
    loadTransactions();
})();
