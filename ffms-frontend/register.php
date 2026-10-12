<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <link rel="manifest" href="manifest.webmanifest">
    <title>Register | TNC Agri</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap">
    <link rel="stylesheet" href="css/style.css?v=<?php echo @filemtime(__DIR__ . '/css/style.css'); ?>">
</head>
<body class="login-page">

    <div class="login-background" aria-hidden="true">
        <div class="login-slide is-active" style="background-image: url('images/farm-login-1.jpg');"></div>
        <div class="login-slide" style="background-image: url('images/farm-login-2.jpg');"></div>
        <div class="login-slide" style="background-image: url('images/farm-login-3.jpg');"></div>
        <div class="login-overlay"></div>
    </div>

    <main class="login-wrapper">
        <section class="login-card register-card">
            <header class="login-header">
                <div class="login-logo" aria-hidden="true">TNC Agri</div>
                <h1>Create your farm account</h1>
                <p>Register to start managing farms, crops, livestock, and operations.</p>
            </header>

            <div id="registerMessage" class="login-message" role="alert" hidden></div>

            <form id="registerForm" class="login-form" novalidate>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="fullName">Full name</label>
                        <input
                            type="text"
                            id="fullName"
                            name="fullName"
                            placeholder="e.g. Thabo Nkosi"
                            autocomplete="name"
                            required
                        >
                        <small id="fullNameError" class="field-error"></small>
                    </div>

                    <div class="form-group">
                        <label for="phone">Phone number</label>
                        <input
                            type="tel"
                            id="phone"
                            name="phone"
                            placeholder="e.g. 082 123 4567"
                            autocomplete="tel"
                            required
                        >
                        <small id="phoneError" class="field-error"></small>
                    </div>
                </div>

                <div class="form-group">
                    <label for="email">Email address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="e.g.  owner@farm.ac.za"
                        autocomplete="email"
                        required
                    >
                    <small id="emailError" class="field-error"></small>
                </div>

                <div class="form-group">
                    <label for="farmName">Farm name</label>
                    <input
                        type="text"
                        id="farmName"
                        name="farmName"
                        placeholder="e.g. Green Valley Farm"
                        required
                    >
                    <small id="farmNameError" class="field-error"></small>
                </div>

                <div class="form-group">
                    <label for="role">Account role</label>
                    <select id="role" name="role" required>
                        <option value="">Select your role</option>
                        <option value="farm-owner">Farm Owner</option>
                        <option value="farm-manager">Farm Manager</option>
                        <option value="agronomist">Agronomist</option>
                        <option value="accountant">Accountant</option>
                        <option value="worker">Worker</option>
                    </select>
                    <small id="roleError" class="field-error"></small>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="password">Password</label>
                        <div class="password-wrap">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="At least 8 characters"
                                autocomplete="new-password"
                                required
                                minlength="8"
                            >
                            <button type="button" id="togglePassword" class="toggle-password">
                                Show
                            </button>
                        </div>
                        <small id="passwordError" class="field-error"></small>
                    </div>

                    <div class="form-group">
                        <label for="confirmPassword">Confirm password</label>
                        <input
                            type="password"
                            id="confirmPassword"
                            name="confirmPassword"
                            placeholder="Re-enter password"
                            autocomplete="new-password"
                            required
                            minlength="8"
                        >
                        <small id="confirmPasswordError" class="field-error"></small>
                    </div>
                </div>

                <label class="remember-me terms-row">
                    <input type="checkbox" id="terms" name="terms" required>
                    I agree to use this system for authorised farm operations only.
                </label>
                <small id="termsError" class="field-error"></small>

                <button type="submit" class="btn-login">Create account</button>
            </form>

            <p class="login-footer-text">
                Already have an account?
                <a href="login.php">Sign in</a>
            </p>
        </section>
    </main>

    <script src="js/api.js?v=<?= (int)@filemtime(__DIR__ . '/js/api.js') ?>"></script>
    <script src="js/register.js?v=<?= (int)@filemtime(__DIR__ . '/js/register.js') ?>"></script>
</body>
</html>