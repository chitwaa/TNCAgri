/**
 * FFMS Irrigation Page
 * API: /irrigation-systems, /irrigation-schedules
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allSystems = [], systemStore = {};

    // ── Tabs ──────────────────────────────────────────────────────────────────
    document.querySelectorAll(".tab-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var tab = btn.getAttribute("data-tab");
            document.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");
            document.getElementById("tab-systems").style.display   = tab === "systems"   ? "block" : "none";
            document.getElementById("tab-schedules").style.display = tab === "schedules" ? "block" : "none";
            if (tab === "schedules") loadSchedules();
        });
    });

    // ── Fields dropdown (for system modal) ───────────────────────────────────
    function loadFieldsDropdown() {
        FFMS.api.get("/farms").then(function (farms) {
            var fieldRequests = (farms || []).map(function (farm) {
                return FFMS.api.get("/farms/" + farm.id + "/fields").then(function (fields) {
                    return (fields || []).map(function (f) { f._farm_name = farm.name; return f; });
                }).catch(function () { return []; });
            });
            return Promise.all(fieldRequests);
        }).then(function (nested) {
            var fields = [].concat.apply([], nested);
            var sel = document.getElementById("systemFieldId");
            sel.innerHTML = "<option value=''>Select field…</option>";
            fields.forEach(function (f) {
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
    }

    // ── Systems ───────────────────────────────────────────────────────────────
    // System type: a list people can add to (Other + a new name)
    var typeSel = document.getElementById("systemType");
    FFMS.lists.ready().then(function () { FFMS.lists.setup(typeSel, "irrigation_type", { default: "drip" }); });
    function typeLabel(v) { return FFMS.lists.label("irrigation_type", v); }

    function loadSystems() {
        Promise.all([FFMS.api.get("/irrigation-systems"), FFMS.lists.ready()]).then(function (res) {
            var systems = res[0];
            allSystems = systems || [];
            systemStore = {};
            allSystems.forEach(function (s) { systemStore[s.id] = s; });
            populateSystemsDropdown(allSystems);
            renderSystems(allSystems);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("systemsBody").innerHTML =
                "<tr><td colspan='6' class='state-empty'>Failed to load systems.</td></tr>";
        });
    }

    // Load systems on page load
    loadSystems();

    function renderSystems(systems) {
        var body = document.getElementById("systemsBody");
        if (!systems.length) {
            body.innerHTML = "<tr><td colspan='6' class='state-empty'>No irrigation systems found.</td></tr>";
            return;
        }
        var canEdit = p.can("irrigation_systems", "update");
        body.innerHTML = systems.map(function (s) {
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editSystem(" + s.id + ")'>Edit</button>";
                if (p.can("irrigation_systems", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteSystem(" + s.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td>" + p.escHtml(s.field_name || "Field #" + s.field_id) + "</td>" +
                "<td>" + p.escHtml(s.farm_name || "—") + "</td>" +
                "<td><span class='badge badge-blue'>" + p.escHtml(typeLabel(s.type)) + "</span></td>" +
                "<td>" + p.escHtml(s.water_source || "—") + "</td>" +
                "<td>" + p.statusBadge(s.status) + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddSystem").addEventListener("click", function () {
        clearSystemForm();
        loadFieldsDropdown();
        document.getElementById("systemModalTitle").textContent = "Add Irrigation System";
        p.openModal("systemModal");
    });

    window.editSystem = function (id) {
        var s = systemStore[id]; if (!s) return;
        loadFieldsDropdown();
        setTimeout(function() {
            document.getElementById("systemId").value     = s.id;
            document.getElementById("systemFieldId").value= s.field_id;
            FFMS.lists.set(typeSel, s.type);
            document.getElementById("systemSource").value = s.water_source || "";
            document.getElementById("systemStatus").value = s.status;
        }, 100);
        document.getElementById("systemModalTitle").textContent = "Edit Irrigation System";
        p.openModal("systemModal");
    };

    document.getElementById("systemForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("systemId").value;
        var problem = FFMS.lists.problem(typeSel);
        if (problem) { p.showAlert("pageAlert", problem, "error"); return; }
        var payload = Object.assign(FFMS.lists.values(typeSel, "type"), {
            field_id:     parseInt(document.getElementById("systemFieldId").value),
            water_source: document.getElementById("systemSource").value.trim() || null,
            status:       document.getElementById("systemStatus").value
        });
        var req = id ? FFMS.api.put("/irrigation-systems/" + id, payload) : FFMS.api.post("/irrigation-systems", payload);
        req.then(function () {
            if (payload.type_other) FFMS.lists.refresh();
            p.closeModal("systemModal");
            p.showAlert("pageAlert", "System saved.", "success");
            loadSystems();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteSystem = function (id) {
        p.confirmDelete("this irrigation system", function () {
            FFMS.api.delete("/irrigation-systems/" + id).then(function () {
                p.showAlert("pageAlert", "System deleted.", "success");
                loadSystems();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearSystemForm() {
        ["systemId", "systemFieldId", "systemSource"].forEach(function (i) { document.getElementById(i).value = ""; });
        FFMS.lists.set(typeSel, "drip");
        document.getElementById("systemStatus").value = "active";
    }

    // ── Schedules ─────────────────────────────────────────────────────────────
    function populateSystemsDropdown(systems) {
        var sel = document.getElementById("schedSystemId");
        sel.innerHTML = "<option value=''>Select system…</option>";
        systems.forEach(function (s) {
            var opt = document.createElement("option");
            opt.value = s.id;
            opt.textContent = typeLabel(s.type) + " — " + (s.field_name || "Field #" + s.field_id);
            sel.appendChild(opt);
        });
    }

    function loadSchedules() {
        FFMS.api.get("/irrigation-schedules").then(function (schedules) {
            renderSchedules(schedules || []);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("schedulesBody").innerHTML =
                "<tr><td colspan='6' class='state-empty'>Failed to load schedules.</td></tr>";
        });
    }

    function renderSchedules(schedules) {
        var body = document.getElementById("schedulesBody");
        if (!schedules.length) {
            body.innerHTML = "<tr><td colspan='6' class='state-empty'>No schedules found.</td></tr>";
            return;
        }
        body.innerHTML = schedules.map(function (s) {
            return "<tr>" +
                "<td>" + p.fmtDate(s.scheduled_date) + (s.postponed_from ? "<div class='cell-sub' title='" + p.escHtml(s.auto_note || "") + "'>" + FFMS.icon("bolt", 12) + " moved from " + p.fmtDate(s.postponed_from) + " (rain)</div>" : (s.auto_note ? "<div class='cell-sub'>" + p.escHtml(s.auto_note) + "</div>" : "")) + "</td>" +
                "<td>#" + s.system_id + "</td>" +
                "<td>" + (s.duration_minutes || "—") + "</td>" +
                "<td>" + (s.water_used_liters ? parseFloat(s.water_used_liters).toLocaleString() : "—") + "</td>" +
                "<td>" + (s.cost ? p.fmtCurrency(s.cost) : "—") + "</td>" +
                "<td class='actions'><button class='btn-danger' onclick='deleteSchedule(" + s.id + ")'>Delete</button></td>" +
                "</tr>";
        }).join("");
    }

    document.getElementById("btnAddSchedule").addEventListener("click", function () {
        if (!allSystems.length) { p.showAlert("pageAlert", "Add an irrigation system first.", "warning"); return; }
        document.getElementById("schedDate").value = new Date().toISOString().split("T")[0];
        ["schedDuration", "schedWater", "schedCost"].forEach(function (i) { document.getElementById(i).value = ""; });
        p.openModal("scheduleModal");
    });

    document.getElementById("scheduleForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var systemId = document.getElementById("schedSystemId").value;
        var payload = {
            system_id:          parseInt(systemId),
            scheduled_date:     document.getElementById("schedDate").value,
            duration_minutes:   parseInt(document.getElementById("schedDuration").value) || null,
            water_used_liters:  parseFloat(document.getElementById("schedWater").value) || null,
            cost:               parseFloat(document.getElementById("schedCost").value) || null
        };
        FFMS.api.post("/irrigation-schedules", payload).then(function () {
            p.closeModal("scheduleModal");
            p.showAlert("pageAlert", "Schedule added.", "success");
            loadSchedules();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteSchedule = function (id) {
        p.confirmDelete("this schedule", function () {
            FFMS.api.delete("/irrigation-schedules/" + id).then(function () {
                p.showAlert("pageAlert", "Schedule deleted.", "success");
                loadSchedules();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFieldsDropdown();
    loadSystems();
})();
