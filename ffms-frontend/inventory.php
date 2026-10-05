<?php include 'includes/layout.php'; layoutHead('Inventory'); layoutSidebar('inventory.php'); layoutTopbar('Farm Inventory'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Total Items</div><div class="s-value" id="sumTotal">—</div></div>
    <div class="summary-card" style="border-left-color:#e57373;"><div class="s-label">Low Stock</div><div class="s-value" id="sumLow" style="color:#b71c1c;">—</div></div>
</div>


<div class="page-header" data-lead>
    <h2>Inventory Items</h2>
    <button class="btn-primary" id="btnAddItem" data-can="inventory:create">+ Add Item</button>
</div>

<div class="search-bar">
    <input type="text" id="invSearch" placeholder="Search items…">
    <select id="invCategory">
        <option value="">All categories</option>
        <option value="seed">Seed</option><option value="fertilizer">Fertilizer</option>
        <option value="chemical">Chemical</option><option value="feed">Feed</option>
        <option value="veterinary">Veterinary</option><option value="fuel">Fuel</option>
        <option value="tool">Tool</option><option value="other">Other</option>
    </select>
    <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer;">
        <input type="checkbox" id="lowStockOnly"> Low stock only
    </label>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr>
            <th>Item</th><th>Category</th><th>Quantity</th><th>Unit</th>
            <th>Reorder Level</th><th>Expiry</th><th>Stock</th><th>Actions</th>
        </tr></thead>
        <tbody id="invBody"><tr><td colspan="8" class="state-loading">Loading inventory…</td></tr></tbody>
    </table>
</div>

<!-- Add/Edit Item Modal -->
<div class="modal-overlay" id="itemModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="itemModalTitle">Add Inventory Item</h3>
            <button class="modal-close" data-close="itemModal">&times;</button>
        </div>
        <form id="itemForm">
            <input type="hidden" id="itemId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label>
                    <select id="itemFarmId" required><option value="">Select farm…</option></select>
                </div>
                <div class="form-group"><label>Item Name *</label>
                    <input type="text" id="itemName" required>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Category *</label>
                    <select id="itemCategory" required>
                        <option value="seed">Seed</option><option value="fertilizer">Fertilizer</option>
                        <option value="chemical">Chemical</option><option value="feed">Feed</option>
                        <option value="veterinary">Veterinary</option><option value="fuel">Fuel</option>
                        <option value="tool">Tool</option><option value="other">Other</option>
                    </select>
                </div>
                <div class="form-group"><label>Unit *</label>
                    <input type="text" id="itemUnit" required placeholder="e.g. kg, litres, bags">
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Quantity</label>
                    <input type="number" step="0.01" id="itemQty" value="0">
                </div>
                <div class="form-group"><label>Reorder Level</label>
                    <input type="number" step="0.01" id="itemReorder" value="0">
                </div>
            </div>
            <div class="form-group"><label>Expiry Date</label>
                <input type="date" id="itemExpiry">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="itemModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Item</button>
            </div>
        </form>
    </div>
</div>

<!-- Stock Movement Modal -->
<div class="modal-overlay" id="stockModal">
    <div class="modal">
        <div class="modal-header">
            <h3>Record Stock Movement</h3>
            <button class="modal-close" data-close="stockModal">&times;</button>
        </div>
        <form id="stockForm">
            <input type="hidden" id="stockItemId">
            <p id="stockItemName" style="margin-bottom:14px;font-weight:600;color:#5a4030;"></p>
            <div class="form-row-2">
                <div class="form-group"><label>Type</label>
                    <select id="stockType">
                        <option value="stock_in">Stock In</option>
                        <option value="stock_out">Stock Out</option>
                    </select>
                </div>
                <div class="form-group"><label>Quantity *</label>
                    <input type="number" step="0.01" id="stockQty" required>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Date *</label>
                    <input type="date" id="stockDate" required>
                </div>
                <div class="form-group"><label>Note</label>
                    <input type="text" id="stockNote" placeholder="Optional note">
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="stockModal">Cancel</button>
                <button type="submit" class="btn-primary">Record Movement</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/inventory.js']); ?>
