/**
 * FFMS Pest & Disease Management
 * API: /pest-disease-reports, /pest-disease-reports/insights, /pest-knowledge, /pest-knowledge/advice
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var esc = p.escHtml;

    var allReports  = [];
    var reportStore = {};
    var kbList      = [];
    var lastAdvice  = null;
    var adviceTimer = null;
    var adviceSeq   = 0;

    // What a treatment means depends on what is treated: a crop is sprayed, an animal gets a veterinary product
    var TREATMENTS = {
        plant: [["manual", "Manual (hand-picking, pruning, removing plants)"], ["organic", "Organic (neem, soap)"], ["biological", "Biological (Bt, natural enemies)"],
                ["chemical", "Chemical (registered pesticide or fungicide)"], ["none", "Monitor only"]],
        animal: [["manual", "Management (isolate, clean the housing, move to clean pasture)"], ["organic", "Natural remedy"],
                 ["chemical", "Veterinary product (dip, pour-on, dewormer, injection, vaccine)"], ["none", "Monitor only"]]
    };
    var TREATMENT_LABEL = { manual: "Manual", organic: "Organic", biological: "Biological", chemical: "Chemical", none: "Monitor only" };
    var ANIMAL_TREATMENT_LABEL = { manual: "Management", organic: "Natural remedy", chemical: "Veterinary", none: "Monitor only" };
    var HOST_LABEL = { plant: "Plants", animal: "Animals" };
    // Stock that suits each side (the server refuses the rest)
    var STOCK_FOR = { plant: ["chemical"], animal: ["veterinary"] };
    var OUTCOME_LABEL   = { effective: "Effective", partial: "Partly", ineffective: "Ineffective", pending: "Pending" };

    function today() { return new Date().toISOString().split("T")[0]; }
    function addDays(dateStr, n) {
        var d = new Date((dateStr || today()) + "T00:00:00");
        d.setDate(d.getDate() + n);
        return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2);
    }
    function val(id) { return document.getElementById(id).value; }
    function setVal(id, v) { document.getElementById(id).value = v == null ? "" : v; }
    function daysLabel(n) {
        if (n === 0) return "today";
        if (n < 0) return Math.abs(n) + " day" + (Math.abs(n) === 1 ? "" : "s") + " overdue";
        return "in " + n + " day" + (n === 1 ? "" : "s");
    }

    // ── Dropdowns ────────────────────────────────────────────────────────────
    function loadFieldsDropdowns() {
        FFMS.api.get("/farms").then(function (farms) {
            return Promise.all((farms || []).map(function (farm) {
                return FFMS.api.get("/farms/" + farm.id + "/fields").then(function (fields) {
                    return (fields || []).map(function (f) { f._farm_name = farm.name; return f; });
                }).catch(function () { return []; });
            }));
        }).then(function (nested) {
            var fields = [].concat.apply([], nested);
            ["reportFieldId", "trendField"].forEach(function (id) {
                var sel = document.getElementById(id);
                sel.innerHTML = "<option value=''>" + (id === "trendField" ? "All fields" : "Select field…") + "</option>";
                fields.forEach(function (f) {
                    var opt = document.createElement("option");
                    opt.value = f.id;
                    opt.textContent = (f._farm_name || "") + " / " + f.name;
                    var meta = [];
                    if (f.size_hectares) meta.push(parseFloat(f.size_hectares) + " ha");
                    if (f.soil_type) meta.push(f.soil_type);
                    if (meta.length) opt.setAttribute("data-meta", meta.join(" · "));
                    sel.appendChild(opt);
                });
            });
        }).catch(function () {});
    }

    function loadAnimalsDropdown() {
        FFMS.api.get("/animals").then(function (animals) {
            var sel = document.getElementById("reportAnimalId");
            sel.innerHTML = "<option value=''>Select animal…</option>";
            (animals || []).forEach(function (a) {
                var opt = document.createElement("option");
                opt.value = a.id;
                opt.textContent = a.tag_number;
                var meta = [a.species, a.breed].filter(Boolean).join(" · ");
                if (meta) opt.setAttribute("data-meta", meta);
                sel.appendChild(opt);
            });
        }).catch(function () {});
    }

    function loadKnowledge() {
        FFMS.api.get("/pest-knowledge").then(function (rows) {
            kbList = rows || [];
            fillNames();
        }).catch(function () {});
    }

    /** The name suggestions: only the pests and diseases of the side chosen (and of the type chosen). */
    function fillNames() {
        var host = val("reportHost") || "plant", type = val("reportType");
        document.getElementById("pestNames").innerHTML = kbList.filter(function (k) { return k.host === host && (!type || k.type === type); }).map(function (k) {
            return "<option value=\"" + esc(k.name) + "\">" + esc(k.type + (k.affects ? " — " + k.affects : "")) + "</option>";
        }).join("");
    }

    /** The guide entry a name means, on one side ("plant" / "animal") or either side when none is given. */
    function findKb(name, host) {
        var n = (name || "").trim().toLowerCase();
        if (!n) return null;
        for (var i = 0; i < kbList.length; i++) {
            var k = kbList[i];
            if (host && k.host !== host) continue;
            if (k.name.toLowerCase() === n) return k;
            var aliases = (k.aliases || "").toLowerCase().split(/\s*,\s*/);
            if (aliases.indexOf(n) !== -1) return k;
        }
        return null;
    }

    // ── Tabs ─────────────────────────────────────────────────────────────────
    document.querySelectorAll(".tab-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var tab = btn.getAttribute("data-tab");
            document.querySelectorAll(".tab-btn").forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");
            document.getElementById("tab-reports").style.display = tab === "reports" ? "block" : "none";
            document.getElementById("tab-trends").style.display  = tab === "trends"  ? "block" : "none";
            if (tab === "trends") loadInsights();
        });
    });

    // ── Reports list ─────────────────────────────────────────────────────────
    function loadReports() {
        var parts = [];
        var type     = val("pestType");
        var severity = val("pestSeverity");
        if (val("pestHost")) parts.push("host=" + encodeURIComponent(val("pestHost")));
        if (type)     parts.push("type="     + encodeURIComponent(type));
        if (severity) parts.push("severity=" + encodeURIComponent(severity));
        var qs = parts.length ? "?" + parts.join("&") : "";

        FFMS.api.get("/pest-disease-reports" + qs).then(function (reports) {
            allReports  = reports || [];
            reportStore = {};
            allReports.forEach(function (r) { reportStore[r.id] = r; });

            var unresOnly = document.getElementById("unresolvedOnly").checked;
            var filtered  = unresOnly ? allReports.filter(function (r) { return !parseInt(r.resolved); }) : allReports;
            document.getElementById("sumActive").textContent   = allReports.filter(function (r) { return !parseInt(r.resolved); }).length;
            document.getElementById("sumResolved").textContent = allReports.filter(function (r) { return  parseInt(r.resolved); }).length;
            document.getElementById("sumHigh").textContent     = allReports.filter(function (r) { return r.severity === "high" && !parseInt(r.resolved); }).length;
            renderReports(filtered);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("pestsBody").innerHTML = "<tr><td colspan='10' class='state-empty'>Failed to load reports.</td></tr>";
        });
        loadFollowups();
    }

    function loadFollowups() {
        FFMS.api.get("/pest-disease-reports/insights?months=3").then(function (d) {
            var list = (d && d.followups) || [];
            document.getElementById("sumFollowups").textContent = list.length;
            var box = document.getElementById("followupBanner");
            if (!list.length) { box.style.display = "none"; return; }
            box.innerHTML = "<strong>Follow-up inspections</strong>" + list.map(function (f) {
                var where = f.field_name ? f.field_name : (f.animal_tag ? "Animal " + f.animal_tag : "");
                return "<span class='followup-chip" + (f.days < 0 ? " overdue" : "") + "'>" +
                    esc(f.name) + (where ? " · " + esc(where) : "") + " — " + daysLabel(f.days) + "</span>";
            }).join("");
            box.style.display = "flex";
        }).catch(function () {});
    }

    function renderReports(reports) {
        var body = document.getElementById("pestsBody");
        if (!reports.length) { body.innerHTML = "<tr><td colspan='10' class='state-empty'>No reports found.</td></tr>"; return; }
        var canEdit = p.can("pest_disease_reports", "update");
        var sevMap  = { low: "badge-yellow", medium: "badge-yellow", high: "badge-red" };
        var outMap  = { effective: "badge-green", partial: "badge-yellow", ineffective: "badge-red", pending: "badge-grey" };

        body.innerHTML = reports.map(function (r) {
            var actions = "<td class='actions'>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editReport(" + r.id + ")'>Edit</button>";
                if (p.can("pest_disease_reports", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteReport(" + r.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";

            var treatment = "—";
            if (r.treatment_type) {
                treatment = "<span class='badge badge-blue'>" + esc((r.host === "animal" ? ANIMAL_TREATMENT_LABEL : TREATMENT_LABEL)[r.treatment_type] || r.treatment_type) + "</span>";
                if (r.treatment_details) treatment += "<div class='cell-sub'>" + esc(r.treatment_details) + "</div>";
                if (r.outcome) treatment += "<div><span class='badge " + (outMap[r.outcome] || "badge-grey") + "'>" + esc(OUTCOME_LABEL[r.outcome] || r.outcome) + "</span></div>";
            } else if (r.control_measure) {
                treatment = esc(r.control_measure);
            }

            var target = "<span class='badge " + (r.host === "animal" ? "badge-yellow" : "badge-green") + "'>" + HOST_LABEL[r.host || "plant"] + "</span>" +
                "<div class='cell-sub'>" + (r.host === "animal" ? (r.animal_tag ? "Animal " + esc(r.animal_tag) : "—") : esc(r.field_name || "—")) + "</div>";
            var cost = parseFloat(r.treatment_cost) > 0 ? p.fmtCurrency(r.treatment_cost) : "—";
            var fu = "—";
            if (r.followup_date && !parseInt(r.resolved)) {
                var dd = Math.round((new Date(r.followup_date + "T00:00:00") - new Date(today() + "T00:00:00")) / 86400000);
                fu = "<span class='" + (dd < 0 ? "text-overdue" : "") + "'>" + p.fmtDate(r.followup_date) + "</span><div class='cell-sub'>" + daysLabel(dd) + "</div>";
            }

            return "<tr>" +
                "<td>" + p.fmtDate(r.date) + "</td>" +
                "<td><span class='badge badge-blue'>" + esc(r.type) + "</span></td>" +
                "<td><strong>" + esc(r.name) + "</strong>" + (r.photo_id ? " <button class='btn-photo' onclick='viewReportPhoto(" + r.id + "," + r.photo_id + ")' title='View the photo' aria-label='View the photo'>" + FFMS.icon("camera", 15) + "</button>" : "") + "</td>" +
                "<td><span class='badge " + (sevMap[r.severity] || "badge-grey") + "'>" + esc(r.severity) + "</span></td>" +
                "<td>" + target + "</td>" +
                "<td>" + treatment + "</td>" +
                "<td>" + cost + "</td>" +
                "<td>" + fu + "</td>" +
                "<td>" + (parseInt(r.resolved) ? "<span class='badge badge-green'>Resolved</span>" : "<span class='badge badge-red'>Open</span>") + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    // ── Advice panel ─────────────────────────────────────────────────────────
    function scheduleAdvice() {
        clearTimeout(adviceTimer);
        adviceTimer = setTimeout(loadAdvice, 350);
    }

    function loadAdvice() {
        var name = val("reportName").trim();
        var panel = document.getElementById("advicePanel");
        if (name.length < 3) { panel.style.display = "none"; lastAdvice = null; return; }

        var seq = ++adviceSeq;
        var qs = "?name=" + encodeURIComponent(name) + "&severity=" + encodeURIComponent(val("reportSeverity")) +
                 "&type=" + encodeURIComponent(val("reportType"));
        qs += "&host=" + encodeURIComponent(val("reportHost"));
        if (val("reportHost") === "plant" && val("reportFieldId")) qs += "&field_id=" + encodeURIComponent(val("reportFieldId"));
        if (val("reportHost") === "animal" && val("reportAnimalId")) qs += "&animal_id=" + encodeURIComponent(val("reportAnimalId"));

        FFMS.api.get("/pest-knowledge/advice" + qs).then(function (a) {
            if (seq !== adviceSeq) return; // a newer request superseded this one
            lastAdvice = a;
            renderAdvice(a);
            updateCostHint();
            var q = document.getElementById("quickFollowupDays");
            if (q) q.textContent = a.followup_days || 3;
        }).catch(function () {
            if (seq !== adviceSeq) return;
            panel.style.display = "none";
        });
    }

    function renderAdvice(a) {
        var panel = document.getElementById("advicePanel");
        var html = "";

        if (!a.matched) {
            html += "<div class='advice-head'><strong>No guide entry for “" + esc(a.name) + "” yet</strong></div>" +
                    "<ul class='advice-list'>" + (a.generic || []).map(function (g) { return "<li>" + esc(g) + "</li>"; }).join("") + "</ul>";
        } else {
            var f = a.field;
            html += "<div class='advice-head'><strong>" + esc(a.name) + "</strong><span class='badge badge-blue'>" + esc(a.type) + "</span>" +
                    (a.season ? "<span class='advice-season'>" + esc(a.season) + "</span>" : "") + "</div>";
            if (f && f.previous_reports && parseInt(f.previous_reports.n) > 0) {
                html += "<div class='advice-flag'>Seen on this field " + esc(f.previous_reports.n) + " time" + (parseInt(f.previous_reports.n) === 1 ? "" : "s") +
                        " before (last " + p.fmtDate(f.previous_reports.last_date) + "). Consider prevention for the next season.</div>";
            }
            if (f && f.active_crops && f.active_crops.length) {
                html += "<div class='advice-context'>Crop on this field: " + f.active_crops.map(function (c) { return esc(c.crop_name); }).join(", ") + "</div>";
            }
            if (a.symptoms)   html += "<p><b>What to look for:</b> " + esc(a.symptoms) + "</p>";
            html += "<div class='advice-treatments'>" + (a.treatments || []).map(function (t, i) {
                var hist = t.your_history;
                var histTxt = "";
                if (hist) {
                    histTxt = "<div class='tr-hist'>Your history: used " + hist.uses + "×" +
                        (hist.avg_cost != null ? ", avg " + p.fmtCurrency(hist.avg_cost) : "") +
                        (hist.effective_rate != null ? ", worked " + hist.effective_rate + "% of " + hist.rated + " rated" : "") + "</div>";
                }
                return "<div class='tr-card" + (t.recommended ? " is-recommended" : "") + (t.escalation ? " is-escalation" : "") + "'>" +
                    "<div class='tr-top'><strong>" + esc(t.title) + "</strong>" +
                    (t.recommended ? "<span class='tr-tag good'>Recommended</span>" : "") +
                    (t.escalation ? "<span class='tr-tag'>If it gets worse</span>" : "") + "</div>" +
                    "<div class='tr-desc'>" + esc(t.description) + "</div>" +
                    "<div class='tr-meta'><span>" + esc(TREATMENT_LABEL[t.treatment_type] || t.treatment_type) + "</span><span>Cost: " + esc(t.cost_level) +
                    "</span><span>Labour: " + esc(t.labour_level) + "</span></div>" + histTxt +
                    "<button type='button' class='btn-secondary btn-sm' data-use-treatment='" + i + "'>Use this</button></div>";
            }).join("") + "</div>";
            if (a.prevention) html += "<p><b>Prevention:</b> " + esc(a.prevention) + "</p>";
        }
        html += "<p class='advice-disclaimer'>" + esc(a.disclaimer || "General guidance only. Follow product labels and confirm with a local expert.") + "</p>";

        panel.innerHTML = html;
        panel.style.display = "block";
    }

    document.getElementById("advicePanel").addEventListener("click", function (e) {
        var btn = e.target.closest ? e.target.closest("[data-use-treatment]") : null;
        if (!btn || !lastAdvice || !lastAdvice.treatments) return;
        var t = lastAdvice.treatments[parseInt(btn.getAttribute("data-use-treatment"), 10)];
        if (!t) return;
        setVal("reportTreatmentType", t.treatment_type);
        if (!val("reportTreatmentDetails")) setVal("reportTreatmentDetails", t.title);
        if (!val("reportTreatmentDate")) setVal("reportTreatmentDate", val("reportDate") || today());
        updateCostHint();
        var sel = document.getElementById("reportTreatmentType");
        if (sel.scrollIntoView) sel.scrollIntoView({ block: "nearest" });
    });

    function updateCostHint() {
        var hint = document.getElementById("costHint");
        var type = val("reportTreatmentType");
        var hist = lastAdvice && lastAdvice.treatments
            ? lastAdvice.treatments.filter(function (t) { return t.treatment_type === type && t.your_history; })[0]
            : null;
        if (hist && hist.your_history.avg_cost != null) {
            hint.textContent = "Your average for this: " + p.fmtCurrency(hist.your_history.avg_cost) + " (" + hist.your_history.uses + " previous use" + (hist.your_history.uses === 1 ? "" : "s") + ").";
        } else {
            hint.textContent = "Include product, labour and fuel.";
        }
    }

    function updateExpenseRow() {
        var cost = parseFloat(val("reportCost")) || 0;
        var linked = !!val("reportFinanceTxn");
        var row = document.getElementById("expenseRow");
        row.style.display = (cost > 0 && !linked) ? "flex" : "none";
        if (linked && cost > 0) {
            document.getElementById("costHint").textContent = "This cost is linked to an expense in Finance and will be updated with it.";
        }
    }

    ["reportName", "reportSeverity", "reportType", "reportFieldId", "reportAnimalId"].forEach(function (id) {
        var ev = (id === "reportName") ? "input" : "change";
        document.getElementById(id).addEventListener(ev, scheduleAdvice);
    });

    // Picking a known name from the list also picks the right type
    document.getElementById("reportName").addEventListener("change", function () {
        var kb = findKb(this.value, val("reportHost"));
        if (kb) {
            this.value = kb.name;
            setVal("reportType", kb.type);
        }
        checkNameSide();
        loadAdvice();
    });
    document.getElementById("reportName").addEventListener("input", checkNameSide);

    /** "Ticks" typed while Plants is chosen: say it is an animal pest and offer to switch (the server would refuse it). */
    function checkNameSide() {
        var hint = document.getElementById("reportNameHint"), host = val("reportHost"), name = val("reportName");
        hint.innerHTML = ""; hint.classList.remove("is-warn");
        if (!name.trim() || findKb(name, host)) return;
        var other = host === "plant" ? "animal" : "plant", k = findKb(name, other);
        if (!k) return;
        hint.classList.add("is-warn");
        hint.innerHTML = esc(k.name) + " affects " + (other === "animal" ? "animals" : "plants") + ". <button type='button' class='link-btn' id='btnSwitchHost'>Switch to " + HOST_LABEL[other] + "</button>";
        document.getElementById("btnSwitchHost").addEventListener("click", function () { setHost(other); checkNameSide(); loadAdvice(); });
    }

    // ── Plants or animals: the form shows only what fits ─────────────────────
    function setHost(host) { setVal("reportHost", host); applyHost(); }
    function applyHost() {
        var host = val("reportHost") || "plant", animal = host === "animal";
        document.getElementById("reportFieldGroup").hidden = animal;
        document.getElementById("reportAnimalGroup").hidden = !animal;
        document.getElementById("reportFieldId").required = !animal;
        document.getElementById("reportAnimalId").required = animal;
        // The target of the other side does not apply: clear it so it is never sent
        setVal(animal ? "reportFieldId" : "reportAnimalId", "");
        document.querySelector("#reportType option[value='pest']").textContent = animal ? "Pest or parasite" : "Pest";
        document.getElementById("reportName").placeholder = animal ? "Start typing, e.g. Ticks, lice, worms" : "Start typing, e.g. Fall armyworm, aphids";
        var tt = document.getElementById("reportTreatmentType"), cur = tt.value;
        tt.innerHTML = "<option value=''>Not treated yet</option>" + TREATMENTS[host].map(function (o) { return "<option value='" + o[0] + "'>" + esc(o[1]) + "</option>"; }).join("");
        tt.value = TREATMENTS[host].some(function (o) { return o[0] === cur; }) ? cur : "";
        fillNames();
        fillStock();
    }
    document.getElementById("reportHost").addEventListener("change", function () { applyHost(); checkNameSide(); scheduleAdvice(); });
    document.getElementById("reportType").addEventListener("change", fillNames);

    document.getElementById("reportTreatmentType").addEventListener("change", function () {
        updateCostHint();
        if (val("reportTreatmentType") && !val("reportTreatmentDate")) setVal("reportTreatmentDate", val("reportDate") || today());
    });
    document.getElementById("reportCost").addEventListener("input", updateExpenseRow);

    document.getElementById("btnQuickFollowup").addEventListener("click", function () {
        var days = (lastAdvice && lastAdvice.followup_days) ? lastAdvice.followup_days : 3;
        setVal("reportFollowup", addDays(val("reportTreatmentDate") || val("reportDate") || today(), days));
    });

    // ── Modal: add / edit ────────────────────────────────────────────────────
    var pendingPhoto = null;   // a photo from "Diagnose from photo" waiting to be linked to the report being written

    // Chemicals and medicines in stock, for "product used from stock" (taken out once, when the report is saved)
    var stockItems = {}, allStock = [];
    function loadStockItems() {
        var row = document.getElementById("reportStockRow");
        if (!p.can("inventory", "stock_movement")) { row.style.display = "none"; return; }
        FFMS.api.get("/inventory").then(function (items) {
            allStock = (items || []).filter(function (i) { return parseFloat(i.quantity) > 0; });
            fillStock();
        }).catch(function () {});
    }
    /** Crop chemicals for plants; veterinary products (dips, dewormers, vaccines) for animals. */
    function fillStock() {
        var sel = document.getElementById("reportItem");
        if (sel.disabled) return;      // already taken out of stock on this report
        var host = val("reportHost") || "plant", keep = sel.value;
        stockItems = {};
        sel.innerHTML = "<option value=''>None from stock</option>" + allStock.filter(function (i) { return STOCK_FOR[host].indexOf(i.category) !== -1; }).map(function (i) {
            stockItems[i.id] = i;
            return "<option value='" + i.id + "'>" + p.escHtml(i.item_name) + " (" + parseFloat(i.quantity).toLocaleString() + " " + p.escHtml(i.unit) + ")" + (i.farm_name ? " — " + p.escHtml(i.farm_name) : "") + "</option>";
        }).join("");
        sel.value = stockItems[keep] ? keep : "";
    }
    document.getElementById("reportItem").addEventListener("change", function () {
        var i = stockItems[this.value];
        document.getElementById("reportQtyHint").textContent = i ? parseFloat(i.quantity).toLocaleString() + " " + i.unit + " in stock; it comes out when the report is saved." : "It comes out of inventory when the report is saved.";
        if (i && !val("reportTreatmentDetails")) setVal("reportTreatmentDetails", i.item_name);
        if (i && !val("reportTreatmentType")) setVal("reportTreatmentType", "chemical");
    });

    function clearForm() {
        pendingPhoto = null;
        setVal("reportItem", ""); setVal("reportQtyUsed", "");
        document.getElementById("reportItem").disabled = false; document.getElementById("reportQtyUsed").disabled = false;
        document.getElementById("reportQtyHint").textContent = "It comes out of inventory when the report is saved.";
        ["reportId", "reportFinanceTxn", "reportName", "reportControl", "reportFieldId", "reportAnimalId",
         "reportTreatmentType", "reportTreatmentDetails", "reportTreatmentDate", "reportCost", "reportOutcome", "reportFollowup"]
            .forEach(function (i) { setVal(i, ""); });
        setVal("reportType", "pest");
        setVal("reportHost", "plant");
        applyHost();
        document.getElementById("reportNameHint").innerHTML = "";
        setVal("reportSeverity", "medium");
        document.getElementById("reportResolved").checked = false;
        document.getElementById("reportRecordExpense").checked = true;
        document.getElementById("advicePanel").style.display = "none";
        document.getElementById("quickFollowupDays").textContent = "3";
        lastAdvice = null;
        adviceSeq++;
        updateCostHint();
        updateExpenseRow();
    }

    document.getElementById("btnAddReport").addEventListener("click", function () {
        clearForm();
        setVal("reportDate", today());
        document.getElementById("reportModalTitle").textContent = "Add Report";
        p.openModal("reportModal");
    });

    window.editReport = function (id) {
        var r = reportStore[id]; if (!r) return;
        clearForm();
        setVal("reportId", r.id);
        setVal("reportFinanceTxn", r.finance_transaction_id || "");
        setVal("reportType", r.type);
        setHost(r.host || (r.animal_id ? "animal" : "plant"));
        setVal("reportName", r.name);
        setVal("reportSeverity", r.severity);
        setVal("reportDate", r.date);
        setVal("reportFieldId", r.field_id || "");
        setVal("reportAnimalId", r.animal_id || "");
        setVal("reportControl", r.control_measure || "");
        setVal("reportTreatmentType", r.treatment_type || "");
        setVal("reportTreatmentDetails", r.treatment_details || "");
        setVal("reportTreatmentDate", r.treatment_date || "");
        setVal("reportCost", parseFloat(r.treatment_cost) > 0 ? r.treatment_cost : "");
        if (r.item_id) {
            if (!stockItems[r.item_id]) document.getElementById("reportItem").insertAdjacentHTML("beforeend", "<option value='" + r.item_id + "'>" + p.escHtml(r.product_name || "Product") + "</option>");
            setVal("reportItem", r.item_id); setVal("reportQtyUsed", r.quantity_used || "");
            document.getElementById("reportItem").disabled = true; document.getElementById("reportQtyUsed").disabled = true;
            document.getElementById("reportQtyHint").textContent = "Already taken out of stock. Correct it on the Inventory page if needed.";
        }
        setVal("reportOutcome", r.outcome || "");
        setVal("reportFollowup", r.followup_date || "");
        document.getElementById("reportResolved").checked = !!parseInt(r.resolved);
        document.getElementById("reportRecordExpense").checked = false;
        document.getElementById("reportModalTitle").textContent = "Edit Report";
        updateExpenseRow();
        p.openModal("reportModal");
        loadAdvice();
    };

    // Start a report from a photo diagnosis: the same form, pre-filled; the photo is attached when it is saved.
    window.startReportFromPhoto = function (o) {
        clearForm();
        setVal("reportDate", today());
        setVal("reportType", o.type || "pest");
        setHost(o.animalId ? "animal" : "plant");
        setVal("reportName", o.name || "");
        setVal("reportSeverity", o.severity || "medium");
        setVal("reportFieldId", o.fieldId || "");
        setVal("reportAnimalId", o.animalId || "");
        setVal("reportControl", o.control || "");
        document.getElementById("reportModalTitle").textContent = "Add Report (from photo)";
        pendingPhoto = o.photoId || null;
        p.openModal("reportModal");
        loadAdvice();
    };

    var btnDiag = document.getElementById("btnDiagnose");
    if (btnDiag) btnDiag.addEventListener("click", function () { FFMS.photoDiagnose.open(); });
    window.viewReportPhoto = function (reportId, photoId) { FFMS.photoDiagnose.view(photoId, reportId); };
    window.refreshPestReports = function () { loadReports(); };

    document.getElementById("reportForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id       = val("reportId");
        var host     = val("reportHost");
        var fieldId  = host === "plant" ? val("reportFieldId") : "";
        var animalId = host === "animal" ? val("reportAnimalId") : "";
        if (host === "plant" && !fieldId) { p.showAlert("pageAlert", "Choose the field where the plants are affected.", "error"); return; }
        if (host === "animal" && !animalId) { p.showAlert("pageAlert", "Choose the animal that is affected.", "error"); return; }
        var cost = parseFloat(val("reportCost"));
        var payload = {
            host:              host,
            type:              val("reportType"),
            name:              val("reportName").trim(),
            severity:          val("reportSeverity"),
            date:              val("reportDate"),
            control_measure:   val("reportControl").trim() || null,
            treatment_type:    val("reportTreatmentType") || null,
            treatment_details: val("reportTreatmentDetails").trim() || null,
            treatment_date:    val("reportTreatmentDate") || null,
            treatment_cost:    isNaN(cost) ? 0 : cost,
            outcome:           val("reportOutcome") || null,
            followup_date:     val("reportFollowup") || null,
            resolved:          document.getElementById("reportResolved").checked ? 1 : 0,
            record_expense:    document.getElementById("reportRecordExpense").checked && cost > 0 && !val("reportFinanceTxn"),
            field_id:          fieldId ? parseInt(fieldId, 10) : null,
            animal_id:         animalId ? parseInt(animalId, 10) : null
        };
        var stockItem = val("reportItem");
        if (stockItem && !document.getElementById("reportItem").disabled) { payload.item_id = parseInt(stockItem, 10); payload.quantity_used = parseFloat(val("reportQtyUsed")); }
        var photoToLink = !id ? pendingPhoto : null;
        var req = id ? FFMS.api.put("/pest-disease-reports/" + id, payload) : FFMS.api.post("/pest-disease-reports", payload);
        req.then(function (saved) {
            if (photoToLink && saved && saved.id) {
                FFMS.api.post("/vision/photos/" + photoToLink + "/link", { report_id: saved.id }).then(loadReports).catch(function () {});
                pendingPhoto = null;
            }
            p.closeModal("reportModal");
            p.showAlert("pageAlert", "Report saved.", "success");
            loadReports();
            if (document.getElementById("tab-trends").style.display !== "none") loadInsights();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteReport = function (id) {
        p.confirmDelete("this report", function () {
            FFMS.api.delete("/pest-disease-reports/" + id).then(function () {
                p.showAlert("pageAlert", "Report deleted.", "success"); loadReports();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    // ── Trends & Costs ───────────────────────────────────────────────────────
    function loadInsights() {
        var qs = "?months=" + encodeURIComponent(val("trendMonths"));
        var th = val("trendHost");
        if (th) qs += "&host=" + encodeURIComponent(th);
        // Fields only mean something for crop pests
        document.getElementById("trendFieldWrap").hidden = th === "animal";
        if (th !== "animal" && val("trendField")) qs += "&field_id=" + encodeURIComponent(val("trendField"));
        FFMS.api.get("/pest-disease-reports/insights" + qs).then(renderInsights).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
        });
    }

    function renderInsights(d) {
        // Takeaways
        var box = document.getElementById("insightList");
        box.innerHTML = (d.insights || []).map(function (n) {
            return "<div class='insight " + esc(n.level) + "'>" + esc(n.text) + "</div>";
        }).join("");

        renderTrendChart(d.trend || []);
        renderSpend(d.spend || {});
        renderPredictions(d);
        renderSavings(d.savings || []);

        var top = d.top_pests || [];
        document.getElementById("topPestsBody").innerHTML = top.length ? top.map(function (t) {
            return "<tr><td><strong>" + esc(t.name) + "</strong></td><td><span class='badge badge-blue'>" + esc(t.type) + "</span></td><td>" +
                   t.reports + "</td><td>" + p.fmtDate(t.last_seen) + "</td><td>" + (t.spend > 0 ? p.fmtCurrency(t.spend) : "—") + "</td></tr>";
        }).join("") : "<tr><td colspan='5' class='state-empty'>No reports in this period.</td></tr>";
    }

    function renderTrendChart(trend) {
        var host = document.getElementById("trendChart");
        var max = 0;
        trend.forEach(function (m) { max = Math.max(max, m.low + m.medium + m.high); });
        if (!max) { host.innerHTML = "<div class='state-empty'>No outbreaks recorded in this period.</div>"; return; }

        var W = 560, H = 230, padL = 30, padR = 8, padT = 10, padB = 28;
        var plotW = W - padL - padR, plotH = H - padT - padB;
        var niceMax = Math.max(2, max);
        var step = niceMax <= 6 ? 1 : Math.ceil(niceMax / 5);
        niceMax = Math.ceil(niceMax / step) * step;
        var slot = plotW / trend.length;
        var barW = Math.min(38, slot * 0.62);
        var svg = "<svg viewBox='0 0 " + W + " " + H + "' role='img' aria-label='Outbreaks per month by severity' preserveAspectRatio='xMidYMid meet'>";

        for (var v = 0; v <= niceMax; v += step) {
            var y = padT + plotH - (v / niceMax) * plotH;
            svg += "<line x1='" + padL + "' x2='" + (W - padR) + "' y1='" + y + "' y2='" + y + "' stroke='#e3ebe3' stroke-width='1'/>" +
                   "<text x='" + (padL - 6) + "' y='" + (y + 4) + "' text-anchor='end' font-size='11' fill='#6b7c6b'>" + v + "</text>";
        }
        trend.forEach(function (m, i) {
            var x = padL + i * slot + (slot - barW) / 2;
            var yCursor = padT + plotH;
            [["low", "#8bc34a"], ["medium", "#f2b84b"], ["high", "#d9534f"]].forEach(function (s) {
                var n = m[s[0]];
                if (!n) return;
                var h = (n / niceMax) * plotH;
                yCursor -= h;
                svg += "<rect x='" + x + "' y='" + yCursor + "' width='" + barW + "' height='" + h + "' fill='" + s[1] + "' stroke='#fff' stroke-width='1'><title>" +
                       esc(m.month) + " — " + s[0] + ": " + n + "</title></rect>";
            });
            svg += "<text x='" + (x + barW / 2) + "' y='" + (H - 9) + "' text-anchor='middle' font-size='11' fill='#4d5b4d'>" + esc(m.label) + "</text>";
        });
        host.innerHTML = svg + "</svg>";
    }

    function renderSpend(spend) {
        var host = document.getElementById("spendChart");
        var byType = spend.by_type || {};
        var keys = Object.keys(byType).filter(function (k) { return byType[k].total > 0; });
        if (!keys.length) {
            host.innerHTML = "<div class='state-empty'>No treatment costs recorded in this period.</div>";
            document.getElementById("spendNote").textContent = "";
            return;
        }
        var max = 0;
        keys.forEach(function (k) { max = Math.max(max, byType[k].total); });
        host.innerHTML = keys.sort(function (a, b) { return byType[b].total - byType[a].total; }).map(function (k) {
            var t = byType[k];
            return "<div class='hbar'><div class='hbar-label'>" + esc(TREATMENT_LABEL[k] || k) + "</div>" +
                   "<div class='hbar-track'><div class='hbar-fill' style='width:" + Math.max(3, Math.round(100 * t.total / max)) + "%'></div></div>" +
                   "<div class='hbar-val'>" + p.fmtCurrency(t.total) + "</div></div>";
        }).join("");
        var note = "Total " + p.fmtCurrency(spend.total);
        if (spend.previous_total > 0) note += " · previous period " + p.fmtCurrency(spend.previous_total);
        document.getElementById("spendNote").textContent = note;
    }

    function renderPredictions(d) {
        var host = document.getElementById("predictionList");
        var list = d.predictions || [];
        if (!list.length) {
            host.innerHTML = "<div class='state-empty'>Not enough history yet. A pest needs to be logged at least twice before we can spot a pattern.</div>";
            document.getElementById("predictionNote").textContent = "";
            return;
        }
        host.innerHTML = list.map(function (pr) {
            var soon = pr.days_until <= 30;
            return "<div class='pred" + (soon ? " soon" : "") + "'>" +
                "<div class='pred-name'><strong>" + esc(pr.name) + "</strong><span class='conf conf-" + esc(pr.confidence) + "'>" + esc(pr.confidence) + " confidence</span></div>" +
                "<div class='pred-when'>Expected " + p.fmtDate(pr.expected_next) + " (" + daysLabel(pr.days_until) + ")</div>" +
                "<div class='pred-why'>" + (pr.basis === "seasonal" && pr.peak_month ? "Usually peaks in " + esc(pr.peak_month) : "Comes back about every " + pr.avg_interval_days + " days") +
                " · seen " + pr.occurrences + " times · last " + p.fmtDate(pr.last_seen) + "</div></div>";
        }).join("");
        document.getElementById("predictionNote").textContent = d.note || "";
    }

    function renderSavings(list) {
        var host = document.getElementById("savingsList");
        if (!list.length) {
            host.innerHTML = "<div class='state-empty'>Log treatment costs and outcomes (did it work?) and we will show where a cheaper option has worked for you.</div>";
            return;
        }
        host.innerHTML = list.map(function (s) {
            return "<div class='saving'><strong>" + esc(s.name) + "</strong>" +
                "<div>" + esc(TREATMENT_LABEL[s.alternative] || s.alternative) + " control averaged " + p.fmtCurrency(s.alternative_avg) +
                " vs " + p.fmtCurrency(s.chemical_avg) + " for chemical, and worked in " + s.effective_rate + "% of rated cases.</div>" +
                "<div class='saving-amt'>Saves about " + p.fmtCurrency(s.saving_each) + " per treatment</div></div>";
        }).join("");
    }

    ["trendHost", "trendMonths", "trendField"].forEach(function (id) { document.getElementById(id).addEventListener("change", loadInsights); });
    ["pestHost", "pestType", "pestSeverity"].forEach(function (id) { document.getElementById(id).addEventListener("change", loadReports); });
    document.getElementById("unresolvedOnly").addEventListener("change", function () {
        renderReports(this.checked ? allReports.filter(function (r) { return !parseInt(r.resolved); }) : allReports);
    });

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFieldsDropdowns();
    loadStockItems();
    loadAnimalsDropdown();
    applyHost();
    loadKnowledge();
    loadReports();
})();
