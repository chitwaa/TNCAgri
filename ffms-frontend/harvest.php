<?php include 'includes/layout.php'; layoutHead('Harvest'); layoutSidebar('harvest.php'); layoutTopbar('Harvest Management'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>
<div class="summary-row">
    <div class="summary-card"><div class="s-label">Total Batches</div><div class="s-value" id="sumBatches">—</div></div>
    <div class="summary-card"><div class="s-label">Total Yield (kg)</div><div class="s-value" id="sumYield">—</div></div>
    <div class="summary-card" style="border-left-color:#e57373;"><div class="s-label">Total Losses (kg)</div><div class="s-value" id="sumLoss">—</div></div>
</div>
<section class="panel-card chart-panel"><div class="card-head"><h3>Yield by crop (kg)</h3></div><div class="chart-wrap"><canvas id="harvestCropChart"></canvas></div></section>

<div class="page-header" data-lead>
    <h2>Harvest Records</h2>
    <button class="btn-primary" id="btnAddHarvest" data-can="harvests:create">+ Record Harvest</button>
</div>
<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>Date</th><th>Crop</th><th>Field / Farm</th><th>Quantity (kg)</th><th>Grade</th><th>Losses (kg)</th><th>Where it went</th><th>Actions</th></tr></thead>
        <tbody id="harvestBody"><tr><td colspan="8" class="state-loading">Loading harvests…</td></tr></tbody>
    </table>
</div>
<div class="modal-overlay" id="harvestModal">
    <div class="modal">
        <div class="modal-header"><h3 id="harvestModalTitle">Record Harvest</h3><button class="modal-close" data-close="harvestModal">&times;</button></div>
        <form id="harvestForm">
            <input type="hidden" id="harvestId">
            <div class="form-row-2">
                <div class="form-group"><label>Crop *</label><select id="harvestCropId" required data-searchable data-search-placeholder="Search crops by name, variety or field…"><option value="">Select crop…</option></select></div>
                <div class="form-group"><label>Harvest Date *</label><input type="date" id="harvestDate" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Quantity (kg) *</label><input type="number" step="0.01" id="harvestQty" required></div>
                <div class="form-group"><label>Losses (kg)</label><input type="number" step="0.01" id="harvestLosses" value="0"></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Grade</label><input type="text" id="harvestGrade" placeholder="e.g. Grade A"></div>
                <div class="form-group" id="harvestStoreRow"><label>Put it straight into a store</label><select id="harvestStore"><option value="">Not now</option></select>
                    <small class="field-hint" id="harvestStoreHint">The harvest after losses goes in as stock, if it fits.</small></div>
                <div class="form-group" id="harvestStorageRow" style="display:none"><label>Storage Location</label><input type="text" id="harvestStorage" placeholder="e.g. Warehouse A"></div>
            </div>
            <label class="pref-row" id="harvestMoreRow"><input type="checkbox" id="harvestMore"><span><strong>More picks of this crop are still to come</strong><small class="cell-sub">For crops picked several times (tomatoes, rape): the crop stays "growing". Leave it off for the last or only harvest.</small></span></label>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="harvestModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Harvest</button>
            </div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/harvest.js']); ?>
