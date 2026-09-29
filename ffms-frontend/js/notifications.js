/**
 * FFMS Notifications Page
 * API: /notifications  → { unread_count, notifications: [...] }
 * API: /notifications/{id}/read  (POST)
 * API: /notifications/mark-all-read (POST)
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allNotifs = [];

    function loadNotifications() {
        FFMS.api.get("/notifications").then(function (result) {
            // The API wraps in { unread_count, notifications }
            allNotifs = (result && result.notifications) ? result.notifications : (Array.isArray(result) ? result : []);
            renderNotifications();
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("notifBody").innerHTML =
                "<tr><td colspan='5' class='state-empty'>Failed to load notifications.</td></tr>";
        });
    }

    function renderNotifications() {
        var unreadOnly = document.getElementById("unreadOnly").checked;
        var filtered = unreadOnly
            ? allNotifs.filter(function (n) { return !parseInt(n.read_flag); })
            : allNotifs;

        var body = document.getElementById("notifBody");

        if (!filtered.length) {
            body.innerHTML = "<tr><td colspan='5' class='state-empty'>" +
                (unreadOnly ? "No unread notifications." : "No notifications found.") +
                "</td></tr>";
            return;
        }

        var typeColors = {
            inventory:   "badge-yellow",
            vaccination: "badge-blue",
            maintenance: "badge-yellow",
            harvest:     "badge-green",
            expiry:      "badge-red",
            pest:        "badge-red",
            tasks:       "badge-blue",
            advisor:     "badge-yellow",
            invoice:     "badge-red",
            loan:        "badge-yellow",
            budget:      "badge-yellow",
            equipment:   "badge-red",
            reminder:    "badge-blue",
            contract:    "badge-blue",
            system:      "badge-grey"
        };

        body.innerHTML = filtered.map(function (n) {
            var isRead    = parseInt(n.read_flag);
            var rowStyle  = isRead ? "" : " class='is-unread'";
            var typeBadge = "<span class='badge " + (typeColors[n.type] || "badge-grey") + "'>" + p.escHtml(n.type) + "</span>";
            var statusEl  = isRead
                ? "<span class='badge badge-grey'>Read</span>"
                : "<span class='badge badge-green' style='font-weight:700;'>Unread</span>";
            var actionEl = isRead
                ? "<span class='cell-sub'>—</span>"
                : "<button class='btn-secondary' onclick='markRead(" + n.id + ")'>Mark Read</button>";

            return "<tr" + rowStyle + ">" +
                "<td style='white-space:nowrap;'>" + (n.created_at ? p.fmtDate(n.created_at) : "—") + "</td>" +
                "<td>" + typeBadge + "</td>" +
                "<td>" + p.escHtml(n.message) + "</td>" +
                "<td>" + statusEl + "</td>" +
                "<td class='actions'>" + actionEl + "</td>" +
                "</tr>";
        }).join("");
    }

    window.markRead = function (id) {
        FFMS.api.post("/notifications/" + id + "/read", {}).then(function () {
            allNotifs.forEach(function (n) {
                if (parseInt(n.id) === parseInt(id)) n.read_flag = 1;
            });
            renderNotifications();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    };

    document.getElementById("btnMarkAll").addEventListener("click", function () {
        FFMS.api.post("/notifications/mark-all-read", {}).then(function () {
            allNotifs.forEach(function (n) { n.read_flag = 1; });
            renderNotifications();
            p.showAlert("pageAlert", "All notifications marked as read.", "success");
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    document.getElementById("unreadOnly").addEventListener("change", renderNotifications);

    loadNotifications();
})();

// ── Delivery preferences: alerts by email / SMS, chosen by each person ─────────
(function () {
    "use strict";
    var card = document.getElementById("deliveryCard");
    if (!card || !FFMS.api.can("my_preferences")) return;
    var p = FFMS.page, email = document.getElementById("prefEmail"), sms = document.getElementById("prefSms");
    FFMS.api.get("/me/preferences").then(function (d) {
        card.hidden = false;
        email.checked = !!d.notify_email; sms.checked = !!d.notify_sms;
        document.getElementById("prefEmailNote").textContent = "Sent to " + d.email;
        document.getElementById("prefSmsNote").textContent = !d.phone ? "Add a phone number to your account first" : (d.sms_gateway_configured ? "Sent to " + d.phone : "Sent to " + d.phone + " once an SMS gateway is set up on the server");
        sms.disabled = !d.phone;
    }).catch(function () {});
    document.getElementById("btnSavePrefs").addEventListener("click", function () {
        FFMS.api.put("/me/preferences", { notify_email: email.checked, notify_sms: sms.checked })
            .then(function () { p.showAlert("pageAlert", "Delivery preferences saved.", "success"); })
            .catch(function (e) { p.showAlert("pageAlert", e.message, "error"); });
    });
})();
