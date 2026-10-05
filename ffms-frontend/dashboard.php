<?php include 'includes/layout.php'; layoutHead('Dashboard'); layoutSidebar('dashboard.php'); layoutTopbar('Dashboard'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div id="dashRoot">
    <div class="state-loading">Loading your dashboard…</div>
</div>

<?php layoutFooter(['js/dashboard.js']); ?>
