<?php include 'includes/layout.php'; layoutHead('Livestock'); layoutSidebar('livestock.php'); layoutTopbar('Livestock Management'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Total Animals</div><div class="s-value" id="sumTotal">—</div></div>
    <div class="summary-card"><div class="s-label">Alive</div><div class="s-value" id="sumAlive">—</div></div>
    <div class="summary-card"><div class="s-label">Sold</div><div class="s-value" id="sumSold">—</div></div>
    <div class="summary-card tone-bad" id="sumNoVacCard"><div class="s-label">Alive, never vaccinated</div><div class="s-value" id="sumNoVac">—</div></div>
    <div class="summary-card" id="sumDueCard"><div class="s-label">Vaccination due (14 days)</div><div class="s-value" id="sumDue">—</div></div>
</div>


<div class="page-header" data-lead>
    <h2>Animals</h2>
    <button class="btn-primary" id="btnAddAnimal" data-can="animals:create">+ Add Animal</button>
</div>

<div class="search-bar">
    <input type="text" id="animalSearch" placeholder="Search by tag or breed…">
    <select id="animalSpecies"><option value="">All species</option></select>
    <select id="animalStatus">
        <option value="">All statuses</option>
        <option value="alive">Alive</option>
        <option value="sold">Sold</option>
        <option value="dead">Dead</option>
    </select>
    <select id="animalVacc" aria-label="Vaccinations">
        <option value="">Any vaccination record</option>
        <option value="none">No vaccinations recorded</option>
        <option value="due">Dose due or overdue</option>
    </select>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr>
            <th>Tag</th><th>Species</th><th>Breed</th><th>Sex</th><th>DOB</th>
            <th>Farm</th><th>Latest Weight</th><th>Vaccinations</th><th>Status</th><th>Actions</th>
        </tr></thead>
        <tbody id="animalsBody"><tr><td colspan="10" class="state-loading">Loading animals…</td></tr></tbody>
    </table>
</div>

<!-- Add/Edit Animal Modal -->
<div class="modal-overlay" id="animalModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="animalModalTitle">Add Animal</h3>
            <button class="modal-close" data-close="animalModal">&times;</button>
        </div>
        <form id="animalForm">
            <input type="hidden" id="animalId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label>
                    <select id="animalFarmId" required><option value="">Select farm…</option></select>
                </div>
                <div class="form-group"><label>Tag Number *</label>
                    <input type="text" id="animalTag" required>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Species *</label>
                    <input type="text" id="animalSpeciesInput" required placeholder="e.g. Cattle, Goat">
                </div>
                <div class="form-group"><label>Breed</label>
                    <input type="text" id="animalBreed">
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Date of Birth</label>
                    <input type="date" id="animalDob">
                </div>
                <div class="form-group"><label>Sex</label>
                    <select id="animalSex">
                        <option value="female">Female</option>
                        <option value="male">Male</option>
                    </select>
                </div>
            </div>
            <div class="form-group"><label>Status</label>
                <select id="animalStatusSel">
                    <option value="alive">Alive</option>
                    <option value="sold">Sold</option>
                    <option value="dead">Dead</option>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="animalModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Animal</button>
            </div>
        </form>
    </div>
</div>

<!-- Animal profile: details, vaccination history, weight, breeding -->
<div class="modal-overlay" id="healthModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="healthModalTitle">Animal profile</h3><button class="modal-close" data-close="healthModal">&times;</button></div>
        <div class="animal-facts" id="animalFacts"></div>

        <h4 class="form-section" style="margin-top:12px;">Vaccination history</h4>
        <div id="vacSummary" class="vac-summary"></div>
        <div id="vacList"></div>
        <form id="vacForm" class="sub-form" data-can="animal_vaccinations:create">
            <input type="hidden" id="vacId">
            <h4 class="form-section" style="margin-top:6px;" id="vacFormTitle">Record a vaccination</h4>
            <div class="form-row-2">
                <div class="form-group"><label for="vacName">Vaccine / treatment *</label><input type="text" id="vacName" required maxlength="150" list="vacNames" autocomplete="off" placeholder="e.g. FMD vaccine, Albendazole"><datalist id="vacNames"></datalist></div>
                <div class="form-group"><label for="vacDisease">Protects against</label><input type="text" id="vacDisease" maxlength="150" list="vacDiseases" autocomplete="off" placeholder="e.g. Foot and mouth disease"><datalist id="vacDiseases"></datalist></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label for="vacDate">Date given *</label><input type="date" id="vacDate" required></div>
                <div class="form-group"><label for="vacDose">Dose</label><input type="text" id="vacDose" maxlength="80" placeholder="e.g. 2 ml under the skin"></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label for="vacNext">Next dose due <span class="hint-inline">(triggers an alert)</span></label><input type="date" id="vacNext"></div>
                <div class="form-group"><label for="vacNotes">Notes</label><input type="text" id="vacNotes" maxlength="255" placeholder="Batch number, who gave it, reaction"></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" id="vacCancelEdit" hidden>Cancel edit</button>
                <button type="submit" class="btn-primary" id="vacSubmit">Add record</button>
            </div>
        </form>

        <h4 class="form-section">Weight &amp; growth</h4>
        <div id="wtList"></div>
        <form id="wtForm" class="sub-form" data-can="animal_weights:create">
            <div class="form-row-2">
                <div class="form-group"><label>Date *</label><input type="date" id="wtDate" required></div>
                <div class="form-group"><label>Weight (kg) *</label><input type="number" step="0.1" min="0" id="wtKg" required></div>
            </div>
            <button type="submit" class="btn-primary">Add weight</button>
        </form>

        <h4 class="form-section">Breeding</h4>
        <div id="brList"></div>
        <form id="brForm" class="sub-form" data-can="animal_breeding:create">
            <div class="form-row-2">
                <div class="form-group"><label>Date *</label><input type="date" id="brDate" required></div>
                <div class="form-group"><label>Method</label>
                    <select id="brType"><option>Natural</option><option>Artificial insemination</option></select>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Outcome</label>
                    <select id="brOutcome"><option>Pending</option><option>Pregnant</option><option>Calved / born</option><option>Unsuccessful</option></select>
                </div>
                <div class="form-group" style="align-self:end;"><button type="submit" class="btn-primary" style="width:100%;">Add breeding record</button></div>
            </div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/livestock.js']); ?>
