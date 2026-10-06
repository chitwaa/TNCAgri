/**
 * What-if: move a lever, watch profit move.
 * GET /whatif/baseline gives the last N months of the farm's own income and costs; everything after that is arithmetic done
 * here, instantly, with the same formulas as services/WhatIf.php (pinned by tests/whatif_test.php).
 */
(function () {
    "use strict";
    var p = FFMS.page, esc = p.escHtml, root = document.getElementById("wiRoot");
    var base = null, chart = null, months = 12;
    var S = { price_pct: 0, yield_pct: 0, inputs_pct: 0, labour_pct: 0, fuel_pct: 0, other_pct: 0, crop: {} };

    var LEVERS = [
        { k: "price_pct", label: "Crop prices", hint: "What every crop sells for", min: -50, max: 50, group: "Market" },
        { k: "yield_pct", label: "Yield", hint: "How much you harvest", min: -50, max: 50, group: "Market" },
        { k: "inputs_pct", label: "Input costs", hint: "Seed, fertiliser, chemicals, feed", min: -30, max: 60, group: "Costs" },
        { k: "labour_pct", label: "Labour", hint: "Wages and casual labour", min: -30, max: 60, group: "Costs" },
        { k: "fuel_pct", label: "Fuel", hint: "Diesel and petrol", min: -30, max: 60, group: "Costs" },
        { k: "other_pct", label: "Everything else", hint: "Transport, repairs, rent, interest", min: -30, max: 60, group: "Costs" }
    ];
    var PRESETS = [
        { name: "Drought year", s: { yield_pct: -30, inputs_pct: 10, fuel_pct: 10 } },
        { name: "Price crash", s: { price_pct: -25 } },
        { name: "Cost squeeze", s: { inputs_pct: 30, labour_pct: 10, fuel_pct: 20 } },
        { name: "Good season", s: { yield_pct: 15, price_pct: 8 } }
    ];
    var SENS_KEY = { "Crop prices": "price_pct", "Yield": "yield_pct", "Input costs": "inputs_pct", "Labour": "labour_pct", "Fuel": "fuel_pct", "Other costs": "other_pct" };

    function K(n) { return (n < 0 ? "-" : "") + "K " + Math.abs(Math.round(n)).toLocaleString("en-GB"); }
    function pct(n, digits) { return (n > 0 ? "+" : "") + Number(n).toFixed(digits == null ? 0 : digits) + "%"; }
    function farmId() { return localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id") || ""; }

    // ── The arithmetic (the same as WhatIf::simulate in PHP) ───────────────────────────────────
    function simulate(b, s) {
        var f = function (k) { return 1 + (s[k] || 0) / 100; };
        var price = f("price_pct"), yld = f("yield_pct");
        var cropBase = 0, cropFlat = 0, cropNow = 0, per = [];
        if (b.crops.length) {
            b.crops.forEach(function (c) {
                var own = 1 + ((s.crop && s.crop[c.name]) || 0) / 100;
                var flat = c.revenue * own * yld, now = flat * price;
                cropBase += c.revenue * own; cropFlat += flat; cropNow += now;
                per.push({ name: c.name, now: c.revenue, scenario: now });
            });
        } else { cropBase = b.income.crop_sales; cropFlat = cropBase * yld; cropNow = cropFlat * price; }
        var held = b.income.livestock_sales + b.income.other;
        var income = cropNow + held;
        var exp = { inputs: b.expenses.inputs * f("inputs_pct"), labour: b.expenses.labour * f("labour_pct"), fuel: b.expenses.fuel * f("fuel_pct"), other: b.expenses.other * f("other_pct") };
        var costs = exp.inputs + exp.labour + exp.fuel + exp.other, profit = income - costs;
        return {
            income: income, costs: costs, profit: profit, margin: income > 0 ? 100 * profit / income : null,
            change: profit - b.profit, changePct: Math.abs(b.profit) > 0.005 ? 100 * (profit - b.profit) / Math.abs(b.profit) : null,
            bePrice: cropFlat > 0 ? 100 * ((costs - held) / cropFlat - 1) : null,
            beYield: price > 0 && cropBase > 0 ? 100 * ((costs - held) / (cropBase * price) - 1) : null,
            sens: [
                { name: "Crop prices", v: cropNow * 0.1 }, { name: "Yield", v: cropNow * 0.1 },
                { name: "Input costs", v: -exp.inputs * 0.1 }, { name: "Labour", v: -exp.labour * 0.1 },
                { name: "Fuel", v: -exp.fuel * 0.1 }, { name: "Other costs", v: -exp.other * 0.1 }
            ], crops: per
        };
    }

    // ── Drawing the page ───────────────────────────────────────────────────────────────────────
    function slider(id, label, hint, min, max, val) {
        return "<div class='wi-row'><div class='wi-row-top'><label for='" + id + "'>" + esc(label) + "</label><output id='" + id + "_v' class='wi-val'>" + pct(val) + "</output></div>" +
            "<input type='range' id='" + id + "' min='" + min + "' max='" + max + "' step='1' value='" + val + "' aria-label='" + esc(label) + "'>" +
            (hint ? "<small>" + esc(hint) + "</small>" : "") + "</div>";
    }

    function build() {
        var groups = {};
        LEVERS.forEach(function (l) { (groups[l.group] = groups[l.group] || []).push(l); });
        var controls = Object.keys(groups).map(function (g) {
            return "<h4 class='wi-group'>" + g + "</h4>" + groups[g].map(function (l) { return slider("wi_" + l.k, l.label, l.hint, l.min, l.max, S[l.k]); }).join("");
        }).join("");
        var top = base.crops.slice(0, 6);
        var crops = top.length
            ? "<details class='wi-crops'><summary>Move one crop's price on its own</summary>" + top.map(function (c, i) {
                return slider("wi_crop_" + i, c.name + " (" + Math.round(c.share_pct) + "% of crop sales)", "", -50, 50, 0);
            }).join("") + "</details>"
            : "";
        root.innerHTML =
            "<div class='wi-bar'><div class='wi-presets'><span class='wi-presets-label'>Try a scenario</span>" +
                PRESETS.map(function (pr, i) { return "<button type='button' class='btn-secondary btn-sm' data-preset='" + i + "'>" + esc(pr.name) + "</button>"; }).join("") + "</div>" +
                "<div class='wi-bar-right'><select id='wiMonths' aria-label='Period'>" + [6, 12, 24].map(function (m) { return "<option value='" + m + "'" + (m === months ? " selected" : "") + ">Last " + m + " months</option>"; }).join("") + "</select>" +
                "<button type='button' class='btn-secondary btn-sm' id='wiReset'>Reset</button></div></div>" +
            "<div class='wi-grid'>" +
                "<aside class='panel-card wi-controls'><h3>Levers</h3>" + controls + crops + "</aside>" +
                "<section class='wi-out'>" +
                    "<div class='summary-row' id='wiKpis'></div>" +
                    "<article class='panel-card'><div class='card-head'><h3>Now vs this scenario</h3><div class='legend'><span class='legend-item now'><i></i> Now</span><span class='legend-item revenue'><i></i> Scenario</span></div></div>" +
                        "<div class='chart-wrap'><canvas id='wiChart'></canvas></div></article>" +
                    "<div class='wi-two'>" +
                        "<article class='panel-card'><h3>What moves your profit most</h3><div id='wiSens'></div><p class='panel-note'>Profit change for 10% more of each lever, from this scenario.</p></article>" +
                        "<article class='panel-card'><h3>Reading this</h3><div id='wiStory' class='wi-story'></div></article>" +
                    "</div>" +
                "</section>" +
            "</div>" +
            "<div class='wi-live' id='wiLive' aria-live='polite'></div>" +
            "<p class='panel-note'>Based on " + esc(base.farm) + "'s own income and expenses from " + p.fmtDate(base.period.from) + " to " + p.fmtDate(base.period.to) + ". " +
                "Costs stay at today's level unless you move them; livestock sales and other income are held as they are. This is arithmetic on your books, not a forecast.</p>";
        bind();
        draw(true);
    }

    function kpi(label, value, sub, tone) {
        return "<div class='summary-card" + (tone ? " tone-" + tone : "") + "'><div class='s-label'>" + label + "</div><div class='s-value'>" + value + "</div><p class='s-sub'>" + sub + "</p></div>";
    }

    function draw(first) {
        var r = simulate(base, S), changed = Math.abs(r.change) > 0.5;
        var tone = !changed ? "" : (r.change > 0 ? "good" : "bad");
        document.getElementById("wiKpis").innerHTML =
            kpi("Profit", K(r.profit), changed ? "<b class='wi-delta " + (r.change > 0 ? "up" : "down") + "'>" + (r.change > 0 ? "+" : "-") + K(Math.abs(r.change)).replace("-", "") + (r.changePct != null ? " (" + pct(r.changePct) + ")" : "") + "</b> vs now " + K(base.profit) : "As recorded: " + K(base.profit), r.profit < 0 ? "bad" : tone) +
            kpi("Margin", r.margin == null ? "--" : r.margin.toFixed(1) + "%", "Now " + (base.margin_pct == null ? "--" : base.margin_pct + "%")) +
            kpi("Revenue", K(r.income), "Now " + K(base.income.total)) +
            kpi("Costs", K(r.costs), "Now " + K(base.expenses.total));

        document.getElementById("wiLive").innerHTML = "<span>Profit</span><strong>" + K(r.profit) + "</strong><span class='wi-delta " + (r.change > 0.5 ? "up" : (r.change < -0.5 ? "down" : "")) + "'>" + (changed ? (r.change > 0 ? "+" : "-") + K(Math.abs(r.change)).replace("-", "") + (r.changePct != null ? " (" + pct(r.changePct) + ")" : "") : "as recorded") + "</span>";

        var green = "#3d6f55", orange = "#c65a1e";
        var nowData = [base.income.total, base.expenses.total, base.profit], scData = [r.income, r.costs, r.profit];
        var cols = [green, orange, r.profit >= 0 ? "#264d3a" : "#a52222"];
        if (first || !chart) {
            chart = FFMS.charts.bar("wiChart", ["Revenue", "Costs", "Profit"], [
                FFMS.charts.dataset("Now", nowData, "#b6aa98"), FFMS.charts.dataset("Scenario", scData, green, { backgroundColor: cols })
            ], { animation: { duration: 250 } });
        } else if (chart) {
            chart.data.datasets[1].data = scData; chart.data.datasets[1].backgroundColor = cols; chart.update();
        }

        // What moves profit most: a bar each side of a centre line
        var sens = r.sens.slice().sort(function (a, b) { return Math.abs(b.v) - Math.abs(a.v); });
        var mx = Math.max.apply(null, sens.map(function (s) { return Math.abs(s.v); }).concat([1]));
        document.getElementById("wiSens").innerHTML = sens.map(function (s) {
            var w = Math.round(48 * Math.abs(s.v) / mx);
            return "<div class='wi-sens'><span class='wi-sens-name'>" + s.name + "</span><span class='wi-sens-track'><i class='" + (s.v >= 0 ? "pos" : "neg") + "' style='width:" + w + "%'></i></span>" +
                "<span class='wi-sens-val " + (s.v >= 0 ? "pos" : "neg") + "'>" + (s.v >= 0 ? "+" : "-") + K(Math.abs(s.v)).replace("-", "") + "</span></div>";
        }).join("");

        // In words
        var lines = [];
        if (!changed) lines.push("These are your books as recorded: <strong>" + K(base.profit) + "</strong> profit" + (base.margin_pct != null ? " (a " + base.margin_pct + "% margin)" : "") + ". Move a lever or pick a scenario to see what changes.");
        else lines.push("In this scenario profit " + (r.change > 0 ? "rises" : "falls") + " by <strong>" + K(Math.abs(r.change)).replace("-", "") + "</strong>" + (r.changePct != null ? " (" + pct(Math.abs(r.changePct)).replace("+", "") + ")" : "") + " to <strong>" + K(r.profit) + "</strong>" + (r.margin != null ? ", a " + r.margin.toFixed(1) + "% margin" : "") + ".");
        if (r.profit < 0) lines.push("<span class='wi-warn'>This scenario loses money over the period.</span>");
        var top = sens[0];
        if (top && Math.abs(top.v) > 0) lines.push("The lever that matters most is <strong>" + top.name.toLowerCase() + "</strong>: 10% either way moves profit by about " + K(Math.abs(top.v)).replace("-", "") + ".");
        if (r.beYield != null && base.crops.length) lines.push(r.beYield < 0 ? "Yield could fall " + Math.abs(Math.round(r.beYield)) + "% below today's before profit reaches zero." : "Yield would have to rise " + Math.round(r.beYield) + "% above today's just to break even.");
        if (r.beYield == null && r.beYield !== 0 && r.beYield !== undefined) { /* no crop sales */ }
        if (r.beYield != null && S.price_pct === 0 && base.crops.length) { /* price break-even equals yield break-even when only one moves */ }
        if (r.beYield != null && r.beYield < 0 && r.beYield > -100 && S.price_pct === 0 && S.yield_pct === 0) lines.push("The same goes for prices: they could fall about " + Math.abs(Math.round(r.beYield)) + "% before profit reaches zero.");
        document.getElementById("wiStory").innerHTML = lines.map(function (l) { return "<p>" + l + "</p>"; }).join("");
    }

    // ── Controls ───────────────────────────────────────────────────────────────────────────────
    function setSlider(id, v) {
        var el = document.getElementById(id), out = document.getElementById(id + "_v");
        if (el) el.value = v;
        if (out) out.textContent = pct(+v);
    }
    function syncSliders() {
        LEVERS.forEach(function (l) { setSlider("wi_" + l.k, S[l.k]); });
        base.crops.slice(0, 6).forEach(function (c, i) { setSlider("wi_crop_" + i, S.crop[c.name] || 0); });
    }
    function bind() {
        LEVERS.forEach(function (l) {
            document.getElementById("wi_" + l.k).addEventListener("input", function (e) { S[l.k] = +e.target.value; document.getElementById("wi_" + l.k + "_v").textContent = pct(S[l.k]); draw(); });
        });
        base.crops.slice(0, 6).forEach(function (c, i) {
            var id = "wi_crop_" + i;
            document.getElementById(id).addEventListener("input", function (e) { S.crop[c.name] = +e.target.value; document.getElementById(id + "_v").textContent = pct(+e.target.value); draw(); });
        });
        root.querySelectorAll("[data-preset]").forEach(function (b) {
            b.addEventListener("click", function () {
                reset();
                var pr = PRESETS[+b.getAttribute("data-preset")];
                Object.keys(pr.s).forEach(function (k) { S[k] = pr.s[k]; });
                syncSliders(); draw();
            });
        });
        document.getElementById("wiReset").addEventListener("click", function () { reset(); syncSliders(); draw(); });
        document.getElementById("wiMonths").addEventListener("change", function (e) { months = +e.target.value; load(); });
    }
    function reset() { LEVERS.forEach(function (l) { S[l.k] = 0; }); S.crop = {}; }

    function load() {
        var qs = "?months=" + months + (farmId() ? "&farm_id=" + encodeURIComponent(farmId()) : "");
        FFMS.api.get("/whatif/baseline" + qs).then(function (b) {
            base = b;
            if (chart) { FFMS.charts.destroy("wiChart"); chart = null; }
            if (!b.income.total && !b.expenses.total) {
                root.innerHTML = "<div class='access-denied'><h2>Nothing to work from yet</h2><p>There is no income or expense recorded for this farm in the last " + months + " months. Record some in Finance and come back.</p></div>";
                return;
            }
            build();
        }).catch(function (err) {
            root.innerHTML = "";
            p.showAlert("pageAlert", err.message, "error");
        });
    }
    load();
})();
