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

        Promise.all([FFMS.api.get("/crops" + qs), FFMS.lists.ready()]).then(function (res) {
            var crops = res[0];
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
            var actions = "<td class='actions'><button class='btn-secondary' onclick='openActivities(" + c.id + ")'>Activities</button>" +
                (p.can("crop_history") ? "<a class='btn-secondary' href='crop-history.php?crop=" + encodeURIComponent(c.crop_name) + "&cycle=" + c.id + "'>History</a>" : "");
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
                "<td>" + yieldCell(c) + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    function yieldCell(c) {
        if (c.status === "failed") return "<span class='cell-sub'>No harvest" + (c.failure_reason ? ": " + p.escHtml(FFMS.lists.label("crop_failure_reason", c.failure_reason)) : "") + "</span>";
        if (c.status === "growing" && parseFloat(c.yield_kg) > 0) return parseFloat(c.yield_kg).toLocaleString() + " kg <div class='cell-sub'>picked so far</div>";
        return c.yield_kg ? parseFloat(c.yield_kg).toLocaleString() + " kg" : "—";
    }

    // ── The crop's status decides which details apply ────────────────────────
    // The same rules are enforced by the server (CropController::lifecycle), so this only keeps the form honest:
    // a detail that does not fit the status is hidden, not required and sent empty.
    var statusSel = document.getElementById("cropStatusSel"), failSel = document.getElementById("cropFailReason");
    var editing = null;    // the crop being edited (null when adding)
    var STATUS_HINT = {
        planned: "Not planted yet. The planting date is when you plan to plant.",
        growing: "In the ground. Record each harvest under Harvest; the yield follows from those records.",
        harvested: "Finished. Enter when it was harvested and how much it yielded.",
        failed: "Lost before harvest. Say when and why; a failed crop has no harvest or yield."
    };
    FFMS.lists.ready().then(function () { FFMS.lists.setup(failSel, "crop_failure_reason", { empty: "Choose a reason…" }); });

    function today() { return new Date().toISOString().split("T")[0]; }
    function picks() { return editing ? parseInt(editing.harvest_count || 0, 10) : 0; }

    function applyStatus() {
        var st = statusSel.value, n = picks(), kg = editing ? parseFloat(editing.harvested_kg || 0) : 0;
        document.querySelectorAll("#cropForm .status-block").forEach(function (b) {
            b.hidden = b.getAttribute("data-status").split(" ").indexOf(st) === -1;
        });
        document.getElementById("cropPickedBlock").hidden = !(st === "growing" && n > 0);
        document.getElementById("cropPickedNote").textContent = n ? "Picked so far: " + kg.toLocaleString() + " kg in " + n + " harvest record" + (n === 1 ? "" : "s") + "." : "";
        document.getElementById("cropStatusHint").textContent = STATUS_HINT[st];

        var plant = document.getElementById("cropPlantDate");
        document.getElementById("cropPlantLabel").textContent = st === "planned" ? "Planned planting date" : "Planting date *";
        plant.required = st !== "planned";
        if (st === "planned") plant.removeAttribute("max"); else plant.max = today();

        var hd = document.getElementById("cropHarvestDate"), y = document.getElementById("cropYield");
        hd.required = st === "harvested"; hd.max = today();
        // With harvest records the yield is their total and cannot be typed over
        y.required = st === "harvested" && !n; y.readOnly = !!n;
        if (n && st === "harvested") y.value = kg;
        document.getElementById("cropYieldHint").textContent = n ? "The total of " + n + " harvest record" + (n === 1 ? "" : "s") + ". Change those under Harvest." : "Everything this crop produced.";

        var fd = document.getElementById("cropFailedDate");
        fd.required = st === "failed"; fd.max = today();
        failSel.required = st === "failed";
        if (st === "failed" && !fd.value) fd.value = today();
        if (st === "harvested" && !hd.value) hd.value = today();
    }
    statusSel.addEventListener("change", applyStatus);

    /** A crop with harvest records cannot go back to Planned or be Failed: say so in the list instead of letting the save fail. */
    function lockStatuses() {
        var n = picks();
        Array.prototype.forEach.call(statusSel.options, function (o) {
            var blocked = n > 0 && (o.value === "planned" || o.value === "failed");
            o.disabled = blocked;
            o.textContent = { planned: "Planned", growing: "Growing", harvested: "Harvested", failed: "Failed" }[o.value] + (blocked ? " (it has harvest records)" : "");
        });
    }

    // Planting a crop again starts a new growing cycle: say how many earlier ones there are to look back on
    var cycleCounts = null;
    document.getElementById("cropName").addEventListener("change", function () {
        var name = this.value.trim(), hint = document.getElementById("cropCycleHint");
        if (!name || document.getElementById("cropId").value || !p.can("crop_history")) { hint.innerHTML = ""; return; }
        (cycleCounts ? Promise.resolve(cycleCounts) : FFMS.api.get("/crop-history").then(function (r) { cycleCounts = r || []; return cycleCounts; })).then(function (rows) {
            var hit = rows.filter(function (r) { return r.crop_name.toLowerCase() === name.toLowerCase(); })[0];
            hint.innerHTML = hit ? "This starts a new growing cycle. " + hit.cycles + " earlier cycle" + (+hit.cycles === 1 ? "" : "s") + " of " + p.escHtml(hit.crop_name) +
                " stay on record: <a href='crop-history.php?crop=" + encodeURIComponent(hit.crop_name) + "' target='_blank' rel='noopener'>compare them</a> before choosing this season's programme." : "";
        }).catch(function () {});
    });

    document.getElementById("btnAddCrop").addEventListener("click", function () {
        clearForm();
        document.getElementById("cropCycleHint").innerHTML = "";
        editing = null; lockStatuses(); applyStatus();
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
        document.getElementById("cropHarvestDate").value = c.actual_harvest_date || "";
        document.getElementById("cropFailedDate").value = c.failed_date || "";
        FFMS.lists.set(failSel, c.failure_reason || "");
        editing = c; lockStatuses(); applyStatus();
        document.getElementById("cropModalTitle").textContent = "Edit Crop";
        p.openModal("cropModal");
    };

    document.getElementById("cropForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("cropId").value;
        var st = statusSel.value;
        if (st === "failed") {
            var problem = FFMS.lists.problem(failSel) || (failSel.value ? null : "Say why the crop failed.");
            if (problem) { p.showAlert("pageAlert", problem, "error"); return; }
        }
        var payload = {
            field_id:              parseInt(document.getElementById("cropFieldId").value),
            crop_name:             document.getElementById("cropName").value.trim(),
            variety:               document.getElementById("cropVariety").value.trim() || null,
            status:                st,
            planting_date:         document.getElementById("cropPlantDate").value || null,
            expected_harvest_date: document.getElementById("cropExpHarvest").value || null,
            planting_density:      document.getElementById("cropDensity").value.trim() || null,
            area_ha:               document.getElementById("cropArea").value.trim() || null,
            // Details that do not fit the status are sent empty, so an earlier status leaves nothing behind
            actual_harvest_date:   st === "harvested" ? document.getElementById("cropHarvestDate").value || null : null,
            failed_date:           st === "failed" ? document.getElementById("cropFailedDate").value || null : null,
            failure_reason:        null
        };
        // The yield is typed only for a harvested crop without harvest records; otherwise the server works it out
        if (st === "harvested" && !picks()) payload.yield_kg = document.getElementById("cropYield").value || null;
        else if (st !== "growing" && st !== "harvested") payload.yield_kg = null;
        if (st === "failed") Object.assign(payload, FFMS.lists.values(failSel, "failure_reason"));
        var req = id ? FFMS.api.put("/crops/" + id, payload) : FFMS.api.post("/crops", payload);
        req.then(function () {
            if (payload.failure_reason_other) FFMS.lists.refresh();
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
        ["cropFieldId","cropName","cropVariety","cropPlantDate","cropExpHarvest","cropDensity","cropArea","cropYield","cropHarvestDate","cropFailedDate"]
            .forEach(function (id) { document.getElementById(id).value = ""; });
        document.getElementById("cropStatusSel").value = "planned";
        FFMS.lists.set(failSel, "");
    }

    document.getElementById("cropSearch").addEventListener("input", loadCrops);
    document.getElementById("cropStatus").addEventListener("change", loadCrops);


    // ── Activities (fertilizer, spraying, weeding) ────────────────────────────
    var actCropId = null;
    var actType = document.getElementById("actType");
    var actStore = {};
    var OUTCOME_LABEL = { effective: "Effective", partial: "Partly effective", ineffective: "Not effective", too_early: "Too early to tell" };
    /** Spray details (target, result) only for spraying; a rate and interval for spraying and fertiliser. */
    function applyActType() {
        var t = actType.value, spray = t === "spray", rated = spray || t === "fertilizer";
        document.getElementById("actRateRow").hidden = !rated;
        document.getElementById("actResultRow").hidden = !rated;
        document.getElementById("actTargetGroup").hidden = !spray;
        document.getElementById("actOutcomeGroup").hidden = !spray;
        if (!spray) { document.getElementById("actTarget").value = ""; document.getElementById("actOutcome").value = ""; }
        if (!rated) { document.getElementById("actRate").value = ""; document.getElementById("actInterval").value = ""; }
    }
    actType.addEventListener("change", applyActType);
    FFMS.api.get("/pest-knowledge?host=plant").then(function (rows) {
        document.getElementById("actTargets").innerHTML = (rows || []).map(function (k) { return "<option value=\"" + p.escHtml(k.name) + "\">"; }).join("");
    }).catch(function () {});

    /** Edit an activity's details: the target, rate, interval, result and notes. Its type, date and stock stay as recorded. */
    function editActivity(id) {
        var a = actStore[id]; if (!a) return;
        document.getElementById("actEditId").value = id;
        FFMS.lists.set(actType, a.type); applyActType();
        actType.disabled = true;
        ["actDate", "actItem", "actQty"].forEach(function (i) { document.getElementById(i).disabled = true; });
        document.getElementById("actDate").value = a.date;
        document.getElementById("actTarget").value = a.target || "";
        document.getElementById("actRate").value = a.rate || "";
        document.getElementById("actInterval").value = a.interval_days || "";
        document.getElementById("actOutcome").value = a.outcome || "";
        document.getElementById("actNotes").value = a.notes || "";
        document.getElementById("actFormTitle").textContent = "Details of the " + FFMS.lists.label("crop_activity_type", a.type).toLowerCase() + " on " + p.fmtDate(a.date);
        document.getElementById("actSubmit").textContent = "Save details";
        document.getElementById("actCancelEdit").hidden = false;
        document.getElementById("activityForm").scrollIntoView({ behavior: "smooth", block: "nearest" });
    }
    function resetActForm() {
        document.getElementById("actEditId").value = "";
        actType.disabled = false;
        ["actDate", "actItem", "actQty"].forEach(function (i) { document.getElementById(i).disabled = false; });
        ["actTarget", "actRate", "actInterval", "actOutcome", "actNotes", "actQty"].forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("actDate").value = new Date().toISOString().split("T")[0];
        document.getElementById("actFormTitle").textContent = "Record an activity";
        document.getElementById("actSubmit").textContent = "Save activity";
        document.getElementById("actCancelEdit").hidden = true;
        applyActType();
    }
    document.getElementById("actCancelEdit").addEventListener("click", resetActForm);
    document.getElementById("activityList").addEventListener("click", function (e) {
        var b = e.target.closest("button[data-act-edit]");
        if (b) editActivity(+b.getAttribute("data-act-edit"));
    });
    FFMS.lists.ready().then(function () { FFMS.lists.setup(actType, "crop_activity_type", { default: "fertilizer" }); applyActType(); });

    function renderActivities(list) {
        document.getElementById("activityList").innerHTML = list.length ?
            "<div class='table-wrap' style='box-shadow:none;'><table class='data-table'><thead><tr><th>Date</th><th>Activity</th><th>Product used</th><th>Rate, target, result</th><th>Notes</th><th></th></tr></thead><tbody>" +
            list.map(function (a) {
                actStore[a.id] = a;
                var used = a.item_id ? p.escHtml(parseFloat(a.quantity).toLocaleString() + " " + (a.unit || "") + " " + (a.item_name || "")) + (a.cost != null ? "<div class='cell-sub'>K " + parseFloat(a.cost).toLocaleString("en-GB", { minimumFractionDigits: 2 }) + "</div>" : "") : "—";
                var det = [a.rate, a.target ? "against " + a.target : "", a.interval_days ? "every " + a.interval_days + " days" : ""].filter(Boolean).map(p.escHtml).join("<br>");
                if (a.type === "spray") det += (det ? "<br>" : "") + (a.outcome ? "<span class='badge badge-" + ({ effective: "green", partial: "yellow", ineffective: "red" }[a.outcome] || "grey") + "'>" + OUTCOME_LABEL[a.outcome] + "</span>" : "<span class='cell-sub'>result not recorded</span>");
                var edit = p.can("crop_activities", "create") ? "<button type='button' class='btn-edit btn-sm' data-act-edit='" + a.id + "'>" + (a.type === "spray" && !a.outcome ? "Add result" : "Edit") + "</button>" : "";
                return "<tr><td>" + p.fmtDate(a.date) + "</td><td><span class='badge badge-blue'>" + p.escHtml(FFMS.lists.label("crop_activity_type", a.type)) + "</span></td><td>" + used + "</td><td>" + (det || "—") + "</td><td>" + p.escHtml(a.notes || "—") + "</td><td class='actions'>" + edit + "</td></tr>";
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
        resetActForm();
        loadActItems(c.farm_id);
        p.openModal("activityModal");
        FFMS.api.get("/crops/" + cropId + "/activities").then(renderActivities).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };
    document.getElementById("activityForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var details = { target: document.getElementById("actTarget").value.trim() || null, rate: document.getElementById("actRate").value.trim() || null,
                        interval_days: document.getElementById("actInterval").value || null, outcome: document.getElementById("actOutcome").value || null,
                        notes: document.getElementById("actNotes").value.trim() || null };
        var editId = document.getElementById("actEditId").value;
        if (editId) {
            FFMS.api.put("/crop-activities/" + editId, details).then(function () {
                p.showAlert("pageAlert", "Activity details saved.", "success"); resetActForm();
                return FFMS.api.get("/crops/" + actCropId + "/activities");
            }).then(renderActivities).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
            return;
        }
        var problem = FFMS.lists.problem(actType);
        if (problem) { p.showAlert("pageAlert", problem, "error"); return; }
        var body = Object.assign(FFMS.lists.values(actType, "type"), { date: document.getElementById("actDate").value }, details);
        var it = document.getElementById("actItem").value;
        if (it) { body.item_id = parseInt(it, 10); body.quantity = parseFloat(document.getElementById("actQty").value); }
        FFMS.api.post("/crops/" + actCropId + "/activities", body).then(function (a) {
            resetActForm();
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
