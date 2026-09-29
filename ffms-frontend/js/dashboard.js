/**
 * TNC Agri Dashboard — GET /dashboard
 *
 * The API returns only what the signed-in role may see (a worker gets no money figures, an
 * agronomist no payroll ...). This page just renders whichever sections came back, so a hidden
 * section is absent from the data, not merely hidden in the browser.
 *
 * Layout: four headline numbers, then your own tasks beside the weather and what is coming up, with
 * the detail (crop progress, stock, activity, the rest of the numbers) one tab away. Advice is not
 * shown here at all: Sprout raises it in the corner when it matters (js/sprout.js).
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var esc = p.escHtml;
    var root = document.getElementById("dashRoot");

    function num(n, digits) { return Number(n || 0).toLocaleString("en-GB", { maximumFractionDigits: digits == null ? 1 : digits }); }
    function greeting() { var h = new Date().getHours(); return h < 12 ? "Good morning" : (h < 18 ? "Good afternoon" : "Good evening"); }
    function money(n) { return "K " + num(n, 0); }
    function row(label, value, sub) {
        return "<li><span>" + esc(label) + (sub ? "<small class='cell-sub' style='display:block'>" + sub + "</small>" : "") + "</span><strong>" + value + "</strong></li>";
    }
    // Compact weather card in the Apple Weather manner: sky colour follows conditions, big light temperature
    function weatherCard(w, d) {
        var canOpen = p.can("weather", "view");
        if (!w) {
            return card("Weather", empty("No weather logged yet." + (p.can("weather", "create") ? " Add a reading on the Weather page." : "")), canOpen ? ["Forecast", "weather.php"] : null);
        }
        var rain = Number(w.rainfall_mm || 0), temp = w.temp_c, hum = w.humidity_pct;
        var c = rain >= 10 ? ["rain", "rain", "Heavy rain"] : rain >= 1 ? ["rain", "drizzle", "Showers"]
            : (temp != null && temp >= 35) ? ["heat", "thermo", "Very hot"]
            : (hum != null && hum >= 75) ? ["cloud", "cloud", "Humid"]
            : ["clear", "sun", "Clear"];
        var place = d.farm ? d.farm.name : (d.farms && d.farms.length === 1 ? d.farms[0].name : "All farms");
        var tag = canOpen ? "a" : "div", href = canOpen ? " href='weather.php'" : "";
        return "<" + tag + href + " class='wx-mini sky-" + c[0] + "'>" +
            "<div class='wx-mini-top'><span>" + esc(place) + "</span>" + FFMS.icon(c[1], 22) + "</div>" +
            "<div class='wx-mini-temp'>" + (temp != null ? num(temp, 0) + "°" : "--") + "</div>" +
            "<div class='wx-mini-cond'>" + c[2] + "</div>" +
            "<div class='wx-mini-meta'><span>Humidity " + (hum != null ? num(hum, 0) + "%" : "--") + "</span><span>Rain " + num(rain) + " mm</span><span>" + p.fmtDate(w.date) + "</span></div>" +
            "</" + tag + ">";
    }
    function empty(text) { return "<p class='panel-empty'>" + esc(text) + "</p>"; }
    function dayWord(n) { if (n == null) return ""; if (n < 0) return Math.abs(n) + "d overdue"; return n === 0 ? "today" : "in " + n + "d"; }

    function kpi(label, value, sub, tone) {
        return "<article class='kpi" + (tone ? " tone-" + tone : "") + "'><div class='k-label'><span class='k-dot'></span>" + esc(label) + "</div>" +
            "<div class='k-value'>" + value + "</div>" + (sub ? "<div class='k-sub'>" + sub + "</div>" : "") + "</article>";
    }
    function card(title, body, link) {
        return "<article class='panel-card'><div class='card-head'><h3>" + esc(title) + "</h3>" + (link ? "<a href='" + link[1] + "'>" + esc(link[0]) + "</a>" : "") + "</div>" + body + "</article>";
    }

    function load() {
        FFMS.api.get("/dashboard").then(render).catch(function (err) {
            root.innerHTML = "";
            p.showAlert("pageAlert", err.message, "error");
        });
    }

    function header(d) {
        var user = p.currentUser() || {};
        document.getElementById("welcomeTitle").textContent = greeting() + ", " + String(user.name || "").split(" ")[0];
        var where = d.farm ? d.farm.name : (d.farms.length > 1 ? "All " + d.farms.length + " of your farms" : (d.farms[0] ? d.farms[0].name : "TNC Agri"));
        document.getElementById("welcomeSub").textContent = new Date().toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "long" }) + " · " + where;

        // One primary action only: Sprout is always a click away in the corner, so it needs no button here.
        var quick = [["crops", "create", "crops.php", "Add crop"], ["harvests", "create", "harvest.php", "Record harvest"], ["weather", "create", "weather.php", "Log weather"], ["finance_transactions", "create", "finance.php", "Add transaction"]]
            .filter(function (q) { return p.can(q[0], q[1]); })[0];
        document.getElementById("dashActions").innerHTML = quick ? "<a class='btn-primary' href='" + quick[2] + "'>" + quick[3] + "</a>" : "";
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
                "</p>" + (canCreate ? "<a class='btn-primary' href='farms.php'>Create a farm</a>" : "") + "</div>" +
                (d.my_tasks && d.my_tasks.length ? card("My tasks", tasksList(d.my_tasks)) : "");
            bindTasks();
            return;
        }

        // ── Numbers: four headline figures, the rest on request ──
        var openIssues = (d.active_pest_alerts || 0) + (d.inventory_alerts || 0);
        var top = (d.livestock_by_species || []).slice(0, 2).map(function (s) { return esc(s.species) + " " + s.n; }).join(" · ");
        var main = [], more = [];
        main.push(kpi("Active crops", num(d.active_crops, 0), num(d.total_crops, 0) + " recorded · " + num(d.total_acreage_hectares) + " ha"));
        main.push(kpi("Livestock", num(d.livestock_count, 0), top || "No animals recorded"));
        if (d.finance) main.push(kpi("Profit · " + d.finance.period, money(d.finance.profit), d.finance.profit_margin_pct + "% margin", d.finance.profit >= 0 ? "good" : "bad"));
        else if (d.total_employees != null) main.push(kpi("Workforce", num(d.total_employees, 0), num(d.present_today, 0) + " present today"));
        else main.push(kpi("Production (year)", num(d.production.harvested_kg_year, 0) + " kg", num(d.production.yield_per_ha_kg, 0) + " kg / ha"));
        main.push(kpi("Open issues", num(openIssues, 0), openIssues ? (d.active_pest_alerts || 0) + " pest · " + (d.inventory_alerts || 0) + " stock" : "Nothing outstanding", openIssues ? "warn" : "good"));

        more.push(row("Total acreage", num(d.total_acreage_hectares) + " ha", d.fields_count + " field" + (d.fields_count === 1 ? "" : "s")));
        more.push(row("Production (year)", num(d.production.harvested_kg_year, 0) + " kg", num(d.production.yield_per_ha_kg, 0) + " kg / ha"));
        if (d.finance) {
            more.push(row("Revenue · " + d.finance.period, money(d.finance.income), "", "good"));
            more.push(row("Expenses · " + d.finance.period, money(d.finance.expense)));
        }
        if (d.total_employees != null && d.finance) more.push(row("Workforce", num(d.total_employees, 0), num(d.present_today, 0) + " present today"));
        if (d.pending_orders != null) more.push(row("Pending orders", num(d.pending_orders, 0), "awaiting payment or delivery"));
        more.push(row("Inventory alerts", num(d.inventory_alerts, 0), d.expiring_items ? d.expiring_items + " expiring soon" : "low or out of stock", d.inventory_alerts ? "warn" : ""));
        more.push(row("Irrigation", d.irrigation.active + " / " + d.irrigation.systems, d.irrigation.in_maintenance ? d.irrigation.in_maintenance + " in maintenance" : "systems active", d.irrigation.in_maintenance ? "warn" : ""));

        // ── Left column: what this person has to do, then the detail tabs ──
        // Advice used to sit here permanently. It now reaches people through Sprout in the corner,
        // and the full reasoned list is still on the Advisor page.
        var left = [];
        if (d.my_tasks && d.my_tasks.length) left.push(card("My tasks", tasksList(d.my_tasks)));

        var tabs = [];
        tabs.push(["Crops", (d.crop_stages && d.crop_stages.length) ? d.crop_stages.map(function (c) {
            var pct = c.progress_pct == null ? 0 : c.progress_pct;
            return "<div class='stage'><div class='stage-top'><strong>" + esc(c.crop_name) + "</strong><span>" + esc(c.field_name) + "</span></div>" +
                "<div class='progress'><i style='width:" + pct + "%'></i></div>" +
                "<div class='stage-meta'><span>" + esc(c.stage) + (c.progress_pct != null ? " · " + pct + "%" : "") + "</span>" +
                "<span>" + (c.days_to_harvest != null ? "harvest " + dayWord(c.days_to_harvest) : "") + "</span></div></div>";
        }).join("") : empty("No crops are growing right now.")]);
        tabs.push(["Stock & pests",
            "<h4 class='sub-h'>Low stock</h4>" +
            ((d.low_stock_items && d.low_stock_items.length) ? "<ul class='status-list'>" + d.low_stock_items.map(function (i) {
                return "<li><span>" + esc(i.item_name) + "</span><strong>" + num(i.quantity) + " " + esc(i.unit) + "</strong></li>";
            }).join("") + "</ul>" : empty("All stock levels are healthy.")) +
            "<h4 class='sub-h'>Pest &amp; disease</h4>" +
            ((d.pest_alerts && d.pest_alerts.length) ? "<ul class='alert-list'>" + d.pest_alerts.map(function (a) {
                return "<li class='alert-" + (a.severity === "high" ? "danger" : "warn") + "'><strong>" + esc(a.name) + "</strong> · " +
                    esc(a.severity) + " · " + esc(a.field_name || (a.animal_tag ? "Animal " + a.animal_tag : "")) + "</li>";
            }).join("") + "</ul>" : empty("No open pest or disease reports."))]);
        if (d.market_prices) {
            tabs.push(["Prices", d.market_prices.length ? "<ul class='status-list'>" + d.market_prices.map(function (m) {
                return "<li><span>" + esc(m.crop_name) + "</span><strong>" + p.fmtCurrency(m.avg_price) + " /kg</strong></li>";
            }).join("") + "</ul>" : empty("Record sales linked to a harvest to see the average prices you achieved.")]);
        }
        if (d.recent_activity) {
            tabs.push(["Activity", d.recent_activity.length ? "<ul class='activity'>" + d.recent_activity.slice(0, 8).map(function (a) {
                return "<li><strong>" + esc(a.user_name || "System") + "</strong> " + esc(String(a.action).replace(/_/g, " ").toLowerCase()) +
                    (a.details ? " — " + esc(a.details) : "") + "<small>" + esc(a.timestamp) + "</small></li>";
            }).join("") + "</ul>" : empty("No recent activity.")]);
        }
        tabs.push(["Numbers", "<ul class='status-list'>" + more.join("") + "</ul>"]);
        left.push("<article class='panel-card'><div class='seg' role='tablist'>" + tabs.map(function (t, i) {
            return "<button type='button' role='tab' data-seg='" + i + "' class='" + (i === 0 ? "is-active" : "") + "'>" + t[0] + "</button>";
        }).join("") + "</div>" + tabs.map(function (t, i) {
            return "<div class='seg-pane" + (i === 0 ? " is-active" : "") + "' data-pane='" + i + "'>" + t[1] + "</div>";
        }).join("") + "</article>");

        // ── Right column: weather, what is coming up ──
        var w = d.weather, right = [];
        right.push(weatherCard(w, d));
        right.push(card("Coming up",
            (d.expected_harvests && d.expected_harvests.length) ? "<ul class='status-list'>" + d.expected_harvests.slice(0, 5).map(function (h) {
                return "<li><span>" + esc(h.crop_name) + " · " + esc(h.field_name) + "</span><strong>" + p.fmtDate(h.expected_harvest_date) + "</strong></li>";
            }).join("") + "</ul>" : empty("No harvests due in the next 30 days.")));

        root.innerHTML =
            "<section class='kpis'>" + main.join("") + "</section>" +
            "<section class='dash-grid'><div class='dash-col'>" + left.join("") + "</div><div class='dash-col'>" + right.join("") + "</div></section>";

        root.querySelectorAll("[data-seg]").forEach(function (b) {
            b.addEventListener("click", function () {
                var i = b.getAttribute("data-seg");
                root.querySelectorAll("[data-seg]").forEach(function (x) { x.classList.toggle("is-active", x === b); });
                root.querySelectorAll("[data-pane]").forEach(function (x) { x.classList.toggle("is-active", x.getAttribute("data-pane") === i); });
            });
        });
        bindTasks();
    }

    function tasksList(tasks) {
        return "<ul class='task-list'>" + tasks.map(function (t) {
            var done = t.status === "done";
            return "<li class='" + (done ? "is-done" : "") + "'><span>" + esc(t.description) + "<small>" + p.fmtDate(t.date) + "</small></span>" +
                (done ? "<span class='badge badge-green'>Done</span>" : "<button class='btn-secondary btn-sm' data-done='" + t.id + "'>Mark done</button>") + "</li>";
        }).join("") + "</ul>";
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
