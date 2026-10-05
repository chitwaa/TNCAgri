<?php include 'includes/layout.php'; layoutHead('Labour'); layoutSidebar('labour.php'); layoutTopbar('Labour & Workforce'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<!-- ═════════ Worker view: only my own tasks and attendance ═════════ -->
<div id="workerView" style="display:none;">
    <div class="summary-row">
        <div class="summary-card"><div class="s-label">Pending tasks</div><div class="s-value" id="myPending">—</div></div>
        <div class="summary-card"><div class="s-label">Completed</div><div class="s-value" id="myDone">—</div></div>
        <div class="summary-card"><div class="s-label">Present this month</div><div class="s-value" id="myPresent">—</div></div>
    </div>
    <div class="panel">
        <div class="page-header"><h2>My tasks</h2></div>
        <div id="myTasks"></div>
    </div>
    <div class="panel">
        <div class="page-header"><h2>My attendance</h2><button class="btn-primary" id="btnCheckIn" data-can="employee_attendance:create">Mark me present today</button></div>
        <div id="myAttendance"></div>
    </div>
</div>

<!-- ═════════ Manager / owner / accountant view ═════════ -->
<div id="staffView" style="display:none;">
    <div class="summary-row">
        <div class="summary-card"><div class="s-label">Total Employees</div><div class="s-value" id="sumEmp">—</div></div>
        <div class="summary-card"><div class="s-label">Present Today</div><div class="s-value" id="sumPresent">—</div></div>
        <div class="summary-card" style="border-left-color:#f9a825;"><div class="s-label">Pending Tasks</div><div class="s-value" id="sumTasks">—</div></div>
    </div>


    <div class="tabs">
        <button class="tab-btn is-active" data-tab="team">Team</button>
        <button class="tab-btn" data-tab="tasks" data-can="employee_tasks:list">Tasks</button>
        <button class="tab-btn" data-tab="payroll" data-can="payroll:view">Payroll &amp; cost</button>
    </div>

    <!-- Team -->
    <div id="tab-team">
        <div class="page-header">
            <h2>Employees</h2>
            <button class="btn-primary" id="btnAddEmp" data-can="employees:create">+ Add Employee</button>
        </div>
        <div class="search-bar"><input type="text" id="empSearch" placeholder="Search by name or role…"></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Name</th><th>Role</th><th>Phone</th><th>Wage Rate</th><th>Wage Type</th><th>Farm</th><th>Today</th><th>Pending Tasks</th><th>Actions</th></tr></thead>
                <tbody id="empBody"><tr><td colspan="9" class="state-loading">Loading employees…</td></tr></tbody>
            </table>
        </div>
    </div>

    <!-- Tasks -->
    <div id="tab-tasks" style="display:none;">
        <div class="page-header">
            <h2>Task allocation</h2>
            <button class="btn-primary" id="btnAddTask" data-can="employee_tasks:create">+ Assign task</button>
        </div>
        <div class="search-bar">
            <select id="taskStatus"><option value="">All tasks</option><option value="pending" selected>Pending</option><option value="done">Done</option></select>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Date</th><th>Employee</th><th>Task</th><th>Farm</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody id="taskBody"><tr><td colspan="6" class="state-loading">Loading tasks…</td></tr></tbody>
            </table>
        </div>
    </div>

    <!-- Payroll -->
    <div id="tab-payroll" style="display:none;">
        <div class="page-header">
            <h2>Payroll &amp; labour cost</h2>
            <button class="btn-primary" id="btnPostPayroll" data-can="payroll:post">Record as expense in Finance</button>
        </div>
        <div class="search-bar">
            <label class="inline-label">Month <input type="month" id="payMonth"></label>
            <label class="inline-label" id="payFarmWrap" style="display:none;">Farm <select id="payFarm"></select></label>
        </div>
        <div class="summary-row">
            <div class="summary-card"><div class="s-label">Total labour cost</div><div class="s-value" id="payTotal">—</div></div>
            <div class="summary-card"><div class="s-label">Employees paid</div><div class="s-value" id="payCount">—</div></div>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Employee</th><th>Farm</th><th>Pay type</th><th>Rate</th><th>Present</th><th>Half days</th><th>Absent</th><th>Gross pay</th></tr></thead>
                <tbody id="payBody"><tr><td colspan="8" class="state-loading">Loading payroll…</td></tr></tbody>
            </table>
        </div>
        <p class="panel-note" id="payNote"></p>
    </div>
</div>

<!-- Employee Modal -->
<div class="modal-overlay" id="empModal">
    <div class="modal">
        <div class="modal-header"><h3 id="empModalTitle">Add Employee</h3><button class="modal-close" data-close="empModal">&times;</button></div>
        <form id="empForm">
            <input type="hidden" id="empId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label><select id="empFarmId" required><option value="">Select farm…</option></select></div>
                <div class="form-group"><label>Full Name *</label><input type="text" id="empName" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Role / Position</label><input type="text" id="empRole" placeholder="e.g. Field Assistant"></div>
                <div class="form-group"><label>Phone</label><input type="tel" id="empPhone"></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Wage Rate</label><input type="number" step="0.01" id="empWage"></div>
                <div class="form-group"><label>Wage Type</label>
                    <select id="empWageType"><option value="monthly">Monthly</option><option value="daily">Daily</option></select>
                </div>
            </div>
            <div class="form-group">
                <label>Linked login account <span class="hint-inline">(optional)</span></label>
                <select id="empUserId" data-searchable data-search-placeholder="Search farm team members…"><option value="">None — no login</option></select>
                <small class="field-hint">Link a worker's login so they can see their own tasks and mark their own attendance. Only people on this farm's team appear here.</small>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="empModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Employee</button>
            </div>
        </form>
    </div>
</div>

<!-- Attendance Modal -->
<div class="modal-overlay" id="attendModal">
    <div class="modal">
        <div class="modal-header"><h3>Log Attendance</h3><button class="modal-close" data-close="attendModal">&times;</button></div>
        <form id="attendForm">
            <input type="hidden" id="attendEmpId">
            <p id="attendEmpName" style="font-weight:600;margin-bottom:14px;"></p>
            <div class="form-row-2">
                <div class="form-group"><label>Date *</label><input type="date" id="attendDate" required></div>
                <div class="form-group"><label>Status *</label>
                    <select id="attendStatus">
                        <option value="present">Present</option>
                        <option value="absent">Absent</option>
                        <option value="half_day">Half Day</option>
                    </select>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="attendModal">Cancel</button>
                <button type="submit" class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Task Modal -->
<div class="modal-overlay" id="taskModal">
    <div class="modal">
        <div class="modal-header"><h3>Assign a task</h3><button class="modal-close" data-close="taskModal">&times;</button></div>
        <form id="taskForm">
            <div class="form-group"><label>Employee *</label>
                <select id="taskEmployee" required data-searchable data-search-placeholder="Search employees…"><option value="">Select employee…</option></select>
            </div>
            <div class="form-group"><label>Due date *</label><input type="date" id="taskDate" required></div>
            <div class="form-group"><label>Task *</label><input type="text" id="taskDesc" required maxlength="200" placeholder="e.g. Weed field 2, spray block B"></div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="taskModal">Cancel</button>
                <button type="submit" class="btn-primary">Assign</button>
            </div>
        </form>
    </div>
</div>
<?php layoutFooter(['js/labour.js']); ?>
