<?php include 'includes/layout.php'; layoutHead('Dashboard'); layoutSidebar('dashboard.php'); layoutTopbar('Farm Dashboard'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<header class="dash-head">
    <div>
        <h1 id="welcomeTitle">Welcome</h1>
        <p id="welcomeSub">Preparing your farm overview…</p>
    </div>
    <div class="pt-actions" id="dashActions"></div>
</header>

<div id="dashRoot">
    <div class="state-loading">Loading your dashboard…</div>
</div>

<?php layoutFooter(['js/dashboard.js']); ?>
