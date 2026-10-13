/**
 * FFMS sections — a small config-driven page builder for record lists (table + filters + summary +
 * add/edit form + row actions), and tabs to host several of them on one page.
 *
 *   FFMS.sections.mount("host", [ { id, title, resource, endpoint, columns, fields, ... }, ... ]);
 *
 * Permissions are read from the same RBAC matrix as everything else (FFMS.page.can), so a role that may
 * not list a resource never even sees its tab, and the buttons a role cannot use are not drawn.
 * The API enforces the same rules again; this only keeps the screen honest.
 *
 * A field can depend on another one:  showIf: { field: "event_type", in: ["death"] }  (or notIn: [...]), optionally
 * with requiredIf: true. It is shown only while the other field has one of those values, is sent as empty while it is
 * hidden (so an edit clears a value left over from before), and is required while shown when requiredIf is set.
 * The server enforces the same rule (ExtraController 'depends').
 */
(function (global) {
    "use strict";
    if (!global.FFMS || !FFMS.page) return;   // signed out or blocked: page-common.js never set up the page helpers
    var p = FFMS.page, api = FFMS.api, esc = p.escHtml;

    // ── Formatting helpers used by column definitions ────────────────────────
    var TONE = {
        green: ["paid", "active", "done", "delivered", "resolved", "accepted", "completed", "on track", "target met", "present", "growing", "sent", "good", "fine", "on target", "above expectation", "recovered", "transplanted", "birth", "clear", "grade a"],
        yellow: ["partial", "pending", "in_transit", "received", "requested", "close to limit", "in progress", "medium", "open", "planned", "curing", "keep watching", "expires soon", "low germination", "ongoing", "sown", "hardening", "still growing", "postponed", "chronic", "grade b", "in withdrawal until"],
        red: ["overdue", "defaulted", "high", "over budget", "cancelled", "rejected", "returned", "failed", "act now", "expired", "below expectation", "failed crop", "death", "died", "reject"],
        grey: ["draft", "void", "low", "paid_off", "sold", "culled", "grade c"]
    };
    function badge(text) {
        if (text == null || text === "") return "<span class='cell-sub'>—</span>";
        var key = String(text).toLowerCase(), cls = "badge-grey";
        Object.keys(TONE).forEach(function (t) { if (TONE[t].indexOf(key) !== -1) cls = { green: "badge-green", yellow: "badge-yellow", red: "badge-red", grey: "badge-grey" }[t]; });
        return "<span class='badge " + cls + "'>" + esc(String(text).replace(/_/g, " ")) + "</span>";
    }
    function money(v) { return v == null || v === "" ? "—" : p.fmtCurrency(v); }
    function num(v, d) { return v == null || v === "" ? "—" : Number(v).toLocaleString("en-GB", { maximumFractionDigits: d == null ? 1 : d }); }
    function date(v) { return v ? p.fmtDate(v) : "—"; }
    function txt(v) { return v == null || v === "" ? "<span class='cell-sub'>—</span>" : esc(v); }
    function bar(pct, tone) {
        if (pct == null) return "<span class='cell-sub'>—</span>";
        var w = Math.max(0, Math.min(100, pct));
        return "<div class='cbar'><i class='" + (tone || "") + "' style='width:" + w + "%'></i></div><span class='cbar-n'>" + num(pct, 0) + "%</span>";
    }
    function sub(main, second) { return "<strong>" + esc(main == null ? "—" : main) + "</strong>" + (second ? "<div class='cell-sub'>" + esc(second) + "</div>" : ""); }
    function title(s) { return String(s || "").replace(/_/g, " ").replace(/^./, function (c) { return c.toUpperCase(); }); }
    /** The label of a stored value from a list people can add to (FFMS.lists). */
    function opt(list, v) { return FFMS.lists ? FFMS.lists.label(list, v) : title(v); }
    var fmt = { badge: badge, money: money, num: num, date: date, txt: txt, bar: bar, sub: sub, title: title, opt: opt };

    function today() { return new Date().toISOString().slice(0, 10); }
    function toast(msg, type) { var el = document.getElementById("pageAlert"); if (el) p.showAlert("pageAlert", msg, type); }

    // ── One shared modal form, used for add / edit and for action forms ───────
    var modal = null;
    function ensureModal() {
        if (modal) return modal;
        var d = document.createElement("div");
        d.className = "modal-overlay"; d.id = "secModal";
        d.innerHTML = "<div class='modal' role='dialog' aria-modal='true'><div class='modal-header'><h3 id='secModalTitle'></h3><button type='button' class='modal-close' aria-label='Close' id='secModalClose'>&times;</button></div>" +
            "<p class='modal-hint' id='secModalHint' hidden></p><form id='secForm' novalidate><div id='secFields'></div><div class='modal-actions'><button type='button' class='btn-secondary' id='secCancel'>Cancel</button><button type='submit' class='btn-secondary' id='secAgain' hidden>Save &amp; add another</button><button type='submit' class='btn-primary' id='secSave'>Save</button></div></form></div>";
        document.body.appendChild(d);
        modal = d;
        function close() { d.classList.remove("is-open"); }
        d.querySelector("#secModalClose").addEventListener("click", close);
        d.querySelector("#secCancel").addEventListener("click", close);
        modal.close = close;
        return d;
    }

    /** Field control markup. */
    function control(f, value) {
        var id = "sf_" + f.name, v = value == null ? "" : value, req = f.required ? " required" : "", dis = f.disabled ? " disabled" : "";
        var ph = f.placeholder ? " placeholder='" + esc(f.placeholder) + "'" : "";
        if (f.type === "select") return "<select id='" + id + "' name='" + f.name + "'" + req + dis + "></select>";
        if (f.type === "textarea") return "<textarea id='" + id + "' name='" + f.name + "' rows='3'" + req + dis + ph + ">" + esc(v) + "</textarea>";
        var type = f.type === "number" ? "number" : (f.type === "date" ? "date" : "text");
        var extra = f.type === "number" ? " step='" + (f.step || "0.01") + "'" + (f.min != null ? " min='" + f.min + "'" : "") + (f.max != null ? " max='" + f.max + "'" : "") : "";
        return "<input type='" + type + "' id='" + id + "' name='" + f.name + "' value='" + esc(v) + "'" + extra + req + dis + ph + ">";
    }

    /** There is no flat "all fields" endpoint, so gather each accessible farm's fields. */
    function allFields() {
        return api.get("/farms").then(function (farms) {
            return Promise.all((farms || []).map(function (fm) {
                return api.get("/farms/" + fm.id + "/fields").then(function (list) { return (list || []).map(function (x) { return Object.assign({ farm_name: fm.name }, x); }); });
            }));
        }).then(function (parts) { return [].concat.apply([], parts); });
    }

    /** The farm a record belongs to: its farm_id, or failing that its farm_name matched against the user's farms. */
    function farmOf(r) {
        if (r.farm_id != null && r.farm_id !== "") return String(r.farm_id);
        if (r.farm_name) {
            var m = (api.getFarms() || []).filter(function (x) { return x.name === r.farm_name; })[0];
            if (m) return String(m.id);
        }
        return null;
    }

    /**
     * Fill one dropdown. A dropdown fed from the server only offers records on the farm the form is for (its Farm
     * field, else the record's own farm, else the farm picked in the farm switcher), so it never offers a feed item,
     * contract or supplier from another farm that the server would then refuse.
     */
    function loadOptions(f, current, farmCtx, rowsFor) {
        function fill(list) {
            // Look the dropdown up now, not when loading started: openForm() replaces the form with a clone straight
            // after this is called, so a reference taken earlier points at a detached copy and the visible one stays empty.
            var sel = document.getElementById("sf_" + f.name);
            if (!sel) return;
            var empty = f.required ? "<option value=''>Select…</option>" : "<option value=''>" + esc(f.empty || "None") + "</option>";
            sel.innerHTML = empty + list.map(function (o) { return "<option value='" + esc(o[0]) + "'>" + esc(o[1]) + "</option>"; }).join("");
            if (current != null && current !== "") sel.value = String(current);
            else if (f.default != null) sel.value = String(typeof f.default === "function" ? f.default() : f.default);
        }
        if (f.list && FFMS.lists) {
            // A list people can add to: filled from the server, with "Other" and a box for a new name
            return FFMS.lists.ready().then(function () {
                var sel = document.getElementById("sf_" + f.name);
                if (sel) FFMS.lists.setup(sel, f.list, { empty: f.required ? null : (f.empty || "None"), current: current, default: typeof f.default === "function" ? f.default() : f.default });
            });
        }
        if (f.options) { fill(f.options); return Promise.resolve(); }
        if (f.source) {
            return rowsFor(f).then(function (rows) {
                var farm = farmCtx ? String(farmCtx() || "") : "";
                var list = (rows || []).filter(f.source.filter || function () { return true; })
                    .filter(function (r) { if (!farm) return true; var fo = farmOf(r); return fo == null || fo === farm; })
                    .map(function (r) {
                        return [r[f.source.value || "id"], typeof f.source.label === "function" ? f.source.label(r) : r[f.source.label || "name"]];
                    });
                fill(list);
            }).catch(function () { fill([]); });
        }
        fill([]); return Promise.resolve();
    }

    /** Does a field's showIf rule hold for this value of the field it depends on? */
    function applies(rule, v) {
        v = v == null ? "" : String(v);
        return rule.in ? rule.in.indexOf(v) !== -1 : rule.notIn.indexOf(v) === -1;
    }

    /**
     * Open the modal form.
     *   o.title, o.hint, o.fields, o.values, o.submitLabel, o.onSubmit(values) -> Promise
     */
    function openForm(o) {
        var m = ensureModal();
        m.querySelector("#secModalTitle").textContent = o.title;
        var hint = m.querySelector("#secModalHint");
        hint.hidden = !o.hint; hint.textContent = o.hint || "";
        var vals = o.values || {};
        o.fields = o.fields.filter(function (f) { return !f.when || f.when(); });
        var html = "", row = [];
        function flush() { if (row.length) { html += row.length > 1 ? "<div class='form-row-2'>" + row.join("") + "</div>" : row.join(""); row = []; } }
        o.fields.forEach(function (f) {
            var cell = "<div class='form-group'><label for='sf_" + f.name + "'>" + esc(f.label) + (f.required ? " *" : "") + "</label>" + control(f, vals[f.name]) +
                (f.hint ? "<small class='field-hint'>" + esc(f.hint) + "</small>" : "") + "</div>";
            if (f.wide || f.type === "textarea") { flush(); html += cell; } else { row.push(cell); if (row.length === 2) flush(); }
        });
        flush();
        m.querySelector("#secFields").innerHTML = html;
        var save = m.querySelector("#secSave");
        save.textContent = o.submitLabel || "Save"; save.disabled = false;
        m.querySelector("#secAgain").hidden = !o.another;

        var form = m.querySelector("#secForm");
        var fresh = form.cloneNode(true);       // drop the previous submit handler
        form.parentNode.replaceChild(fresh, form);

        // Fill the dropdowns and defaults AFTER the clone. Cloning does not keep a dropdown's selected option, so
        // anything chosen before it (a record's current value, the default farm) was lost, and saving an edit
        // could blank those fields.
        var rowCache = {}, rowData = {};
        function rowsFor(f) {
            var ep = f.source.endpoint;
            if (!rowCache[ep]) rowCache[ep] = (ep === "@fields" ? allFields() : api.get(ep)).then(function (rows) { rowData[ep] = rows || []; return rowData[ep]; });
            return rowCache[ep];
        }
        var sourced = o.fields.filter(function (f) { return f.type === "select" && f.source; });
        /** The farm this form is for, or "" when it is not known yet. */
        function explicitFarm() {
            var fs = document.getElementById("sf_farm_id"), mine = api.getFarms() || [];
            return (fs && fs.value) || vals.farm_id || api.getFarmId() || (mine.length === 1 ? mine[0].id : "");
        }
        function farmCtx() {
            var known = explicitFarm();
            if (known) return known;
            // No farm field and no farm picked in the switcher: take the farm from a record already chosen in another dropdown
            for (var i = 0; i < sourced.length; i++) {
                var el = document.getElementById("sf_" + sourced[i].name), rows = rowData[sourced[i].source.endpoint];
                if (!el || !el.value || !rows) continue;
                var key = sourced[i].source.value || "id";
                var row = rows.filter(function (r) { return String(r[key]) === el.value; })[0];
                var fo = row && farmOf(row);
                if (fo) return fo;
            }
            return "";
        }
        function refilter(except) {
            sourced.forEach(function (f) {
                if (f.name === except) return;
                var el = document.getElementById("sf_" + f.name);
                loadOptions(f, el ? el.value : null, farmCtx, rowsFor);
            });
        }
        var loads = o.fields.filter(function (f) { return f.type === "select"; }).map(function (f) { return loadOptions(f, vals[f.name], farmCtx, rowsFor); });
        var farmSel = fresh.querySelector("#sf_farm_id");
        if (farmSel) farmSel.addEventListener("change", function () { refilter(null); });      // another farm: offer only its records
        sourced.forEach(function (f) {
            var el = fresh.querySelector("#sf_" + f.name);
            if (el && !explicitFarm()) el.addEventListener("change", function () { refilter(f.name); });   // first pick sets the farm
        });
        o.fields.forEach(function (f) {
            if (f.type !== "select" && vals[f.name] == null && f.default != null) document.getElementById("sf_" + f.name).value = typeof f.default === "function" ? f.default() : f.default;
        });
        // Fields that depend on another field: shown only while they apply, and updated the moment it changes
        var dependent = o.fields.filter(function (f) { return f.showIf; });
        function applyDeps() {
            dependent.forEach(function (f) {
                var el = document.getElementById("sf_" + f.name);
                if (!el) return;
                var ctl = document.getElementById("sf_" + f.showIf.field);
                var on = applies(f.showIf, ctl ? ctl.value : vals[f.showIf.field]);
                var group = el.closest(".form-group");
                if (group) group.hidden = !on;
                el.setAttribute("data-na", on ? "" : "1");
                var lab = group && group.querySelector("label");
                if (lab && f.requiredIf) lab.textContent = f.label + (on ? " *" : "");
            });
        }
        if (dependent.length) {
            dependent.map(function (f) { return f.showIf.field; }).filter(function (n, i, a) { return a.indexOf(n) === i; }).forEach(function (n) {
                var ctl = fresh.querySelector("#sf_" + n);
                if (ctl) ctl.addEventListener("change", applyDeps);
            });
            applyDeps();
            Promise.all(loads).then(applyDeps);       // dropdowns fill asynchronously; apply again once they hold their values
        }
        fresh.querySelector("#secCancel").addEventListener("click", m.close);
        fresh.addEventListener("submit", function (e) {
            e.preventDefault();
            var out = {}, bad = null, problem = null, added = false;
            o.fields.forEach(function (f) {
                var el = document.getElementById("sf_" + f.name);
                if (!el || el.disabled) return;
                if (el.getAttribute("data-na") === "1") { out[f.name] = null; return; }   // does not apply: send it empty
                var v = el.value.trim();
                if ((f.required || (f.showIf && f.requiredIf)) && v === "" && !bad) bad = f.label;
                if (f.list && FFMS.lists) {
                    problem = problem || FFMS.lists.problem(el);
                    var lv = FFMS.lists.values(el, f.name);
                    if (lv[f.name + "_other"]) added = true;
                    Object.assign(out, lv);
                    return;
                }
                out[f.name] = v === "" ? null : (f.type === "number" ? parseFloat(v) : (f.type === "select" && /^\d+$/.test(v) ? parseInt(v, 10) : v));
            });
            if (bad) { toast(bad + " is required.", "error"); return; }
            if (problem) { toast(problem, "error"); return; }
            var btn = fresh.querySelector("#secSave");
            btn.disabled = true;
            var again = !!(o.another && e.submitter && e.submitter.id === "secAgain");
            Promise.resolve(o.onSubmit(out)).then(function () {
                if (added && FFMS.lists) FFMS.lists.refresh();      // the new name is on the list now: offer it everywhere on the page
                if (!again) { m.close(); return; }
                var keep = {}; (o.keep || []).forEach(function (k) { keep[k] = out[k]; });
                openForm(Object.assign({}, o, { values: keep }));
            }).catch(function (err) { btn.disabled = false; toast(err && err.message ? err.message : "Could not save.", "error"); });
        });
        m.classList.add("is-open");
        Promise.all(loads).then(function () { var first = fresh.querySelector("input:not([disabled]), select:not([disabled]), textarea"); if (first) first.focus(); });
    }

    // ── A section: filters, summary, table, actions ──────────────────────────
    function Section(cfg, host) {
        cfg.columns = (cfg.columns || []).filter(function (c) { return !c.when || c.when(); });
        var lastData = null;
        var self = this, rows = [], byId = {};
        var can = function (action) { return p.can(cfg.resource, action); };
        var farms = api.getFarms() || [];

        host.innerHTML = "<div class='sec-summary summary-row' hidden></div>" +
            (cfg.hint ? "<p class='modal-hint'>" + cfg.hint + "</p>" : "") +
            "<div class='sec-bar'>" + (cfg.search === false ? "" : "<div class='search-bar sec-search'><input type='text' placeholder='" + esc(cfg.searchPlaceholder || "Search…") + "'></div>") +
            "<div class='sec-tools'></div></div>" +
            "<div class='table-wrap'><table class='data-table'><thead><tr></tr></thead><tbody><tr><td class='state-loading' colspan='" + (cfg.columns.length + 1) + "'>Loading…</td></tr></tbody></table></div>";
        var summaryEl = host.querySelector(".sec-summary"), tools = host.querySelector(".sec-tools"), body = host.querySelector("tbody"), head = host.querySelector("thead tr");
        var searchEl = host.querySelector(".sec-search input");

        head.innerHTML = cfg.columns.map(function (c) { return "<th" + (c.align === "right" ? " style='text-align:right'" : "") + ">" + esc(c.label) + "</th>"; }).join("") + "<th></th>";

        // Filters
        var filterEls = {};
        (cfg.filters || []).forEach(function (f) {
            var s = document.createElement("select");
            if (f.list && FFMS.lists) { s.innerHTML = "<option value=''>" + esc(f.all) + "</option>"; FFMS.lists.filter(s, f.list, f.all); }
            else s.innerHTML = "<option value=''>" + esc(f.all) + "</option>" + f.options.map(function (o) { return "<option value='" + esc(o[0]) + "'>" + esc(o[1]) + "</option>"; }).join("");
            s.addEventListener("change", load);
            tools.appendChild(s); filterEls[f.name] = s;
        });
        // Add button
        var canAdd = !cfg.readOnly && can("create") && !cfg.noAdd;
        if (canAdd) {
            var add = document.createElement("button");
            add.type = "button"; add.className = "btn-primary";
            add.innerHTML = FFMS.icon("plus", 16) + esc(cfg.newLabel || "Add");
            add.addEventListener("click", function () { edit(null); });
            tools.appendChild(add);
        }
        (cfg.tools || []).forEach(function (t) {
            if (t.can && !p.can(t.can.split(":")[0], t.can.split(":")[1] || "view")) return;
            var b = document.createElement("button");
            b.type = "button"; b.className = "btn-secondary"; b.innerHTML = (t.icon ? FFMS.icon(t.icon, 16) : "") + esc(t.label);
            b.addEventListener("click", function () { t.run(rows, load, { openForm: openForm, toast: toast, reload: load }); });
            tools.appendChild(b);
        });
        var timer = null;
        if (searchEl) searchEl.addEventListener("input", function () { clearTimeout(timer); timer = setTimeout(load, 250); });

        function query() {
            var q = [];
            if (searchEl && searchEl.value.trim()) q.push("search=" + encodeURIComponent(searchEl.value.trim()));
            Object.keys(filterEls).forEach(function (k) { if (filterEls[k].value) q.push(k + "=" + encodeURIComponent(filterEls[k].value)); });
            (cfg.query ? cfg.query() : []).forEach(function (x) { q.push(x); });
            return q.length ? (cfg.endpoint.indexOf("?") === -1 ? "?" : "&") + q.join("&") : "";
        }

        function rowButtons(r) {
            var b = [];
            (cfg.actions || []).forEach(function (a, i) {
                if (a.can && !p.can(a.can.split(":")[0], a.can.split(":")[1] || "view")) return;
                if (a.when && !a.when(r)) return;
                b.push("<button type='button' class='" + (a.danger ? "btn-danger" : "btn-secondary") + " btn-sm' data-act='" + i + "' data-id='" + r.id + "'>" + esc(a.label) + "</button>");
            });
            if (!cfg.readOnly && can("update") && !cfg.noEdit && (!cfg.editWhen || cfg.editWhen(r))) b.push("<button type='button' class='btn-edit btn-sm' data-edit='" + r.id + "'>Edit</button>");
            if (!cfg.readOnly && can("delete") && !cfg.noDelete) b.push("<button type='button' class='btn-danger btn-sm' data-del='" + r.id + "'>Delete</button>");
            return b.join("");
        }

        function render() {
            byId = {}; rows.forEach(function (r) { byId[r.id] = r; });
            if (cfg.summary) {
                var cards = cfg.summary(rows, lastData) || [];
                summaryEl.hidden = !cards.length;
                summaryEl.innerHTML = cards.map(function (c) { return "<div class='summary-card" + (c.tone ? " tone-" + c.tone : "") + "'><div class='s-label'>" + esc(c.label) + "</div><div class='s-value'>" + c.value + "</div></div>"; }).join("");
            }
            if (!rows.length) {
                body.innerHTML = "<tr><td class='state-empty' colspan='" + (cfg.columns.length + 1) + "'>" + esc(cfg.empty || "Nothing here yet.") + (canAdd && cfg.emptyHelp ? "<div class='cell-sub' style='margin-top:6px'>" + esc(cfg.emptyHelp) + "</div>" : "") + "</td></tr>";
                return;
            }
            body.innerHTML = rows.map(function (r) {
                var btns = rowButtons(r);
                return "<tr>" + cfg.columns.map(function (c) {
                    var v = c.render ? c.render(r) : txt(r[c.key]);
                    return "<td" + (c.align === "right" ? " style='text-align:right'" : "") + ">" + v + "</td>";
                }).join("") + "<td class='actions'>" + btns + "</td></tr>";
            }).join("");
        }

        function load() {
            return Promise.all([api.get(cfg.endpoint + query()), FFMS.lists ? FFMS.lists.ready() : null]).then(function (res) {
                var data = res[0];
                lastData = data;
                rows = cfg.pick ? cfg.pick(data) : (Array.isArray(data) ? data : []);
                render();
            }).catch(function (err) {
                body.innerHTML = "<tr><td class='state-empty' colspan='" + (cfg.columns.length + 1) + "'>" + esc(err.message || "Could not load.") + "</td></tr>";
            });
        }

        function edit(id) {
            var r = id ? byId[id] : null;
            var fields = (cfg.fields || []).filter(function (f) { return r || !f.editOnly; }).map(function (f) {
                var g = Object.assign({}, f);
                if (r && f.createOnly) g.disabled = true;
                return g;
            });
            if (!r && cfg.farmField && farms.length > 1) {
                fields.unshift({ name: "farm_id", label: "Farm", type: "select", required: true, options: farms.map(function (f) { return [f.id, f.name]; }), default: api.getFarmId() || farms[0].id, wide: true });
            }
            openForm({
                title: r ? (cfg.editTitle || "Edit") : (cfg.newLabel || "Add"), hint: cfg.formHint, fields: fields, values: r || cfg.defaults || {}, another: !r && !!cfg.another, keep: cfg.keep,
                onSubmit: function (values) {
                    if (r) Object.keys(values).forEach(function (k) { var f = (cfg.fields || []).filter(function (x) { return x.name === k; })[0]; if (f && f.createOnly) delete values[k]; });
                    if (cfg.beforeSave) values = cfg.beforeSave(values, r) || values;
                    var req = r ? api.put(cfg.endpoint + "/" + r.id, values) : api.post(cfg.endpoint, values);
                    return req.then(function () { toast(cfg.savedMessage || "Saved.", "success"); if (cfg.onChange) cfg.onChange(); return load(); });
                }
            });
        }

        host.addEventListener("click", function (e) {
            var b = e.target.closest("button[data-act],button[data-edit],button[data-del]");
            if (!b || !host.contains(b)) return;
            var id = +(b.getAttribute("data-id") || b.getAttribute("data-edit") || b.getAttribute("data-del"));
            var r = byId[id]; if (!r) return;
            if (b.hasAttribute("data-edit")) edit(id);
            else if (b.hasAttribute("data-del")) {
                p.confirmDelete(cfg.deleteLabel ? cfg.deleteLabel(r) : "this record", function () {
                    api.delete(cfg.endpoint + "/" + id).then(function () { toast("Deleted.", "success"); if (cfg.onChange) cfg.onChange(); load(); }).catch(function (err) { toast(err.message, "error"); });
                });
            } else {
                var a = cfg.actions[+b.getAttribute("data-act")];
                a.run(r, { reload: load, openForm: openForm, toast: toast });
            }
        });

        self.load = load; self.openForm = openForm;
    }

    // ── Tabs ─────────────────────────────────────────────────────────────────
    function mount(hostId, sections) {
        var host = document.getElementById(hostId);
        if (!host) return;
        var visible = sections.filter(function (s) { return p.can(s.resource, s.viewAction || "view"); });
        if (!visible.length) { host.innerHTML = "<div class='access-denied'><h2>Nothing to show</h2><p>Your role has no access to anything on this page.</p></div>"; return; }
        var bar = visible.length > 1 ? "<div class='tabs' role='tablist'>" + visible.map(function (s, i) { return "<button type='button' role='tab' class='tab-btn' data-tab='" + i + "'>" + esc(s.title) + "</button>"; }).join("") + "</div>" : "";
        host.innerHTML = bar + visible.map(function (s, i) { return "<div class='sec-pane' data-pane='" + i + "' hidden></div>"; }).join("");
        var made = {};
        function show(i) {
            host.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.toggle("is-active", +b.getAttribute("data-tab") === i); });
            host.querySelectorAll(".sec-pane").forEach(function (pn) { pn.hidden = +pn.getAttribute("data-pane") !== i; });
            if (!made[i]) {
                var pane = host.querySelector("[data-pane='" + i + "']");
                if (visible[i].custom) { made[i] = { load: function () {} }; visible[i].custom(pane); }
                else { made[i] = new Section(visible[i], pane); made[i].load(); }
            }
            try { history.replaceState(null, "", "#" + visible[i].id); } catch (e) {}
        }
        host.querySelectorAll(".tab-btn").forEach(function (b) { b.addEventListener("click", function () { show(+b.getAttribute("data-tab")); }); });
        var start = 0, hash = (location.hash || "").slice(1);
        visible.forEach(function (s, i) { if (s.id === hash) start = i; });
        show(start);
    }

    var src = {
        customers:    { endpoint: "/customers", label: "name" },
        suppliers:    { endpoint: "/suppliers", label: "name" },
        equipment:    { endpoint: "/equipment", label: function (r) { return r.name + (r.type ? " (" + r.type + ")" : ""); } },
        fields:       { endpoint: "@fields", label: function (r) { return r.name + " · " + r.farm_name; } },
        crops:        { endpoint: "/crops", label: function (r) { return r.crop_name + (r.field_name ? " · " + r.field_name : ""); } },
        harvests:     { endpoint: "/harvests", label: function (r) { return r.crop_name + " · " + p.fmtDate(r.harvest_date) + " · " + Number(r.quantity_kg).toLocaleString() + " kg"; } },
        employees:    { endpoint: "/employees", label: "name" },
        animals:      { endpoint: "/animals", label: function (r) { return r.tag_number + " · " + r.species; } },
        items:        { endpoint: "/inventory", label: function (r) { return r.item_name + " (" + r.quantity + " " + r.unit + ")"; } },
        feedItems:    { endpoint: "/inventory", filter: function (r) { return r.category === "feed"; }, label: function (r) { return r.item_name + " (" + r.quantity + " " + r.unit + " in stock)"; } },
        warehouses:   { endpoint: "/warehouses", label: "name" },
        vetItems:     { endpoint: "/inventory", filter: function (r) { return r.category === "veterinary"; }, label: function (r) { return r.item_name + " (" + r.quantity + " " + r.unit + " in stock)"; } },
        cows:         { endpoint: "/animals", filter: function (r) { return r.status === "alive" && r.sex === "female"; }, label: function (r) { return r.tag_number + " · " + r.species + (r.breed ? " · " + r.breed : ""); } },
        bulls:        { endpoint: "/animals", filter: function (r) { return r.status === "alive" && r.sex === "male"; }, label: function (r) { return r.tag_number + " · " + r.species + (r.breed ? " · " + r.breed : ""); } },
        liveAnimals:  { endpoint: "/animals", filter: function (r) { return r.status === "alive"; }, label: function (r) { return r.tag_number + " · " + r.species + (r.breed ? " · " + r.breed : ""); } },
        seedLots:     { endpoint: "/seed-lots", label: function (r) { return r.crop_name + (r.variety ? " " + r.variety : "") + (r.lot_number ? " · lot " + r.lot_number : ""); } },
        destinations: { endpoint: "/market-destinations", label: "name" },
        contracts:    { endpoint: "/contracts", label: "title" },
        orders:       { endpoint: "/sales-orders", label: function (r) { return "Order #" + r.id + " · " + (r.customer_name || "") + " · " + p.fmtCurrency(r.total); } }
    };

    global.FFMS.sections = { src: src, allFields: allFields, mount: mount, openForm: openForm, fmt: fmt, today: today, toast: toast };
})(window);
