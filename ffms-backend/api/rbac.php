<?php
/**
 * FFMS Role-Based Access Control — the single source of truth.
 *
 * Every API endpoint calls Middleware::authorize('<resource>', '<action>'), which looks the
 * answer up here. The frontend reads the very same matrix from GET /auth/permissions to decide
 * which menu items, pages and buttons to show — so the two can never drift apart.
 *
 * Roles
 *   admin       system administrator: all farms, user management, audit trail
 *   farm_owner  owns farms: everything on their own farms, incl. money and staff assignment
 *   manager     runs day-to-day operations on assigned farms (no finance, no user admin)
 *   agronomist  crop / livestock / pest / weather specialist on assigned farms (no money, no labour)
 *   worker      field staff: reads what they need, logs stock, attendance, equipment use, own tasks
 *   accountant  finance, sales, procurement and reporting on assigned farms (read-only on operations)
 *
 * Data isolation (which FARMS a user may touch) is handled separately by Scope (scope.php).
 * This file only answers "may this ROLE perform this ACTION on this RESOURCE at all?".
 */

class RBAC {
    const ROLES = ['admin', 'farm_owner', 'manager', 'agronomist', 'worker', 'accountant'];

    /** Human labels used in the UI. */
    const ROLE_LABELS = [
        'admin'      => 'Administrator',
        'farm_owner' => 'Farm Owner',
        'manager'    => 'Farm Manager',
        'agronomist' => 'Agronomist',
        'worker'     => 'Farm Worker',
        'accountant' => 'Accountant',
    ];

    /** '*' = any authenticated user. */
    private const ANY = ['*'];
    private const X   = ['admin'];
    private const OX  = ['admin', 'farm_owner'];
    private const OMX = ['admin', 'farm_owner', 'manager'];
    private const OMAX = ['admin', 'farm_owner', 'manager', 'agronomist'];
    private const OMWX = ['admin', 'farm_owner', 'manager', 'worker'];
    private const OCX = ['admin', 'farm_owner', 'accountant'];
    private const OMCX = ['admin', 'farm_owner', 'manager', 'accountant'];
    private const OMAWX = ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'];      // field-side staff, no finance
    private const OMWCX = ['admin', 'farm_owner', 'manager', 'worker', 'accountant'];      // everyone except the agronomist

    /**
     * resource => action => allowed roles.
     * Actions used by the UI to draw buttons: list/get (view), create, update, delete.
     * Other actions (summary, stock_movement, ...) are endpoint-specific.
     */
    public static function matrix(): array {
        return [
            // ── Administration ───────────────────────────────────────────────
            'users'            => ['list' => self::X, 'get' => self::X, 'create' => self::X, 'update' => self::X, 'delete' => self::X],
            'account_requests' => ['list' => self::X, 'approve' => self::X, 'reject' => self::X],
            'audit_logs'       => ['list' => self::X],
            'security_matrix'  => ['view' => self::ANY],
            'auth'             => ['view_profile' => self::ANY],
            'farm_members'     => ['list' => self::OMX, 'create' => self::OX, 'delete' => self::OX],
            'backup'           => ['download' => self::X],

            // ── Farm & field ────────────────────────────────────────────────
            'farms'  => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OX, 'update' => self::OMX, 'delete' => self::OX],
            'fields' => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OX],

            // ── Production ──────────────────────────────────────────────────
            'crops'           => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'crop_activities' => ['list' => self::ANY, 'create' => self::OMAX],
            'predictions'     => ['get' => self::ANY],
            'harvests'        => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'irrigation_systems'   => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'irrigation_schedules' => ['list' => self::ANY, 'create' => self::OMAX, 'delete' => self::OMX],
            'animals'              => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            // Vaccination history: everyone on the farm can read it; field staff who treat animals record and correct it; only owners remove a record
            'animal_vaccinations'  => ['list' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'animal_weights'       => ['create' => self::OMAX],
            'animal_breeding'      => ['create' => self::OMAX],
            'pest_disease_reports' => ['list' => self::ANY, 'get' => self::ANY, 'insights' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'pest_knowledge'       => ['list' => self::ANY, 'advice' => self::ANY],
            'weather'              => ['view' => self::ANY, 'history' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],

            // ── Resources ───────────────────────────────────────────────────
            'inventory'  => ['list' => self::ANY, 'low_stock' => self::ANY, 'get' => self::ANY, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OX, 'stock_movement' => self::OMWX],
            'equipment'  => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OX],
            'equipment_maintenance' => ['create' => self::OMX],
            'equipment_usage_logs'  => ['create' => self::OMWX],
            'warehouses'      => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OX],
            'warehouse_stock' => ['list' => self::ANY, 'create' => self::OMWX, 'update' => self::OMX, 'delete' => self::OX],

