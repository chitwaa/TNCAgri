/**
 * FFMS option lists: dropdowns people can add to.
 *
 * Every dropdown with an "Other" choice is filled from the server (GET /options). Choosing "Other" shows a box for a
 * new name. The record is then saved with  field = "other"  and  field_other = the name, and the server puts the name
 * on the list for everyone, or reuses the option when it is already there (any letter case or spelling of the same
 * words). The lists live in the database; this file only keeps them for the current page view.
 *
 *   FFMS.lists.ready()                          Promise of every list
 *   FFMS.lists.setup(select, key, opts)         fill a dropdown and give it its "new name" box (opts.current, opts.empty)
 *   FFMS.lists.set(select, value)               choose a stored value (an edit form, a reset)
 *   FFMS.lists.values(select, name)             { name: value, name_other: typed } for a request body
 *   FFMS.lists.problem(select)                  a message when "Other" is chosen but no name typed, else null
 *   FFMS.lists.filter(select, key, allLabel)    fill a filter dropdown
 *   FFMS.lists.label(key, value)                what to show for a stored value
 *   FFMS.lists.refresh()                        load the lists again and refill every dropdown on the page
 */
(function (global) {
    "use strict";
    if (!global.FFMS || !FFMS.api) return;
    var api = FFMS.api, OTHER = "other";
    var lists = null, loading = null, wired = [];

    function esc(s) { return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#39;"); }
    /** The same key the server uses to spot duplicates: "  Rain-Gun " -> "rain_gun". */
    function key(s) { return String(s || "").toLowerCase().trim().replace(/[^\p{L}\p{N}]+/gu, "_").replace(/^_+|_+$/g, ""); }
    function pretty(v) { return String(v || "").replace(/_/g, " ").replace(/^./, function (c) { return c.toUpperCase(); }); }

    function ready() {
        if (lists) return Promise.resolve(lists);
        if (!loading) {
            loading = api.get("/options").then(function (d) { lists = d || {}; return lists; })
                .catch(function () { loading = null; return {}; });    // try again next time; the page still works with plain values
        }
        return loading;
    }
    function list(k) { return (lists && lists[k]) || { noun: "option", options: [] }; }
    function find(k, text) {
        var t = key(text);
        if (!t) return null;
        return list(k).options.filter(function (o) { return o.value === t || key(o.value) === t || key(o.label) === t; })[0] || null;
    }
    function label(k, v) {
        if (v == null || v === "") return "";
        if (v === OTHER) return "Other";
        var o = list(k).options.filter(function (x) { return x.value === v; })[0];
        return o ? o.label : pretty(v);
    }

    /** The "new name" box that sits under a dropdown and shows only while "Other" is chosen. */
    function box(sel) {
        if (sel._other) return sel._other;
        var wrap = document.createElement("div");
        wrap.className = "other-box"; wrap.hidden = true;
        var noun = list(sel.getAttribute("data-list")).noun;
        wrap.innerHTML = "<input type='text' class='other-input' maxlength='60' autocomplete='off'" +
            (sel.id ? " id='" + esc(sel.id) + "_other'" : "") + (sel.name ? " name='" + esc(sel.name) + "_other'" : "") +
            " placeholder='Type the new " + esc(noun) + "' aria-label='New " + esc(noun) + "'>" +
            "<small class='field-hint other-hint'>It is added to this list for everyone once you save.</small>";
        sel.parentNode.insertBefore(wrap, sel.nextSibling);
        var input = wrap.querySelector("input"), hint = wrap.querySelector("small");
        input.addEventListener("input", function () {
            var hit = find(sel.getAttribute("data-list"), input.value);
            hint.textContent = hit ? "\"" + hit.label + "\" is already on the list, so that one will be used." : "It is added to this list for everyone once you save.";
            hint.classList.toggle("is-match", !!hit);
        });
        // Typed a name that is already there: pick it, so nobody adds the same thing twice
        input.addEventListener("change", function () {
            var hit = find(sel.getAttribute("data-list"), input.value);
            if (hit) { set(sel, hit.value); }
        });
        sel._other = { wrap: wrap, input: input, hint: hint };
        return sel._other;
    }
    function toggle(sel, focus) {
        var b = box(sel), on = sel.value === OTHER;
        b.wrap.hidden = !on;
        if (!on) { b.input.value = ""; b.hint.textContent = "It is added to this list for everyone once you save."; b.hint.classList.remove("is-match"); }
        else if (sel._was === OTHER && !b.input.value) b.hint.textContent = "Type a name to put it on the list, or leave it empty to keep \"Other\".";
        if (on && focus) b.input.focus();
    }

    function fill(sel, keep) {
        var k = sel.getAttribute("data-list"), cfg = sel._listCfg || {};
        var head = cfg.empty == null ? "" : "<option value=''>" + esc(cfg.empty) + "</option>";
        sel.innerHTML = head + list(k).options.map(function (o) { return "<option value='" + esc(o.value) + "'>" + esc(o.label) + "</option>"; }).join("") +
            "<option value='" + OTHER + "'>Other (type a new one)…</option>";
        if (keep != null) set(sel, keep);
    }

    function set(sel, v) {
        if (v == null) v = "";
        v = String(v);
        if (v !== "" && v !== OTHER && !Array.prototype.some.call(sel.options, function (o) { return o.value === v; })) {
            // A value the list does not have (yet): show it rather than silently changing it
            var o = document.createElement("option");
            o.value = v; o.textContent = label(sel.getAttribute("data-list"), v);
            sel.insertBefore(o, sel.querySelector("option[value='" + OTHER + "']"));
        }
        sel.value = v;
        if (sel.value !== v && sel.options.length) sel.selectedIndex = 0;
        sel._was = v;
        toggle(sel, false);
    }

    function setup(sel, k, opts) {
        if (!sel) return;
        opts = opts || {};
        sel.setAttribute("data-list", k);
        sel._listCfg = { empty: opts.empty };
        fill(sel);
        box(sel);
        if (opts.current != null && opts.current !== "") set(sel, opts.current);
        else if (opts.default != null) set(sel, opts.default);
        else set(sel, sel.options.length ? sel.options[0].value : "");
        if (!sel._listWired) {
            sel._listWired = true;
            sel.addEventListener("change", function () { toggle(sel, true); });
            wired.push(sel);
        }
    }

    function values(sel, name) {
        var out = {};
        name = name || sel.name;
        out[name] = sel.value === "" ? null : sel.value;
        if (sel.value === OTHER) { var t = box(sel).input.value.trim(); if (t) out[name + "_other"] = t; }
        return out;
    }

    function problem(sel) {
        if (!sel || sel.value !== OTHER) return null;
        var t = box(sel).input.value.trim();
        if (!t) return sel._was === OTHER ? null : "Type the new " + list(sel.getAttribute("data-list")).noun + ", or choose one from the list.";
        if (key(t).length < 2) return "The new " + list(sel.getAttribute("data-list")).noun + " needs at least 2 letters.";
        return null;
    }

    function filter(sel, k, allLabel) {
        if (!sel) return Promise.resolve();
        sel.setAttribute("data-list-filter", k);
        sel._allLabel = allLabel;
        return ready().then(function () {
            var cur = sel.value;
            sel.innerHTML = "<option value=''>" + esc(allLabel || "All") + "</option>" +
                list(k).options.map(function (o) { return "<option value='" + esc(o.value) + "'>" + esc(o.label) + "</option>"; }).join("") +
                "<option value='" + OTHER + "'>Other</option>";
            sel.value = cur;
            if (wired.indexOf(sel) === -1) wired.push(sel);
        });
    }

    /** After a save that added an option: fetch the lists again and refill every dropdown on the page, keeping what was chosen. */
    function refresh() {
        lists = null; loading = null;
        return ready().then(function () {
            wired = wired.filter(function (s) { return document.body.contains(s); });
            wired.forEach(function (s) {
                if (s.hasAttribute("data-list-filter")) { filter(s, s.getAttribute("data-list-filter"), s._allLabel); return; }
                var b = box(s), typed = s.value === OTHER ? b.input.value.trim() : "";
                var hit = typed ? find(s.getAttribute("data-list"), typed) : null;
                fill(s, hit ? hit.value : s.value);
            });
            return lists;
        });
    }

    if (api.getToken()) ready();   // start loading straight away on a signed-in page; most pages need a list
    global.FFMS.lists = { ready: ready, setup: setup, set: set, values: values, problem: problem, filter: filter, label: label, refresh: refresh, OTHER: OTHER };
})(window);
