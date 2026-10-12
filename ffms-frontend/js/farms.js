/**
 * FFMS Farms & Fields Page — API: /farms, /farms/{id}/fields, /fields/{id}
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allFarms = [], farmStore = {};
    var allFields = [], fieldStore = {};
    var selectedFarmId = null, selectedFarmName = "";

    // ── Farms ─────────────────────────────────────────────────────────────────
    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            allFarms  = farms || [];
            farmStore = {};
            allFarms.forEach(function (f) { farmStore[f.id] = f; });
            var totalFields = 0, totalHa = 0;
            allFarms.forEach(function (f) { totalFields += parseInt(f.fields_count)||0; totalHa += parseFloat(f.total_hectares)||0; });
            document.getElementById("totalFarms").textContent  = allFarms.length;
            document.getElementById("totalFields").textContent = totalFields;
            document.getElementById("totalHa").textContent     = totalHa.toFixed(1) + " ha";
            var q = document.getElementById("farmSearch").value.toLowerCase();
            renderFarms(q ? allFarms.filter(function (f) { return f.name.toLowerCase().includes(q) || (f.location||"").toLowerCase().includes(q); }) : allFarms);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("farmsBody").innerHTML = "<tr><td colspan='6' class='state-empty'>Could not load farms.</td></tr>";
        });
    }

    function renderFarms(farms) {
        var body = document.getElementById("farmsBody");
        if (!farms.length) { body.innerHTML = "<tr><td colspan='6' class='state-empty'>No farms found.</td></tr>"; return; }
        var canEdit = p.can("farms", "update");
        body.innerHTML = farms.map(function (f) {
            var actions = "<td class='actions'><button class='btn-secondary' onclick='viewFields(" + f.id + ")'>Fields</button>";
            if (p.can("farm_members", "list")) actions += "<button class='btn-secondary' onclick='openTeam(" + f.id + ")'>Team (" + (f.members_count || 0) + ")</button>";
            if ((f.latitude && f.longitude) || f.boundary || parseInt(f.fields_count, 10) > 0) actions += "<button class='btn-secondary' onclick='openMap(" + f.id + ")'>Map</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editFarm(" + f.id + ")'>Edit</button>";
                if (p.can("farms", "delete")) actions += "<button class='btn-danger' onclick='deleteFarm(" + f.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr><td><strong>"+p.escHtml(f.name)+"</strong></td><td>"+p.escHtml(f.location||"—")+"</td><td>"+p.escHtml(f.owner_name||"—")+"</td><td>"+(f.fields_count||0)+"</td><td>"+(parseFloat(f.total_hectares)||0).toFixed(1)+" ha</td>"+actions+"</tr>";
        }).join("");
    }

    document.getElementById("btnAddFarm").addEventListener("click", function () {
        clearFarmForm(); document.getElementById("farmModalTitle").textContent = "Add Farm"; p.openModal("farmModal");
    });

    window.editFarm = function (id) {
        var f = farmStore[id]; if (!f) return;
        document.getElementById("farmId").value       = f.id;
        document.getElementById("farmName").value     = f.name;
        document.getElementById("farmLocation").value = f.location||"";
        document.getElementById("farmLat").value      = f.latitude||"";
        document.getElementById("farmLng").value      = f.longitude||"";
        document.getElementById("farmBoundary").value = f.boundary || "";
        updateMapNote(f.boundary ? JSON.parse(f.boundary) : null, null);
        document.getElementById("farmModalTitle").textContent = "Edit Farm";
        p.openModal("farmModal");
    };

    document.getElementById("farmForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("farmId").value;
        var payload = { name:document.getElementById("farmName").value.trim(), location:document.getElementById("farmLocation").value.trim(), latitude:document.getElementById("farmLat").value||null, longitude:document.getElementById("farmLng").value||null, boundary:document.getElementById("farmBoundary").value ? JSON.parse(document.getElementById("farmBoundary").value) : null };
        var req = id ? FFMS.api.put("/farms/"+id, payload) : FFMS.api.post("/farms", payload);
        req.then(function () { p.closeModal("farmModal"); p.showAlert("pageAlert","Farm saved.","success"); loadFarms(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
    });

    window.deleteFarm = function (id) {
        var f = farmStore[id]||{};
        p.confirmDelete("farm \""+(f.name||id)+"\"", function () {
            FFMS.api.delete("/farms/"+id).then(function () { p.showAlert("pageAlert","Farm deleted.","success"); document.getElementById("fieldsSection").style.display="none"; loadFarms(); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
        });
    };

    function clearFarmForm() { ["farmId","farmName","farmLocation","farmLat","farmLng","farmBoundary"].forEach(function (i) { document.getElementById(i).value=""; }); updateMapNote(null, null); }

    // ── Map picker: pin or drawn boundary fills the coordinates ────────────────
    function updateMapNote(boundary, hectares) {
        var lat = document.getElementById("farmLat").value, lng = document.getElementById("farmLng").value, txt;
        if (boundary && boundary.length >= 3) {
            var m = FFMS.mapPicker ? FFMS.mapPicker.measure(boundary) : null;
            var ha = hectares || (m && m.hectares);
            txt = "Boundary drawn (" + boundary.length + " corners" + (ha ? ", about " + ha.toFixed(1) + " ha" : "") + "). Centre " + lat + ", " + lng + ".";
        } else if (lat && lng) txt = "Pin set at " + lat + ", " + lng + ".";
        else txt = "No position set yet.";
        document.getElementById("farmMapNote").textContent = txt;
    }

    document.getElementById("btnPickOnMap").addEventListener("click", function () {
        var b = document.getElementById("farmBoundary").value;
        FFMS.mapPicker.pick({
            lat: document.getElementById("farmLat").value || null,
            lng: document.getElementById("farmLng").value || null,
            boundary: b ? JSON.parse(b) : null
        }, function (r) {
            document.getElementById("farmLat").value = r.lat;
            document.getElementById("farmLng").value = r.lng;
            document.getElementById("farmBoundary").value = r.boundary ? JSON.stringify(r.boundary) : "";
            updateMapNote(r.boundary, r.hectares);
        });
    });

    // ── Fields ────────────────────────────────────────────────────────────────
    window.viewFields = function (farmId) {
        var f = farmStore[farmId]||{};
        selectedFarmId   = farmId;
        selectedFarmName = f.name||("Farm #"+farmId);
        document.getElementById("fieldsSection").style.display = "block";
        document.getElementById("fieldsHeading").textContent = "Fields — " + selectedFarmName;
        document.getElementById("fieldFarmId").value = farmId;
        FFMS.api.get("/farms/" + farmId + "/fields").then(function (fields) {
            allFields = fields || [];
            fieldStore = {};
            allFields.forEach(function (fld) { fieldStore[fld.id] = fld; });
            renderFields(allFields);
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };

    function renderFields(fields) {
        var body = document.getElementById("fieldsBody");
        if (!fields.length) { body.innerHTML = "<tr><td colspan='5' class='state-empty'>No fields for this farm.</td></tr>"; return; }
        var canEdit = p.can("fields", "update");
        body.innerHTML = fields.map(function (fld) {
            var actions = "<td class='actions'><button class='btn-secondary' onclick='openHistory(" + fld.id + ")'>History</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editField(" + fld.id + ")'>Edit</button>";
                if (p.can("fields", "delete")) actions += "<button class='btn-danger' onclick='deleteField(" + fld.id + ")'>Delete</button>";
            }
            actions += "</td>";
            var shape = fld.boundary ? " <span class='badge badge-green' title='Drawn on the map: " + (fld.drawn_ha || 0).toFixed(2) + " ha'>on map</span>" : "";
            return "<tr><td><strong>"+p.escHtml(fld.name)+"</strong>"+shape+"</td><td>"+(parseFloat(fld.size_hectares)||0).toFixed(2)+" ha</td><td>"+p.escHtml(fld.soil_type||"—")+"</td><td>"+(fld.active_crops_count||0)+"</td>"+actions+"</tr>";
        }).join("");
    }

    document.getElementById("btnAddField").addEventListener("click", function () {
        clearFieldForm(); document.getElementById("fieldModalTitle").textContent = "Add Field"; p.openModal("fieldModal");
    });

    window.editField = function (id) {
        var fld = fieldStore[id]; if (!fld) return;
        document.getElementById("fieldId").value     = fld.id;
        document.getElementById("fieldFarmId").value = fld.farm_id;
        document.getElementById("fieldName").value   = fld.name;
        document.getElementById("fieldSize").value   = fld.size_hectares;
        document.getElementById("fieldSoil").value   = fld.soil_type||"Loamy";
        document.getElementById("fieldBoundary").value = fld.boundary ? JSON.stringify(fld.boundary) : "";
        fieldNote(fld.boundary, null);
        document.getElementById("fieldModalTitle").textContent = "Edit Field";
        p.openModal("fieldModal");
    };

    document.getElementById("fieldForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id     = document.getElementById("fieldId").value;
        var farmId = document.getElementById("fieldFarmId").value || selectedFarmId;
        var b = document.getElementById("fieldBoundary").value;
        var payload = { name:document.getElementById("fieldName").value.trim(), size_hectares:parseFloat(document.getElementById("fieldSize").value), soil_type:document.getElementById("fieldSoil").value, boundary: b ? JSON.parse(b) : null };
        var req = id ? FFMS.api.put("/fields/"+id, payload) : FFMS.api.post("/farms/"+farmId+"/fields", payload);
        req.then(function (saved) {
            p.closeModal("fieldModal");
            var warn = saved && saved.warnings && saved.warnings.length ? " " + saved.warnings.join(" ") : "";
            p.showAlert("pageAlert", "Field saved." + warn, warn ? "warning" : "success");
            viewFields(selectedFarmId); loadFarms();
        }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
    });

    window.deleteField = function (id) {
        var fld = fieldStore[id]||{};
        p.confirmDelete("field \""+(fld.name||id)+"\"", function () {
            FFMS.api.delete("/fields/"+id).then(function () { p.showAlert("pageAlert","Field deleted.","success"); viewFields(selectedFarmId); }).catch(function (err) { p.showAlert("pageAlert",err.message,"error"); });
        });
    };

    function clearFieldForm() { ["fieldId","fieldName","fieldSize","fieldBoundary"].forEach(function (i) { document.getElementById(i).value=""; }); document.getElementById("fieldSoil").value="Loamy"; fieldNote(null, null); }

    // ── Drawing a field: the farm boundary and the other fields are shown faintly, the size is measured for you ──
    function fieldNote(boundary, hectares) {
        var el = document.getElementById("fieldMapNote");
        if (boundary && boundary.length >= 3) {
            var ha = hectares || FFMS.mapPicker.measure(boundary).hectares;
            el.textContent = "Drawn on the map: " + boundary.length + " corners, about " + ha.toFixed(2) + " ha. It shows on the farm map.";
        } else el.textContent = "Not drawn yet. Drawing it measures the size for you and puts the field on the farm map.";
    }
    document.getElementById("btnDrawField").addEventListener("click", function () {
        var farm = farmStore[document.getElementById("fieldFarmId").value || selectedFarmId] || {};
        var b = document.getElementById("fieldBoundary").value, me = document.getElementById("fieldId").value;
        var others = allFields.filter(function (f) { return String(f.id) !== String(me) && f.boundary; }).map(function (f) { return { name: f.name, boundary: f.boundary }; });
        var fb = null; try { fb = farm.boundary ? JSON.parse(farm.boundary) : null; } catch (e) {}
        FFMS.mapPicker.pick({ boundary: b ? JSON.parse(b) : null, drawOnly: true, title: "Draw the field: " + (document.getElementById("fieldName").value || "new field"),
                              lat: farm.latitude || null, lng: farm.longitude || null, reference: { farm: fb, fields: others } }, function (r) {
            document.getElementById("fieldBoundary").value = r.boundary ? JSON.stringify(r.boundary) : "";
            if (r.hectares) document.getElementById("fieldSize").value = r.hectares.toFixed(2);
            fieldNote(r.boundary, r.hectares);
        });
    });
    document.getElementById("btnFarmMap").addEventListener("click", function () { if (selectedFarmId) openMap(selectedFarmId); });


    // ── Farm team ─────────────────────────────────────────────────────────────
    var teamFarmId = null;
    var ROLE_LABEL = { farm_owner: "Farm Owner", manager: "Farm Manager", agronomist: "Agronomist", worker: "Farm Worker", accountant: "Accountant", admin: "Administrator" };

    function renderTeam(members) {
        var f = farmStore[teamFarmId] || {};
        var me = p.currentUser() || {};
        var canRemove = p.can("farm_members", "delete") && (me.role === "admin" || String(f.owner_id) === String(me.id));
        document.getElementById("teamList").innerHTML = (members || []).map(function (m) {
            var isOwner = m.relation === "owner";
            return "<li><span class='avatar'>" + p.escHtml((m.name || "?").split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join("").toUpperCase()) + "</span>" +
                "<div class='team-who'><strong>" + p.escHtml(m.name) + "</strong><small>" + p.escHtml(m.email) + "</small></div>" +
                "<span class='badge " + (isOwner ? "badge-green" : "badge-blue") + "'>" + (isOwner ? "Owner" : p.escHtml(ROLE_LABEL[m.role] || m.role)) + "</span>" +
                (!isOwner && canRemove ? "<button class='btn-danger btn-sm' onclick='removeMember(" + m.id + ")'>Remove</button>" : "") + "</li>";
        }).join("") || "<li class='state-empty'>No team members yet.</li>";
    }

    window.openTeam = function (farmId) {
        teamFarmId = farmId;
        var f = farmStore[farmId] || {};
        document.getElementById("teamModalTitle").textContent = "Farm team — " + (f.name || "");
        document.getElementById("teamList").innerHTML = "<li class='state-loading'>Loading…</li>";
        // Only the owner (or an admin) may add people; managers can just see the list
        var me = p.currentUser() || {};
        document.getElementById("teamAddForm").style.display = (p.can("farm_members", "create") && (me.role === "admin" || String(f.owner_id) === String(me.id))) ? "block" : "none";
        p.openModal("teamModal");
        FFMS.api.get("/farms/" + farmId + "/members").then(renderTeam).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };

    document.getElementById("teamAddForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var email = document.getElementById("teamEmail").value.trim();
        FFMS.api.post("/farms/" + teamFarmId + "/members", { email: email }).then(function (members) {
            document.getElementById("teamEmail").value = "";
            renderTeam(members);
            p.showAlert("pageAlert", "Team member added.", "success");
            loadFarms();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.removeMember = function (userId) {
        p.confirmDelete("this person from the farm team", function () {
            FFMS.api.delete("/farms/" + teamFarmId + "/members/" + userId).then(function (members) {
                renderTeam(members); loadFarms();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    // ── The living farm map: every drawn field coloured by what is happening on it ──
    window.openMap = function (farmId) {
        var f = farmStore[farmId] || {};
        document.getElementById("mapModalTitle").textContent = (f.name || "Farm") + " — farm map";
        document.getElementById("mapCaption").textContent = "";
        document.getElementById("mapLegend").innerHTML = "";
        p.openModal("mapModal");
        var frame = document.getElementById("mapFrame");
        frame.innerHTML = "<p class='state-loading'>Loading map…</p>";
        FFMS.api.get("/farms/" + farmId + "/map").then(function (d) {
            FFMS.mapPicker.living(frame, d);
            var S = FFMS.mapPicker.STATUS, used = {};
            (d.fields || []).forEach(function (x) { if (x.boundary) used[x.status] = (used[x.status] || 0) + 1; });
            document.getElementById("mapLegend").innerHTML = Object.keys(S).filter(function (k) { return used[k]; }).map(function (k) {
                return "<span class='lm-key'><i style='background:" + S[k][0] + "'></i>" + p.escHtml(S[k][1]) + " (" + used[k] + ")</span>";
            }).join("");
            var undrawn = (d.fields || []).filter(function (x) { return !x.boundary; }).map(function (x) { return x.name; });
            var cap = d.drawn + " of " + d.total + " field" + (d.total === 1 ? "" : "s") + " drawn. Click a field for its crop, stage, pests and watering.";
            if (undrawn.length) cap += " Not drawn yet: " + undrawn.join(", ") + " (Fields → Edit → Draw the field on the map).";
            if (d.farm && d.farm.lat != null) cap += " GPS " + (+d.farm.lat).toFixed(5) + ", " + (+d.farm.lng).toFixed(5) + ".";
            document.getElementById("mapCaption").textContent = cap;
        }).catch(function (err) { frame.innerHTML = "<p class='state-empty'>" + p.escHtml(err.message) + "</p>"; });
    };

    // ── Field history / crop rotation ─────────────────────────────────────────
    window.openHistory = function (fieldId) {
        var fld = fieldStore[fieldId] || {};
        document.getElementById("historyModalTitle").textContent = "Field history — " + (fld.name || "");
        document.getElementById("historyBody").innerHTML = "<p class='state-loading'>Loading…</p>";
        p.openModal("historyModal");
        FFMS.api.get("/fields/" + fieldId).then(function (data) {
            var crops = data.crops || [];
            if (!crops.length) {
                document.getElementById("historyBody").innerHTML = "<p class='state-empty'>Nothing has been planted on this field yet.</p>";
                return;
            }
            var seq = crops.slice().reverse().map(function (c) { return p.escHtml(c.crop_name); });
            document.getElementById("historyBody").innerHTML =
                "<p class='modal-hint'><strong>Rotation:</strong> " + seq.join(" → ") + "</p>" +
                "<div class='table-wrap' style='box-shadow:none;'><table class='data-table'><thead><tr><th>Crop</th><th>Planted</th><th>Harvested</th><th>Status</th><th>Yield</th></tr></thead><tbody>" +
                crops.map(function (c) {
                    return "<tr><td><strong>" + p.escHtml(c.crop_name) + "</strong>" + (c.variety ? "<div class='cell-sub'>" + p.escHtml(c.variety) + "</div>" : "") + "</td><td>" + p.fmtDate(c.planting_date) +
                        "</td><td>" + p.fmtDate(c.actual_harvest_date) + "</td><td>" + p.statusBadge(c.status) + "</td><td>" +
                        (c.yield_kg ? parseFloat(c.yield_kg).toLocaleString() + " kg" : "—") + "</td></tr>";
                }).join("") + "</tbody></table></div>";
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };

    // ── Search ────────────────────────────────────────────────────────────────
    document.getElementById("farmSearch").addEventListener("input", function () {
        var q = this.value.toLowerCase();
        renderFarms(q ? allFarms.filter(function (f) { return f.name.toLowerCase().includes(q)||(f.location||"").toLowerCase().includes(q); }) : allFarms);
    });

    document.querySelectorAll("[data-close]").forEach(function (btn) { btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); }); });

    loadFarms();
})();