            // ── Labour: pay rates are sensitive, so workers never see the roster ──
            'employees'           => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OX],
            'employee_attendance' => ['create' => self::OMWX],
            'employee_tasks'      => ['list' => self::OMX, 'create' => self::OMX, 'update' => self::OMWX],
            'payroll'             => ['view' => self::OMCX, 'post' => self::OCX],
            'my_work'             => ['list' => self::ANY],

            // ── Business ────────────────────────────────────────────────────
            'customers'       => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMCX, 'update' => self::OMCX, 'delete' => self::OX],
            'sales_orders'    => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMCX, 'update' => self::OCX, 'delete' => self::OX],
            'suppliers'       => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMCX, 'update' => self::OMCX, 'delete' => self::OX],
            'purchase_orders' => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMCX, 'update' => self::OCX, 'delete' => self::OX],
            'finance_transactions' => ['list' => self::OCX, 'get' => self::OCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX, 'summary' => self::OCX],

            // ── Money: never shown to managers, agronomists or workers ──────────
            'invoices'         => ['list' => self::OCX, 'get' => self::OCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX],
            'invoice_payments' => ['list' => self::OCX, 'create' => self::OCX, 'delete' => self::OX],
            'loans'            => ['list' => self::OCX, 'get' => self::OCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX],
            'loan_repayments'  => ['list' => self::OCX, 'create' => self::OCX, 'delete' => self::OX],
            'budgets'          => ['list' => self::OCX, 'get' => self::OCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX],
            'inventory_costs'  => ['list' => self::OCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX],
            'equipment_assets' => ['list' => self::OCX, 'get' => self::OCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX],
            // Quotations: the manager may ask for and record them, only owner/accountant accept (procurement approval)
            'quotations'       => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMCX, 'update' => self::OCX, 'delete' => self::OX],
            'supplier_performance' => ['view' => self::OMCX],

            // ── Contracts, markets, dispatch ────────────────────────────────
            'contracts'           => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OCX, 'update' => self::OCX, 'delete' => self::OX],
            'market_destinations' => ['list' => self::OMCX, 'get' => self::OMCX, 'create' => self::OMCX, 'update' => self::OMCX, 'delete' => self::OX],
            'market_prices'       => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMCX, 'update' => self::OMCX, 'delete' => self::OX],
            'dispatches'          => ['list' => self::OMWCX, 'get' => self::OMWCX, 'create' => self::OMWX, 'update' => self::OMWX, 'delete' => self::OX],

            // ── Machinery ───────────────────────────────────────────────────
            'equipment_allocations' => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OMX],
            'equipment_faults'      => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::ANY, 'update' => self::OMX, 'delete' => self::OX],
            'pump_readings'         => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMX, 'delete' => self::OX],

            // ── Livestock ───────────────────────────────────────────────────
            'feed_logs'            => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMX, 'delete' => self::OX],
            'livestock_production' => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMX, 'delete' => self::OX],

            // ── Labour reviews: performance is a management matter ──────────
            'employee_reviews'   => ['list' => self::OMX, 'get' => self::OMX, 'create' => self::OMX, 'update' => self::OMX, 'delete' => self::OX],
            'labour_performance' => ['view' => self::OMX],

            // ── Land, harvest and planning ──────────────────────────────────
            'land_use_plans'      => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'postharvest_records' => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMAX, 'delete' => self::OX],
            'reminders'           => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAWX, 'delete' => self::OMX],
            'soil_tests'          => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'crop_measurements'   => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMAX, 'delete' => self::OX],
            'calendar'            => ['view' => self::ANY],

            // ── Agronomy, animal health, harvest planning, quality ──────────
            'seed_lots'             => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'seedling_batches'      => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMAWX, 'delete' => self::OX],
            'animal_events'         => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMX, 'delete' => self::OX],
            'animal_treatments'     => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'scouting_observations' => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMAX, 'delete' => self::OX],
            'harvest_plans'         => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAX, 'update' => self::OMAX, 'delete' => self::OX],
            'quality_checks'        => ['list' => self::ANY, 'get' => self::ANY, 'create' => self::OMAWX, 'update' => self::OMAX, 'delete' => self::OX],
            'mortality_analysis'    => ['view' => self::OMAX],
            'yield_comparison'      => ['view' => self::OMAX],
            'crop_selection'        => ['view' => self::OMAX],
            // Expected harvest is for everyone who plans the season; the revenue figures inside are removed for non-finance roles
            'revenue_forecast'      => ['view' => ['admin', 'farm_owner', 'manager', 'agronomist', 'accountant']],

            // ── Delivery of alerts (email / SMS) ────────────────────────────
            'message_outbox'      => ['list' => self::X],
            'my_preferences'      => ['view' => self::ANY, 'update' => self::ANY],

            // ── Cross-cutting ───────────────────────────────────────────────
            'dashboard'     => ['view' => self::ANY],
            'advisor'       => ['view' => self::ANY, 'feedback' => self::ANY],
            // The AI assistant: anyone signed in may ask; what it can see is limited by the tools their role allows
            'assistant'     => ['view' => self::ANY, 'chat' => self::ANY, 'settings' => self::X],
            // Photo diagnosis: those who can raise a pest report may send a photo; anyone with access to the farm may look at its photos
            'photos'        => ['analyze' => self::OMAX, 'view' => self::ANY],
            // What-if scenarios work on the farm's income and costs, so they follow the finance roles
            'whatif'        => ['view' => self::OCX],
            'notifications' => ['list' => self::ANY, 'mark_read' => self::ANY, 'mark_all_read' => self::ANY],
            // The Autopilot: everyone sees what it did on their farms; owners and managers may run it; only administrators change its switches
            'autopilot'        => ['view' => self::ANY, 'run' => self::OMX, 'settings' => self::X],
            // Work the system prepared for people to confirm. Who may confirm a step is decided per step by the step's own
            // resource (a purchase order needs purchase_orders:create, a reminder needs reminders:create ...)
            'prepared_actions' => ['list' => self::ANY, 'decide' => self::ANY],
            // The living farm map: anyone with access to the farm
            'farm_map'         => ['view' => self::ANY],
            // Dropdown lists people add to by choosing "Other": everyone reads them (every form needs them) ...
            'dropdown_options' => ['list' => self::ANY],
            // Crop history: everyone on the farm can compare its crop cycles; field management runs the AI analysis (costs only for finance roles)
            'crop_history'     => ['view' => self::ANY, 'analyse' => self::OMAX],
            // ... and only an administrator tidies them up (Dropdown lists page: fix a spelling, remove an unused option)
            'option_lists'     => ['view' => self::X, 'update' => self::X, 'delete' => self::X],
            'reports'       => ['generate' => ['admin', 'farm_owner', 'manager', 'agronomist', 'accountant']],

            // ── Developer / presentation mode ────────────────────────────────
            // Lets Sprout answer technical questions about the system's own source code.
            // Restricted to administrators and farm owners (not field staff).
            'codebase'      => ['search' => self::OX],
        ];
    }

    /** Which report types each role may generate (checked on top of reports:generate). */
    public static function reportTypes(): array {
        return [
            'crop-production' => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'livestock'       => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'financial'       => ['admin', 'farm_owner', 'accountant'],
            'inventory'       => ['admin', 'farm_owner', 'manager', 'accountant'],
            'labour'          => ['admin', 'farm_owner', 'manager'],
            'equipment'       => ['admin', 'farm_owner', 'manager'],
            'sales'           => ['admin', 'farm_owner', 'manager', 'accountant'],
            'irrigation'      => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'pest-disease'    => ['admin', 'farm_owner', 'manager', 'agronomist'],
            'profitability'   => ['admin', 'farm_owner', 'accountant'],
            'farm-performance' => ['admin', 'farm_owner', 'manager', 'accountant'],
        ];
    }

    public static function allows(string $role, string $resource, string $action): bool {
        $m = self::matrix();
        if (!isset($m[$resource][$action])) {
            return false; // unknown resource/action: deny by default
        }
        $roles = $m[$resource][$action];
        return $roles === ['*'] || in_array($role, $roles, true);
    }

    public static function rolesFor(string $resource, string $action): array {
        $m = self::matrix();
        return $m[$resource][$action] ?? [];
    }

    public static function canReport(string $role, string $type): bool {
        $t = self::reportTypes();
        return isset($t[$type]) && in_array($role, $t[$type], true);
    }

    /**
     * The view of the matrix one role needs to drive the UI:
     *   resource => { view, create, update, delete, <other actions...> => bool }
     */
    public static function forRole(string $role): array {
        $out = [];
        foreach (self::matrix() as $resource => $actions) {
            $row = [];
            foreach ($actions as $action => $roles) {
                $row[$action] = ($roles === ['*'] || in_array($role, $roles, true));
            }
            $row['view'] = !empty($row['list']) || !empty($row['view']) || !empty($row['get']) || !empty($row['generate']);
            $out[$resource] = $row;
        }
        $out['_reports'] = [];
        foreach (self::reportTypes() as $type => $roles) {
            $out['_reports'][$type] = in_array($role, $roles, true);
        }
        return $out;
    }
}
