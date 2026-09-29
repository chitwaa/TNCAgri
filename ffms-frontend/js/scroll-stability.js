/**
 * FFMS Scroll Stability
 *
 * Fixes the "page jumps back to the top" glitch on every module page.
 *
 * Cause: pages re-render tables/lists with innerHTML after a fetch (filter change, save,
 * delete, tab switch). For a moment the content is shorter, the document height collapses,
 * and the browser clamps the scroll position to the top. It never scrolls back.
 *
 * Fix: whenever the main content is re-rendered, hold the document at its previous height and
 * restore the previous scroll position, then release once the content has settled.
 * Also locks background scrolling while a modal is open and neutralises "#" links.
 */
(function () {
    "use strict";

    var main = document.querySelector(".dashboard-content");
    if (!main || !window.MutationObserver) return;

    var HOLD_MS = 700;
    var root    = document.documentElement;
    var lastY   = window.pageYOffset;
    var lastH   = root.scrollHeight;
    var holding = false;
    var holdY   = 0;
    var holdH   = 0;
    var timer   = null;

    function jumpTo(y) {
        // "instant" beats any smooth-scroll setting so the restore is invisible
        try { window.scrollTo({ top: y, left: 0, behavior: "instant" }); }
        catch (e) { window.scrollTo(0, y); }
    }

    window.addEventListener("scroll", function () {
        if (holding) return;
        lastY = window.pageYOffset;
        lastH = root.scrollHeight;
    }, { passive: true });

    window.addEventListener("resize", function () {
        if (!holding) lastH = root.scrollHeight;
    });

    function release() {
        holding = false;
        document.body.style.minHeight = "";
        // If the new content is tall enough, make sure we're back where the user was
        if (Math.abs(window.pageYOffset - holdY) > 1 &&
            root.scrollHeight >= holdY + window.innerHeight) {
            jumpTo(holdY);
        }
        lastY = window.pageYOffset;
        lastH = root.scrollHeight;
    }

    new MutationObserver(function (records) {
        // Ignore floating widgets (searchable-select lists) — they don't affect page height
        var relevant = records.some(function (r) {
            return !(r.target.closest && r.target.closest(".ss-list"));
        });
        if (!relevant) return;
        if (!holding) {
            holding = true;
            holdY   = lastY;
            holdH   = lastH;
        }
        // Keep the page from shrinking (and clamping scroll) while content is swapped
        document.body.style.minHeight = holdH + "px";
        if (Math.abs(window.pageYOffset - holdY) > 1) jumpTo(holdY);

        clearTimeout(timer);
        timer = setTimeout(release, HOLD_MS);
    }).observe(main, { childList: true, subtree: true });

    // ── Modals: lock the page behind an open modal, without a layout shift ────
    function syncModalLock() {
        var open = document.querySelector(".modal-overlay.is-open");
        document.body.classList.toggle("modal-open", !!open);
    }
    document.querySelectorAll(".modal-overlay").forEach(function (m) {
        new MutationObserver(syncModalLock).observe(m, { attributes: true, attributeFilter: ["class"] });
    });

    // ── "#" placeholder links must not scroll to the top ─────────────────────
    document.addEventListener("click", function (e) {
        var a = e.target && e.target.closest ? e.target.closest('a[href="#"]') : null;
        if (a) e.preventDefault();
    });
})();
