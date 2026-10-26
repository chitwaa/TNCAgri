/**
 * FFMS Livestock Page — API: /animals, /animals/{id}
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allAnimals = [];
    var animalStore = {};

    function loadFarmsDropdown() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("animalFarmId", farms || [], "id", "name", "Select farm…");
        }).catch(function (err) {
            console.error("Failed to load farms:", err);
        });
    }

    // Load farms on page load and initialize animals
    loadFarmsDropdown();
    loadAnimals();

    function loadAnimals() {
        var parts = [];
        var search  = document.getElementById("animalSearch").value.trim();
        var species = document.getElementById("animalSpecies").value;
        var status  = document.getElementById("animalStatus").value;
        var farmId  = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        if (search)  parts.push("search="  + encodeURIComponent(search));
        if (species) parts.push("species=" + encodeURIComponent(species));
        if (status)  parts.push("status="  + encodeURIComponent(status));
        if (farmId)  parts.push("farm_id=" + encodeURIComponent(farmId));
        var vacc = document.getElementById("animalVacc").value;
        if (vacc)    parts.push("vaccinated=" + encodeURIComponent(vacc));
        var qs = parts.length ? "?" + parts.join("&") : "";

        FFMS.api.get("/animals" + qs).then(function (animals) {
            allAnimals  = animals || [];
            animalStore = {};
            allAnimals.forEach(function (a) { animalStore[a.id] = a; });
            updateSummary(allAnimals);
            populateSpeciesFilter(allAnimals);
            renderAnimals(allAnimals);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("animalsBody").innerHTML =
                "<tr><td colspan='10' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function updateSummary(animals) {
        var alive = 0, sold = 0, noVac = 0, due = 0, soon = isoDate(14);
        animals.forEach(function (a) {
            if (a.status === "alive") alive++;
            if (a.status === "sold")  sold++;
            if (a.status === "alive" && !parseInt(a.vaccination_count, 10)) noVac++;
            if (a.next_vaccination_due && a.next_vaccination_due <= soon) due++;
        });
        document.getElementById("sumNoVac").textContent = noVac;
        document.getElementById("sumNoVacCard").classList.toggle("tone-bad", noVac > 0);
        document.getElementById("sumDue").textContent = due;
        document.getElementById("sumDueCard").classList.toggle("tone-warn", due > 0);
        document.getElementById("sumTotal").textContent = animals.length;
        document.getElementById("sumAlive").textContent = alive;
        document.getElementById("sumSold").textContent  = sold;
    }

    function populateSpeciesFilter(animals) {
        var seen = {}, sel = document.getElementById("animalSpecies"), cur = sel.value;
        sel.innerHTML = "<option value=''>All species</option>";
        animals.forEach(function (a) {
            if (!seen[a.species]) {
                seen[a.species] = true;
                var opt = document.createElement("option");
                opt.value = a.species; opt.textContent = a.species;
                sel.appendChild(opt);
            }
        });
        sel.value = cur;
    }

    function isoDate(plusDays) { var d = new Date(); d.setDate(d.getDate() + (plusDays || 0)); return d.toISOString().split("T")[0]; }
    function daysFrom(date) { return Math.round((new Date(date + "T00:00:00") - new Date(isoDate(0) + "T00:00:00")) / 86400000); }
    function whenLabel(days) { return days < 0 ? Math.abs(days) + " day" + (days === -1 ? "" : "s") + " overdue" : (days === 0 ? "due today" : "in " + days + " day" + (days === 1 ? "" : "s")); }

    /** The list's vaccination column: animals with no record stand out; otherwise how many, and what is due next. */
    function vaccCell(a) {
        var n = parseInt(a.vaccination_count, 10) || 0;
        if (!n) return "<span class='badge badge-red'>None recorded</span>";
        var html = n + " dose" + (n === 1 ? "" : "s") + "<div class='cell-sub'>last " + p.fmtDate(a.last_vaccination_date) + "</div>";
        if (a.next_vaccination_due) {
            var d = daysFrom(a.next_vaccination_due);
            html += "<div class='cell-sub" + (d < 0 ? " text-overdue" : "") + "'>next " + p.fmtDate(a.next_vaccination_due) + (d <= 14 ? " (" + whenLabel(d) + ")" : "") + "</div>";
        }
        return html;
    }

    function renderAnimals(animals) {
        var body = document.getElementById("animalsBody");
        if (!animals.length) {
            body.innerHTML = "<tr><td colspan='10' class='state-empty'>No animals found.</td></tr>";
            return;
        }
        var canEdit = p.can("animals", "update");
        body.innerHTML = animals.map(function (a) {
            var actions = "<td class='actions'><button class='btn-secondary' onclick='openHealth(" + a.id + ")'>Profile</button>";
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editAnimal(" + a.id + ")'>Edit</button>";
                if (p.can("animals", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteAnimal(" + a.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + p.escHtml(a.tag_number) + "</strong></td>" +
                "<td>" + p.escHtml(a.species) + "</td>" +
                "<td>" + p.escHtml(a.breed || "—") + "</td>" +
                "<td>" + p.escHtml(a.sex || "—") + "</td>" +
                "<td>" + p.fmtDate(a.dob) + "</td>" +
                "<td>" + p.escHtml(a.farm_name || "—") + "</td>" +
                "<td>" + (a.latest_weight_kg ? parseFloat(a.latest_weight_kg).toFixed(1) + " kg" : "—") + "</td>" +
                "<td>" + vaccCell(a) + "</td>" +
                "<td>" + p.statusBadge(a.status) + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddAnimal").addEventListener("click", function () {
        clearForm();
        loadFarmsDropdown();
        document.getElementById("animalModalTitle").textContent = "Add Animal";
        p.openModal("animalModal");
    });

    window.editAnimal = function (id) {
        var a = animalStore[id]; if (!a) return;
        document.getElementById("animalId").value          = a.id;
        document.getElementById("animalFarmId").value      = a.farm_id;
        document.getElementById("animalTag").value         = a.tag_number;
        document.getElementById("animalSpeciesInput").value= a.species;
        document.getElementById("animalBreed").value       = a.breed || "";
        document.getElementById("animalDob").value         = a.dob || "";
        document.getElementById("animalSex").value         = a.sex || "female";

        // If the animal is sold or dead, add that option temporarily so existing
        // records are not silently changed on save. New animals are always alive.
        var sel = document.getElementById("animalStatusSel");
        sel.innerHTML = "<option value='alive'>Alive</option>";
        if (a.status === "sold") sel.innerHTML += "<option value='sold'>Sold</option>";
        if (a.status === "dead") sel.innerHTML += "<option value='dead'>Dead</option>";
        sel.value = a.status;

        document.getElementById("animalModalTitle").textContent = "Edit Animal";
        p.openModal("animalModal");
    };

    document.getElementById("animalForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("animalId").value;
        var payload = {
            farm_id:    parseInt(document.getElementById("animalFarmId").value),
            tag_number: document.getElementById("animalTag").value.trim(),
            species:    document.getElementById("animalSpeciesInput").value.trim(),
            breed:      document.getElementById("animalBreed").value.trim() || null,
            dob:        document.getElementById("animalDob").value || null,
            sex:        document.getElementById("animalSex").value,
            status:     document.getElementById("animalStatusSel").value
        };
        var req = id ? FFMS.api.put("/animals/" + id, payload) : FFMS.api.post("/animals", payload);
        req.then(function () {
            p.closeModal("animalModal");
            p.showAlert("pageAlert", "Animal saved.", "success");
            loadAnimals();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteAnimal = function (id) {
        p.confirmDelete("this animal record", function () {
            FFMS.api.delete("/animals/" + id).then(function () {
                p.showAlert("pageAlert", "Animal deleted.", "success"); loadAnimals();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearForm() {
        ["animalId","animalFarmId","animalTag","animalSpeciesInput","animalBreed","animalDob"]
            .forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("animalSex").value = "female";
        // Reset status dropdown to alive-only (sold/dead may have been added by editAnimal)
        var sel = document.getElementById("animalStatusSel");
        sel.innerHTML = "<option value='alive'>Alive</option>";
        sel.value = "alive";
    }

    ["animalSearch","animalSpecies","animalStatus","animalVacc"].forEach(function (id) {
        document.getElementById(id).addEventListener("change", loadAnimals);
    });
    document.getElementById("animalSearch").addEventListener("input", loadAnimals);

    // ── Health & growth: vaccinations, weights, breeding ──────────────────────
    var healthId = null;
    function miniTable(head, rows, empty) {
        if (!rows.length) return "<p class='state-empty'>" + empty + "</p>";
        return "<div class='table-wrap' style='box-shadow:none;'><table class='data-table'><thead><tr>" + head.map(function (h) { return "<th>" + h + "</th>"; }).join("") +
            "</tr></thead><tbody>" + rows.map(function (r) { return "<tr>" + r.map(function (c) { return "<td>" + c + "</td>"; }).join("") + "</tr>"; }).join("") + "</tbody></table></div>";
    }
    var vacStore = {}, profile = null;
    function renderHealth(a) {
        profile = a;
        var esc = p.escHtml;
        var age = a.dob ? Math.floor((new Date() - new Date(a.dob + "T00:00:00")) / (365.25 * 86400000) * 12) : null;
        document.getElementById("animalFacts").innerHTML = [
            ["Tag", "<strong>" + esc(a.tag_number) + "</strong>"], ["Species", esc(a.species || "—") + (a.breed ? " · " + esc(a.breed) : "")],
            ["Sex", esc(a.sex || "—")], ["Born", a.dob ? p.fmtDate(a.dob) + (age != null ? " (" + (age >= 24 ? Math.floor(age / 12) + " years" : age + " month" + (age === 1 ? "" : "s")) + ")" : "") : "—"],
            ["Farm", esc(a.farm_name || "—")], ["Status", p.statusBadge(a.status)]
        ].map(function (f) { return "<div><span>" + f[0] + "</span>" + f[1] + "</div>"; }).join("");

        // Vaccination history, in the order the doses were given
        var vs = a.vaccinations || [], sched = a.vaccination_schedule || [];
        vacStore = {}; vs.forEach(function (v) { vacStore[v.id] = v; });
        var sum = document.getElementById("vacSummary");
        if (!vs.length) {
            sum.innerHTML = "<span class='badge badge-red'>No vaccinations recorded</span> " + esc(a.tag_number) + " has no vaccination on record yet.";
        } else {
            var next = sched[0];
            sum.innerHTML = "<strong>" + vs.length + "</strong> dose" + (vs.length === 1 ? "" : "s") + " recorded, from " + p.fmtDate(vs[0].date) + " to " + p.fmtDate(vs[vs.length - 1].date) + ". " +
                (a.status !== "alive" ? "No further doses: the animal is " + esc(a.status) + "." :
                 next ? "Next: <strong>" + esc(next.vaccine_name) + "</strong> on " + p.fmtDate(next.next_due_date) + " <span class='badge " + (next.days < 0 ? "badge-red" : (next.days <= 14 ? "badge-yellow" : "badge-green")) + "'>" + whenLabel(next.days) + "</span>" +
                        (sched.length > 1 ? " · " + (sched.length - 1) + " more scheduled" : "") : "No next dose scheduled.");
        }
        var canEdit = p.can("animal_vaccinations", "update"), canDel = p.can("animal_vaccinations", "delete");
        document.getElementById("vacList").innerHTML = vs.length ? miniTable(["Date given", "Vaccine / treatment", "Dose", "Next dose", "Notes", "Recorded by", ""], vs.map(function (v) {
            var next = "—";
            if (v.next_due_date) {
                var d = daysFrom(v.next_due_date);
                next = v.is_current && a.status === "alive"
                    ? "<span class='" + (d < 0 ? "text-overdue" : "") + "'>" + p.fmtDate(v.next_due_date) + "</span><div class='cell-sub'>" + whenLabel(d) + "</div>"
                    : "<span class='cell-sub' title='A later dose of this vaccine was recorded'>" + p.fmtDate(v.next_due_date) + " · done</span>";
            }
            var who = esc(v.created_by_name || "—") + (v.updated_by_name ? "<div class='cell-sub'>corrected by " + esc(v.updated_by_name) + "</div>" : "");
            var btns = (canEdit ? "<button type='button' class='btn-edit btn-sm' data-vac-edit='" + v.id + "'>Edit</button>" : "") +
                       (canDel ? "<button type='button' class='btn-danger btn-sm' data-vac-del='" + v.id + "'>Delete</button>" : "");
            return [p.fmtDate(v.date), "<strong>" + esc(v.vaccine_name) + "</strong>" + (v.target_disease ? "<div class='cell-sub'>against " + esc(v.target_disease) + "</div>" : ""), esc(v.dose || "—"), next, esc(v.notes || "—"), who, btns];
        }), "") : "<p class='state-empty'>No vaccinations recorded for this animal.</p>";

        // Suggestions: vaccines already used on this animal, and animal diseases from the pest and disease guide
        document.getElementById("vacNames").innerHTML = vs.map(function (v) { return v.vaccine_name; }).filter(function (n, i, arr) { return arr.indexOf(n) === i; })
            .map(function (n) { return "<option value=\"" + esc(n) + "\">"; }).join("");
        var ws = a.weights || [];
        document.getElementById("wtList").innerHTML = miniTable(["Date", "Weight (kg)", "Change"], ws.slice().reverse().map(function (w, i, arr) {
            var prev = arr[i + 1];
            var d = prev ? (parseFloat(w.weight_kg) - parseFloat(prev.weight_kg)) : null;
            return [p.fmtDate(w.date), parseFloat(w.weight_kg).toFixed(1), d == null ? "—" : (d >= 0 ? "+" : "") + d.toFixed(1) + " kg"];
        }), "No weights recorded.");
        document.getElementById("brList").innerHTML = miniTable(["Date", "Method", "Outcome"], (a.breeding || []).map(function (b) {
            return [p.fmtDate(b.date), p.escHtml(b.type || "—"), p.escHtml(b.outcome || "—")];
        }), "No breeding records.");
    }
    function reloadHealth() {
        return FFMS.api.get("/animals/" + healthId).then(function (a) { renderHealth(a); loadAnimals(); });
    }
    window.openHealth = function (id) {
        healthId = id;
        var a = animalStore && animalStore[id] || {};
        document.getElementById("healthModalTitle").textContent = "Profile — " + (a.tag_number || "animal #" + id) + (a.species ? " (" + a.species + ")" : "");
        var t = new Date().toISOString().split("T")[0];
        ["vacDate", "wtDate", "brDate"].forEach(function (i) { document.getElementById(i).value = t; });
        ["wtKg"].forEach(function (i) { document.getElementById(i).value = ""; });
        resetVacForm();
        loadDiseases();
        p.openModal("healthModal");
        reloadHealth().catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };
    function bindHealth(formId, path, payloadFn) {
        document.getElementById(formId).addEventListener("submit", function (e) {
            e.preventDefault();
            FFMS.api.post("/animals/" + healthId + path, payloadFn()).then(function () {
                e.target.reset();
                var t = new Date().toISOString().split("T")[0];
                ["vacDate", "wtDate", "brDate"].forEach(function (i) { document.getElementById(i).value = t; });
                return reloadHealth();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    }
    // ── Vaccination records: add one, or correct one (the form switches to "Save changes") ──
    var VAC_FIELDS = { vacName: "vaccine_name", vacDisease: "target_disease", vacDate: "date", vacDose: "dose", vacNext: "next_due_date", vacNotes: "notes" };
    function resetVacForm() {
        document.getElementById("vacId").value = "";
        Object.keys(VAC_FIELDS).forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("vacDate").value = isoDate(0);
        document.getElementById("vacDate").max = isoDate(0);
        document.getElementById("vacFormTitle").textContent = "Record a vaccination";
        document.getElementById("vacSubmit").textContent = "Add record";
        document.getElementById("vacCancelEdit").hidden = true;
    }
    function editVac(id) {
        var v = vacStore[id]; if (!v) return;
        document.getElementById("vacId").value = v.id;
        Object.keys(VAC_FIELDS).forEach(function (i) { document.getElementById(i).value = v[VAC_FIELDS[i]] || ""; });
        document.getElementById("vacFormTitle").textContent = "Correct the " + v.vaccine_name + " record of " + p.fmtDate(v.date);
        document.getElementById("vacSubmit").textContent = "Save changes";
        document.getElementById("vacCancelEdit").hidden = false;
        document.getElementById("vacForm").scrollIntoView({ behavior: "smooth", block: "nearest" });
        document.getElementById("vacName").focus();
    }
    document.getElementById("vacCancelEdit").addEventListener("click", resetVacForm);
    document.getElementById("vacList").addEventListener("click", function (e) {
        var b = e.target.closest("button[data-vac-edit],button[data-vac-del]");
        if (!b) return;
        if (b.hasAttribute("data-vac-edit")) { editVac(+b.getAttribute("data-vac-edit")); return; }
        var v = vacStore[+b.getAttribute("data-vac-del")];
        p.confirmDelete("the " + v.vaccine_name + " record of " + p.fmtDate(v.date), function () {
            FFMS.api.delete("/vaccinations/" + v.id).then(function () { p.showAlert("pageAlert", "Vaccination record removed.", "success"); resetVacForm(); return reloadHealth(); })
                .catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    });
    // Next dose comes after the date given
    document.getElementById("vacDate").addEventListener("change", function () { document.getElementById("vacNext").min = this.value; });
    document.getElementById("vacForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var body = {}, id = document.getElementById("vacId").value;
        Object.keys(VAC_FIELDS).forEach(function (i) { var v = document.getElementById(i).value.trim(); body[VAC_FIELDS[i]] = v === "" ? null : v; });
        var req = id ? FFMS.api.put("/vaccinations/" + id, body) : FFMS.api.post("/animals/" + healthId + "/vaccinations", body);
        req.then(function () {
            p.showAlert("pageAlert", id ? "Vaccination record corrected." : "Vaccination recorded.", "success");
            resetVacForm();
            return reloadHealth();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });
    var diseasesLoaded = false;
    function loadDiseases() {
        if (diseasesLoaded) return;
        FFMS.api.get("/pest-knowledge?host=animal").then(function (rows) {
            diseasesLoaded = true;
            document.getElementById("vacDiseases").innerHTML = (rows || []).map(function (k) { return "<option value=\"" + p.escHtml(k.name) + "\">"; }).join("");
        }).catch(function () {});
    }
    bindHealth("wtForm", "/weights", function () {
        return { date: document.getElementById("wtDate").value, weight_kg: parseFloat(document.getElementById("wtKg").value) };
    });
    bindHealth("brForm", "/breeding", function () {
        return { date: document.getElementById("brDate").value, type: document.getElementById("brType").value, outcome: document.getElementById("brOutcome").value };
    });

    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFarmsDropdown();
    loadAnimals();
})();
