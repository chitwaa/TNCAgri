<?php include 'includes/layout.php'; layoutHead('Advisor'); layoutSidebar('advisor.php'); layoutTopbar('Farm Advisor'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>
<div class="wx-banner info">These are the farm's rule-based recommendations, each with the reasons it was raised. <a href="assistant.php"><strong>Sprout</strong></a> builds on them: ask it a question in plain words, or open your daily briefing.</div>

<div class="summary-row">
    <div class="summary-card" style="border-left-color:#d9534f;"><div class="s-label">Urgent</div><div class="s-value" id="cntUrgent">—</div></div>
    <div class="summary-card" style="border-left-color:#f2b84b;"><div class="s-label">Act soon</div><div class="s-value" id="cntHigh">—</div></div>
    <div class="summary-card" style="border-left-color:#52a65a;"><div class="s-label">Plan ahead</div><div class="s-value" id="cntNormal">—</div></div>
</div>

<div class="page-header" data-lead>
    <h2>Recommendations</h2>
    <button class="btn-secondary" id="btnAdvRefresh"><?php echo ffmsIconSized('refresh', 16); ?>Refresh weather &amp; advice</button>
</div>
<p class="modal-hint">Every suggestion shows what it is based on. Tap <strong>Why this advice?</strong> to see the facts and the confidence level. These are aids to your judgement, not instructions.</p>

<div id="advFarms"></div>
<div class="chip-row" id="advChips"></div>
<div id="advList" class="adv-list"><div class="state-loading" style="padding:30px;">Working out your advice…</div></div>
<p class="panel-note" id="advDisclaimer"></p>

<?php layoutFooter(['js/advisor.js']); ?>
