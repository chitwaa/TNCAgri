/**
 * TNC Agri shell — the behaviour of the app frame that every signed-in page shares:
 *   collapsible navigation groups, sidebar tooltips, Ctrl-K jump-to search, mobile tab bar,
 *   page-title actions, and compact row menus for table rows with many buttons.
 * Loaded after page-common.js (which handles auth, permissions and the farm switcher).
 */
(function () {
    "use strict";
    if (!window.FFMS || !FFMS.page) return;

    var doc = document, root = doc.documentElement;
    function $(id) { return doc.getElementById(id); }
    function each(list, fn) { Array.prototype.forEach.call(list, fn); }
    function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } }
    function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }

    var isMac = /Mac|iPhone|iPad/.test(navigator.platform || "");
    var keyLabel = $("cmdkKey");
    if (keyLabel) keyLabel.textContent = isMac ? "Cmd K" : "Ctrl K";

    // ── Theme: light or dark. The choice is remembered; until one is made the device setting decides ──
    // (the attribute itself is set by a tiny script in <head>, so a dark page never flashes white)
    (function () {
        var btns = doc.querySelectorAll("[data-theme-toggle]");
        if (!btns.length) return;
        function paint() {
            var dark = root.getAttribute("data-theme") === "dark";
            var label = dark ? "Switch to light theme" : "Switch to dark theme";
            each(btns, function (btn) {
                btn.setAttribute("aria-label", label); btn.setAttribute("title", label);
                var svg = btn.querySelector("svg");
                if (svg) svg.innerHTML = dark
                    ? "<circle cx='12' cy='12' r='4'/><path d='M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4'/>"
                    : "<path d='M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z'/>";
            });
        }
        each(btns, function (btn) {
            btn.addEventListener("click", function () {
                var next = root.getAttribute("data-theme") === "dark" ? "light" : "dark";
                root.setAttribute("data-theme", next);
                store("ffms_theme", next);
                paint();
            });
        });
        paint();
    })();

    // ── Navigation groups: only the one you are working in is open ────────────
    // The titles always stay, so the shape of the system is readable at a glance; opening or closing
    // a group is remembered, and a group is force-opened when it is the only one a role can use.
    (function () {
        var groups = doc.querySelectorAll("[data-nav-group]:not([data-fixed])");
        var openable = 0;
        each(groups, function (g) {
            if (!g.querySelector(".nav-link.is-allowed")) return;   // hidden for this role anyway
            openable++;
            if (g.querySelector(".nav-link.is-active")) g.classList.add("has-active");
            var saved = store("ffms_nav_" + g.getAttribute("data-group"));
            if (saved === "open") g.classList.add("is-open");
            else if (saved === "shut" && !g.classList.contains("has-active")) g.classList.remove("is-open");
        });
        // One group only: nothing to choose between, so leave it open.
        if (openable === 1) each(groups, function (g) { g.classList.add("is-open"); });
        // Desktop: the navigation is a dock along the bottom and a group opens as a menu above it (one at a time).
        // Phone: it is a drawer and groups fold open and shut in place, remembered.
        var dockMq = window.matchMedia ? window.matchMedia("(min-width: 861px)") : { matches: false };
        function closePopups(except) {
            each(groups, function (g) {
                if (g === except) return;
                g.classList.remove("is-popup");
                var h = g.querySelector("[data-group-toggle]");
                if (h) h.setAttribute("aria-expanded", g.classList.contains("is-open") && !dockMq.matches ? "true" : "false");
            });
        }
        function keepOnScreen(g) {
            var menu = g.querySelector(".nav-group-items");
            menu.style.transform = "";
            var r = menu.getBoundingClientRect(), shift = 0;
            if (r.right > window.innerWidth - 8) shift = window.innerWidth - 8 - r.right;
            if (r.left + shift < 8) shift = 8 - r.left;
            if (shift) menu.style.transform = "translateX(calc(-50% + " + shift + "px))";
        }
        each(groups, function (g) {
            var head = g.querySelector("[data-group-toggle]");
            if (!head) return;
            head.setAttribute("aria-expanded", dockMq.matches ? "false" : (g.classList.contains("is-open") ? "true" : "false"));
            head.addEventListener("click", function (e) {
                if (dockMq.matches) {
                    e.stopPropagation();
                    var show = !g.classList.contains("is-popup");
                    closePopups(g);
                    g.classList.toggle("is-popup", show);
                    head.setAttribute("aria-expanded", show ? "true" : "false");
                    if (show) keepOnScreen(g);
                    return;
                }
                var open = !g.classList.contains("is-open");
                g.classList.toggle("is-open", open);
                head.setAttribute("aria-expanded", open ? "true" : "false");
                store("ffms_nav_" + g.getAttribute("data-group"), open ? "open" : "shut");
            });
        });
        doc.addEventListener("click", function (e) { if (!e.target.closest || !e.target.closest(".nav-group-items")) closePopups(null); });
        doc.addEventListener("keydown", function (e) { if (e.key === "Escape") closePopups(null); });
        window.addEventListener("resize", function () { closePopups(null); });
    })();

    // ── Sidebar: every link gets a tooltip (the narrow icon rail hides the labels) ──
    each(doc.querySelectorAll(".sidebar-nav .nav-link"), function (a) {
        var lab = a.querySelector(".nav-label");
        if (lab && !a.getAttribute("title")) a.setAttribute("title", lab.firstChild && lab.firstChild.nodeType === 3 ? lab.firstChild.textContent.trim() : lab.textContent.trim());
    });
    // Close the mobile drawer after choosing a page
    each(doc.querySelectorAll(".sidebar-nav .nav-link"), function (a) {
        a.addEventListener("click", function () { $("sidebar") && $("sidebar").classList.remove("is-open"); });
    });

    // The signed-in user is shown in the sidebar footer (name and role are filled by page-common.js)
    function setUserMenu() {}

    // ── Page title actions: a page's own lead header hands its buttons to the title row ──
    var lead = doc.querySelector(".dashboard-content > .page-header[data-lead]");
    var slot = $("ptActions");
    if (lead && slot) {
        each(Array.prototype.slice.call(lead.children), function (c) { if (c.tagName !== "H2") slot.appendChild(c); });
        lead.parentNode.removeChild(lead);
    }

    // ── Jump-to palette (Ctrl/⌘-K, or "/") ────────────────────────────────────
    var SYN = {
        "dashboard.php": "home overview summary", "assistant.php": "sprout ask ai chat question help advice advisor briefing assistant", "advisor.php": "advice rules irrigate recommend", "notifications.php": "alerts notifications bell",
        "farms.php": "fields land map boundary gps team", "crops.php": "plant planting tomato maize seed growing", "irrigation.php": "water schedule pump",
        "livestock.php": "animals cattle goats chickens cows", "pests.php": "disease bug spray treatment", "weather.php": "rain forecast temperature",
        "harvest.php": "yield produce", "inventory.php": "stock seeds feed chemicals fertiliser", "equipment.php": "machines tractor maintenance",
        "labour.php": "staff workers payroll attendance tasks employees", "warehouses.php": "storage store", "sales.php": "customers orders sell",
        "finance.php": "money profit expenses income cost budget", "suppliers.php": "purchase buy vendors", "reports.php": "export pdf csv",
        "users.php": "accounts roles approve access permissions", "audit.php": "log history activity"
    };
    var items = [], sel = 0, box = null, input = null, list = null;

    function collectItems() {
        items = [];
        each(doc.querySelectorAll(".sidebar-nav .nav-link.is-allowed"), function (a) {
            var lab = a.querySelector(".nav-label"), text = lab ? (lab.firstChild && lab.firstChild.nodeType === 3 ? lab.firstChild.textContent : lab.textContent) : a.textContent;
            var href = a.getAttribute("href");
            items.push({
                label: text.replace(/\s+/g, " ").trim(), href: href, icon: (a.querySelector(".nav-icon") || {}).outerHTML || "",
                group: (a.closest("[data-nav-group]") || { getAttribute: function () { return ""; } }).getAttribute("data-group"),
                hay: (text + " " + (SYN[href] || "")).toLowerCase()
            });
        });
        items.push({ label: "Log out", action: "logout", group: "Account", hay: "log out sign out exit", icon: "" });
    }

    function build() {
        if (box) return;
        box = doc.createElement("div");
        box.className = "cmdk"; box.id = "cmdk";
        box.innerHTML = "<div class='cmdk-box' role='dialog' aria-modal='true' aria-label='Jump to'>" +
            "<div class='cmdk-input'><svg viewBox='0 0 24 24' width='18' height='18' fill='none' stroke='currentColor' stroke-width='2' stroke-linecap='round'><circle cx='11' cy='11' r='7'/><path d='m21 21-4.3-4.3'/></svg>" +
            "<input type='text' id='cmdkInput' placeholder='Where do you want to go?' autocomplete='off' spellcheck='false' aria-label='Search pages'></div>" +
            "<div class='cmdk-list' id='cmdkList' role='listbox'></div>" +
            "<div class='cmdk-foot'><span><kbd>Up</kbd> <kbd>Down</kbd> to move</span><span><kbd>Enter</kbd> to open</span><span><kbd>Esc</kbd> to close</span></div></div>";
        doc.body.appendChild(box);
        input = $("cmdkInput"); list = $("cmdkList");
        input.addEventListener("input", function () { sel = 0; render(); });
        box.addEventListener("mousedown", function (e) { if (e.target === box) close(); });
        list.addEventListener("click", function (e) { var b = e.target.closest("[data-i]"); if (b) go(+b.getAttribute("data-i")); });
        list.addEventListener("mousemove", function (e) { var b = e.target.closest("[data-i]"); if (b && +b.getAttribute("data-i") !== sel) { sel = +b.getAttribute("data-i"); mark(); } });
        input.addEventListener("keydown", function (e) {
            var n = shown.length;
            if (e.key === "ArrowDown") { e.preventDefault(); sel = (sel + 1) % Math.max(n, 1); mark(true); }
            else if (e.key === "ArrowUp") { e.preventDefault(); sel = (sel - 1 + n) % Math.max(n, 1); mark(true); }
            else if (e.key === "Enter") { e.preventDefault(); go(sel); }
            else if (e.key === "Escape") { e.preventDefault(); close(); }
        });
    }

    var shown = [];
    function render() {
        var q = input.value.toLowerCase().trim(), words = q ? q.split(/\s+/) : [];
        shown = items.filter(function (it) { return words.every(function (w) { return it.hay.indexOf(w) !== -1; }); });
        if (!shown.length) { list.innerHTML = "<div class='cmdk-empty'>Nothing matches “" + esc(input.value) + "”.</div>"; return; }
        var html = "", lastGroup = null;
        shown.forEach(function (it, i) {
            if (it.group !== lastGroup) { html += "<div class='cmdk-group'>" + esc(it.group) + "</div>"; lastGroup = it.group; }
            html += "<button type='button' class='cmdk-item" + (i === sel ? " is-sel" : "") + "' role='option' data-i='" + i + "'>" + it.icon + "<span>" + esc(it.label) + "</span></button>";
        });
        list.innerHTML = html;
    }
    function mark(scroll) {
        each(list.querySelectorAll(".cmdk-item"), function (el) {
            var on = +el.getAttribute("data-i") === sel;
            el.classList.toggle("is-sel", on);
            if (on && scroll) el.scrollIntoView({ block: "nearest" });
        });
    }
    function go(i) {
        var it = shown[i]; if (!it) return;
        close();
        if (it.action === "logout") { var l = $("logoutLink"); if (l) l.click(); }
        else window.location.href = it.href;
    }
    function open() {
        build(); collectItems(); sel = 0; input.value = ""; render();
        box.classList.add("is-open"); doc.body.classList.add("modal-open-lock");
        setTimeout(function () { input.focus(); }, 10);
    }
    function close() { if (box) { box.classList.remove("is-open"); doc.body.classList.remove("modal-open-lock"); } }
    each(doc.querySelectorAll("[data-cmdk-open]"), function (b) { b.addEventListener("click", function () { $("sidebar") && $("sidebar").classList.remove("is-open"); open(); }); });
    doc.addEventListener("keydown", function (e) {
        var typing = /^(INPUT|TEXTAREA|SELECT)$/.test((e.target || {}).tagName || "") || (e.target && e.target.isContentEditable);
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") { e.preventDefault(); if (box && box.classList.contains("is-open")) close(); else open(); }
        else if (e.key === "/" && !typing && !e.ctrlKey && !e.metaKey) { e.preventDefault(); open(); }
        else if (e.key === "Escape") { setUserMenu(false); closeRowMenus(); }
    });

    // ── Mobile tab bar: the four most useful pages this role can open, plus "More" ──
    (function () {
        var want = ["dashboard.php", "crops.php", "notifications.php", "farms.php", "labour.php", "weather.php"];
        var links = {};
        each(doc.querySelectorAll(".sidebar-nav .nav-link.is-allowed"), function (a) { links[a.getAttribute("href")] = a; });
        var picks = want.filter(function (h) { return links[h]; }).slice(0, 4);
        if (!picks.length) return;
        var here = window.location.pathname.split("/").pop();
        var bar = doc.createElement("nav");
        bar.className = "tabbar"; bar.setAttribute("aria-label", "Quick navigation");
        bar.innerHTML = picks.map(function (h) {
            var a = links[h], lab = a.querySelector(".nav-label");
            var short = { "Farms & Fields": "Farms", "Pests & Disease": "Pests", "User Management": "Users" }[lab.textContent.trim()] || lab.textContent.trim().replace(/\d+$/, "").trim();
            return "<a href='" + h + "'" + (h === here ? " class='is-active' aria-current='page'" : "") + ">" + ((a.querySelector(".nav-icon") || {}).outerHTML || "").replace(/width="18" height="18"/, "width=\"24\" height=\"24\"") + "<span>" + esc(short) + "</span></a>";
        }).join("") +
            "<button type='button' id='tabMore' aria-label='All pages'><svg viewBox='0 0 24 24' width='24' height='24' fill='none' stroke='currentColor' stroke-width='1.8' stroke-linecap='round'><path d='M4 6h16M4 12h16M4 18h16'/></svg><span>More</span></button>";
        doc.body.appendChild(bar);
        $("tabMore").addEventListener("click", function () {
            $("sidebar").classList.add("is-open"); $("sidebarBackdrop").classList.add("is-open"); doc.body.classList.add("sidebar-open");
        });
    })();

    // ── Compact row actions: 3+ buttons collapse into the first one and a "⋯" menu ──
    function closeRowMenus() { each(doc.querySelectorAll(".rm-wrap.is-open"), function (w) { w.classList.remove("is-open"); }); }
    function enhance(td) {
        if (td.getAttribute("data-rm")) return;
        var kids = Array.prototype.filter.call(td.children, function (c) { return /^(BUTTON|A)$/.test(c.tagName); });
        if (kids.length < 3) return;
        td.setAttribute("data-rm", "1");
        var wrap = doc.createElement("span"), tog = doc.createElement("button"), menu = doc.createElement("span");
        wrap.className = "rm-wrap"; menu.className = "rm-menu"; menu.setAttribute("role", "menu");
        tog.type = "button"; tog.className = "rm-toggle"; tog.setAttribute("aria-label", "More actions"); tog.setAttribute("aria-haspopup", "menu"); tog.innerHTML = FFMS.icon ? FFMS.icon("more", 20) : "...";
        kids.slice(1).forEach(function (k) { menu.appendChild(k); });
        wrap.appendChild(tog); wrap.appendChild(menu); td.appendChild(wrap);
    }
    function scan(node) {
        if (node.nodeType !== 1) return;
        if (node.matches && node.matches("td.actions")) enhance(node);
        each(node.querySelectorAll ? node.querySelectorAll("td.actions") : [], enhance);
    }
    // Short table cells (dates, numbers, names) stay on one line; only long text is allowed to wrap
    function keepShort(node) {
        if (node.nodeType !== 1) return;
        each(node.querySelectorAll ? node.querySelectorAll(".data-table td:not(.actions):not(.nw)") : [], function (td) {
            if (td.colSpan > 1) return;
            if (td.textContent.trim().length <= 26 && !td.querySelector("br")) td.classList.add("nw");
        });
    }
    scan(doc.body);
    keepShort(doc.body);
    new MutationObserver(function (muts) { muts.forEach(function (m) { each(m.addedNodes, scan); each(m.addedNodes, keepShort); }); }).observe(doc.body, { childList: true, subtree: true });

    doc.addEventListener("click", function (e) {
        var tog = e.target.closest ? e.target.closest(".rm-toggle") : null;
        if (tog) {
            var wrap = tog.parentNode, wasOpen = wrap.classList.contains("is-open");
            closeRowMenus();
            if (!wasOpen) {
                wrap.classList.add("is-open");
                var menu = wrap.querySelector(".rm-menu"), r = tog.getBoundingClientRect();
                var w = menu.offsetWidth, h = menu.offsetHeight;
                menu.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.right - w)) + "px";
                menu.style.top = (r.bottom + h + 12 > window.innerHeight ? Math.max(8, r.top - h - 6) : r.bottom + 6) + "px";
            }
            return;
        }
        if (!e.target.closest || !e.target.closest(".rm-menu")) closeRowMenus(); else setTimeout(closeRowMenus, 0);
    });
    window.addEventListener("scroll", closeRowMenus, true);
    window.addEventListener("resize", closeRowMenus);

    // Buttons written as "+ Add crop" get a proper plus icon instead of a text plus
    function plusIcons(node) {
        if (!FFMS.icon || node.nodeType !== 1) return;
        var list = node.matches && node.matches(".btn-primary, .btn-secondary") ? [node] : [];
        each(node.querySelectorAll ? node.querySelectorAll(".btn-primary, .btn-secondary") : [], function (b) { list.push(b); });
        list.forEach(function (b) {
            var t = b.firstChild;
            if (t && t.nodeType === 3 && /^\s*\+\s+\S/.test(t.textContent)) {
                t.textContent = t.textContent.replace(/^\s*\+\s+/, "");
                b.insertAdjacentHTML("afterbegin", FFMS.icon("plus", 16));
            }
        });
    }
    plusIcons(doc.body);
    new MutationObserver(function (muts) { muts.forEach(function (m) { each(m.addedNodes, plusIcons); }); }).observe(doc.body, { childList: true, subtree: true });

    // Toasts can be dismissed with a click
    doc.addEventListener("click", function (e) {
        var t = e.target.closest ? e.target.closest(".page-alert") : null;
        if (t) t.style.display = "none";
    });
})();
