<?php include 'includes/layout.php'; layoutHead('Suppliers'); layoutSidebar('suppliers.php'); layoutTopbar('Suppliers & Procurement'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>


<div class="tabs">
    <button class="tab-btn is-active" data-tab="suppliers">Suppliers</button>
    <button class="tab-btn" data-tab="orders">Purchase Orders</button>
</div>

<!-- Suppliers tab -->
<div id="tab-suppliers">
    <div class="page-header"><h2>Suppliers</h2><button class="btn-primary" id="btnAddSupplier" data-can="suppliers:create">+ Add Supplier</button></div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Name</th><th>Phone</th><th>Category</th><th>Rating</th><th>Actions</th></tr></thead>
            <tbody id="suppliersBody"><tr><td colspan="5" class="state-loading">Loading suppliers…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Purchase Orders tab -->
<div id="tab-orders" style="display:none;">
    <div class="page-header"><h2>Purchase Orders</h2><button class="btn-primary" id="btnAddPO" data-can="purchase_orders:create">+ New Order</button></div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Date</th><th>Supplier</th><th>Item</th><th>Qty</th><th>Unit Cost</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody id="poBody"><tr><td colspan="8" class="state-loading">Loading orders…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Supplier Modal -->
<div class="modal-overlay" id="supplierModal">
    <div class="modal">
        <div class="modal-header"><h3 id="suppModalTitle">Add Supplier</h3><button class="modal-close" data-close="supplierModal">&times;</button></div>
        <form id="supplierForm">
            <input type="hidden" id="suppId">
            <div class="form-row-2">
                <div class="form-group"><label>Name *</label><input type="text" id="suppName" required></div>
                <div class="form-group"><label>Phone</label><input type="tel" id="suppPhone"></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Category</label><input type="text" id="suppCategory" placeholder="e.g. Seed, Fertilizer"></div>
                <div class="form-group"><label>Rating (0–5)</label><input type="number" step="0.1" min="0" max="5" id="suppRating"></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="supplierModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Supplier</button>
            </div>
        </form>
    </div>
</div>

<!-- Purchase Order Modal -->
<div class="modal-overlay" id="poModal">
    <div class="modal">
        <div class="modal-header"><h3 id="poModalTitle">New Purchase Order</h3><button class="modal-close" data-close="poModal">&times;</button></div>
        <form id="poForm">
            <input type="hidden" id="poId">
            <div class="form-row-2">
                <div class="form-group"><label>Supplier *</label><select id="poSupplierId" required><option value="">Select…</option></select></div>
                <div class="form-group"><label>Order Date *</label><input type="date" id="poDate" required></div>
            </div>
            <div class="form-group"><label>Item Description *</label><input type="text" id="poItem" required></div>
            <div class="form-row-2">
                <div class="form-group"><label>Quantity *</label><input type="number" step="0.01" id="poQty" required></div>
                <div class="form-group"><label>Unit Cost *</label><input type="number" step="0.01" id="poCost" required></div>
            </div>
            <div class="form-group"><label>Status</label>
                <select id="poStatus"><option value="pending">Pending</option><option value="received">Received</option><option value="paid">Paid</option></select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="poModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Order</button>
            </div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/suppliers.js']); ?>
