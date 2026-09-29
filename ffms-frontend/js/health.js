/**
 * FFMS Animal health — treatments (with withdrawal periods), births and deaths, and mortality analysis.
 * Workers can record births and deaths as they happen; treatments and the analysis are for agronomists and management.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page, esc = p.escHtml;
    var farms = FFMS.api.getFarms() || [];

    var CAUSES = [["disease", "Disease"], ["injury", "Injury"], ["predator", "Predator"], ["old_age", "Old age"], ["birth_complication", "Birth complication"], ["poisoning", "Poisoning"], ["theft", "Theft"], ["slaughter", "Slaughter"], ["unknown", "Unknown"], ["other", "Other"]];
    function causeLabel(c) { var m = CAUSES.filter(function (x) { return x[0] === c; })[0]; return m ? m[1] : f.title(c); }

    // ── Treatments ────────────────────────────────────────────────────────────
    var treatments = {
        id: "treatments", title: "Treatments", resource: "animal_treatments", endpoint: "/animal-treatments", newLabel: "Record treatment",
        searchPlaceholder: "Search animal, condition or treatment…", empty: "No treatments recorded.",
        emptyHelp: "Record what was given and the withdrawal period, so milk or meat is not sold too early.",
        formHint: "Medicine chosen from stock is taken out of Inventory automatically.",
        filters: [{ name: "outcome", all: "All outcomes", options: [["ongoing", "Ongoing"], ["recovered", "Recovered"], ["chronic", "Chronic"], ["died", "Died"], ["culled", "Culled"]] }],
        summary: function (rows) {
            var t = S.today(), on = rows.filter(function (r) { return r.outcome === "ongoing"; }), wd = rows.filter(function (r) { return Number(r.in_withdrawal) === 1; }), fu = rows.filter(function (r) { return r.outcome === "ongoing" && r.follow_up_date && r.follow_up_date <= t; });
            return [{ label: "Being treated", value: on.length }, { label: "In withdrawal (do not sell)", value: wd.length, tone: wd.length ? "bad" : "good" }, { label: "Follow-ups due", value: fu.length, tone: fu.length ? "warn" : "good" }];
        },
        columns: [
            { label: "Started", render: function (r) { return f.date(r.start_date); } },
            { label: "Animal", render: function (r) { return r.tag_number ? f.sub("Animal " + r.tag_number, r.species_label) : f.sub(r.species_label || "Group", "Whole group"); } },
            { label: "Condition", render: function (r) { return f.sub(r.condition_name, [r.treatment, r.dose].filter(Boolean).join(" · ")); } },
            { label: "Withdrawal", render: function (r) { return Number(r.withdrawal_days) > 0 ? (Number(r.in_withdrawal) === 1 ? "<span class='badge badge-red'>Until " + f.date(r.withdrawal_until) + "</span>" : "<span class='badge badge-green'>Clear</span>") + "<div class='cell-sub'>" + r.withdrawal_days + " days</div>" : "<span class='cell-sub'>None</span>"; } },
            { label: "Follow-up", render: function (r) { return r.follow_up_date ? f.date(r.follow_up_date) : "<span class='cell-sub'>—</span>"; } },
            { label: "Outcome", render: function (r) { return f.badge(r.outcome); } }
        ],
        fields: [
            { name: "animal_id", label: "Animal", type: "select", source: src.liveAnimals, empty: "A group (name it below)", wide: true },
            { name: "species", label: "Or the group treated", type: "text", placeholder: "e.g. Goats", hint: "Only if no single animal is chosen." },
            { name: "condition_name", label: "Condition", type: "text", required: true, placeholder: "e.g. Mastitis, East Coast fever" },
            { name: "symptoms", label: "Signs seen", type: "text", wide: true },
            { name: "treatment", label: "Treatment given", type: "text", required: true, placeholder: "e.g. Oxytetracycline LA" },
            { name: "dose", label: "Dose", type: "text", placeholder: "e.g. 10 ml, once" },
            { name: "route", label: "How given", type: "select", default: "injection", options: [["injection", "Injection"], ["oral", "By mouth"], ["topical", "On the skin"], ["dip", "Dip or spray"], ["pour_on", "Pour-on"], ["other", "Other"]] },
            { name: "start_date", label: "Started", type: "date", required: true, default: S.today },
            { name: "end_date", label: "Last dose", type: "date" },
            { name: "withdrawal_days", label: "Withdrawal period (days)", type: "number", step: "1", min: 0, default: 0, hint: "Days after the last dose before milk or meat may be sold. It is on the medicine label." },
            { name: "medicine_item_id", label: "Medicine from stock", type: "select", source: src.vetItems, empty: "Not from stock", when: function () { return p.can("inventory"); } },
            { name: "quantity_used", label: "Quantity used", type: "number", min: 0, hint: "In the unit shown for the medicine." },
            { name: "vet_name", label: "Vet", type: "text" },
            { name: "outcome", label: "Outcome", type: "select", default: "ongoing", options: [["ongoing", "Ongoing"], ["recovered", "Recovered"], ["chronic", "Chronic"], ["died", "Died (also record the death)"], ["culled", "Culled"]] },
            { name: "follow_up_date", label: "Check again on", type: "date" },
            { name: "notes", label: "Notes", type: "text", wide: true }
        ],
        actions: [{
            label: "Mark recovered", can: "animal_treatments:update", when: function (r) { return r.outcome === "ongoing"; },
            run: function (r, ctx) { FFMS.api.put("/animal-treatments/" + r.id, { outcome: "recovered" }).then(function () { ctx.toast("Marked recovered.", "success"); ctx.reload(); }).catch(function (e) { ctx.toast(e.message, "error"); }); }
        }]
    };

    // ── Births and deaths ─────────────────────────────────────────────────────
    function farmField() {
        return { name: "farm_id", label: "Farm", type: "select", required: true, options: farms.map(function (x) { return [x.id, x.name]; }), default: FFMS.api.getFarmId() || (farms[0] && farms[0].id), hint: "Only used when no animal is chosen.", when: function () { return farms.length > 1; } };
    }
    function post(ctx, body, msg) {
        return FFMS.api.post("/animal-events", body).then(function () { ctx.toast(msg, "success"); return ctx.reload(); });
    }
    var events = {
        id: "events", title: "Births & deaths", resource: "animal_events", endpoint: "/animal-events", noAdd: true,
        searchPlaceholder: "Search tag, species or notes…", empty: "No births, deaths or sales recorded.",
        emptyHelp: "Record a birth and the new animal is added to the herd. Recording a death or sale updates the animal's status.",
        deleteLabel: function (r) { return "this " + r.event_type + " record (a death or sale is undone: the animal goes back to alive)"; },
        filters: [{ name: "event_type", all: "Births, deaths and sales", options: [["birth", "Births"], ["death", "Deaths"], ["sold", "Sales"]] }, { name: "cause", all: "Any cause", options: CAUSES }],
        summary: function (rows) {
            var y = new Date().getFullYear() + "-01-01";
            var yr = rows.filter(function (r) { return r.event_date >= y; });
            var births = yr.filter(function (r) { return r.event_type === "birth"; }).reduce(function (t, r) { return t + Math.max(1, (Number(r.litter_size) || 1) - (Number(r.stillborn) || 0)); }, 0);
            return [{ label: "Born this year", value: births, tone: "good" }, { label: "Deaths this year", value: yr.filter(function (r) { return r.event_type === "death"; }).length, tone: "warn" }, { label: "Sold this year", value: yr.filter(function (r) { return r.event_type === "sold"; }).length }];
        },
        columns: [
            { label: "Date", render: function (r) { return f.date(r.event_date); } },
            { label: "Event", render: function (r) { return f.badge(r.event_type === "sold" ? "Sold" : f.title(r.event_type)); } },
            { label: "Animal", render: function (r) { return r.tag_number ? f.sub("Animal " + r.tag_number, [r.species, r.breed].filter(Boolean).join(" · ")) : "<span class='cell-sub'>—</span>"; } },
            { label: "Details", render: function (r) {
                if (r.event_type === "birth") return f.sub([r.dam_tag ? "Mother " + r.dam_tag : "", r.sire_tag ? "father " + r.sire_tag : ""].filter(Boolean).join(", ") || "Parents not recorded",
                    [r.birth_weight_kg ? f.num(r.birth_weight_kg, 1) + " kg" : "", r.litter_size > 1 ? "litter of " + r.litter_size : "", r.stillborn ? r.stillborn + " stillborn" : ""].filter(Boolean).join(" · "));
                if (r.event_type === "death") return f.sub(causeLabel(r.cause), r.details);
                return f.txt(r.details);
            } }
        ],
        fields: [
            { name: "event_date", label: "Date", type: "date", required: true },
            { name: "cause", label: "Cause (deaths)", type: "select", options: CAUSES, empty: "Not applicable" },
            { name: "birth_weight_kg", label: "Birth weight (kg)", type: "number", min: 0 },
            { name: "details", label: "Notes", type: "text", wide: true }
        ],
        tools: [
            {
                label: "Record birth", icon: "plus", can: "animal_events:create",
                run: function (rows, reload, ctx) {
                    ctx.openForm({
                        title: "Record a birth", hint: "The newborn is added to the herd. For a litter, the number born alive gets tags like TAG-1, TAG-2.",
                        fields: [
                            { name: "dam_id", label: "Mother", type: "select", source: src.cows, empty: "Not known" },
                            { name: "sire_id", label: "Father", type: "select", source: src.bulls, empty: "Not known" },
                            { name: "event_date", label: "Date born", type: "date", required: true, default: S.today },
                            { name: "new_tag", label: "Tag number for the newborn", type: "text", required: true },
                            { name: "new_sex", label: "Sex", type: "select", empty: "Not recorded", options: [["female", "Female"], ["male", "Male"]] },
                            { name: "birth_weight_kg", label: "Birth weight (kg)", type: "number", min: 0 },
                            { name: "litter_size", label: "Number born", type: "number", step: "1", min: 1, default: 1, hint: "For pigs, goats and so on." },
                            { name: "stillborn", label: "Of which stillborn", type: "number", step: "1", min: 0, default: 0 },
                            { name: "new_species", label: "Species (if no mother chosen)", type: "text", placeholder: "e.g. Goat" },
                            { name: "new_breed", label: "Breed (if no mother chosen)", type: "text" }
                        ].concat([farmField()]),
                        submitLabel: "Record birth",
                        onSubmit: function (v) { v.event_type = "birth"; return post(ctx, v, "Birth recorded. The newborn is in the herd."); }
                    });
                }
            },
            {
                label: "Record death", can: "animal_events:create",
                run: function (rows, reload, ctx) {
                    ctx.openForm({
                        title: "Record a death", hint: "The animal is marked as dead. Three deaths of one species within two weeks alerts the owner and manager.",
                        fields: [
                            { name: "animal_id", label: "Animal", type: "select", source: src.liveAnimals, required: true, wide: true },
                            { name: "event_date", label: "Date", type: "date", required: true, default: S.today },
                            { name: "cause", label: "Cause", type: "select", options: CAUSES, default: "unknown", required: true },
                            { name: "details", label: "What happened", type: "text", wide: true }
                        ],
                        submitLabel: "Record death", onSubmit: function (v) { v.event_type = "death"; return post(ctx, v, "Death recorded."); }
                    });
                }
            },
            {
                label: "Record sale", can: "animal_events:create",
                run: function (rows, reload, ctx) {
                    ctx.openForm({
                        title: "Record a sale", hint: "The animal is marked as sold. Record the money itself in Sales or Finance.",
                        fields: [
                            { name: "animal_id", label: "Animal", type: "select", source: src.liveAnimals, required: true, wide: true },
                            { name: "event_date", label: "Date", type: "date", required: true, default: S.today },
                            { name: "details", label: "Buyer / notes", type: "text", wide: true }
                        ],
                        submitLabel: "Record sale", onSubmit: function (v) { v.event_type = "sold"; return post(ctx, v, "Sale recorded."); }
                    });
                }
            }
        ]
    };

    // ── Mortality analysis ────────────────────────────────────────────────────
    function table(head, rows) {
        return "<div class='table-wrap'><table class='data-table'><thead><tr>" + head.map(function (h) { return "<th>" + h + "</th>"; }).join("") + "</tr></thead><tbody>" +
            (rows.length ? rows.map(function (r) { return "<tr>" + r.map(function (c) { return "<td>" + c + "</td>"; }).join("") + "</tr>"; }).join("") : "<tr><td class='state-empty' colspan='" + head.length + "'>Nothing recorded for this period.</td></tr>") + "</tbody></table></div>";
    }
    function mortality(pane) {
        var to = S.today(), fromD = new Date(); fromD.setFullYear(fromD.getFullYear() - 1);
        pane.innerHTML = "<p class='modal-hint'>Deaths are counted from the death records under Births &amp; deaths. The rate is deaths as a share of the animals alive now plus those that died in the period.</p>" +
            "<div class='pick-bar'><div class='form-group'><label for='mFrom'>From</label><input type='date' id='mFrom' value='" + fromD.toISOString().slice(0, 10) + "'></div><div class='form-group'><label for='mTo'>To</label><input type='date' id='mTo' value='" + to + "'></div></div><div id='mOut'></div>";
        var out = pane.querySelector("#mOut");
        function run() {
            out.innerHTML = "<div class='state-loading'>Analysing…</div>";
            FFMS.api.get("/mortality-analysis?from=" + pane.querySelector("#mFrom").value + "&to=" + pane.querySelector("#mTo").value).then(function (d) {
                var s = d.summary, html = "";
                html += "<div class='summary-row'>" +
                    "<div class='summary-card'><div class='s-label'>Deaths</div><div class='s-value'>" + s.deaths + "</div></div>" +
                    "<div class='summary-card'><div class='s-label'>Mortality rate</div><div class='s-value'>" + (s.rate_pct != null ? s.rate_pct + "%" : "—") + "</div></div>" +
                    "<div class='summary-card'><div class='s-label'>Born in the period</div><div class='s-value'>" + s.births + "</div></div>" +
                    "<div class='summary-card'><div class='s-label'>Died under 6 months</div><div class='s-value'>" + s.young_deaths + (s.pre_weaning_pct != null ? " <small style='font-size:.75rem;color:var(--muted)'>" + s.pre_weaning_pct + "% of births</small>" : "") + "</div></div>" +
                    "<div class='summary-card'><div class='s-label'>Most common cause</div><div class='s-value' style='font-size:1.15rem'>" + (s.top_cause ? esc(causeLabel(s.top_cause)) : "—") + "</div></div></div>";
                d.clusters.forEach(function (c) { html += "<div class='wx-banner warn'><strong>Cluster:</strong> " + c.count + " " + esc(c.species) + " deaths between " + f.date(c.from) + " and " + f.date(c.to) + ". Groups of deaths like this are worth a vet's attention.</div>"; });
                if (s.unrecorded_deaths > 0) html += "<div class='wx-banner info'>" + s.unrecorded_deaths + " animal" + (s.unrecorded_deaths === 1 ? " is" : "s are") + " marked dead with no death record, so they cannot be placed in time or given a cause. Recording them under Births &amp; deaths makes this analysis more complete.</div>";
                html += "<h3 class='sub-h'>By species</h3>" + table(["Species", "Alive now", "Born", "Deaths", "Rate", "Main cause"], d.by_species.map(function (r) {
                    return ["<strong>" + esc(r.species) + "</strong>", r.alive, r.births, r.deaths, r.rate_pct != null ? f.bar(r.rate_pct, r.rate_pct >= 10 ? "bad" : (r.rate_pct >= 5 ? "warn" : "")) : "—", r.top_cause ? esc(causeLabel(r.top_cause)) : "—"]; }));
                var max = Math.max.apply(null, d.by_month.map(function (m) { return m.deaths; }).concat([1]));
                html += "<div class='two-col' style='margin-top:18px'><div><h3 class='sub-h'>By cause</h3>" + table(["Cause", "Deaths", "Share"], d.by_cause.map(function (r) { return [esc(causeLabel(r.cause)), r.deaths, f.bar(r.pct)]; })) + "</div>" +
                    "<div><h3 class='sub-h'>By age at death</h3>" + table(["Age", "Deaths"], d.by_age.filter(function (r) { return r.deaths > 0; }).map(function (r) { return [esc(r.age), r.deaths]; })) + "</div></div>";
                html += "<h3 class='sub-h'>Deaths by month</h3><div class='panel-card'>" + (d.by_month.length ? "<div class='mini-bars'>" + d.by_month.map(function (m) { return "<div title='" + m.month + ": " + m.deaths + "'><span>" + m.deaths + "</span><i style='height:" + Math.max(4, Math.round(70 * m.deaths / max)) + "px'></i><span>" + m.month.slice(5) + "/" + m.month.slice(2, 4) + "</span></div>"; }).join("") + "</div>" : "<p class='panel-empty'>No deaths recorded in this period.</p>") + "</div>";
                html += "<p class='panel-note' style='margin-top:12px'>" + esc(d.note) + "</p>";
                out.innerHTML = html;
            }).catch(function (e) { out.innerHTML = "<div class='wx-banner warn'>" + esc(e.message) + "</div>"; });
        }
        pane.querySelector("#mFrom").addEventListener("change", run); pane.querySelector("#mTo").addEventListener("change", run);
        run();
    }
    var analysis = { id: "mortality", title: "Mortality analysis", resource: "mortality_analysis", custom: mortality };

    S.mount("secHost", [treatments, events, analysis]);
})();
