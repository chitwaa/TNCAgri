/**
 * FFMS Suppliers & Procurement — API: /suppliers, /purchase-orders
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var supplierStore = {}, poStore = {};

    document.querySelectorAll(".tab-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var tab = btn.getAttribute("data-tab");
            document.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");
            document.getElementById("tab-suppliers").style.display = tab==="suppliers" ? "block" : "none";
            document.getElementById("tab-orders").style.display    = tab==="orders"    ? "block" : "none";
            if (tab === "orders") loadPurchaseOrders();
        });
    });

    function loadSuppliers() {
        FFMS.api.get("/suppliers").then(function (suppliers) {
            supplierStore = {};
            (suppliers||[]).forEach(function (s) { supplierStore[s.id] = s; });
            populateSuppliersDropdown(suppliers||[]);
            renderSuppliers(suppliers||[]);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("suppliersBody").innerHTML = "<tr><td colspan='5' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderSuppliers(suppliers) {
        var body = document.getElementById("suppliersBody");
        if (!suppliers.length) { body.innerHTML = "<tr><td colspan='5' class='state-empty'>No suppliers found.</td></tr>"; return; }
        var canEdit = p.can("suppliers", "update");
        body.innerHTML = suppliers.map(function (s) {
            var stars = s.rating ? "<span style='display:inline-flex;align-items:center;gap:5px'>" + FFMS.icon("star", 14) + parseFloat(s.rating).toFixed(1) + "</span>" : "—";
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editSupplier(" + s.id + ")'>Edit</button>";
                if (p.can("suppliers", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteSupplier(" + s.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr><td><strong>" + p.escHtml(s.name) + "</strong></td><td>" + p.escHtml(s.phone||"—") + "</td><td>" + p.escHtml(s.category||"—") + "</td><td>" + stars + "</td>" + actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddSupplier").addEventListener("click", function () {
        clearSupplierForm(); document.getElementById("suppModalTitle").textContent = "Add Supplier"; p.openModal("supplierModal");
    });

    window.editSupplier = function (id) {
        var s = supplierStore[id]; if (!s) return;
        document.getElementById("suppId").value       = s.id;
        document.getElementById("suppName").value     = s.name;
        document.getElementById("suppPhone").value    = s.phone||"";
        document.getElementById("suppCategory").value = s.category||"";
        document.getElementById("suppRating").value   = s.rating||"";
        document.getElementById("suppModalTitle").textContent = "Edit Supplier";
        p.openModal("supplierModal");
    };

    document.getElementById("supplierForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("suppId").value;
        var payload = { name:document.getElementById("suppName").value.trim(), phone:document.getElementById("suppPhone").value.trim()||null, category:document.getElementById("suppCategory").value.trim()||null, rating:parseFloat(document.getElementById("suppRating").value)||null };
        var req = id ? FFMS.api.put("/suppliers/"+id, payload) : FFMS.api.post("/suppliers", payload);
        req.then(function () { p.closeModal("supplierModal"); p.showAlert("pageAlert","Supplier saved.","success"); loadSuppliers(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
    });

    window.deleteSupplier = function (id) {
        p.confirmDelete("this supplier", function () {
            FFMS.api.delete("/suppliers/"+id).then(function () { p.showAlert("pageAlert","Supplier deleted.","success"); loadSuppliers(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
        });
    };

    function clearSupplierForm() { ["suppId","suppName","suppPhone","suppCategory","suppRating"].forEach(function (i) { document.getElementById(i).value=""; }); }

    function populateSuppliersDropdown(suppliers) { p.populateSelect("poSupplierId", suppliers, "id", "name", "Select supplier…"); }

    function loadPurchaseOrders() {
        FFMS.api.get("/purchase-orders").then(function (orders) {
            poStore = {};
            (orders||[]).forEach(function (o) { poStore[o.id] = o; });
            renderPurchaseOrders(orders||[]);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("poBody").innerHTML = "<tr><td colspan='8' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderPurchaseOrders(orders) {
        var body = document.getElementById("poBody");
        if (!orders.length) { body.innerHTML = "<tr><td colspan='8' class='state-empty'>No purchase orders found.</td></tr>"; return; }
        var canEdit = p.can("purchase_orders", "update");
        body.innerHTML = orders.map(function (o) {
            var total = parseFloat(o.total||0) || (parseFloat(o.quantity)*parseFloat(o.unit_cost));
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editPO(" + o.id + ")'>Edit</button>";
                if (p.can("purchase_orders", "delete")) actions += "<button class='btn-danger' onclick='deletePO(" + o.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr><td>"+p.fmtDate(o.order_date)+"</td><td>"+p.escHtml(o.supplier_name||"Supplier #"+o.supplier_id)+"</td><td>"+p.escHtml(o.item_description)+"</td><td>"+parseFloat(o.quantity).toLocaleString()+"</td><td>"+parseFloat(o.unit_cost).toLocaleString("en-GB",{minimumFractionDigits:2})+"</td><td><strong>"+total.toLocaleString("en-GB",{minimumFractionDigits:2})+"</strong></td><td>"+p.statusBadge(o.status)+"</td>"+actions+"</tr>";
        }).join("");
    }

    document.getElementById("btnAddPO").addEventListener("click", function () {
        clearPOForm(); document.getElementById("poDate").value = new Date().toISOString().split("T")[0]; document.getElementById("poModalTitle").textContent="New Purchase Order"; p.openModal("poModal");
    });

    window.editPO = function (id) {
        var o = poStore[id]; if (!o) return;
        document.getElementById("poId").value         = o.id;
        document.getElementById("poSupplierId").value = o.supplier_id;
        document.getElementById("poDate").value       = o.order_date;
        document.getElementById("poItem").value       = o.item_description;
        document.getElementById("poQty").value        = o.quantity;
        document.getElementById("poCost").value       = o.unit_cost;
        document.getElementById("poStatus").value     = o.status;
        document.getElementById("poModalTitle").textContent = "Edit Purchase Order";
        p.openModal("poModal");
    };

    document.getElementById("poForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("poId").value;
        var payload = { supplier_id:parseInt(document.getElementById("poSupplierId").value), order_date:document.getElementById("poDate").value, item_description:document.getElementById("poItem").value.trim(), quantity:parseFloat(document.getElementById("poQty").value), unit_cost:parseFloat(document.getElementById("poCost").value), status:document.getElementById("poStatus").value };
        var req = id ? FFMS.api.put("/purchase-orders/"+id, payload) : FFMS.api.post("/purchase-orders", payload);
        req.then(function () { p.closeModal("poModal"); p.showAlert("pageAlert","Order saved.","success"); loadPurchaseOrders(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
    });

    window.deletePO = function (id) {
        p.confirmDelete("this purchase order", function () {
            FFMS.api.delete("/purchase-orders/"+id).then(function () { p.showAlert("pageAlert","Order deleted.","success"); loadPurchaseOrders(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
        });
    };

    function clearPOForm() { ["poId","poSupplierId","poDate","poItem","poQty","poCost"].forEach(function (i) { document.getElementById(i).value=""; }); document.getElementById("poStatus").value="pending"; }

    document.querySelectorAll("[data-close]").forEach(function (btn) { btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); }); });

    loadSuppliers();
})();
