/**
 * TNC Agri shared Chart.js helpers
 * Charts are used sparingly (dashboard trend, finance, harvest, sales, weather, reports): only where a picture
 * shows something a table cannot. Colours follow the palette in css/ui.css; axis and grid colours are read from
 * the theme when a chart is drawn, so dark mode gets light text.
 */
(function (global) {
    "use strict";

    var instances = {};
    var FONT = '"Inter", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif';
    var PALETTE = [
        "#c65a1e", "#3d6f55", "#e08a3c", "#8f3b17", "#c9891b",
        "#657a35", "#d9534f", "#88462a", "#f4b47e", "#4f6126",
        "#a8431a", "#b89b7a"
    ];

    /** A theme colour, read when the chart is drawn. */
    function cssVar(name, fallback) {
        try { return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback; } catch (e) { return fallback; }
    }

    /** 45000 -> "45k", 1200000 -> "1.2M": axis labels stay short. */
    function compact(n) {
        var v = Number(n);
        if (!isFinite(v)) return n;
        var a = Math.abs(v);
        if (a >= 1e6) return (v / 1e6).toFixed(a >= 1e7 ? 0 : 1).replace(/\.0$/, "") + "M";
        if (a >= 1e3) return (v / 1e3).toFixed(a >= 1e4 ? 0 : 1).replace(/\.0$/, "") + "k";
        return String(v);
    }

    function theme() {
        return {
            tick: cssVar("--muted", "#785e4c"),
            grid: cssVar("--border", "#ead9c4"),
            text: cssVar("--text-2", "#4a3428"),
            tipBg: cssVar("--text", "#2b1a13"),
            tipText: cssVar("--surface", "#ffffff")
        };
    }

    function baseOptions() {
        var t = theme();
        return {
            responsive: true,
            maintainAspectRatio: false,
            layout: { padding: { top: 18, right: 8 } },
            animation: { duration: 500 },
            interaction: { mode: "index", intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    enabled: true, backgroundColor: t.tipBg, titleColor: t.tipText, bodyColor: t.tipText,
                    padding: 8, cornerRadius: 3, boxPadding: 4, usePointStyle: true,
                    titleFont: { weight: "600" }
                }
            }
        };
    }

    function axes(extra) {
        var t = theme();
        var tick = { color: t.tick, font: { size: 12 } };
        return Object.assign({
            x: { grid: { display: false }, border: { display: false }, ticks: Object.assign({ maxRotation: 0, autoSkipPadding: 12 }, tick) },
            y: {
                beginAtZero: true, grace: "12%", border: { display: false }, grid: { color: t.grid },
                ticks: Object.assign({ maxTicksLimit: 5, padding: 8, callback: compact }, tick)
            }
        }, extra || {});
    }

    function destroy(id) {
        if (instances[id]) { instances[id].destroy(); delete instances[id]; }
    }
    function canvasReady(id) { return !!(document.getElementById(id) && global.Chart); }

    function deepMerge(a, b) {
        var out = Object.assign({}, a);
        Object.keys(b || {}).forEach(function (k) {
            out[k] = (b[k] && typeof b[k] === "object" && !Array.isArray(b[k]) && a && typeof a[k] === "object" && !Array.isArray(a[k]))
                ? deepMerge(a[k], b[k]) : b[k];
        });
        return out;
    }

    function render(id, config) {
        if (!canvasReady(id)) return null;
        destroy(id);
        global.Chart.defaults.font.family = FONT;
        global.Chart.defaults.font.size = 12;
        instances[id] = new global.Chart(document.getElementById(id), config);
        return instances[id];
    }

    function colors(count) {
        var out = [];
        for (var i = 0; i < count; i++) out.push(PALETTE[i % PALETTE.length]);
        return out;
    }

    function doughnut(id, labels, data, options) {
        labels = labels && labels.length ? labels : ["No data"];
        data = data && data.length ? data : [1];
        var empty = labels[0] === "No data";
        return render(id, {
            type: "doughnut",
            data: { labels: labels, datasets: [{ data: data, backgroundColor: empty ? [cssVar("--fill-2", "#efdfcc")] : colors(labels.length), borderWidth: 2, borderColor: cssVar("--surface", "#fff"), cutout: "68%" }] },
            options: deepMerge(baseOptions(), deepMerge({ interaction: { mode: "nearest" }, plugins: { legend: { display: !empty, position: "bottom", labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, font: { size: 12 }, color: theme().text } } } }, options))
        });
    }

    function bar(id, labels, datasets, options) {
        return render(id, {
            type: "bar",
            data: { labels: labels, datasets: datasets },
            options: deepMerge(baseOptions(), deepMerge({ scales: axes() }, options))
        });
    }

    function line(id, labels, datasets, options) {
        return render(id, {
            type: "line",
            data: { labels: labels, datasets: datasets },
            options: deepMerge(baseOptions(), deepMerge({ scales: axes() }, options))
        });
    }

    /** Bars on the left axis (e.g. rainfall) with a line on the right axis (e.g. temperature). */
    function combo(id, labels, barData, lineData) {
        var t = theme();
        var tick = { color: t.tick, font: { size: 12 } };
        var sc = axes({
            y1: { position: "right", border: { display: false }, grid: { display: false }, ticks: Object.assign({ maxTicksLimit: 5, padding: 8 }, tick) }
        });
        return render(id, {
            data: {
                labels: labels,
                datasets: [
                    dataset("Rainfall (mm)", barData, "#5d7a86", { more: { type: "bar", order: 2, yAxisID: "y" } }),
                    dataset("Temperature (°C)", lineData, "#c65a1e", { line: true, more: { type: "line", order: 1, yAxisID: "y1", pointRadius: 2.5, borderWidth: 2 } })
                ]
            },
            options: deepMerge(baseOptions(), { scales: sc })
        });
    }

    function dataset(label, data, color, extra) {
        extra = extra || {};
        return Object.assign({
            label: label,
            data: data,
            backgroundColor: extra.backgroundColor || color,
            borderColor: extra.borderColor || color,
            borderWidth: extra.line ? 2 : 0,
            borderRadius: extra.line ? 0 : 2,
            borderSkipped: false,
            tension: extra.line ? 0.3 : 0,
            fill: !!extra.fill,
            pointRadius: 0,
            pointHoverRadius: 4,
            maxBarThickness: extra.barThickness || 24,
            categoryPercentage: 0.7,
            barPercentage: 0.9
        }, extra.more || {});
    }

    function countBy(items, key) {
        var map = {};
        (items || []).forEach(function (item) {
            var label = item && item[key] != null && item[key] !== "" ? String(item[key]) : "Unknown";
            map[label] = (map[label] || 0) + 1;
        });
        return map;
    }

    function sumBy(items, key, valueKey) {
        var map = {};
        (items || []).forEach(function (item) {
            var label = item && item[key] != null && item[key] !== "" ? String(item[key]) : "Unknown";
            map[label] = (map[label] || 0) + (parseFloat(item[valueKey]) || 0);
        });
        return map;
    }

    function splitMap(map) {
        var labels = Object.keys(map);
        var data = labels.map(function (k) { return map[k]; });
        if (!labels.length) return { labels: ["No data"], data: [1], empty: true };
        return { labels: labels, data: data, empty: false };
    }

    function doughnutFromCounts(id, items, key) {
        var split = splitMap(countBy(items, key));
        return doughnut(id, split.labels, split.data);
    }

    function barFromCounts(id, items, key, label, options) {
        var split = splitMap(countBy(items, key));
        return bar(id, split.labels, [dataset(label || "Count", split.empty ? [0] : split.data, "#c65a1e")], options);
    }

    function barFromSums(id, items, key, valueKey, label, options) {
        var split = splitMap(sumBy(items, key, valueKey));
        return bar(id, split.labels, [dataset(label || "Total", split.empty ? [0] : split.data, "#c65a1e")], options);
    }

    global.FFMS = global.FFMS || {};
    global.FFMS.charts = {
        render: render,
        destroy: destroy,
        doughnut: doughnut,
        bar: bar,
        line: line,
        combo: combo,
        dataset: dataset,
        colors: colors,
        countBy: countBy,
        sumBy: sumBy,
        splitMap: splitMap,
        doughnutFromCounts: doughnutFromCounts,
        barFromCounts: barFromCounts,
        barFromSums: barFromSums,
        compact: compact,
        palette: PALETTE,
        // For pages that build their own chart types (crop history: timelines, scatter): the shared look
        baseOptions: baseOptions,
        axes: axes,
        merge: deepMerge,
        theme: theme
    };
})(window);
