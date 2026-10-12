<?php include 'includes/layout.php'; layoutHead('Reports'); layoutSidebar('reports.php'); layoutTopbar('Reports & Analytics'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<div class="page-header" data-lead>
    <h2>Generate Reports</h2>
</div>

<!-- Report controls -->
<div class="panel-card" style="margin-bottom:22px;">
    <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;">
        <div class="form-group" style="margin:0;flex:1;min-width:160px;">
            <label>Report Type</label>
            <select id="reportType">
                <option value="farm-performance">Farm performance (overview)</option>
                <option value="financial">Financial</option>
                <option value="crop-production">Crop Production</option>
                <option value="livestock">Livestock</option>
                <option value="inventory">Inventory</option>
                <option value="labour">Labour</option>
                <option value="equipment">Equipment</option>
                <option value="sales">Sales</option>
                <option value="irrigation">Irrigation &amp; water</option>
                <option value="pest-disease">Pest &amp; disease</option>
                <option value="profitability">Profitability by crop</option>
            </select>
        </div>
        <div class="form-group" style="margin:0;flex:1;min-width:140px;">
            <label>From Date</label>
            <input type="date" id="reportFrom">
        </div>
        <div class="form-group" style="margin:0;flex:1;min-width:140px;">
            <label>To Date</label>
            <input type="date" id="reportTo">
        </div>
        <div class="form-group" style="margin:0;flex:1;min-width:160px;">
            <label>Farm</label>
            <select id="reportFarm"><option value="">All farms</option></select>
        </div>
        <button class="btn-primary" id="btnGenerate" style="height:42px;white-space:nowrap;">Generate Report</button>
    </div>
</div>

<!-- Summary cards (filled by JS) -->
<div class="summary-row" id="reportSummaryRow" style="display:none;"></div>

<section class="panel-card chart-panel" id="reportCharts" style="display:none;"><div class="card-head"><h3 id="reportChartTitle">Report chart</h3><div class="legend" id="reportChartLegend"></div></div><div class="chart-wrap"><canvas id="reportChartA"></canvas></div></section>

<!-- Report output table -->
<div id="reportOutput" style="display:none;">
    <div class="page-header" style="margin-top:4px;">
        <h2 id="reportTitle">Report</h2>
        <button class="btn-secondary" id="btnPrint" onclick="window.print()">Print / Save PDF</button>
    </div>
    <div class="table-wrap">
        <table class="data-table" id="reportTable">
            <thead id="reportHead"></thead>
            <tbody id="reportBody"></tbody>
        </table>
    </div>
    <p class="panel-note" id="reportNote"></p>
</div>

<?php layoutFooter(['js/reports.js']); ?>
