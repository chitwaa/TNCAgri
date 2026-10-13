<?php include 'includes/layout.php'; layoutHead('Crops'); layoutSidebar('crops.php'); layoutTopbar('Crop Management'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Total</div><div class="s-value" id="sumTotal">—</div></div>
    <div class="summary-card"><div class="s-label">Growing</div><div class="s-value" id="sumGrowing">—</div></div>
    <div class="summary-card"><div class="s-label">Planned</div><div class="s-value" id="sumPlanned">—</div></div>
    <div class="summary-card"><div class="s-label">Harvested</div><div class="s-value" id="sumHarvested">—</div></div>
</div>


<div class="page-header" data-lead>
    <h2>Crops</h2>
    <?php if (true): ?>
    <button class="btn-primary" id="btnAddCrop" data-can="crops:create">+ Add Crop</button>
    <?php endif; ?>
</div>

<div class="search-bar">
    <input  type="text"   id="cropSearch"  placeholder="Search crops…">
    <select id="cropStatus">
        <option value="">All statuses</option>
        <option value="planned">Planned</option>
        <option value="growing">Growing</option>
        <option value="harvested">Harvested</option>
        <option value="failed">Failed</option>
    </select>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr>
            <th>Crop</th><th>Variety</th><th>Field / Farm</th>
            <th>Planted</th><th>Exp. Harvest</th><th>Status</th><th>Yield (kg)</th><th>Actions</th>
        </tr></thead>
        <tbody id="cropsBody"><tr><td colspan="8" class="state-loading">Loading crops…</td></tr></tbody>
    </table>
</div>

<!-- Crop Modal -->
<div class="modal-overlay" id="cropModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="cropModalTitle">Add Crop</h3>
            <button class="modal-close" data-close="cropModal">&times;</button>
        </div>
        <form id="cropForm">
            <input type="hidden" id="cropId">
            <div class="form-row-2">
                <div class="form-group"><label>Field *</label>
                    <select id="cropFieldId" required data-searchable data-search-placeholder="Search fields by name, farm or soil…"><option value="">Select field…</option></select>
                </div>
                <div class="form-group"><label>Crop Name *</label>
                    <input type="text" id="cropName" required>
                    <small class="field-hint" id="cropCycleHint"></small>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Variety</label><input type="text" id="cropVariety"></div>
                <div class="form-group"><label for="cropStatusSel">Status *</label>
                    <select id="cropStatusSel" required>
                        <option value="planned">Planned</option>
                        <option value="growing">Growing</option>
                        <option value="harvested">Harvested</option>
                        <option value="failed">Failed</option>
                    </select>
                    <small class="field-hint" id="cropStatusHint"></small>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label for="cropPlantDate" id="cropPlantLabel">Planting date</label><input type="date" id="cropPlantDate"></div>
                <div class="form-group"><label for="cropExpHarvest">Expected harvest date</label><input type="date" id="cropExpHarvest"></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label for="cropDensity">Planting density</label><input type="text" id="cropDensity" placeholder="e.g. 25000 plants/ha"></div>
                <div class="form-group"><label for="cropArea">Area planted (ha)</label><input type="number" step="0.01" min="0" id="cropArea" placeholder="Blank = whole field"><small class="field-hint">Used for yield per hectare and expected harvest.</small></div>
            </div>
            <!-- Only the details that fit the status are shown (and the server accepts only those): js/crops.js applyStatus -->
            <div class="status-block" data-status="growing" id="cropPickedBlock">
                <p class="modal-hint" id="cropPickedNote"></p>
            </div>
            <div class="form-row-2 status-block" data-status="harvested">
                <div class="form-group"><label for="cropHarvestDate">Harvest date *</label><input type="date" id="cropHarvestDate"></div>
                <div class="form-group"><label for="cropYield">Yield (kg) *</label><input type="number" step="0.01" min="0" id="cropYield"><small class="field-hint" id="cropYieldHint"></small></div>
            </div>
            <div class="form-row-2 status-block" data-status="failed">
                <div class="form-group"><label for="cropFailedDate">Date it failed *</label><input type="date" id="cropFailedDate"></div>
                <div class="form-group"><label for="cropFailReason">Why it failed *</label><select id="cropFailReason"></select></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="cropModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Crop</button>
            </div>
        </form>
    </div>
</div>

<!-- Crop activities: fertilizer, spraying, weeding -->
<div class="modal-overlay" id="activityModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="activityModalTitle">Crop activities</h3><button class="modal-close" data-close="activityModal">&times;</button></div>
        <div id="activityList"></div>
        <form id="activityForm" class="sub-form" data-can="crop_activities:create">
            <input type="hidden" id="actEditId">
            <h4 class="form-section" style="margin-top:6px;" id="actFormTitle">Record an activity</h4>
            <div class="form-row-2">
                <div class="form-group"><label>Type *</label>
                    <select id="actType" required></select>
                </div>
                <div class="form-group"><label>Date *</label><input type="date" id="actDate" required></div>
            </div>
            <div class="form-row-2" id="actStockRow">
                <div class="form-group"><label>Product used from stock</label><select id="actItem"><option value="">None from stock</option></select></div>
                <div class="form-group"><label>Quantity used</label><input type="number" step="0.01" min="0" id="actQty" placeholder="In the stock unit"><small class="field-hint" id="actQtyHint">It comes out of inventory with this activity.</small></div>
            </div>
            <!-- Spray and fertiliser details: kept with the crop's growing cycle so seasons can be compared (Crop History) -->
            <div class="form-row-2" id="actRateRow">
                <div class="form-group" id="actTargetGroup"><label for="actTarget">Against (pest or disease)</label><input type="text" id="actTarget" maxlength="150" list="actTargets" autocomplete="off" placeholder="e.g. Fall armyworm"><datalist id="actTargets"></datalist></div>
                <div class="form-group"><label for="actRate">Rate / dosage</label><input type="text" id="actRate" maxlength="80" placeholder="e.g. 0.4 kg/ha, 200 ml per 16 L"></div>
            </div>
            <div class="form-row-2" id="actResultRow">
                <div class="form-group"><label for="actInterval">Repeat every (days)</label><input type="number" id="actInterval" min="1" max="120" step="1" placeholder="As on the label"></div>
                <div class="form-group" id="actOutcomeGroup"><label for="actOutcome">Result</label>
                    <select id="actOutcome"><option value="">Not checked yet</option><option value="effective">Effective</option><option value="partial">Partly effective</option><option value="ineffective">Not effective</option><option value="too_early">Too early to tell</option></select>
                    <small class="field-hint">You can come back and add the result later.</small></div>
            </div>
            <div class="form-group"><label for="actNotes">Notes</label><input type="text" id="actNotes" maxlength="250" placeholder="Product name if not from stock, method, weather conditions…"></div>
            <div class="modal-actions"><button type="button" class="btn-secondary" id="actCancelEdit" hidden>Cancel edit</button><button type="submit" class="btn-primary" id="actSubmit">Save activity</button></div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/crops.js']); ?>
