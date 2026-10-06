/**
 * FFMS Login Page
 * Connected to Web-ServerSide API: POST /auth/login
 */

(function () {
    "use strict";

    var form            = document.getElementById("loginForm");
    var emailInput      = document.getElementById("email");
    var passwordInput   = document.getElementById("password");
    var emailError      = document.getElementById("emailError");
    var passwordError   = document.getElementById("passwordError");
    var loginMessage    = document.getElementById("loginMessage");
    var togglePassword  = document.getElementById("togglePassword");
    var submitBtn       = form ? form.querySelector(".btn-login") : null;
    var slides          = document.querySelectorAll(".login-slide");

    // If already logged in, go straight to dashboard
    if (window.FFMS && window.FFMS.api.isAuthenticated()) {
        window.location.href = "dashboard.php";
    }

    // Show expired session notice
    if (window.location.search.indexOf("expired=1") !== -1) {
        var why = (/[?&]why=([^&]+)/.exec(window.location.search) || [])[1] || "";
        var reasons = {
            UNAUTHENTICATED: "The server did not accept your sign-in token.",
            ACCOUNT_DISABLED: "Your account was not found or is deactivated. On the hosted demo this can happen right after it restarts and reloads its data.",
            SESSION_ENDED: "Your session was ended, for example by a password change or a sign-out elsewhere."
        };
        showMessage("You were signed out. " + (reasons[why] || "Your session has expired.") +
            " Please sign in again." + (why ? " (" + decodeURIComponent(why) + ")" : ""), "error");
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    function showMessage(text, type) {
        loginMessage.hidden = false;
        loginMessage.textContent = text;
        loginMessage.className = "login-message " + type;
    }

    function hideMessage() {
        loginMessage.hidden = true;
        loginMessage.textContent = "";
        loginMessage.className = "login-message";
    }

    function isValidEmail(email) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
    }

    function setLoading(loading) {
        if (!submitBtn) return;
        submitBtn.disabled = loading;
        submitBtn.textContent = loading ? "Signing in…" : "Sign in";
    }

    function validateForm() {
        var email    = emailInput.value.trim();
        var password = passwordInput.value;
        var isValid  = true;

        emailError.textContent    = "";
        passwordError.textContent = "";
        hideMessage();

        if (!email) {
            emailError.textContent = "Please enter your email address.";
            isValid = false;
        } else if (!isValidEmail(email)) {
            emailError.textContent = "Please enter a valid email address.";
            isValid = false;
        }

        if (!password) {
            passwordError.textContent = "Please enter your password.";
            isValid = false;
        } else if (password.length < 6) {
            passwordError.textContent = "Password must be at least 6 characters.";
            isValid = false;
        }

        return isValid;
    }

    // ── Password toggle ───────────────────────────────────────────────────────

    if (togglePassword && passwordInput) {
        togglePassword.addEventListener("click", function () {
            if (passwordInput.type === "password") {
                passwordInput.type = "text";
                togglePassword.textContent = "Hide";
            } else {
                passwordInput.type = "password";
                togglePassword.textContent = "Show";
            }
        });
    }

    // ── Form submit → POST /auth/login ────────────────────────────────────────

    if (form) {
        form.addEventListener("submit", function (event) {
            event.preventDefault();

            if (!validateForm()) {
                showMessage("Please fix the errors below and try again.", "error");
                return;
            }

            var email      = emailInput.value.trim();
            var password   = passwordInput.value;
            var rememberMe = document.getElementById("rememberMe") && document.getElementById("rememberMe").checked;

            setLoading(true);
            hideMessage();

            FFMS.api.post("/auth/login", { email: email, password: password })
                .then(function (data) {
                    // data = { token, user }
                    FFMS.api.setToken(data.token, rememberMe);
                    FFMS.api.setUser(data.user, rememberMe);
                    FFMS.api.setPermissions(data.permissions, rememberMe);
                    showMessage("Login successful. Opening the dashboard…", "success");
                    // Load the farms this account can access before the first page needs them
                    return FFMS.api.loadPermissions().catch(function () {}).then(function () {
                        setTimeout(function () {
                            window.location.href = "dashboard.php";
                        }, 400);
                    });
                })
                .catch(function (err) {
                    setLoading(false);
                    if (err.code === "NETWORK_ERROR") {
                        showMessage(err.message, "error");
                    } else if (err.status === 401) {
                        showMessage("Incorrect email or password.", "error");
                    } else if (err.status === 403) {
                        showMessage(err.message || "Account is disabled.", "error");
                    } else {
                        showMessage(err.message || "Login failed. Please try again.", "error");
                    }
                });
        });
    }

    // ── Background slideshow ─────────────────────────────────────────────────

    if (slides.length > 1) {
        var current = 0;
        setInterval(function () {
            slides[current].classList.remove("is-active");
            current = (current + 1) % slides.length;
            slides[current].classList.add("is-active");
        }, 6000);
    }

})();
