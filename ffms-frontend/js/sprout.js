/**
 * Sprout — the farm assistant, available from every page.
 *
 * Sprout is an item on the bottom bar that opens the full conversation page (assistant.php). When the farm's own
 * rules raise something urgent, a small dot on that item says so, instead of it taking up room on the dashboard.
 *
 * This file also owns the pieces the full Assistant page shares with the bubble (the safe formatter,
 * the source chips, the suggested questions), so both behave the same way. All the intelligence and
 * every access rule stay on the server.
 */
(function (global) {
    "use strict";
    if (!global.FFMS || !FFMS.page || global.FFMS_BLOCKED) return;

    var doc = document, p = FFMS.page, api = FFMS.api, esc = p.escHtml;

    // ── Shared pieces (also used by js/assistant.js) ──────────────────────────

    /** Escapes everything, then allows **bold** and "- " bullets. Nothing else from the model is trusted. */
    function md(text) {
        var lines = esc(String(text || "")).split(/\r?\n/), html = "", inList = false;
        function inline(s) { return s.replace(/\*\*([^*]+)\*\*/g, "<strong>$1</strong>"); }
        lines.forEach(function (raw) {
            var line = raw.trim(), m = /^[-*•]\s+(.*)$/.exec(line);
            if (m) { if (!inList) { html += "<ul>"; inList = true; } html += "<li>" + inline(m[1]) + "</li>"; }
            else {
                if (inList) { html += "</ul>"; inList = false; }
                if (line) html += "<p>" + inline(line) + "</p>";
            }
        });
        if (inList) html += "</ul>";
        return html || "<p></p>";
    }

    function sourcesHtml(list) {
        if (!list || !list.length) return "";
        return "<div class='ai-sources'><span>Based on</span>" + list.map(function (s) {
            return "<i>" + esc(s.label) + "</i>";
        }).join("") + "</div>";
    }

    /** A change Sprout has prepared: what would happen, with Confirm and Cancel. Nothing is saved until Confirm. */
    function actionCard(a) {
        var st = a.status || "pending";
        var head = { pending: "Sprout has prepared this change", done: "Done", cancelled: "Cancelled", expired: "Expired", failed: "Could not be done" }[st] || st;
        var lines = (a.lines || []).map(function (l) { return "<li>" + esc(l) + "</li>"; }).join("");
        var foot = st === "pending"
            ? "<div class='ai-action-foot'><button type='button' class='btn-primary btn-sm' data-act='confirm'>Confirm</button>" +
              "<button type='button' class='btn-secondary btn-sm' data-act='cancel'>Cancel</button><span class='ai-action-msg' role='status'></span></div>"
            : (st === "done" && a.summary && a.summary.length ? "<div class='ai-action-foot'><span class='ai-action-msg'>" + a.summary.map(esc).join(" &middot; ") + "</span></div>"
              : (st === "expired" ? "<div class='ai-action-foot'><span class='ai-action-msg'>Ask Sprout again if you still want this.</span></div>" : ""));
        return "<div class='ai-action is-" + st + "' data-action-id='" + a.id + "'><div class='ai-action-head'>" + esc(head) + "</div>" +
            "<div class='ai-action-title'>" + esc(a.title || "") + "</div><ul>" + lines + "</ul>" + foot + "</div>";
    }
    function actionsHtml(list) {
        if (!list || !list.length) return "";
        var pending = list.filter(function (a) { return (a.status || "pending") === "pending"; }).length;
        return "<div class='ai-actions'>" + list.map(actionCard).join("") +
            (pending > 1 ? "<div class='ai-actions-all'><button type='button' class='btn-primary btn-sm' data-act-all='1'>Confirm all " + pending + "</button><span class='ai-action-msg' role='status'></span></div>" : "") + "</div>";
    }

    function answerHtml(m) {
        return (m.fallback ? "<div class='ai-flag'>Sprout is unavailable right now &mdash; showing the rule-based advice</div>" : "") +
            md(m.reply || m.content) + actionsHtml(m.actions) + sourcesHtml(m.sources);
    }

    /** Suggested questions this role can actually get an answer to; the server filters again. */
    var SUGGESTIONS = [
        ["What should I focus on today?", true],
        ["What is the weather doing this week?", "weather"],
        ["What is the situation with my crops?", "crops"],
        ["Is anything running low?", "inventory"],
        ["Any pests I should act on this week?", "pest_disease_reports"],
        ["Is there an animal I should not sell milk or meat from?", "animal_treatments"],
        ["What are my tasks today?", "my_work"],
        ["What tasks are overdue for the team?", "employee_tasks"],
        ["Which invoices are overdue?", "invoices"],
        ["What is our profit this year?", "finance_transactions|summary"],
        ["What should I plant next, and where?", "crop_selection"],
        ["When is the best day to spray this week?", "advisor"]
    ];
    /** Things Sprout can do, not just answer: shown on the welcome screen to the roles that may do them. */
    var DO_IT = [
        ["Log that we sprayed the tomatoes with Mancozeb today, 2 kg", "crop_activities|create"],
        ["Ask Agnes to weed the home plot on Friday", "employee_tasks|create"],
        ["We harvested 500 kg of onions today", "harvests|create"],
        ["We paid K450 for fuel today", "finance_transactions|create"],
        ["Remind me to top-dress the maize with urea next Monday", "reminders|create"],
        ["There is fall armyworm on Maize Block A, quite bad", "pest_disease_reports|create"]
    ];
    function actionSuggestionsFor(limit) {
        return DO_IT.filter(function (s) {
            var parts = s[1].split("|");
            return api.can(parts[0], parts[1] || "view");
        }).map(function (s) { return s[0]; }).slice(0, limit || 3);
    }
    function suggestionsFor(limit) {
        return SUGGESTIONS.filter(function (s) {
            if (s[1] === true) return true;
            var parts = String(s[1]).split("|");
            return api.can(parts[0], parts[1] || "view");
        }).map(function (s) { return s[0]; }).slice(0, limit || 4);
    }

    function greeting() { var h = new Date().getHours(); return h < 12 ? "Good morning" : (h < 18 ? "Good afternoon" : "Good evening"); }
    function firstName() { return String((p.currentUser() || {}).name || "").split(" ")[0]; }

    global.FFMS.sprout = {
        name: "Sprout", md: md, sources: sourcesHtml, answer: answerHtml,
        suggestions: suggestionsFor, doIt: actionSuggestionsFor, actionCard: actionCard, greeting: greeting, firstName: firstName
    };

    // ── Sprout on the bottom bar ──────────────────────────────────────────────
    // There is no floating button: Sprout is the bar's Sprout item (and its own page). When the farm's own rules
    // raise something urgent, a small dot marks that item and its tooltip says what. The rules are free and
    // instant, not an AI call, so opening a page never costs a question.
    var here = (global.location.pathname.split("/").pop() || "dashboard.php");
    if (here === "assistant.php") return;                 // the full page is already the assistant
    if (!p.can("assistant", "view") || !p.can("advisor", "view")) return;
    setTimeout(function () {
        var link = doc.querySelector(".dock-item[href='assistant.php']");
        if (!link) return;
        api.get("/advisor?limit=8").then(function (a) {
            var top = (a.recommendations || []).filter(function (r) { return r.priority === "urgent" || r.priority === "high"; })[0];
            if (!top) return;
            var flag = doc.createElement("span");
            flag.className = "dock-flag";
            link.appendChild(flag);
            link.title = "Sprout: " + top.title;
        }).catch(function () {});
    }, 1200);
})(window);
