/**
 * FFMS Weather Page
 * API: /weather/current, /weather-logs
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var logStore = {};

    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("logFarmId", farms || [], "id", "name", "Select farm…");
            var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
            if (farmId) document.getElementById("logFarmId").value = farmId;
        }).catch(function () {});
    }

    // ── Forecast (Open-Meteo via /weather/outlook) ────────────────────────────
    var esc = p.escHtml;
    // Icon and plain word for a forecast day, plus a "sky" theme for the hero card
    function sky(d) {
        if ((d.rain_mm || 0) >= 10) return { icon: "rain", word: "Heavy rain", theme: "rain" };
        if ((d.rain_mm || 0) >= 1 || (d.rain_prob || 0) >= 60) return { icon: "drizzle", word: "Showers", theme: "rain" };
        if ((d.wind_kmh || 0) >= 30) return { icon: "wind", word: "Windy", theme: "wind" };
        if ((d.tmax || 0) >= 35) return { icon: "thermo", word: "Very hot", theme: "heat" };
        if ((d.rain_prob || 0) >= 30) return { icon: "cloud", word: "Chance of rain", theme: "cloud" };
        return { icon: "sun", word: "Clear", theme: "clear" };
    }
    function glyph(d, size) { return FFMS.icon(sky(d).icon, size || 26); }
    function humidityWord(h) { return h < 30 ? "Dry air" : (h < 60 ? "Comfortable" : (h < 80 ? "Humid" : "Very humid")); }
    function windWord(k) { return k < 12 ? "Calm" : (k < 29 ? "Light breeze" : (k < 50 ? "Windy" : "Strong wind")); }
    function dow(ymd) { return new Date(ymd + "T12:00:00").toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short" }); }
    function banner(kind, html) { return "<div class='wx-banner " + kind + "'>" + html + "</div>"; }

    function renderOutlook(w) {
        var name = (w.farm && w.farm.name) || "";
        document.getElementById("outlookTitle").textContent = "Forecast";
        var b = document.getElementById("outlookBanner"), now = document.getElementById("outlookNow"), days = document.getElementById("outlookDays");
        var lat = w.farm ? parseFloat(w.farm.latitude) : null;

        if (!w.available) {
            var msg = {
                no_coordinates: "This farm has no GPS coordinates yet. Add its latitude and longitude to get a forecast. <a href='farms.php'>Edit farm</a>",
                bad_coordinates: "The GPS coordinates for this farm are invalid. <a href='farms.php'>Edit farm</a>",
                service_unreachable: "The weather service could not be reached and no earlier forecast is saved. Try again shortly."
            }[w.reason] || "Forecast unavailable.";
            b.innerHTML = banner("warn", msg); now.innerHTML = ""; days.innerHTML = ""; document.getElementById("outlookTiles").innerHTML = "";
            document.getElementById("outlookMeta").textContent = "";
            document.getElementById("pastPanel").style.display = "none";
            return;
        }
        var notes = "";
        if (w.location_plausible === false) notes += banner("warn", "The saved GPS position (" + esc(String(w.farm.latitude)) + ", " + esc(String(w.farm.longitude)) + ") is outside " + esc(w.region || "the expected region") + ", so this forecast is probably not for your farm. <a href='farms.php'>Correct the coordinates</a>.");
        if (w.stale) notes += banner("info", "Weather service unreachable — showing the last saved forecast.");
        b.innerHTML = notes;
        document.getElementById("outlookMeta").textContent = "Source: Open-Meteo · updated " + esc(String(w.fetched_at).slice(11, 16)) + " · " + esc(w.timezone || "");

        var c = w.current || {};
        var future = (w.daily || []).filter(function (d) { return !d.is_past; });
        var today = future[0] || {};
        // The hero describes the sky now, the same way the dashboard card does (p.weatherSky); older saved forecasts have no condition code
        var cond = c.weather_code != null ? p.weatherSky(c, today)
            : sky({ rain_mm: Math.max(c.precip_mm || 0, today.rain_mm || 0), rain_prob: today.rain_prob, wind_kmh: Math.max(c.wind_kmh || 0, today.wind_kmh || 0), tmax: today.tmax });
        var farmName = (w.farm && w.farm.name) || "";

        now.innerHTML =
            "<section class='wx-hero sky-" + cond.theme + "'>" +
                "<div class='wx-hero-place'>" + esc(farmName) + "</div>" +
                "<div class='wx-hero-temp'>" + (c.temp_c != null ? Math.round(c.temp_c) + "°" : "--") + "</div>" +
                "<div class='wx-hero-cond'>" + FFMS.icon(cond.icon, 22) + "<span>" + cond.word + "</span></div>" +
                "<div class='wx-hero-hl'>" + (today.tmax != null ? "H:" + Math.round(today.tmax) + "°  L:" + Math.round(today.tmin) + "°" : "") + "</div>" +
            "</section>";

        // 7-day list: day, icon, and a bar showing that day's low-to-high span against the week's range
        var lo = Math.min.apply(null, future.map(function (d) { return d.tmin; }));
        var hi = Math.max.apply(null, future.map(function (d) { return d.tmax; }));
        var span = Math.max(1, hi - lo);
        days.innerHTML = future.length ? "<section class='wx-card'><h3 class='wx-card-title'>" + FFMS.icon("sun", 15) + " " + future.length + "-day forecast</h3>" +
            future.map(function (d, i) {
                var left = ((d.tmin - lo) / span) * 100, width = Math.max(6, ((d.tmax - d.tmin) / span) * 100);
                var prob = d.rain_prob != null && d.rain_prob >= 20 ? "<small>" + Math.round(d.rain_prob) + "%</small>" : "";
                return "<div class='wx-row" + (i === 0 ? " is-today" : "") + "'>" +
                    "<span class='wx-row-day'>" + (i === 0 ? "Today" : new Date(d.date + "T12:00:00").toLocaleDateString("en-GB", { weekday: "short", day: "numeric" })) + "</span>" +
                    "<span class='wx-row-ico'>" + glyph(d, 24) + prob + "</span>" +
                    "<span class='wx-row-lo'>" + Math.round(d.tmin) + "°</span>" +
                    "<span class='wx-row-bar'><i style='left:" + left.toFixed(1) + "%;width:" + width.toFixed(1) + "%'></i></span>" +
                    "<span class='wx-row-hi'>" + Math.round(d.tmax) + "°</span></div>";
            }).join("") + "</section>" : "";

        // Small tiles: the numbers that matter for farm work, each with a plain-word reading
        var weekRain = future.reduce(function (s, d) { return s + (d.rain_mm || 0); }, 0);
        var maxWind = Math.max.apply(null, future.map(function (d) { return d.wind_kmh || 0; }).concat([0]));
        function tile(icon, label, value, note) {
            return "<div class='wx-tile'><div class='wx-tile-h'>" + FFMS.icon(icon, 15) + label + "</div><div class='wx-tile-v'>" + value + "</div><div class='wx-tile-n'>" + note + "</div></div>";
        }
        document.getElementById("outlookTiles").innerHTML =
            tile("drop", "Humidity", c.humidity_pct != null ? Math.round(c.humidity_pct) + "%" : "--", c.humidity_pct != null ? humidityWord(c.humidity_pct) : "") +
            tile("wind", "Wind", c.wind_kmh != null ? Math.round(c.wind_kmh) + "<small> km/h</small>" : "--", c.wind_kmh != null ? windWord(c.wind_kmh) : "") +
            tile("rain", "Rain today", (today.rain_mm != null ? today.rain_mm.toFixed(1) : "0.0") + "<small> mm</small>", today.rain_prob != null ? Math.round(today.rain_prob) + "% chance" : "") +
            tile("cloud", "Next " + future.length + " days", weekRain.toFixed(1) + "<small> mm</small>", "Strongest wind " + Math.round(maxWind) + " km/h");

        var past = (w.daily || []).filter(function (d) { return d.is_past; });
        var max = Math.max.apply(null, past.map(function (d) { return d.rain_mm || 0; }).concat([5]));
        document.getElementById("pastPanel").style.display = past.length ? "block" : "none";
        document.getElementById("pastRain").innerHTML = "<div class='rain-bars'>" + past.map(function (d) {
            var h = Math.max(2, Math.round(70 * (d.rain_mm || 0) / max));
            return "<div class='rain-bar' title='" + esc(d.date) + ": " + (d.rain_mm || 0) + " mm'><i style='height:" + h + "px'></i><span>" + (d.rain_mm || 0).toFixed(0) + "</span><small>" + esc(d.date.slice(8)) + "</small></div>";
        }).join("") + "</div><p class='panel-note'>Rain per day (mm). Total: " + past.reduce(function (s, d) { return s + (d.rain_mm || 0); }, 0).toFixed(1) + " mm.</p>";
    }

    function loadOutlook(refresh) {
        FFMS.api.get("/weather/outlook" + (refresh ? "?refresh=1" : "")).then(renderOutlook).catch(function (err) {
            document.getElementById("outlookBanner").innerHTML = banner("warn", esc(err.message));
            document.getElementById("outlookMeta").textContent = "";
        });
    }
    document.getElementById("btnRefreshWx").addEventListener("click", function () { loadOutlook(true); });

    function loadWeatherLogs() {
        var farmId = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        var qs = farmId ? "?farm_id=" + farmId : "";
        FFMS.api.get("/weather-logs" + qs).then(function (logs) {
            logStore = {};
            (logs || []).forEach(function (l) { logStore[l.id] = l; });
            renderLogs(logs || []);
            if (FFMS.charts) {
                var recent = (logs || []).slice().sort(function (a, b) { return String(a.date).localeCompare(String(b.date)); }).slice(-14);
                var lbl = recent.map(function (l) { return l.date; });
                var val = function (k) { return recent.map(function (l) { return l[k] === null || l[k] === "" ? null : Number(l[k]); }); };
                FFMS.charts.combo("weatherChart", lbl.length ? lbl : ["No logs"], val("rainfall_mm"), val("temp_c"));
            }
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("weatherBody").innerHTML =
                "<tr><td colspan='7' class='state-empty'>Failed to load weather logs.</td></tr>";
        });
    }

    function renderLogs(logs) {
        var body = document.getElementById("weatherBody");
        if (!logs.length) {
            body.innerHTML = "<tr><td colspan='7' class='state-empty'>No weather logs recorded yet.</td></tr>";
            return;
        }
        var canEdit = p.can("weather", "update");
        body.innerHTML = logs.map(function (l) {
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editLog(" + l.id + ")'>Edit</button>";
                actions += "<button class='btn-danger' onclick='deleteLog(" + l.id + ")'>Delete</button>";
            }
            actions += "</td>";
            return "<tr>" +
                "<td>" + p.fmtDate(l.date) + "</td>" +
                "<td>" + p.escHtml(l.farm_name || "Farm #" + l.farm_id) + "</td>" +
                "<td>" + (l.rainfall_mm  !== null ? parseFloat(l.rainfall_mm).toFixed(1)  : "—") + "</td>" +
                "<td>" + (l.temp_c       !== null ? parseFloat(l.temp_c).toFixed(1)        : "—") + "</td>" +
                "<td>" + (l.humidity_pct !== null ? parseFloat(l.humidity_pct).toFixed(1)  : "—") + "</td>" +
                "<td><span class='badge badge-grey'>" + p.escHtml(l.source) + "</span></td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddLog").addEventListener("click", function () {
        clearForm();
        document.getElementById("logDate").value = new Date().toISOString().split("T")[0];
        document.getElementById("logModalTitle").textContent = "Log Weather";
        p.openModal("logModal");
    });

    window.editLog = function (id) {
        var l = logStore[id]; if (!l) return;
        document.getElementById("logId").value       = l.id;
        document.getElementById("logFarmId").value   = l.farm_id;
        document.getElementById("logDate").value     = l.date;
        document.getElementById("logRain").value     = l.rainfall_mm  || "";
        document.getElementById("logTemp").value     = l.temp_c       || "";
        document.getElementById("logHumidity").value = l.humidity_pct || "";
        document.getElementById("logModalTitle").textContent = "Edit Weather Log";
        p.openModal("logModal");
    };

    document.getElementById("logForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("logId").value;
        var payload = {
            farm_id:      parseInt(document.getElementById("logFarmId").value),
            date:         document.getElementById("logDate").value,
            rainfall_mm:  parseFloat(document.getElementById("logRain").value)     || null,
            temp_c:       parseFloat(document.getElementById("logTemp").value)      || null,
            humidity_pct: parseFloat(document.getElementById("logHumidity").value)  || null
        };
        var req = id ? FFMS.api.put("/weather-logs/" + id, payload) : FFMS.api.post("/weather-logs", payload);
        req.then(function () {
            p.closeModal("logModal");
            p.showAlert("pageAlert", "Weather log saved.", "success");
            loadWeatherLogs();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteLog = function (id) {
        p.confirmDelete("this weather log", function () {
            FFMS.api.delete("/weather-logs/" + id).then(function () {
                p.showAlert("pageAlert", "Log deleted.", "success");
                loadWeatherLogs();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearForm() {
        ["logId", "logRain", "logTemp", "logHumidity", "logDate"].forEach(function (i) { document.getElementById(i).value = ""; });
    }

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFarms();
    loadOutlook(false);
    loadWeatherLogs();
})();
