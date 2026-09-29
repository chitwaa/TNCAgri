/**
 * FFMS map picker — set a farm's position by searching, dropping a pin or drawing its boundary.
 * Uses Leaflet (loaded on first use) with free OpenStreetMap / Esri satellite tiles and OSM Nominatim search: no API key.
 *
 *   FFMS.mapPicker.pick({lat, lng, boundary}, function (result) {...})   // result: {lat, lng, boundary|null, hectares|null}
 *   FFMS.mapPicker.view(containerEl, {lat, lng, boundary, name})        // read-only display
 *
 * Needs the markup in farms.php (#mapPickerModal). If the map library cannot be loaded (offline), the caller's
 * manual latitude/longitude fields still work, and a clear message is shown instead of a blank box.
 */
(function () {
    "use strict";
    window.FFMS = window.FFMS || {};

    var LEAFLET_JS  = "https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js";
    var LEAFLET_CSS = "https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css";
    var loading = null;

    function loadLeaflet() {
        if (window.L && window.L.map) return Promise.resolve();
        if (loading) return loading;
        loading = new Promise(function (resolve, reject) {
            var css = document.createElement("link");
            css.rel = "stylesheet"; css.href = LEAFLET_CSS;
            document.head.appendChild(css);
            var js = document.createElement("script");
            js.src = LEAFLET_JS;
            js.onload = function () { resolve(); };
            js.onerror = function () { loading = null; reject(new Error("The map library could not be loaded. Check your internet connection.")); };
            document.head.appendChild(js);
        });
        return loading;
    }

    function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }

    function baseLayers(map) {
        var sat = L.tileLayer("https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}",
            { maxZoom: 19, attribution: "Imagery &copy; Esri, Maxar, Earthstar Geographics" });
        var osm = L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png",
            { maxZoom: 19, attribution: "&copy; OpenStreetMap contributors" });
        sat.addTo(map);
        L.control.layers({ "Satellite": sat, "Street map": osm }, null, { collapsed: true }).addTo(map);
    }

    // ── Geometry (planar approximation around the polygon: accurate to well under 1% at farm scale) ──
    function project(pts) {
        var lat0 = 0, lng0 = 0, i;
        for (i = 0; i < pts.length; i++) { lat0 += pts[i][0]; lng0 += pts[i][1]; }
        lat0 /= pts.length; lng0 /= pts.length;
        var kx = 111320 * Math.cos(lat0 * Math.PI / 180), ky = 110540;
        return { lat0: lat0, lng0: lng0, kx: kx, ky: ky, xy: pts.map(function (p) { return [(p[1] - lng0) * kx, (p[0] - lat0) * ky]; }) };
    }

    /** {hectares, lat, lng} for a polygon of [lat, lng] points (area-weighted centre). */
    function measure(pts) {
        var pr = project(pts), a = 0, cx = 0, cy = 0, n = pr.xy.length, i, j, cross;
        for (i = 0; i < n; i++) {
            j = (i + 1) % n;
            cross = pr.xy[i][0] * pr.xy[j][1] - pr.xy[j][0] * pr.xy[i][1];
            a += cross;
            cx += (pr.xy[i][0] + pr.xy[j][0]) * cross;
            cy += (pr.xy[i][1] + pr.xy[j][1]) * cross;
        }
        a /= 2;
        if (Math.abs(a) < 1e-6) return { hectares: 0, lat: pr.lat0, lng: pr.lng0 };
        cx /= (6 * a); cy /= (6 * a);
        return { hectares: Math.abs(a) / 10000, lat: pr.lat0 + cy / pr.ky, lng: pr.lng0 + cx / pr.kx };
    }

    function fmtHa(h) { return h < 10 ? h.toFixed(2) : h.toFixed(1); }

    // ── Picker ────────────────────────────────────────────────────────────────
    var map = null, pinLayer = null, polyLayer = null, vertexLayer = null;
    var mode = "pin", points = [], pin = null, onApply = null;

    function $(id) { return document.getElementById(id); }

    function pinIcon() { return L.divIcon({ className: "mp-pin", html: "<span></span>", iconSize: [26, 34], iconAnchor: [13, 34] }); }
    function vertexIcon() { return L.divIcon({ className: "mp-vertex", iconSize: [16, 16], iconAnchor: [8, 8] }); }

    function setMode(m) {
        mode = m;
        $("mpModePin").classList.toggle("active", m === "pin");
        $("mpModeDraw").classList.toggle("active", m === "draw");
        $("mpDrawTools").style.display = m === "draw" ? "" : "none";
        $("mpHelp").textContent = m === "pin"
            ? "Click the map where the farm is. Drag the pin to adjust."
            : "Click each corner of the farm in turn. Drag a corner to adjust it; double-click a corner to remove it.";
        redraw();
    }

    function redraw() {
        pinLayer.clearLayers(); polyLayer.clearLayers(); vertexLayer.clearLayers();
        var read = $("mpReadout"), apply = $("mpApply");
        if (mode === "pin") {
            if (pin) {
                var m = L.marker(pin, { icon: pinIcon(), draggable: true }).addTo(pinLayer);
                m.on("dragend", function () { var ll = m.getLatLng(); pin = [ll.lat, ll.lng]; redraw(); });
                read.textContent = "Position " + pin[0].toFixed(5) + ", " + pin[1].toFixed(5);
                apply.disabled = false;
            } else { read.textContent = "Nothing placed yet."; apply.disabled = true; }
            return;
        }
        if (points.length >= 3) L.polygon(points, { color: "#2e7d32", weight: 3, fillOpacity: 0.2 }).addTo(polyLayer);
        else if (points.length === 2) L.polyline(points, { color: "#2e7d32", weight: 3 }).addTo(polyLayer);
        points.forEach(function (pt, i) {
            var v = L.marker(pt, { icon: vertexIcon(), draggable: true }).addTo(vertexLayer);
            v.on("drag", function () { var ll = v.getLatLng(); points[i] = [ll.lat, ll.lng]; });
            v.on("dragend", function () { redraw(); });
            v.on("dblclick contextmenu", function (ev) { L.DomEvent.stop(ev); points.splice(i, 1); redraw(); });
        });
        if (points.length >= 3) {
            var me = measure(points);
            read.textContent = "Area about " + fmtHa(me.hectares) + " ha · centre " + me.lat.toFixed(5) + ", " + me.lng.toFixed(5);
            apply.disabled = false;
        } else {
            read.textContent = points.length ? points.length + " corner(s) placed. A boundary needs at least 3." : "Nothing drawn yet.";
            apply.disabled = true;
        }
    }

    function ensureMap() {
        if (map) return;
        map = L.map("mpMap", { zoomControl: true, doubleClickZoom: false }).setView([-13.1, 27.8], 6);
        baseLayers(map);
        pinLayer = L.layerGroup().addTo(map); polyLayer = L.layerGroup().addTo(map); vertexLayer = L.layerGroup().addTo(map);
        map.on("click", function (e) {
            if (mode === "pin") pin = [e.latlng.lat, e.latlng.lng];
            else points.push([e.latlng.lat, e.latlng.lng]);
            redraw();
        });
    }

    function showResults(items) {
        var box = $("mpResults");
        if (!items.length) { box.innerHTML = "<div class='mp-result-empty'>No places found. Try a nearby town or village name.</div>"; box.style.display = ""; return; }
        box.innerHTML = items.map(function (it, i) { return "<button type='button' class='mp-result' data-i='" + i + "'>" + esc(it.display_name) + "</button>"; }).join("");
        box.style.display = "";
        box.onclick = function (e) {
            var b = e.target.closest(".mp-result"); if (!b) return;
            var it = items[+b.getAttribute("data-i")];
            map.setView([parseFloat(it.lat), parseFloat(it.lon)], 15);
            box.style.display = "none";
        };
    }

    function search() {
        var q = $("mpSearch").value.trim(); if (!q) return;
        var box = $("mpResults"); box.innerHTML = "<div class='mp-result-empty'>Searching…</div>"; box.style.display = "";
        fetch("https://nominatim.openstreetmap.org/search?format=json&limit=5&q=" + encodeURIComponent(q))
            .then(function (r) { return r.json(); })
            .then(showResults)
            .catch(function () { box.innerHTML = "<div class='mp-result-empty'>Search is unavailable right now. You can still pan and zoom the map by hand.</div>"; });
    }

    function locate() {
        if (!navigator.geolocation) { $("mpReadout").textContent = "This browser cannot share your location."; return; }
        navigator.geolocation.getCurrentPosition(function (pos) {
            map.setView([pos.coords.latitude, pos.coords.longitude], 17);
        }, function () { $("mpReadout").textContent = "Could not get your location. Allow location access, or use the search box."; }, { timeout: 8000 });
    }

    var wired = false;
    function wire() {
        if (wired) return; wired = true;
        $("mpModePin").addEventListener("click", function () { setMode("pin"); });
        $("mpModeDraw").addEventListener("click", function () { setMode("draw"); });
        $("mpUndo").addEventListener("click", function () { points.pop(); redraw(); });
        $("mpClear").addEventListener("click", function () { points = []; pin = null; redraw(); });
        $("mpSearchBtn").addEventListener("click", search);
        $("mpSearch").addEventListener("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); search(); } });
        $("mpLocate").addEventListener("click", locate);
        $("mpApply").addEventListener("click", function () {
            var result;
            if (mode === "draw" && points.length >= 3) {
                var me = measure(points);
                result = { lat: +me.lat.toFixed(6), lng: +me.lng.toFixed(6), hectares: +me.hectares.toFixed(2),
                           boundary: points.map(function (p) { return [+p[0].toFixed(6), +p[1].toFixed(6)]; }) };
            } else if (pin) {
                result = { lat: +pin[0].toFixed(6), lng: +pin[1].toFixed(6), hectares: null, boundary: null };
            } else return;
            FFMS.page.closeModal("mapPickerModal");
            if (onApply) onApply(result);
        });
    }

    function pick(start, cb) {
        onApply = cb; start = start || {};
        wire();
        FFMS.page.openModal("mapPickerModal");
        $("mpMapError").style.display = "none"; $("mpResults").style.display = "none"; $("mpSearch").value = "";
        loadLeaflet().then(function () {
            ensureMap();
            points = (start.boundary && start.boundary.length >= 3) ? start.boundary.map(function (p) { return [+p[0], +p[1]]; }) : [];
            pin = (!points.length && start.lat != null && start.lng != null && start.lat !== "") ? [+start.lat, +start.lng] : null;
            setMode(points.length ? "draw" : "pin");
            setTimeout(function () {
                map.invalidateSize();
                if (points.length) map.fitBounds(L.latLngBounds(points), { padding: [30, 30] });
                else if (pin) map.setView(pin, 16);
                else map.setView([-13.1, 27.8], 6);
            }, 150);
        }).catch(function (err) {
            var e = $("mpMapError"); e.textContent = err.message + " You can type the latitude and longitude by hand instead."; e.style.display = "";
        });
    }

    // ── Read-only view ────────────────────────────────────────────────────────
    var viewMap = null, viewLayer = null;
    function view(el, farm) {
        el.innerHTML = "<p class='state-loading'>Loading map…</p>";
        return loadLeaflet().then(function () {
            if (viewMap) { viewMap.remove(); viewMap = null; }
            el.innerHTML = "";
            viewMap = L.map(el, { zoomControl: true }).setView([+farm.lat, +farm.lng], 15);
            baseLayers(viewMap);
            viewLayer = L.layerGroup().addTo(viewMap);
            var pts = farm.boundary && farm.boundary.length >= 3 ? farm.boundary : null;
            if (pts) {
                var poly = L.polygon(pts, { color: "#2e7d32", weight: 3, fillOpacity: 0.2 }).addTo(viewLayer);
                setTimeout(function () { viewMap.invalidateSize(); viewMap.fitBounds(poly.getBounds(), { padding: [30, 30] }); }, 150);
            } else {
                L.marker([+farm.lat, +farm.lng], { icon: pinIcon() }).addTo(viewLayer);
                setTimeout(function () { viewMap.invalidateSize(); }, 150);
            }
        }).catch(function (err) {
            el.innerHTML = "<p class='state-empty'>" + esc(err.message) + "<br>GPS " + (+farm.lat).toFixed(5) + ", " + (+farm.lng).toFixed(5) + "</p>";
        });
    }

    FFMS.mapPicker = { pick: pick, view: view, measure: measure };
})();
