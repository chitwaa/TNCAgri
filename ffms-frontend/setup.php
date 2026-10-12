<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TNC Agri Setup</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap">
    <link rel="stylesheet" href="css/style.css?v=<?php echo @filemtime(__DIR__ . '/css/style.css'); ?>">
    <style>
        body { background:#edf3ee; font-family:'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; display:flex; align-items:center; justify-content:center; min-height:100vh; margin:0; }
        .setup-card { background:#fff; border-radius:16px; padding:36px 32px; max-width:560px; width:100%; box-shadow:0 12px 32px rgba(0,0,0,.14); }
        .setup-card h1 { color:#8f3b17; margin-bottom:8px; font-size:1.6rem; }
        .setup-card p  { color:#4d5b4d; margin-bottom:20px; line-height:1.5; }
        .step { background:#fff8ef; border-left:4px solid #e08a3c; border-radius:8px; padding:14px 16px; margin-bottom:14px; font-size:.93rem; color:#5a4030; }
        .step strong { display:block; margin-bottom:4px; font-size:1rem; }
        .step code { background:#e0f0e0; padding:2px 6px; border-radius:4px; font-family:monospace; }
        .btn-setup { display:block; width:100%; background:#c65a1e; color:#fff; border:none; border-radius:8px; padding:13px; font-size:1rem; font-weight:700; cursor:pointer; margin-top:8px; text-align:center; text-decoration:none; }
        .btn-setup:hover { background:#8f3b17; }
        .btn-setup:disabled { background:#aaa; cursor:not-allowed; }
        #result { display:none; margin-top:16px; padding:14px; border-radius:8px; font-size:.88rem; white-space:pre-wrap; font-family:monospace; line-height:1.6; }
        .ok  { background:#ebf8ef; color:#1d5b30; border:1px solid #a7d9b0; }
        .err { background:#fdecea; color:#b71c1c; border:1px solid #f0a7a1; }
        .done-box { background:#fff8ef; border:1px solid #a5d6a7; border-radius:10px; padding:18px 20px; margin-top:18px; display:none; }
        .done-box h3 { color:#8f3b17; margin-bottom:10px; }
        .done-box p { margin:0 0 14px; color:#5a4030; font-size:.93rem; }
        .warn { background:#fff8e1; border:1px solid #f9d04a; border-radius:8px; padding:12px 14px; margin-top:12px; font-size:.88rem; color:#5a4000; }
    </style>
</head>
<body>
<div class="setup-card">
    <h1>TNC Agri Database Setup</h1>
    <p>Creates all database tables and a single admin account. No demo data is inserted — all data you see will be real data you enter.</p>

    <div class="step"><strong>Step 1 — MySQL must be running</strong>Open XAMPP Control Panel → start <code>Apache</code> and <code>MySQL</code>.</div>
    <div class="step"><strong>Step 2 — Create the database</strong>Open <a href="http://localhost/phpmyadmin" target="_blank">phpMyAdmin</a> → create database <code>ffms</code> with collation <code>utf8mb4_general_ci</code>.</div>
    <div class="step"><strong>Step 3 — Run setup</strong>Click the button below.</div>

    <button class="btn-setup" id="btnSetup">Run Setup</button>

    <div id="result"></div>

    <div class="done-box" id="doneBox">
        <h3>Setup complete</h3>
        <p>Your admin account has been created. The one-time password is shown in the box above &mdash; copy it now, it will not be displayed again.</p>
        <div class="warn">Setup is now locked and cannot be run again. Change your password after first login.</div>
        <br>
        <a href="login.php" class="btn-setup">Go to login</a>
    </div>
</div>

<script>
document.getElementById("btnSetup").addEventListener("click", function () {
    var btn    = this;
    var result = document.getElementById("result");
    var done   = document.getElementById("doneBox");

    btn.disabled    = true;
    btn.textContent = "Running…";
    result.style.display = "none";
    done.style.display   = "none";

    fetch("../ffms-backend/database/run_setup.php")
        .then(function (r) { return r.text(); })
        .then(function (text) {
            result.className     = "ok";
            result.textContent   = text;
            result.style.display = "block";
            btn.textContent      = "Done";

            if (text.indexOf("Setup complete") !== -1 || text.indexOf("created") !== -1) {
                done.style.display = "block";
            }
        })
        .catch(function (err) {
            result.className     = "err";
            result.textContent   = "Error: " + err.message + "\n\nCheck that XAMPP Apache and MySQL are both running, and that the 'ffms' database exists in phpMyAdmin.";
            result.style.display = "block";
            btn.disabled         = false;
            btn.textContent      = "Retry";
        });
});
</script>
</body>
</html>
