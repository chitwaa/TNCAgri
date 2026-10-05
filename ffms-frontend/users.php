<?php include 'includes/layout.php'; layoutHead('User Management'); layoutSidebar('users.php'); layoutTopbar('User Management'); ?>

<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="tabs">
    <button class="tab-btn is-active" data-tab="requests">Account Requests <span class="notif-badge" id="requestsBadge" style="display:none;"></span></button>
    <button class="tab-btn" data-tab="users">Active Users</button>
    <button class="tab-btn" data-tab="create">Create User</button>
    <button class="tab-btn" data-tab="roles">Roles &amp; Access</button>
</div>

<!-- ── Account Requests ─────────────────────────────────────────────────── -->
<div id="tab-requests">
    <div class="page-header">
        <h2>Pending Account Requests</h2>
        <button class="btn-secondary" id="btnRefreshRequests"><?php echo ffmsIconSized('refresh', 16); ?>Refresh</button>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr>
                <th>Name</th><th>Email</th><th>Requested Role</th><th>Phone</th>
                <th>Submitted</th><th>Actions</th>
            </tr></thead>
            <tbody id="requestsBody">
                <tr><td colspan="6" class="state-loading">Loading requests…</td></tr>
            </tbody>
        </table>
    </div>
</div>

<!-- ── Active Users ─────────────────────────────────────────────────────── -->
<div id="tab-users" style="display:none;">
    <div class="page-header">
        <h2>Active Users</h2>
    </div>

    <div class="search-bar">
        <input type="text" id="userSearch" placeholder="Search by name or email…">
        <select id="userRoleFilter">
            <option value="">All roles</option>
            <option value="admin">Admin</option>
            <option value="farm_owner">Farm Owner</option>
            <option value="manager">Manager</option>
            <option value="agronomist">Agronomist</option>
            <option value="accountant">Accountant</option>
            <option value="worker">Worker</option>
        </select>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr>
                <th>Name</th><th>Email</th><th>Role</th><th>Farms</th><th>Status</th><th>Created</th><th>Actions</th>
            </tr></thead>
            <tbody id="usersBody">
                <tr><td colspan="7" class="state-loading">Loading users…</td></tr>
            </tbody>
        </table>
    </div>
</div>

<!-- ── Create User ──────────────────────────────────────────────────────── -->
<div id="tab-create" style="display:none;">
    <div class="page-header"><h2>Create User Directly</h2></div>
    <div class="panel-card" style="max-width:480px;">
        <form id="createUserForm">
            <div class="form-group"><label>Full Name *</label><input type="text" id="newName" required></div>
            <div class="form-group"><label>Email *</label><input type="email" id="newEmail" required></div>
            <div class="form-group"><label>Password *</label><input type="password" id="newPassword" required minlength="8" placeholder="Min 8 characters"></div>
            <div class="form-group"><label>Role *</label>
                <select id="newRole" required>
                    <option value="">Select role…</option>
                    <option value="admin">Admin</option>
                    <option value="farm_owner">Farm Owner</option>
                    <option value="manager">Manager</option>
                    <option value="agronomist">Agronomist</option>
                    <option value="accountant">Accountant</option>
                    <option value="worker">Worker</option>
                </select>
            </div>
            <button type="submit" class="btn-primary">Create User</button>
        </form>
    </div>
</div>

<!-- ── Roles & Access matrix (read from the live RBAC config) ───────────── -->
<div id="tab-roles" style="display:none;">
    <div class="page-header"><h2>Roles &amp; Access</h2></div>
    <p class="modal-hint">This is the live permission matrix the server enforces. <strong>V</strong> view · <strong>C</strong> create · <strong>E</strong> edit · <strong>D</strong> delete. On top of this, staff only ever see the farms they were added to.</p>
    <div class="table-wrap"><table class="data-table matrix-table" id="rolesMatrix"><tbody><tr><td class="state-loading">Loading…</td></tr></tbody></table></div>
</div>

<!-- ── Approve Modal (with role override) ──────────────────────────────── -->
<div class="modal-overlay" id="approveModal">
    <div class="modal">
        <div class="modal-header">
            <h3>Approve Account Request</h3>
            <button class="modal-close" data-close="approveModal">&times;</button>
        </div>
        <div id="approveUserInfo" style="background:#fff8ef;border-radius:8px;padding:12px 14px;margin-bottom:16px;font-size:.93rem;color:#5a4030;"></div>
        <div class="form-group">
            <label>Assign Role</label>
            <select id="approveRole">
                <option value="farm_owner">Farm Owner</option>
                <option value="manager">Manager</option>
                <option value="agronomist">Agronomist</option>
                <option value="accountant">Accountant</option>
                <option value="worker">Worker</option>
                <option value="admin">Admin</option>
            </select>
        </div>
        <div class="form-group" id="approveFarmsGroup">
            <label>Give access to these farms</label>
            <div id="approveFarms" class="check-list"><span class="state-loading">Loading farms…</span></div>
            <small class="field-hint">Managers, agronomists, workers and accountants only see the farms ticked here. You can change this later from the farm's Team button.</small>
        </div>
        <input type="hidden" id="approveUserId">
        <div class="modal-actions">
            <button type="button" class="btn-secondary" data-close="approveModal">Cancel</button>
            <button type="button" class="btn-primary" id="btnConfirmApprove"><?php echo ffmsIconSized('tick', 16); ?>Approve &amp; Activate</button>
        </div>
    </div>
</div>

<!-- ── Edit User Modal ──────────────────────────────────────────────────── -->
<div class="modal-overlay" id="editUserModal">
    <div class="modal">
        <div class="modal-header">
            <h3>Edit User</h3>
            <button class="modal-close" data-close="editUserModal">&times;</button>
        </div>
        <form id="editUserForm">
            <input type="hidden" id="editUserId">
            <div class="form-group"><label>Full Name</label><input type="text" id="editName"></div>
            <div class="form-group"><label>Role</label>
                <select id="editRole">
                    <option value="admin">Admin</option>
                    <option value="farm_owner">Farm Owner</option>
                    <option value="manager">Manager</option>
                    <option value="agronomist">Agronomist</option>
                    <option value="accountant">Accountant</option>
                    <option value="worker">Worker</option>
                </select>
            </div>
            <div class="form-group"><label>Status</label>
                <select id="editActive">
                    <option value="1">Active</option>
                    <option value="0">Disabled</option>
                </select>
            </div>
            <div class="form-group"><label>New Password <small style="font-weight:normal;color:#888;">(leave blank to keep current)</small></label>
                <input type="password" id="editPassword" placeholder="Leave blank to keep unchanged">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="editUserModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/users.js']); ?>
