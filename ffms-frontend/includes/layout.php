<?php
/**
 * FFMS Shared Layout
 *
 * Every authenticated page is built the same way:
 *
 *   <?php include 'includes/layout.php';
 *         layoutHead('Crops'); layoutSidebar('crops.php'); layoutTopbar('Crop Management'); ?>
 *   ... page content ...
 *   <?php layoutFooter(['js/crops.js']); ?>
 *
 * Behind the page, the three farm photos from the sign-in screen cross-fade very faintly (.app-bg, css/ui.css section 16).
 * The shell is a slim command bar along the bottom edge: Dashboard, Sprout and Planning sit in it directly, and each group of
 * pages (Fields, Livestock ...) is a labelled button with a chevron that opens a list of its pages
 * upward (js/shell.js: on hover, or on click/tap). Search, alerts, theme and the account menu sit at its right end.
 * Each link carries the RBAC resource it needs. js/page-common.js shows only what the signed-in role may
 * open (permissions come from the server's matrix), blocks pages the role may not view, and fills in the
 * user card and farm switcher.
 */

/** Asset URL with a version derived from the file's modified time, so browsers never serve stale JS/CSS after an update. */
function ffmsAsset(string $path): string {
    $full = __DIR__ . '/../' . $path;
    return htmlspecialchars($path) . (is_file($full) ? '?v=' . filemtime($full) : '');
}

/**
 * Sidebar structure: group => [ [href, label, rbac resource, icon key, (optional) alt label when only "my work" applies] ]
 *
 * Grouped by the part of the farm a person is thinking about, not by which table the data sits in, and kept
 * to a handful of links per group so the whole system can be read at a glance. Only the group holding the
 * current page is open to begin with (js/shell.js); the rest stay as titles until they are wanted.
 */
function ffmsNav(): array {
    return [
        'Main' => [
            ['dashboard.php',     'Dashboard',          'dashboard',            'dashboard'],
            ['assistant.php',     'Sprout',             'assistant',            'sprout'],
            ['autopilot.php',     'Autopilot',          'autopilot',            'autopilot'],
            ['notifications.php', 'Alerts',             'notifications',        'bell'],
            ['planning.php',      'Planning',           'land_use_plans',       'calendar'],
        ],
        'Fields &amp; crops' => [
            ['farms.php',         'Farms &amp; Fields', 'farms',                'map'],
            ['crops.php',         'Crops',              'crops',                'crop'],
            ['agronomy.php',      'Agronomy',           'scouting_observations','eye'],
            ['crop-history.php',  'Crop History',       'crop_history',         'chart'],
            ['irrigation.php',    'Irrigation',         'irrigation_systems',   'drop'],
            ['pests.php',         'Pests &amp; Disease','pest_disease_reports', 'bug'],
            ['weather.php',       'Weather',            'weather',              'cloud'],
        ],
        'Livestock' => [
            ['livestock.php',     'Animals',            'animals',              'livestock'],
            ['health.php',        'Animal health',      'animal_treatments',    'heart'],
            ['feeding.php',       'Feed &amp; Production', 'feed_logs',         'feed'],
        ],
        'Harvest &amp; stock' => [
            ['harvest.php',       'Harvest',            'harvests',             'harvest'],
            ['postharvest.php',   'Post-harvest',       'postharvest_records',  'pack'],
            ['inventory.php',     'Inventory',          'inventory',            'box'],
            ['warehouses.php',    'Storage',            'warehouses',           'warehouse'],
        ],
        'People &amp; equipment' => [
            ['labour.php',        'Labour',             'employees|my_work',    'users', 'My Work'],
            ['performance.php',   'Performance',        'employee_reviews',     'clipboard'],
            ['equipment.php',     'Equipment',          'equipment',            'tool'],
            ['machinery.php',     'Machinery',          'equipment_faults',     'gauge'],
        ],
        'Money &amp; trade' => [
            ['sales.php',         'Sales &amp; Market', 'sales_orders',         'bag'],
            ['invoices.php',      'Invoices',           'invoices',             'receipt'],
            ['contracts.php',     'Contracts &amp; Markets', 'contracts',       'link'],
            ['quotations.php',    'Quotations',         'quotations',           'quote'],
            ['suppliers.php',     'Suppliers',          'suppliers',            'truck'],
            ['finance.php',       'Finance',            'finance_transactions', 'dollar'],
            ['whatif.php',        'What-if',            'whatif',               'whatif'],
            ['budgets.php',       'Budgets &amp; Loans','budgets',              'wallet'],
        ],
        'Reports &amp; admin' => [
            ['reports.php',       'Reports',            'reports',              'chart'],
            ['users.php',         'User Management',    'users',                'shield'],
            ['audit.php',         'Audit Log',          'audit_logs',           'file'],
            ['lists.php',         'Dropdown Lists',     'option_lists',         'list'],
        ],
    ];
}

