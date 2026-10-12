/**
 * FFMS Harvest Page — API: /harvests, /crops
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var harvestStore = {};

    function loadCropsDropdown() {
        FFMS.api.get("/crops").then(function (crops) {
            var sel = document.getElementById("harvestCropId");
            sel.innerHTML = "<option value=''>Select crop…</option>";
            (crops || []).forEach(function (c) {
                var opt = document.createElement("option");
                opt.value = c.id;
                opt.textContent = c.crop_name + (c.variety ? " (" + c.variety + ")" : "") + " — " + (c.farm_name || "");
                var meta = [];
                if (c.field_name) meta.push(c.field_name);
                if (c.status) meta.push(c.status);
                if (meta.length) opt.setAttribute("data-meta", meta.join(" · "));
                sel.appendChild(opt);
            });
        }).catch(function () {});
    }

    // Stores with the room left in each, for "put it straight into a store"
    var stores = [];
    function loadStores() {
        if (!p.can("warehouse_stock", "create")) { document.getElementById("harvestStoreRow").style.display = "none"; return; }
        FFMS.api.get("/warehouses").then(function (list) {
            stores = list || [];
            var sel = document.getElementById("harvestStore");
            sel.innerHTML = "<option value=''>Not now</option>" + stores.map(function (w) {
                var cap = parseFloat(w.capacity_kg), used = parseFloat(w.current_stored_kg || 0);
                var free = isNaN(cap) ? null : Math.max(0, cap - (isNaN(used) ? 0 : used));
                return "<option value='" + w.id + "' data-farm='" + (w.farm_id || "") + "'>" + p.escHtml(w.name) + (w.type === "cold" ? " (cold)" : "") + (free != null ? " — " + Math.round(free).toLocaleString() + " kg free" : "") + "</option>";
            }).join("");
        }).catch(function () {});
    }

    function loadHarvests() {
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        var qs = farmId ? "?farm_id=" + farmId : "";
        FFMS.api.get("/harvests" + qs).then(function (harvests) {
            harvestStore = {};
            (harvests || []).forEach(function (h) { harvestStore[h.id] = h; });
            var totalYield = 0, totalLoss = 0;
            (harvests || []).forEach(function (h) { totalYield += parseFloat(h.quantity_kg)||0; totalLoss += parseFloat(h.losses_kg)||0; });
            document.getElementById("sumBatches").textContent = (harvests||[]).length;
            document.getElementById("sumYield").textContent   = totalYield.toLocaleString() + " kg";
            document.getElementById("sumLoss").textContent    = totalLoss.toLocaleString() + " kg";
            renderHarvests(harvests || []);
            if (FFMS.charts) {
                FFMS.charts.barFromSums("harvestCropChart", harvests || [], "crop_name", "quantity_kg", "Yield (kg)", { plugins: { legend: { display: false } } });
            }
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("harvestBody").innerHTML = "<tr><td colspan='8' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderHarvests(harvests) {
        var body = document.getElementById("harvestBody");
        if (!harvests.length) { body.innerHTML = "<tr><td colspan='8' class='state-empty'>No harvests recorded yet.</td></tr>"; return; }
        var canEdit = p.can("harvests", "update");
        body.innerHTML = harvests.map(function (h) {
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editHarvest(" + h.id + ")'>Edit</button>";
                if (p.can("harvests", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteHarvest(" + h.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td>" + p.fmtDate(h.harvest_date) + "</td>" +
                "<td><strong>" + p.escHtml(h.crop_name||"—") + "</strong>" + (h.variety ? " <em>(" + p.escHtml(h.variety) + ")</em>" : "") + "</td>" +
                "<td>" + p.escHtml((h.farm_name||"") + " / " + (h.field_name||"")) + "</td>" +
                "<td>" + parseFloat(h.quantity_kg).toLocaleString() + "</td>" +
                "<td>" + p.escHtml(h.grade||"—") + "</td>" +
                "<td>" + parseFloat(h.losses_kg||0).toLocaleString() + "</td>" +
                "<td>" + (parseFloat(h.in_store_kg) > 0 ? "<strong>" + parseFloat(h.in_store_kg).toLocaleString() + " kg</strong> in " + p.escHtml(h.store_name || "store") : p.escHtml(h.storage_location || "—")) +
                    "<div class='cell-sub'>" + (parseFloat(h.sold_kg) > 0 ? Math.round(parseFloat(h.sold_kg)).toLocaleString() + " kg sold · " : "") + Math.round(parseFloat(h.available_kg || 0)).toLocaleString() + " kg left to sell</div></td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddHarvest").addEventListener("click", function () {
        clearForm();
        document.getElementById("harvestDate").value = new Date().toISOString().split("T")[0];
        document.getElementById("harvestModalTitle").textContent = "Record Harvest";
        setMode(false);
        p.openModal("harvestModal");
    });

    window.editHarvest = function (id) {
        var h = harvestStore[id]; if (!h) return;
        document.getElementById("harvestId").value      = h.id;
        document.getElementById("harvestCropId").value  = h.crop_id;
        document.getElementById("harvestDate").value    = h.harvest_date;
        document.getElementById("harvestQty").value     = h.quantity_kg;
        document.getElementById("harvestLosses").value  = h.losses_kg || 0;
        document.getElementById("harvestGrade").value   = h.grade || "";
        document.getElementById("harvestStorage").value = h.storage_location || "";
        document.getElementById("harvestModalTitle").textContent = "Edit Harvest";
        setMode(true);
        p.openModal("harvestModal");
    };

    document.getElementById("harvestForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("harvestId").value;
        var payload = {
            crop_id:          parseInt(document.getElementById("harvestCropId").value),
            harvest_date:     document.getElementById("harvestDate").value,
            quantity_kg:      parseFloat(document.getElementById("harvestQty").value),
            losses_kg:        parseFloat(document.getElementById("harvestLosses").value)||0,
            grade:            document.getElementById("harvestGrade").value.trim() || "Grade A",
            storage_location: document.getElementById("harvestStorage").value.trim() || "Warehouse"
        };
        if (!id) {
            var w = document.getElementById("harvestStore").value;
            if (w) payload.warehouse_id = parseInt(w, 10);
            payload.final = !document.getElementById("harvestMore").checked;
        }
        var req = id ? FFMS.api.put("/harvests/" + id, payload) : FFMS.api.post("/harvests", payload);
        req.then(function (h) {
            var msg = "Harvest saved.";
            if (h && h.stored) msg += " " + Number(h.stored.kg).toLocaleString() + " kg went into " + h.stored.warehouse + (h.stored.free_after_kg != null ? " (" + Math.round(h.stored.free_after_kg).toLocaleString() + " kg free now)" : "") + ".";
            if (h && h.crop_closed === false) msg += " The crop stays growing for the next pick.";
            p.closeModal("harvestModal"); p.showAlert("pageAlert", msg, "success"); loadHarvests(); loadStores();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteHarvest = function (id) {
        p.confirmDelete("this harvest record", function () {
            FFMS.api.delete("/harvests/" + id).then(function () {
                p.showAlert("pageAlert","Harvest deleted.","success"); loadHarvests();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    /** A new harvest can go straight into a store; an edit only corrects the record. */
    function setMode(editing) {
        document.getElementById("harvestStoreRow").style.display = editing || !p.can("warehouse_stock", "create") ? "none" : "";
        document.getElementById("harvestMoreRow").style.display = editing ? "none" : "";
        document.getElementById("harvestStorageRow").style.display = editing ? "" : "none";
    }

    function clearForm() {
        ["harvestId","harvestCropId","harvestDate","harvestQty","harvestGrade","harvestStorage"].forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("harvestLosses").value = "0";
        document.getElementById("harvestStore").value = "";
        document.getElementById("harvestMore").checked = false;
    }

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadCropsDropdown();
    loadStores();
    loadHarvests();
})();
