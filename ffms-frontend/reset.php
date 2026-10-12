<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <link rel="manifest" href="manifest.webmanifest">
    <title>Choose a new password | TNC Agri</title>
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
                <h1>Choose a new password</h1>
                <p>At least 8 characters, including a number.</p>
            </header>
            <div id="msg" class="login-message" role="alert" hidden></div>
            <form id="resetForm" class="login-form" novalidate>
                <div class="form-group">
                    <label for="password">New password</label>
                    <input type="password" id="password" autocomplete="new-password" required minlength="8">
                </div>
                <div class="form-group">
                    <label for="confirm">Confirm new password</label>
                    <input type="password" id="confirm" autocomplete="new-password" required minlength="8">
                </div>
                <button type="submit" class="btn-login">Change password</button>
            </form>
            <p class="login-footer-text"><a href="login.php">Back to sign in</a></p>
        </section>
    </main>
    <script src="js/api.js?v=<?= (int)@filemtime(__DIR__ . '/js/api.js') ?>"></script>
    <script src="js/password-reset.js?v=<?= (int)@filemtime(__DIR__ . '/js/password-reset.js') ?>"></script>
</body>
</html>
