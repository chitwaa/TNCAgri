/**
 * FFMS password reset — forgot.php asks for a link, reset.php uses it to set a new password.
 * (Endpoints: POST /auth/forgot, POST /auth/reset. The API answers the same way whether or not an email exists.)
 */
(function () {
    "use strict";
    var msg = document.getElementById("msg");
    function show(text, type) { msg.hidden = false; msg.className = "login-message " + type; msg.textContent = text; }

    var forgot = document.getElementById("forgotForm");
    if (forgot) forgot.addEventListener("submit", function (e) {
        e.preventDefault();
        var email = document.getElementById("email").value.trim();
        if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { show("Please enter a valid email address.", "error"); return; }
        var btn = forgot.querySelector("button"); btn.disabled = true;
        FFMS.api.post("/auth/forgot", { email: email })
            .then(function (d) { show((d && d.message) || "If that email belongs to an account, a reset link has been sent.", "success"); })
            .catch(function (err) { btn.disabled = false; show(err.message, "error"); });
    });

    var reset = document.getElementById("resetForm");
    if (reset) {
        var token = new URLSearchParams(location.search).get("token") || "";
        if (!token) show("This link is missing its token. Ask for a new reset link.", "error");
        reset.addEventListener("submit", function (e) {
            e.preventDefault();
            var pw = document.getElementById("password").value, again = document.getElementById("confirm").value;
            if (pw.length < 8 || !/\d/.test(pw)) { show("Use at least 8 characters, including a number.", "error"); return; }
            if (pw !== again) { show("The two passwords do not match.", "error"); return; }
            var btn = reset.querySelector("button"); btn.disabled = true;
            FFMS.api.post("/auth/reset", { token: token, password: pw })
                .then(function () { show("Password changed. Taking you to sign in…", "success"); setTimeout(function () { location.href = "login.php"; }, 1600); })
                .catch(function (err) { btn.disabled = false; show(err.message, "error"); });
        });
    }
})();
