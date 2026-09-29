/**
 * FFMS Registration Page
 * Connected to Web-ServerSide API: POST /auth/register-request
 * Creates a pending account that requires admin approval (active=0).
 */

(function () {
    "use strict";

    var form                = document.getElementById("registerForm");
    var fullNameInput       = document.getElementById("fullName");
    var phoneInput          = document.getElementById("phone");
    var emailInput          = document.getElementById("email");
    var farmNameInput       = document.getElementById("farmName");
    var roleInput           = document.getElementById("role");
    var passwordInput       = document.getElementById("password");
    var confirmPasswordInput= document.getElementById("confirmPassword");
    var termsInput          = document.getElementById("terms");
    var registerMessage     = document.getElementById("registerMessage");
    var togglePassword      = document.getElementById("togglePassword");
    var submitBtn           = form ? form.querySelector(".btn-login") : null;
    var slides              = document.querySelectorAll(".login-slide");

    // Map frontend role values to backend role values
    var roleMap = {
        "farm-owner":   "farm_owner",
        "farm-manager": "manager",
        "agronomist":   "agronomist",
        "accountant":   "accountant",
        "worker":       "worker"
    };

    // ── Helpers ───────────────────────────────────────────────────────────────

    function showMessage(text, type) {
        registerMessage.hidden = false;
        registerMessage.textContent = text;
        registerMessage.className = "login-message " + type;
    }

    function hideMessage() {
        registerMessage.hidden = true;
        registerMessage.textContent = "";
        registerMessage.className = "login-message";
    }

    function isValidEmail(email) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
    }

    function isValidPhone(phone) {
        var digits = phone.replace(/\D/g, "");
        return digits.length >= 10;
    }

    function hasNumber(text) {
        return /\d/.test(text);
    }

    function setLoading(loading) {
        if (!submitBtn) return;
        submitBtn.disabled = loading;
        submitBtn.textContent = loading ? "Creating account…" : "Create account";
    }

    function clearErrors() {
        ["fullNameError", "phoneError", "emailError", "farmNameError",
         "roleError", "passwordError", "confirmPasswordError", "termsError"
        ].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.textContent = "";
        });
        hideMessage();
    }

    function validateForm() {
        var isValid          = true;
        var fullName         = fullNameInput.value.trim();
        var phone            = phoneInput.value.trim();
        var email            = emailInput.value.trim();
        var farmName         = farmNameInput.value.trim();
        var role             = roleInput.value;
        var password         = passwordInput.value;
        var confirmPassword  = confirmPasswordInput.value;

        clearErrors();

        if (!fullName) {
            document.getElementById("fullNameError").textContent = "Please enter your full name.";
            isValid = false;
        } else if (fullName.length < 3) {
            document.getElementById("fullNameError").textContent = "Name must be at least 3 characters.";
            isValid = false;
        }

        if (!phone) {
            document.getElementById("phoneError").textContent = "Please enter your phone number.";
            isValid = false;
        } else if (!isValidPhone(phone)) {
            document.getElementById("phoneError").textContent = "Enter a valid phone number (at least 10 digits).";
            isValid = false;
        }

        if (!email) {
            document.getElementById("emailError").textContent = "Please enter your email address.";
            isValid = false;
        } else if (!isValidEmail(email)) {
            document.getElementById("emailError").textContent = "Please enter a valid email address.";
            isValid = false;
        }

        if (!farmName) {
            document.getElementById("farmNameError").textContent = "Please enter your farm name.";
            isValid = false;
        }

        if (!role) {
            document.getElementById("roleError").textContent = "Please select an account role.";
            isValid = false;
        }

        if (!password) {
            document.getElementById("passwordError").textContent = "Please create a password.";
            isValid = false;
        } else if (password.length < 8) {
            document.getElementById("passwordError").textContent = "Password must be at least 8 characters.";
            isValid = false;
        } else if (!hasNumber(password)) {
            document.getElementById("passwordError").textContent = "Password must include at least one number.";
            isValid = false;
        }

        if (!confirmPassword) {
            document.getElementById("confirmPasswordError").textContent = "Please confirm your password.";
            isValid = false;
        } else if (password !== confirmPassword) {
            document.getElementById("confirmPasswordError").textContent = "Passwords do not match.";
            isValid = false;
        }

        if (!termsInput.checked) {
            document.getElementById("termsError").textContent = "Please accept the terms to continue.";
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

    // ── Form submit → POST /auth/register-request ─────────────────────────────

    if (form) {
        form.addEventListener("submit", function (event) {
            event.preventDefault();

            if (!validateForm()) {
                showMessage("Please fix the errors below and try again.", "error");
                return;
            }

            var backendRole = roleMap[roleInput.value] || "worker";

            var payload = {
                name:           fullNameInput.value.trim(),
                email:          emailInput.value.trim(),
                phone:          phoneInput.value.trim(),
                password:       passwordInput.value,
                requested_role: backendRole
                // farm_name is saved separately after approval — backend doesn't have a farm_name field on users
            };

            setLoading(true);

            FFMS.api.post("/auth/register-request", payload)
                .then(function () {
                    showMessage(
                        "Your account request has been submitted. An administrator will activate your account before you can sign in.",
                        "success"
                    );
                    form.reset();
                    setLoading(false);
                })
                .catch(function (err) {
                    setLoading(false);
                    if (err.code === "NETWORK_ERROR") {
                        showMessage(err.message, "error");
                    } else if (err.code === "DUPLICATE_EMAIL" || err.status === 409) {
                        document.getElementById("emailError").textContent =
                            err.message || "This email is already registered.";
                        showMessage("Registration failed. Please check the errors below.", "error");
                    } else if (err.code === "PENDING") {
                        showMessage(
                            "A request with this email is already pending admin approval.",
                            "error"
                        );
                    } else {
                        showMessage(err.message || "Registration failed. Please try again.", "error");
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
