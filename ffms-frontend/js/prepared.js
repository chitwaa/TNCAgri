/**
 * Prepared work: what the system worked out for a person to confirm (from the Autopilot, a photo diagnosis or Sprout).
 *
 *   FFMS.prepared.render(groups, opts)   HTML for a list of groups as returned by GET /actions/inbox (or a photo plan)
 *   FFMS.prepared.mount(container, opts) wires Confirm / Dismiss on whatever render() produced inside container
 *       opts.onChange(result)            called after anything is confirmed or dismissed (to refresh counts)
 *
 * A group is one step or a plan of several. Each step shows exactly what would happen, why it was suggested, and any
 * values the person may adjust first (a quantity, who does the work). Nothing is saved until Confirm; the server checks
 * the person's role and farm again for every step, so these buttons only ever ask.
 */
(function (global) {
    "use strict";
    if (!global.FFMS || !FFMS.page) return;
    var p = FFMS.page, api = FFMS.api, esc = p.escHtml;
    var ico = function (n, s) { return FFMS.icon(n, s || 16); };

    var SOURCE = { autopilot: ["bolt", "Autopilot"], photo: ["camera", "From a photo"], sprout: ["sprout", "Sprout"] };
    var ACTION_ICON = { irrigation: "drop", purchase_order: "cart", reminder: "calendar", task: "user", pest_report: "bug",
                        crop_activity: "leaf", stock_change: "box", harvest: "crop", expense: "file" };

    function ago(dt) {
        if (!dt) return "";
        var s = (Date.now() - new Date(String(dt).replace(" ", "T")).getTime()) / 1000;
        if (s < 60) return "just now";
        if (s < 3600) return Math.round(s / 60) + " min ago";
        if (s < 86400) return Math.round(s / 3600) + " h ago";
        return Math.round(s / 86400) + " d ago";
    }

    function input(c, key, spec) {
        var id = "pa_" + c.id + "_" + key;
        var html = "<label class='pa-edit' for='" + id + "'><span>" + esc(spec.label || key) + "</span>";
        if (spec.type === "select") {
            html += "<select id='" + id + "' data-ov='" + esc(key) + "'><option value=''>— nobody yet —</option>" +
                (spec.options || []).map(function (o) { return "<option value='" + esc(o[0]) + "'" + (spec.value != null && String(spec.value) === String(o[0]) ? " selected" : "") + ">" + esc(o[1]) + "</option>"; }).join("") + "</select>";
        } else if (spec.type === "date") {
            html += "<input type='date' id='" + id + "' data-ov='" + esc(key) + "'>";
        } else {
            var cur = c.args_value != null ? c.args_value : "";
            html += "<input type='number' step='any' id='" + id + "' data-ov='" + esc(key) + "'" + (spec.min != null ? " min='" + spec.min + "'" : "") +
                    (spec.max != null ? " max='" + spec.max + "'" : "") + " value='" + esc(spec.value != null ? spec.value : cur) + "' inputmode='decimal'>";
        }
        html += "</label>";
        if (spec.hint) html += "<div class='pa-hint'>" + esc(spec.hint) + "</div>";
        return html;
    }

    function step(c, inPlan) {
        var st = c.status || "pending";
        var edits = "";
        if (st === "pending" && c.editable) Object.keys(c.editable).forEach(function (k) { edits += input(c, k, c.editable[k]); });
        var head = st === "pending" ? "" : "<span class='pa-state'>" + esc({ done: "Done", cancelled: "Dismissed", expired: "Expired", skipped: "Skipped" }[st] || st) + "</span>";
        var foot = "";
        if (!inPlan && st === "pending") {
            foot = "<div class='pa-foot'><button type='button' class='btn-primary btn-sm' data-pa='confirm'>" + ico("tick", 14) + " Confirm</button>" +
                   "<button type='button' class='btn-secondary btn-sm' data-pa='dismiss'>Dismiss</button><span class='pa-msg' role='status'></span></div>";
        } else if (st !== "pending" && c.summary && c.summary.length) {
            foot = "<div class='pa-foot'><span class='pa-msg'>" + c.summary.map(esc).join(" &middot; ") + "</span></div>";
        }
        return "<div class='pa-step is-" + esc(st) + "' data-pa-id='" + c.id + "'>" +
            "<div class='pa-step-top'><span class='pa-ico'>" + ico(ACTION_ICON[c.action] || "check", 15) + "</span><strong>" + esc(c.title) + "</strong>" + head + "</div>" +
            "<ul class='pa-lines'>" + (c.lines || []).map(function (l) { return "<li>" + esc(l) + "</li>"; }).join("") + "</ul>" +
            (c.reason ? "<details class='pa-why'><summary>Why?</summary><p>" + esc(c.reason) + "</p></details>" : "") +
            (edits ? "<div class='pa-edits'>" + edits + "</div>" : "") + foot + "</div>";
    }

    function group(g) {
        var src = SOURCE[g.source] || ["check", "Prepared"];
        var meta = "<span class='pa-src'>" + ico(src[0], 13) + esc(src[1]) + "</span>" + (g.farm_name ? "<span>" + esc(g.farm_name) + "</span>" : "") + "<span>" + esc(ago(g.created_at)) + "</span>";
        if (!g.is_plan) return "<article class='pa-group' data-pa-group='" + g.plan_id + "'><div class='pa-meta'>" + meta + "</div>" + step(g.cards[0], false) + "</article>";
        var pending = g.cards.filter(function (c) { return (c.status || "pending") === "pending"; }).length;
        return "<article class='pa-group is-plan' data-pa-group='" + g.plan_id + "' data-pa-plan='" + g.plan_id + "'>" +
            "<div class='pa-meta'>" + meta + "<span class='pa-count'>" + g.cards.length + " steps</span></div>" +
            (g.title ? "<h4 class='pa-plan-title'>" + esc(g.title) + "</h4>" : "") +
            "<ol class='pa-plan'>" + g.cards.map(function (c) { return "<li>" + step(c, true) + "</li>"; }).join("") + "</ol>" +
            (pending ? "<div class='pa-foot pa-plan-foot'><button type='button' class='btn-primary btn-sm' data-pa-plan-do='confirm'>" + ico("tick", 14) + " Confirm plan</button>" +
                "<button type='button' class='btn-secondary btn-sm' data-pa-plan-do='dismiss'>Dismiss plan</button><span class='pa-msg' role='status'></span></div>" : "") +
            "</article>";
    }

    function render(groups, opts) {
        opts = opts || {};
        if (!groups || !groups.length) return "<div class='all-clear'>" + ico("check", 18) + "<span>" + esc(opts.empty || "Nothing is waiting for you.") + "</span></div>";
        return "<div class='pa-list'>" + groups.map(group).join("") + "</div>";
    }

    /** The adjusted values typed into one step (only the ones that were filled in). */
    function overridesOf(el) {
        var ov = {};
        el.querySelectorAll("[data-ov]").forEach(function (i) { if (i.value !== "") ov[i.getAttribute("data-ov")] = i.value; else if (i.tagName === "SELECT") ov[i.getAttribute("data-ov")] = ""; });
        return ov;
    }

    function setStep(el, st, summary) {
        el.className = "pa-step is-" + st;
        var top = el.querySelector(".pa-step-top");
        if (top && !top.querySelector(".pa-state")) top.insertAdjacentHTML("beforeend", "<span class='pa-state'></span>");
        if (top) top.querySelector(".pa-state").textContent = { done: "Done", cancelled: "Dismissed", skipped: "Skipped" }[st] || st;
        var ed = el.querySelector(".pa-edits"); if (ed) ed.remove();
        var foot = el.querySelector(".pa-foot");
        var html = "<div class='pa-foot'><span class='pa-msg'>" + (summary || []).map(esc).join(" &middot; ") + "</span></div>";
        if (foot) foot.outerHTML = html; else if (summary && summary.length) el.insertAdjacentHTML("beforeend", html);
    }

    function mount(container, opts) {
        opts = opts || {};
        container.addEventListener("click", function (e) {
            var one = e.target.closest("[data-pa]");
            if (one) {
                var el = one.closest(".pa-step"), id = el.getAttribute("data-pa-id"), what = one.getAttribute("data-pa");
                var btns = el.querySelectorAll("[data-pa]"), msg = el.querySelector(".pa-msg");
                btns.forEach(function (b) { b.disabled = true; });
                api.post("/actions/" + id + "/" + what, what === "confirm" ? { override: overridesOf(el) } : {}).then(function (d) {
                    setStep(el, d.status, d.summary);
                    if (d.status === "done") p.showAlert("pageAlert", (d.summary || ["Done"]).join(" · "), "success");
                    if (opts.onChange) opts.onChange(d);
                }).catch(function (err) {
                    btns.forEach(function (b) { b.disabled = false; });
                    if (msg) { msg.textContent = err.message || "That could not be done."; msg.classList.add("is-error"); }
                });
                return;
            }
            var plan = e.target.closest("[data-pa-plan-do]");
            if (plan) {
                var box = plan.closest("[data-pa-plan]"), planId = box.getAttribute("data-pa-plan"), act = plan.getAttribute("data-pa-plan-do");
                var pbtns = box.querySelectorAll("[data-pa-plan-do]"), pmsg = box.querySelector(".pa-plan-foot .pa-msg");
                var overrides = {};
                box.querySelectorAll(".pa-step.is-pending").forEach(function (s) { var o = overridesOf(s); if (Object.keys(o).length) overrides[s.getAttribute("data-pa-id")] = o; });
                pbtns.forEach(function (b) { b.disabled = true; });
                pmsg.textContent = act === "confirm" ? "Working through the steps…" : "";
                pmsg.classList.remove("is-error");
                api.post("/actions/plans/" + planId + "/" + act, act === "confirm" ? { overrides: overrides } : {}).then(function (d) {
                    (d.results || []).forEach(function (r) { var s = box.querySelector("[data-pa-id='" + r.id + "']"); if (s) setStep(s, r.status, r.summary); });
                    if (d.failed) {
                        pbtns.forEach(function (b) { b.disabled = false; });
                        pmsg.textContent = "Stopped: " + d.failed.message + " The steps above it are done; fix this and confirm again.";
                        pmsg.classList.add("is-error");
                    } else {
                        box.querySelector(".pa-plan-foot").innerHTML = "<span class='pa-msg'>" + (act === "confirm" ? "All steps done." : "Plan dismissed. Nothing was changed.") + "</span>";
                        if (act === "confirm") p.showAlert("pageAlert", "Plan confirmed: " + (d.results || []).length + " steps done.", "success");
                    }
                    if (opts.onChange) opts.onChange(d);
                }).catch(function (err) {
                    pbtns.forEach(function (b) { b.disabled = false; });
                    pmsg.textContent = err.message || "That could not be done."; pmsg.classList.add("is-error");
                });
            }
        });
    }

    FFMS.prepared = { render: render, mount: mount, ago: ago };
})(window);
