<?php include 'includes/layout.php'; layoutHead('Notifications'); layoutSidebar('notifications.php'); layoutTopbar('Notifications & Alerts'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="page-header" data-lead>
    <h2>Notifications</h2>
    <button class="btn-secondary" id="btnMarkAll">Mark All Read</button>
</div>

<div class="panel-card" id="deliveryCard" hidden>
    <h3>Send alerts to me by</h3>
    <label class="pref-row"><input type="checkbox" id="prefEmail"> <span><strong>Email</strong><small id="prefEmailNote" class="cell-sub"></small></span></label>
    <label class="pref-row"><input type="checkbox" id="prefSms"> <span><strong>SMS</strong><small id="prefSmsNote" class="cell-sub"></small></span></label>
    <div><button type="button" class="btn-secondary" id="btnSavePrefs">Save</button></div>
</div>


<div class="search-bar">
    <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer;">
        <input type="checkbox" id="unreadOnly" checked> Unread only
    </label>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>Time</th><th>Type</th><th>Message</th><th>Status</th><th>Action</th></tr></thead>
        <tbody id="notifBody"><tr><td colspan="5" class="state-loading">Loading notifications…</td></tr></tbody>
    </table>
</div>

<?php layoutFooter(['js/notifications.js']); ?>
