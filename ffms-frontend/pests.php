<?php include 'includes/layout.php'; layoutHead('Pests & Disease'); layoutSidebar('pests.php'); layoutTopbar('Pest & Disease Management'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card" style="border-left-color:#e57373;"><div class="s-label">Active Reports</div><div class="s-value" id="sumActive">—</div></div>
    <div class="summary-card"><div class="s-label">Resolved</div><div class="s-value" id="sumResolved">—</div></div>
    <div class="summary-card" style="border-left-color:#e57373;"><div class="s-label">High Severity</div><div class="s-value" id="sumHigh">—</div></div>
    <div class="summary-card" style="border-left-color:#f2b84b;"><div class="s-label">Follow-ups Due</div><div class="s-value" id="sumFollowups">—</div></div>
</div>


<div class="tabs">
    <button class="tab-btn is-active" data-tab="reports">Reports</button>
    <button class="tab-btn" data-tab="trends">Trends &amp; Costs</button>
</div>

<!-- ═════════ Reports tab ═════════ -->
<div id="tab-reports">
    <div class="page-header">
        <h2>Pest &amp; Disease Reports</h2>
        <div class="pt-actions">
            <button class="btn-secondary" id="btnDiagnose" data-can="photos:analyze">Diagnose from photo</button>
            <button class="btn-primary" id="btnAddReport" data-can="pest_disease_reports:create">+ Add Report</button>
        </div>
    </div>

    <div id="followupBanner" class="followup-banner" style="display:none;"></div>

    <div class="search-bar">
        <select id="pestHost" aria-label="Plants or animals"><option value="">Plants and animals</option><option value="plant">Plants (crop pests)</option><option value="animal">Animals (livestock pests)</option></select>
        <select id="pestType"><option value="">All types</option><option value="pest">Pest</option><option value="disease">Disease</option></select>
        <select id="pestSeverity"><option value="">All severities</option><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option></select>
        <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer;">
            <input type="checkbox" id="unresolvedOnly" checked> Unresolved only
        </label>
    </div>

    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Date</th><th>Type</th><th>Name</th><th>Severity</th><th>Affects</th><th>Treatment</th><th>Cost</th><th>Follow-up</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody id="pestsBody"><tr><td colspan="10" class="state-loading">Loading reports…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- ═════════ Trends & Costs tab ═════════ -->
<div id="tab-trends" style="display:none;">
    <div class="page-header">
        <h2>Trends, Predictions &amp; Costs</h2>
    </div>
    <div class="search-bar">
        <select id="trendHost" aria-label="Plants or animals"><option value="">Plants and animals</option><option value="plant">Plants (crop pests)</option><option value="animal">Animals (livestock pests)</option></select>
        <select id="trendMonths">
            <option value="3">Last 3 months</option>
            <option value="6" selected>Last 6 months</option>
            <option value="12">Last 12 months</option>
            <option value="24">Last 24 months</option>
        </select>
        <div id="trendFieldWrap" style="min-width:240px;flex:1;max-width:340px;">
            <select id="trendField" data-searchable data-search-placeholder="All fields"><option value="">All fields</option></select>
        </div>
    </div>

    <div id="insightList" class="insight-list"></div>

    <div class="panel-grid">
        <div class="panel">
            <h3>Outbreaks per month</h3>
            <div id="trendChart" class="chart-box"></div>
            <div class="chart-legend">
                <span><i style="background:#8bc34a"></i>Low</span>
                <span><i style="background:#f2b84b"></i>Medium</span>
                <span><i style="background:#d9534f"></i>High</span>
            </div>
        </div>
        <div class="panel">
            <h3>Control spend by treatment type</h3>
            <div id="spendChart"></div>
            <p class="panel-note" id="spendNote"></p>
        </div>
    </div>

    <div class="panel-grid">
        <div class="panel">
            <h3>Likely to come back</h3>
            <div id="predictionList"></div>
            <p class="panel-note" id="predictionNote"></p>
        </div>
        <div class="panel">
            <h3>Where you can save money</h3>
            <div id="savingsList"></div>
        </div>
    </div>

    <div class="panel">
        <h3>Most frequent pests &amp; diseases</h3>
        <div class="table-wrap" style="box-shadow:none;">
            <table class="data-table">
                <thead><tr><th>Name</th><th>Type</th><th>Reports</th><th>Last seen</th><th>Spent</th></tr></thead>
                <tbody id="topPestsBody"><tr><td colspan="5" class="state-empty">No data yet.</td></tr></tbody>
            </table>
        </div>
    </div>
</div>

<!-- ═════════ Report modal ═════════ -->
<div class="modal-overlay" id="reportModal">
    <div class="modal modal-wide">
        <div class="modal-header"><h3 id="reportModalTitle">Add Report</h3><button class="modal-close" data-close="reportModal">&times;</button></div>
        <form id="reportForm">
            <input type="hidden" id="reportId">
            <input type="hidden" id="reportFinanceTxn">

            <!-- Plants or animals decides everything below: the target, the pest names, the treatments, the stock and the advice -->
            <div class="form-row-2">
                <div class="form-group"><label for="reportHost">Affects *</label>
                    <select id="reportHost" required><option value="plant">Plants (crops)</option><option value="animal">Animals (livestock)</option></select>
                </div>
                <div class="form-group"><label for="reportType">Type *</label>
                    <select id="reportType" required><option value="pest">Pest</option><option value="disease">Disease</option></select>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group" id="reportFieldGroup"><label for="reportFieldId">Field *</label>
                    <select id="reportFieldId" data-searchable data-search-placeholder="Search fields by name, farm or soil…"><option value="">Select field…</option></select>
                </div>
                <div class="form-group" id="reportAnimalGroup" hidden><label for="reportAnimalId">Animal *</label>
                    <select id="reportAnimalId" data-searchable data-search-placeholder="Search animals by tag or species…"><option value="">Select animal…</option></select>
                </div>
                <div class="form-group"><label for="reportName">Name *</label>
                    <input type="text" id="reportName" required list="pestNames" autocomplete="off" placeholder="Start typing, e.g. Fall armyworm">
                    <datalist id="pestNames"></datalist>
                    <small class="field-hint" id="reportNameHint"></small>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label for="reportSeverity">Severity</label>
                    <select id="reportSeverity"><option value="low">Low</option><option value="medium" selected>Medium</option><option value="high">High</option></select>
                </div>
                <div class="form-group"><label for="reportDate">Date *</label><input type="date" id="reportDate" required></div>
            </div>

            <!-- Knowledge-base advice -->
            <div id="advicePanel" class="advice-panel" style="display:none;"></div>

            <h4 class="form-section">Treatment applied</h4>
            <div class="form-row-2">
                <div class="form-group"><label>Treatment type</label>
                    <select id="reportTreatmentType"></select>
                </div>
                <div class="form-group"><label>Treatment date</label><input type="date" id="reportTreatmentDate"></div>
            </div>
            <div class="form-group"><label>Product / details</label>
                <input type="text" id="reportTreatmentDetails" maxlength="255" placeholder="Product name, dosage, how it was applied">
            </div>
            <div class="form-row-2" id="reportStockRow">
                <div class="form-group"><label>Product used from stock</label><select id="reportItem"><option value="">None from stock</option></select></div>
                <div class="form-group"><label>Quantity used</label><input type="number" id="reportQtyUsed" min="0" step="0.01" placeholder="In the stock unit"><small class="field-hint" id="reportQtyHint">It comes out of inventory when the report is saved.</small></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Cost (ZMW)</label>
                    <input type="number" id="reportCost" min="0" step="0.01" placeholder="0.00" inputmode="decimal">
                    <small class="field-hint" id="costHint">Include product, labour and fuel.</small>
                </div>
                <div class="form-group"><label>Did it work?</label>
                    <select id="reportOutcome">
                        <option value="">Too early to tell</option>
                        <option value="effective">Yes, effective</option>
                        <option value="partial">Partly</option>
                        <option value="ineffective">No, ineffective</option>
                    </select>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Follow-up inspection</label><input type="date" id="reportFollowup"></div>
                <div class="form-group followup-quick">
                    <label>&nbsp;</label>
                    <button type="button" class="btn-secondary" id="btnQuickFollowup">Set follow-up in <span id="quickFollowupDays">3</span> days</button>
                </div>
            </div>
            <div class="form-group">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;" id="expenseRow">
                    <input type="checkbox" id="reportRecordExpense" checked> Also record this cost as an expense in Finance
                </label>
            </div>
            <div class="form-group">
                <label>Notes / control measure</label>
                <input type="text" id="reportControl" maxlength="255" placeholder="Anything else worth remembering">
            </div>
            <div class="form-group">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" id="reportResolved"> Mark as resolved
                </label>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="reportModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Report</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/photo-diagnose.js', 'js/pests.js']); ?>
