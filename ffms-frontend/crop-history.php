<?php include 'includes/layout.php'; layoutHead('Crop History'); layoutSidebar('crop-history.php'); layoutTopbar('Crop History'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="page-header" data-lead>
    <h2>Compare a crop across its growing cycles</h2>
    <div class="pt-actions">
        <select id="chCrop" aria-label="Crop"><option value="">Choose a crop…</option></select>
        <button class="btn-primary" id="btnAnalyse" data-can="crop_history:analyse" disabled><?php echo ffmsIconSized('spark', 16); ?>Analyse</button>
    </div>
</div>
<p class="modal-hint">Every planting of a crop is one growing cycle with its own records: soil preparation, fertiliser, spraying, irrigation, pests, growth, harvest and yield. Planting the crop again starts a new cycle and leaves the earlier ones as they were. Everything below comes from what was recorded; nothing is estimated, and what is missing is shown.</p>

<div id="chPick" class="cycle-pick" hidden>
    <span class="cycle-pick-label">Cycles to compare:</span>
    <div id="chCycles" class="cycle-chips"></div>
</div>

<div class="summary-row" id="chSummary" hidden></div>
<div id="chNotice"></div>

<div id="chBody" hidden>
    <div class="two-col">
        <section class="panel-card chart-panel"><div class="card-head"><h3>Yield per cycle (t/ha)</h3></div><div class="chart-wrap"><canvas id="chYield"></canvas></div><p class="chart-note" id="chYieldNote"></p></section>
        <section class="panel-card chart-panel"><div class="card-head"><h3>Fertiliser and spray applications</h3></div><div class="chart-wrap"><canvas id="chInputs"></canvas></div><p class="chart-note" id="chInputsNote"></p></section>
    </div>
    <div class="two-col">
        <section class="panel-card chart-panel"><div class="card-head"><h3>Pest and disease reports</h3></div><div class="chart-wrap"><canvas id="chPests"></canvas></div><p class="chart-note">Reports by severity, and scouting findings that called for action.</p></section>
        <section class="panel-card chart-panel"><div class="card-head"><h3>Water and yield</h3></div><div class="chart-wrap"><canvas id="chWater"></canvas></div><p class="chart-note" id="chWaterNote"></p></section>
    </div>
    <section class="panel-card chart-panel"><div class="card-head"><h3>Planting, growing time and harvest</h3></div><div class="chart-wrap chart-tall"><canvas id="chTimeline"></canvas></div></section>
    <section class="panel-card chart-panel"><div class="card-head"><h3>Spray programmes: when each spray went on, and its result</h3></div><div class="chart-wrap chart-tall"><canvas id="chSprays"></canvas></div>
        <p class="chart-note">Days after planting. Green: effective, amber: partly, red: not effective, grey: result not recorded.</p></section>

    <section class="panel-card">
        <div class="card-head"><h3>Side by side</h3></div>
        <div class="table-wrap" style="box-shadow:none;"><table class="data-table compare-table" id="chCompare"></table></div>
    </section>

    <section class="panel-card">
        <div class="card-head"><h3>Spray and fertiliser programmes by cycle</h3></div>
        <div class="reference-banner">These are records of what was done, for comparison. They are not recommendations: choose any treatment for the pest or disease you find now, the crop's current stage and the product label (rate, interval, pre-harvest interval, protective equipment).</div>
        <div id="chPrograms"></div>
    </section>

    <section class="panel-card" id="chAnalysis">
        <div class="card-head"><h3>Analysis</h3><div class="pt-actions"><select id="chOldAnalyses" aria-label="Earlier analyses" hidden></select><button class="btn-secondary" id="btnPrint" hidden><?php echo ffmsIconSized('download', 16); ?>Print report</button></div></div>
        <div id="chAnalysisBody"><p class="state-empty">Press <strong>Analyse</strong> to have the cycles compared and explained. Findings are marked as shown by the data or as a hypothesis, and every figure is checked against your records.</p></div>
    </section>
</div>

<?php layoutFooter(['js/crop-history.js']); ?>
