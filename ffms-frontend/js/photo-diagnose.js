/**
 * Photo diagnosis: photograph a sick plant or animal, get a suggested pest or disease, confirm it into a report.
 *
 *   FFMS.photoDiagnose.open()             opens the capture dialog (needs the report form's field/animal lists on the page)
 *   FFMS.photoDiagnose.view(photoId, reportId)   shows a report's photo with what the AI said
 *
 * The phone does the heavy lifting before anything is sent: the photo is shrunk to 1280 px and re-encoded (which also
 * removes location data), and a quick on-device check warns when it is blurry or too dark. The server checks it again,
 * the AI may only name problems from the pest knowledge base, and nothing is saved as a report until the person confirms.
 * Hooks used on the page: window.startReportFromPhoto(options) (see pests.js).
 */
(function () {
    "use strict";
    var p = FFMS.page, esc = p.escHtml, api = FFMS.api;
    var ico = function (n, s) { return FFMS.icon(n, s || 18); };
    var modal, S = {};          // S = state of the current attempt

    function el(id) { return document.getElementById(id); }
    function reset() { S = { file: null, photo: null, photoId: null, result: null, chosen: 0, busy: false }; }

    // ── Markup ────────────────────────────────────────────────────────────────
    function build() {
        if (modal) return;
        modal = document.createElement("div");
        modal.className = "modal-overlay"; modal.id = "photoModal";
        modal.innerHTML =
            "<div class='modal'>" +
              "<div class='modal-header'><h3>Diagnose from a photo</h3><button class='modal-close' data-close='photoModal' aria-label='Close'>&times;</button></div>" +

              "<div id='pdStepCapture'>" +
                "<p class='modal-hint'>Take a clear photo of the problem. The AI suggests what it may be from your pest knowledge base; <strong>you confirm before anything is saved</strong>.</p>" +
                "<div class='pd-target'>" +
                  "<div class='seg' role='tablist'><button type='button' class='is-active' data-pd-kind='field'>A field or crop</button><button type='button' data-pd-kind='animal'>An animal</button></div>" +
                  "<select id='pdField' aria-label='Field'></select><select id='pdAnimal' aria-label='Animal' style='display:none'></select>" +
                "</div>" +
                "<div class='pd-drop' id='pdDrop'>" +
                  "<div class='pd-drop-empty' id='pdEmpty'>" + ico("camera", 34) +
                    "<div class='pd-actions'>" +
                      "<label class='btn-primary'>" + ico("camera", 16) + " Take photo<input type='file' accept='image/*' capture='environment' id='pdCam' hidden></label>" +
                      "<label class='btn-secondary'>" + ico("image", 16) + " Choose from gallery<input type='file' accept='image/*' id='pdPick' hidden></label>" +
                    "</div>" +
                    "<ul class='pd-tips'><li>Get close: one leaf, fruit or the affected part of the animal.</li><li>Use daylight and keep it in focus.</li><li>A second attempt from a different angle often helps.</li></ul>" +
                  "</div>" +
                  "<div class='pd-preview' id='pdPreview' style='display:none'><img id='pdImg' alt='Your photo'><div class='pd-warn' id='pdQuality' style='display:none'></div></div>" +
                "</div>" +
                "<div class='form-group' id='pdNoteRow' style='display:none'><label for='pdNote'>Anything worth telling the AI? (optional)</label><input type='text' id='pdNote' maxlength='200' placeholder='e.g. started on the lower leaves after the rain'></div>" +
                "<div class='modal-actions'><button type='button' class='btn-secondary' data-close='photoModal'>Cancel</button><button type='button' class='btn-secondary' id='pdRetake' style='display:none'>Retake</button><button type='button' class='btn-primary' id='pdGo' disabled>Analyse photo</button></div>" +
              "</div>" +

              "<div id='pdStepBusy' style='display:none'><div class='pd-busy'><span class='pd-spin'></span><div><strong>Looking at your photo…</strong><div class='modal-hint'>This usually takes 5 to 10 seconds.</div></div></div></div>" +
              "<div id='pdStepResult' style='display:none'></div>" +
              "<div id='pdStepPlan' style='display:none'></div>" +
            "</div>";
        document.body.appendChild(modal);

        modal.querySelectorAll("[data-pd-kind]").forEach(function (b) {
            b.addEventListener("click", function () {
                var kind = b.getAttribute("data-pd-kind");
                modal.querySelectorAll("[data-pd-kind]").forEach(function (x) { x.classList.toggle("is-active", x === b); });
                el("pdField").style.display = kind === "field" ? "" : "none";
                el("pdAnimal").style.display = kind === "animal" ? "" : "none";
                S.kind = kind; ready();
            });
        });
        ["pdCam", "pdPick"].forEach(function (id) { el(id).addEventListener("change", function () { if (this.files && this.files[0]) chosen(this.files[0]); this.value = ""; }); });
        el("pdField").addEventListener("change", ready); el("pdAnimal").addEventListener("change", ready);
        el("pdRetake").addEventListener("click", back);
        el("pdGo").addEventListener("click", analyse);
    }

    function copyOptions(fromId, toId, emptyLabel) {
        var from = el(fromId), to = el(toId);
        to.innerHTML = "<option value=''>" + esc(emptyLabel) + "</option>";
        if (!from) return;
        Array.prototype.forEach.call(from.options, function (o) { if (o.value) { var n = document.createElement("option"); n.value = o.value; n.textContent = o.textContent; to.appendChild(n); } });
    }

    function open() {
        build(); reset(); S.kind = "field";
        modal.querySelector(".modal").classList.remove("modal-wide");
        copyOptions("reportFieldId", "pdField", "Which field?");
        copyOptions("reportAnimalId", "pdAnimal", "Which animal?");
        modal.querySelectorAll("[data-pd-kind]").forEach(function (x) { x.classList.toggle("is-active", x.getAttribute("data-pd-kind") === "field"); });
        el("pdField").style.display = ""; el("pdAnimal").style.display = "none";
        // The farm switcher already narrows the choice: preselect when there is only one field
        var opts = el("pdField").options; if (opts.length === 2) el("pdField").value = opts[1].value;
        back(); p.openModal("photoModal");
    }

    function show(step) { ["Capture", "Busy", "Result", "Plan"].forEach(function (s) { el("pdStep" + s).style.display = s === step ? "" : "none"; }); }
    function back() {
        S.file = null; S.photo = null; S.result = null;
        el("pdEmpty").style.display = ""; el("pdPreview").style.display = "none"; el("pdNoteRow").style.display = "none";
        el("pdRetake").style.display = "none"; el("pdQuality").style.display = "none"; el("pdNote").value = "";
        show("Capture"); ready();
    }
    function ready() {
        var target = S.kind === "animal" ? el("pdAnimal").value : el("pdField").value;
        el("pdGo").disabled = !(S.photo && target && !S.busy);
    }

    // ── Photo: shrink on the phone, warn about a poor shot ───────────────────
    function chosen(file) {
        shrink(file).then(function (photo) {
            S.photo = photo; S.file = file;
            el("pdImg").src = photo.dataUrl;
            el("pdEmpty").style.display = "none"; el("pdPreview").style.display = ""; el("pdNoteRow").style.display = ""; el("pdRetake").style.display = "";
            var q = el("pdQuality"), warn = photo.blurry ? "This photo looks blurry. Retake it if you can." : (photo.dark ? "This photo is quite dark. Daylight works best." : "");
            q.textContent = warn; q.style.display = warn ? "" : "none";
            ready();
        }).catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
    }

    function shrink(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file), img = new Image();
            img.onload = function () {
                var max = 1280, w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, max / Math.max(w, h));
                var c = document.createElement("canvas"); c.width = Math.max(1, Math.round(w * k)); c.height = Math.max(1, Math.round(h * k));
                c.getContext("2d").drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                var q = quality(c);
                c.toBlob(function (blob) {
                    if (!blob) return reject(new Error("The photo could not be prepared."));
                    var fr = new FileReader();
                    fr.onload = function () { resolve({ dataUrl: fr.result, bytes: blob.size, blurry: q.blurry, dark: q.dark }); };
                    fr.readAsDataURL(blob);
                }, "image/jpeg", 0.82);
            };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error("That file is not a photo this browser can read. Try another.")); };
            img.src = url;
        });
    }

    /** Cheap on-device checks: brightness, and sharpness as the variance of a Laplacian filter on a small grayscale copy. */
    function quality(src) {
        try {
            var s = 160, k = s / Math.max(src.width, src.height), w = Math.max(8, Math.round(src.width * k)), h = Math.max(8, Math.round(src.height * k));
            var c = document.createElement("canvas"); c.width = w; c.height = h; var x = c.getContext("2d"); x.drawImage(src, 0, 0, w, h);
            var d = x.getImageData(0, 0, w, h).data, g = new Float32Array(w * h), sum = 0, i, j;
            for (i = 0, j = 0; i < d.length; i += 4, j++) { g[j] = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2]; sum += g[j]; }
            var mean = sum / g.length, lap = 0, n = 0, yy, xx, v;
            for (yy = 1; yy < h - 1; yy++) for (xx = 1; xx < w - 1; xx++) {
                v = 4 * g[yy * w + xx] - g[yy * w + xx - 1] - g[yy * w + xx + 1] - g[(yy - 1) * w + xx] - g[(yy + 1) * w + xx]; lap += v * v; n++;
            }
            return { blurry: (lap / n) < 25, dark: mean < 45 };
        } catch (e) { return { blurry: false, dark: false }; }
    }

    // ── Analyse ───────────────────────────────────────────────────────────────
    function analyse() {
        var animal = S.kind === "animal", id = parseInt(animal ? el("pdAnimal").value : el("pdField").value, 10);
        if (!S.photo || !id) return;
        S.busy = true; show("Busy");
        var body = { image: S.photo.dataUrl, note: el("pdNote").value.trim() };
        body[animal ? "animal_id" : "field_id"] = id;
        S.target = { animal: animal, id: id };
        api.post("/vision/diagnose", body).then(function (d) {
            S.busy = false; S.photoId = d.photo_id; S.result = d.result; S.notice = d.notice; S.ai = d.ai; S.chosen = 0;
            renderResult();
        }).catch(function (err) { S.busy = false; back(); p.showAlert("pageAlert", err.message, "error"); });
    }

    function renderResult() {
        var r = S.result, box = el("pdStepResult"), html = "";
        html += "<div class='pd-result-head'><img src='" + esc(S.photo.dataUrl) + "' alt='Your photo'><div>";
        if (!S.ai) {
            html += "<div class='pd-note'>" + esc(S.notice || "The photo was saved but could not be analysed.") + "</div>";
        } else if (!r.plausible || !r.candidates.length) {
            html += "<div class='pd-verdict is-unsure'>No match in your pest list</div><p class='pd-obs'>" + esc(r.observation || "The AI could not tell what this is.") + "</p>" +
                (r.quality === "poor" ? "<div class='pd-warn'>The photo quality is poor. A closer, brighter, sharper photo will help.</div>" : "");
        } else {
            html += "<div class='pd-verdict'>Probably: <strong>" + esc(r.candidates[0].name) + "</strong> <span class='badge " + confClass(r.candidates[0].confidence) + "'>" + esc(r.candidates[0].confidence) + " confidence</span></div><p class='pd-obs'>" + esc(r.observation) + "</p>";
        }
        html += "</div></div>";

        if (S.ai && r.see_expert) html += "<div class='pd-alert'>" + ico("alert", 16) + " <span>This may be serious or hard to tell from a photo. Please show it to an agronomist or vet before acting.</span></div>";

        if (S.ai && r.candidates.length) {
            html += "<h4 class='pd-h'>Is it one of these?</h4><div class='pd-cands'>" + r.candidates.map(function (c, i) {
                return "<label class='pd-cand" + (i === 0 ? " is-on" : "") + "'><input type='radio' name='pdCand' value='" + i + "'" + (i === 0 ? " checked" : "") + ">" +
                    "<div><div class='pd-cand-top'><strong>" + esc(c.name) + "</strong> <span class='badge badge-blue'>" + esc(c.type) + "</span> <span class='badge " + confClass(c.confidence) + "'>" + esc(c.confidence) + "</span></div>" +
                    "<div class='pd-reason'>" + esc(c.reason) + "</div>" +
                    "<details><summary>What to look for</summary><div class='pd-look'>" + esc(c.look_for) + "</div></details></div></label>";
            }).join("") + "</div>" +
            "<div class='pd-sev'><label for='pdSev'>Looks like severity</label><select id='pdSev'><option value='low'>Low</option><option value='medium'>Medium</option><option value='high'>High</option></select></div>" +
            (r.note ? "<div class='pd-tip'>" + ico("bulb", 16) + " <span>" + esc(r.note) + "</span></div>" : "");
        }
        html += "<p class='pd-disclaimer'>An AI suggestion from a photo, not a lab result. Similar problems (nutrient shortage, herbicide or sun damage) can look the same. Compare with the plant before you decide.</p>";
        html += "<div class='modal-actions'><button type='button' class='btn-secondary' id='pdAgain'>Retake photo</button>" +
            "<button type='button' class='btn-secondary' id='pdManual'>Record by hand</button>" +
            (S.ai && r.candidates.length ? "<button type='button' class='btn-secondary' id='pdUse'>Just the report</button><button type='button' class='btn-primary' id='pdPlan'>" + ico("spark", 16) + " Make a full plan</button>" : "") + "</div>";
        box.innerHTML = html; show("Result");
        if (el("pdSev")) el("pdSev").value = r.severity || "medium";
        box.querySelectorAll("input[name=pdCand]").forEach(function (rd) {
            rd.addEventListener("change", function () { S.chosen = parseInt(rd.value, 10); box.querySelectorAll(".pd-cand").forEach(function (c) { c.classList.toggle("is-on", c.querySelector("input").checked); }); });
        });
        el("pdAgain").addEventListener("click", back);
        el("pdManual").addEventListener("click", function () { hand(null); });
        if (el("pdUse")) el("pdUse").addEventListener("click", function () { hand(r.candidates[S.chosen]); });
        if (el("pdPlan")) el("pdPlan").addEventListener("click", function () { plan(r.candidates[S.chosen]); });
    }

    // ── From the diagnosis to a full plan (services/ActionPlans.php) ──────────
    // Record it, issue the product from stock, buy what is short, book the spraying day, assign someone: prepared as one
    // plan the person can adjust and confirm in one go. Nothing is saved before they confirm.
    function plan(c) {
        var sev = (el("pdSev") && el("pdSev").value) || (S.result && S.result.severity) || "medium";
        var box = el("pdStepPlan");
        modal.querySelector(".modal").classList.add("modal-wide");
        box.innerHTML = "<div class='pd-busy'><span class='pd-spin'></span><div><strong>Working out the plan…</strong><div class='modal-hint'>Checking your stock, the knowledge base, the forecast and your team.</div></div></div>";
        show("Plan");
        api.post("/vision/plan", { photo_id: S.photoId, kb_id: c.kb_id, severity: sev }).then(function (d) {
            box.innerHTML = "<div class='pd-result-head'><img src='" + esc(S.photo.dataUrl) + "' alt='Your photo'><div><div class='pd-verdict'>Plan for <strong>" + esc(d.problem) + "</strong></div>" +
                "<p class='pd-obs'>" + esc(d.summary) + " Adjust the quantity and choose who does it, then confirm.</p></div></div>" +
                "<div id='pdPlanBody'>" + FFMS.prepared.render([{ plan_id: d.plan_id, is_plan: true, source: "photo", farm_name: null, created_at: null, cards: d.cards }]) + "</div>" +
                "<p class='pd-disclaimer'>Doses are never invented: a quantity is only suggested when this farm has used the product on a similar area before. Always follow the product label.</p>" +
                "<div class='modal-actions'><button type='button' class='btn-secondary' id='pdPlanBack'>Back</button><button type='button' class='btn-secondary' data-close='photoModal'>Close</button></div>";
            el("pdPlanBack").addEventListener("click", function () { show("Result"); });
            box.querySelector("[data-close]").addEventListener("click", function () { p.closeModal("photoModal"); });
            FFMS.prepared.mount(el("pdPlanBody"), { onChange: function () { if (typeof window.refreshPestReports === "function") window.refreshPestReports(); } });
        }).catch(function (err) {
            box.innerHTML = "<div class='pd-note'>" + esc(err.message || "The plan could not be prepared.") + "</div><div class='modal-actions'><button type='button' class='btn-secondary' id='pdPlanBack'>Back</button></div>";
            el("pdPlanBack").addEventListener("click", function () { show("Result"); });
        });
    }

    function confClass(c) { return c === "high" ? "badge-green" : (c === "medium" ? "badge-yellow" : "badge-grey"); }

    /** Hand over to the page's report form, pre-filled; the photo is linked when the report is saved. */
    function hand(c) {
        p.closeModal("photoModal");
        if (typeof window.startReportFromPhoto !== "function") return;
        var r = S.result || {};
        window.startReportFromPhoto({
            photoId: S.photoId, type: c ? c.type : "pest", name: c ? c.name : "", severity: c ? ((el("pdSev") && el("pdSev").value) || r.severity || "medium") : "medium",
            fieldId: S.target && !S.target.animal ? S.target.id : "", animalId: S.target && S.target.animal ? S.target.id : "",
            control: c ? ("Suggested from a photo (AI, " + c.confidence + " confidence): " + (c.reason || r.observation || "")).slice(0, 255) : "Photo attached."
        });
    }

    // ── Viewing a report's photo ───────────────────────────────────────────────
    var viewer;
    function view(photoId, reportId) {
        if (!viewer) {
            viewer = document.createElement("div"); viewer.className = "modal-overlay"; viewer.id = "photoViewModal";
            viewer.innerHTML = "<div class='modal modal-wide'><div class='modal-header'><h3>Report photo</h3><button class='modal-close' data-close='photoViewModal' aria-label='Close'>&times;</button></div><div id='pvBody'></div></div>";
            document.body.appendChild(viewer);
        }
        el("pvBody").innerHTML = "<p class='state-loading'>Loading photo…</p>";
        p.openModal("photoViewModal");
        Promise.all([api.blob("/vision/photos/" + photoId + "/image"), api.get("/vision/photos?report_id=" + reportId).catch(function () { return []; })]).then(function (res) {
            var a = (res[1] || []).filter(function (x) { return String(x.id) === String(photoId); })[0], an = a && a.analysis, html = "<img class='pv-img' src='" + res[0] + "' alt='Photo attached to the report'>";
            if (an) {
                html += "<p class='pd-obs'>" + esc(an.observation || "") + "</p>";
                if (an.candidates && an.candidates.length) html += "<p class='modal-hint'>AI suggestion at the time: " + an.candidates.map(function (c) { return "<strong>" + esc(c.name) + "</strong> (" + esc(c.confidence) + ")"; }).join(", ") + ". This was a suggestion; the report records what the person confirmed.</p>";
            }
            el("pvBody").innerHTML = html;
        }).catch(function (e) { el("pvBody").innerHTML = "<p class='state-empty'>" + esc(e.message) + "</p>"; });
    }

    FFMS.photoDiagnose = { open: open, view: view };
})();