/** One-line description shown under each page's title. */
function ffmsPageDescriptions(): array {
    return [
        'assistant.php'     => 'Ask about your farm in plain words. Answers come from your own records.',
        'autopilot.php'     => 'What TNC Agri did on its own, and the work it prepared for you to confirm.',
        'advisor.php'       => 'Plain-language advice from your records and the weather forecast, with the reasoning behind each item.',
        'notifications.php' => 'Things that need your attention.',
        'farms.php'         => 'Your farms, their fields, team and map position.',
        'crops.php'         => 'What is planted, where, and how it is doing.',
        'irrigation.php'    => 'Irrigation systems and watering schedules.',
        'livestock.php'     => 'Animals, their health and production.',
        'pests.php'         => 'Report problems, track treatments and see what is spreading.',
        'weather.php'       => 'Forecast and rainfall history for your farm.',
        'harvest.php'       => 'Harvest records and yields.',
        'inventory.php'     => 'Seeds, feed, chemicals and supplies, and what is running low.',
        'equipment.php'     => 'Machinery, its condition and maintenance.',
        'labour.php'        => 'Your team, tasks, attendance and payroll.',
        'warehouses.php'    => 'Storage locations and what is kept in them.',
        'sales.php'         => 'Orders and customers.',
        'finance.php'       => 'Income, expenses and profit.',
        'whatif.php'        => 'Move a price, the yield or a cost and see what it does to profit, using the last twelve months of your own books.',
        'suppliers.php'     => 'Who you buy from, and purchase orders.',
        'reports.php'       => 'Generate and export reports.',
        'users.php'         => 'Accounts, approvals, roles and farm access.',
        'audit.php'         => 'Who did what, and when.',
        'lists.php'         => 'Options people added to dropdowns by choosing Other: fix a spelling, or remove one nobody uses.',
        'planning.php'      => 'What is due and when, the harvest schedule, and how yields and revenue compare with what you expected.',
        'crop-history.php'  => 'Every planting of a crop compared across seasons: yield, sprays, fertiliser, pests and weather, with an analysis grounded in your records.',
        'agronomy.php'      => 'Field scouting, what to plant where, seeds and the nursery, soil tests and crop growth.',
        'health.php'        => 'Treatments and withdrawal periods, births and deaths, and what the losses tell you.',
        'feeding.php'       => 'What the animals were fed, and what they produced.',
        'postharvest.php'   => 'Handling and packaging, dispatch to buyers, and what the stock is worth.',
        'machinery.php'     => 'Faults, who has which machine, pump readings and depreciation.',
        'performance.php'   => 'How the team is doing: tasks, attendance and reviews.',
        'invoices.php'      => 'Invoices and the payments against them.',
        'contracts.php'     => 'Buyer and supplier agreements, market destinations and prices.',
        'budgets.php'       => 'What you planned to spend, and what you owe.',
        'quotations.php'    => 'Compare supplier quotes and turn the best one into a purchase order.',
    ];
}

