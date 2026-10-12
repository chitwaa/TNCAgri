/**
 * TNC Agri shell — the behaviour of the app frame that every signed-in page shares:
 *   the bottom dock (group buttons that open a list of their pages) and the account menu,
 *   Ctrl-K jump-to search, theme and full screen,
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
                var ic = btn.querySelector("i");
                if (ic) { ic.classList.toggle("fa-sun", dark); ic.classList.toggle("fa-moon", !dark); }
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

    // ── Dock: each group button opens the list of its pages above the dock ──
    // On a mouse the list opens on hover and stays while the pointer is over the button or the list; on touch it
    // opens on tap. Esc, a click elsewhere or choosing a page closes it. The account menu works the same way.
    var closePanels = function () {};
    (function () {
        var userBtn = $("userBtn"), pop = $("userPop");
        var btns = doc.querySelectorAll(".dock-group-btn");
        var timer = null;
        var hoverable = !!(window.matchMedia && window.matchMedia("(hover: hover)").matches);

        function flyOf(btn) { return $(btn.getAttribute("aria-controls")); }
        function setGroup(btn, open) {
            var fly = flyOf(btn);
            if (!fly) return;
            btn.setAttribute("aria-expanded", open ? "true" : "false");
            fly.hidden = !open;
            if (open) {
                // centre the list over its button, kept inside the window
                var r = btn.getBoundingClientRect(), w = fly.offsetWidth;
                fly.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + "px";
            }
        }
        function closeGroups() { each(btns, function (b) { setGroup(b, false); }); }
        function setUser(open) {
            if (!pop || !userBtn) return;
            pop.hidden = !open;
            userBtn.setAttribute("aria-expanded", open ? "true" : "false");
            userBtn.classList.toggle("is-open", open);
        }
        closePanels = function () { clearTimeout(timer); closeGroups(); setUser(false); };
        window.FFMS_closePanels = closePanels;
        function leave() { clearTimeout(timer); timer = setTimeout(closeGroups, 280); }

        each(btns, function (btn) {
            var fly = flyOf(btn);
            if (!fly) return;
            btn.addEventListener("click", function (e) {
                e.stopPropagation();
                var open = fly.hidden;
                if (open || !hoverable) closePanels();      // a mouse click on an open list leaves it open
                if (open) setGroup(btn, true);
            });
            if (hoverable) {
                btn.addEventListener("mouseenter", function () {
                    clearTimeout(timer);
                    timer = setTimeout(function () { setUser(false); closeGroups(); setGroup(btn, true); }, 60);
                });
                btn.addEventListener("mouseleave", leave);
                fly.addEventListener("mouseenter", function () { clearTimeout(timer); });
                fly.addEventListener("mouseleave", leave);
            }
            fly.addEventListener("click", function (e) { if (e.target.closest && e.target.closest("a")) setTimeout(closePanels, 0); });
        });
        if (userBtn) userBtn.addEventListener("click", function (e) { e.stopPropagation(); var open = pop.hidden; closePanels(); setUser(open); });
        if (pop) pop.addEventListener("click", function (e) { if (e.target.closest && e.target.closest("a, button")) setTimeout(closePanels, 0); });
        doc.addEventListener("click", function (e) { if (!e.target.closest(".fly, .dock-group-btn, .user-pop, .dock-user, .farm-btn")) closePanels(); });
        doc.addEventListener("keydown", function (e) { if (e.key === "Escape") closePanels(); });
        window.addEventListener("resize", closePanels);
    })();

    // ── Farm switcher: a styled button and list instead of the browser's own dropdown ──
    // The <select> (filled and acted on by page-common.js) stays underneath; choosing a farm here sets it and fires
    // its change event, so the same code saves the choice and reloads the page.
    (function () {
        var box = $("farmSwitch"), sel = $("farmSelect");
        if (!box || !sel) return;
        var btn = doc.createElement("button");
        btn.type = "button"; btn.className = "farm-btn"; btn.setAttribute("aria-haspopup", "listbox"); btn.setAttribute("aria-expanded", "false");
        btn.title = "Switch farm";
        var list = doc.createElement("div");
        list.className = "fly farm-list"; list.setAttribute("role", "listbox"); list.setAttribute("aria-label", "Farm"); list.hidden = true;
        box.appendChild(btn);
        doc.body.appendChild(list);

        function current() { var o = sel.options[sel.selectedIndex]; return o ? o.text : "Farm"; }
        function paint() {
            btn.disabled = sel.disabled || sel.options.length < 2;
            btn.innerHTML = "<span class='fb-label'>" + esc(current()) + "</span><i class='fa-solid fa-chevron-up dg-chev' aria-hidden='true'></i>";
            list.innerHTML = "<div class='fly-title'>Switch farm</div>" + Array.prototype.map.call(sel.options, function (o, i) {
                return "<button type='button' role='option' class='fly-item" + (i === sel.selectedIndex ? " is-active" : "") + "' data-i='" + i + "'>" +
                    "<i class='fa-solid fa-check nav-icon' aria-hidden='true'></i><span class='nav-label'>" + esc(o.text) + "</span></button>";
            }).join("");
        }
        function setOpen(open) {
            if (open && btn.disabled) return;
            list.hidden = !open;
            btn.setAttribute("aria-expanded", open ? "true" : "false");
            if (open) {
                var r = btn.getBoundingClientRect(), w = list.offsetWidth;
                list.style.left = Math.max(4, Math.min(window.innerWidth - w - 4, r.left)) + "px";
            }
        }
        var before = closePanels;
        closePanels = function () { before(); setOpen(false); };
        window.FFMS_closePanels = closePanels;

        btn.addEventListener("click", function (e) { e.stopPropagation(); var open = list.hidden; closePanels(); if (open) setOpen(true); });
        list.addEventListener("click", function (e) {
            var item = e.target.closest ? e.target.closest("[data-i]") : null;
            if (!item) return;
            var i = +item.getAttribute("data-i");
            closePanels();
            if (i !== sel.selectedIndex) { sel.selectedIndex = i; sel.dispatchEvent(new Event("change", { bubbles: true })); }
        });
        paint();
        // the selector is filled in by page-common.js; repaint if that happens after this script runs
        setTimeout(paint, 300);
    })();

    // ── Full screen (in the account menu) ──
    (function () {
        var fs = $("fullscreenBtn");
        if (!fs) return;
        var icon = fs.querySelector("i");
        if (!root.requestFullscreen) { fs.style.display = "none"; return; }
        fs.addEventListener("click", function () {
            if (doc.fullscreenElement) { doc.exitFullscreen(); } else { root.requestFullscreen().catch(function () {}); }
        });
        doc.addEventListener("fullscreenchange", function () {
            var on = !!doc.fullscreenElement;
            fs.setAttribute("aria-pressed", on ? "true" : "false");
            if (icon) { icon.classList.toggle("fa-compress", on); icon.classList.toggle("fa-expand", !on); }
        });
    })();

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
        "dashboard.php": "home overview summary", "autopilot.php": "autopilot automatic robot ready confirm prepared rain guard undo run", "assistant.php": "sprout ask ai chat question help advice advisor briefing assistant", "advisor.php": "advice rules irrigate recommend", "notifications.php": "alerts notifications bell",
        "farms.php": "fields land map boundary gps team", "crops.php": "plant planting tomato maize seed growing", "irrigation.php": "water schedule pump",
        "livestock.php": "animals cattle goats chickens cows", "pests.php": "disease bug spray treatment", "weather.php": "rain forecast temperature",
        "harvest.php": "yield produce", "inventory.php": "stock seeds feed chemicals fertiliser", "equipment.php": "machines tractor maintenance",
        "labour.php": "staff workers payroll attendance tasks employees", "warehouses.php": "storage store", "sales.php": "customers orders sell",
        "finance.php": "money profit expenses income cost budget", "whatif.php": "scenario simulate simulator what if price yield drought sensitivity break even profit", "suppliers.php": "purchase buy vendors", "reports.php": "export pdf csv",
        "users.php": "accounts roles approve access permissions", "audit.php": "log history activity"
    };
    var items = [], sel = 0, box = null, input = null, list = null;

    function collectItems() {
        items = [];
        each(Array.prototype.slice.call(doc.querySelectorAll(".dock-item.is-allowed")).concat(Array.prototype.slice.call(doc.querySelectorAll(".fly-item.is-allowed"))), function (a) {
            var lab = a.querySelector(".nav-label"), text = lab ? (lab.firstChild && lab.firstChild.nodeType === 3 ? lab.firstChild.textContent : lab.textContent) : a.textContent;
            var href = a.getAttribute("href");
            items.push({
                label: text.replace(/\s+/g, " ").trim(), href: href, icon: (a.querySelector(".nav-icon") || {}).outerHTML || "",
                group: a.getAttribute("data-group") || "",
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
    each(doc.querySelectorAll("[data-cmdk-open]"), function (b) { b.addEventListener("click", function () { closePanels(); open(); }); });
    doc.addEventListener("keydown", function (e) {
        var typing = /^(INPUT|TEXTAREA|SELECT)$/.test((e.target || {}).tagName || "") || (e.target && e.target.isContentEditable);
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") { e.preventDefault(); if (box && box.classList.contains("is-open")) close(); else open(); }
        else if (e.key === "/" && !typing && !e.ctrlKey && !e.metaKey) { e.preventDefault(); open(); }
        else if (e.key === "Escape") { setUserMenu(false); closeRowMenus(); }
    });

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

    // Tables read as cards on a phone: each cell is labelled with its column heading (css/ui.css, section 21), so every
    // table in the system works on a small screen without any page having to know about it.
    function labelTable(table) {
        var heads = table.tHead ? Array.prototype.map.call(table.tHead.rows[0] ? table.tHead.rows[0].cells : [], function (th) { return th.textContent.trim(); }) : [];
        if (!heads.length) return;
        table.classList.add("rt");
        each(table.tBodies, function (tb) {
            each(tb.rows, function (tr) {
                var col = 0;
                each(tr.cells, function (td) {
                    if (!td.hasAttribute("data-label") && heads[col] !== undefined) td.setAttribute("data-label", heads[col]);
                    if (col > 0 && td.textContent.trim().length > 30 && !td.classList.contains("actions")) td.classList.add("rt-long");
                    col += td.colSpan || 1;
                });
            });
        });
    }
    function labelTables(node) {
        if (node.nodeType !== 1) return;
        if (node.matches("table.data-table")) labelTable(node);
        else if (node.closest && node.closest("table.data-table")) labelTable(node.closest("table.data-table"));
        each(node.querySelectorAll ? node.querySelectorAll("table.data-table") : [], labelTable);
    }
    labelTables(doc.body);
    new MutationObserver(function (muts) { muts.forEach(function (m) { each(m.addedNodes, function (n) { plusIcons(n); labelTables(n); }); }); }).observe(doc.body, { childList: true, subtree: true });

    // ── Phones: the bar becomes five tabs (Dashboard, Sprout, Autopilot, Alerts, Menu). Menu opens a full-screen sheet
    // with every page the role may open (read from the same menus the desktop bar uses), the farm, search, theme and sign-out.
    (function () {
        var btn = $("dockMenuBtn"), sheet = $("mobileNav");
        if (!btn || !sheet) return;
        function txt(el) { return el ? el.textContent.trim() : ""; }
        function link(a) {
            var icon = a.querySelector(".nav-icon");
            return "<a class='mnav-link" + (a.classList.contains("is-active") ? " is-active" : "") + "' href='" + esc(a.getAttribute("href")) + "'>" +
                (icon ? icon.outerHTML : "") + "<span>" + esc(txt(a.querySelector(".nav-label")) || txt(a)) + "</span></a>";
        }
        function group(title, links) {
            return links.length ? "<section class='mnav-group'><h3>" + esc(title) + "</h3><div class='mnav-grid'>" + links.map(link).join("") + "</div></section>" : "";
        }
        function build() {
            var html = "<div class='mnav-head'><span class='avatar'>" + esc(txt($("userAvatar")) || "?") + "</span><div class='mnav-who'><strong>" + esc(txt($("topbarUserName"))) +
                "</strong><small>" + esc(txt($("topbarUserRole"))) + "</small></div><button type='button' class='mnav-close' data-mnav-close aria-label='Close menu'>&times;</button></div>";
            var fsel = $("farmSelect"), tools = "";
            if (fsel && fsel.options.length > 1) {
                tools += "<label class='mnav-tool mnav-farm'><i class='fa-solid fa-location-dot' aria-hidden='true'></i><select data-mnav-farm aria-label='Farm'>" +
                    Array.prototype.map.call(fsel.options, function (o, i) { return "<option value='" + esc(o.value) + "'" + (i === fsel.selectedIndex ? " selected" : "") + ">" + esc(o.text) + "</option>"; }).join("") + "</select></label>";
            }
            var dark = root.getAttribute("data-theme") === "dark";
            tools += "<button type='button' class='mnav-tool' data-mnav='search'><i class='fa-solid fa-magnifying-glass' aria-hidden='true'></i>Search</button>" +
                     "<button type='button' class='mnav-tool' data-mnav='theme'><i class='fa-solid fa-" + (dark ? "sun" : "moon") + "' aria-hidden='true'></i>" + (dark ? "Light theme" : "Dark theme") + "</button>";
            html += "<div class='mnav-tools'>" + tools + "</div>";
            html += group("Main", Array.prototype.slice.call(doc.querySelectorAll(".dock-pages .dock-item.is-allowed")));
            each(doc.querySelectorAll(".fly:not(.farm-list)"), function (fly) {
                html += group(txt(fly.querySelector(".fly-title")), Array.prototype.slice.call(fly.querySelectorAll(".fly-item.is-allowed")));
            });
            html += "<button type='button' class='mnav-tool mnav-logout' data-mnav='logout'><i class='fa-solid fa-arrow-right-from-bracket' aria-hidden='true'></i>Log out</button>";
            sheet.innerHTML = html;
        }
        function setOpen(open) {
            if (open) { closePanels(); build(); }
            sheet.hidden = !open;
            btn.setAttribute("aria-expanded", open ? "true" : "false");
            btn.classList.toggle("is-active", open);
            doc.body.classList.toggle("mnav-open", open);
            if (open) { var c = sheet.querySelector("[data-mnav-close]"); if (c) c.focus(); }
        }
        btn.addEventListener("click", function (e) { e.stopPropagation(); setOpen(sheet.hidden); });
        sheet.addEventListener("click", function (e) {
            if (e.target.closest("[data-mnav-close]")) { setOpen(false); return; }
            var t = e.target.closest("[data-mnav]");
            if (!t) return;
            var what = t.getAttribute("data-mnav");
            if (what === "search") { setOpen(false); var f = doc.querySelector(".dock-find"); if (f) f.click(); }
            else if (what === "theme") { var th = doc.querySelector(".dock-theme"); if (th) th.click(); build(); }
            else if (what === "logout") { var lo = $("logoutLink"); if (lo) lo.click(); }
        });
        sheet.addEventListener("change", function (e) {
            if (!e.target.matches("[data-mnav-farm]")) return;
            var fsel = $("farmSelect");
            fsel.value = e.target.value;
            fsel.dispatchEvent(new Event("change", { bubbles: true }));
        });
        doc.addEventListener("keydown", function (e) { if (e.key === "Escape" && !sheet.hidden) setOpen(false); });
        window.addEventListener("resize", function () { if (!sheet.hidden && window.innerWidth > 1024) setOpen(false); });
    })();

    // Toasts can be dismissed with a click
    doc.addEventListener("click", function (e) {
        var t = e.target.closest ? e.target.closest(".page-alert") : null;
        if (t) t.style.display = "none";
    });
})();
