/**
 * FFMS Crop History — every growing cycle of a crop compared (API: /crop-history, /crop-history/cycles,
 * /crop-history/analyse, /crop-history/analyses). The charts and the table only show figures the server worked out from
 * the records; a cycle without a figure shows a gap, never a guess.
 */
(function () {
    "use strict";
    var p = FFMS.page, esc = p.escHtml, C = FFMS.charts;
    var state = { crop: "", all: [], selected: null, data: null, analysis: null };
    var qs = new URLSearchParams(location.search);
    var OUTCOME = { effective: ["Effective", "#3d6f55"], partial: ["Partly", "#c9891b"], ineffective: ["Not effective", "#d9534f"], too_early: ["Too early to tell", "#9a8f84"] };
    var GREY = "#b8aca0";

    function num(v, d) { return v == null ? "—" : Number(v).toLocaleString("en-GB", { maximumFractionDigits: d == null ? 1 : d }); }
    function farmQ() { var f = FFMS.api.getFarmId(); return f ? "&farm_id=" + encodeURIComponent(f) : ""; }
    function short(c) { return c.label.split(" · ")[0]; }     // "Oct 2025"
    function cycleName(c) { return "#" + c.cycle_no + " " + c.label; }

    // ── Crop picker ──────────────────────────────────────────────────────────
    FFMS.api.get("/crop-history" + (FFMS.api.getFarmId() ? "?farm_id=" + FFMS.api.getFarmId() : "")).then(function (rows) {
        var sel = document.getElementById("chCrop");
        sel.innerHTML = "<option value=''>Choose a crop…</option>" + (rows || []).map(function (r) {
            return "<option value='" + esc(r.crop_name) + "'>" + esc(r.crop_name) + " (" + r.cycles + " cycle" + (+r.cycles === 1 ? "" : "s") + ")</option>";
        }).join("");
        var want = qs.get("crop") || (rows && rows[0] && rows[0].crop_name) || "";
        if (want) { sel.value = want; if (sel.value) load(want); }
        if (!rows || !rows.length) document.getElementById("chNotice").innerHTML = "<p class='state-empty'>No crops are recorded on your farms yet.</p>";
    }).catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
    document.getElementById("chCrop").addEventListener("change", function () {
        state.selected = null;
        if (this.value) { history.replaceState(null, "", "?crop=" + encodeURIComponent(this.value)); load(this.value); }
    });

    function load(crop, ids) {
        state.crop = crop;
        var url = "/crop-history/cycles?crop=" + encodeURIComponent(crop) + farmQ() + (ids ? "&ids=" + ids.join(",") : "");
        return FFMS.api.get(url).then(function (d) {
            state.data = d;
            if (!ids) { state.all = d.facts.cycles; state.selected = d.facts.cycles.map(function (c) { return c.id; }); renderChips(); }
            render();
            loadOldAnalyses();
        }).catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
    }

    function renderChips() {
        var box = document.getElementById("chCycles");
        document.getElementById("chPick").hidden = state.all.length < 2;
        var focus = +qs.get("cycle") || null;
        box.innerHTML = state.all.map(function (c) {
            return "<label class='cycle-chip" + (c.id === focus ? " is-focus" : "") + "'><input type='checkbox' value='" + c.id + "'" + (state.selected.indexOf(c.id) !== -1 ? " checked" : "") + "> " +
                "<span>" + esc(cycleName(c)) + "</span><small>" + esc(c.status) + (c.yield_t_ha != null ? " · " + num(c.yield_t_ha) + " t/ha" : "") + "</small></label>";
        }).join("");
        box.querySelectorAll("input").forEach(function (cb) {
            cb.addEventListener("change", function () {
                var ids = Array.prototype.filter.call(box.querySelectorAll("input"), function (x) { return x.checked; }).map(function (x) { return +x.value; });
                if (!ids.length) { cb.checked = true; return; }
                state.selected = ids;
                load(state.crop, ids.length === state.all.length ? null : ids);
            });
        });
    }

    // ── Everything on the page from one answer ──────────────────────────────
    function render() {
        var f = state.data.facts, cmp = state.data.comparison, cy = f.cycles;
        document.getElementById("btnAnalyse").disabled = !cy.length;
        document.getElementById("chBody").hidden = !cy.length;
        var withY = cy.filter(function (c) { return c.yield_t_ha != null; });
        var best = withY.slice().sort(function (a, b) { return b.yield_t_ha - a.yield_t_ha; })[0];
        var sum = document.getElementById("chSummary");
        sum.hidden = !cy.length;
        sum.innerHTML = [
            ["Growing cycles", cy.length],
            ["With a yield per ha", withY.length],
            ["Best yield", best ? num(best.yield_t_ha) + " t/ha<div class='cell-sub'>" + esc(short(best)) + "</div>" : "—"],
            ["Typical for " + esc(f.crop), f.reference ? num(f.reference.typical_yield_t_ha) + " t/ha" : "—"]
        ].map(function (c) { return "<div class='summary-card'><div class='s-label'>" + c[0] + "</div><div class='s-value'>" + c[1] + "</div></div>"; }).join("");

        var notice = document.getElementById("chNotice");
        notice.innerHTML = !cmp.sufficient
            ? "<div class='wx-banner warn'>" + esc(withY.length ? "Only one cycle has a yield per hectare, so cycles cannot be compared yet. The figures below are what that cycle recorded." : "No cycle has both a yield and an area yet, so performance cannot be compared. The records below show what has been done so far.") + "</div>"
            : (withY.length < cmp.pattern_threshold ? "<div class='wx-banner'>" + withY.length + " cycles have a yield. Differences between them are measured facts; a pattern across so few seasons is only a hypothesis.</div>" : "");

        chartYield(f, cy); chartInputs(f, cy); chartPests(cy); chartWater(f, cy); chartTimeline(cy); chartSprays(cy);
        table(f, cy); programmes(cy);
    }

    // ── Charts ────────────────────────────────────────────────────────────────
    function labels(cy) { return cy.map(function (c) { return "#" + c.cycle_no + " " + short(c); }); }

    function chartYield(f, cy) {
        var ds = [C.dataset("Yield (t/ha)", cy.map(function (c) { return c.yield_t_ha; }), "#3d6f55")];
        if (f.reference) ds.push(C.dataset("Typical " + f.crop, cy.map(function () { return f.reference.typical_yield_t_ha; }), "#c65a1e", { line: true, more: { type: "line", borderDash: [5, 4], pointRadius: 0 } }));
        C.bar("chYield", labels(cy), ds, { plugins: { legend: { display: true, position: "bottom" }, tooltip: { callbacks: { afterLabel: function (ctx) {
            var c = cy[ctx.dataIndex]; return ctx.datasetIndex ? "" : (c.yield_kg != null ? num(c.yield_kg, 0) + " kg on " + num(c.area_ha, 2) + " ha" + (c.area_source === "whole field" ? " (whole field)" : "") : "No yield recorded");
        } } } } });
        var missing = cy.filter(function (c) { return c.yield_t_ha == null; });
        document.getElementById("chYieldNote").textContent = missing.length ? "No bar: " + missing.map(function (c) { return "#" + c.cycle_no + " (" + (c.status === "harvested" ? "no yield or area" : c.status) + ")"; }).join(", ") + "." : "";
    }

    function chartInputs(f, cy) {
        var ds = [C.dataset("Fertiliser applications", cy.map(function (c) { return c.fertilizer.applications; }), "#c9891b"),
                  C.dataset("Sprays", cy.map(function (c) { return c.sprays.applications; }), "#8f3b17")];
        var opts = { plugins: { legend: { display: true, position: "bottom" }, tooltip: { callbacks: { afterBody: function (items) {
            var c = cy[items[0].dataIndex], out = [];
            if (c.fertilizer.products.length) out.push("Fertiliser: " + c.fertilizer.products.join(", "));
            if (c.sprays.products.length) out.push("Sprayed: " + c.sprays.products.join(", "));
            var q = Object.keys(c.sprays.quantity_by_unit).map(function (u) { return num(c.sprays.quantity_by_unit[u]) + " " + u; });
            if (q.length) out.push("Spray product from stock: " + q.join(", "));
            return out;
        } } } } };
        if (f.money) {
            ds.push(C.dataset("Input cost per ha (K)", cy.map(function (c) { return c.costs && c.costs.per_ha; }), "#5d7a86", { line: true, more: { type: "line", yAxisID: "y1", pointRadius: 3 } }));
            opts.scales = C.axes({ y1: { position: "right", grid: { display: false }, border: { display: false }, ticks: { color: C.theme().tick, maxTicksLimit: 5, callback: C.compact } } });
        }
        C.bar("chInputs", labels(cy), ds, opts);
        document.getElementById("chInputsNote").textContent = "Counts of applications recorded on each cycle. Quantities are only added up within the same unit." + (f.money ? " The line is the cost of inputs used and expenses tagged to the crop, per hectare." : "");
    }

    function chartPests(cy) {
        C.bar("chPests", labels(cy), [
            C.dataset("High", cy.map(function (c) { return c.pests.high; }), "#d9534f"),
            C.dataset("Medium", cy.map(function (c) { return c.pests.medium; }), "#c9891b"),
            C.dataset("Low", cy.map(function (c) { return c.pests.low; }), "#b8aca0"),
            C.dataset("Scouting: act now", cy.map(function (c) { return c.pests.scouting_act_now; }), "#3d6f55", { line: true, more: { type: "line", pointRadius: 3, showLine: false } })
        ], { scales: C.axes({ x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0, color: C.theme().tick } } }),
             plugins: { legend: { display: true, position: "bottom" }, tooltip: { callbacks: { afterBody: function (items) { var c = cy[items[0].dataIndex]; return c.pests.names.length ? "Reported: " + c.pests.names.join(", ") : "No reports"; } } } } });
    }

    function chartWater(f, cy) {
        var ok = function (c) { return c.weather.coverage_pct >= 70; };
        C.bar("chWater", labels(cy), [
            C.dataset("Rain (mm)", cy.map(function (c) { return ok(c) ? c.weather.rain_mm : null; }), "#5d7a86"),
            C.dataset("Irrigation (mm)", cy.map(function (c) { return c.irrigation.applied_mm; }), "#8fb3c0"),
            C.dataset("Yield (t/ha)", cy.map(function (c) { return c.yield_t_ha; }), "#3d6f55", { line: true, more: { type: "line", yAxisID: "y1", pointRadius: 4, tension: 0 } })
        ], { scales: C.axes({ x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { color: C.theme().tick, maxTicksLimit: 5 } },
                              y1: { position: "right", grid: { display: false }, border: { display: false }, beginAtZero: true, ticks: { color: C.theme().tick, maxTicksLimit: 5 } } }),
             plugins: { legend: { display: true, position: "bottom" }, tooltip: { callbacks: { afterBody: function (items) {
                var c = cy[items[0].dataIndex], w = c.weather;
                return [w.days_logged ? "Weather logged on " + w.days_logged + " days (" + w.coverage_pct + "% of the season)" : "No weather logged",
                        w.longest_dry_spell != null ? "Longest dry spell: " + w.longest_dry_spell + " days" : "", w.avg_temp_c != null ? "Average temperature: " + w.avg_temp_c + " °C" : "",
                        c.irrigation.events ? c.irrigation.events + " irrigation events" + (c.irrigation.mm_source && c.irrigation.mm_source !== "recorded" ? " (mm " + c.irrigation.mm_source + ")" : "") : "No irrigation recorded"].filter(Boolean);
             } } } } });
        var weak = cy.filter(function (c) { return !ok(c) && c.status !== "planned"; });
        document.getElementById("chWaterNote").textContent = "Rain is only shown where the farm's weather was logged for most of the season." + (weak.length ? " Not enough weather records for " + weak.map(function (c) { return "#" + c.cycle_no; }).join(", ") + "." : "") +
            (f.reference ? " " + f.crop + " needs roughly " + f.reference.water_need_mm[0] + "–" + f.reference.water_need_mm[1] + " mm of water a season" + (f.reference.irrigated ? " and is normally irrigated" : "") + "." : "");
    }

    var DAY = 86400000;
    function dayNo(d) { return Math.round(new Date(d + "T00:00:00").getTime() / DAY); }
    function dayLabel(n) { return new Date(n * DAY).toLocaleDateString("en-GB", { month: "short", year: "numeric" }); }

    function chartTimeline(cy) {
        var rows = cy.filter(function (c) { return c.planting_date; });
        var colour = { harvested: "#3d6f55", growing: "#c9891b", failed: "#d9534f", planned: "#b8aca0" };
        C.render("chTimeline", {
            type: "bar",
            data: { labels: rows.map(function (c) { return "#" + c.cycle_no + " " + c.field_name; }),
                    datasets: [{ label: "Planting to end", data: rows.map(function (c) { return [dayNo(c.planting_date), dayNo(c.end_date || c.planting_date) + (c.end_date ? 0 : 1)]; }),
                                 backgroundColor: rows.map(function (c) { return colour[c.status] || GREY; }), borderRadius: 3, borderSkipped: false, maxBarThickness: 22 }] },
            options: C.merge(C.baseOptions(), {
                indexAxis: "y", interaction: { mode: "nearest", intersect: true },
                scales: { x: { min: Math.min.apply(null, rows.map(function (c) { return dayNo(c.planting_date); })) - 15, grid: { color: C.theme().grid }, ticks: { color: C.theme().tick, callback: dayLabel, maxTicksLimit: 8 } },
                          y: { grid: { display: false }, ticks: { color: C.theme().tick } } },
                plugins: { tooltip: { callbacks: { label: function (ctx) {
                    var c = rows[ctx.dataIndex];
                    return [c.season + ", " + c.status, "Planted " + p.fmtDate(c.planting_date) + (c.end_date ? " → " + (c.harvest_date ? "harvested " : c.failed_date ? "failed " : "today ") + p.fmtDate(c.end_date) : ""),
                            c.duration_days != null ? c.duration_days + " days" : "", c.yield_t_ha != null ? num(c.yield_t_ha) + " t/ha" : ""].filter(Boolean);
                } } } }
            })
        });
    }

    function chartSprays(cy) {
        var pts = [];
        cy.forEach(function (c, i) {
            c.spray_program.forEach(function (s) { if (s.dap != null) pts.push({ x: s.dap, y: i, s: s, c: c }); });
        });
        C.render("chSprays", {
            type: "scatter",
            data: { datasets: [{ label: "Sprays", data: pts, pointRadius: 7, pointHoverRadius: 9,
                pointBackgroundColor: pts.map(function (q) { return q.s.outcome ? OUTCOME[q.s.outcome][1] : GREY; }), pointBorderColor: "transparent" }] },
            options: C.merge(C.baseOptions(), {
                interaction: { mode: "nearest", intersect: true },
                scales: { x: { title: { display: true, text: "Days after planting", color: C.theme().tick }, grid: { color: C.theme().grid }, ticks: { color: C.theme().tick }, beginAtZero: true },
                          y: { min: -0.5, max: cy.length - 0.5, reverse: true, grid: { display: false }, ticks: { stepSize: 1, color: C.theme().tick, callback: function (v) { var c = cy[v]; return c ? "#" + c.cycle_no + " " + short(c) : ""; } } } },
                plugins: { tooltip: { callbacks: { label: function (ctx) {
                    var q = pts[ctx.dataIndex], s = q.s;
                    return [cycleName(q.c), "Day " + s.dap + " (" + p.fmtDate(s.date) + ")", (s.product || "Product not recorded") + (s.rate ? ", " + s.rate : ""),
                            s.target ? "Against " + s.target : "", "Result: " + (s.outcome ? OUTCOME[s.outcome][0] : "not recorded")].filter(Boolean);
                } } } }
            })
        });
    }

    // ── Side-by-side table ────────────────────────────────────────────────────
    function table(f, cy) {
        var best = Math.max.apply(null, cy.map(function (c) { return c.yield_t_ha || 0; }));
        var rows = [
            ["Season", function (c) { return esc(c.season || "—"); }],
            ["Field", function (c) { return esc(c.field_name) + "<div class='cell-sub'>" + esc(c.farm_name) + "</div>"; }],
            ["Variety", function (c) { return esc(c.variety || "—"); }],
            ["Status", function (c) { return p.statusBadge(c.status); }],
            ["Planted", function (c) { return p.fmtDate(c.planting_date); }],
            ["Harvested / ended", function (c) { return c.harvest_date ? p.fmtDate(c.harvest_date) : (c.failed_date ? "Failed " + p.fmtDate(c.failed_date) + (c.failure_reason ? "<div class='cell-sub'>" + esc(FFMS.lists ? FFMS.lists.label("crop_failure_reason", c.failure_reason) : c.failure_reason) + "</div>" : "") : "—"); }],
            ["Days in the field", function (c) { return num(c.duration_days, 0); }],
            ["Area (ha)", function (c) { return num(c.area_ha, 2) + (c.area_source === "whole field" ? "<div class='cell-sub'>whole field</div>" : ""); }],
            ["Yield (kg)", function (c) { return num(c.yield_kg, 0); }],
            ["Yield (t/ha)", function (c) { return c.yield_t_ha == null ? "—" : "<strong" + (c.yield_t_ha === best && best > 0 ? " class='is-best'" : "") + ">" + num(c.yield_t_ha) + "</strong>"; }],
            ["Harvest records", function (c) { return c.harvest_records; }],
            ["Losses", function (c) { return c.loss_pct == null ? "—" : num(c.loss_pct) + "%"; }],
            ["Fertiliser applications", function (c) { return c.fertilizer.applications + (c.fertilizer.products.length ? "<div class='cell-sub'>" + esc(c.fertilizer.products.join(", ")) + "</div>" : ""); }],
            ["Sprays", function (c) { return c.sprays.applications + (c.sprays.products.length ? "<div class='cell-sub'>" + esc(c.sprays.products.join(", ")) + "</div>" : ""); }],
            ["First spray (day)", function (c) { return num(c.sprays.first_dap, 0); }],
            ["Days between sprays", function (c) { return num(c.sprays.avg_days_between); }],
            ["Spray results recorded", function (c) { return c.sprays.applications ? c.sprays.outcomes_recorded + " of " + c.sprays.applications : "—"; }],
            ["Pest reports (high)", function (c) { return c.pests.reports + " (" + c.pests.high + ")" + (c.pests.names.length ? "<div class='cell-sub'>" + esc(c.pests.names.join(", ")) + "</div>" : ""); }],
            ["Scouting: act now", function (c) { return c.pests.scouting_findings ? c.pests.scouting_act_now + " of " + c.pests.scouting_findings : "—"; }],
            ["Rain (mm)", function (c) { return c.weather.rain_mm == null ? "—" : num(c.weather.rain_mm, 0) + "<div class='cell-sub'>" + c.weather.coverage_pct + "% of days logged</div>"; }],
            ["Longest dry spell", function (c) { return c.weather.longest_dry_spell == null ? "—" : c.weather.longest_dry_spell + " days"; }],
            ["Irrigation", function (c) { return c.irrigation.events ? c.irrigation.events + " events" + (c.irrigation.applied_mm != null ? "<div class='cell-sub'>" + num(c.irrigation.applied_mm) + " mm</div>" : "") : "—"; }],
            ["Average temperature", function (c) { return c.weather.avg_temp_c == null ? "—" : c.weather.avg_temp_c + " °C"; }],
            ["Soil before planting", function (c) { return c.soil ? "pH " + num(c.soil.ph) + "<div class='cell-sub'>tested " + p.fmtDate(c.soil.test_date) + "</div>" : "—"; }],
            ["Growth measurements", function (c) { return c.growth.measurements ? c.growth.measurements + (c.growth.max_height_cm ? "<div class='cell-sub'>up to " + num(c.growth.max_height_cm) + " cm</div>" : "") : "—"; }]
        ];
        if (f.money) rows.push(["Cost per ha (K)", function (c) { return c.costs && c.costs.per_ha != null ? num(c.costs.per_ha, 0) : "—"; }],
                               ["Cost per kg (K)", function (c) { return c.costs && c.costs.per_kg != null ? num(c.costs.per_kg, 2) : "—"; }]);
        rows.push(["Missing from the records", function (c) { return c.gaps.length ? "<ul class='gap-list'>" + c.gaps.map(function (g) { return "<li>" + esc(g) + "</li>"; }).join("") + "</ul>" : "<span class='badge badge-green'>Complete</span>"; }]);
        document.getElementById("chCompare").innerHTML = "<thead><tr><th></th>" + cy.map(function (c) { return "<th>#" + c.cycle_no + " " + esc(short(c)) + "</th>"; }).join("") + "</tr></thead><tbody>" +
            rows.map(function (r) { return "<tr><th scope='row'>" + r[0] + "</th>" + cy.map(function (c) { return "<td>" + r[1](c) + "</td>"; }).join("") + "</tr>"; }).join("") + "</tbody>";
    }

    // ── Programmes ────────────────────────────────────────────────────────────
    function programmes(cy) {
        var host = document.getElementById("chPrograms");
        host.innerHTML = cy.map(function (c, i) {
            var sp = c.spray_program, fe = c.fertilizer_program;
            var rows = sp.map(function (s) { return ["Spray", s]; }).concat(fe.map(function (s) { return ["Fertiliser", s]; }))
                .sort(function (a, b) { return a[1].date < b[1].date ? -1 : 1; });
            return "<details class='programme'" + (i === cy.length - 1 ? " open" : "") + "><summary><strong>" + esc(cycleName(c)) + "</strong> · " + sp.length + " spray" + (sp.length === 1 ? "" : "s") + ", " + fe.length + " fertiliser application" + (fe.length === 1 ? "" : "s") + "</summary>" +
                (rows.length ? "<div class='table-wrap' style='box-shadow:none;'><table class='data-table'><thead><tr><th>Date</th><th>Day</th><th>What</th><th>Product</th><th>Rate</th><th>Against</th><th>Interval</th><th>Result</th><th>Notes</th></tr></thead><tbody>" +
                    rows.map(function (r) { var s = r[1];
                        return "<tr><td>" + p.fmtDate(s.date) + "</td><td>" + num(s.dap, 0) + "</td><td>" + r[0] + "</td><td>" + esc(s.product || "—") + (s.quantity != null ? "<div class='cell-sub'>" + num(s.quantity) + " " + esc(s.unit || "") + " from stock</div>" : "") +
                            "</td><td>" + esc(s.rate || "—") + "</td><td>" + esc(s.target || "—") + "</td><td>" + (s.interval_days ? "every " + s.interval_days + " days" : (s.days_since_last != null ? s.days_since_last + " days after the last" : "—")) +
                            "</td><td>" + (s.outcome ? "<span class='badge' style='background:" + OUTCOME[s.outcome][1] + ";color:#fff'>" + OUTCOME[s.outcome][0] + "</span>" : (r[0] === "Spray" ? "<span class='cell-sub'>not recorded</span>" : "—")) + "</td><td>" + esc(s.notes || "") + "</td></tr>";
                    }).join("") + "</tbody></table></div>" : "<p class='state-empty'>No spraying or fertiliser recorded for this cycle.</p>") + "</details>";
        }).join("");
    }

    // ── Analysis ─────────────────────────────────────────────────────────────
    document.getElementById("btnAnalyse").addEventListener("click", function () { analyse(false); });
    function analyse(refresh) {
        var btn = document.getElementById("btnAnalyse");
        btn.disabled = true;
        document.getElementById("chAnalysisBody").innerHTML = "<p class='state-loading'>Comparing the cycles and checking every figure against your records…</p>";
        document.getElementById("chAnalysis").scrollIntoView({ behavior: "smooth", block: "start" });
        var body = { crop: state.crop, refresh: !!refresh };
        if (state.selected && state.selected.length !== state.all.length) body.ids = state.selected;
        if (FFMS.api.getFarmId()) body.farm_id = +FFMS.api.getFarmId();
        FFMS.api.post("/crop-history/analyse", body).then(function (a) { showAnalysis(a); loadOldAnalyses(a.id); })
            .catch(function (e) { document.getElementById("chAnalysisBody").innerHTML = "<p class='state-empty'>" + esc(e.message) + "</p>"; })
            .then(function () { btn.disabled = false; });
    }

    function showAnalysis(a) {
        state.analysis = a;
        var r = a.result, labelOf = {};
        (r.cycles || []).forEach(function (c) { labelOf[c.id] = c.label; });
        var kind = function (k) { return k === "data" ? "<span class='badge badge-green'>Shown by the data</span>" : "<span class='badge badge-yellow'>Hypothesis</span>"; };
        var basis = { data: "From the data", hypothesis: "To test", gap: "Missing data", safety: "Safety" };
        var html = "<div class='analysis-meta'>" + (a.method === "ai" ? "<span class='badge badge-blue'>AI-assisted</span> " + esc(a.model || "") : "<span class='badge badge-grey'>Built-in rules</span>") +
            " · " + p.fmtDate(String(a.created_at).slice(0, 10)) + (a.created_by_name ? " · " + esc(a.created_by_name) : "") + (a.cached ? " · <span class='cell-sub'>saved earlier; the records have not changed since</span>" : "") +
            (a.method === "ai" || a.cached ? " · <button type='button' class='link-btn' id='btnRerun'>Run again</button>" : "") + "</div>";
        if (r.reason) html += "<p class='cell-sub'>" + esc(r.reason) + "</p>";
        html += "<p class='analysis-summary'>" + esc(r.summary || "") + "</p>";
        html += "<h4 class='form-section'>Findings</h4>" + (r.findings.length ? "<ul class='finding-list'>" + r.findings.map(function (f) {
            return "<li>" + kind(f.kind) + " " + esc(f.text) + ((f.cycle_ids || []).length ? "<div class='cell-sub'>" + f.cycle_ids.map(function (id) { return esc(labelOf[id] || ("cycle " + id)); }).join(" · ") + "</div>" : "") + "</li>";
        }).join("") + "</ul>" : "<p class='state-empty'>No findings: there is not enough recorded to compare.</p>");
        html += "<h4 class='form-section'>Suggestions for the next cycle</h4><ul class='finding-list'>" + r.suggestions.map(function (s) {
            return "<li><span class='badge " + (s.basis === "safety" ? "badge-red" : "badge-grey") + "'>" + (basis[s.basis] || s.basis) + "</span> " + esc(s.text) +
                (s.safety && s.basis !== "safety" ? "<div class='cell-sub'>Check the product label, the pest you find now and the crop's stage before any treatment.</div>" : "") + "</li>";
        }).join("") + "</ul>";
        if (r.data_gaps && r.data_gaps.length) html += "<h4 class='form-section'>What is missing</h4><ul class='gap-list'>" + r.data_gaps.map(function (g) { return "<li>" + esc(g) + "</li>"; }).join("") + "</ul>";
        if (r.removed && r.removed.length) html += "<p class='cell-sub'>" + r.removed.length + " statement" + (r.removed.length === 1 ? " was" : "s were") + " left out because " + (r.removed.length === 1 ? "it" : "they") + " used a figure that is not in your records.</p>";
        document.getElementById("chAnalysisBody").innerHTML = html;
        document.getElementById("btnPrint").hidden = false;
        var rr = document.getElementById("btnRerun");
        if (rr) rr.addEventListener("click", function () { analyse(true); });
    }

    function loadOldAnalyses(current) {
        if (!state.crop) return;
        FFMS.api.get("/crop-history/analyses?crop=" + encodeURIComponent(state.crop)).then(function (rows) {
            var sel = document.getElementById("chOldAnalyses");
            sel.hidden = !rows.length;
            sel.innerHTML = "<option value=''>Earlier analyses (" + rows.length + ")</option>" + rows.map(function (r) {
                return "<option value='" + r.id + "'" + (r.id === current ? " selected" : "") + ">" + p.fmtDate(String(r.created_at).slice(0, 10)) + " · " + (r.method === "ai" ? "AI" : "rules") + " · " + r.cycle_ids.length + " cycles</option>";
            }).join("");
        }).catch(function () {});
    }
    document.getElementById("chOldAnalyses").addEventListener("change", function () {
        if (!this.value) return;
        FFMS.api.get("/crop-history/analyses/" + this.value).then(showAnalysis).catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
    });

    // A printable report: the comparison table and the analysis, on one page
    document.getElementById("btnPrint").addEventListener("click", function () {
        var w = window.open("", "_blank");
        if (!w) { p.showAlert("pageAlert", "Allow pop-ups to print the report.", "error"); return; }
        var f = state.data.facts;
        w.document.write("<!doctype html><html><head><meta charset='utf-8'><title>" + esc(f.crop) + " – crop history report</title><style>body{font-family:system-ui,sans-serif;color:#222;margin:24px;font-size:13px}h1{font-size:20px}h2{font-size:15px;margin-top:22px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #ccc;padding:4px 6px;text-align:left;vertical-align:top}.cell-sub{color:#666;font-size:11px}.badge{display:inline-block;padding:0 6px;border:1px solid #999;border-radius:8px;font-size:11px}ul{padding-left:18px}.is-best{color:#2f5d46}</style></head><body>" +
            "<h1>" + esc(f.crop) + ": growing cycles compared</h1><p>Generated " + new Date().toLocaleString("en-GB") + " from the records in TNC Agri. Figures are as recorded; nothing is estimated.</p>" +
            "<h2>Side by side</h2>" + document.getElementById("chCompare").outerHTML + "<h2>Analysis</h2>" + document.getElementById("chAnalysisBody").innerHTML.replace(/<button[^>]*>.*?<\/button>/g, "") +
            "<p class='cell-sub'>Past spray programmes are records, not recommendations. Choose any treatment for the pest found now, the crop's stage and the product label.</p></body></html>");
        w.document.close(); w.focus(); setTimeout(function () { w.print(); }, 300);
    });

    // Opening an earlier analysis straight from the page's own button
    if (!p.can("crop_history", "analyse")) document.getElementById("btnAnalyse").hidden = true;
})();