/** The TNC Agri mark: a sprout whose two leaves make a T, on a tile in the brand green (the tile follows the theme). */
function ffmsLogo(int $size = 36): string {
    return '<svg class="logo-mark" viewBox="0 0 40 40" width="' . $size . '" height="' . $size . '" aria-hidden="true">'
        . '<rect width="40" height="40" rx="11" fill="currentColor"/>'
        . '<path d="M20 19.5C20 13 15.5 9.5 8.5 10c0 6.5 4.2 10 11.5 9.5z" fill="#fff"/>'
        . '<path d="M20 19.5C20 13 24.5 9.5 31.5 10c0 6.5-4.2 10-11.5 9.5z" fill="#fff"/>'
        . '<path d="M20 32V18" stroke="#fff" stroke-width="3.6" stroke-linecap="round" fill="none"/>'
        . '<path d="M12.5 32.5h15" stroke="#fff" stroke-opacity=".55" stroke-width="2.4" stroke-linecap="round" fill="none"/></svg>';
}

function ffmsIcon(string $key): string {
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/>',
        'list'      => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/>',
        'bulb'      => '<path d="M9 18h6M10 22h4"/><path d="M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.2 1 2V17h6v-.3c0-.8.4-1.5 1-2A7 7 0 0 0 12 2z"/>',
        'bell'      => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>',
        'map'       => '<path d="M1 6v16l7-4 8 4 7-4V2l-7 4-8-4-7 4z"/><path d="M8 2v16M16 6v16"/>',
        'crop'      => '<path d="M12 22V10"/><path d="M12 10C12 6 9 4 5 4c0 4 2 6 7 6z"/><path d="M12 13c0-3 2-5 6-5 0 3-2 5-6 5z"/>',
        'drop'      => '<path d="M12 2.7s7 6.3 7 11.3a7 7 0 0 1-14 0c0-5 7-11.3 7-11.3z"/>',
        'livestock' => '<path d="M4 8c0-2 1-4 3-4l2 2h6l2-2c2 0 3 2 3 4v4a4 4 0 0 1-4 4h-1v3H9v-3H8a4 4 0 0 1-4-4z"/><circle cx="9" cy="11" r=".7"/><circle cx="15" cy="11" r=".7"/>',
        'bug'       => '<path d="M8 2l1.9 1.9M16 2l-1.9 1.9"/><path d="M9 7.1V6a3 3 0 0 1 6 0v1.1"/><rect x="7" y="7" width="10" height="13" rx="5"/><path d="M12 20V11M4 12h3M17 12h3M4 19l3-2M20 19l-3-2M4 5l3 2M20 5l-3 2"/>',
        'cloud'     => '<path d="M18 10h-1.3A6 6 0 1 0 8 17h10a3.5 3.5 0 0 0 0-7z"/>',
        'box'       => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'archive'   => '<rect x="2" y="3" width="20" height="5" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8M10 12h4"/>',
        'tool'      => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.8-3.8a6 6 0 0 1-7.9 7.9l-6.9 6.9a2.1 2.1 0 0 1-3-3l6.9-6.9a6 6 0 0 1 7.9-7.9z"/>',
        'users'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
        'warehouse' => '<path d="M3 21V9l9-6 9 6v12"/><path d="M9 21v-6h6v6"/>',
        'bag'       => '<path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        'dollar'    => '<path d="M12 1v22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
        'truck'     => '<rect x="1" y="3" width="15" height="13"/><path d="M16 8h4l3 3v5h-7z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        'chart'     => '<path d="M18 20V10M12 20V4M6 20v-6"/>',
        'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'file'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/>',
        'search'    => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
        'pin'       => '<path d="M12 21s7-6.2 7-11.5a7 7 0 0 0-14 0C5 14.800 12 21 12 21z"/><circle cx="12" cy="9.500" r="2.500"/>',
        'chevron'   => '<path d="m9 6 6 6-6 6"/>',
        'chevdown'  => '<path d="m6 9 6 6 6-6"/>',
        'panel'     => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
        'menu'      => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/>',
        'more'      => '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>',
        'leaf'      => '<path d="M11 20A7 7 0 0 1 9.800 6.100C15.500 5 17 4.500 19 2c1 2 2 4.180 2 8 0 5.500-4.780 10-10 10z"/><path d="M2 21c0-3 1.850-5.360 5.080-6C9.500 14.520 12 13 13 12"/>',
        'check'     => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
        'refresh'   => '<path d="M20 11a8 8 0 0 0-14.500-4.500L3 9"/><path d="M3 4v5h5"/><path d="M4 13a8 8 0 0 0 14.500 4.500L21 15"/><path d="M21 20v-5h-5"/>',
        'download'  => '<path d="M12 3v12m0 0-4-4m4 4 4-4"/><path d="M4 19h16"/>',
        'tick'      => '<path d="m5 12 5 5 9-10"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 10h18"/>',
        'receipt'   => '<path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"/><path d="M9 7h6M9 11h6M9 15h4"/>',
        'wallet'    => '<path d="M3 7a2 2 0 0 1 2-2h13v4"/><path d="M3 7v11a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-9a1 1 0 0 0-1-1H5a2 2 0 0 1-2-2z"/><circle cx="17" cy="14.500" r="1"/>',
        'link'      => '<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
        'gauge'     => '<path d="M12 14l4-4"/><path d="M3.300 17a10 10 0 1 1 17.400 0"/>',
        'clipboard' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
        'quote'     => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 9h8M8 13h5"/>',
        'feed'      => '<path d="M12 22V9"/><path d="M12 9c-2 0-4-1.500-4-4 2.500 0 4 1.500 4 4z"/><path d="M12 9c2 0 4-1.500 4-4-2.500 0-4 1.500-4 4z"/><path d="M12 15c-2 0-4-1.500-4-4 2.500 0 4 1.500 4 4z"/><path d="M12 15c2 0 4-1.500 4-4-2.500 0-4 1.500-4 4z"/>',
        'spark'     => '<path d="M12 3l1.900 5.100L19 10l-5.100 1.900L12 17l-1.900-5.100L5 10l5.100-1.900z"/><path d="M19 3v4M17 5h4M5 17v4M3 19h4"/>',
        'moon'      => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        'sun'       => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'sprout'    => '<path d="M12 22V11"/><path d="M12 11C12 7 9 5 5 5c0 4 2 6 7 6z"/><path d="M12 14c0-3 2-5 6-5 0 3-2 5-6 5z"/>',
        'eye'       => '<path d="M2 12s3.500-7 10-7 10 7 10 7-3.500 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'heart'     => '<path d="M20.800 4.600a5.500 5.500 0 0 0-7.800 0L12 5.700l-1-1.100a5.500 5.500 0 0 0-7.800 7.800l1 1.100L12 21.200l7.800-7.700 1-1.100a5.500 5.500 0 0 0 0-7.800z"/>',
        'alert'     => '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17v.01"/>',
    ];
    $p = $paths[$key] ?? '';
    return '<svg class="nav-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

