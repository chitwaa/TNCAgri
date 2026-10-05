<?php include 'includes/layout.php'; layoutHead('Weather'); layoutSidebar('weather.php'); layoutTopbar('Weather & Environment'); ?>
<div id="pageAlert" class="page-alert" style="display:none;"></div>

<!-- Forecast (Open-Meteo, cached) -->
<div class="outlook-head">
    <div><h2 id="outlookTitle">Forecast</h2><p class="outlook-meta" id="outlookMeta">Loading…</p></div>
    <button class="btn-secondary" id="btnRefreshWx"><?php echo ffmsIconSized('refresh', 16); ?>Refresh</button>
</div>
<div id="outlookBanner"></div>
<div id="outlookNow" class="wx-hero-slot"></div>
<div id="outlookDays" class="wx-week-slot"></div>
<div id="outlookTiles" class="wx-tiles"></div>
<div class="panel" id="pastPanel" style="display:none;">
    <h3>Rain over the last 10 days</h3>
    <div id="pastRain"></div>
    <p class="panel-note">Observed days are saved automatically into your weather history, building a record for seasonal analysis.</p>
</div>

<div class="page-header" style="margin-top:8px;">
    <div>
        <h2>Your rain gauge log</h2>
        <p class="modal-hint" style="margin-top:2px;">Log rainfall from your own gauge for a more accurate record than the forecast model.</p>
    </div>
    <button class="btn-primary" id="btnAddLog" data-can="weather:create">+ Log weather</button>
</div>


<section class="panel-card chart-panel" id="wxCharts"><div class="card-head"><h3>Rainfall and temperature, last 14 readings</h3><div class="legend"><span class="legend-item rain"><i></i> Rainfall (mm)</span><span class="legend-item expenses"><i></i> Temperature (&deg;C)</span></div></div><div class="chart-wrap"><canvas id="weatherChart"></canvas></div></section>

<div class="table-wrap">
    <table class="data-table">
        <thead><tr><th>Date</th><th>Farm</th><th>Rainfall (mm)</th><th>Temp (°C)</th><th>Humidity (%)</th><th>Source</th><th>Actions</th></tr></thead>
        <tbody id="weatherBody"><tr><td colspan="7" class="state-loading">Loading logs…</td></tr></tbody>
    </table>
</div>

<!-- Log Modal -->
<div class="modal-overlay" id="logModal">
    <div class="modal">
        <div class="modal-header"><h3 id="logModalTitle">Log Weather</h3><button class="modal-close" data-close="logModal">&times;</button></div>
        <form id="logForm">
            <input type="hidden" id="logId">
            <div class="form-row-2">
                <div class="form-group"><label>Farm *</label><select id="logFarmId" required><option value="">Select farm…</option></select></div>
                <div class="form-group"><label>Date *</label><input type="date" id="logDate" required></div>
            </div>
            <div class="form-row-2">
                <div class="form-group"><label>Rainfall (mm)</label><input type="number" step="0.01" id="logRain"></div>
                <div class="form-group"><label>Temperature (°C)</label><input type="number" step="0.1" id="logTemp"></div>
            </div>
            <div class="form-group"><label>Humidity (%)</label><input type="number" step="0.1" id="logHumidity" min="0" max="100"></div>
            <div class="modal-actions">
                <button type="button" class="btn-secondary" data-close="logModal">Cancel</button>
                <button type="submit" class="btn-primary">Save Log</button>
            </div>
        </form>
    </div>
</div>

<?php layoutFooter(['js/weather.js']); ?>
