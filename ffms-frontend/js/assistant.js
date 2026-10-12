/**
 * Sprout — the full conversation page.
 *
 * The page opens as an empty conversation: a greeting, a few questions worth asking, and the box to
 * type in. Nothing else. Everything that used to sit here permanently (the daily briefing, the earlier
 * chats, the administrator switches) is still here, one click away in the bar at the top.
 *
 * The formatter, the source chips and the suggested questions are shared with the floating assistant
 * (js/sprout.js) so the two behave identically. All the intelligence and all the access rules live on
 * the server; nothing sensitive is decided here.
 */
(function () {
    "use strict";
    var p = FFMS.page, api = FFMS.api, esc = p.escHtml, S = FFMS.sprout;
    var root = document.getElementById("aiRoot");
    var convId = null;
    try { convId = parseInt(sessionStorage.getItem("ffms_ai_conv") || "", 10) || null; } catch (e) {}

    // ── Page shell: a slim bar, the conversation, the box to type in ──────────
    root.innerHTML =
        "<header class='ai-bar'>" +
            "<span class='ai-bar-who'><span class='ai-mark'>" + FFMS.icon("sprout", 18) + "</span><strong>Sprout</strong></span>" +
            "<div class='ai-bar-tools'>" +
                "<button type='button' class='ai-tool' id='aiHistoryBtn' hidden aria-haspopup='listbox' aria-expanded='false'>" + FFMS.icon("history", 15) + "History</button>" +
                "<button type='button' class='ai-tool' id='aiNew' hidden>" + FFMS.icon("plus", 15) + "New chat</button>" +
                "<button type='button' class='ai-tool ai-tool-icon' id='aiCog' hidden title='Assistant settings' aria-label='Assistant settings'>" + FFMS.icon("cog", 16) + "</button>" +
            "</div>" +
            "<div class='ai-menu' id='aiHistoryMenu' role='listbox' hidden></div>" +
        "</header>" +
        "<div id='aiNotice'></div>" +
        "<section class='ai-admin' id='aiAdmin' hidden></section>" +
        "<div class='ai-stage' id='aiStage'><div class='ai-thread' id='aiThread'></div></div>" +
        "<form id='aiForm' class='ai-composer'>" +
            "<textarea id='aiInput' rows='1' maxlength='1200' placeholder='Ask Sprout about your farm, or tap the microphone and say it' aria-label='Your question'></textarea>" +
            "<button type='button' class='ai-mic' id='aiMic' hidden aria-label='Speak instead of typing' title='Speak instead of typing'>" + FFMS.icon("mic", 18) + "</button>" +
            "<button type='submit' class='ai-send' id='aiSend' aria-label='Send'>" + FFMS.icon("send", 18) + "</button>" +
        "</form>" +
        "<p class='ai-foot'>Sprout answers from your own records and shows what each answer is based on. Your question and those records are sent to Google's Gemini service, so check anything important. " +
        "<a href='advisor.php'>See the rule-based advice</a>.</p>";

    var stage = document.getElementById("aiStage"), thread = document.getElementById("aiThread");
    // A phone has room for a short prompt only
    if (window.matchMedia && matchMedia("(max-width: 520px)").matches) document.getElementById("aiInput").placeholder = "Ask Sprout, or tap the mic";
    var input = document.getElementById("aiInput"), sendBtn = document.getElementById("aiSend");
    var newBtn = document.getElementById("aiNew"), histBtn = document.getElementById("aiHistoryBtn"), histMenu = document.getElementById("aiHistoryMenu");

    function scrollDown() { stage.scrollTop = stage.scrollHeight; }

    // ── The empty state: a welcome and a few things worth asking ──────────────
    function showWelcome() {
        var name = S.firstName();
        var chips = S.suggestions(4).map(function (q) {
            return "<button type='button' class='ai-prompt' data-q='" + esc(q) + "'>" + esc(q) + FFMS.icon("chevron", 15) + "</button>";
        }).join("");
        var doIt = S.doIt(3).map(function (q) {
            return "<button type='button' class='ai-prompt is-action' data-q='" + esc(q) + "'>" + esc(q) + FFMS.icon("chevron", 15) + "</button>";
        }).join("");
        var brief = p.can("advisor", "view")
            ? "<button type='button' class='ai-prompt is-lead' data-brief='1'>" + FFMS.icon("sun", 16) + "Today's briefing" + FFMS.icon("chevron", 15) + "</button>"
            : "";
        thread.innerHTML =
            "<div class='ai-hello'>" +
                "<span class='ai-hello-mark'>" + FFMS.icon("sprout", 30) + "</span>" +
                "<h1>" + esc(S.greeting() + (name ? ", " + name : "")) + "</h1>" +
                "<p>Ask me anything about your farm &mdash; crops, weather, stock, animals or your team. I answer from your own records.</p>" +
                "<div class='ai-prompts'>" + brief + chips + "</div>" +
                (doIt ? "<h2 class='ai-sub'>Or have Sprout do it &mdash; you confirm before anything is saved</h2><div class='ai-prompts'>" + doIt + "</div>" : "") +
                "<div id='aiWaiting'></div>" +
            "</div>";
        started = false;
        waiting();
    }

    // What the Autopilot has prepared and is waiting for this person: one line, linking to where it can be confirmed
    function waiting() {
        if (!p.can("autopilot", "view")) return;
        api.get("/actions/inbox").then(function (groups) {
            var box = document.getElementById("aiWaiting");
            if (!box || !groups || !groups.length) return;
            var n = groups.reduce(function (k, g) { return k + g.cards.length; }, 0);
            box.innerHTML = "<a class='ai-waiting' href='autopilot.php'>" + FFMS.icon("bolt", 16) + "<span><strong>" + n + " thing" + (n === 1 ? " is" : "s are") + " ready for you to confirm</strong>" +
                "<small>" + esc(groups[0].cards[0].title) + (groups.length > 1 ? " and " + (groups.length - 1) + " more" : "") + "</small></span>" + FFMS.icon("chevron", 15) + "</a>";
        }).catch(function () {});
    }

    function bubble(kind, html, extra) {
        var el = document.createElement("div");
        el.className = "ai-msg ai-" + kind + (extra ? " " + extra : "");
        el.innerHTML = html;
        thread.appendChild(el);
        scrollDown();
        return el;
    }

    // ── Asking ────────────────────────────────────────────────────────────────
    var busy = false, started = false;
    function begin() { if (!started) { thread.innerHTML = ""; started = true; } }

    function ask(text) {
        text = String(text || "").trim();
        if (!text || busy) return;
        begin();
        busy = true; sendBtn.disabled = true; input.value = ""; autosize();
        bubble("user", "<p>" + esc(text) + "</p>");
        var wait = bubble("bot", "<div class='ai-typing'><span></span><span></span><span></span></div><small>Looking through your records…</small>", "is-wait");
        api.post("/assistant/chat", { message: text, conversation_id: convId }).then(function (d) {
            convId = d.conversation_id;
            try { sessionStorage.setItem("ffms_ai_conv", String(convId)); } catch (e) {}
            wait.className = "ai-msg ai-bot"; wait.innerHTML = S.answer(d);
            newBtn.hidden = false;
            loadHistory();
            wait.scrollIntoView({ block: "nearest" });
        }).catch(function (err) {
            wait.className = "ai-msg ai-bot ai-error";
            wait.innerHTML = "<p>" + esc(err.message || "Something went wrong.") + "</p><button type='button' class='btn-secondary btn-sm' data-retry='" + esc(text) + "'>Try again</button>";
        }).then(function () { busy = false; sendBtn.disabled = false; scrollDown(); input.focus(); });
    }

    // The daily briefing, kept out of the way until it is asked for (cached by the server for the day)
    function briefing() {
        if (busy) return;
        begin();
        busy = true; sendBtn.disabled = true;
        bubble("user", "<p>What should I focus on today?</p>");
        var wait = bubble("bot", "<div class='ai-typing'><span></span><span></span><span></span></div><small>Preparing your briefing…</small>", "is-wait");
        api.get("/assistant/briefing").then(function (d) {
            wait.className = "ai-msg ai-bot";
            wait.innerHTML = S.answer(d) + (d.cached ? "<div class='cell-sub'>Prepared earlier today</div>" : "");
            newBtn.hidden = false;
        }).catch(function (e) {
            wait.className = "ai-msg ai-bot ai-error";
            wait.innerHTML = "<p>" + esc(e.message || "The briefing could not be prepared.") + "</p>";
        }).then(function () { busy = false; sendBtn.disabled = false; scrollDown(); });
    }

    // A change Sprout prepared: nothing is saved until Confirm. The server re-checks role and farm scope when it runs.
    function decide(btn) {
        var card = btn.closest(".ai-action"), kind = btn.getAttribute("data-act");
        var msg = card.querySelector(".ai-action-msg"), btns = card.querySelectorAll("[data-act]");
        btns.forEach(function (b) { b.disabled = true; });
        api.post("/assistant/actions/" + card.getAttribute("data-action-id") + "/" + kind, {}).then(function (d) {
            card.className = "ai-action is-" + d.status;
            card.querySelector(".ai-action-head").textContent = d.status === "done" ? "Done" : "Cancelled";
            card.querySelector(".ai-action-foot").innerHTML = "<span class='ai-action-msg'>" + (d.summary || []).map(esc).join(" &middot; ") + "</span>";
            if (d.status === "done") p.showAlert("pageAlert", (d.summary || ["Done"]).join(" · "), "success");
        }).catch(function (err) {
            btns.forEach(function (b) { b.disabled = false; });
            if (msg) { msg.textContent = err.message || "That could not be done."; msg.classList.add("is-error"); }
        });
    }

    // Several changes prepared at once: confirm them in order, stopping at the first that cannot be done
    function confirmAll(btn) {
        var box = btn.closest(".ai-actions"), msg = btn.parentNode.querySelector(".ai-action-msg");
        var cards = Array.prototype.slice.call(box.querySelectorAll(".ai-action.is-pending"));
        btn.disabled = true; msg.classList.remove("is-error"); msg.textContent = "Confirming…";
        var done = 0;
        (function next() {
            var card = cards.shift();
            if (!card) { msg.textContent = done + " done."; btn.remove(); p.showAlert("pageAlert", done + " changes saved.", "success"); return; }
            api.post("/assistant/actions/" + card.getAttribute("data-action-id") + "/confirm", {}).then(function (d) {
                card.className = "ai-action is-" + d.status;
                card.querySelector(".ai-action-head").textContent = "Done";
                card.querySelector(".ai-action-foot").innerHTML = "<span class='ai-action-msg'>" + (d.summary || []).map(esc).join(" &middot; ") + "</span>";
                done++; next();
            }).catch(function (err) { btn.disabled = false; msg.textContent = (err.message || "That could not be done.") + " The ones above are saved."; msg.classList.add("is-error"); });
        })();
    }

    thread.addEventListener("click", function (e) {
        var all = e.target.closest("[data-act-all]");
        if (all) { confirmAll(all); return; }
        var act = e.target.closest("[data-act]");
        if (act) { decide(act); return; }
        if (e.target.closest("[data-brief]")) { briefing(); return; }
        var q = e.target.closest("[data-q]"); if (q) { ask(q.getAttribute("data-q")); return; }
        var r = e.target.closest("[data-retry]"); if (r) { r.closest(".ai-msg").remove(); ask(r.getAttribute("data-retry")); }
    });
    document.getElementById("aiForm").addEventListener("submit", function (e) { e.preventDefault(); ask(input.value); });
    input.addEventListener("keydown", function (e) { if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); ask(input.value); } });
    function autosize() { input.style.height = "auto"; input.style.height = Math.min(input.scrollHeight, 160) + "px"; }
    input.addEventListener("input", autosize);

    // ── Talk instead of type ──────────────────────────────────────────────────
    // The browser's own speech recognition (Chrome, Edge, Safari): nothing extra is installed or paid for. What was heard
    // is shown in the box as it comes, then sent; anything Sprout prepares still waits for Confirm.
    var SR = window.SpeechRecognition || window.webkitSpeechRecognition, mic = document.getElementById("aiMic"), rec = null, heard = "";
    if (SR && mic) {
        mic.hidden = false;
        mic.addEventListener("click", function () {
            if (rec) { rec.stop(); return; }
            rec = new SR();
            rec.lang = "en-GB"; rec.interimResults = true; rec.maxAlternatives = 1; rec.continuous = false;
            heard = "";
            mic.classList.add("is-on"); input.placeholder = "Listening… speak now";
            rec.onresult = function (ev) {
                var t = ""; for (var i = 0; i < ev.results.length; i++) t += ev.results[i][0].transcript;
                heard = t; input.value = t; autosize();
            };
            rec.onerror = function (ev) {
                if (ev.error === "not-allowed" || ev.error === "service-not-allowed") p.showAlert("pageAlert", "Allow the microphone for this site to talk to Sprout.", "error");
                else if (ev.error !== "no-speech" && ev.error !== "aborted") p.showAlert("pageAlert", "Could not hear that (" + ev.error + "). Try again or type it.", "error");
            };
            rec.onend = function () {
                mic.classList.remove("is-on"); input.placeholder = window.innerWidth <= 520 ? "Ask Sprout, or tap the mic" : "Ask Sprout about your farm, or tap the microphone and say it"; rec = null;
                if (heard.trim()) ask(heard.trim());
            };
            try { rec.start(); } catch (err) { rec = null; mic.classList.remove("is-on"); }
        });
    }

    // ── Earlier conversations ─────────────────────────────────────────────────
    function showThread(msgs) {
        if (!msgs || !msgs.length) { showWelcome(); return; }
        thread.innerHTML = ""; started = true;
        msgs.forEach(function (m) {
            if (m.role === "user") bubble("user", "<p>" + esc(m.content) + "</p>");
            else bubble("bot", S.answer(m));
        });
        newBtn.hidden = false;
        scrollDown();
    }
    function openConv(id) {
        api.get("/assistant/conversations/" + id).then(function (msgs) {
            convId = id;
            try { sessionStorage.setItem("ffms_ai_conv", String(id)); } catch (e) {}
            showThread(msgs);
        }).catch(function () { convId = null; showWelcome(); });
    }
    function loadHistory() {
        api.get("/assistant/conversations").then(function (list) {
            histBtn.hidden = !list.length;
            histMenu.innerHTML = list.map(function (c) {
                return "<button type='button' role='option' data-conv='" + c.id + "'>" + esc(c.title) + "</button>";
            }).join("");
        }).catch(function () {});
    }
    function closeHistory() { histMenu.hidden = true; histBtn.setAttribute("aria-expanded", "false"); }
    histBtn.addEventListener("click", function (e) {
        e.stopPropagation();
        var show = histMenu.hidden;
        histMenu.hidden = !show; histBtn.setAttribute("aria-expanded", show ? "true" : "false");
    });
    histMenu.addEventListener("click", function (e) {
        var b = e.target.closest("[data-conv]");
        if (b) { closeHistory(); openConv(parseInt(b.getAttribute("data-conv"), 10)); }
    });
    document.addEventListener("click", function (e) { if (!e.target.closest("#aiHistoryMenu, #aiHistoryBtn")) closeHistory(); });
    newBtn.addEventListener("click", function () {
        convId = null;
        try { sessionStorage.removeItem("ffms_ai_conv"); } catch (e) {}
        showWelcome(); newBtn.hidden = true; input.focus();
    });

    // ── Status and administrator switches (behind the cog) ────────────────────
    api.get("/assistant/settings").then(function (s) {
        var n = document.getElementById("aiNotice");
        if (!s.enabled) n.innerHTML = "<div class='wx-banner warn'>Sprout has been switched off by an administrator. You will see the rule-based advice instead.</div>";
        else if (!s.configured) n.innerHTML = "<div class='wx-banner warn'>Sprout is not connected on this server yet. You will see the rule-based advice instead.</div>";
        if (!s.can_manage) return;
        var cog = document.getElementById("aiCog"), box = document.getElementById("aiAdmin");
        cog.hidden = false;
        box.innerHTML =
            "<h3>Assistant settings</h3>" +
            "<label class='pref-row'><input type='checkbox' id='aiOn'" + (s.enabled ? " checked" : "") + "><span><strong>Use Sprout</strong><small class='cell-sub'>Off means everyone sees the rule-based advice only.</small></span></label>" +
            "<label class='pref-row'><input type='checkbox' id='aiFin'" + (s.share_finance ? " checked" : "") + "><span><strong>Let it look at finance figures</strong><small class='cell-sub'>Profit, invoices, loans and revenue are sent to the AI service only when this is on, and only for owners, accountants and administrators.</small></span></label>";
        cog.addEventListener("click", function () { box.hidden = !box.hidden; });
        function save() {
            api.put("/assistant/settings", { enabled: document.getElementById("aiOn").checked, share_finance: document.getElementById("aiFin").checked })
                .then(function () { p.showAlert("pageAlert", "Settings saved.", "success"); })
                .catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
        }
        document.getElementById("aiOn").addEventListener("change", save);
        document.getElementById("aiFin").addEventListener("change", save);
    }).catch(function () {});

    showWelcome();
    loadHistory();
    if (convId) openConv(convId);
    input.focus();
})();
