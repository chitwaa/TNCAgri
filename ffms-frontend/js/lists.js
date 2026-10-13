/**
 * FFMS Dropdown Lists — the options people added by choosing "Other" (API: GET /options?usage=1, PUT/DELETE /options/{id}).
 * An administrator corrects a spelling (records keep working: they store the option's value, not its name) or
 * removes an option that no record uses. Built-in options are shown for reference and cannot be changed.
 */
(function () {
    "use strict";
    var p = FFMS.page, esc = p.escHtml;
    var lists = {}, byId = {};

    function nice(s) { return String(s || "").replace(/^./, function (c) { return c.toUpperCase(); }); }

    function load() {
        return FFMS.api.get("/options?usage=1").then(function (data) {
            lists = data || {};
            var pick = document.getElementById("listPick"), cur = pick.value;
            pick.innerHTML = "<option value=''>All lists</option>" + Object.keys(lists).sort(function (a, b) { return lists[a].noun.localeCompare(lists[b].noun); })
                .map(function (k) { return "<option value='" + esc(k) + "'>" + esc(nice(lists[k].noun)) + "</option>"; }).join("");
            pick.value = cur;
            render();
        }).catch(function (err) {
            document.getElementById("listBody").innerHTML = "<tr><td colspan='5' class='state-empty'>" + esc(err.message) + "</td></tr>";
        });
    }

    function render() {
        var q = document.getElementById("listSearch").value.trim().toLowerCase();
        var only = document.getElementById("listPick").value, addedOnly = document.getElementById("addedOnly").checked;
        var rows = [], added = 0, unused = 0;
        byId = {};
        Object.keys(lists).forEach(function (k) {
            lists[k].options.forEach(function (o) {
                if (!o.builtin) { added++; if (!o.used) unused++; }
                if (o.id) byId[o.id] = Object.assign({ list: k }, o);
                if (only && only !== k) return;
                if (addedOnly && o.builtin) return;
                if (q && o.label.toLowerCase().indexOf(q) === -1 && lists[k].noun.indexOf(q) === -1) return;
                rows.push({ list: k, o: o });
            });
        });
        document.getElementById("sumLists").textContent = Object.keys(lists).length;
        document.getElementById("sumAdded").textContent = added;
        document.getElementById("sumUnused").textContent = unused;
        // People's additions first, then the built-in ones, each by list
        rows.sort(function (a, b) { return (a.o.builtin - b.o.builtin) || lists[a.list].noun.localeCompare(lists[b.list].noun) || a.o.label.localeCompare(b.o.label); });
        var body = document.getElementById("listBody");
        if (!rows.length) { body.innerHTML = "<tr><td colspan='5' class='state-empty'>" + (addedOnly ? "Nobody has added an option yet." : "No options match.") + "</td></tr>"; return; }
        body.innerHTML = rows.map(function (r) {
            var o = r.o, btns = "";
            if (!o.builtin && o.id) {
                if (p.can("option_lists", "update")) btns += "<button type='button' class='btn-edit btn-sm' data-rename='" + o.id + "'>Rename</button>";
                if (p.can("option_lists", "delete") && !o.used) btns += "<button type='button' class='btn-danger btn-sm' data-remove='" + o.id + "'>Remove</button>";
            }
            return "<tr><td>" + esc(nice(lists[r.list].noun)) + "</td><td><strong>" + esc(o.label) + "</strong></td>" +
                "<td>" + (o.builtin ? "<span class='badge badge-grey'>Built in</span>" : "<span class='badge badge-green'>Added by people</span>") + "</td>" +
                "<td>" + (o.used == null ? "—" : Number(o.used).toLocaleString()) + "</td><td class='actions'>" + btns + "</td></tr>";
        }).join("");
    }

    document.getElementById("listBody").addEventListener("click", function (e) {
        var b = e.target.closest("button[data-rename],button[data-remove]");
        if (!b) return;
        var id = +(b.getAttribute("data-rename") || b.getAttribute("data-remove")), o = byId[id];
        if (!o) return;
        if (b.hasAttribute("data-rename")) {
            FFMS.sections.openForm({
                title: "Rename \"" + o.label + "\"", hint: "Records that use it keep working and show the new name.",
                fields: [{ name: "label", label: "Name", type: "text", required: true, default: o.label, wide: true }], submitLabel: "Rename",
                onSubmit: function (v) {
                    return FFMS.api.put("/options/" + id, { label: v.label }).then(function () {
                        p.showAlert("pageAlert", "Renamed.", "success"); FFMS.lists.refresh(); return load();
                    });
                }
            });
        } else {
            p.confirmDelete("\"" + o.label + "\" from the " + lists[o.list].noun + " list", function () {
                FFMS.api.delete("/options/" + id).then(function () { p.showAlert("pageAlert", "Removed.", "success"); FFMS.lists.refresh(); load(); })
                    .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
            });
        }
    });
    ["listSearch", "listPick", "addedOnly"].forEach(function (id) { document.getElementById(id).addEventListener(id === "listSearch" ? "input" : "change", render); });
    load();
})();
