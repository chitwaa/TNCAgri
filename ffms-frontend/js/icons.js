/**
 * FFMS icons — one small line-icon set (24px grid, 1.8 stroke) shared by every page script,
 * so no page needs to fall back on emoji. Usage: FFMS.icon("drop", 18) returns an <svg> string.
 * The strokes use currentColor, so an icon takes the colour of the text around it.
 */
(function (global) {
    "use strict";
    var PATHS = {
        lock:     "<rect x='4' y='11' width='16' height='10' rx='2'/><path d='M8 11V8a4 4 0 0 1 8 0v3'/>",
        sprout:   "<path d='M12 22V11'/><path d='M12 11C12 7 9 5 5 5c0 4 2 6 7 6z'/><path d='M12 14c0-3 2-5 6-5 0 3-2 5-6 5z'/>",
        crop:     "<path d='M12 22V8'/><path d='M12 8c-2 0-3.500-1.500-3.500-3.500C10.500 4.500 12 6 12 8z'/><path d='M12 8c2 0 3.500-1.500 3.500-3.500C13.500 4.500 12 6 12 8z'/><path d='M12 13c-2.500 0-4-1.500-4-3.500 2.500 0 4 1.500 4 3.500z'/><path d='M12 13c2.500 0 4-1.500 4-3.500-2.500 0-4 1.500-4 3.500z'/><path d='M12 18c-2.500 0-4-1.500-4-3.500 2.500 0 4 1.500 4 3.500z'/><path d='M12 18c2.500 0 4-1.500 4-3.500-2.500 0-4 1.500-4 3.500z'/>",
        drop:     "<path d='M12 2.700s7 6.300 7 11.300a7 7 0 0 1-14 0c0-5 7-11.300 7-11.300z'/>",
        cloud:    "<path d='M18 10h-1.300A6 6 0 1 0 8 17h10a3.500 3.500 0 0 0 0-7z'/>",
        sun:      "<circle cx='12' cy='12' r='4'/><path d='M12 2v2M12 20v2M4.900 4.900l1.400 1.400M17.700 17.700l1.400 1.400M2 12h2M20 12h2M4.900 19.100l1.400-1.400M17.700 6.300l1.400-1.400'/>",
        rain:     "<path d='M18 10h-1.300A6 6 0 1 0 8 15h10a2.500 2.500 0 0 0 0-5z'/><path d='M8 19v2M12 19v3M16 19v2'/>",
        drizzle:  "<path d='M18 10h-1.300A6 6 0 1 0 8 15h10a2.500 2.500 0 0 0 0-5z'/><path d='M9 19v1M13 19v1M17 19v1'/>",
        wind:     "<path d='M3 8h11a3 3 0 1 0-3-3'/><path d='M3 12h16a3 3 0 1 1-3 3'/><path d='M3 16h7'/>",
        thermo:   "<path d='M14 14.800V4a2 2 0 0 0-4 0v10.800a4 4 0 1 0 4 0z'/>",
        bug:      "<path d='M8 2l1.900 1.900M16 2l-1.900 1.900'/><path d='M9 7.100V6a3 3 0 0 1 6 0v1.100'/><rect x='7' y='7' width='10' height='13' rx='5'/><path d='M12 20V11M4 12h3M17 12h3M4 19l3-2M20 19l-3-2M4 5l3 2M20 5l-3 2'/>",
        box:      "<path d='M21 8l-9-5-9 5v8l9 5 9-5z'/><path d='M3 8l9 5 9-5M12 13v8'/>",
        flask:    "<path d='M9 3h6M10 3v6L4.500 19a1.500 1.500 0 0 0 1.300 2.200h12.400a1.500 1.500 0 0 0 1.300-2.200L14 9V3'/><path d='M7.500 15h9'/>",
        sliders:  "<path d='M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0'/><circle cx='16' cy='6' r='2'/><circle cx='10' cy='12' r='2'/><circle cx='18' cy='18' r='2'/>",
        check:    "<circle cx='12' cy='12' r='9'/><path d='m8 12 3 3 5-6'/>",
        tick:     "<path d='m5 12 5 5 9-10'/>",
        alert:    "<path d='M12 3 2 20h20z'/><path d='M12 10v4M12 17v.01'/>",
        bulb:     "<path d='M9 18h6M10 22h4'/><path d='M12 2a7 7 0 0 0-4 12.700c.6.5 1 1.200 1 2V17h6v-.3c0-.8.4-1.500 1-2A7 7 0 0 0 12 2z'/>",
        up:       "<path d='M7 11v9H4v-9z'/><path d='M7 11l4-8a2 2 0 0 1 2 2v4h6a2 2 0 0 1 2 2.300l-1.300 7a2 2 0 0 1-2 1.700H7'/>",
        down:     "<path d='M17 13V4h3v9z'/><path d='M17 13l-4 8a2 2 0 0 1-2-2v-4H5a2 2 0 0 1-2-2.300l1.300-7a2 2 0 0 1 2-1.700H17'/>",
        refresh:  "<path d='M20 11a8 8 0 0 0-14.500-4.500L3 9'/><path d='M3 4v5h5'/><path d='M4 13a8 8 0 0 0 14.500 4.500L21 15'/><path d='M21 20v-5h-5'/>",
        download: "<path d='M12 3v12m0 0-4-4m4 4 4-4'/><path d='M4 19h16'/>",
        plus:     "<path d='M12 5v14M5 12h14'/>",
        chevron:  "<path d='m9 6 6 6-6 6'/>",
        star:     "<path d='m12 3 2.700 5.600 6.100.9-4.400 4.300 1 6.100L12 17l-5.400 2.900 1-6.100L3.200 9.500l6.100-.9z'/>",
        spark:    "<path d='M12 3l1.900 5.100L19 10l-5.100 1.900L12 17l-1.900-5.100L5 10l5.100-1.900z'/><path d='M19 3v4M17 5h4M5 17v4M3 19h4'/>",
        leaf:     "<path d='M11 20A7 7 0 0 1 9.800 6.100C15.500 5 17 4.500 19 2c1 2 2 4.200 2 8 0 5.500-4.800 10-10 10z'/><path d='M2 21c0-3 1.900-5.400 5.100-6C9.500 14.500 12 13 13 12'/>",
        file:     "<path d='M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z'/><path d='M14 2v6h6M16 13H8M16 17H8M10 9H8'/>",
        close:    "<path d='M18 6 6 18M6 6l12 12'/>",
        camera:   "<path d='M4 8h3l1.500-2.500h7L17 8h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z'/><circle cx='12' cy='13.500' r='3.500'/>",
        image:    "<rect x='3' y='4' width='18' height='16' rx='2'/><circle cx='9' cy='10' r='1.800'/><path d='m21 16-5-5-9 9'/>",
        more:     "<circle cx='5' cy='12' r='1.700' fill='currentColor' stroke='none'/><circle cx='12' cy='12' r='1.700' fill='currentColor' stroke='none'/><circle cx='19' cy='12' r='1.700' fill='currentColor' stroke='none'/>",
        send:     "<path d='M21 3 10.500 13.500'/><path d='M21 3l-6.700 18-3.800-7.500L3 9.700z'/>",
        expand:   "<path d='M15 3h6v6'/><path d='M9 21H3v-6'/><path d='M21 3l-8 8'/><path d='M3 21l8-8'/>",
        history:  "<path d='M3 12a9 9 0 1 0 2.600-6.400'/><path d='M3 4v4h4'/><path d='M12 8v4.500l3 1.800'/>",
        cog:      "<circle cx='12' cy='12' r='3'/><path d='M19.400 15a1.650 1.650 0 0 0 .330 1.820l.060.060a2 2 0 1 1-2.830 2.830l-.060-.060A1.650 1.650 0 0 0 15 19.400a1.650 1.650 0 0 0-1 1.510V21a2 2 0 1 1-4 0v-.090A1.650 1.650 0 0 0 9 19.400a1.650 1.650 0 0 0-1.820.330l-.060.060a2 2 0 1 1-2.830-2.830l.060-.060A1.650 1.650 0 0 0 4.600 15a1.650 1.650 0 0 0-1.510-1H3a2 2 0 1 1 0-4h.090A1.650 1.650 0 0 0 4.600 9a1.650 1.650 0 0 0-.330-1.820l-.060-.060a2 2 0 1 1 2.830-2.830l.060.060A1.650 1.650 0 0 0 9 4.600 1.650 1.650 0 0 0 10 3.090V3a2 2 0 1 1 4 0v.090a1.650 1.650 0 0 0 1 1.510 1.650 1.650 0 0 0 1.820-.330l.060-.060a2 2 0 1 1 2.830 2.830l-.060.060A1.650 1.650 0 0 0 19.400 9v0a1.650 1.650 0 0 0 1.510 1H21a2 2 0 1 1 0 4h-.090a1.650 1.650 0 0 0-1.510 1z'/>",
        bolt:     "<path d='M13 2 4 14h7l-1 8 9-12h-7z'/>",
        undo:     "<path d='M9 14 4 9l5-5'/><path d='M4 9h11a5 5 0 0 1 0 10h-3'/>",
        calendar: "<rect x='3' y='4' width='18' height='17' rx='2'/><path d='M8 2v4M16 2v4M3 10h18'/>",
        cart:     "<circle cx='9' cy='20' r='1.5'/><circle cx='18' cy='20' r='1.5'/><path d='M2 3h3l2.5 12h11l2-8H6.2'/>",
        map:      "<path d='M1 6v16l7-4 8 4 7-4V2l-7 4-8-4-7 4z'/><path d='M8 2v16M16 6v16'/>",
        mic:      "<rect x='9' y='2' width='6' height='12' rx='3'/><path d='M5 11a7 7 0 0 0 14 0M12 18v4M8 22h8'/>",
        shield:   "<path d='M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z'/><path d='m9 12 2 2 4-4'/>",
        user:     "<circle cx='12' cy='8' r='4'/><path d='M4 21a8 8 0 0 1 16 0'/>",
        clock:    "<circle cx='12' cy='12' r='9'/><path d='M12 7v5l3 2'/>",
    };
    global.FFMS = global.FFMS || {};
    global.FFMS.icon = function (name, size, cls) {
        var s = size || 18;
        return "<svg class='ico" + (cls ? " " + cls : "") + "' viewBox='0 0 24 24' width='" + s + "' height='" + s + "' fill='none' stroke='currentColor' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round' aria-hidden='true'>" + (PATHS[name] || "") + "</svg>";
    };
})(window);
