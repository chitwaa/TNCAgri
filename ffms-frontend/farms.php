<?php include 'includes/layout.php'; layoutHead('Farms & Fields'); layoutSidebar('farms.php'); layoutTopbar('Farms & Fields'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<!-- Summary row (filled by JS) -->
<div class="summary-row" id="summaryRow">
    <div class="summary-card"><div class="s-label">Total Farms</div><div class="s-value" id="totalFarms">—</div></div>
    <div class="summary-card"><div class="s-label">Total Fields</div><div class="s-value" id="totalFields">—</div></div>
    <div class="summary-card"><div class="s-label">Total Hectares</div><div class="s-value" id="totalHa">—</div></div>
</div>


<!-- Farms table -->
<div class="page-header" data-lead>
    <h2>Farms</h2>
    <button class="btn-primary" id="btnAddFarm" data-can="farms:create">+ Add Farm</button>
</div>

<div class="search-bar">
    <input type="text" id="farmSearch" placeholder="Search farms…">
</div>

<div class="table-wrap">
    <table class="data-table" id="farmsTable">
        <thead><tr>
            <th>Name</th><th>Location</th><th>Owner</th>
            <th>Fields</th><th>Hectares</th><th>Actions</th>
        </tr></thead>
        <tbody id="farmsBody"><tr><td colspan="6" class="state-loading">Loading farms…</td></tr></tbody>
    </table>
</div>

<!-- Fields section (shown when a farm is selected) -->
<div id="fieldsSection" style="display:none; margin-top:28px;">
    <div class="page-header">
        <h2 id="fieldsHeading">Fields</h2>
        <div class="pt-actions">
            <button class="btn-secondary" id="btnFarmMap">Farm map</button>
            <button class="btn-primary" id="btnAddField" data-can="fields:create">+ Add Field</button>
        </div>
    </div>
    <div class="table-wrap">
        <table class="data-table" id="fieldsTable">
            <thead><tr>
                <th>Name</th><th>Size (ha)</th><th>Soil Type</th><th>Active Crops</th><th>Actions</th>
            </tr></thead>
            <tbody id="fieldsBody"><tr><td colspan="5" class="state-loading">Select a farm to view fields.</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Farm Modal -->
<div class="modal-overlay" id="farmModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="farmModalTitle">Add Farm</h3>
            <button class="modal-close" data-close="farmModal">&times;</button>
        </div>
        <form id="farmForm">
            <input type="hidden" id="farmId">
            <div class="form-group"><label>Farm Name *</label><input type="text" id="farmName" required></div>
            <div class="form-group"><label>Location</label><input type="text" id="farmLocation"></div>
            <div class="form-group">
                <label>Farm position</label>
                <button type="button" class="btn-secondary" id="btnPickOnMap">Set on map: search, drop a pin or draw the boundary</button>
                <small class="field-hint" id="farmMapNote">No position set yet.</small>
            </div>
            <input type="hidden" id="farmBoundary">
            <details class="mp-manual">
                <summary>Or type the coordinates</summary>
                <div class="form-row-2">
                    <div class="form-group"><label>Latitude</label><input type="number" step="any" id="farmLat"></div>
                    <div class="form-group"><label>Longitude</label><input type="number" step="any" id="farmLng"></div>
                </div>
            </details>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="farmModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Farm</button>
            </div>
        </form>
    </div>
</div>

<!-- Field Modal -->
<div class="modal-overlay" id="fieldModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="fieldModalTitle">Add Field</h3>
            <button class="modal-close" data-close="fieldModal">&times;</button>
        </div>
        <form id="fieldForm">
            <input type="hidden" id="fieldId">
            <input type="hidden" id="fieldFarmId">
            <div class="form-group"><label>Field Name *</label><input type="text" id="fieldName" required></div>
            <div class="form-group">
                <label>Field shape</label>
                <button type="button" class="btn-secondary" id="btnDrawField">Draw the field on the map</button>
                <small class="field-hint" id="fieldMapNote">Not drawn yet. Drawing it measures the size for you and puts the field on the farm map.</small>
            </div>
            <input type="hidden" id="fieldBoundary">
            <div class="form-row-2">
                <div class="form-group"><label>Size (hectares) *</label><input type="number" step="0.01" id="fieldSize" required></div>
                <div class="form-group"><label>Soil Type</label>
                    <select id="fieldSoil">
                        <option value="Loamy">Loamy</option><option value="Sandy">Sandy</option>
                        <option value="Clay">Clay</option><option value="Silty">Silty</option>
                        <option value="Peaty">Peaty</option><option value="Chalky">Chalky</option>
                    </select>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="fieldModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Field</button>
            </div>
        </form>
    </div>
</div>


<!-- Farm team modal: who may work on this farm -->
<div class="modal-overlay" id="teamModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="teamModalTitle">Farm team</h3><button class="modal-close" data-close="teamModal">&times;</button></div>
        <p class="modal-hint">Only the owner and the people listed here can see this farm's data. Staff are limited by their role (a worker cannot see finance, an accountant cannot edit crops).</p>
        <ul class="team-list" id="teamList"></ul>
        <form id="teamAddForm" class="team-add" data-can="farm_members:create">
            <label for="teamEmail">Add a team member by email</label>
            <div class="team-add-row">
                <input type="email" id="teamEmail" placeholder="name@example.com" required>
                <button type="submit" class="btn-primary">Add to farm</button>
            </div>
            <small class="field-hint">They must have registered and been approved by an administrator first. Their role decides what they can do on this farm.</small>
        </form>
    </div>
</div>

<!-- Map modal (OpenStreetMap, no API key needed) -->
<div class="modal-overlay" id="mapModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="mapModalTitle">Farm location</h3><button class="modal-close" data-close="mapModal">&times;</button></div>
        <div id="mapFrame" class="map-frame lm-frame"></div>
        <div class="lm-legend" id="mapLegend"></div>
        <p class="modal-hint" id="mapCaption"></p>
    </div>
</div>

<!-- Field history modal: what has been grown here (crop rotation) -->
<div class="modal-overlay" id="historyModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="historyModalTitle">Field history</h3><button class="modal-close" data-close="historyModal">&times;</button></div>
        <div id="historyBody"></div>
    </div>
</div>

<!-- Map picker: set a farm's position or draw its boundary (Leaflet, free tiles, no API key) -->
<div class="modal-overlay" id="mapPickerModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3>Set farm position</h3><button class="modal-close" data-close="mapPickerModal">&times;</button></div>
        <div class="mp-bar">
            <input type="search" id="mpSearch" placeholder="Search a town, village or landmark…" aria-label="Search for a place">
            <button type="button" class="btn-secondary" id="mpSearchBtn">Search</button>
            <button type="button" class="btn-secondary" id="mpLocate" title="Centre the map on where you are now">My location</button>
        </div>
        <div class="mp-results" id="mpResults" style="display:none"></div>
        <div class="mp-bar">
            <div class="mp-modes" role="group" aria-label="Mode">
                <button type="button" class="btn-secondary active" id="mpModePin">Drop a pin</button>
                <button type="button" class="btn-secondary" id="mpModeDraw">Draw boundary</button>
            </div>
            <span id="mpDrawTools" style="display:none">
                <button type="button" class="btn-secondary" id="mpUndo">Undo</button>
            </span>
            <button type="button" class="btn-secondary" id="mpClear">Clear</button>
        </div>
        <div class="alert alert-danger" id="mpMapError" style="display:none"></div>
        <div id="mpMap" class="mp-map"></div>
        <p class="modal-hint" id="mpHelp"></p>
        <p class="mp-readout" id="mpReadout">Nothing placed yet.</p>
        <div class="modal-actions">
            <button type="button" class="btn-secondary" data-close="mapPickerModal">Cancel</button>
            <button type="button" class="btn-primary" id="mpApply" disabled>Use this</button>
        </div>
    </div>
</div>

<?php layoutFooter(['js/map-picker.js', 'js/farms.js']); ?>
