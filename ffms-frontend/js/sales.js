/**
 * FFMS Sales & Market — API: /sales-orders, /customers
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var customerStore = {}, orderStore = {};

    document.querySelectorAll(".tab-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var tab = btn.getAttribute("data-tab");
            document.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");
            document.getElementById("tab-orders").style.display    = tab==="orders"    ? "block" : "none";
            document.getElementById("tab-customers").style.display = tab==="customers" ? "block" : "none";
            if (tab === "customers") loadCustomers();
        });
    });

    // ── Orders ─────────────────────────────────────────────────────────────────
    function loadOrders() {
        var status = document.getElementById("orderStatus").value;
        var qs = status ? "?status=" + encodeURIComponent(status) : "";
        FFMS.api.get("/sales-orders" + qs).then(function (orders) {
            orderStore = {};
            (orders||[]).forEach(function (o) { orderStore[o.id] = o; });
            renderOrders(orders||[]);
            if (FFMS.charts) {
                var withTotal = (orders || []).map(function (o) { return { status: o.status, crop_name: o.crop_name || "Unlinked", total: (parseFloat(o.quantity_kg) || 0) * (parseFloat(o.unit_price) || 0) }; });
                FFMS.charts.barFromSums("salesCropChart", withTotal, "crop_name", "total", "Revenue (ZMW)", { plugins: { legend: { display: false } } });
            }
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("ordersBody").innerHTML = "<tr><td colspan='8' class='state-empty'>Failed to load orders.</td></tr>";
        });
    }

    function renderOrders(orders) {
        var body = document.getElementById("ordersBody");
        if (!orders.length) { body.innerHTML = "<tr><td colspan='8' class='state-empty'>No orders found.</td></tr>"; return; }
        var canEdit = p.can("sales_orders", "update");
        body.innerHTML = orders.map(function (o) {
            var total = parseFloat(o.quantity_kg) * parseFloat(o.unit_price);
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editOrder(" + o.id + ")'>Edit</button>";
                if (p.can("sales_orders", "delete")) actions += "<button class='btn-danger' onclick='deleteOrder(" + o.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr><td>"+p.fmtDate(o.order_date)+"</td><td><strong>"+p.escHtml(o.customer_name||"—")+"</strong></td><td>"+p.escHtml(o.crop_name||"—")+"</td><td>"+parseFloat(o.quantity_kg).toLocaleString()+"</td><td>"+parseFloat(o.unit_price).toLocaleString("en-GB",{minimumFractionDigits:2})+"</td><td><strong>"+total.toLocaleString("en-GB",{minimumFractionDigits:2})+"</strong></td><td>"+p.statusBadge(o.status)+"</td>"+actions+"</tr>";
        }).join("");
    }

    document.getElementById("btnAddOrder").addEventListener("click", function () {
        clearOrderForm(); document.getElementById("orderDate").value = new Date().toISOString().split("T")[0]; document.getElementById("orderModalTitle").textContent = "New Sales Order"; populateCustomersDropdown(null);
        document.getElementById("orderHarvestRow").style.display = p.can("harvests", "list") ? "" : "none"; document.getElementById("orderHarvest").value = ""; document.getElementById("orderQtyHint").textContent = "";
        p.openModal("orderModal");
    });

    window.editOrder = function (id) {
        var o = orderStore[id]; if (!o) return;
        document.getElementById("orderId").value         = o.id;
        document.getElementById("orderDate").value       = o.order_date;
        document.getElementById("orderQty").value        = o.quantity_kg;
        document.getElementById("orderPrice").value      = o.unit_price;
        document.getElementById("orderStatusSel").value  = o.status;
        document.getElementById("orderModalTitle").textContent = "Edit Sales Order";
        document.getElementById("orderHarvestRow").style.display = "none"; document.getElementById("orderQtyHint").textContent = "";
        populateCustomersDropdown(o.customer_id);
        p.openModal("orderModal");
    };

    function customerMeta(c) { return [c.type, c.phone, c.location].filter(Boolean).join(" · "); }

    function populateCustomersDropdown(selectedId) {
        var customers = Object.values(customerStore);
        if (customers.length > 0) {
            p.populateSelect("orderCustomer", customers, "id", "name", "Select customer…", customerMeta);
            if (selectedId) document.getElementById("orderCustomer").value = selectedId;
        } else {
            FFMS.api.get("/customers").then(function (c) {
                (c||[]).forEach(function (x) { customerStore[x.id] = x; });
                p.populateSelect("orderCustomer", c||[], "id", "name", "Select customer…", customerMeta);
                if (selectedId) document.getElementById("orderCustomer").value = selectedId;
            }).catch(function () {});
        }
    }

    document.getElementById("orderForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("orderId").value;
        var payload = { customer_id:parseInt(document.getElementById("orderCustomer").value), order_date:document.getElementById("orderDate").value, quantity_kg:parseFloat(document.getElementById("orderQty").value), unit_price:parseFloat(document.getElementById("orderPrice").value), status:document.getElementById("orderStatusSel").value };
        var hv = document.getElementById("orderHarvest").value;
        if (!id && hv) payload.harvest_id = parseInt(hv, 10);
        var req = id ? FFMS.api.put("/sales-orders/"+id, payload) : FFMS.api.post("/sales-orders", payload);
        req.then(function () { p.closeModal("orderModal"); p.showAlert("pageAlert","Order saved.","success"); loadOrders(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
    });

    window.deleteOrder = function (id) {
        p.confirmDelete("this sales order", function () {
            FFMS.api.delete("/sales-orders/"+id).then(function () { p.showAlert("pageAlert","Order deleted.","success"); loadOrders(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
        });
    };

    function clearOrderForm() { ["orderId","orderCustomer","orderDate","orderQty","orderPrice"].forEach(function (i) { document.getElementById(i).value=""; }); document.getElementById("orderStatusSel").value="pending"; }

    // ── Customers ──────────────────────────────────────────────────────────────
    function loadCustomers() {
        FFMS.api.get("/customers").then(function (customers) {
            customerStore = {};
            (customers||[]).forEach(function (c) { customerStore[c.id] = c; });
            renderCustomers(customers||[]);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("customersBody").innerHTML = "<tr><td colspan='7' class='state-empty'>Failed to load customers.</td></tr>";
        });
    }

    function renderCustomers(customers) {
        var body = document.getElementById("customersBody");
        if (!customers.length) { body.innerHTML = "<tr><td colspan='7' class='state-empty'>No customers found.</td></tr>"; return; }
        var canEdit = p.can("customers", "update");
        body.innerHTML = customers.map(function (c) {
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editCustomer(" + c.id + ")'>Edit</button>";
                if (p.can("customers", "delete")) actions += "<button class='btn-danger' onclick='deleteCustomer(" + c.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr><td><strong>"+p.escHtml(c.name)+"</strong></td><td>"+p.escHtml(c.phone||"—")+"</td><td>"+p.escHtml(c.location||"—")+"</td><td><span class='badge badge-blue'>"+p.escHtml(c.type)+"</span></td><td>"+(c.total_orders||0)+"</td><td>"+p.fmtCurrency(c.total_spent||0)+"</td>"+actions+"</tr>";
        }).join("");
    }

    document.getElementById("btnAddCustomer").addEventListener("click", function () { clearCustForm(); document.getElementById("custModalTitle").textContent="Add Customer"; p.openModal("customerModal"); });

    window.editCustomer = function (id) {
        var c = customerStore[id]; if (!c) return;
        document.getElementById("custId").value       = c.id;
        document.getElementById("custName").value     = c.name;
        document.getElementById("custPhone").value    = c.phone||"";
        document.getElementById("custLocation").value = c.location||"";
        document.getElementById("custType").value     = c.type||"individual";
        document.getElementById("custModalTitle").textContent = "Edit Customer";
        p.openModal("customerModal");
    };

    document.getElementById("customerForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("custId").value;
        var payload = { name:document.getElementById("custName").value.trim(), phone:document.getElementById("custPhone").value.trim()||null, location:document.getElementById("custLocation").value.trim()||null, type:document.getElementById("custType").value };
        var req = id ? FFMS.api.put("/customers/"+id, payload) : FFMS.api.post("/customers", payload);
        req.then(function () { p.closeModal("customerModal"); p.showAlert("pageAlert","Customer saved.","success"); loadCustomers(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
    });

    window.deleteCustomer = function (id) {
        p.confirmDelete("this customer", function () {
            FFMS.api.delete("/customers/"+id).then(function () { p.showAlert("pageAlert","Customer deleted.","success"); loadCustomers(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
        });
    };

    function clearCustForm() { ["custId","custName","custPhone","custLocation"].forEach(function (i) { document.getElementById(i).value=""; }); document.getElementById("custType").value="individual"; }

    document.getElementById("orderStatus").addEventListener("change", loadOrders);
    document.querySelectorAll("[data-close]").forEach(function (btn) { btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); }); });

    loadOrders();
    loadCustomers();

    // ── Selling from a harvest: only what is left can be sold ──────────────────
    var harvestLeft = {};
    function loadHarvestsForSale() {
        if (!p.can("harvests", "list")) { document.getElementById("orderHarvestRow").style.display = "none"; return; }
        FFMS.api.get("/harvests").then(function (list) {
            var sel = document.getElementById("orderHarvest");
            sel.innerHTML = "<option value=''>Not linked to a harvest</option>";
            (list || []).filter(function (h) { return parseFloat(h.available_kg) > 0; }).forEach(function (h) {
                harvestLeft[h.id] = parseFloat(h.available_kg);
                var o = document.createElement("option");
                o.value = h.id;
                o.textContent = h.crop_name + " — " + p.fmtDate(h.harvest_date) + " — " + Math.round(h.available_kg).toLocaleString() + " kg left";
                o.setAttribute("data-meta", (h.field_name || "") + (parseFloat(h.in_store_kg) > 0 ? " · " + Math.round(h.in_store_kg).toLocaleString() + " kg in " + (h.store_name || "store") : ""));
                sel.appendChild(o);
            });
        }).catch(function () {});
    }
    function qtyHint() {
        var hv = document.getElementById("orderHarvest").value, q = parseFloat(document.getElementById("orderQty").value) || 0, el = document.getElementById("orderQtyHint");
        if (!hv || harvestLeft[hv] == null) { el.textContent = ""; el.style.color = ""; return; }
        el.textContent = Math.round(harvestLeft[hv]).toLocaleString() + " kg of this harvest is left to sell" + (q > harvestLeft[hv] ? " — this is more than that" : "");
        el.style.color = q > harvestLeft[hv] ? "var(--danger)" : "";
    }
    document.getElementById("orderHarvest").addEventListener("change", qtyHint);
    document.getElementById("orderQty").addEventListener("input", qtyHint);
    document.getElementById("orderForm").addEventListener("submit", function () { setTimeout(loadHarvestsForSale, 1200); });
    loadHarvestsForSale();
})();
