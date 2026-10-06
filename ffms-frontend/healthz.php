<?php
// Liveness probe for the host (Render health check, uptime monitors). Deliberately touches no database.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo 'ok';
