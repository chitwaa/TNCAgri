/**
 * FFMS Audit Log & Backup (admin) — GET /audit-logs, GET /admin/backup
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var esc = p.escHtml;
    var timer = null;

    function tone(action) {
        if (/FAILED|DENIED|BLOCKED|REJECT/.test(action)) return "badge-red";
        if (/DELETE|REMOVE/.test(action)) return "badge-yellow";
        if (/LOGIN_SUCCESS|APPROVED|CREATE|ADD/.test(action)) return "badge-green";
        return "badge-blue";
    }

    function load() {
        var parts = [];
        var q = document.getElementById("auditSearch").value.trim();
        var from = document.getElementById("auditFrom").value;
        var to = document.getElementById("auditTo").value;
        if (q)    parts.push("action=" + encodeURIComponent(q));
        if (from) parts.push("from="   + encodeURIComponent(from));
        if (to)   parts.push("to="     + encodeURIComponent(to));

        FFMS.api.get("/audit-logs" + (parts.length ? "?" + parts.join("&") : "")).then(function (rows) {
            rows = rows || [];
            document.getElementById("sumEvents").textContent  = rows.length;
            document.getElementById("sumFailed").textContent  = rows.filter(function (r) { return r.action === "LOGIN_FAILED"; }).length;
            document.getElementById("sumDenied").textContent  = rows.filter(function (r) { return /DENIED|BLOCKED/.test(r.action); }).length;
            document.getElementById("sumDeletes").textContent = rows.filter(function (r) { return /DELETE/.test(r.action); }).length;

            document.getElementById("auditBody").innerHTML = rows.length ? rows.map(function (r) {
                return "<tr>" +
                    "<td style='white-space:nowrap;'>" + esc(r.timestamp) + "</td>" +
                    "<td>" + (r.user_name ? "<strong>" + esc(r.user_name) + "</strong><div class='cell-sub'>" + esc(r.user_role || "") + "</div>" : "<span class='cell-sub'>Anonymous / system</span>") + "</td>" +
                    "<td><span class='badge " + tone(r.action) + "'>" + esc(String(r.action).replace(/_/g, " ")) + "</span></td>" +
                    "<td>" + esc(r.details || "—") + "</td>" +
                    "<td class='cell-sub'>" + esc(r.ip_address || "—") + "</td></tr>";
            }).join("") : "<tr><td colspan='5' class='state-empty'>No events match.</td></tr>";
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("auditBody").innerHTML = "<tr><td colspan='5' class='state-empty'>Could not load the audit log.</td></tr>";
        });
    }

    ["auditFrom", "auditTo"].forEach(function (id) { document.getElementById(id).addEventListener("change", load); });
    document.getElementById("auditSearch").addEventListener("input", function () { clearTimeout(timer); timer = setTimeout(load, 300); });
    document.getElementById("btnAuditReset").addEventListener("click", function () {
        ["auditSearch", "auditFrom", "auditTo"].forEach(function (id) { document.getElementById(id).value = ""; });
        load();
    });

    document.getElementById("btnBackup").addEventListener("click", function () {
        var btn = this;
        btn.disabled = true;
        FFMS.api.download("/admin/backup", "ffms-backup.sql").then(function () {
            p.showAlert("pageAlert", "Backup downloaded. Keep it somewhere safe.", "success");
            load();
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
        }).then(function () { btn.disabled = false; });
    });

    load();

    // ── Tamper evidence: walk the hash chain on the server ─────────────────────
    function verify() {
        var box = document.getElementById("auditIntegrity"), btn = document.getElementById("btnVerify");
        btn.disabled = true; box.style.display = ""; box.className = "wx-banner"; box.textContent = "Checking every entry…";
        FFMS.api.get("/audit-logs/verify").then(function (v) {
            if (v.intact) {
                box.className = "wx-banner ok";
                box.innerHTML = "<strong>Intact.</strong> All " + Number(v.checked).toLocaleString() + " entries are exactly as they were written and none is missing" +
                    (v.anchor ? " (anchored daily, last at entry #" + v.anchor.id + ", " + esc(v.anchor.at) + ")" : "") + ". Checked " + esc(v.checked_at) + ".";
            } else {
                box.className = "wx-banner warn";
                box.innerHTML = "<strong>Problem found.</strong> " + esc(v.problem.message) + " Entries before it check out (" + Number(v.checked).toLocaleString() + "). Keep a backup and find out who had database access.";
            }
        }).catch(function (e) { box.className = "wx-banner warn"; box.textContent = e.message; })
          .then(function () { btn.disabled = false; });
    }
    var vb = document.getElementById("btnVerify");
    if (vb) { if (!p.can("audit_logs", "list")) vb.style.display = "none"; else vb.addEventListener("click", verify); }
})();
