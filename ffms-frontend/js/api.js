/**
 * FFMS API Client
 * Central fetch wrapper for all FFMS API calls.
 * Base URL points to ffms-backend PHP API.
 */

(function (global) {
    "use strict";

    // The API lives next to the app, so it always uses the page's own scheme and host (https pages stay https).
    // To point at an API elsewhere, define window.FFMS_API_BASE before this script.
    var API_BASE = global.FFMS_API_BASE || (global.location.protocol + "//" + global.location.host + "/projects/ffms-backend/api");

    // ── Token storage ─────────────────────────────────────────────────────────

    function getToken() {
        return localStorage.getItem("ffms_token") || sessionStorage.getItem("ffms_token");
    }

    function setToken(token, remember) {
        if (remember) {
            localStorage.setItem("ffms_token", token);
        } else {
            sessionStorage.setItem("ffms_token", token);
        }
    }

    function removeToken() {
        ["ffms_token", "ffms_user", "ffms_perms", "ffms_farms"].forEach(function (k) {
            localStorage.removeItem(k);
            sessionStorage.removeItem(k);
        });
        // ffms_farm_id (the selected farm) is per-user context; drop it on sign-out too
        localStorage.removeItem("ffms_farm_id");
        sessionStorage.removeItem("ffms_farm_id");
    }

    /** The store that holds the current session (remember-me => localStorage). */
    function sessionStore() {
        return localStorage.getItem("ffms_token") ? localStorage : sessionStorage;
    }

    function readJson(key) {
        var raw = localStorage.getItem(key) || sessionStorage.getItem(key);
        try { return raw ? JSON.parse(raw) : null; } catch (e) { return null; }
    }

    // ── Permissions (from the server's RBAC matrix) ───────────────────────────

    /** Permissions saved before the Autopilot existed lack its entries: treat them as missing so they are fetched again once. */
    function getPermissions() { var p = readJson("ffms_perms"); return p && !p.autopilot ? null : p; }
    function getFarms()       { return readJson("ffms_farms") || []; }

    function setPermissions(perms, remember) {
        (remember ? localStorage : sessionStore()).setItem("ffms_perms", JSON.stringify(perms || {}));
    }

    /**
     * can("crops", "create") / can("crops") (= view). Anything not in the matrix is denied.
     * "a|b" means "either resource".
     */
    function can(resource, action) {
        var perms = getPermissions();
        if (!perms) return false;
        return String(resource).split("|").some(function (r) {
            var row = perms[r];
            return !!(row && row[action || "view"]);
        });
    }

    /** Refresh role permissions + accessible farms from the server (source of truth). */
    function loadPermissions() {
        return request("GET", "/auth/permissions").then(function (data) {
            var store = sessionStore();
            store.setItem("ffms_perms", JSON.stringify(data.permissions || {}));
            store.setItem("ffms_farms", JSON.stringify(data.farms || []));
            if (data.user) store.setItem("ffms_user", JSON.stringify(data.user));
            store.setItem("ffms_linked", data.linked_employee ? "1" : "0");
            return data;
        });
    }

    // ── Selected farm (the topbar farm switcher) ──────────────────────────────

    function getFarmId() {
        return localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id") || "";
    }
    function setFarmId(id) {
        localStorage.removeItem("ffms_farm_id");
        sessionStorage.removeItem("ffms_farm_id");
        if (id) sessionStorage.setItem("ffms_farm_id", String(id));
    }

    // List endpoints that accept ?farm_id= - the selected farm is added automatically.
    var FARM_FILTERED = [
        "/crops", "/animals", "/inventory", "/inventory/low-stock", "/equipment", "/employees",
        "/harvests", "/warehouses", "/irrigation-systems", "/irrigation-schedules",
        "/finance/transactions", "/finance/summary", "/customers", "/sales-orders", "/suppliers",
        "/purchase-orders", "/pest-disease-reports", "/pest-disease-reports/insights",
        "/weather/current", "/weather/forecast", "/weather-logs", "/dashboard", "/employee-tasks", "/labour/payroll", "/advisor", "/weather/outlook",
        "/invoices", "/invoice-payments", "/loans", "/loan-repayments", "/budgets", "/quotations", "/market-destinations", "/market-prices", "/contracts", "/dispatches",
        "/equipment-assets", "/equipment-allocations", "/equipment-faults", "/pump-readings", "/feed-logs", "/livestock-production", "/employee-reviews", "/land-use-plans",
        "/postharvest-records", "/reminders", "/soil-tests", "/crop-measurements", "/calendar", "/labour-performance", "/supplier-performance", "/inventory-valuation",
        "/seed-lots", "/seedling-batches", "/animal-events", "/animal-treatments", "/scouting", "/harvest-plans", "/quality-checks", "/mortality-analysis", "/yield-comparison", "/revenue-forecast"
    ];
    function withFarm(path) {
        var farm = getFarmId();
        if (!farm || path.indexOf("farm_id=") !== -1) return path;
        var base = path.split("?")[0];
        if (FARM_FILTERED.indexOf(base) === -1 && base.indexOf("/reports/") !== 0) return path;
        return path + (path.indexOf("?") === -1 ? "?" : "&") + "farm_id=" + encodeURIComponent(farm);
    }

    function getUser() {
        var raw = localStorage.getItem("ffms_user") || sessionStorage.getItem("ffms_user");
        try { return raw ? JSON.parse(raw) : null; } catch (e) { return null; }
    }

    function setUser(user, remember) {
        var json = JSON.stringify(user);
        if (remember) {
            localStorage.setItem("ffms_user", json);
        } else {
            sessionStorage.setItem("ffms_user", json);
        }
    }

    function isAuthenticated() {
        return !!getToken();
    }

    // ── Core fetch wrapper ────────────────────────────────────────────────────

    function request(method, path, body, options) {
        options = options || {};
        if (method.toUpperCase() === "GET" && !options.noFarm) path = withFarm(path);
        var url = API_BASE + path;
        var headers = {
            "Content-Type": "application/json",
            "Accept": "application/json"
        };
        var token = getToken();
        if (token) {
            headers["Authorization"] = "Bearer " + token;
        }

        var config = {
            method: method.toUpperCase(),
            headers: headers
        };
        if (body && method.toUpperCase() !== "GET") {
            config.body = JSON.stringify(body);
        }

        return fetch(url, config).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok || !data.success) {
                    // Token expired / invalid — redirect to login
                    if (response.status === 401) {
                        removeToken();
                        if (window.location.href.indexOf("login.php") === -1) {
                            // The reason travels with the redirect so the login page can say why you were signed out.
                            window.location.href = "login.php?expired=1&why=" +
                                encodeURIComponent((data.error && data.error.code) || "401");
                        }
                    }
                    var err = new Error(
                        (data.error && data.error.message) ? data.error.message : "API Error"
                    );
                    err.code = (data.error && data.error.code) ? data.error.code : "API_ERROR";
                    err.status = response.status;
                    return Promise.reject(err);
                }
                return data.data;
            });
        }).catch(function (err) {
            if (err.name === "TypeError") {
                // Network / CORS error. Only a local install can be "XAMPP not running"; a hosted copy may be waking up.
                var local = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(global.location.hostname);
                var netErr = new Error(local
                    ? "Cannot reach the server. Is XAMPP running?"
                    : "Cannot reach the server. It may be waking up or restarting: wait a minute and try again.");
                netErr.code = "NETWORK_ERROR";
                netErr.network = true;
                return Promise.reject(netErr);
            }
            return Promise.reject(err);
        });
    }

    /** Authenticated file download (backups): fetch with the bearer token, then save the blob. */
    function download(path, fallbackName) {
        return fetch(API_BASE + path, { headers: { "Authorization": "Bearer " + getToken() } }).then(function (response) {
            if (!response.ok) {
                return response.json().then(function (d) {
                    throw new Error((d.error && d.error.message) || "Download failed");
                }, function () { throw new Error("Download failed"); });
            }
            var cd = response.headers.get("Content-Disposition") || "";
            var m = /filename="?([^";]+)"?/.exec(cd);
            var name = m ? m[1] : (fallbackName || "download");
            return response.blob().then(function (blob) {
                var a = document.createElement("a");
                a.href = URL.createObjectURL(blob);
                a.download = name;
                document.body.appendChild(a);
                a.click();
                setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
            });
        });
    }

    var api = {
        get: function (path) { return request("GET", path); },
        post: function (path, body) { return request("POST", path, body); },
        put: function (path, body) { return request("PUT", path, body); },
        delete: function (path) { return request("DELETE", path); },
        download: download,

        // Auth helpers
        getToken: getToken,
        setToken: setToken,
        removeToken: removeToken,
        getUser: getUser,
        setUser: setUser,
        // Permissions & farm context
        getPermissions: getPermissions,
        setPermissions: setPermissions,
        loadPermissions: loadPermissions,
        can: can,
        getFarms: getFarms,
        getFarmId: getFarmId,
        setFarmId: setFarmId,
        isAuthenticated: isAuthenticated,

        // Redirect to login if not authenticated
        requireAuth: function () {
            if (!isAuthenticated()) {
                window.location.href = "login.php";
                return false;
            }
            return true;
        }
    };

    global.FFMS = global.FFMS || {};
    global.FFMS.api = api;

})(window);
