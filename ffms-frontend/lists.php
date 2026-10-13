<?php include 'includes/layout.php'; layoutHead('Dropdown Lists'); layoutSidebar('lists.php'); layoutTopbar('Dropdown Lists'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="summary-row">
    <div class="summary-card"><div class="s-label">Lists</div><div class="s-value" id="sumLists">—</div></div>
    <div class="summary-card"><div class="s-label">Added by people</div><div class="s-value" id="sumAdded">—</div></div>
    <div class="summary-card"><div class="s-label">Added, not used</div><div class="s-value" id="sumUnused">—</div></div>
</div>

<p class="modal-hint">Every dropdown with an <strong>Other</strong> choice can grow: choosing Other and typing a name adds it to that list for everyone once the record is saved, and a name already on the list (in any spelling or letter case) is reused instead of added twice. Here you can correct the spelling of an option someone added, or remove one that no record uses. Built-in options stay as they are.</p>

<div class="search-bar">
    <input type="text" id="listSearch" placeholder="Search options…">
    <select id="listPick"><option value="">All lists</option></select>
    <label style="display:flex;align-items:center;gap:6px;font-size:0.9rem;cursor:pointer;">
        <input type="checkbox" id="addedOnly"> Added by people only
    </label>
</div>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>List</th><th>Option</th><th>Where it came from</th><th>Records using it</th><th></th></tr></thead>
        <tbody id="listBody"><tr><td colspan="5" class="state-loading">Loading…</td></tr></tbody>
    </table>
</div>

<?php layoutFooter(['js/lists.js']); ?>
