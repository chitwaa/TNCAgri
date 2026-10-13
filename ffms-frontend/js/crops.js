/**
 * FFMS Crops Page
 * API: /crops, /crops/{id}, /farms, /farms/{id}/fields
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allCrops  = [];
    var allFields = [];
    var cropStore = {}; // id → crop object, avoids onclick JSON issues

    function loadAll() {
        FFMS.api.get("/farms").then(function (farms) {
            return Promise.all((farms || []).map(function (farm) {
                return FFMS.api.get("/farms/" + farm.id + "/fields").then(function (fields) {
                    return (fields || []).map(function (f) { f._farm_name = farm.name; return f; });
                }).catch(function () { return []; });
            }));
        }).then(function (nested) {
            allFields = [].concat.apply([], nested);
            var sel = document.getElementById("cropFieldId");
            sel.innerHTML = "<option value=''>Select field…</option>";
            allFields.forEach(function (f) {
                var opt = document.createElement("option");
                opt.value = f.id;
                opt.textContent = (f._farm_name || "") + " / " + f.name;
                var meta = [];
                if (f.size_hectares) meta.push(parseFloat(f.size_hectares) + " ha");
                if (f.soil_type) meta.push(f.soil_type);
                if (meta.length) opt.setAttribute("data-meta", meta.join(" · "));
                sel.appendChild(opt);
            });
        }).catch(function () {});

        loadCrops();
    }

    function loadCrops() {
        var parts = [];
        var search = document.getElementById("cropSearch").value.trim();
        var status = document.getElementById("cropStatus").value;
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        if (search) parts.push("search=" + encodeURIComponent(search));
        if (status) parts.push("status=" + encodeURIComponent(status));
        if (farmId) parts.push("farm_id=" + encodeURIComponent(farmId));
        var qs = parts.length ? "?" + parts.join("&") : "";

        FFMS.api.get("/crops" + qs).then(function (crops) {
            allCrops  = crops || [];
            cropStore = {};
            allCrops.forEach(function (c) { cropStore[c.id] = c; });
            updateSummary(allCrops);
            renderCrops(allCrops);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("cropsBody").innerHTML =
                "<tr><td colspan='8' class='state-empty'>Failed to load crops.</td></tr>";
        });
    }

    function updateSummary(crops) {
        var counts = { total: crops.length, growing: 0, planned: 0, harvested: 0 };
        crops.forEach(function (c) { if (counts.hasOwnProperty(c.status)) counts[c.status]++; });
        document.getElementById("sumTotal").textContent     = counts.total;
        document.getElementById("sumGrowing").textContent   = counts.growing;
        document.getElementById("sumPlanned").textContent   = counts.planned;
        document.getElementById("sumHarvested").textContent = counts.harvested;
    }

    function renderCrops(crops) {
        var body = document.getElementById("cropsBody");
        if (!crops.length) {
            body.innerHTML = "<tr><td colspan='8' class='state-empty'>No crops found.</td></tr>";
            return;
        }
        var canEdit = p.can("crops", "update");
        body.innerHTML = crops.map(function (c) {
            var actions = "<td class='actions'><button class='btn-secondary' onclick='openActivities(" + c.id + ")'>Activities</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editCrop(" + c.id + ")'>Edit</button>";
                if (p.can("crops", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteCrop(" + c.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + p.escHtml(c.crop_name) + "</strong></td>" +
                "<td>" + p.escHtml(c.variety || "—") + "</td>" +
                "<td>" + p.escHtml((c.farm_name || "") + " / " + (c.field_name || "")) + "</td>" +
                "<td>" + p.fmtDate(c.planting_date) + "</td>" +
                "<td>" + p.fmtDate(c.expected_harvest_date) + "</td>" +
                "<td>" + p.statusBadge(c.status) + "</td>" +
                "<td>" + (c.yield_kg ? parseFloat(c.yield_kg).toLocaleString() + " kg" : "—") + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddCrop").addEventListener("click", function () {
        clearForm();
        document.getElementById("cropModalTitle").textContent = "Add Crop";
        p.openModal("cropModal");
    });

    window.editCrop = function (cropId) {
        var c = cropStore[cropId];
        if (!c) return;
        document.getElementById("cropId").value         = c.id;
        document.getElementById("cropFieldId").value    = c.field_id;
        document.getElementById("cropName").value       = c.crop_name;
        document.getElementById("cropVariety").value    = c.variety || "";
        document.getElementById("cropStatusSel").value  = c.status;
        document.getElementById("cropPlantDate").value  = c.planting_date || "";
        document.getElementById("cropExpHarvest").value = c.expected_harvest_date || "";
        document.getElementById("cropDensity").value    = c.planting_density || "";
        document.getElementById("cropArea").value       = c.area_ha || "";
        document.getElementById("cropYield").value      = c.yield_kg || "";
        document.getElementById("cropModalTitle").textContent = "Edit Crop";
        p.openModal("cropModal");
    };

    document.getElementById("cropForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("cropId").value;
        var payload = {
            field_id:              parseInt(document.getElementById("cropFieldId").value),
            crop_name:             document.getElementById("cropName").value.trim(),
            variety:               document.getElementById("cropVariety").value.trim() || null,
            status:                document.getElementById("cropStatusSel").value,
            planting_date:         document.getElementById("cropPlantDate").value || null,
            expected_harvest_date: document.getElementById("cropExpHarvest").value || null,
            planting_density:      document.getElementById("cropDensity").value.trim() || null,
            area_ha:               document.getElementById("cropArea").value.trim() || null,
            yield_kg:              document.getElementById("cropYield").value || null
        };
        var req = id ? FFMS.api.put("/crops/" + id, payload) : FFMS.api.post("/crops", payload);
        req.then(function () {
            p.closeModal("cropModal");
            p.showAlert("pageAlert", "Crop saved successfully.", "success");
            loadCrops();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteCrop = function (cropId) {
        p.confirmDelete("this crop", function () {
            FFMS.api.delete("/crops/" + cropId).then(function () {
                p.showAlert("pageAlert", "Crop deleted.", "success");
                loadCrops();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearForm() {
        document.getElementById("cropId").value = "";
        ["cropFieldId","cropName","cropVariety","cropPlantDate","cropExpHarvest","cropDensity","cropArea","cropYield"]
            .forEach(function (id) { document.getElementById(id).value = ""; });
        document.getElementById("cropStatusSel").value = "planned";
    }

    document.getElementById("cropSearch").addEventListener("input", loadCrops);
    document.getElementById("cropStatus").addEventListener("change", loadCrops);


    // ── Activities (fertilizer, spraying, weeding) ────────────────────────────
    var actCropId = null;
    var actType = document.getElementById("actType");
    FFMS.lists.ready().then(function () { FFMS.lists.setup(actType, "crop_activity_type", { default: "fertilizer" }); });

    function renderActivities(list) {
        document.getElementById("activityList").innerHTML = list.length ?
            "<div class='table-wrap' style='box-shadow:none;'><table class='data-table'><thead><tr><th>Date</th><th>Activity</th><th>Product used</th><th>Details</th></tr></thead><tbody>" +
            list.map(function (a) {
                var used = a.item_id ? p.escHtml(parseFloat(a.quantity).toLocaleString() + " " + (a.unit || "") + " " + (a.item_name || "")) + (a.cost != null ? "<div class='cell-sub'>K " + parseFloat(a.cost).toLocaleString("en-GB", { minimumFractionDigits: 2 }) + "</div>" : "") : "—";
                return "<tr><td>" + p.fmtDate(a.date) + "</td><td><span class='badge badge-blue'>" + p.escHtml(FFMS.lists.label("crop_activity_type", a.type)) + "</span></td><td>" + used + "</td><td>" + p.escHtml(a.notes || "—") + "</td></tr>";
            }).join("") + "</tbody></table></div>" : "<p class='state-empty'>No activities recorded for this crop yet.</p>";
    }

    // Stock on the crop's farm that work on a crop can use (chemicals, fertiliser, seed)
    var actItems = {};
    function loadActItems(farmId) {
        var row = document.getElementById("actStockRow");
        if (!p.can("inventory", "stock_movement")) { row.style.display = "none"; return; }
        row.style.display = "";
        FFMS.api.get("/inventory" + (farmId ? "?farm_id=" + farmId : "")).then(function (items) {
            actItems = {};
            var sel = document.getElementById("actItem");
            sel.innerHTML = "<option value=''>None from stock</option>" + (items || []).filter(function (i) { return ["chemical", "fertilizer", "seed", "other"].indexOf(i.category) !== -1 && parseFloat(i.quantity) > 0; }).map(function (i) {
                actItems[i.id] = i;
                return "<option value='" + i.id + "'>" + p.escHtml(i.item_name) + " (" + parseFloat(i.quantity).toLocaleString() + " " + p.escHtml(i.unit) + " in stock)</option>";
            }).join("");
        }).catch(function () {});
    }
    window.openActivities = function (cropId) {
        actCropId = cropId;
        var c = cropStore[cropId] || {};
        document.getElementById("activityModalTitle").textContent = "Activities — " + (c.crop_name || "crop") + (c.field_name ? " (" + c.field_name + ")" : "");
        document.getElementById("activityList").innerHTML = "<p class='state-loading'>Loading…</p>";
        document.getElementById("actDate").value = new Date().toISOString().split("T")[0];
        document.getElementById("actNotes").value = "";
        document.getElementById("actQty").value = "";
        loadActItems(c.farm_id);
        p.openModal("activityModal");
        FFMS.api.get("/crops/" + cropId + "/activities").then(renderActivities).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };
    document.getElementById("activityForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var problem = FFMS.lists.problem(actType);
        if (problem) { p.showAlert("pageAlert", problem, "error"); return; }
        var body = Object.assign(FFMS.lists.values(actType, "type"), { date: document.getElementById("actDate").value, notes: document.getElementById("actNotes").value.trim() || null });
        var it = document.getElementById("actItem").value;
        if (it) { body.item_id = parseInt(it, 10); body.quantity = parseFloat(document.getElementById("actQty").value); }
        FFMS.api.post("/crops/" + actCropId + "/activities", body).then(function (a) {
            document.getElementById("actNotes").value = ""; document.getElementById("actQty").value = "";
            if (body.type_other) FFMS.lists.refresh();     // the new activity type is on the list now
            if (a && a.item_id) { p.showAlert("pageAlert", "Activity saved. " + a.quantity + " " + (a.unit || "") + " of " + (a.item_name || "the product") + " came out of stock.", "success"); loadActItems((cropStore[actCropId] || {}).farm_id); }
            return FFMS.api.get("/crops/" + actCropId + "/activities");
        }).then(renderActivities).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    document.getElementById("actItem").addEventListener("change", function () {
        var i = actItems[this.value], h = document.getElementById("actQtyHint");
        h.textContent = i ? parseFloat(i.quantity).toLocaleString() + " " + i.unit + " in stock; it comes out with this activity." : "It comes out of inventory with this activity.";
        if (i && actType.value === "weeding") FFMS.lists.set(actType, i.category === "fertilizer" ? "fertilizer" : "spray");
    });

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadAll();
})();
