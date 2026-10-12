<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <link rel="manifest" href="manifest.webmanifest">
    <title>Forgot password | TNC Agri</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap">
    <link rel="stylesheet" href="css/style.css?v=<?php echo @filemtime(__DIR__ . '/css/style.css'); ?>">
</head>
<body class="login-page">
    <div class="login-background" aria-hidden="true">
        <div class="login-slide is-active" style="background-image: url('images/farm-login-1.jpg');"></div>
        <div class="login-overlay"></div>
    </div>
    <main class="login-wrapper">
        <section class="login-card">
            <header class="login-header">
                <div class="login-logo" aria-hidden="true">TNC Agri</div>
                <h1>Forgot your password?</h1>
                <p>Enter the email you sign in with and we will send you a link to choose a new one.</p>
            </header>
            <div id="msg" class="login-message" role="alert" hidden></div>
            <form id="forgotForm" class="login-form" novalidate>
                <div class="form-group">
                    <label for="email">Email address</label>
                    <input type="email" id="email" autocomplete="username" required>
                </div>
                <button type="submit" class="btn-login">Send reset link</button>
            </form>
            <p class="login-footer-text"><a href="login.php">Back to sign in</a></p>
        </section>
    </main>
    <script src="js/api.js?v=<?= (int)@filemtime(__DIR__ . '/js/api.js') ?>"></script>
    <script src="js/password-reset.js?v=<?= (int)@filemtime(__DIR__ . '/js/password-reset.js') ?>"></script>
</body>
</html>
