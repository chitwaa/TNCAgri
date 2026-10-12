/**
 * FFMS Page Common
 * Shared by every module page: auth guard, permission-driven navigation, page access guard,
 * topbar (user chip, farm switcher, alerts badge) and the FFMS.page helper set.
 * Loaded after api.js and before the page-specific script.
 *
 * Permissions come from the server's RBAC matrix (GET /auth/permissions, cached at login).
 * The API enforces them regardless - this file only makes the UI honest about what will work.
 */

(function (global) {
    "use strict";

    // ── Auth guard ────────────────────────────────────────────────────────────
    if (!window.FFMS || !FFMS.api.requireAuth()) { window.FFMS_BLOCKED = true; return; }

    var api  = FFMS.api;
    var user = api.getUser();

    // Session from before role permissions existed: fetch them once, then reload.
    if (!api.getPermissions()) {
        window.FFMS_BLOCKED = true;
        var permTries = 0;
        (function loadPerms() {
            api.loadPermissions().then(function () { window.location.reload(); }).catch(function (err) {
                // Only a rejected session ends the session. A dropped connection must not sign you out.
                if (err && err.status === 401) {
                    api.removeToken();
                    window.location.href = "login.php?expired=1&why=" + encodeURIComponent(err.code || "401");
                    return;
                }
                permTries += 1;
                if (permTries < 4) { setTimeout(loadPerms, 1500 * permTries); return; }
                var bar = document.createElement("div");
                bar.setAttribute("role", "alert");
                bar.style.cssText = "position:fixed;top:0;left:0;right:0;z-index:9999;padding:12px 16px;background:#fdecea;color:#7a1f14;font:600 14px Inter,system-ui,sans-serif;text-align:center";
                bar.innerHTML = escHtml((err && err.message) || "Cannot reach the server.") + " &nbsp; <a href=\"\" style=\"color:inherit\">Try again</a>";
                document.body.appendChild(bar);
            });
        })();
        return;
    }

    var ROLE_LABELS = {
        admin: "Administrator", farm_owner: "Farm Owner", manager: "Farm Manager",
        agronomist: "Agronomist", worker: "Farm Worker", accountant: "Accountant"
    };
    var linked = (sessionStorage.getItem("ffms_linked") || localStorage.getItem("ffms_linked")) === "1";

    /** May the current role open a page/module? Labour also opens for a worker linked to an employee record. */
    function canView(resource) {
        if (resource === "employees|my_work") return api.can("employees") || (api.can("my_work") && linked);
        return api.can(resource);
    }

    // ── Navigation: show only what this role may open ────────────────────────
    document.querySelectorAll(".nav-link[data-resource]").forEach(function (a) {
        var res = a.getAttribute("data-resource");
        var ok = canView(res);
        a.classList.toggle("is-allowed", ok);
        var alt = a.getAttribute("data-alt-label");
        if (ok && alt && !api.can("employees")) {
            var lab = a.querySelector(".nav-label");
            if (lab) lab.textContent = alt;
            if (a.hasAttribute("title")) a.setAttribute("title", alt);
        }
    });
    document.querySelectorAll("[data-nav-group]").forEach(function (g) {
        // a dock group's pages live in its list (data-flyout), outside the button itself
        var scope = document.getElementById(g.getAttribute("data-flyout") || "") || g;
        g.classList.toggle("is-empty", !scope.querySelector(".nav-link.is-allowed"));
    });

    // ── Page guard: a role that may not view this page never gets its scripts ──
    var pageResource = document.body.getAttribute("data-page-resource");
    if (pageResource && !canView(pageResource)) {
        window.FFMS_BLOCKED = true;
        var main = document.querySelector(".dashboard-content");
        if (main) {
            main.innerHTML =
                "<div class='access-denied'>" +
                "<div class='access-denied-icon'>" + FFMS.icon("lock", 26) + "</div>" +
                "<h2>You don't have access to this page</h2>" +
                "<p>Your role (" + (ROLE_LABELS[user && user.role] || (user && user.role) || "unknown") + ") is not permitted to view this section. " +
                "If you think this is a mistake, ask a farm owner or administrator.</p>" +
                "<a class='btn-primary' href='dashboard.php'>Back to dashboard</a></div>";
        }
    }

    // ── Elements gated by data-can="resource:action" (e.g. Add buttons) ───────
    document.querySelectorAll("[data-can]").forEach(function (el) {
        var parts = el.getAttribute("data-can").split(":");
        if (!api.can(parts[0], parts[1] || "view")) el.classList.add("is-forbidden");
    });

    // ── Account menu: user name and role ────────────────────────────────────────────────────
    var nameEl = document.getElementById("topbarUserName");
    var roleEl = document.getElementById("topbarUserRole");
    var avEl   = document.getElementById("userAvatar");
    if (user) {
        if (nameEl) nameEl.textContent = user.name;
        if (roleEl) roleEl.textContent = ROLE_LABELS[user.role] || user.role;
        if (avEl)   avEl.textContent = (user.name || "?").split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join("").toUpperCase();
    }

    // ── Topbar: farm switcher (scopes every list to one farm) ─────────────────
    (function () {
        var farms = api.getFarms();
        var box = document.getElementById("farmSwitch");
        var sel = document.getElementById("farmSelect");
        if (!box || !sel || !farms.length) return;

        var current = api.getFarmId();
        if (current && !farms.some(function (f) { return String(f.id) === String(current); })) {
            api.setFarmId(""); current = "";
        }
        sel.innerHTML = (farms.length > 1 ? "<option value=''>All my farms</option>" : "") +
            farms.map(function (f) {
                return "<option value='" + f.id + "'>" + String(f.name).replace(/&/g, "&amp;").replace(/</g, "&lt;") + "</option>";
            }).join("");
        sel.value = current || (farms.length === 1 ? String(farms[0].id) : "");
        if (farms.length === 1) sel.disabled = true;
        box.style.display = "flex";
        sel.addEventListener("change", function () {
            api.setFarmId(sel.value);
            window.location.reload();
        });
    })();

    // ── Keep permissions honest: refresh in the background, reload if they changed ──
    (function () {
        var before = JSON.stringify(api.getPermissions()) + JSON.stringify(api.getFarms());
        api.loadPermissions().then(function () {
            var after = JSON.stringify(api.getPermissions()) + JSON.stringify(api.getFarms());
            if (after !== before) window.location.reload();
        }).catch(function () {});
    })();

    // ── Admin: pending account requests badge ─────────────────────────────────
    if (api.can("account_requests", "list")) {
        api.get("/account-requests?status=pending").then(function (requests) {
            var count = Array.isArray(requests) ? requests.length : 0;
            if (count > 0) {
                var userLink = document.querySelector('.fly-item[href="users.php"]');
                if (userLink) userLink.insertAdjacentHTML("beforeend", "<span class='notif-badge dock-dot' title='Pending account requests'>" + count + "</span>");
            }
        }).catch(function () {});
    }

    // ── Notification badge (unread count) ─────────────────────────────────────
    api.get("/notifications").then(function (result) {
        var count = (result && result.unread_count != null) ? result.unread_count : 0;
        var badge = document.getElementById("notifBadge");
        if (badge) {
            badge.textContent = count > 99 ? "99+" : count;
            badge.style.display = count > 0 ? "inline-block" : "none";
        }
        // The Autopilot normally runs from the scheduler. When it has fallen behind, this page asks it to catch up in
        // a separate request (at most once every 15 minutes from this browser), so nobody waits for it.
        if (result && result.autopilot_due) {
            var last = 0;
            try { last = parseInt(sessionStorage.getItem("ffms_ap_tick") || "0", 10) || 0; } catch (e) {}
            if (Date.now() - last > 15 * 60 * 1000) {
                try { sessionStorage.setItem("ffms_ap_tick", String(Date.now())); } catch (e) {}
                api.post("/autopilot/tick", {}).catch(function () {});
            }
        }
    }).catch(function () {});

    // ── Date label ────────────────────────────────────────────────────────────
    var dateLabel = document.getElementById("currentDate");
    if (dateLabel) {
        dateLabel.textContent = new Date().toLocaleDateString("en-GB", {
            weekday: "long", year: "numeric", month: "long", day: "numeric"
        });
    }

    // ── Highlight active nav link ─────────────────────────────────────────────
    var currentPage = window.location.pathname.split("/").pop();
    document.querySelectorAll(".nav-link").forEach(function (a) {
        a.classList.toggle("is-active", a.getAttribute("href") === currentPage);
    });

    // ── Logout ────────────────────────────────────────────────────────────────
    var logoutLink = document.getElementById("logoutLink");
    if (logoutLink) {
        logoutLink.addEventListener("click", function (e) {
            e.preventDefault();
            if (window.confirm("Do you want to log out of TNC Agri?")) {
                api.post("/auth/logout").catch(function () {});
                api.removeToken();
                window.location.href = "login.php";
            }
        });
    }

    // ── Expose helpers on global FFMS.page ───────────────────────────────────

    function escHtml(str) {
        return String(str == null ? "" : str)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;");
    }

    function fmtDate(dateStr) {
        if (!dateStr) return "—";
        var d = new Date(dateStr);
        if (isNaN(d)) return dateStr;
        return d.toLocaleDateString("en-GB");
    }

    function fmtCurrency(n) {
        return "K " + Number(n || 0).toLocaleString("en-GB", {
            minimumFractionDigits: 2, maximumFractionDigits: 2
        });
    }

    function fmtNum(n) {
        if (n === null || n === undefined) return "—";
        return Number(n).toLocaleString();
    }

    /** Show an inline page alert (error/success/warning). */
    function showAlert(containerId, message, type) {
        var el = document.getElementById(containerId);
        if (!el) return;
        el.className = "page-alert " + (type || "error");
        el.textContent = message;
        el.style.display = "block";
        setTimeout(function () {
            el.style.display = "none";
        }, 5000);
    }

    /** Generic modal open/close. */
    function openModal(overlayId) {
        var el = document.getElementById(overlayId);
        if (el) el.classList.add("is-open");
    }

    function closeModal(overlayId) {
        var el = document.getElementById(overlayId);
        if (el) el.classList.remove("is-open");
    }

    /** Populate a <select> from an array: [{id, name}] */
    function populateSelect(selectId, items, valueKey, labelKey, placeholder, metaFn) {
        var sel = document.getElementById(selectId);
        if (!sel) return;
        sel.innerHTML = "<option value=\"\">" + escHtml(placeholder || "Select…") + "</option>";
        (items || []).forEach(function (item) {
            var opt = document.createElement("option");
            opt.value = item[valueKey];
            opt.textContent = item[labelKey];
            var meta = metaFn ? metaFn(item) : "";
            if (meta) opt.setAttribute("data-meta", meta);
            sel.appendChild(opt);
        });
    }

    /** Create a status badge element string. */
    function badge(text, cls) {
        return "<span class=\"badge " + (cls || "badge-grey") + "\">" + escHtml(text) + "</span>";
    }

    function statusBadge(status) {
        var map = {
            active: "badge-green", alive: "badge-green", growing: "badge-green",
            planned: "badge-blue", pending: "badge-yellow",
            harvested: "badge-grey", sold: "badge-grey", delivered: "badge-grey",
            inactive: "badge-grey", dead: "badge-grey", failed: "badge-red",
            paid: "badge-green", maintenance: "badge-yellow",
            present: "badge-green", absent: "badge-red", half_day: "badge-yellow",
            done: "badge-green", received: "badge-green",
            low: "badge-yellow", medium: "badge-yellow", high: "badge-red",
            resolved: "badge-grey", open: "badge-red"
        };
        return badge(String(status == null ? "" : status).replace(/_/g, " "), map[status] || "badge-grey");
    }

    /** Confirm delete helper. */
    function confirmDelete(label, onConfirm) {
        if (window.confirm("Delete " + label + "? This cannot be undone.")) {
            onConfirm();
        }
    }

    /** Permission check against the server's RBAC matrix: can("crops", "update"). */
    function can(resource, action) {
        return FFMS.api.can(resource, action);
    }

    /** Get current user object. */
    function currentUser() {
        return FFMS.api.getUser();
    }

    /** Check if current user has one of these roles. */
    function hasRole() {
        var roles = Array.prototype.slice.call(arguments);
        var u = currentUser();
        if (!u) return false;
        if (roles.indexOf("*") !== -1) return true;
        return roles.indexOf(u.role) !== -1;
    }

    /**
     * Icon, plain word and sky colour for the weather at a farm right now. `cur` is the forecast service's current block
     * (weather_code, precip_mm, wind_kmh, temp_c), `today` the day's forecast (rain_mm, rain_prob, wind_kmh, tmax).
     * The dashboard card and the Weather page both use it, so they never describe the same sky differently.
     * Codes are the WMO weather codes Open-Meteo reports; without one (an older saved forecast) the day's figures decide.
     */
    function weatherSky(cur, today) {
        cur = cur || {}; today = today || {};
        var code = cur.weather_code, rain = cur.precip_mm || 0, wind = cur.wind_kmh || 0, temp = cur.temp_c;
        var later = (today.rain_prob || 0) >= 60 || (today.rain_mm || 0) >= 5;
        function has(list) { return code != null && list.indexOf(code) !== -1; }
        if (has([95, 96, 99])) return { icon: "rain", word: "Thunderstorm", theme: "rain" };
        if (has([65, 67, 82]) || rain >= 10) return { icon: "rain", word: "Heavy rain", theme: "rain" };
        if (has([61, 63, 66, 80, 81]) || rain >= 1) return { icon: "rain", word: has([80, 81]) ? "Showers" : "Rain", theme: "rain" };
        if (has([51, 53, 55, 56, 57])) return { icon: "drizzle", word: "Drizzle", theme: "rain" };
        if (wind >= 30) return { icon: "wind", word: "Windy", theme: "wind" };
        if (temp != null && temp >= 35) return { icon: "thermo", word: "Very hot", theme: "heat" };
        if (code == null) {
            // No condition code: judge by the day's figures
            if ((today.rain_mm || 0) >= 1 || (today.rain_prob || 0) >= 60) return { icon: "drizzle", word: "Showers", theme: "rain" };
            if ((today.rain_prob || 0) >= 30) return { icon: "cloud", word: "Chance of rain", theme: "cloud" };
            return { icon: "sun", word: "Clear", theme: "clear" };
        }
        if (has([45, 48])) return { icon: "cloud", word: "Fog", theme: "cloud" };
        if (later) return { icon: "drizzle", word: "Rain later", theme: "cloud" };
        if (code === 3) return { icon: "cloud", word: "Overcast", theme: "cloud" };
        if (code === 2) return { icon: "cloud", word: "Partly cloudy", theme: "cloud" };
        if (code === 1) return { icon: "sun", word: "Mostly clear", theme: "clear" };
        return { icon: "sun", word: "Clear", theme: "clear" };
    }

    // ── Click outside modal overlay to close ─────────────────────────────────
    document.addEventListener("click", function (e) {
        if (e.target && e.target.classList && e.target.classList.contains("modal-overlay")) {
            e.target.classList.remove("is-open");
        }
    });

    global.FFMS.page = {
        escHtml: escHtml,
        fmtDate: fmtDate,
        fmtCurrency: fmtCurrency,
        fmtNum: fmtNum,
        showAlert: showAlert,
        openModal: openModal,
        closeModal: closeModal,
        populateSelect: populateSelect,
        badge: badge,
        statusBadge: statusBadge,
        confirmDelete: confirmDelete,
        currentUser: currentUser,
        hasRole: hasRole,
        can: can,
        weatherSky: weatherSky
    };

})(window);