/**
 * Font Awesome icon for the shell (sidebar, top bar, menus). Same keys as ffmsIcon(); the page bodies keep using
 * the inline SVG set, so a button inside a page still looks the way it always has.
 */
function ffmsFa(string $key, string $extra = ''): string {
    $names = [
        'dashboard' => 'house',          'sprout'    => 'wand-magic-sparkles', 'bell'      => 'bell',
        'calendar'  => 'calendar-days',  'map'       => 'border-all',          'crop'      => 'seedling',
        'eye'       => 'microscope',     'drop'      => 'droplet',             'bug'       => 'bug',
        'cloud'     => 'cloud-sun',      'livestock' => 'cow',                 'heart'     => 'heart-pulse',
        'feed'      => 'bowl-food',      'harvest'   => 'wheat-awn',           'pack'      => 'boxes-packing',
        'box'       => 'box',            'warehouse' => 'warehouse',           'users'     => 'people-group',
        'clipboard' => 'clipboard-check','tool'      => 'tractor',             'gauge'     => 'gears',
        'bag'       => 'cart-shopping',  'receipt'   => 'file-invoice-dollar', 'link'      => 'handshake',
        'quote'     => 'file-signature', 'truck'     => 'truck-field',         'dollar'    => 'coins',
        'wallet'    => 'wallet',         'chart'     => 'file-lines',          'shield'    => 'user-group',
        'file'      => 'clock-rotate-left', 'search' => 'magnifying-glass',    'logout'    => 'arrow-right-from-bracket',
        'pin'       => 'location-dot',   'chevdown'  => 'chevron-down',        'menu'      => 'bars',
        'moon'      => 'moon',           'sun'       => 'sun',                 'expand'    => 'expand',
        'user'      => 'user',           'leaf'      => 'leaf',               'power'     => 'power-off',
        'chevup'    => 'chevron-up',    'whatif'    => 'sliders',       'autopilot' => 'robot',
    ];
    if (!isset($names[$key])) return ffmsIcon($key);
    return '<i class="' . ($extra !== '' ? $extra . ' ' : '') . 'fa-solid fa-' . $names[$key] . '" aria-hidden="true"></i>';
}

