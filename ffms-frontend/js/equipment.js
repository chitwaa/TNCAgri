/**
 * FFMS Equipment Page
 * API: /equipment, /equipment/{id}, /equipment/{id}/maintenance
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allEq = [], eqStore = {};

    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("eqFarmId", farms || [], "id", "name", "Select farm…");
        }).catch(function () {});
    }

    function loadEquipment() {
        var search = document.getElementById("eqSearch").value.trim();
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        var parts = [];
        if (search) parts.push("search=" + encodeURIComponent(search));
        if (farmId) parts.push("farm_id=" + encodeURIComponent(farmId));
        var qs = parts.length ? "?" + parts.join("&") : "";

        FFMS.api.get("/equipment" + qs).then(function (eq) {
            allEq = eq || [];
            eqStore = {};
            allEq.forEach(function (e) { eqStore[e.id] = e; });
            document.getElementById("sumEq").textContent = allEq.length;
            renderEquipment(allEq);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("eqBody").innerHTML =
                "<tr><td colspan='6' class='state-empty'>Failed to load equipment.</td></tr>";
        });
    }

    function renderEquipment(items) {
        var body = document.getElementById("eqBody");
        if (!items.length) {
            body.innerHTML = "<tr><td colspan='7' class='state-empty'>No equipment found.</td></tr>";
            return;
        }
        var canEdit = p.can("equipment", "update");
        body.innerHTML = items.map(function (eq) {
            var today = new Date();
            var nextMaint = eq.next_maintenance_date ? new Date(eq.next_maintenance_date) : null;
            var maintCell = "—";
            if (nextMaint && !isNaN(nextMaint)) {
                var daysLeft = Math.ceil((nextMaint - today) / 86400000);
                var cls = daysLeft <= 7 ? " next-maint-warn" : "";
                maintCell = "<span class='" + cls + "'>" + p.fmtDate(eq.next_maintenance_date) +
                    (daysLeft <= 7 ? " (" + daysLeft + "d)" : "") + "</span>";
            }
            if (eq.service_state) {
                var svc = { ok: ["badge-green", Math.round(eq.hours_to_service) + " h to service"], soon: ["badge-yellow", "Service soon"], due: ["badge-red", "Service due"] }[eq.service_state];
                maintCell += "<div><span class='badge " + svc[0] + "' title='" + Math.round(eq.hours_since_service) + " of " + Math.round(eq.service_interval_hours) + " hours since the last service'>" + svc[1] + "</span></div>";
            }
            var actions = "<td class='actions'>";
            if (p.can("equipment_usage_logs", "create")) actions += "<button class='btn-secondary' onclick='openUsage(" + eq.id + ")'>Usage</button>";
            if (p.can("equipment_maintenance", "create")) actions += "<button class='btn-secondary' onclick='openMaint(" + eq.id + ")'>Maintenance</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editEq(" + eq.id + ")'>Edit</button>";
                if (p.can("equipment", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteEq(" + eq.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + p.escHtml(eq.name) + "</strong>" +
                    "<div class='cell-sub'>" + parseFloat(eq.total_hours_used || 0).toLocaleString() + " h · " + parseFloat(eq.total_fuel_consumed || 0).toLocaleString() + " L fuel</div></td>" +
                "<td>" + p.escHtml(eq.type || "—") + "</td>" +
                "<td>" + p.escHtml(eq.farm_name || "—") + "</td>" +
                "<td>" + p.fmtDate(eq.purchase_date) + "</td>" +
                "<td>" + p.escHtml(eq.fuel_type || "—") + "</td>" +
                "<td>" + maintCell + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    // ── Equipment CRUD ────────────────────────────────────────────────────────
    document.getElementById("btnAddEq").addEventListener("click", function () {
        clearForm();
        document.getElementById("eqModalTitle").textContent = "Add Equipment";
        p.openModal("eqModal");
    });

    window.editEq = function (id) {
        var eq = eqStore[id]; if (!eq) return;
        document.getElementById("eqId").value           = eq.id;
        document.getElementById("eqFarmId").value       = eq.farm_id;
        document.getElementById("eqName").value         = eq.name;
        document.getElementById("eqType").value         = eq.type || "";
        document.getElementById("eqFuel").value         = eq.fuel_type || "";
        document.getElementById("eqPurchaseDate").value = eq.purchase_date || "";
        document.getElementById("eqInterval").value     = eq.service_interval_hours ? Math.round(eq.service_interval_hours) : "";
        document.getElementById("eqModalTitle").textContent = "Edit Equipment";
        p.openModal("eqModal");
    };

    document.getElementById("eqForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("eqId").value;
        var payload = {
            farm_id:       parseInt(document.getElementById("eqFarmId").value),
            name:          document.getElementById("eqName").value.trim(),
            type:          document.getElementById("eqType").value.trim() || null,
            fuel_type:     document.getElementById("eqFuel").value || null,
            purchase_date: document.getElementById("eqPurchaseDate").value || null,
            service_interval_hours: document.getElementById("eqInterval").value || null
        };
        var req = id ? FFMS.api.put("/equipment/" + id, payload) : FFMS.api.post("/equipment", payload);
        req.then(function () {
            p.closeModal("eqModal");
            p.showAlert("pageAlert", "Equipment saved.", "success");
            loadEquipment();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteEq = function (id) {
        p.confirmDelete("this equipment record", function () {
            FFMS.api.delete("/equipment/" + id).then(function () {
                p.showAlert("pageAlert", "Equipment deleted.", "success");
                loadEquipment();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearForm() {
        ["eqId", "eqFarmId", "eqName", "eqType", "eqPurchaseDate", "eqInterval"].forEach(function (i) {
            document.getElementById(i).value = "";
        });
        document.getElementById("eqFuel").value = "";
    }

    // ── Maintenance ───────────────────────────────────────────────────────────
    window.openMaint = function (eqId) {
        var eq = eqStore[eqId] || {};
        document.getElementById("maintEqId").value = eqId;
        document.getElementById("maintEqName").textContent = "Equipment: " + (eq.name || "#" + eqId);
        document.getElementById("maintDate").value = new Date().toISOString().split("T")[0];
        document.getElementById("maintCost").value = "";
        document.getElementById("maintDesc").value = "";
        document.getElementById("maintNext").value = "";
        p.openModal("maintModal");
    };

    document.getElementById("maintForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var eqId = document.getElementById("maintEqId").value;
        var payload = {
            date:          document.getElementById("maintDate").value,
            description:   document.getElementById("maintDesc").value.trim() || null,
            cost:          parseFloat(document.getElementById("maintCost").value) || null,
            next_due_date: document.getElementById("maintNext").value || null
        };
        FFMS.api.post("/equipment/" + eqId + "/maintenance", payload).then(function () {
            p.closeModal("maintModal");
            p.showAlert("pageAlert", "Maintenance logged.", "success");
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    // ── Filters & modal close ─────────────────────────────────────────────────
    document.getElementById("eqSearch").addEventListener("input", loadEquipment);


    // ── Usage: operating hours & fuel ─────────────────────────────────────────
    window.openUsage = function (id) {
        document.getElementById("usageEqId").value = id;
        document.getElementById("usageEqName").textContent = "Equipment: " + ((eqStore[id] || {}).name || "#" + id);
        document.getElementById("usageDate").value = new Date().toISOString().split("T")[0];
        document.getElementById("usageHours").value = "";
        document.getElementById("usageFuel").value = "";
        p.openModal("usageModal");
    };
    document.getElementById("usageForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var fuel = document.getElementById("usageFuel").value;
        FFMS.api.post("/equipment/" + document.getElementById("usageEqId").value + "/usage", {
            date: document.getElementById("usageDate").value,
            hours_used: parseFloat(document.getElementById("usageHours").value),
            fuel_consumed_liters: fuel ? parseFloat(fuel) : 0
        }).then(function (u) {
            var s = u && u.service, extra = "";
            if (s && s.state === "due") extra = " Service is now due: " + Math.round(s.hours_since_service) + " of " + Math.round(s.interval) + " hours.";
            else if (s && s.state === "soon") extra = " Service is coming up: " + Math.round(s.hours_since_service) + " of " + Math.round(s.interval) + " hours.";
            p.closeModal("usageModal"); p.showAlert("pageAlert", "Usage logged." + extra, extra ? "warning" : "success"); loadEquipment();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFarms();
    loadEquipment();
})();
