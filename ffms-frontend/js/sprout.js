/**
 * Sprout — the farm assistant, available from every page.
 *
 * A small button sits in the corner. Clicking it opens a short conversation in place; the full page
 * (assistant.php) is one click further on. When the farm's own rules raise something worth knowing,
 * Sprout mentions it once in a small bubble instead of it taking up room on the dashboard.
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

    function answerHtml(m) {
        return (m.fallback ? "<div class='ai-flag'>Sprout is unavailable right now &mdash; showing the rule-based advice</div>" : "") +
            md(m.reply || m.content) + sourcesHtml(m.sources);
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
        suggestions: suggestionsFor, greeting: greeting, firstName: firstName
    };

    // ── The floating widget ───────────────────────────────────────────────────
    var here = (global.location.pathname.split("/").pop() || "dashboard.php");
    if (here === "assistant.php") return;                 // the full page is already the assistant
    if (!p.can("assistant", "view")) return;              // role may not use it

    var convId = null;
    try { convId = parseInt(sessionStorage.getItem("ffms_ai_conv") || "", 10) || null; } catch (e) {}

    var wrap = doc.createElement("div");
    wrap.className = "sprout";
    wrap.innerHTML =
        "<div class='sprout-tip' id='sproutTip' hidden></div>" +
        "<div class='sprout-panel' id='sproutPanel' role='dialog' aria-modal='false' aria-label='Sprout, the farm assistant' hidden>" +
            "<header class='sp-head'>" +
                "<span class='sp-mark'>" + FFMS.icon("sprout", 17) + "</span>" +
                "<span class='sp-who'><strong>Sprout</strong><small>Answers from your own records</small></span>" +
                "<a class='sp-icon' href='assistant.php' title='Open the full conversation' aria-label='Open the full conversation'>" + FFMS.icon("expand", 16) + "</a>" +
                "<button type='button' class='sp-icon' id='sproutClose' title='Close' aria-label='Close'>" + FFMS.icon("close", 16) + "</button>" +
            "</header>" +
            "<div class='sp-thread' id='sproutThread' aria-live='polite'></div>" +
            "<form class='sp-form' id='sproutForm'>" +
                "<textarea id='sproutInput' rows='1' maxlength='1200' placeholder='Ask Sprout' aria-label='Ask Sprout'></textarea>" +
                "<button type='submit' class='sp-send' id='sproutSend' aria-label='Send'>" + FFMS.icon("send", 17) + "</button>" +
            "</form>" +
        "</div>" +
        "<button type='button' class='sprout-btn' id='sproutBtn' aria-label='Ask Sprout' aria-expanded='false' title='Ask Sprout'>" +
            FFMS.icon("sprout", 22) + "<span class='sp-dot' id='sproutDot' hidden></span></button>";
    doc.body.appendChild(wrap);

    var panel = doc.getElementById("sproutPanel"), btn = doc.getElementById("sproutBtn");
    var thread = doc.getElementById("sproutThread"), input = doc.getElementById("sproutInput");
    var tip = doc.getElementById("sproutTip"), dot = doc.getElementById("sproutDot");

    function emptyState() {
        var chips = suggestionsFor(3).map(function (q) {
            return "<button type='button' class='sp-chip' data-q='" + esc(q) + "'>" + esc(q) + "</button>";
        }).join("");
        thread.innerHTML = "<div class='sp-empty'><span class='sp-empty-mark'>" + FFMS.icon("sprout", 26) + "</span>" +
            "<p>" + esc(greeting() + (firstName() ? ", " + firstName() : "")) + ". Ask me anything about the farm.</p>" +
            "<div class='sp-chips'>" + chips + "</div></div>";
    }

    function bubble(kind, html, extra) {
        var el = doc.createElement("div");
        el.className = "ai-msg ai-" + kind + (extra ? " " + extra : "");
        el.innerHTML = html;
        thread.appendChild(el);
        thread.scrollTop = thread.scrollHeight;
        return el;
    }

    var busy = false, started = false;
    function ask(text) {
        text = String(text || "").trim();
        if (!text || busy) return;
        if (!started) { thread.innerHTML = ""; started = true; }
        busy = true; input.value = ""; autosize();
        bubble("user", "<p>" + esc(text) + "</p>");
        var wait = bubble("bot", "<div class='ai-typing'><span></span><span></span><span></span></div>", "is-wait");
        api.post("/assistant/chat", { message: text, conversation_id: convId }).then(function (d) {
            convId = d.conversation_id;
            try { sessionStorage.setItem("ffms_ai_conv", String(convId)); } catch (e) {}
            wait.className = "ai-msg ai-bot"; wait.innerHTML = answerHtml(d);
        }).catch(function (err) {
            wait.className = "ai-msg ai-bot ai-error";
            wait.innerHTML = "<p>" + esc(err.message || "Something went wrong.") + "</p>" +
                "<button type='button' class='btn-secondary btn-sm' data-retry='" + esc(text) + "'>Try again</button>";
        }).then(function () {
            busy = false; thread.scrollTop = thread.scrollHeight; input.focus();
        });
    }

    function autosize() { input.style.height = "auto"; input.style.height = Math.min(input.scrollHeight, 110) + "px"; }

    function open(question) {
        hideTip(true);
        if (!started) emptyState();
        panel.hidden = false;
        // let the browser apply the hidden->shown change before the transition class
        requestAnimationFrame(function () { wrap.classList.add("is-open"); });
        btn.setAttribute("aria-expanded", "true");
        if (question) ask(question); else setTimeout(function () { input.focus(); }, 120);
    }
    function close() {
        wrap.classList.remove("is-open");
        btn.setAttribute("aria-expanded", "false");
        setTimeout(function () { if (!wrap.classList.contains("is-open")) panel.hidden = true; }, 180);
    }
    function toggle() { if (wrap.classList.contains("is-open")) close(); else open(); }

    btn.addEventListener("click", function () { toggle(); });
    doc.getElementById("sproutClose").addEventListener("click", close);
    doc.getElementById("sproutForm").addEventListener("submit", function (e) { e.preventDefault(); ask(input.value); });
    input.addEventListener("input", autosize);
    input.addEventListener("keydown", function (e) {
        if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); ask(input.value); }
    });
    thread.addEventListener("click", function (e) {
        var c = e.target.closest("[data-q]"); if (c) { ask(c.getAttribute("data-q")); return; }
        var r = e.target.closest("[data-retry]"); if (r) { r.closest(".ai-msg").remove(); ask(r.getAttribute("data-retry")); }
    });
    doc.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && wrap.classList.contains("is-open")) close();
    });

    // ── The one thing worth mentioning ────────────────────────────────────────
    // Comes from the farm's own rules (free and instant), not from the AI service, so opening a page
    // never costs an AI question. Shown once per visit, and never while the panel is open.
    function hideTip(silent) {
        tip.hidden = true;
        if (!silent) { try { sessionStorage.setItem("ffms_sprout_tip", "seen"); } catch (e) {} }
    }
    function showTip() {
        var seen = false;
        try { seen = sessionStorage.getItem("ffms_sprout_tip") === "seen"; } catch (e) {}
        if (seen || !p.can("advisor", "view")) return;
        api.get("/advisor?limit=8").then(function (a) {
            var top = (a.recommendations || []).filter(function (r) { return r.priority === "urgent" || r.priority === "high"; })[0];
            if (!top) return;
            dot.hidden = false;
            var body = String(top.body || "");
            tip.innerHTML = "<button type='button' class='sp-tip-x' data-tip-close aria-label='Dismiss'>" + FFMS.icon("close", 14) + "</button>" +
                "<strong>" + esc(top.title) + "</strong>" +
                "<p>" + esc(body.length > 130 ? body.slice(0, 127) + "…" : body) + "</p>" +
                "<button type='button' class='sp-tip-go' data-tip-ask='" + esc(top.title) + "'>Ask Sprout about this</button>";
            tip.hidden = false;
            if (wrap.classList.contains("is-open")) tip.hidden = true;
        }).catch(function () {});
    }
    tip.addEventListener("click", function (e) {
        if (e.target.closest("[data-tip-close]")) { hideTip(); dot.hidden = true; return; }
        var g = e.target.closest("[data-tip-ask]");
        if (g) { hideTip(); dot.hidden = true; open("What should I do about: " + g.getAttribute("data-tip-ask") + "?"); }
    });
    setTimeout(showTip, 2600);
})(window);
