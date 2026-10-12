<?php include 'includes/layout.php'; layoutHead('Audit Log'); layoutSidebar('audit.php'); layoutTopbar('Audit Log & Backup'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Events shown</div><div class="s-value" id="sumEvents">—</div></div>
    <div class="summary-card" style="border-left-color:#e57373;"><div class="s-label">Failed logins</div><div class="s-value" id="sumFailed">—</div></div>
    <div class="summary-card" style="border-left-color:#f2b84b;"><div class="s-label">Access denied</div><div class="s-value" id="sumDenied">—</div></div>
    <div class="summary-card"><div class="s-label">Deletions</div><div class="s-value" id="sumDeletes">—</div></div>
</div>

<div class="page-header" data-lead>
    <h2>Activity trail</h2>
    <div class="pt-actions">
        <button class="btn-secondary" id="btnVerify"><?php echo ffmsIconSized('check', 16); ?>Verify integrity</button>
        <button class="btn-primary" id="btnBackup" data-can="backup:download"><?php echo ffmsIconSized('download', 16); ?>Download backup</button>
    </div>
</div>
<div class="wx-banner" id="auditIntegrity" style="display:none"></div>
<p class="modal-hint">The trail is tamper-evident: every entry carries a fingerprint (SHA-256) of the entry before it, so changing or removing any entry breaks the chain, and <strong>Verify integrity</strong> shows where. Every sign-in, denied action, deletion, money movement and change to users or farm access is recorded here. The backup is a complete SQL copy of the database &mdash; store it somewhere safe, it contains password hashes.</p>

<div class="search-bar">
    <input type="text" id="auditSearch" placeholder="Search action or details (e.g. DELETE, LOGIN_FAILED, farm name)…">
    <input type="date" id="auditFrom" title="From">
    <input type="date" id="auditTo" title="To">
    <button class="btn-secondary" id="btnAuditReset">Reset</button>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th><th>IP address</th></tr></thead>
        <tbody id="auditBody"><tr><td colspan="5" class="state-loading">Loading audit log…</td></tr></tbody>
    </table>
</div>
<p class="panel-note">Showing the most recent 200 matching events.</p>

<?php layoutFooter(['js/audit.js']); ?>
