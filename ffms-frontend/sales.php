<?php include 'includes/layout.php'; layoutHead('Sales & Market'); layoutSidebar('sales.php'); layoutTopbar('Sales & Market'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<section class="panel-card chart-panel"><div class="card-head"><h3>Revenue by crop (ZMW)</h3></div><div class="chart-wrap"><canvas id="salesCropChart"></canvas></div></section>

<div class="tabs">
    <button class="tab-btn is-active" data-tab="orders">Sales Orders</button>
    <button class="tab-btn" data-tab="customers">Customers</button>
</div>

<!-- Sales Orders tab -->
<div id="tab-orders">
    <div class="page-header"><h2>Sales Orders</h2><button class="btn-primary" id="btnAddOrder" data-can="sales_orders:create">+ New Order</button></div>
    <div class="search-bar">
        <select id="orderStatus"><option value="">All statuses</option><option value="pending">Pending</option><option value="paid">Paid</option><option value="delivered">Delivered</option></select>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Date</th><th>Customer</th><th>Crop</th><th>Qty (kg)</th><th>Unit Price</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody id="ordersBody"><tr><td colspan="8" class="state-loading">Loading orders…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Customers tab -->
<div id="tab-customers" style="display:none;">
    <div class="page-header"><h2>Customers</h2><button class="btn-primary" id="btnAddCustomer" data-can="customers:create">+ Add Customer</button></div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Name</th><th>Phone</th><th>Location</th><th>Type</th><th>Orders</th><th>Total Spent</th><th>Actions</th></tr></thead>
            <tbody id="customersBody"><tr><td colspan="7" class="state-loading">Loading customers…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Order Modal -->
<div class="modal-overlay" id="orderModal">
    <div class="modal">
        <div class="modal-header"><h3 id="orderModalTitle">New Sales Order</h3><button class="modal-close" data-close="orderModal">&times;</button></div>
        <form id="orderForm">
            <input type="hidden" id="orderId">
            <div class="form-row-2">
                <div class="form-group"><label>Customer *</label><select id="orderCustomer" required data-searchable data-search-placeholder="Search customers by name or phone…"><option value="">Select…</option></select></div>
                <div class="form-group"><label>Order Date *</label><input type="date" id="orderDate" required></div>
            </div>
            <div class="form-group" id="orderHarvestRow"><label>From which harvest</label>
                <select id="orderHarvest" data-searchable data-search-placeholder="Search harvests by crop or field…"><option value="">Not linked to a harvest</option></select>
                <small class="field-hint">Linking it checks the produce exists, books the income to that crop, and takes it out of the store when delivered.</small>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Quantity (kg) *</label><input type="number" step="0.01" id="orderQty" required><small class="field-hint" id="orderQtyHint"></small></div>
                <div class="form-group"><label>Unit Price *</label><input type="number" step="0.01" id="orderPrice" required></div>
            </div>
            <div class="form-group"><label>Status</label>
                <select id="orderStatusSel"><option value="pending">Pending</option><option value="paid">Paid</option><option value="delivered">Delivered</option></select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="orderModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Order</button>
            </div>
        </form>
    </div>
</div>

<!-- Customer Modal -->
<div class="modal-overlay" id="customerModal">
    <div class="modal">
        <div class="modal-header"><h3 id="custModalTitle">Add Customer</h3><button class="modal-close" data-close="customerModal">&times;</button></div>
        <form id="customerForm">
            <input type="hidden" id="custId">
            <div class="form-row-2">
                <div class="form-group"><label>Name *</label><input type="text" id="custName" required></div>
                <div class="form-group"><label>Phone</label><input type="tel" id="custPhone"></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Location</label><input type="text" id="custLocation"></div>
                <div class="form-group"><label>Type</label><select id="custType"><option value="individual">Individual</option><option value="business">Business</option></select></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="customerModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Customer</button>
            </div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/sales.js']); ?>
