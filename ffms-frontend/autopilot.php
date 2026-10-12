<?php include 'includes/layout.php'; layoutHead('Autopilot'); layoutSidebar('autopilot.php'); layoutTopbar('Autopilot'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div id="apRoot" class="dash-stack">
    <div class="state-loading">Loading the Autopilot…</div>
</div>

<?php layoutFooter(['js/autopilot.js']); ?>
