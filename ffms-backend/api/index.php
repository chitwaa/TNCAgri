<?php
/**
 * FFMS API Entry Point & Front Controller Router
 * Handles all 21 Modules with standardized REST routing, CORS & error trapping.
 */

// ── Output buffering FIRST — catches any stray output before headers ─────────
ob_start();

require_once __DIR__ . '/config.php';

// ── Force JSON content type and disable HTML error display immediately ────────
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');

// ── Global exception/error handler — ensures JSON is always returned ──────────
set_exception_handler(function (Throwable $e) {
    ob_end_clean(); // discard any stray HTML output
    http_response_code(500);
    header('Content-Type: application/json');
    error_log('FFMS unhandled exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    echo json_encode([
        'success' => false,
        'error' => [
            'code'    => 'INTERNAL_SERVER_ERROR',
            'message' => APP_DEBUG ? $e->getMessage() : 'An internal error occurred.',
        ]
    ]);
    exit;
});

set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline) {
    if (!(error_reporting() & $errno)) return false;
    ob_end_clean();
    http_response_code(500);
    header('Content-Type: application/json');
    error_log("FFMS PHP error: $errstr in $errfile on line $errline");
    echo json_encode([
        'success' => false,
        'error' => [
            'code'    => 'PHP_ERROR',
            'message' => APP_DEBUG ? "$errstr in $errfile on line $errline" : 'An internal error occurred.',
        ]
    ]);
    exit;
});

// Transport security: redirect to https when forced, and send the security headers
ffms_enforce_https(true);

// CORS Headers — set before any output
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, ALLOWED_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS, PATCH');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Origin, X-Requested-With');
header('Access-Control-Max-Age: 86400');

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Require configuration and controllers
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/middleware.php';

// Controllers
require_once __DIR__ . '/controllers/BaseController.php';
require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/UserController.php';
require_once __DIR__ . '/controllers/FarmController.php';
require_once __DIR__ . '/controllers/CropController.php';
require_once __DIR__ . '/controllers/IrrigationController.php';
require_once __DIR__ . '/controllers/LivestockController.php';
require_once __DIR__ . '/controllers/InventoryController.php';
require_once __DIR__ . '/controllers/EquipmentController.php';
require_once __DIR__ . '/controllers/LabourController.php';
require_once __DIR__ . '/controllers/PestDiseaseController.php';
require_once __DIR__ . '/controllers/WeatherController.php';
require_once __DIR__ . '/controllers/HarvestController.php';
require_once __DIR__ . '/controllers/SalesController.php';
require_once __DIR__ . '/controllers/FinanceController.php';
require_once __DIR__ . '/controllers/SupplierController.php';
require_once __DIR__ . '/controllers/WarehouseController.php';
require_once __DIR__ . '/controllers/DashboardController.php';
require_once __DIR__ . '/controllers/NotificationController.php';
require_once __DIR__ . '/controllers/ReportController.php';
require_once __DIR__ . '/controllers/AuditController.php';
require_once __DIR__ . '/controllers/AdvisorController.php';
require_once __DIR__ . '/controllers/ExtraController.php';
require_once __DIR__ . '/controllers/InsightController.php';
require_once __DIR__ . '/controllers/AssistantController.php';
require_once __DIR__ . '/controllers/VisionController.php';
require_once __DIR__ . '/controllers/WhatIfController.php';
require_once __DIR__ . '/controllers/AutopilotController.php';
require_once __DIR__ . '/controllers/OptionsController.php';
require_once __DIR__ . '/controllers/CropCycleController.php';

// Extract requested path
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);

// Normalize path: strip script name or /api prefix
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$scriptDir = dirname($scriptName);

// Strip prefix
if ($scriptDir !== '/' && strpos($path, $scriptDir) === 0) {
    $path = substr($path, strlen($scriptDir));
}
if (strpos($path, '/api') === 0) {
    $path = substr($path, 4);
}
$path = '/' . trim($path, '/');
$method = strtoupper($_SERVER['REQUEST_METHOD']);

