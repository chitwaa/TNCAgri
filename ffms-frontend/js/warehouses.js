/**
 * FFMS Warehouses Page
 * API: /warehouses, /warehouses/{id}/stock, /harvests
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allWarehouses = [], whStore = {};
    var selectedWhId = null, selectedWhName = "";

    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("whFarmId", farms || [], "id", "name", "Select farm…");
        }).catch(function () {});
    }

    function loadHarvestsDropdown() {
        FFMS.api.get("/harvests").then(function (harvests) {
            var sel = document.getElementById("stockHarvestId");
            sel.innerHTML = "<option value=''>Select harvest…</option>";
            (harvests || []).forEach(function (h) {
                var opt = document.createElement("option");
                opt.value = h.id;
                opt.textContent = (h.crop_name || "Crop #" + h.crop_id) + " — " + p.fmtDate(h.harvest_date) + " (" + parseFloat(h.quantity_kg).toLocaleString() + " kg)";
                sel.appendChild(opt);
            });
        }).catch(function () {});
    }

    function loadWarehouses() {
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        var qs = farmId ? "?farm_id=" + farmId : "";
        FFMS.api.get("/warehouses" + qs).then(function (whs) {
            allWarehouses = whs || [];
            whStore = {};
            allWarehouses.forEach(function (w) { whStore[w.id] = w; });
            renderWarehouses(allWarehouses);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("whBody").innerHTML =
                "<tr><td colspan='5' class='state-empty'>Failed to load warehouses.</td></tr>";
        });
    }

    function renderWarehouses(whs) {
        var body = document.getElementById("whBody");
        if (!whs.length) {
            body.innerHTML = "<tr><td colspan='5' class='state-empty'>No warehouses found.</td></tr>";
            return;
        }
        var canEdit = p.can("warehouses", "update");
        body.innerHTML = whs.map(function (w) {
            var actions = "<td class='actions'><button class='btn-secondary' onclick='viewStock(" + w.id + ")'>View Stock</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editWh(" + w.id + ")'>Edit</button>";
                if (p.can("warehouses", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteWh(" + w.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + p.escHtml(w.name) + "</strong></td>" +
                "<td>" + p.escHtml(w.farm_name || "—") + "</td>" +
                "<td>" + (w.capacity_kg ? parseFloat(w.capacity_kg).toLocaleString() : "—") + "</td>" +
                "<td><span class='badge badge-blue'>" + p.escHtml(w.type) + "</span></td>" +
                actions + "</tr>";
        }).join("");
    }

    window.viewStock = function (whId) {
        var w = whStore[whId] || {};
        selectedWhId   = whId;
        selectedWhName = w.name || ("Warehouse #" + whId);
        document.getElementById("stockSection").style.display = "block";
        document.getElementById("stockHeading").textContent = "Stock — " + selectedWhName;
        document.getElementById("stockWhId").value = whId;
        FFMS.api.get("/warehouses/" + whId + "/stock").then(function (stock) {
            renderStock(stock || []);
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };

    function renderStock(stock) {
        var body = document.getElementById("stockBody");
        if (!stock.length) {
            body.innerHTML = "<tr><td colspan='6' class='state-empty'>No stock entries for this warehouse.</td></tr>";
            return;
        }
        body.innerHTML = stock.map(function (s) {
            return "<tr>" +
                "<td>Harvest #" + s.harvest_id + "</td>" +
                "<td>" + parseFloat(s.quantity_kg).toLocaleString() + "</td>" +
                "<td>" + p.fmtDate(s.date_in) + "</td>" +
                "<td>" + p.fmtDate(s.date_out) + "</td>" +
                "<td>" + (parseFloat(s.spoilage_kg) || 0).toLocaleString() + "</td>" +
                "<td class='actions'><button class='btn-danger' onclick='deleteStock(" + s.id + ")'>Remove</button></td>" +
                "</tr>";
        }).join("");
    }

    // ── Warehouse CRUD ────────────────────────────────────────────────────────
    document.getElementById("btnAddWh").addEventListener("click", function () {
        clearWhForm();
        document.getElementById("whModalTitle").textContent = "Add Warehouse";
        p.openModal("whModal");
    });

    window.editWh = function (id) {
        var w = whStore[id]; if (!w) return;
        document.getElementById("whId").value       = w.id;
        document.getElementById("whFarmId").value   = w.farm_id;
        document.getElementById("whName").value     = w.name;
        document.getElementById("whCapacity").value = w.capacity_kg || "";
        document.getElementById("whType").value     = w.type;
        document.getElementById("whModalTitle").textContent = "Edit Warehouse";
        p.openModal("whModal");
    };

    document.getElementById("whForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("whId").value;
        var payload = {
            farm_id:     parseInt(document.getElementById("whFarmId").value),
            name:        document.getElementById("whName").value.trim(),
            capacity_kg: parseFloat(document.getElementById("whCapacity").value) || null,
            type:        document.getElementById("whType").value
        };
        var req = id ? FFMS.api.put("/warehouses/" + id, payload) : FFMS.api.post("/warehouses", payload);
        req.then(function () {
            p.closeModal("whModal");
            p.showAlert("pageAlert", "Warehouse saved.", "success");
            loadWarehouses();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteWh = function (id) {
        p.confirmDelete("this warehouse", function () {
            FFMS.api.delete("/warehouses/" + id).then(function () {
                p.showAlert("pageAlert", "Warehouse deleted.", "success");
                document.getElementById("stockSection").style.display = "none";
                loadWarehouses();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearWhForm() {
        ["whId", "whFarmId", "whName", "whCapacity"].forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("whType").value = "dry";
    }

    // ── Stock entry ───────────────────────────────────────────────────────────
    document.getElementById("btnAddStock").addEventListener("click", function () {
        document.getElementById("stockDateIn").value = new Date().toISOString().split("T")[0];
        ["stockHarvestId", "stockQty", "stockDateOut"].forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("stockSpoilage").value = "0";
        p.openModal("stockModal");
    });

    document.getElementById("stockForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var whId = document.getElementById("stockWhId").value;
        var payload = {
            harvest_id:   parseInt(document.getElementById("stockHarvestId").value),
            quantity_kg:  parseFloat(document.getElementById("stockQty").value),
            date_in:      document.getElementById("stockDateIn").value,
            date_out:     document.getElementById("stockDateOut").value || null,
            spoilage_kg:  parseFloat(document.getElementById("stockSpoilage").value) || 0
        };
        FFMS.api.post("/warehouses/" + whId + "/stock", payload).then(function () {
            p.closeModal("stockModal");
            p.showAlert("pageAlert", "Stock entry added.", "success");
            viewStock(whId);
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteStock = function (id) {
        p.confirmDelete("this stock entry", function () {
            FFMS.api.delete("/warehouse-stock/" + id).then(function () {
                p.showAlert("pageAlert", "Stock entry removed.", "success");
                viewStock(selectedWhId);
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFarms();
    loadHarvestsDropdown();
    loadWarehouses();
})();
