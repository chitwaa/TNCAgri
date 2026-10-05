<?php include 'includes/layout.php'; layoutHead('Storage'); layoutSidebar('warehouses.php'); layoutTopbar('Storage & Post-Harvest'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="page-header" data-lead><h2>Warehouses</h2><button class="btn-primary" id="btnAddWh" data-can="warehouses:create">+ Add Warehouse</button></div>


<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>Name</th><th>Farm</th><th>Capacity (kg)</th><th>Type</th><th>Actions</th></tr></thead>
        <tbody id="whBody"><tr><td colspan="5" class="state-loading">Loading warehouses…</td></tr></tbody>
    </table>
</div>

<!-- Stock section for selected warehouse -->
<div id="stockSection" style="display:none;margin-top:24px;">
    <div class="page-header"><h2 id="stockHeading">Warehouse Stock</h2><button class="btn-primary" id="btnAddStock" data-can="warehouse_stock:create">+ Add Stock Entry</button></div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Harvest / Crop</th><th>Quantity (kg)</th><th>Date In</th><th>Date Out</th><th>Spoilage (kg)</th><th>Actions</th></tr></thead>
            <tbody id="stockBody"><tr><td colspan="6" class="state-loading">Select a warehouse.</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Warehouse Modal -->
<div class="modal-overlay" id="whModal">
    <div class="modal">
        <div class="modal-header"><h3 id="whModalTitle">Add Warehouse</h3><button class="modal-close" data-close="whModal">&times;</button></div>
        <form id="whForm">
            <input type="hidden" id="whId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label><select id="whFarmId" required><option value="">Select farm…</option></select></div>
                <div class="form-group"><label>Name *</label><input type="text" id="whName" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Capacity (kg)</label><input type="number" step="0.01" id="whCapacity"></div>
                <div class="form-group"><label>Type</label>
                    <select id="whType"><option value="dry">Dry</option><option value="cold">Cold</option></select>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="whModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Warehouse</button>
            </div>
        </form>
    </div>
</div>

<!-- Stock Entry Modal -->
<div class="modal-overlay" id="stockModal">
    <div class="modal">
        <div class="modal-header"><h3>Add Stock Entry</h3><button class="modal-close" data-close="stockModal">&times;</button></div>
        <form id="stockForm">
            <input type="hidden" id="stockWhId">
            <div class="form-row-2">
                <div class="form-group"><label>Harvest *</label><select id="stockHarvestId" required><option value="">Select harvest…</option></select></div>
                <div class="form-group"><label>Quantity (kg) *</label><input type="number" step="0.01" id="stockQty" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Date In *</label><input type="date" id="stockDateIn" required></div>
                <div class="form-group"><label>Date Out</label><input type="date" id="stockDateOut"></div>
            </div>
            <div class="form-group"><label>Spoilage (kg)</label><input type="number" step="0.01" id="stockSpoilage" value="0"></div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="stockModal">Cancel</button>
                <button type="submit" class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/warehouses.js']); ?>