// Route Dispatcher
try {
    // 1. Auth & Users
    if ($path === '/auth/register' && $method === 'POST') {
        (new AuthController())->register();
    } elseif ($path === '/auth/login' && $method === 'POST') {
        (new AuthController())->login();
    } elseif ($path === '/auth/me' && $method === 'GET') {
        (new AuthController())->me();
    } elseif ($path === '/auth/permissions' && $method === 'GET') {
        (new AuthController())->permissions();
    } elseif ($path === '/auth/logout' && $method === 'POST') {
        (new AuthController())->logout();
    } elseif ($path === '/auth/forgot' && $method === 'POST') {
        (new AuthController())->forgotPassword();
    } elseif ($path === '/auth/reset' && $method === 'POST') {
        (new AuthController())->resetPassword();
    } elseif ($path === '/me/preferences' && $method === 'GET') {
        (new ExtraController())->myPreferences();
    } elseif ($path === '/me/preferences' && ($method === 'PUT' || $method === 'POST')) {
        (new ExtraController())->setMyPreferences();
    } elseif ($path === '/message-outbox' && $method === 'GET') {
        (new ExtraController())->outbox();
    } elseif ($path === '/auth/register-request' && $method === 'POST') {
        (new AuthController())->registerRequest();
    } elseif ($path === '/account-requests' && $method === 'GET') {
        (new UserController())->listAccountRequests();
    } elseif (preg_match('#^/account-requests/(\d+)/approve$#', $path, $m) && ($method === 'POST' || $method === 'PUT')) {
        (new UserController())->approveRequest((int)$m[1]);
    } elseif (preg_match('#^/account-requests/(\d+)/reject$#', $path, $m) && ($method === 'POST' || $method === 'PUT')) {
        (new UserController())->rejectRequest((int)$m[1]);
    } elseif ($path === '/users' && $method === 'GET') {
        (new UserController())->listUsers();
    } elseif ($path === '/users' && $method === 'POST') {
        (new UserController())->createUser();
    } elseif (preg_match('#^/users/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new UserController())->getUser($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new UserController())->updateUser($id);
        elseif ($method === 'DELETE') (new UserController())->deleteUser($id);
    }

    // 2. Farms & Fields
    elseif ($path === '/farms' && $method === 'GET') {
        (new FarmController())->listFarms();
    } elseif ($path === '/farms' && $method === 'POST') {
        (new FarmController())->createFarm();
    } elseif (preg_match('#^/farms/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new FarmController())->getFarm($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new FarmController())->updateFarm($id);
        elseif ($method === 'DELETE') (new FarmController())->deleteFarm($id);
    } elseif (preg_match('#^/farms/(\d+)/fields$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new FarmController())->listFields($id);
        elseif ($method === 'POST') (new FarmController())->createField($id);
    } elseif (preg_match('#^/farms/(\d+)/members$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new FarmController())->listMembers($id);
        elseif ($method === 'POST') (new FarmController())->addMember($id);
    } elseif (preg_match('#^/farms/(\d+)/members/(\d+)$#', $path, $m) && $method === 'DELETE') {
        (new FarmController())->removeMember((int)$m[1], (int)$m[2]);
    } elseif (preg_match('#^/fields/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new FarmController())->getField($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new FarmController())->updateField($id);
        elseif ($method === 'DELETE') (new FarmController())->deleteField($id);
    }

    // 3. Crops & Activities & Predictions
    elseif ($path === '/crops' && $method === 'GET') {
        (new CropController())->listCrops();
    } elseif ($path === '/crops' && $method === 'POST') {
        (new CropController())->createCrop();
    } elseif (preg_match('#^/crops/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new CropController())->getCrop($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new CropController())->updateCrop($id);
        elseif ($method === 'DELETE') (new CropController())->deleteCrop($id);
    } elseif (preg_match('#^/crops/(\d+)/activities$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new CropController())->listActivities($id);
        elseif ($method === 'POST') (new CropController())->createActivity($id);
    } elseif (preg_match('#^/crops/(\d+)/prediction$#', $path, $m) && $method === 'GET') {
        (new CropController())->getPrediction((int)$m[1]);
    }

    // 4. Irrigation
    elseif ($path === '/irrigation-systems' && $method === 'GET') {
        (new IrrigationController())->listSystems();
    } elseif ($path === '/irrigation-systems' && $method === 'POST') {
        (new IrrigationController())->createSystem();
    } elseif (preg_match('#^/irrigation-systems/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new IrrigationController())->getSystem($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new IrrigationController())->updateSystem($id);
        elseif ($method === 'DELETE') (new IrrigationController())->deleteSystem($id);
    } elseif (preg_match('#^/irrigation-systems/(\d+)/schedules$#', $path, $m) && $method === 'POST') {
        (new IrrigationController())->createScheduleForSystem((int)$m[1]);
    } elseif ($path === '/irrigation-schedules' && $method === 'GET') {
        (new IrrigationController())->listSchedules();
    } elseif ($path === '/irrigation-schedules' && $method === 'POST') {
        (new IrrigationController())->createSchedule();
    } elseif (preg_match('#^/irrigation-schedules/(\d+)$#', $path, $m) && $method === 'DELETE') {
        (new IrrigationController())->deleteSchedule((int)$m[1]);
    }

    // 5. Livestock
    elseif ($path === '/animals' && $method === 'GET') {
        (new LivestockController())->listAnimals();
    } elseif ($path === '/animals' && $method === 'POST') {
        (new LivestockController())->createAnimal();
    } elseif (preg_match('#^/animals/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new LivestockController())->getAnimal($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new LivestockController())->updateAnimal($id);
        elseif ($method === 'DELETE') (new LivestockController())->deleteAnimal($id);
    } elseif (preg_match('#^/animals/(\d+)/vaccinations$#', $path, $m) && $method === 'GET') {
        (new LivestockController())->listVaccinations((int)$m[1]);
    } elseif (preg_match('#^/vaccinations/(\d+)$#', $path, $m) && ($method === 'PUT' || $method === 'PATCH')) {
        (new LivestockController())->updateVaccination((int)$m[1]);
    } elseif (preg_match('#^/vaccinations/(\d+)$#', $path, $m) && $method === 'DELETE') {
        (new LivestockController())->deleteVaccination((int)$m[1]);
    } elseif (preg_match('#^/animals/(\d+)/vaccinations$#', $path, $m) && $method === 'POST') {
        (new LivestockController())->addVaccination((int)$m[1]);
    } elseif (preg_match('#^/animals/(\d+)/weights$#', $path, $m) && $method === 'POST') {
        (new LivestockController())->addWeight((int)$m[1]);
    } elseif (preg_match('#^/animals/(\d+)/breeding$#', $path, $m) && $method === 'POST') {
        (new LivestockController())->addBreeding((int)$m[1]);
    }

    // 6. Inventory & Stock Movement
    elseif ($path === '/inventory' && $method === 'GET') {
        (new InventoryController())->listInventory();
    } elseif ($path === '/inventory' && $method === 'POST') {
        (new InventoryController())->createItem();
    } elseif ($path === '/inventory/low-stock' && $method === 'GET') {
        (new InventoryController())->getLowStock();
    } elseif (preg_match('#^/inventory/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new InventoryController())->getItem($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new InventoryController())->updateItem($id);
        elseif ($method === 'DELETE') (new InventoryController())->deleteItem($id);
    } elseif (preg_match('#^/inventory/(\d+)/stock-movement$#', $path, $m) && $method === 'POST') {
        (new InventoryController())->stockMovement((int)$m[1]);
    }

    // 7. Equipment & Machinery
    elseif ($path === '/equipment' && $method === 'GET') {
        (new EquipmentController())->listEquipment();
    } elseif ($path === '/equipment' && $method === 'POST') {
        (new EquipmentController())->createEquipment();
    } elseif (preg_match('#^/equipment/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new EquipmentController())->getEquipment($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new EquipmentController())->updateEquipment($id);
        elseif ($method === 'DELETE') (new EquipmentController())->deleteEquipment($id);
    } elseif (preg_match('#^/equipment/(\d+)/maintenance$#', $path, $m) && $method === 'POST') {
        (new EquipmentController())->addMaintenance((int)$m[1]);
    } elseif (preg_match('#^/equipment/(\d+)/usage-logs$#', $path, $m) && $method === 'POST') {
        (new EquipmentController())->addUsageLog((int)$m[1]);
    } elseif (preg_match('#^/equipment/(\d+)/usage$#', $path, $m) && $method === 'POST') {
        (new EquipmentController())->addUsageLog((int)$m[1]);
    }

    // 8. Labour & Employees
    elseif ($path === '/my/work' && $method === 'GET') {
        (new LabourController())->myWork();
    } elseif ($path === '/employees' && $method === 'GET') {
        (new LabourController())->listEmployees();
    } elseif ($path === '/employees' && $method === 'POST') {
        (new LabourController())->createEmployee();
    } elseif (preg_match('#^/employees/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new LabourController())->getEmployee($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new LabourController())->updateEmployee($id);
        elseif ($method === 'DELETE') (new LabourController())->deleteEmployee($id);
    } elseif (preg_match('#^/employees/(\d+)/attendance$#', $path, $m) && $method === 'POST') {
        (new LabourController())->addAttendance((int)$m[1]);
    } elseif (preg_match('#^/employees/(\d+)/tasks$#', $path, $m) && $method === 'POST') {
        (new LabourController())->addTask((int)$m[1]);
    } elseif ($path === '/employee-tasks' && $method === 'GET') {
        (new LabourController())->listTasks();
    } elseif ($path === '/labour/payroll' && $method === 'GET') {
        (new LabourController())->payroll();
    } elseif ($path === '/labour/payroll/post' && $method === 'POST') {
        (new LabourController())->postPayroll();
    } elseif (preg_match('#^/employee-tasks/(\d+)$#', $path, $m) && ($method === 'PUT' || $method === 'PATCH')) {
        (new LabourController())->updateTask((int)$m[1]);
    }

    // 9. Pest & Disease
    elseif ($path === '/pest-disease-reports/insights' && $method === 'GET') {
        (new PestDiseaseController())->insights();
    } elseif ($path === '/pest-knowledge' && $method === 'GET') {
        (new PestDiseaseController())->listKnowledge();
    } elseif ($path === '/pest-knowledge/advice' && $method === 'GET') {
        (new PestDiseaseController())->advice();
    } elseif ($path === '/pest-disease-reports' && $method === 'GET') {
        (new PestDiseaseController())->listReports();
    } elseif ($path === '/pest-disease-reports' && $method === 'POST') {
        (new PestDiseaseController())->createReport();
    } elseif (preg_match('#^/pest-disease-reports/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new PestDiseaseController())->getReport($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new PestDiseaseController())->updateReport($id);
        elseif ($method === 'DELETE') (new PestDiseaseController())->deleteReport($id);
    }

    // 10. Weather
    elseif ($path === '/weather/current' && $method === 'GET') {
        (new WeatherController())->getCurrent();
    } elseif ($path === '/weather/forecast' && $method === 'GET') {
        (new WeatherController())->getForecast();
    } elseif ($path === '/weather-logs' && $method === 'GET') {
        (new WeatherController())->listLogs();
    } elseif ($path === '/weather-logs' && $method === 'POST') {
        (new WeatherController())->createLog();
    } elseif (preg_match('#^/weather-logs/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'PUT' || $method === 'PATCH') (new WeatherController())->updateLog($id);
        elseif ($method === 'DELETE') (new WeatherController())->deleteLog($id);
    }

    // 11. Harvests
    elseif ($path === '/harvests' && $method === 'GET') {
        (new HarvestController())->listHarvests();
    } elseif ($path === '/harvests' && $method === 'POST') {
        (new HarvestController())->createHarvest();
    } elseif (preg_match('#^/harvests/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new HarvestController())->getHarvest($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new HarvestController())->updateHarvest($id);
        elseif ($method === 'DELETE') (new HarvestController())->deleteHarvest($id);
    }

    // 12. Market & Sales
    elseif ($path === '/customers' && $method === 'GET') {
        (new SalesController())->listCustomers();
    } elseif ($path === '/customers' && $method === 'POST') {
        (new SalesController())->createCustomer();
    } elseif (preg_match('#^/customers/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new SalesController())->getCustomer($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new SalesController())->updateCustomer($id);
        elseif ($method === 'DELETE') (new SalesController())->deleteCustomer($id);
    } elseif ($path === '/sales-orders' && $method === 'GET') {
        (new SalesController())->listOrders();
    } elseif ($path === '/sales-orders' && $method === 'POST') {
        (new SalesController())->createOrder();
    } elseif (preg_match('#^/sales-orders/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new SalesController())->getOrder($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new SalesController())->updateOrder($id);
        elseif ($method === 'DELETE') (new SalesController())->deleteOrder($id);
    }

    // 13. Finance
    elseif ($path === '/finance/transactions' && $method === 'GET') {
        (new FinanceController())->listTransactions();
    } elseif ($path === '/finance/transactions' && $method === 'POST') {
        (new FinanceController())->createTransaction();
    } elseif (preg_match('#^/finance/transactions/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new FinanceController())->getTransaction($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new FinanceController())->updateTransaction($id);
        elseif ($method === 'DELETE') (new FinanceController())->deleteTransaction($id);
    } elseif ($path === '/finance/summary' && $method === 'GET') {
        (new FinanceController())->getSummary();
    }

    // 14. Suppliers & Procurement
    elseif ($path === '/suppliers' && $method === 'GET') {
        (new SupplierController())->listSuppliers();
    } elseif ($path === '/suppliers' && $method === 'POST') {
        (new SupplierController())->createSupplier();
    } elseif (preg_match('#^/suppliers/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new SupplierController())->getSupplier($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new SupplierController())->updateSupplier($id);
        elseif ($method === 'DELETE') (new SupplierController())->deleteSupplier($id);
    } elseif ($path === '/purchase-orders' && $method === 'GET') {
        (new SupplierController())->listPurchaseOrders();
    } elseif ($path === '/purchase-orders' && $method === 'POST') {
        (new SupplierController())->createPurchaseOrder();
    } elseif (preg_match('#^/purchase-orders/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new SupplierController())->getPurchaseOrder($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new SupplierController())->updatePurchaseOrder($id);
        elseif ($method === 'DELETE') (new SupplierController())->deletePurchaseOrder($id);
    }

    // 15. Storage & Post-Harvest
    elseif ($path === '/warehouses' && $method === 'GET') {
        (new WarehouseController())->listWarehouses();
    } elseif ($path === '/warehouses' && $method === 'POST') {
        (new WarehouseController())->createWarehouse();
    } elseif (preg_match('#^/warehouses/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new WarehouseController())->getWarehouse($id);
        elseif ($method === 'PUT' || $method === 'PATCH') (new WarehouseController())->updateWarehouse($id);
        elseif ($method === 'DELETE') (new WarehouseController())->deleteWarehouse($id);
    } elseif (preg_match('#^/warehouses/(\d+)/stock$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'GET') (new WarehouseController())->listStock($id);
        elseif ($method === 'POST') (new WarehouseController())->addStock($id);
    } elseif (preg_match('#^/warehouse-stock/(\d+)$#', $path, $m)) {
        $id = (int)$m[1];
        if ($method === 'PUT' || $method === 'PATCH') (new WarehouseController())->updateStock($id);
        elseif ($method === 'DELETE') (new WarehouseController())->deleteStock($id);
    }

    // 18. Dashboard
    elseif ($path === '/dashboard' && $method === 'GET') {
        (new DashboardController())->getDashboard();
    }

    // 19. Notifications
    elseif ($path === '/notifications' && $method === 'GET') {
        (new NotificationController())->listNotifications();
    } elseif (preg_match('#^/notifications/(\d+)/read$#', $path, $m) && ($method === 'PUT' || $method === 'PATCH' || $method === 'POST')) {
        (new NotificationController())->markAsRead((int)$m[1]);
    } elseif ($path === '/notifications/mark-all-read' && $method === 'POST') {
        (new NotificationController())->markAllAsRead();
    }

    // 20. Reports
    elseif (preg_match('#^/reports/([a-zA-Z0-9_\-]+)$#', $path, $m) && $method === 'GET') {
        (new ReportController())->generateReport($m[1]);
    }

    // 21. Security & Audit Logs
    elseif ($path === '/advisor' && $method === 'GET') {
        (new AdvisorController())->index();
    } elseif ($path === '/advisor/feedback' && $method === 'POST') {
        (new AdvisorController())->feedback();
    } elseif ($path === '/weather/outlook' && $method === 'GET') {
        (new WeatherController())->outlook();
    } elseif ($path === '/weather/now' && $method === 'GET') {
        (new WeatherController())->now();
    } elseif ($path === '/admin/backup' && $method === 'GET') {
        (new AuditController())->backup();
    } elseif ($path === '/audit-logs' && $method === 'GET') {
        (new AuditController())->listLogs();
    } elseif ($path === '/security/matrix' && $method === 'GET') {
        (new AuditController())->getSecurityMatrix();
    }

    // Fallback: 404 Not Found
    // 22. Spec-gap modules (invoices, loans, budgets, quotations, contracts, machinery, feed, planning ...)
    elseif ($path === '/whatif/baseline' && $method === 'GET') {
        (new WhatIfController())->baseline();
    } elseif ($path === '/vision/diagnose' && $method === 'POST') {
        (new VisionController())->diagnose();
    } elseif ($path === '/vision/photos' && $method === 'GET') {
        (new VisionController())->listForReport();
    } elseif (preg_match('#^/vision/photos/(\d+)/image$#', $path, $m) && $method === 'GET') {
        (new VisionController())->image((int)$m[1]);
    } elseif (preg_match('#^/vision/photos/(\d+)/link$#', $path, $m) && $method === 'POST') {
        (new VisionController())->link((int)$m[1]);
    } elseif ($path === '/vision/plan' && $method === 'POST') {
        (new VisionController())->plan();
    } elseif ($path === '/crop-history' && $method === 'GET') {
        (new CropCycleController())->crops();
    } elseif ($path === '/crop-history/cycles' && $method === 'GET') {
        (new CropCycleController())->cycles();
    } elseif ($path === '/crop-history/analyse' && $method === 'POST') {
        (new CropCycleController())->analyse();
    } elseif ($path === '/crop-history/analyses' && $method === 'GET') {
        (new CropCycleController())->analyses();
    } elseif (preg_match('#^/crop-history/analyses/(\d+)$#', $path, $m) && $method === 'GET') {
        (new CropCycleController())->analysis((int)$m[1]);
    } elseif (preg_match('#^/crop-activities/(\d+)$#', $path, $m) && ($method === 'PUT' || $method === 'PATCH')) {
        (new CropController())->updateActivity((int)$m[1]);
    } elseif ($path === '/options' && $method === 'GET') {
        (new OptionsController())->index();
    } elseif (preg_match('#^/options/(\d+)$#', $path, $m) && ($method === 'PUT' || $method === 'PATCH')) {
        (new OptionsController())->update((int)$m[1]);
    } elseif (preg_match('#^/options/(\d+)$#', $path, $m) && $method === 'DELETE') {
        (new OptionsController())->delete((int)$m[1]);
    } elseif ($path === '/autopilot' && $method === 'GET') {
        (new AutopilotController())->status();
    } elseif ($path === '/autopilot/run' && $method === 'POST') {
        (new AutopilotController())->runNow();
    } elseif ($path === '/autopilot/tick' && $method === 'POST') {
        (new AutopilotController())->tick();
    } elseif ($path === '/autopilot/cron' && ($method === 'GET' || $method === 'POST')) {
        (new AutopilotController())->cron();
    } elseif ($path === '/autopilot/settings' && ($method === 'PUT' || $method === 'POST')) {
        (new AutopilotController())->updateSettings();
    } elseif (preg_match('#^/autopilot/events/(\d+)/undo$#', $path, $m) && $method === 'POST') {
        (new AutopilotController())->undo((int)$m[1]);
    } elseif ($path === '/actions/inbox' && $method === 'GET') {
        (new AutopilotController())->inbox();
    } elseif (preg_match('#^/actions/plans/(\d+)/(confirm|dismiss)$#', $path, $m) && $method === 'POST') {
        (new AutopilotController())->decidePlan((int)$m[1], $m[2]);
    } elseif (preg_match('#^/actions/(\d+)/(confirm|dismiss)$#', $path, $m) && $method === 'POST') {
        (new AutopilotController())->decide((int)$m[1], $m[2]);
    } elseif (preg_match('#^/farms/(\d+)/map$#', $path, $m) && $method === 'GET') {
        (new FarmController())->farmMap((int)$m[1]);
    } elseif ($path === '/audit-logs/verify' && $method === 'GET') {
        (new AuditController())->verify();
    } elseif ($path === '/assistant/chat' && $method === 'POST') {
        (new AssistantController())->chat();
    } elseif ($path === '/assistant/briefing' && $method === 'GET') {
        (new AssistantController())->briefing();
    } elseif (preg_match('#^/assistant/actions/(\d+)/confirm$#', $path, $m) && $method === 'POST') {
        (new AssistantController())->confirmAction((int)$m[1]);
    } elseif (preg_match('#^/assistant/actions/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
        (new AssistantController())->cancelAction((int)$m[1]);
    } elseif ($path === '/assistant/settings' && $method === 'GET') {
        (new AssistantController())->settings();
    } elseif ($path === '/assistant/settings' && ($method === 'PUT' || $method === 'POST')) {
        (new AssistantController())->updateSettings();
    } elseif ($path === '/assistant/conversations' && $method === 'GET') {
        (new AssistantController())->conversations();
    } elseif (preg_match('#^/assistant/conversations/(\d+)$#', $path, $m) && $method === 'GET') {
        (new AssistantController())->conversation((int)$m[1]);
    } elseif (preg_match('#^/assistant/conversations/(\d+)$#', $path, $m) && $method === 'DELETE') {
        (new AssistantController())->deleteConversation((int)$m[1]);
    } elseif ($path === '/calendar' && $method === 'GET') {
        (new ExtraController())->calendar();
    } elseif ($path === '/mortality-analysis' && $method === 'GET') {
        (new InsightController())->mortality();
    } elseif ($path === '/yield-comparison' && $method === 'GET') {
        (new InsightController())->yieldComparison();
    } elseif ($path === '/revenue-forecast' && $method === 'GET') {
        (new InsightController())->revenueForecast();
    } elseif ($path === '/crop-selection' && $method === 'GET') {
        (new InsightController())->cropSelection();
    } elseif ($path === '/labour-performance' && $method === 'GET') {
        (new ExtraController())->labourPerformance();
    } elseif ($path === '/supplier-performance' && $method === 'GET') {
        (new ExtraController())->supplierPerformance();
    } elseif ($path === '/inventory-valuation' && $method === 'GET') {
        (new ExtraController())->inventoryValuation();
    } elseif (preg_match('#^/inventory-valuation/(\d+)$#', $path, $m) && ($method === 'PUT' || $method === 'POST')) {
        (new ExtraController())->setItemCost((int)$m[1]);
    } elseif (preg_match('#^/([a-z\-]+)(?:/(\d+))?(?:/([a-z]+))?$#', $path, $m) && ExtraController::handles($m[1])) {
        (new ExtraController())->dispatch($m[1], (isset($m[2]) && $m[2] !== '') ? (int)$m[2] : null, (isset($m[3]) && $m[3] !== '') ? $m[3] : null, $method);
    }

    else {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'error' => [
                'code' => 'ENDPOINT_NOT_FOUND',
                'message' => "Endpoint '{$method} {$path}' does not exist on this server."
            ]
        ]);
    }

} catch (Throwable $e) {
    error_log('FFMS route error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    header('Content-Type: application/json');
    if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
        // Integrity violation (bad foreign key, duplicate key) is a client error, not a crash. Say which kind it was.
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        $detail = (string)($e->errorInfo[2] ?? '');
        if ($driverCode === 1062) {
            $key = preg_match("/for key '([^']+)'/", $detail, $km) ? preg_replace('/^(uq|uniq|unique|ux|idx)_/i', '', preg_replace('/^.*\./', '', $km[1])) : '';
            $message = 'That already exists: another record has the same value' . ($key !== '' ? ' (' . str_replace('_', ' ', $key) . ')' : '') . '. Change it or open the existing record.';
        } elseif ($driverCode === 1451) {
            $message = 'This record is still used by other records (for example orders, invoices or logs), so it cannot be deleted. Remove or reassign those first.';
        } elseif ($driverCode === 1452) {
            $message = 'One of the selected items no longer exists or belongs to a different farm. Reload the page and choose again.';
        } else {
            $message = 'The request refers to a record that does not exist, or duplicates an existing one.';
        }
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => [
                'code' => 'INVALID_REFERENCE',
                'message' => $message
            ]
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => [
                'code' => 'INTERNAL_SERVER_ERROR',
                'message' => APP_DEBUG ? $e->getMessage() : 'An internal error occurred.'
            ]
        ]);
    }
}

ob_end_flush();
?>
