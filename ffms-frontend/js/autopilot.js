/**
 * The Autopilot page: what TNC Agri did on its own, the work it prepared for you to confirm, and how it decides.
 * API: GET /autopilot, POST /autopilot/run, POST /autopilot/events/{id}/undo, PUT /autopilot/settings.
 * Confirming and dismissing prepared work is handled by js/prepared.js.
 */
(function () {
    "use strict";
    var p = FFMS.page, api = FFMS.api, esc = p.escHtml, P = FFMS.prepared;
    var root = document.getElementById("apRoot");
    var ico = function (n, s) { return FFMS.icon(n, s || 16); };
    var data = null;

    var KIND = { acted: ["bolt", "Done automatically"], prepared: ["calendar", "Prepared for you"], alerted: ["alert", "Alert sent"] };
    var JOB = { weather_guard: "Rain guard", advice: "Farm advice", storage: "Storage", market: "Market", livestock: "Livestock", machinery: "Machinery", digest: "Morning summary", audit: "Audit trail" };

    var JOBS = [
        ["drop", "Rain guard", "acts", "When the forecast expects heavy rain over today and tomorrow, planned watering is moved to the first dry day and the field team is told. One tap undoes it."],
        ["drop", "Irrigate now", "prepares", "When the soil-water balance says a field has used half its water, today's watering is prepared with the volume worked out from the field size."],
        ["cart", "Stock running out", "prepares", "From the recent rate of use: a purchase order to the last supplier at the last price paid, enough for 30 days."],
        ["calendar", "Spraying day", "prepares", "With open pest reports, the next dry and calm day (under 1 mm rain, 40% chance, 20 km/h wind) goes on the calendar."],
        ["box", "Storage life", "alerts", "Produce kept close to or past its usual storage life (dry or cold store), with a tip when a cold store has room; humid days ahead for grain."],
        ["star", "Good time to sell", "alerts", "When a recorded market price, after transport, is 10% or more above your four-month average and you have that crop in store."],
        ["alert", "Animal deaths", "alerts", "Three or more deaths of one species within two weeks: the owner, managers and agronomist are told to call the vet."],
        ["sliders", "Servicing by hours", "alerts", "Machines at 90% of their service interval in hours run get a reminder to book the service."],
        ["shield", "Audit trail", "acts", "Once a day the newest audit hash is written down, so removed entries are noticed."]
    ];

    function ago(dt) { return P.ago(dt); }
    function when(dt) { return dt ? new Date(String(dt).replace(" ", "T")).toLocaleString("en-GB", { weekday: "short", day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" }) : "never"; }

    function feed(events) {
        if (!events.length) return "<div class='all-clear'>" + ico("check", 18) + "<span>Nothing has needed doing yet. The Autopilot checks every farm on each pass.</span></div>";
        return "<ul class='ap-feed'>" + events.map(function (e) {
            var k = KIND[e.kind] || ["check", e.kind];
            var undo = e.can_undo ? "<button type='button' class='btn-secondary btn-sm' data-undo='" + e.id + "'>" + ico("undo", 13) + " Undo</button>" : "";
            var undone = e.undone_at ? "<span class='badge badge-grey'>Undone</span>" : "";
            return "<li class='" + (e.undone_at ? "ap-undone" : "") + "'><span class='ap-k " + esc(e.kind) + "' title='" + esc(k[1]) + "'>" + ico(k[0], 14) + "</span>" +
                "<div class='ap-t'>" + esc(e.title) + "</div>" +
                "<div class='ap-s'><span>" + esc(JOB[e.job] || e.job) + "</span>" + (e.farm_name ? "<span>" + esc(e.farm_name) + "</span>" : "") + "<span title='" + esc(when(e.created_at)) + "'>" + esc(ago(e.created_at)) + "</span>" + undone + undo + "</div>" +
                (e.detail ? "<details class='ap-d'><summary>Why</summary>" + esc(e.detail) + "</details>" : "") + "</li>";
        }).join("") + "</ul>";
    }

    function settingsPanel(s) {
        if (!s) return "";
        var row = function (key, label, sub) {
            return "<label class='pref-row'><input type='checkbox' data-set='" + key + "'" + (s["autopilot_" + key] === "1" ? " checked" : "") + "><span><strong>" + esc(label) + "</strong><small class='cell-sub'>" + esc(sub) + "</small></span></label>";
        };
        return "<section class='panel-card'><h3>Switches (administrators)</h3><div class='ap-settings'>" +
            row("enabled", "Autopilot on", "Off: no automatic passes. Run now still works for a one-off check.") +
            row("weather_guard", "Rain guard may move watering", "Off: heavy rain is still reported, but planned watering stays where it is.") +
            row("prepare", "Prepare work to confirm", "Off: alerts only, nothing is prepared.") +
            row("digest", "Morning summary by email/SMS", "Only for people who switched email or SMS on in their alert preferences.") +
            "<div class='ap-rain'>Heavy rain means at least <input type='number' min='2' max='100' step='0.5' id='apRain' value='" + esc(s.autopilot_rain_mm) + "'> mm expected over today and tomorrow" +
            " <button type='button' class='btn-secondary btn-sm' id='apRainSave'>Save</button></div></div></section>";
    }

    function render() {
        var d = data, t = d.today || {}, last = d.last_run;
        var waiting = (d.inbox || []).reduce(function (n, g) { return n + g.cards.length; }, 0);
        var status = d.enabled ? "<span class='ap-status'><span class='ap-dot'></span>On</span>" : "<span class='ap-status'><span class='ap-dot off'></span>Off</span>";
        root.innerHTML =
            "<div class='summary-row'>" +
                "<div class='summary-card'><div class='s-label'>Status</div><div class='s-value'>" + status + "</div><div class='s-sub'>" + (last ? "Last pass " + esc(ago(last.started_at)) + " (" + esc(last.trigger_kind) + ")" : "No pass yet") + "</div></div>" +
                "<div class='summary-card'><div class='s-label'>Done automatically</div><div class='s-value'>" + (t.acted || 0) + "</div><div class='s-sub'>last 24 hours</div></div>" +
                "<div class='summary-card'><div class='s-label'>Waiting for you</div><div class='s-value'>" + waiting + "</div><div class='s-sub'>" + (t.confirmed || 0) + " confirmed in 24 h</div></div>" +
                "<div class='summary-card'><div class='s-label'>Alerts raised</div><div class='s-value'>" + (t.alerted || 0) + "</div><div class='s-sub'>last 24 hours</div></div>" +
            "</div>" +
            "<div class='ap-grid'>" +
                "<section class='panel-card'><div class='card-head'><h3>Ready for you</h3><span>Nothing is saved until you confirm</span></div><div id='apInbox'>" + P.render(d.inbox, { empty: "Nothing is waiting. When the Autopilot finds work worth doing, it appears here ready to confirm." }) + "</div></section>" +
                "<section class='panel-card'><div class='card-head'><h3>What it did</h3><span>" + (last && last.summary ? esc((last.summary.farms || []).length + " farm" + ((last.summary.farms || []).length === 1 ? "" : "s") + " checked in " + last.summary.seconds + " s") : "") + "</span></div>" + feed(d.events || []) + "</section>" +
            "</div>" +
            "<section class='panel-card'><h3>How it decides</h3><p class='panel-note'>The Autopilot uses your own records and the free weather forecast, with fixed rules you can read below; no AI service is involved, so it gives the same answer for the same data. It only acts on its own where that is safe and reversible; everything else waits for a person.</p>" +
                "<div class='ap-jobs'>" + JOBS.map(function (j) {
                    return "<div class='ap-job'><h4>" + ico(j[0], 15) + esc(j[1]) + " <span class='ap-kind " + j[2] + "'>" + j[2] + "</span></h4><p>" + esc(j[3]) + "</p></div>";
                }).join("") + "</div>" +
                (d.can_run ? "<p class='panel-note' style='margin-top:12px'>It runs by itself from the scheduler, and catches up when someone opens the app after a quiet spell. To schedule it on this computer, run once in a terminal:" +
                    "<code class='ap-cmd'>schtasks /Create /SC HOURLY /TN \"TNC Agri Autopilot\" /TR \"C:\\xampp\\php\\php.exe C:\\xampp\\htdocs\\projects\\ffms-backend\\api\\cron\\autopilot.php\"</code></p>" : "") +
            "</section>" + settingsPanel(d.settings);
        wire();
    }

    function wire() {
        P.mount(document.getElementById("apInbox"), { onChange: function () { setTimeout(load, 900); } });
        root.querySelectorAll("[data-undo]").forEach(function (b) {
            b.addEventListener("click", function () {
                b.disabled = true;
                api.post("/autopilot/events/" + b.getAttribute("data-undo") + "/undo", {}).then(function (r) { p.showAlert("pageAlert", r.message, "success"); load(); })
                    .catch(function (e) { b.disabled = false; p.showAlert("pageAlert", e.message, "error"); });
            });
        });
        root.querySelectorAll("[data-set]").forEach(function (c) {
            c.addEventListener("change", function () { save(c.getAttribute("data-set"), c.checked); });
        });
        var rs = document.getElementById("apRainSave");
        if (rs) rs.addEventListener("click", function () { save("rain_mm", document.getElementById("apRain").value); });
    }

    function save(key, val) {
        var body = {}; body[key] = val;
        api.put("/autopilot/settings", body).then(function () { p.showAlert("pageAlert", "Saved.", "success"); load(); })
            .catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
    }

    function load() {
        api.get("/autopilot").then(function (d) {
            data = d;
            var act = document.getElementById("ptActions");
            if (act && d.can_run && !document.getElementById("apRun")) {
                act.innerHTML = "<button type='button' class='btn-primary' id='apRun'>" + ico("bolt", 15) + " Run now</button>";
                document.getElementById("apRun").addEventListener("click", runNow);
            }
            render();
        }).catch(function (e) { root.innerHTML = "<div class='state-empty'>" + esc(e.message) + "</div>"; });
    }

    function runNow() {
        var b = document.getElementById("apRun");
        b.disabled = true; b.innerHTML = ico("refresh", 15) + " Checking your farms…";
        api.post("/autopilot/run", {}).then(function (r) {
            p.showAlert("pageAlert", "Pass finished in " + r.seconds + " s: " + r.acted + " done automatically, " + r.prepared + " prepared, " + r.alerted + " alerts.", "success");
            load();
        }).catch(function (e) { p.showAlert("pageAlert", e.message, "error"); })
          .then(function () { b.disabled = false; b.innerHTML = ico("bolt", 15) + " Run now"; });
    }

    load();
})();
