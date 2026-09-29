/**
 * FFMS User Management Page (Admin only)
 * APIs: /account-requests, /account-requests/{id}/approve,
 *       /account-requests/{id}/reject, /users, /users/{id}
 */
(function () {
    "use strict";

    var currentUser = FFMS.api.getUser();
    var p = FFMS.page;
    var ROLE_LABEL = { admin: "Administrator", farm_owner: "Farm Owner", manager: "Farm Manager", agronomist: "Agronomist", worker: "Farm Worker", accountant: "Accountant" };
    var STAFF = ["manager", "agronomist", "worker", "accountant"];
    var userStore    = {};
    var requestStore = {};

    // ── Tabs ──────────────────────────────────────────────────────────────────
    document.querySelectorAll(".tab-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var tab = btn.getAttribute("data-tab");
            document.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");
            ["requests", "users", "create", "roles"].forEach(function (t) {
                document.getElementById("tab-" + t).style.display = t === tab ? "block" : "none";
            });
            if (tab === "users") loadUsers();
            if (tab === "roles") loadRoles();
        });
    });

    // ── Account Requests ──────────────────────────────────────────────────────
    // Load pending requests on page load
    loadRequests();
    
    function loadRequests() {
        FFMS.api.get("/account-requests?status=pending").then(function (requests) {
            requestStore = {};
            (requests || []).forEach(function (r) { requestStore[r.id] = r; });

            var badge = document.getElementById("requestsBadge");
            if (requests && requests.length > 0) {
                badge.textContent    = requests.length;
                badge.style.display  = "inline-block";
            } else {
                badge.style.display  = "none";
            }

            renderRequests(requests || []);
        }).catch(function (err) {
            p.showAlert("pageAlert", "Failed to load requests: " + err.message, "error");
            document.getElementById("requestsBody").innerHTML =
                "<tr><td colspan='6' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderRequests(requests) {
        var body = document.getElementById("requestsBody");
        if (!requests.length) {
            body.innerHTML = "<tr><td colspan='6' class='state-empty'>No pending account requests.</td></tr>";
            return;
        }
        body.innerHTML = requests.map(function (r) {
            return "<tr>" +
                "<td><strong>" + p.escHtml(r.name) + "</strong></td>" +
                "<td>" + p.escHtml(r.email) + "</td>" +
                "<td>" + p.statusBadge(r.role) + " " + p.escHtml(r.role) + "</td>" +
                "<td>" + p.escHtml(r.phone || "—") + "</td>" +
                "<td>" + p.fmtDate(r.created_at) + "</td>" +
                "<td class='actions'>" +
                    "<button class='btn-primary' onclick='openApprove(" + r.id + ")'>Approve</button>" +
                    "<button class='btn-danger'  onclick='rejectRequest(" + r.id + ")'>Reject</button>" +
                "</td>" +
                "</tr>";
        }).join("");
    }

    document.getElementById("btnRefreshRequests").addEventListener("click", loadRequests);

    // ── Approve modal ─────────────────────────────────────────────────────────
    // Farms an approved staff member can be given; staff see nothing until at least one is ticked.
    var approveFarmsCache = null;
    function loadApproveFarms() {
        var box = document.getElementById("approveFarms");
        function draw(farms) {
            box.innerHTML = farms.length ? farms.map(function (f) {
                return "<label class='check-item'><input type='checkbox' name='approveFarm' value='" + parseInt(f.id, 10) + "'><span>" + p.escHtml(f.name) + "</span></label>";
            }).join("") : "<span class='panel-empty'>No farms exist yet. Create one first, then add this person from the farm's Team button.</span>";
        }
        if (approveFarmsCache) { draw(approveFarmsCache); return; }
        box.innerHTML = "<span class='state-loading'>Loading farms…</span>";
        FFMS.api.get("/farms").then(function (farms) {
            approveFarmsCache = farms || [];
            draw(approveFarmsCache);
        }).catch(function (err) { box.innerHTML = "<span class='panel-empty'>" + p.escHtml(err.message || "Could not load farms.") + "</span>"; });
    }
    document.getElementById("approveRole").addEventListener("change", function () {
        document.getElementById("approveFarmsGroup").style.display = STAFF.indexOf(this.value) !== -1 ? "block" : "none";
    });

    window.openApprove = function (id) {
        var r = requestStore[id]; if (!r) return;
        document.getElementById("approveUserId").value = id;
        document.getElementById("approveRole").value   = r.role || "worker";
        loadApproveFarms();
        document.getElementById("approveFarmsGroup").style.display = STAFF.indexOf(r.role) !== -1 ? "block" : "none";
        document.getElementById("approveUserInfo").innerHTML =
            "<strong>" + p.escHtml(r.name) + "</strong><br>" +
            p.escHtml(r.email) + "<br>" +
            "Requested role: <strong>" + p.escHtml(r.role) + "</strong>";
        p.openModal("approveModal");
    };

    document.getElementById("btnConfirmApprove").addEventListener("click", function () {
        var id   = parseInt(document.getElementById("approveUserId").value);
        var role = document.getElementById("approveRole").value;
        var farmIds = STAFF.indexOf(role) === -1 ? [] : Array.prototype.map.call(
            document.querySelectorAll("#approveFarms input[name=approveFarm]:checked"), function (c) { return parseInt(c.value, 10); });

        FFMS.api.post("/account-requests/" + id + "/approve", { role: role, farm_ids: farmIds })
            .then(function (user) {
                p.closeModal("approveModal");
                p.showAlert("pageAlert", "Account for " + user.email + " approved and activated.", "success");
                loadRequests();
            })
            .catch(function (err) {
                p.showAlert("pageAlert", err.message, "error");
            });
    });

    // ── Roles & Access matrix ─────────────────────────────────────────────────
    var RESOURCE_LABEL = {
        farms: "Farms", fields: "Fields", crops: "Crops", harvests: "Harvest", irrigation_systems: "Irrigation",
        animals: "Livestock", pest_disease_reports: "Pests & disease", weather: "Weather", inventory: "Inventory",
        equipment: "Equipment", warehouses: "Storage", employees: "Labour roster", employee_tasks: "Tasks",
        customers: "Customers", sales_orders: "Sales orders", suppliers: "Suppliers", purchase_orders: "Purchase orders",
        finance_transactions: "Finance", reports: "Reports", users: "User management", audit_logs: "Audit log", farm_members: "Farm team"
    };
    function loadRoles() {
        FFMS.api.get("/security/matrix").then(function (m) {
            var roles = m.roles;
            var head = "<thead><tr><th>Module</th>" + roles.map(function (r) { return "<th>" + p.escHtml(m.role_labels[r] || r) + "</th>"; }).join("") + "</tr></thead>";
            var rows = Object.keys(RESOURCE_LABEL).map(function (res) {
                return "<tr><td><strong>" + RESOURCE_LABEL[res] + "</strong></td>" + roles.map(function (r) {
                    var row = (m.permissions[r] || {})[res] || {};
                    var flags = [];
                    if (row.view) flags.push("V");
                    if (row.create) flags.push("C");
                    if (row.update) flags.push("E");
                    if (row.delete) flags.push("D");
                    if (res === "reports") flags = (m.permissions[r]._reports && Object.keys(m.permissions[r]._reports).filter(function (k) { return m.permissions[r]._reports[k]; }).length) ? ["V"] : [];
                    return "<td>" + (flags.length ? "<span class='perm'>" + flags.join(" ") + "</span>" : "<span class='perm none'>—</span>") + "</td>";
                }).join("") + "</tr>";
            }).join("");
            document.getElementById("rolesMatrix").innerHTML = head + "<tbody>" + rows + "</tbody>";
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    }

    // ── Reject ────────────────────────────────────────────────────────────────
    window.rejectRequest = function (id) {
        var r = requestStore[id] || {};
        p.confirmDelete("account request from " + (r.email || "#" + id), function () {
            FFMS.api.post("/account-requests/" + id + "/reject", {})
                .then(function () {
                    p.showAlert("pageAlert", "Request rejected and removed.", "success");
                    loadRequests();
                })
                .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    // ── Active Users ──────────────────────────────────────────────────────────
    function loadUsers() {
        var search = document.getElementById("userSearch").value.trim();
        var role   = document.getElementById("userRoleFilter").value;
        var parts  = [];
        if (search) parts.push("search=" + encodeURIComponent(search));
        if (role)   parts.push("role="   + encodeURIComponent(role));
        var qs = parts.length ? "?" + parts.join("&") : "";

        FFMS.api.get("/users" + qs).then(function (users) {
            userStore = {};
            (users || []).forEach(function (u) { userStore[u.id] = u; });
            renderUsers(users || []);
        }).catch(function (err) {
            p.showAlert("pageAlert", "Failed to load users: " + err.message, "error");
            document.getElementById("usersBody").innerHTML =
                "<tr><td colspan='6' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function renderUsers(users) {
        var body = document.getElementById("usersBody");
        if (!users.length) {
            body.innerHTML = "<tr><td colspan='6' class='state-empty'>No users found.</td></tr>";
            return;
        }
        body.innerHTML = users.map(function (u) {
            var isSelf   = u.id === currentUser.id;
            var statusBadge = parseInt(u.active)
                ? "<span class='badge badge-green'>Active</span>"
                : "<span class='badge badge-red'>Disabled</span>";
            var actions = "<td class='actions'>" +
                "<button class='btn-edit' onclick='editUser(" + u.id + ")'>Edit</button>";
            if (!isSelf) {
                actions += "<button class='btn-danger' onclick='deleteUser(" + u.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + p.escHtml(u.name) + "</strong>" + (isSelf ? " <em>(you)</em>" : "") + "</td>" +
                "<td>" + p.escHtml(u.email) + "</td>" +
                "<td>" + p.statusBadge(u.role) + " " + p.escHtml(ROLE_LABEL[u.role] || u.role) + "</td>" +
                "<td>" + (u.role === "admin" ? "<span class='cell-sub'>All farms</span>" : p.escHtml(u.farm_names || "None assigned")) + "</td>" +
                "<td>" + statusBadge + "</td>" +
                "<td>" + p.fmtDate(u.created_at) + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("userSearch").addEventListener("input", loadUsers);
    document.getElementById("userRoleFilter").addEventListener("change", loadUsers);

    // ── Edit user ─────────────────────────────────────────────────────────────
    window.editUser = function (id) {
        var u = userStore[id]; if (!u) return;
        document.getElementById("editUserId").value  = u.id;
        document.getElementById("editName").value    = u.name;
        document.getElementById("editRole").value    = u.role;
        document.getElementById("editActive").value  = String(u.active);
        document.getElementById("editPassword").value= "";
        p.openModal("editUserModal");
    };

    document.getElementById("editUserForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id      = parseInt(document.getElementById("editUserId").value);
        var payload = {
            name:   document.getElementById("editName").value.trim(),
            role:   document.getElementById("editRole").value,
            active: parseInt(document.getElementById("editActive").value)
        };
        var pwd = document.getElementById("editPassword").value;
        if (pwd) payload.password = pwd;

        FFMS.api.put("/users/" + id, payload)
            .then(function (u) {
                p.closeModal("editUserModal");
                p.showAlert("pageAlert", "User " + u.email + " updated.", "success");
                loadUsers();
            })
            .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    // ── Delete user ───────────────────────────────────────────────────────────
    window.deleteUser = function (id) {
        var u = userStore[id] || {};
        p.confirmDelete("user " + (u.email || "#" + id), function () {
            FFMS.api.delete("/users/" + id)
                .then(function () {
                    p.showAlert("pageAlert", "User deleted.", "success");
                    loadUsers();
                })
                .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    // ── Create user ───────────────────────────────────────────────────────────
    document.getElementById("createUserForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var payload = {
            name:     document.getElementById("newName").value.trim(),
            email:    document.getElementById("newEmail").value.trim(),
            password: document.getElementById("newPassword").value,
            role:     document.getElementById("newRole").value
        };
        FFMS.api.post("/users", payload)
            .then(function (u) {
                p.showAlert("pageAlert", "User " + u.email + " created successfully.", "success");
                document.getElementById("createUserForm").reset();
                // Switch to users tab to show them
                document.querySelector('[data-tab="users"]').click();
            })
            .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    // ── Modal close & init ────────────────────────────────────────────────────
    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    // Start on requests tab
    loadRequests();

})();
