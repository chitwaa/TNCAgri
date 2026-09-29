/**
 * FFMS Farm Advisor — GET /advisor, POST /advisor/feedback
 * Renders recommendations with their reasoning and a "was this useful?" control.
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var esc = p.escHtml;
    var current = "";        // selected category
    var data = null;

    var CAT_ORDER = ["irrigation", "weather", "spraying", "disease", "stock", "harvest", "data"];
    var CAT_ICON = { irrigation: "drop", weather: "cloud", spraying: "flask", disease: "bug", stock: "box", harvest: "crop", data: "sliders" };
    function catIcon(c) { return CAT_ICON[c] ? FFMS.icon(CAT_ICON[c], 16) : ""; }
    var feedbackGiven = {};
    try { feedbackGiven = JSON.parse(sessionStorage.getItem("ffms_adv_feedback") || "{}"); } catch (e) {}

    function load(refresh) {
        var qs = [];
        if (current) qs.push("category=" + encodeURIComponent(current));
        if (refresh) qs.push("refresh=1");
        FFMS.api.get("/advisor" + (qs.length ? "?" + qs.join("&") : "")).then(function (d) { data = d; render(); })
            .catch(function (err) {
                document.getElementById("advList").innerHTML = "";
                p.showAlert("pageAlert", err.message, "error");
            });
    }

    function farmBanners(farms) {
        return (farms || []).map(function (f) {
            var w = f.weather || {};
            if (w.available && !w.stale) {
                return "<span class='adv-farm ok'>" + esc(f.name) + " · weather updated " + esc(String(w.fetched_at || "").slice(11, 16)) + "</span>";
            }
            if (w.available && w.stale) return "<span class='adv-farm warn'>" + esc(f.name) + " · offline, using saved forecast</span>";
            return "<span class='adv-farm warn'>" + esc(f.name) + " · no weather data</span>";
        }).join("");
    }

    function render() {
        document.getElementById("cntUrgent").textContent = data.counts.urgent;
        document.getElementById("cntHigh").textContent   = data.counts.high;
        document.getElementById("cntNormal").textContent = data.counts.normal;
        document.getElementById("advFarms").innerHTML = "<div class='adv-farms'>" + farmBanners(data.farms) + "</div>";
        document.getElementById("advDisclaimer").textContent = data.disclaimer || "";

        // Category chips built from what came back (when unfiltered) so empty categories don't clutter
        if (!current) {
            var present = {};
            data.recommendations.forEach(function (r) { present[r.category] = r.category_label; });
            var chips = "<button class='chip is-active' data-cat=''>All</button>" + CAT_ORDER.filter(function (c) { return present[c]; }).map(function (c) {
                return "<button class='chip' data-cat='" + c + "'>" + catIcon(c) + esc(present[c]) + "</button>";
            }).join("");
            document.getElementById("advChips").innerHTML = chips;
            document.querySelectorAll("#advChips .chip").forEach(function (b) {
                b.addEventListener("click", function () {
                    current = b.getAttribute("data-cat");
                    document.querySelectorAll("#advChips .chip").forEach(function (x) { x.classList.toggle("is-active", x === b); });
                    load(false);
                });
            });
        }

        var list = document.getElementById("advList");
        if (!data.recommendations.length) {
            list.innerHTML = "<div class='access-denied'><div class='access-denied-icon'>" + FFMS.icon("check", 26) + "</div><h2>Nothing needs your attention</h2>" +
                "<p>" + (data.farms.length ? "The advisor found no action to recommend right now. It re-checks your records and the forecast every time you open this page." : "You have no farms yet. Ask your farm owner or an administrator to add you to a farm.") + "</p></div>";
            return;
        }
        list.innerHTML = data.recommendations.map(cardHtml).join("");
        list.querySelectorAll("[data-fb]").forEach(function (b) {
            b.addEventListener("click", function () { sendFeedback(b); });
        });
    }

    function cardHtml(r) {
        var done = feedbackGiven[r.id];
        var where = [r.farm_name, r.field_name].filter(Boolean).map(esc).join(" · ");
        return "<article class='adv-card prio-" + esc(r.priority) + "' data-id='" + esc(r.id) + "'>" +
            "<div class='adv-top'><span class='adv-cat'>" + catIcon(r.category) + esc(r.category_label) + "</span>" +
            "<span class='adv-prio prio-" + esc(r.priority) + "'>" + esc(r.priority_label) + "</span></div>" +
            "<h3>" + esc(r.title) + "</h3>" +
            "<p class='adv-body'>" + esc(r.body) + "</p>" +
            (where ? "<p class='adv-where'>" + where + "</p>" : "") +
            "<details class='adv-why'><summary>Why this advice?</summary><ul>" + r.why.map(function (w) { return "<li>" + esc(w) + "</li>"; }).join("") + "</ul>" +
            "<p class='adv-conf conf-" + esc(r.confidence) + "'><strong>" + esc(r.confidence_label) + "</strong>" + (r.confidence_note ? " — " + esc(r.confidence_note) : "") + "</p></details>" +
            "<div class='adv-foot'><div class='adv-actions'>" + r.actions.map(function (a) { return "<a class='btn-secondary btn-sm' href='" + esc(a.url) + "'>" + esc(a.label) + "</a>"; }).join("") + "</div>" +
            "<div class='adv-feedback'>" + (done ? "<small>Thanks for the feedback</small>" :
                "<small>Useful?</small><button class='fb' data-fb='1' data-rule='" + esc(r.rule) + "' data-id='" + esc(r.id) + "' data-farm='" + esc(r.farm_id) + "' aria-label='Useful' title='Useful'>" + FFMS.icon("up", 16) + "</button>" +
                "<button class='fb' data-fb='0' data-rule='" + esc(r.rule) + "' data-id='" + esc(r.id) + "' data-farm='" + esc(r.farm_id) + "' aria-label='Not useful' title='Not useful'>" + FFMS.icon("down", 16) + "</button>") + "</div></div></article>";
    }

    function sendFeedback(btn) {
        var id = btn.getAttribute("data-id");
        var box = btn.parentNode;
        FFMS.api.post("/advisor/feedback", {
            rec_id: id, rule: btn.getAttribute("data-rule"), farm_id: parseInt(btn.getAttribute("data-farm"), 10),
            helpful: btn.getAttribute("data-fb") === "1" ? 1 : 0
        }).then(function () {
            feedbackGiven[id] = 1;
            try { sessionStorage.setItem("ffms_adv_feedback", JSON.stringify(feedbackGiven)); } catch (e) {}
            box.innerHTML = "<small>Thanks for the feedback</small>";
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    }

    document.getElementById("btnAdvRefresh").addEventListener("click", function () {
        var b = this; b.disabled = true;
        load(true);
        setTimeout(function () { b.disabled = false; }, 1500);
    });

    load(false);
})();
