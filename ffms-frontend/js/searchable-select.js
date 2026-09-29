/**
 * FFMS Searchable Select
 *
 * Progressive enhancement for any <select data-searchable>. The native <select> stays in the
 * DOM as the source of truth, so existing code that reads/writes `.value`, repopulates it via
 * innerHTML, listens for "change", or relies on `required` validation keeps working unchanged.
 *
 *   <select id="cropFieldId" data-searchable data-search-placeholder="Search fields…">
 *
 * Options can carry extra context shown on the right of each row and included in the search:
 *   opt.setAttribute("data-meta", "12.5 ha · Loam");
 *
 * Also usable directly: FFMS.page.searchableSelect(selectElement)
 */
(function (global) {
    "use strict";

    var nativeValue = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, "value");
    var openInstance = null;

    function esc(str) {
        return String(str == null ? "" : str)
            .replace(/&/g, "&amp;").replace(/</g, "&lt;")
            .replace(/>/g, "&gt;").replace(/"/g, "&quot;");
    }

    function enhance(select) {
        if (!select || select.getAttribute("data-ss-ready")) return;
        select.setAttribute("data-ss-ready", "1");

        var uid = "ss-" + Math.random().toString(36).slice(2, 8);
        var wrap = document.createElement("div");
        wrap.className = "ss";
        select.parentNode.insertBefore(wrap, select);
        wrap.appendChild(select);
        select.classList.add("ss-native");
        select.tabIndex = -1;

        var input = document.createElement("input");
        input.type = "text";
        input.className = "ss-input";
        input.autocomplete = "off";
        input.spellcheck = false;
        input.setAttribute("role", "combobox");
        input.setAttribute("aria-autocomplete", "list");
        input.setAttribute("aria-expanded", "false");
        input.setAttribute("aria-controls", uid);
        if (select.getAttribute("aria-label")) input.setAttribute("aria-label", select.getAttribute("aria-label"));
        wrap.appendChild(input);

        var caret = document.createElement("span");
        caret.className = "ss-caret";
        caret.setAttribute("aria-hidden", "true");
        wrap.appendChild(caret);

        var list = document.createElement("ul");
        list.className = "ss-list";
        list.id = uid;
        list.setAttribute("role", "listbox");
        list.hidden = true;
        wrap.appendChild(list);

        var items = [];      // [{value, label, meta, haystack}]
        var shown = [];      // filtered subset currently rendered
        var active = -1;

        function readOptions() {
            items = [];
            Array.prototype.forEach.call(select.options, function (opt) {
                var meta = opt.getAttribute("data-meta") || "";
                items.push({
                    value: opt.value,
                    label: opt.textContent,
                    meta: meta,
                    isPlaceholder: opt.value === "",
                    haystack: (opt.textContent + " " + meta).toLowerCase()
                });
            });
        }

        function placeholderText() {
            return select.getAttribute("data-search-placeholder") ||
                   (select.options[0] && select.options[0].value === "" ? select.options[0].textContent : "Search…");
        }

        function selectedLabel() {
            var opt = select.options[select.selectedIndex];
            return opt && opt.value !== "" ? opt.textContent : "";
        }

        function syncInput() {
            input.value = selectedLabel();
            input.placeholder = placeholderText();
            wrap.classList.toggle("has-value", !!selectedLabel());
            input.disabled = select.disabled;
        }

        function render(query) {
            var tokens = (query || "").toLowerCase().split(/\s+/).filter(Boolean);
            shown = items.filter(function (it) {
                if (it.isPlaceholder) return !select.required && !tokens.length;
                return tokens.every(function (t) { return it.haystack.indexOf(t) !== -1; });
            });
            if (!shown.length) {
                list.innerHTML = "<li class='ss-empty'>No matches</li>";
                active = -1;
                return;
            }
            var current = select.value;
            list.innerHTML = shown.map(function (it, i) {
                return "<li role='option' class='ss-item" + (it.value === current ? " is-selected" : "") +
                       (it.isPlaceholder ? " ss-none" : "") + "' data-i='" + i + "'>" +
                       "<span class='ss-label'>" + esc(it.isPlaceholder ? "— None —" : it.label) + "</span>" +
                       (it.meta ? "<span class='ss-meta'>" + esc(it.meta) + "</span>" : "") +
                       "</li>";
            }).join("");
            var sel = shown.findIndex ? shown.findIndex(function (it) { return it.value === current && !it.isPlaceholder; }) : -1;
            setActive(sel >= 0 ? sel : 0, true);
        }

        function setActive(i, scroll) {
            var nodes = list.querySelectorAll(".ss-item");
            if (!nodes.length) { active = -1; return; }
            active = Math.max(0, Math.min(nodes.length - 1, i));
            Array.prototype.forEach.call(nodes, function (n, k) { n.classList.toggle("is-active", k === active); });
            if (scroll) {
                var n = nodes[active];
                var top = n.offsetTop, bottom = top + n.offsetHeight;
                if (top < list.scrollTop) list.scrollTop = top;
                else if (bottom > list.scrollTop + list.clientHeight) list.scrollTop = bottom - list.clientHeight;
            }
        }

        function position() {
            var r = input.getBoundingClientRect();
            var below = window.innerHeight - r.bottom - 8;
            var above = r.top - 8;
            var openUp = below < 180 && above > below;
            var maxH = Math.max(120, Math.min(280, openUp ? above : below));
            list.style.left = r.left + "px";
            list.style.width = r.width + "px";
            list.style.maxHeight = maxH + "px";
            if (openUp) { list.style.top = "auto"; list.style.bottom = (window.innerHeight - r.top + 4) + "px"; }
            else        { list.style.bottom = "auto"; list.style.top = (r.bottom + 4) + "px"; }
        }

        function open() {
            if (select.disabled) return;
            if (openInstance && openInstance !== api) openInstance.close();
            readOptions();
            render(input.value === selectedLabel() ? "" : input.value);
            list.hidden = false;
            input.setAttribute("aria-expanded", "true");
            wrap.classList.add("is-open");
            position();
            openInstance = api;
        }

        function close() {
            list.hidden = true;
            input.setAttribute("aria-expanded", "false");
            wrap.classList.remove("is-open");
            syncInput();                 // discard half-typed text
            if (openInstance === api) openInstance = null;
        }

        function choose(i) {
            var it = shown[i];
            if (!it) return;
            nativeValue.set.call(select, it.value);
            select.dispatchEvent(new Event("change", { bubbles: true }));
            close();
            input.blur();
        }

        input.addEventListener("focus", function () { input.select(); open(); });
        input.addEventListener("click", function () { if (list.hidden) open(); });
        input.addEventListener("input", function () {
            if (list.hidden) open();
            render(input.value);
            position();
        });
        input.addEventListener("keydown", function (e) {
            if (e.key === "ArrowDown") { e.preventDefault(); if (list.hidden) open(); else setActive(active + 1, true); }
            else if (e.key === "ArrowUp") { e.preventDefault(); if (list.hidden) open(); else setActive(active - 1, true); }
            else if (e.key === "Enter") { if (!list.hidden) { e.preventDefault(); choose(active); } }
            else if (e.key === "Escape") { if (!list.hidden) { e.preventDefault(); e.stopPropagation(); close(); } }
            else if (e.key === "Tab") { close(); }
        });

        // mousedown (not click) so the choice lands before the input's blur closes the list
        list.addEventListener("mousedown", function (e) {
            var li = e.target.closest ? e.target.closest(".ss-item") : null;
            e.preventDefault();
            if (li) choose(parseInt(li.getAttribute("data-i"), 10));
        });
        list.addEventListener("mousemove", function (e) {
            var li = e.target.closest ? e.target.closest(".ss-item") : null;
            if (li) setActive(parseInt(li.getAttribute("data-i"), 10), false);
        });
        input.addEventListener("blur", function () { setTimeout(close, 0); });
        caret.addEventListener("mousedown", function (e) {
            e.preventDefault();
            if (list.hidden) input.focus(); else close();
        });

        window.addEventListener("resize", function () { if (!list.hidden) position(); });
        window.addEventListener("scroll", function () { if (!list.hidden) position(); }, true);

        // Keep in sync when other code repopulates options or sets .value programmatically
        new MutationObserver(function () { readOptions(); syncInput(); if (!list.hidden) render(input.value); })
            .observe(select, { childList: true, subtree: true, characterData: true });

        Object.defineProperty(select, "value", {
            configurable: true,
            get: function () { return nativeValue.get.call(this); },
            set: function (v) { nativeValue.set.call(this, v); syncInput(); }
        });
        if (select.form) select.form.addEventListener("reset", function () { setTimeout(syncInput, 0); });
        select.addEventListener("change", syncInput);

        // A required select left empty: focus our visible input so the browser's message is meaningful
        select.addEventListener("invalid", function () { input.focus(); });

        var api = { close: close, refresh: function () { readOptions(); syncInput(); } };
        readOptions();
        syncInput();
        select._ss = api;
    }

    function enhanceAll(root) {
        Array.prototype.forEach.call((root || document).querySelectorAll("select[data-searchable]"), enhance);
    }

    enhanceAll();

    global.FFMS = global.FFMS || {};
    global.FFMS.page = global.FFMS.page || {};
    global.FFMS.page.searchableSelect = enhance;
    global.FFMS.page.enhanceSearchableSelects = enhanceAll;
})(window);
