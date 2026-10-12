/**
 * TNC Agri Dashboard: GET /dashboard
 *
 * The API returns only what the signed-in role may see (a worker gets no money figures, an
 * agronomist no payroll ...). This page renders whichever sections came back, so a hidden
 * section is absent from the data, not merely hidden in the browser.
 *
 * Kept deliberately short: four figures in one strip, one trend beside the weather, then what needs
 * attention and how the crops are doing. Everything else lives on its own page, one Start-menu click away.
 * Advice is not shown here: Sprout raises it in the corner when it matters (js/sprout.js).
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var esc = p.escHtml;
    var root = document.getElementById("dashRoot");

    function num(n, digits) { return Number(n || 0).toLocaleString("en-GB", { maximumFractionDigits: digits == null ? 1 : digits }); }
    function money(n) { return "K " + num(n, 0); }
    function greeting() { var h = new Date().getHours(); return h < 12 ? "Good morning" : (h < 18 ? "Good afternoon" : "Good evening"); }
    function empty(text) { return "<p class='panel-empty'>" + esc(text) + "</p>"; }
    function dayWord(n) { if (n == null) return ""; if (n < 0) return Math.abs(n) + "d overdue"; return n === 0 ? "today" : "in " + n + "d"; }

    // One cell of the stat strip: small label, large figure, one line of context
    function stat(label, value, sub, tone) {
        return "<div class='summary-card" + (tone ? " tone-" + tone : "") + "'><div class='s-label'>" + esc(label) + "</div>" +
            "<div class='s-value'>" + value + "</div>" + (sub ? "<p class='s-sub'>" + sub + "</p>" : "") + "</div>";
    }
    function card(title, body, link, extra) {
        return "<article class='panel-card" + (extra ? " " + extra : "") + "'><div class='card-head'><h3>" + esc(title) + "</h3>" +
            (link ? "<a href='" + link[1] + "'>" + esc(link[0]) + "</a>" : "") + "</div>" + body + "</article>";
    }

    // The header: welcome text on the left, the one primary action inline on the right
    (function () {
        var user = p.currentUser() || {};
        var title = document.getElementById("dashboardPageTitle"), desc = document.getElementById("phDesc");
        if (title) title.textContent = greeting() + (user.name ? ", " + user.name : "");
        if (desc) desc.textContent = "Overview of active fields, equipment status, and daily output.";
    })();

    function load() {
        FFMS.api.get("/dashboard").then(render).catch(function (err) {
            root.innerHTML = "";
            p.showAlert("pageAlert", err.message, "error");
        });
    }

    function header(d) {
        // One primary action only; Sprout is always a click away on the dock
        var quick = [["crops", "create", "crops.php", "Add crop"], ["harvests", "create", "harvest.php", "Record harvest"], ["weather", "create", "weather.php", "Log weather"], ["finance_transactions", "create", "finance.php", "Add transaction"]]
            .filter(function (q) { return p.can(q[0], q[1]); })[0];
        var slot = document.getElementById("ptActions");
        if (slot) slot.innerHTML = quick ? "<a class='btn-primary' href='" + quick[2] + "'>" + quick[3] + "</a>" : "";
    }

    // Weather, in the manner of Apple Weather: the sky colour follows the conditions, the temperature is set large.
    // The first paint uses the last reading that was logged (a day's average, so it never moves during the day); refreshWeather()
    // then swaps in what the forecast service says it is like at the farm right now, and keeps it current while the page is open.
    function ago(min) { return min < 1 ? "just now" : (min < 60 ? min + " min ago" : Math.floor(min / 60) + " h ago"); }
    function weatherCard(w, d, live) {
        var canOpen = p.can("weather", "view");
        var tag = canOpen ? "a" : "div", href = canOpen ? " href='weather.php'" : "";
        var wf = d.weather_farm || {};
        // The reading belongs to one farm (the one picked, else the first), so name that farm rather than "All farms"
        var place = (live && live.farm_name) || (w && w.farm_name) || wf.name || (d.farm ? d.farm.name : "All farms");
        var temp, hum, c, meta;
        if (live && live.available) {
            var today = live.today || {};
            temp = live.temp_c; hum = live.humidity_pct;
            c = p.weatherSky({ weather_code: live.weather_code, precip_mm: live.precip_mm, wind_kmh: live.wind_kmh, temp_c: live.temp_c }, today);
            meta = [["Humidity", hum != null ? num(hum, 0) + "%" : "--"],
                ["Rain today", num(today.rain_mm != null ? today.rain_mm : live.precip_mm) + " mm"],
                [live.stale ? "Last known" : "Updated", ago(live.age_minutes || 0)]];
        } else if (w) {
            var rain = Number(w.rainfall_mm || 0);
            temp = w.temp_c; hum = w.humidity_pct;
            c = rain >= 10 ? { theme: "rain", icon: "rain", word: "Heavy rain" } : rain >= 1 ? { theme: "rain", icon: "drizzle", word: "Showers" }
                : (temp != null && temp >= 35) ? { theme: "heat", icon: "thermo", word: "Very hot" }
                : (hum != null && hum >= 75) ? { theme: "cloud", icon: "cloud", word: "Humid" }
                : { theme: "clear", icon: "sun", word: "Clear" };
            meta = [["Humidity", hum != null ? num(hum, 0) + "%" : "--"], ["Rain", num(rain) + " mm"], ["Logged", p.fmtDate(w.date)]];
        } else {
            return "<" + tag + href + " id='dashWx' class='panel-card'><div class='card-head'><h3>Weather · " + esc(place) + "</h3></div>" +
                empty("No weather yet." + (p.can("weather", "create") ? " Add the farm's GPS position on Farms & Fields for a live forecast, or log a reading on the Weather page." : "")) + "</" + tag + ">";
        }
        return "<" + tag + href + " id='dashWx' class='dwx sky-" + c.theme + "'>" +
            "<div class='dwx-top'><span>" + esc(place) + "</span>" + FFMS.icon(c.icon, 22) + "</div>" +
            "<div class='dwx-temp'>" + (temp != null ? num(temp, 0) + "°" : "--") + "</div>" +
            "<div class='dwx-cond'>" + c.word + "</div>" +
            "<div class='dwx-meta'>" + meta.map(function (m) { return "<div><span>" + m[0] + "</span><strong>" + m[1] + "</strong></div>"; }).join("") + "</div>" +
            "</" + tag + ">";
    }

    var wxData = null, wxAt = 0, wxWatching = false;
    function refreshWeather(d) {
        wxData = d;
        var wf = d.weather_farm;
        if (!wf || !document.getElementById("dashWx")) return;
        FFMS.api.get("/weather/now?farm_id=" + wf.id).then(function (live) {
            var el = document.getElementById("dashWx");
            if (!el || wxData !== d) return;          // the page was drawn again meanwhile
            wxAt = Date.now();
            if (live && live.available) el.outerHTML = weatherCard(d.weather, d, live);
        }).catch(function () { /* keep showing the logged reading */ });
        if (!wxWatching) {
            wxWatching = true;
            var again = function () { if (!document.hidden && wxData && Date.now() - wxAt > 9 * 60 * 1000) refreshWeather(wxData); };
            setInterval(again, 60 * 1000);
            document.addEventListener("visibilitychange", again);
        }
    }

    // The trend: money for roles that see money, otherwise harvest yield
    function trendCard(d) {
        var c = d.charts || {};
        if (c.monthly_revenue) {
            return "<article class='panel-card'><div class='card-head'><h3>Income and expenses</h3>" +
                "<div class='legend'><span class='legend-item revenue'><i></i> Income</span><span class='legend-item expenses'><i></i> Expenses</span></div></div>" +
                "<div class='chart-wrap'><canvas id='trendChart'></canvas></div></article>";
        }
        if (c.monthly_yield) {
            return "<article class='panel-card'><div class='card-head'><h3>Harvest yield by month (kg)</h3></div>" +
                "<div class='chart-wrap'><canvas id='trendChart'></canvas></div></article>";
        }
        return "";
    }
    function drawTrend(d) {
        var c = d.charts || {}, ch = FFMS.charts;
        if (!ch || !document.getElementById("trendChart")) return;
        var months = c.month_labels || ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
        var zeros = months.map(function () { return 0; });
        if (c.monthly_revenue) {
            ch.bar("trendChart", months, [
                ch.dataset("Income", c.monthly_revenue, "#3d6f55"),
                ch.dataset("Expenses", c.monthly_expenses || zeros, "#c65a1e")
            ]);
        } else {
            ch.line("trendChart", months, [
                ch.dataset("Yield (kg)", c.monthly_yield || zeros, "#c65a1e", { line: true, fill: true, backgroundColor: "rgba(198,90,30,0.14)" })
            ]);
        }
    }

    // What needs a person's attention, most pressing first: their tasks, pests, low stock
    function attentionRows(d) {
        var rows = [];
        (d.my_tasks || []).filter(function (t) { return t.status !== "done"; }).forEach(function (t) {
            rows.push("<li><span class='dot'></span><span class='txt'>" + esc(t.description) + "<small>Due " + p.fmtDate(t.date) + "</small></span>" +
                "<button class='btn-secondary btn-sm' data-done='" + t.id + "'>Mark done</button></li>");
        });
        var pests = (d.pest_alerts || []).slice().sort(function (a, b) { return (b.severity === "high") - (a.severity === "high"); });
        pests.forEach(function (a) {
            var where = a.field_name || (a.animal_tag ? "Animal " + a.animal_tag : "");
            rows.push("<li><span class='dot " + (a.severity === "high" ? "bad" : "warn") + "'></span><span class='txt'>" + esc(a.name) +
                "<small>" + esc(a.severity) + " severity" + (where ? " · " + esc(where) : "") + "</small></span>" +
                (p.can("pest_disease_reports", "view") ? "<a class='go' href='pests.php'>View</a>" : "") + "</li>");
        });
        (d.low_stock_items || []).forEach(function (i) {
            rows.push("<li><span class='dot warn'></span><span class='txt'>" + esc(i.item_name) + " is running low<small>" + num(i.quantity) + " " + esc(i.unit) + " left</small></span>" +
                (p.can("inventory", "view") ? "<a class='go' href='inventory.php'>View</a>" : "") + "</li>");
        });
        return rows;
    }
    function attentionCard(d) {
        var rows = attentionRows(d), shown = rows.slice(0, 6);
        var body = rows.length
            ? "<ul class='attn'>" + shown.join("") + "</ul>" + (rows.length > shown.length ? "<p class='panel-note' style='margin:14px 0 0'>and " + (rows.length - shown.length) + " more</p>" : "")
            : "<p class='all-clear'><i class='fa-solid fa-circle-check' aria-hidden='true'></i> All clear. Nothing needs your attention right now.</p>";
        return card("Needs attention", body);
    }

    // Crops in the ground, with how far along each one is
    function cropsCard(d) {
        var stages = d.crop_stages || [];
        var body = stages.length ? stages.slice(0, 5).map(function (c) {
            var pct = c.progress_pct == null ? 0 : c.progress_pct;
            return "<div class='stage'><div class='stage-top'><strong>" + esc(c.crop_name) + "</strong><span>" + esc(c.field_name) + "</span></div>" +
                "<div class='progress'><i style='width:" + pct + "%'></i></div>" +
                "<div class='stage-meta'><span>" + esc(c.stage) + (c.progress_pct != null ? " · " + pct + "%" : "") + "</span>" +
                "<span>" + (c.days_to_harvest != null ? "harvest " + dayWord(c.days_to_harvest) : "") + "</span></div></div>";
        }).join("") : empty("No crops are growing right now.");
        return card("Crops growing", body, p.can("crops", "view") ? ["All crops", "crops.php"] : null);
    }

    function render(d) {
        header(d);

        // No farm assigned yet
        if (!d.has_farms) {
            var canCreate = p.can("farms", "create");
            root.innerHTML = "<div class='access-denied'><div class='access-denied-icon'>" + FFMS.icon("sprout", 26) + "</div>" +
                "<h2>" + (canCreate ? "Set up your first farm" : "You haven't been added to a farm yet") + "</h2>" +
                "<p>" + (canCreate
                    ? "Create a farm to start recording fields, crops, livestock and finances."
                    : "Ask your farm owner (or an administrator) to add you to their farm. Once they do, this dashboard fills in automatically.") +
                "</p>" + (canCreate ? "<a class='btn-primary' href='farms.php'>Create a farm</a>" : "") + "</div>";
            return;
        }

        // Four figures, in one strip
        var prod = d.production || {};
        var openIssues = (d.active_pest_alerts || 0) + (d.inventory_alerts || 0);
        var top = (d.livestock_by_species || []).slice(0, 2).map(function (s) { return esc(s.species) + " " + s.n; }).join(" · ");
        var cells = [];
        cells.push(stat("Active crops", num(d.active_crops, 0), num(d.total_crops, 0) + " recorded · " + num(d.total_acreage_hectares) + " ha"));
        cells.push(stat("Livestock", num(d.livestock_count, 0), top || "No animals recorded"));
        if (d.finance) cells.push(stat("Profit · " + d.finance.period, money(d.finance.profit), d.finance.profit_margin_pct + "% margin", d.finance.profit >= 0 ? "good" : "bad"));
        else if (d.total_employees != null) cells.push(stat("Workforce", num(d.total_employees, 0), num(d.present_today, 0) + " present today"));
        else cells.push(stat("Production · year", num(prod.harvested_kg_year, 0) + " kg", num(prod.yield_per_ha_kg, 0) + " kg / ha"));
        cells.push(stat("Open issues", num(openIssues, 0), openIssues ? (d.active_pest_alerts || 0) + " pest · " + (d.inventory_alerts || 0) + " stock" : "Nothing outstanding", openIssues ? "warn" : "good"));

        var trend = trendCard(d), weather = weatherCard(d.weather, d, null);
        var first = trend
            ? "<section class='dash-row is-trend'>" + trend + weather + "</section>"
            : "<section class='dash-row is-lists'>" + attentionCard(d) + weather + "</section>";
        var second = trend
            ? "<section class='dash-row is-lists'>" + attentionCard(d) + cropsCard(d) + "</section>"
            : "<section class='dash-row is-one'>" + cropsCard(d) + "</section>";

        root.innerHTML = "<div class='dash-stack'><div class='summary-row'>" + cells.join("") + "</div><div id='dashReady' hidden></div>" + first + second + "</div>";
        bindTasks();
        drawTrend(d);
        refreshWeather(d);
        readyForYou();
    }

    /** Work the Autopilot (or a photo plan) prepared for this person: shown only when something is waiting. */
    function readyForYou() {
        var slot = document.getElementById("dashReady");
        if (!slot || !FFMS.prepared || !p.can("autopilot", "view")) return;
        FFMS.api.get("/autopilot").then(function (a) {
            var groups = a.inbox || [], t = a.today || {};
            var done = t.acted ? "<span>" + FFMS.icon("bolt", 13) + " " + t.acted + " done automatically today</span>" : "";
            if (!groups.length && !t.acted) return;
            var n = groups.reduce(function (k, g) { return k + g.cards.length; }, 0);
            slot.hidden = false;
            slot.innerHTML = "<section class='panel-card ready-strip'><div class='card-head'><h3>Ready for you" + (n ? " (" + n + ")" : "") + "</h3>" + done + "<a href='autopilot.php'>Open the Autopilot</a></div>" +
                (groups.length ? FFMS.prepared.render(groups.slice(0, 3)) + (groups.length > 3 ? "<p class='panel-note' style='margin-top:8px'>" + (groups.length - 3) + " more on the <a href='autopilot.php'>Autopilot page</a>.</p>" : "")
                               : "<div class='all-clear'>" + FFMS.icon("check", 18) + "<span>Nothing is waiting for you.</span></div>") + "</section>";
            FFMS.prepared.mount(slot, {});
        }).catch(function () {});
    }

    function bindTasks() {
        root.querySelectorAll("[data-done]").forEach(function (btn) {
            btn.addEventListener("click", function () {
                btn.disabled = true;
                FFMS.api.put("/employee-tasks/" + btn.getAttribute("data-done"), { status: "done" })
                    .then(load).catch(function (err) { btn.disabled = false; p.showAlert("pageAlert", err.message, "error"); });
            });
        });
    }

    load();
})();
