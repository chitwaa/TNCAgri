/**
 * FFMS Reports Page
 * API: GET /reports/{type}?farm_id=&from=&to=
 */
(function () {
    "use strict";
    var p = FFMS.page;

    // ── Defaults: current year ────────────────────────────────────────────────
    var year = new Date().getFullYear();
    document.getElementById("reportFrom").value = year + "-01-01";
    document.getElementById("reportTo").value   = year + "-12-31";

    // Pre-select stored farm
    var savedFarm = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");

    // Load farms dropdown
    FFMS.api.get("/farms").then(function (farms) {
        var sel = document.getElementById("reportFarm");
        (farms || []).forEach(function (f) {
            var opt = document.createElement("option");
            opt.value = f.id;
            opt.textContent = f.name;
            sel.appendChild(opt);
        });
        if (savedFarm) sel.value = savedFarm;
    }).catch(function () {});

    // ── Generate ──────────────────────────────────────────────────────────────
    document.getElementById("btnGenerate").addEventListener("click", function () {
        var type   = document.getElementById("reportType").value;
        var from   = document.getElementById("reportFrom").value;
        var to     = document.getElementById("reportTo").value;
        var farmId = document.getElementById("reportFarm").value;

        if (!type) { p.showAlert("pageAlert", "Please select a report type.", "warning"); return; }

        var parts = [];
        if (from)   parts.push("from="    + encodeURIComponent(from));
        if (to)     parts.push("to="      + encodeURIComponent(to));
        if (farmId) parts.push("farm_id=" + encodeURIComponent(farmId));
        var qs = parts.length ? "?" + parts.join("&") : "";

        var btn = document.getElementById("btnGenerate");
        btn.disabled = true;
        btn.textContent = "Generating…";

        FFMS.api.get("/reports/" + type + qs).then(function (result) {
            btn.disabled = false;
            btn.textContent = "Generate Report";
            renderReport(type, result);
        }).catch(function (err) {
            btn.disabled = false;
            btn.textContent = "Generate Report";
            p.showAlert("pageAlert", "Report failed: " + err.message, "error");
        });
    });

    // ── Renderers ─────────────────────────────────────────────────────────────
    function renderReport(type, result) {
        var data = result.data || result;
        document.getElementById("reportOutput").style.display = "block";

        var titles = {
            "financial":      "Financial Report",
            "crop-production":"Crop Production Report",
            "livestock":      "Livestock Report",
            "inventory":      "Inventory Report",
            "labour":         "Labour / Attendance Report",
            "equipment":      "Equipment Utilisation Report",
            "sales":          "Sales Report",
            "irrigation":     "Irrigation & Water Report",
            "pest-disease":   "Pest & Disease Report",
            "profitability":  "Profitability by Crop",
            "farm-performance": "Farm Performance"
        };
        document.getElementById("reportTitle").textContent =
            (titles[type] || type) + " — " + result.date_range.from + " to " + result.date_range.to;

        var rn = document.getElementById("reportNote"); if (rn) rn.textContent = "";
        switch (type) {
            case "financial":      renderFinancial(data);    break;
            case "crop-production":renderCropProd(data);     break;
            case "livestock":      renderLivestock(data);    break;
            case "inventory":      renderInventory(data);    break;
            case "labour":         renderLabour(data);       break;
            case "equipment":      renderEquipment(data);    break;
            case "sales":          renderSales(data);        break;
            case "irrigation":     renderIrrigation(data);   break;
            case "pest-disease":   renderPestReport(data);   break;
            case "profitability":  renderProfitability(data); break;
            case "farm-performance": renderFarmPerformance(data); break;
            default:
                document.getElementById("reportHead").innerHTML = "";
                document.getElementById("reportBody").innerHTML =
                    "<tr><td class='state-empty'>Unknown report type.</td></tr>";
        }
        drawReportCharts(type, data);
    }

    // One chart under the figures, only for the reports where a picture beats the table: money by category,
    // and per-crop comparisons. The other reports are tables of names and counts, so they get no chart.
    function drawReportCharts(type, data) {
        var wrap = document.getElementById("reportCharts"), ch = FFMS.charts;
        if (!wrap || !ch) return;
        var OLIVE = "#3d6f55", ORANGE = "#c65a1e";
        function legend(items) {
            document.getElementById("reportChartLegend").innerHTML = items.map(function (i) {
                return "<span class='legend-item'><i style='background:" + i[1] + "'></i> " + i[0] + "</span>";
            }).join("");
        }
        function grouped(title, rows, labelKey, a, b) {
            document.getElementById("reportChartTitle").textContent = title;
            legend([[a[0], a[2]], [b[0], b[2]]]);
            return function () {
                ch.bar("reportChartA", rows.map(function (r) { return r[labelKey]; }), [
                    ch.dataset(a[0], rows.map(function (r) { return Number(r[a[1]]) || 0; }), a[2]),
                    ch.dataset(b[0], rows.map(function (r) { return Number(r[b[1]]) || 0; }), b[2])
                ]);
            };
        }
        var draw = null;
        if (type === "financial") {
            var cats = {};
            (data.breakdown || []).forEach(function (r) {
                var c = cats[r.category] = cats[r.category] || { category: r.category, income: 0, expense: 0 };
                c[r.type === "income" ? "income" : "expense"] += Number(r.total_amount) || 0;
            });
            draw = grouped("Income and expenses by category", Object.keys(cats).map(function (k) { return cats[k]; }), "category",
                ["Income", "income", OLIVE], ["Expenses", "expense", ORANGE]);
        } else if (type === "crop-production") {
            draw = grouped("Yield and losses by crop (kg)", data.records || [], "crop_name",
                ["Yield", "total_yield_kg", OLIVE], ["Losses", "total_losses_kg", ORANGE]);
        } else if (type === "sales") {
            draw = grouped("Revenue and amount collected by crop", data.by_crop || [], "crop_name",
                ["Revenue", "revenue", ORANGE], ["Collected", "collected", OLIVE]);
        } else if (type === "profitability") {
            draw = grouped("Revenue and cost by crop", data.crops || [], "crop_name",
                ["Revenue", "revenue", OLIVE], ["Cost", "cost", ORANGE]);
        }
        wrap.style.display = draw ? "block" : "none";
        if (draw) draw(); else ch.destroy("reportChartA");
    }

    // Financial
    function renderFinancial(data) {
        renderSummaryCards([
            { label: "Total Income",   value: p.fmtCurrency(data.income),     color: "#2e7d32" },
            { label: "Total Expenses", value: p.fmtCurrency(data.expense),    color: "#c62828" },
            { label: "Net Profit",     value: p.fmtCurrency(data.net_profit), color: data.net_profit >= 0 ? "#2e7d32" : "#c62828" },
            { label: "Profit Margin",  value: (data.profit_margin_pct || 0) + "%" }
        ]);
        setHead(["Type", "Category", "Transactions", "Total Amount"]);
        var rows = (data.breakdown || []);
        setBody(rows, function (r) {
            var badge = r.type === "income"
                ? "<span class='badge badge-green'>Income</span>"
                : "<span class='badge badge-red'>Expense</span>";
            return [badge, p.escHtml(r.category), r.transaction_count,
                "<strong>" + parseFloat(r.total_amount).toLocaleString("en-GB", {minimumFractionDigits:2}) + "</strong>"];
        }, "No financial transactions recorded for this period.");
    }

    // Crop Production
    function renderCropProd(data) {
        var s = data.summary || {};
        renderSummaryCards([
            { label: "Total Yield",    value: p.fmtNum(s.total_harvest_kg) + " kg" },
            { label: "Total Losses",   value: p.fmtNum(s.total_losses_kg) + " kg",  color: "#c62828" },
            { label: "Net Usable",     value: p.fmtNum(s.net_usable_kg) + " kg",    color: "#2e7d32" },
            { label: "Loss %",         value: (s.loss_percentage || 0) + "%" }
        ]);
        setHead(["Crop", "Variety", "Field", "Hectares", "Harvests", "Yield (kg)", "Losses (kg)", "Avg/Ha (kg)", "Grade"]);
        setBody(data.records || [], function (r) {
            return [
                "<strong>" + p.escHtml(r.crop_name) + "</strong>",
                p.escHtml(r.variety || "—"),
                p.escHtml(r.field_name),
                parseFloat(r.size_hectares).toFixed(2),
                r.harvest_events,
                parseFloat(r.total_yield_kg).toLocaleString(),
                parseFloat(r.total_losses_kg).toLocaleString(),
                parseFloat(r.avg_yield_per_ha || 0).toFixed(0),
                p.escHtml(r.grade || "—")
            ];
        }, "No harvest records found for this period.");
    }

    // Livestock
    function renderLivestock(data) {
        renderSummaryCards([]);
        setHead(["Species", "Status", "Count"]);
        setBody(data.species_breakdown || [], function (r) {
            return [p.escHtml(r.species), p.statusBadge(r.status), r.count];
        }, "No livestock data found.");
    }

    // Inventory
    function renderInventory(data) {
        var lowCount = (data.critical_low_stock || []).length;
        renderSummaryCards([
            { label: "Low Stock Items", value: String(lowCount), color: lowCount > 0 ? "#c62828" : "" }
        ]);
        setHead(["Category", "Items", "Low Stock", "Total Qty"]);
        setBody(data.category_breakdown || [], function (r) {
            return [
                "<strong>" + p.escHtml(r.category) + "</strong>",
                r.items_count,
                r.low_stock_items > 0
                    ? "<span class='badge badge-red'>" + r.low_stock_items + "</span>"
                    : "<span class='badge badge-green'>0</span>",
                parseFloat(r.total_quantity || 0).toLocaleString()
            ];
        }, "No inventory data found.");
    }

    // Labour
    function renderLabour(data) {
        renderSummaryCards([]);
        setHead(["Employee", "Role", "Days Recorded", "Present", "Half Days", "Absent", "Wage Rate", "Type"]);
        setBody(data.attendance_summary || [], function (r) {
            return [
                "<strong>" + p.escHtml(r.employee_name) + "</strong>",
                p.escHtml(r.role || "—"),
                r.total_days_recorded,
                "<span class='badge badge-green'>" + r.present_days + "</span>",
                "<span class='badge badge-yellow'>" + r.half_days + "</span>",
                "<span class='badge badge-red'>" + r.absent_days + "</span>",
                r.wage_rate ? parseFloat(r.wage_rate).toLocaleString("en-GB", {minimumFractionDigits:2}) : "—",
                p.escHtml(r.wage_type || "—")
            ];
        }, "No attendance records found for this period.");
    }

    // Equipment
    function renderEquipment(data) {
        renderSummaryCards([]);
        setHead(["Equipment", "Type", "Fuel", "Hours Used", "Fuel (L)", "Maintenance Cost"]);
        setBody(data.equipment_utilization || [], function (r) {
            return [
                "<strong>" + p.escHtml(r.name) + "</strong>",
                p.escHtml(r.type || "—"),
                p.escHtml(r.fuel_type || "—"),
                parseFloat(r.period_hours_used || 0).toFixed(1),
                parseFloat(r.period_fuel_liters || 0).toFixed(1),
                p.fmtCurrency(r.period_maintenance_cost || 0)
            ];
        }, "No equipment usage data found for this period.");
    }

    // ── Table helpers ─────────────────────────────────────────────────────────

    // Sales
    function renderSales(data) {
        var s = data.summary || {};
        renderSummaryCards([
            { label: "Revenue",     value: p.fmtCurrency(s.total_revenue), color: "#2e7d32" },
            { label: "Collected",   value: p.fmtCurrency(s.collected) },
            { label: "Outstanding", value: p.fmtCurrency(s.outstanding), color: s.outstanding > 0 ? "#c62828" : "" },
            { label: "Orders",      value: p.fmtNum(s.orders) }
        ]);
        setHead(["Crop", "Orders", "Kg sold", "Avg price / kg", "Revenue", "Collected"]);
        setBody(data.by_crop || [], function (r) {
            return ["<strong>" + p.escHtml(r.crop_name) + "</strong>", r.orders, parseFloat(r.kg_sold).toLocaleString(),
                p.fmtCurrency(r.avg_price), "<strong>" + p.fmtCurrency(r.revenue) + "</strong>", p.fmtCurrency(r.collected)];
        }, "No sales recorded for this period.");
    }

    // Irrigation
    function renderIrrigation(data) {
        var s = data.summary || {};
        renderSummaryCards([
            { label: "Systems",      value: p.fmtNum(s.systems) },
            { label: "Water used",   value: p.fmtNum(s.total_water_liters) + " L" },
            { label: "Irrigation cost", value: p.fmtCurrency(s.total_cost) }
        ]);
        setHead(["Field", "Farm", "System", "Source", "Status", "Sessions", "Water (L)", "L / ha", "Cost"]);
        setBody(data.systems || [], function (r) {
            return ["<strong>" + p.escHtml(r.field_name) + "</strong>", p.escHtml(r.farm_name), p.escHtml(FFMS.lists.label("irrigation_type", r.type)), p.escHtml(r.water_source || "—"),
                p.statusBadge(r.status), r.sessions, parseFloat(r.water_liters).toLocaleString(),
                r.liters_per_ha != null ? parseFloat(r.liters_per_ha).toLocaleString() : "—", p.fmtCurrency(r.cost)];
        }, "No irrigation systems found.");
    }

    // Pests & disease
    function renderPestReport(data) {
        var s = data.summary || {};
        renderSummaryCards([
            { label: "Reports",        value: p.fmtNum(s.total_reports) },
            { label: "Still open",     value: p.fmtNum(s.open), color: s.open > 0 ? "#c62828" : "" },
            { label: "Treatment cost", value: p.fmtCurrency(s.treatment_cost) }
        ]);
        setHead(["Name", "Type", "Reports", "High severity", "Resolved", "Treatment cost", "Worked (rated cases)"]);
        setBody(data.by_pest || [], function (r) {
            var rated = parseInt(r.rated) || 0;
            return ["<strong>" + p.escHtml(r.name) + "</strong>", p.escHtml(r.type), r.reports, r.high_severity, r.resolved,
                p.fmtCurrency(r.treatment_cost), rated ? Math.round(100 * r.effective / rated) + "% of " + rated : "—"];
        }, "No pest or disease reports for this period.");
    }

    // Farm performance: one overview page; money rows are present only for finance roles
    function renderFarmPerformance(data) {
        var s = data.summary || {};
        var cards = [
            { label: "Yield per hectare", value: s.yield_per_ha != null ? p.fmtNum(s.yield_per_ha) + " kg" : "—" },
            { label: "Harvested",         value: p.fmtNum(s.harvested_kg) + " kg" },
            { label: "Losses",            value: s.loss_pct != null ? s.loss_pct + "%" : "—", color: s.loss_pct > 10 ? "#c62828" : "" }
        ];
        if (data.includes_money) cards.push({ label: "Profit", value: p.fmtCurrency(s.profit), color: s.profit >= 0 ? "#2e7d32" : "#c62828" });
        renderSummaryCards(cards);
        setHead(["Area", "Measure", "Value", "Note"]);
        setBody(data.measures || [], function (r) {
            return [p.escHtml(r.area), p.escHtml(r.measure), "<strong>" + p.escHtml(String(r.value)) + "</strong>", "<span class='cell-sub'>" + p.escHtml(r.note || "") + "</span>"];
        }, "Nothing to show for this period.");
    }

    // Profitability by crop
    function renderProfitability(data) {
        var s = data.summary || {};
        renderSummaryCards([
            { label: "Revenue", value: p.fmtCurrency(s.revenue), color: "#2e7d32" },
            { label: "Cost",    value: p.fmtCurrency(s.cost),    color: "#c62828" },
            { label: "Profit",  value: p.fmtCurrency(s.profit),  color: s.profit >= 0 ? "#2e7d32" : "#c62828" },
            { label: "ROI",     value: s.roi_pct != null ? s.roi_pct + "%" : "—" }
        ]);
        setHead(["Crop", "Field", "Harvested (kg)", "Revenue", "Cost", "Profit", "Profit / ha", "Cost / kg", "ROI"]);
        setBody(data.crops || [], function (r) {
            return ["<strong>" + p.escHtml(r.crop_name) + "</strong>" + (r.variety ? "<div class='cell-sub'>" + p.escHtml(r.variety) + "</div>" : ""),
                p.escHtml(r.field_name), parseFloat(r.harvested_kg).toLocaleString(), p.fmtCurrency(r.revenue),
                p.fmtCurrency(r.cost) + (parseFloat(r.inputs_used) > 0 ? "<div class='cell-sub'>incl. " + p.fmtCurrency(r.inputs_used) + " stock used</div>" : ""),
                "<strong style='color:" + (r.profit >= 0 ? "#2e7d32" : "#c62828") + "'>" + p.fmtCurrency(r.profit) + "</strong>",
                r.profit_per_ha != null ? p.fmtCurrency(r.profit_per_ha) : "—", r.cost_per_kg != null ? p.fmtCurrency(r.cost_per_kg) : "—",
                r.roi_pct != null ? r.roi_pct + "%" : "—"];
        }, "No crops found. Tag expenses to a crop in Finance and link sales to a harvest to see profitability.");
        var note = document.getElementById("reportNote");
        if (note) note.textContent = "Cost = expenses tagged to the crop + stock it used (sprays, fertiliser) at the unit cost set under Post-harvest > Stock value.";
    }

    function setHead(cols) {
        document.getElementById("reportHead").innerHTML =
            "<tr>" + cols.map(function (c) { return "<th>" + c + "</th>"; }).join("") + "</tr>";
    }

    function setBody(rows, mapper, emptyMsg) {
        var body = document.getElementById("reportBody");
        if (!rows.length) {
            body.innerHTML = "<tr><td colspan='20' class='state-empty'>" + emptyMsg + "</td></tr>";
            return;
        }
        body.innerHTML = rows.map(function (r) {
            return "<tr>" + mapper(r).map(function (cell) { return "<td>" + cell + "</td>"; }).join("") + "</tr>";
        }).join("");
    }

    function renderSummaryCards(cards) {
        var row = document.getElementById("reportSummaryRow");
        if (!cards.length) { row.style.display = "none"; return; }
        row.style.display = "grid";
        row.innerHTML = cards.map(function (c) {
            return "<div class='summary-card'>" +
                "<div class='s-label'>" + p.escHtml(c.label) + "</div>" +
                "<div class='s-value' style='" + (c.color ? "color:" + c.color : "") + "'>" + c.value + "</div>" +
                "</div>";
        }).join("");
    }

    // Only offer the reports this role may run (server enforces the same matrix)
    var allowed = (FFMS.api.getPermissions() || {})._reports || {};
    var sel = document.getElementById("reportType");
    [].slice.call(sel.options).forEach(function (o) { if (!allowed[o.value]) sel.removeChild(o); });
    if (!sel.options.length) {
        document.getElementById("btnGenerate").disabled = true;
        p.showAlert("pageAlert", "Your role has no reports available.", "warning");
    } else {
        // Auto-generate the first available report on load
        document.getElementById("btnGenerate").click();
    }

})();
