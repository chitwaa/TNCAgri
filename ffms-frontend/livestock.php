<?php include 'includes/layout.php'; layoutHead('Livestock'); layoutSidebar('livestock.php'); layoutTopbar('Livestock Management'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Total Animals</div><div class="s-value" id="sumTotal">—</div></div>
    <div class="summary-card"><div class="s-label">Alive</div><div class="s-value" id="sumAlive">—</div></div>
    <div class="summary-card"><div class="s-label">Sold</div><div class="s-value" id="sumSold">—</div></div>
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
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr>
            <th>Tag</th><th>Species</th><th>Breed</th><th>Sex</th><th>DOB</th>
            <th>Farm</th><th>Latest Weight</th><th>Status</th><th>Actions</th>
        </tr></thead>
        <tbody id="animalsBody"><tr><td colspan="9" class="state-loading">Loading animals…</td></tr></tbody>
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

<!-- Animal health & growth: vaccinations, weight, breeding -->
<div class="modal-overlay" id="healthModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="healthModalTitle">Health &amp; growth</h3><button class="modal-close" data-close="healthModal">&times;</button></div>

        <h4 class="form-section" style="margin-top:0;border-top:none;padding-top:0;">Vaccinations</h4>
        <div id="vacList"></div>
        <form id="vacForm" class="sub-form" data-can="animal_vaccinations:create">
            <div class="form-row-2">
                <div class="form-group"><label>Vaccine / treatment *</label><input type="text" id="vacName" required placeholder="e.g. Anthrax, Newcastle, deworming"></div>
                <div class="form-group"><label>Date given *</label><input type="date" id="vacDate" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Next due <span class="hint-inline">(triggers an alert)</span></label><input type="date" id="vacNext"></div>
                <div class="form-group" style="align-self:end;"><button type="submit" class="btn-primary" style="width:100%;">Add record</button></div>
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
