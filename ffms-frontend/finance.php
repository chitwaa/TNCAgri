<?php include 'includes/layout.php'; layoutHead('Finance'); layoutSidebar('finance.php'); layoutTopbar('Financial Management'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card" style="border-left-color:#3d6f55;"><div class="s-label">Total Income</div><div class="s-value" id="sumIncome">—</div></div>
    <div class="summary-card" style="border-left-color:#e57373;"><div class="s-label">Total Expenses</div><div class="s-value" id="sumExpense">—</div></div>
    <div class="summary-card"><div class="s-label">Net Profit</div><div class="s-value" id="sumProfit">—</div></div>
    <div class="summary-card"><div class="s-label">Profit Margin</div><div class="s-value" id="sumMargin">—</div></div>
</div>
<div class="summary-row">
    <div class="summary-card"><div class="s-label">Cost per hectare</div><div class="s-value" id="sumCostHa">—</div></div>
    <div class="summary-card"><div class="s-label">Cost per kg harvested</div><div class="s-value" id="sumCostKg">—</div></div>
    <div class="summary-card"><div class="s-label">Return on investment</div><div class="s-value" id="sumRoi">—</div></div>
</div>

<section class="panel-card chart-panel"><div class="card-head"><h3>Income and expenses by month</h3><div class="legend"><span class="legend-item revenue"><i></i> Income</span><span class="legend-item expenses"><i></i> Expenses</span></div></div><div class="chart-wrap"><canvas id="financeMonthChart"></canvas></div></section>

<div class="page-header" data-lead>
    <h2>Transactions</h2>
    <button class="btn-primary" id="btnAddTx" data-can="finance_transactions:create">+ Add Transaction</button>
</div>

<div class="search-bar">
    <input type="text" id="txSearch" placeholder="Search description or category…">
    <select id="txType">
        <option value="">All types</option>
        <option value="income">Income</option>
        <option value="expense">Expense</option>
    </select>
    <input type="date" id="txFrom" title="From date">
    <input type="date" id="txTo" title="To date">
    <button class="btn-secondary" id="btnLoadTx">Filter</button>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr>
            <th>Date</th><th>Type</th><th>Category</th><th>Description</th>
            <th>Amount</th><th>Currency</th><th>Farm</th><th>Actions</th>
        </tr></thead>
        <tbody id="txBody"><tr><td colspan="8" class="state-loading">Loading transactions…</td></tr></tbody>
    </table>
</div>

<!-- Add/Edit Transaction Modal -->
<div class="modal-overlay" id="txModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="txModalTitle">Add Transaction</h3>
            <button class="modal-close" data-close="txModal">&times;</button>
        </div>
        <form id="txForm">
            <input type="hidden" id="txId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label>
                    <select id="txFarmId" required><option value="">Select farm…</option></select>
                </div>
                <div class="form-group"><label>Type *</label>
                    <select id="txTypeSel" required>
                        <option value="income">Income</option>
                        <option value="expense">Expense</option>
                    </select>
                </div>
            </div>
            <div class="form-group"><label>Cost type <span class="hint-inline">(for spending)</span></label>
                <select id="txCostType">
                    <option value="">Not classified</option>
                    <option value="production">Production</option>
                    <option value="input">Inputs (seed, fertiliser, chemicals, feed)</option>
                    <option value="labour">Labour</option>
                    <option value="fuel">Fuel</option>
                    <option value="equipment">Equipment and repairs</option>
                    <option value="other">Other</option>
                </select>
                <small class="field-hint">Used by budgets and cost reports.</small>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Category *</label>
                    <input type="text" id="txCategory" required placeholder="e.g. crop_sales, labour, fuel">
                </div>
                <div class="form-group"><label>Amount *</label>
                    <input type="number" step="0.01" id="txAmount" required>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Date *</label>
                    <input type="date" id="txDate" required>
                </div>
                <div class="form-group"><label>Currency</label>
                    <input type="text" id="txCurrency" value="ZMW">
                </div>
            </div>
            <div class="form-group"><label>Description</label>
                <input type="text" id="txDesc">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="txModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Transaction</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/finance.js']); ?>
