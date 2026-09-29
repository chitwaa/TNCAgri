/**
 * FFMS Labour — employees, task allocation, payroll (staff view) and "my work" (worker view)
 * API: /employees, /employees/{id}/attendance, /employee-tasks, /labour/payroll, /my/work
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var esc = p.escHtml;
    var allEmps = [], empStore = {};

    function today() { return new Date().toISOString().split("T")[0]; }
    function val(id) { return document.getElementById(id).value; }

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    // The API decides what a role may see; the UI just picks the matching view.
    var staffMode = p.can("employees", "list");
    document.getElementById(staffMode ? "staffView" : "workerView").style.display = "block";

    // ═══════════════════════════ WORKER VIEW ═══════════════════════════
    function loadMyWork() {
        FFMS.api.get("/my/work").then(function (d) {
            var box = document.getElementById("myTasks");
            if (!d.linked) {
                box.innerHTML = "<p class='panel-empty'>Your login isn't linked to an employee record yet. Ask your farm manager to link it (Labour &rarr; Edit employee &rarr; Linked login account).</p>";
                document.getElementById("myAttendance").innerHTML = "";
                document.getElementById("btnCheckIn").style.display = "none";
                return;
            }
            var pending = d.tasks.filter(function (t) { return t.status !== "done"; });
            document.getElementById("myPending").textContent = pending.length;
            document.getElementById("myDone").textContent = d.tasks.length - pending.length;
            var month = today().slice(0, 7);
            document.getElementById("myPresent").textContent = d.attendance.filter(function (a) { return a.status === "present" && String(a.date).indexOf(month) === 0; }).length;

            box.innerHTML = d.tasks.length ? "<ul class='task-list'>" + d.tasks.map(function (t) {
                var done = t.status === "done";
                return "<li class='" + (done ? "is-done" : "") + "'><span>" + esc(t.description) + "<small>Due " + p.fmtDate(t.date) + "</small></span>" +
                    (done ? "<span class='badge badge-green'>Done</span>" : "<button class='btn-secondary btn-sm' data-done='" + t.id + "'>Mark done</button>") + "</li>";
            }).join("") + "</ul>" : "<p class='panel-empty'>No tasks assigned to you.</p>";
            box.querySelectorAll("[data-done]").forEach(function (b) {
                b.addEventListener("click", function () {
                    b.disabled = true;
                    FFMS.api.put("/employee-tasks/" + b.getAttribute("data-done"), { status: "done" })
                        .then(loadMyWork).catch(function (err) { b.disabled = false; p.showAlert("pageAlert", err.message, "error"); });
                });
            });

            document.getElementById("myAttendance").innerHTML = d.attendance.length ? "<ul class='task-list'>" + d.attendance.slice(0, 10).map(function (a) {
                return "<li><span>" + p.fmtDate(a.date) + "</span>" + p.statusBadge(a.status) + "</li>";
            }).join("") + "</ul>" : "<p class='panel-empty'>No attendance recorded yet.</p>";

            var btn = document.getElementById("btnCheckIn");
            btn.onclick = function () {
                btn.disabled = true;
                FFMS.api.post("/employees/" + d.employees[0].id + "/attendance", { date: today(), status: "present" })
                    .then(function () { p.showAlert("pageAlert", "Marked present for today.", "success"); loadMyWork(); })
                    .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); })
                    .then(function () { btn.disabled = false; });
            };
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    }

    if (!staffMode) { loadMyWork(); return; }

    // ═══════════════════════════ STAFF VIEW ═══════════════════════════
    // ── Tabs ──
    document.querySelectorAll(".tab-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var tab = btn.getAttribute("data-tab");
            document.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");
            ["team", "tasks", "payroll"].forEach(function (t) { document.getElementById("tab-" + t).style.display = t === tab ? "block" : "none"; });
            if (tab === "tasks") loadTasks();
            if (tab === "payroll") loadPayroll();
        });
    });

    // ── Team ──
    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("empFarmId", farms || [], "id", "name", "Select farm…");
            p.populateSelect("payFarm", farms || [], "id", "name", "Select farm…");
            var cur = FFMS.api.getFarmId() || ((farms || [])[0] && farms[0].id);
            if (cur) document.getElementById("payFarm").value = cur;
            document.getElementById("payFarmWrap").style.display = (farms || []).length > 1 ? "inline-flex" : "none";
        }).catch(function () {});
    }

    function loadEmployees() {
        var search = val("empSearch").trim();
        FFMS.api.get("/employees" + (search ? "?search=" + encodeURIComponent(search) : "")).then(function (emps) {
            allEmps = emps || [];
            empStore = {};
            allEmps.forEach(function (e) { empStore[e.id] = e; });
            var present = allEmps.filter(function (e) { return e.today_attendance === "present"; }).length;
            var tasks   = allEmps.reduce(function (sum, e) { return sum + (parseInt(e.pending_tasks_count) || 0); }, 0);
            document.getElementById("sumEmp").textContent     = allEmps.length;
            document.getElementById("sumPresent").textContent = present;
            document.getElementById("sumTasks").textContent   = tasks;
            renderEmps(allEmps);
            p.populateSelect("taskEmployee", allEmps, "id", "name", "Select employee…", function (e) { return [e.role, e.farm_name].filter(Boolean).join(" · "); });
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("empBody").innerHTML = "<tr><td colspan='9' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderEmps(emps) {
        var body = document.getElementById("empBody");
        if (!emps.length) { body.innerHTML = "<tr><td colspan='9' class='state-empty'>No employees found.</td></tr>"; return; }
        var canEdit = p.can("employees", "update");
        body.innerHTML = emps.map(function (e) {
            var todayBadge = e.today_attendance ? p.statusBadge(e.today_attendance) : "<span class='badge badge-grey'>—</span>";
            var actions = "<td class='actions'>";
            if (p.can("employee_attendance", "create")) actions += "<button class='btn-secondary' onclick='logAttend(" + e.id + ")'>Attendance</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editEmp(" + e.id + ")'>Edit</button>";
                if (p.can("employees", "delete")) actions += "<button class='btn-danger' onclick='deleteEmp(" + e.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + esc(e.name) + "</strong>" + (e.user_id ? " <span class='badge badge-blue' title='Has a login'>login</span>" : "") + "</td>" +
                "<td>" + esc(e.role || "—") + "</td>" +
                "<td>" + esc(e.phone || "—") + "</td>" +
                "<td>" + (e.wage_rate ? p.fmtCurrency(e.wage_rate) : "—") + "</td>" +
                "<td>" + esc(e.wage_type || "—") + "</td>" +
                "<td>" + esc(e.farm_name || "—") + "</td>" +
                "<td>" + todayBadge + "</td>" +
                "<td>" + (e.pending_tasks_count || 0) + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    // Linked-login choices come from the selected farm's team
    function loadLinkable(farmId, selected) {
        var sel = document.getElementById("empUserId");
        sel.innerHTML = "<option value=''>None — no login</option>";
        if (!farmId) return;
        FFMS.api.get("/farms/" + farmId + "/members").then(function (members) {
            (members || []).filter(function (m) { return m.relation === "member"; }).forEach(function (m) {
                var o = document.createElement("option");
                o.value = m.id; o.textContent = m.name;
                o.setAttribute("data-meta", m.email + " · " + m.role);
                sel.appendChild(o);
            });
            if (selected) sel.value = selected;
        }).catch(function () {});
    }
    document.getElementById("empFarmId").addEventListener("change", function () { loadLinkable(this.value, ""); });

    document.getElementById("btnAddEmp").addEventListener("click", function () {
        clearForm(); document.getElementById("empModalTitle").textContent = "Add Employee"; p.openModal("empModal");
    });

    window.editEmp = function (id) {
        var e = empStore[id]; if (!e) return;
        document.getElementById("empId").value = e.id;
        document.getElementById("empFarmId").value = e.farm_id;
        document.getElementById("empName").value = e.name;
        document.getElementById("empRole").value = e.role || "";
        document.getElementById("empPhone").value = e.phone || "";
        document.getElementById("empWage").value = e.wage_rate || "";
        document.getElementById("empWageType").value = e.wage_type || "monthly";
        loadLinkable(e.farm_id, e.user_id || "");
        document.getElementById("empModalTitle").textContent = "Edit Employee";
        p.openModal("empModal");
    };

    document.getElementById("empForm").addEventListener("submit", function (ev) {
        ev.preventDefault();
        var id = val("empId");
        var payload = {
            farm_id:   parseInt(val("empFarmId"), 10),
            name:      val("empName").trim(),
            role:      val("empRole").trim() || "Field Assistant",
            phone:     val("empPhone").trim() || null,
            wage_rate: val("empWage") || null,
            wage_type: val("empWageType"),
            user_id:   val("empUserId") ? parseInt(val("empUserId"), 10) : null
        };
        var req = id ? FFMS.api.put("/employees/" + id, payload) : FFMS.api.post("/employees", payload);
        req.then(function () {
            p.closeModal("empModal"); p.showAlert("pageAlert", "Employee saved.", "success"); loadEmployees();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteEmp = function (id) {
        p.confirmDelete("this employee", function () {
            FFMS.api.delete("/employees/" + id).then(function () {
                p.showAlert("pageAlert", "Employee deleted.", "success"); loadEmployees();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    window.logAttend = function (empId) {
        var e = empStore[empId] || {};
        document.getElementById("attendEmpId").value = empId;
        document.getElementById("attendEmpName").textContent = "Employee: " + (e.name || "#" + empId);
        document.getElementById("attendDate").value = today();
        document.getElementById("attendStatus").value = "present";
        p.openModal("attendModal");
    };

    document.getElementById("attendForm").addEventListener("submit", function (ev) {
        ev.preventDefault();
        FFMS.api.post("/employees/" + val("attendEmpId") + "/attendance", { date: val("attendDate"), status: val("attendStatus") }).then(function () {
            p.closeModal("attendModal"); p.showAlert("pageAlert", "Attendance logged.", "success"); loadEmployees();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    function clearForm() {
        ["empId", "empFarmId", "empName", "empRole", "empPhone", "empWage"].forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("empWageType").value = "monthly";
        document.getElementById("empUserId").innerHTML = "<option value=''>None — no login</option>";
    }
    document.getElementById("empSearch").addEventListener("input", loadEmployees);

    // ── Tasks ──
    function loadTasks() {
        var status = val("taskStatus");
        FFMS.api.get("/employee-tasks" + (status ? "?status=" + status : "")).then(function (tasks) {
            var body = document.getElementById("taskBody");
            var canUpdate = p.can("employee_tasks", "update");
            body.innerHTML = (tasks || []).length ? tasks.map(function (t) {
                var done = t.status === "done";
                return "<tr><td>" + p.fmtDate(t.date) + "</td><td><strong>" + esc(t.employee_name) + "</strong></td><td>" + esc(t.description) + "</td><td>" + esc(t.farm_name) + "</td>" +
                    "<td>" + p.statusBadge(done ? "done" : "pending") + "</td><td class='actions'>" +
                    (canUpdate ? "<button class='btn-secondary' onclick='setTask(" + t.id + ",\"" + (done ? "pending" : "done") + "\")'>" + (done ? "Reopen" : "Mark done") + "</button>" : "") + "</td></tr>";
            }).join("") : "<tr><td colspan='6' class='state-empty'>No tasks.</td></tr>";
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    }
    document.getElementById("taskStatus").addEventListener("change", loadTasks);
    window.setTask = function (id, status) {
        FFMS.api.put("/employee-tasks/" + id, { status: status }).then(function () { loadTasks(); loadEmployees(); })
            .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };
    document.getElementById("btnAddTask").addEventListener("click", function () {
        document.getElementById("taskEmployee").value = "";
        document.getElementById("taskDate").value = today();
        document.getElementById("taskDesc").value = "";
        p.openModal("taskModal");
    });
    document.getElementById("taskForm").addEventListener("submit", function (ev) {
        ev.preventDefault();
        FFMS.api.post("/employees/" + val("taskEmployee") + "/tasks", { date: val("taskDate"), description: val("taskDesc").trim() }).then(function () {
            p.closeModal("taskModal"); p.showAlert("pageAlert", "Task assigned.", "success"); loadTasks(); loadEmployees();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    // ── Payroll ──
    document.getElementById("payMonth").value = today().slice(0, 7);
    document.getElementById("payMonth").addEventListener("change", loadPayroll);
    document.getElementById("payFarm").addEventListener("change", loadPayroll);

    function loadPayroll() {
        var qs = "?month=" + encodeURIComponent(val("payMonth"));
        if (val("payFarm")) qs += "&farm_id=" + encodeURIComponent(val("payFarm"));
        FFMS.api.get("/labour/payroll" + qs).then(function (d) {
            document.getElementById("payTotal").textContent = p.fmtCurrency(d.total);
            document.getElementById("payCount").textContent = d.rows.length;
            document.getElementById("payNote").textContent = d.note;
            document.getElementById("payBody").innerHTML = d.rows.length ? d.rows.map(function (r) {
                return "<tr><td><strong>" + esc(r.name) + "</strong><div class='cell-sub'>" + esc(r.role || "") + "</div></td><td>" + esc(r.farm_name) + "</td>" +
                    "<td>" + esc(r.wage_type || "—") + "</td><td>" + (r.wage_rate ? p.fmtCurrency(r.wage_rate) : "—") + "</td>" +
                    "<td>" + r.present_days + "</td><td>" + r.half_days + "</td><td>" + r.absent_days + "</td><td><strong>" + p.fmtCurrency(r.gross_pay) + "</strong></td></tr>";
            }).join("") : "<tr><td colspan='8' class='state-empty'>No employees.</td></tr>";
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    }

    document.getElementById("btnPostPayroll").addEventListener("click", function () {
        var farm = val("payFarm") || FFMS.api.getFarmId();
        if (!farm) { p.showAlert("pageAlert", "Choose a farm first.", "error"); return; }
        if (!window.confirm("Record " + val("payMonth") + " payroll as an expense in Finance? This can only be done once per farm per month.")) return;
        FFMS.api.post("/labour/payroll/post", { month: val("payMonth"), farm_id: parseInt(farm, 10) }).then(function (r) {
            p.showAlert("pageAlert", r.message, "success");
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    loadFarms();
    loadEmployees();
})();
