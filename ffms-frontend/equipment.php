<?php include 'includes/layout.php'; layoutHead('Equipment'); layoutSidebar('equipment.php'); layoutTopbar('Equipment & Machinery'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Total Equipment</div><div class="s-value" id="sumEq">—</div></div>
</div>


<div class="page-header" data-lead>
    <h2>Equipment</h2>
    <button class="btn-primary" id="btnAddEq" data-can="equipment:create">+ Add Equipment</button>
</div>

<div class="search-bar">
    <input type="text" id="eqSearch" placeholder="Search equipment…">
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr>
            <th>Name</th><th>Type</th><th>Farm</th><th>Purchase Date</th><th>Fuel Type</th><th>Next Maintenance</th><th>Actions</th>
        </tr></thead>
        <tbody id="eqBody"><tr><td colspan="6" class="state-loading">Loading equipment…</td></tr></tbody>
    </table>
</div>

<!-- Equipment Modal -->
<div class="modal-overlay" id="eqModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="eqModalTitle">Add Equipment</h3>
            <button class="modal-close" data-close="eqModal">&times;</button>
        </div>
        <form id="eqForm">
            <input type="hidden" id="eqId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label>
                    <select id="eqFarmId" required><option value="">Select farm…</option></select>
                </div>
                <div class="form-group"><label>Name *</label>
                    <input type="text" id="eqName" required>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Type</label>
                    <input type="text" id="eqType" placeholder="e.g. Tractor, Plough">
                </div>
                <div class="form-group"><label>Fuel Type</label>
                    <select id="eqFuel">
                        <option value="">— None —</option>
                        <option value="Diesel">Diesel</option>
                        <option value="Petrol">Petrol</option>
                        <option value="Electric">Electric</option>
                        <option value="Manual">Manual</option>
                    </select>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Purchase Date</label>
                    <input type="date" id="eqPurchaseDate">
                </div>
                <div class="form-group"><label>Service every (hours run)</label>
                    <input type="number" id="eqInterval" min="1" step="1" placeholder="e.g. 250">
                    <small class="field-hint">From the manual. The Autopilot reminds you at 90% and when it is due.</small>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="eqModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Equipment</button>
            </div>
        </form>
    </div>
</div>

<!-- Maintenance Modal -->
<div class="modal-overlay" id="maintModal">
    <div class="modal">
        <div class="modal-header">
            <h3>Log Maintenance</h3>
            <button class="modal-close" data-close="maintModal">&times;</button>
        </div>
        <form id="maintForm">
            <input type="hidden" id="maintEqId">
            <p id="maintEqName" style="font-weight:600;margin-bottom:14px;color:#5a4030;"></p>
            <div class="form-row-2">
                <div class="form-group"><label>Date *</label><input type="date" id="maintDate" required></div>
                <div class="form-group"><label>Cost</label><input type="number" step="0.01" id="maintCost"></div>
            </div>
            <div class="form-group"><label>Description</label>
                <input type="text" id="maintDesc" placeholder="What was done?">
            </div>
            <div class="form-group"><label>Next Due Date</label>
                <input type="date" id="maintNext">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="maintModal">Cancel</button>
                <button type="submit" class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Usage Modal: operating hours & fuel -->
<div class="modal-overlay" id="usageModal">
    <div class="modal">
        <div class="modal-header"><h3>Log Usage</h3><button class="modal-close" data-close="usageModal">&times;</button></div>
        <form id="usageForm">
            <input type="hidden" id="usageEqId">
            <p id="usageEqName" style="font-weight:600;margin-bottom:14px;color:#5a4030;"></p>
            <div class="form-group"><label>Date *</label><input type="date" id="usageDate" required></div>
            <div class="form-row-2">
                <div class="form-group"><label>Hours operated *</label><input type="number" step="0.1" min="0" id="usageHours" required></div>
                <div class="form-group"><label>Fuel used (litres)</label><input type="number" step="0.1" min="0" id="usageFuel"></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="usageModal">Cancel</button>
                <button type="submit" class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/equipment.js']); ?>
