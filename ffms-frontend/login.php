<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <link rel="manifest" href="manifest.webmanifest">
    <title>Login | TNC Agri</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap">
    <link rel="stylesheet" href="css/style.css?v=<?php echo @filemtime(__DIR__ . '/css/style.css'); ?>">
</head>
<body class="login-page">

    <!-- Real farm photos rotate behind the login card -->
    <div class="login-background" aria-hidden="true">
        <div class="login-slide is-active" style="background-image: url('images/farm-login-1.jpg');"></div>
        <div class="login-slide" style="background-image: url('images/farm-login-2.jpg');"></div>
        <div class="login-slide" style="background-image: url('images/farm-login-3.jpg');"></div>
        <div class="login-overlay"></div>
    </div>

    <main class="login-wrapper">
        <section class="login-card">
            <header class="login-header">
                <div class="login-logo" aria-hidden="true">TNC Agri</div>
                <h1>Welcome back</h1>
                <p>Sign in to manage farms, crops, livestock, and operations.</p>
            </header>

            <!-- JavaScript shows success or error messages here -->
            <div id="loginMessage" class="login-message" role="alert" hidden></div>

            <form id="loginForm" class="login-form" novalidate>
                <div class="form-group">
                    <label for="email">Email address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="e.g.  manager@farm.ac.za"
                        autocomplete="username"
                        required
                    >
                    <small id="emailError" class="field-error"></small>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="password-wrap">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                            minlength="6"
                        >
                        <button type="button" id="togglePassword" class="toggle-password">
                            Show
                        </button>
                    </div>
                    <small id="passwordError" class="field-error"></small>
                </div>

                <div class="form-row">
                    <label class="remember-me">
                        <input type="checkbox" id="rememberMe" name="rememberMe">
                        Remember me
                    </label>
                    <a href="#" class="forgot-link">Forgot password?</a>
                </div>

                <button type="submit" class="btn-login">Sign in</button>
            </form>

            <p class="login-footer-text">
                New farm account?
                <a href="register.php">Create an account</a>
            </p>
        </section>
    </main>

    <script src="js/api.js?v=<?= (int)@filemtime(__DIR__ . '/js/api.js') ?>"></script>
    <script src="js/script.js?v=<?= (int)@filemtime(__DIR__ . '/js/script.js') ?>"></script>
</body>
</html>