/** HTTPS redirect and security headers for every signed-in page (the API does the same for itself). */
function ffmsSecureRequest(): void {
    $cfg = __DIR__ . '/../../ffms-backend/api/config.php';
    if (is_file($cfg)) { require_once $cfg; ffms_enforce_https(false); }
}

function layoutHead(string $title, array $extraCss = [], string $bodyClass = ''): void {
    $GLOBALS['ffms_body_class'] = $bodyClass;
    ffmsSecureRequest();
    echo '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#fbf3e8" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#1e1510" media="(prefers-color-scheme: dark)">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="TNC Agri">
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="apple-touch-icon" href="images/logo.svg">
    <title>' . htmlspecialchars($title) . ' | TNC Agri</title>
    <link rel="icon" type="image/svg+xml" href="images/logo.svg">
    <script>(function(){try{var t=localStorage.getItem("ffms_theme");if(t!=="light"&&t!=="dark")t=window.matchMedia&&matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";document.documentElement.setAttribute("data-theme",t);}catch(e){}})();</script>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&amp;display=swap">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="' . ffmsAsset('css/style.css') . '">
    <link rel="stylesheet" href="' . ffmsAsset('css/ui.css') . '">
';
    foreach ($extraCss as $css) {
        echo '    <link rel="stylesheet" href="' . htmlspecialchars($css) . '">' . "\n";
    }
    echo '</head>
<body class="dashboard-page' . ($bodyClass !== '' ? ' ' . htmlspecialchars($bodyClass) : '') . '">
<div class="app-bg" aria-hidden="true">
    <div class="app-bg-slide" style="background-image:url(images/farm-login-1.jpg)"></div>
    <div class="app-bg-slide" style="background-image:url(images/farm-login-2.jpg)"></div>
    <div class="app-bg-slide" style="background-image:url(images/farm-login-3.jpg)"></div>
</div>
<div class="dashboard-layout">
';
}

/** An icon without the sidebar's class, at a given size (topbar, menus). */
function ffmsIconSized(string $key, int $size = 18): string {
    return str_replace(['class="nav-icon" ', 'width="18" height="18"'], ['', 'width="' . $size . '" height="' . $size . '"'], ffmsIcon($key));
}

/** The icon on each group button in the dock (keys of ffmsFa). */
function ffmsGroupIcon(string $group): string {
    static $icons = [
        'Fields & crops' => 'crop', 'Livestock' => 'livestock', 'Harvest & stock' => 'harvest',
        'People & equipment' => 'users', 'Money & trade' => 'dollar', 'Reports & admin' => 'chart',
    ];
    return $icons[$group] ?? 'dashboard';
}

/** The short name on a group button in the bar (the list it opens carries the full name). */
function ffmsGroupShort(string $group): string {
    static $short = [
        'Fields & crops' => 'Fields', 'Livestock' => 'Livestock', 'Harvest & stock' => 'Harvest',
        'People & equipment' => 'People', 'Money & trade' => 'Money', 'Reports & admin' => 'Reports',
    ];
    return $short[$group] ?? $group;
}

function layoutSidebar(string $activeHref = ''): void {
    $GLOBALS['ffms_active'] = $activeHref;

    $pageResource = '';
    $direct = '';     // Main: Dashboard, Sprout, Planning, straight in the dock
    $buttons = '';    // one button per other group
    $flyouts = '';    // the list each button opens
    $n = 0;
    foreach (ffmsNav() as $group => $items) {
        $plain = html_entity_decode($group);
        $isMain = ($group === 'Main');
        $rows = '';
        $hasActive = false;
        foreach ($items as $item) {
            [$href, $label, $resource, $icon] = $item;
            $alt = $item[4] ?? '';
            $active = ($href === $activeHref);
            if ($active) {
                $pageResource = $resource;
                $GLOBALS['ffms_crumb'] = [$plain, html_entity_decode($label)];
                $hasActive = true;
            }
            if ($href === 'notifications.php') { continue; }   // Alerts: reached from the bell
            $link = '<a href="' . $href . '" class="nav-link %CLASS%' . ($active ? ' is-active' : '') . '" data-resource="' . $resource . '"'
                . ' data-group="' . htmlspecialchars($plain) . '"' . ($active ? ' aria-current="page"' : '')
                . ($alt !== '' ? ' data-alt-label="' . htmlspecialchars($alt) . '"' : '') . '>'
                . ffmsFa($icon, 'nav-icon') . '<span class="nav-label">' . $label . '</span></a>';
            if ($isMain) { $direct .= str_replace('%CLASS%', 'dock-item', $link); }
            else { $rows .= str_replace('%CLASS%', 'fly-item', $link); }
        }
        if ($isMain) { continue; }
        $n++;
        $id = 'fly-' . $n;
        $buttons .= '<div class="dock-group" data-nav-group data-flyout="' . $id . '" data-group="' . htmlspecialchars($plain) . '">'
            . '<button type="button" class="dock-group-btn' . ($hasActive ? ' has-active' : '') . '" aria-expanded="false" aria-haspopup="true" aria-controls="' . $id . '">'
            . ffmsFa(ffmsGroupIcon($plain), 'dg-ico')
            . '<span class="dg-label">' . ffmsGroupShort($plain) . '</span>' . ffmsFa('chevup', 'dg-chev') . '</button></div>';
        $flyouts .= '<div class="fly" id="' . $id . '" role="menu" aria-label="' . htmlspecialchars($plain) . '" hidden>'
            . '<div class="fly-title">' . $group . '</div>' . $rows . '</div>';
    }

    echo $flyouts . '
<div class="user-pop" id="userPop" role="menu" hidden>
    <div class="up-head"><strong id="topbarUserName">Loading...</strong><small id="topbarUserRole"></small></div>
    <button type="button" class="up-item up-mobile" data-cmdk-open>' . ffmsFa('search') . '<span>Search pages</span></button>
    <button type="button" class="up-item up-mobile" data-theme-toggle>' . ffmsFa('moon') . '<span>Light / dark theme</span></button>
    <button type="button" class="up-item" id="fullscreenBtn" aria-pressed="false">' . ffmsFa('expand') . '<span>Full screen</span></button>
    <a href="#" id="logoutLink" class="up-item up-danger">' . ffmsFa('logout') . '<span>Log out</span></a>
</div>
<footer class="dock" id="dock" aria-label="Pages">
    <div class="dock-left">
        <div class="farm-switch" id="farmSwitch">' . ffmsFa('pin') . '
            <label for="farmSelect">Farm</label>
            <select id="farmSelect" aria-label="Select farm" title="Switch farm"></select>
        </div>
    </div>
    <nav class="dock-pages" id="dockPages" aria-label="Pages">' . $direct . $buttons . '</nav>
    <div class="dock-tray">
        <button type="button" class="dock-btn dock-find" data-cmdk-open title="Search (Ctrl K)" aria-label="Search and jump to a page">' . ffmsFa('search') . '</button>
        <a href="notifications.php" class="dock-btn notification-btn' . (($GLOBALS['ffms_active'] ?? '') === 'notifications.php' ? ' is-active' : '') . '" data-can="notifications:view" title="Alerts" aria-label="Alerts">' . ffmsFa('bell') . '<span class="dock-cap">Alerts</span><span class="notif-badge" id="notifBadge" style="display:none;">0</span></a>
        <button type="button" class="dock-btn dock-theme" data-theme-toggle title="Switch to dark theme" aria-label="Switch to dark theme">' . ffmsFa('moon') . '</button>
        <button type="button" class="dock-btn dock-user" id="userBtn" aria-expanded="false" aria-controls="userPop" title="Your account" aria-label="Your account"><span class="avatar" id="userAvatar">?</span></button>
        <button type="button" class="dock-btn dock-menu" id="dockMenuBtn" aria-expanded="false" aria-controls="mobileNav" aria-label="All pages and settings">' . ffmsFa('menu') . '<span class="dock-cap">Menu</span></button>
    </div>
</footer>
<div class="mnav" id="mobileNav" role="dialog" aria-modal="true" aria-label="Menu" hidden></div>
';
    // Tell page-common.js which permission this page needs
    echo '<script>document.body.setAttribute("data-page-resource", ' . json_encode($pageResource) . ');</script>' . "\n";
}

/**
 * The page header: a small group label, the title, a one-line description, and (on the right) the page's own actions.
 * The dashboard fills in its greeting from js/dashboard.js; the assistant has its own header.
 */
function layoutTopbar(string $heading): void {
    [$group] = $GLOBALS['ffms_crumb'] ?? [''];
    $active = $GLOBALS['ffms_active'] ?? '';
    $desc = ffmsPageDescriptions()[$active] ?? '';
    echo '<div class="dashboard-main">
<main class="dashboard-content" id="main">
';
    if ($active !== 'assistant.php') {
        echo '<header class="page-head" id="pageTitle"><div class="ph-text">'
           . (($group !== '' && $group !== 'Main') ? '<p class="ph-crumb">' . htmlspecialchars($group) . '</p>' : '')
           . '<h1 id="dashboardPageTitle">' . htmlspecialchars($heading) . '</h1>'
           . '<p class="ph-desc" id="phDesc">' . htmlspecialchars($desc) . '</p></div>'
           . '<div class="pt-actions" id="ptActions"></div></header>' . "\n";
    }
}

/**
 * Close the page and load scripts. Page scripts are only loaded when the signed-in role may view
 * the page (window.FFMS_BLOCKED is set by page-common.js), so a blocked page never even starts.
 */
function layoutFooter(array $scripts = []): void {
    echo '</main>
</div><!-- .dashboard-main -->
</div><!-- .dashboard-layout -->

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="' . ffmsAsset('js/api.js') . '"></script>
<script src="' . ffmsAsset('js/icons.js') . '"></script>
<script src="' . ffmsAsset('js/page-common.js') . '"></script>
<script src="' . ffmsAsset('js/option-lists.js') . '"></script>
<script src="' . ffmsAsset('js/scroll-stability.js') . '"></script>
<script src="' . ffmsAsset('js/searchable-select.js') . '"></script>
<script src="' . ffmsAsset('js/shell.js') . '"></script>
<script src="' . ffmsAsset('js/charts.js') . '"></script>
<script src="' . ffmsAsset('js/sections.js') . '"></script>
<script src="' . ffmsAsset('js/sprout.js') . '"></script>
<script src="' . ffmsAsset('js/prepared.js') . '"></script>
';
    if ($scripts) {
        // Appended with async=false so they still run in order, one after the shared scripts above.
        // (document.write was used here before; it re-opens the document if it ever runs after parsing.)
        echo '<script>
(function () {
    if (window.FFMS_BLOCKED) return;
    ' . json_encode(array_map('ffmsAsset', array_values($scripts))) . '.forEach(function (src) {
        var s = document.createElement("script");
        s.src = src; s.async = false;
        document.head.appendChild(s);
    });
})();
</script>
';
    }
    echo '</body>
</html>
';
}
?>
