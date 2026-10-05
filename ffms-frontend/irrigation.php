<?php include 'includes/layout.php'; layoutHead('Irrigation'); layoutSidebar('irrigation.php'); layoutTopbar('Irrigation & Water Management'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>


<div class="tabs">
    <button class="tab-btn is-active" data-tab="systems">Irrigation Systems</button>
    <button class="tab-btn" data-tab="schedules">Schedules</button>
</div>

<!-- Systems tab -->
<div id="tab-systems">
    <div class="page-header">
        <h2>Irrigation Systems</h2>
        <button class="btn-primary" id="btnAddSystem" data-can="irrigation_systems:create">+ Add System</button>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Field</th><th>Farm</th><th>Type</th><th>Water Source</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody id="systemsBody"><tr><td colspan="6" class="state-loading">Loading systems…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- Schedules tab -->
<div id="tab-schedules" style="display:none;">
    <div class="page-header">
        <h2>Irrigation Schedules</h2>
        <button class="btn-primary" id="btnAddSchedule" data-can="irrigation_schedules:create">+ Add Schedule</button>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Date</th><th>System ID</th><th>Duration (min)</th><th>Water Used (L)</th><th>Cost</th><th>Actions</th></tr></thead>
            <tbody id="schedulesBody"><tr><td colspan="6" class="state-loading">Loading schedules…</td></tr></tbody>
        </table>
    </div>
</div>

<!-- System Modal -->
<div class="modal-overlay" id="systemModal">
    <div class="modal">
        <div class="modal-header"><h3 id="systemModalTitle">Add Irrigation System</h3><button class="modal-close" data-close="systemModal">&times;</button></div>
        <form id="systemForm">
            <input type="hidden" id="systemId">
            <div class="form-row-2">
                <div class="form-group"><label>Field *</label><select id="systemFieldId" required data-searchable data-search-placeholder="Search fields by name, farm or soil…"><option value="">Select field…</option></select></div>
                <div class="form-group"><label>Type *</label>
                    <select id="systemType" required>
                        <option value="drip">Drip</option><option value="sprinkler">Sprinkler</option>
                        <option value="flood">Flood</option><option value="other">Other</option>
                    </select>
                </div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Water Source</label><input type="text" id="systemSource" placeholder="e.g. Borehole, Dam"></div>
                <div class="form-group"><label>Status</label>
                    <select id="systemStatus">
                        <option value="active">Active</option><option value="inactive">Inactive</option><option value="maintenance">Maintenance</option>
                    </select>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="systemModal">Cancel</button>
                <button type="submit" class="btn-primary">Save System</button>
            </div>
        </form>
    </div>
</div>

<!-- Schedule Modal -->
<div class="modal-overlay" id="scheduleModal">
    <div class="modal">
        <div class="modal-header"><h3>Add Schedule</h3><button class="modal-close" data-close="scheduleModal">&times;</button></div>
        <form id="scheduleForm">
            <div class="form-row-2">
                <div class="form-group"><label>System *</label><select id="schedSystemId" required><option value="">Select system…</option></select></div>
                <div class="form-group"><label>Scheduled Date *</label><input type="date" id="schedDate" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Duration (min)</label><input type="number" id="schedDuration"></div>
                <div class="form-group"><label>Water Used (L)</label><input type="number" step="0.01" id="schedWater"></div>
            </div>
            <div class="form-group"><label>Cost</label><input type="number" step="0.01" id="schedCost"></div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="scheduleModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Schedule</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/irrigation.js']); ?>
