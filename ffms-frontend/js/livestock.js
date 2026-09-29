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
                "<tr><td colspan='9' class='state-empty'>Failed to load.</td></tr>";
        });
    }

    function updateSummary(animals) {
        var alive = 0, sold = 0;
        animals.forEach(function (a) {
            if (a.status === "alive") alive++;
            if (a.status === "sold")  sold++;
        });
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

    function renderAnimals(animals) {
        var body = document.getElementById("animalsBody");
        if (!animals.length) {
            body.innerHTML = "<tr><td colspan='9' class='state-empty'>No animals found.</td></tr>";
            return;
        }
        var canEdit = p.can("animals", "update");
        body.innerHTML = animals.map(function (a) {
            var actions = "<td class='actions'><button class='btn-secondary' onclick='openHealth(" + a.id + ")'>Health</button>";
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
        document.getElementById("animalStatusSel").value   = a.status;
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
        document.getElementById("animalSex").value       = "female";
        document.getElementById("animalStatusSel").value = "alive";
    }

    ["animalSearch","animalSpecies","animalStatus"].forEach(function (id) {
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
    function renderHealth(a) {
        var today = new Date().toISOString().split("T")[0];
        document.getElementById("vacList").innerHTML = miniTable(["Vaccine / treatment", "Given", "Next due"], (a.vaccinations || []).map(function (v) {
            var due = v.next_due_date ? (v.next_due_date < today ? "<span class='text-overdue'>" + p.fmtDate(v.next_due_date) + " (overdue)</span>" : p.fmtDate(v.next_due_date)) : "—";
            return [p.escHtml(v.vaccine_name), p.fmtDate(v.date), due];
        }), "No vaccinations recorded.");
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
        document.getElementById("healthModalTitle").textContent = "Health & growth — " + (a.tag_number || "animal #" + id) + (a.species ? " (" + a.species + ")" : "");
        var t = new Date().toISOString().split("T")[0];
        ["vacDate", "wtDate", "brDate"].forEach(function (i) { document.getElementById(i).value = t; });
        ["vacName", "vacNext", "wtKg"].forEach(function (i) { document.getElementById(i).value = ""; });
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
    bindHealth("vacForm", "/vaccinations", function () {
        return { vaccine_name: document.getElementById("vacName").value.trim(), date: document.getElementById("vacDate").value, next_due_date: document.getElementById("vacNext").value || null };
    });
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
