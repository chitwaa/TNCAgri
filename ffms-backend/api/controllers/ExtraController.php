<?php
/**
 * FFMS Extra modules — one engine for the farm-scoped record types added in migration v7
 * (invoices, loans, budgets, quotations, contracts, machinery, feed, reviews, planning ...).
 *
 * Every request goes through the same gates, so no module can forget one:
 *   1. Middleware::authorize(resource, action)  -> the RBAC matrix (rbac.php)
 *   2. farm scope                               -> list queries are narrowed to the user's farms,
 *                                                  single records answer 404 when on another farm
 *   3. reference check                          -> a record can only point at records of its own farm
 *   4. field-level validation from the registry below
 *   5. audit log entry for every create / update / delete
 * Computed values (balances, depreciation, budget usage ...) are derived in SQL or in a decorate step,
 * so a role that may not list a resource never receives its numbers.
 */

require_once __DIR__ . '/BaseController.php';

class ExtraController extends BaseController {

    /**
     * slug => module definition.
     *   fields    name => 'int' | 'dec' | 'date' | 'text' | 'str:LEN' | 'enum:a|b|c' | 'list:KEY'   (append ? to allow null)
     *             list:KEY is a dropdown people can add to (OptionLists): "other" plus a name in {name}_other adds it
     *   depends   field => ['on' => other field, 'in' | 'not_in' => [values], 'label' => ..., 'when' => ..., 'required' => bool]
     *             the field only applies while the other field has one of those values (see applyDepends)
     *   parent    [column, scope entity]  the farm is taken from this record, not from the request
     *   refs      column => scope entity  must belong to the same farm
     *   ranges    column => [min, max]
     *   worker_col / worker_fields  what a worker may see / change
     */
    public static function registry(): array {
        return [
            'invoices' => [
                'table' => 'invoices', 'resource' => 'invoices', 'audit' => 'INVOICE',
                'fields' => ['customer_id' => 'int?', 'sales_order_id' => 'int?', 'invoice_number' => 'str:40?', 'issue_date' => 'date', 'due_date' => 'date?',
                             'amount' => 'dec', 'status' => 'enum:draft|sent|partial|paid|void', 'notes' => 'str:255?'],
                'required' => ['issue_date', 'amount'],
                'refs' => ['customer_id' => 'customer', 'sales_order_id' => 'order'],
                'select' => "t.*, c.name AS customer_name,
                    COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = t.id), 0) AS paid,
                    t.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = t.id), 0) AS balance,
                    CASE WHEN t.status IN ('void','draft') THEN t.status
                         WHEN t.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = t.id), 0) <= 0.005 THEN 'paid'
                         WHEN t.due_date IS NOT NULL AND t.due_date < CURDATE() THEN 'overdue'
                         WHEN COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = t.id), 0) > 0 THEN 'partial'
                         ELSE t.status END AS display_status",
                'joins' => 'LEFT JOIN customers c ON c.id = t.customer_id',
                'search' => ['t.invoice_number', 'c.name', 't.notes'], 'filters' => ['status', 'customer_id'], 'date_col' => 't.issue_date',
                'order' => 't.issue_date DESC, t.id DESC', 'before_create' => 'beforeInvoice', 'after_delete' => 'afterInvoiceDelete',
            ],
            'invoice-payments' => [
                'table' => 'invoice_payments', 'resource' => 'invoice_payments', 'audit' => 'INVOICE_PAYMENT',
                'fields' => ['invoice_id' => 'int', 'amount' => 'dec', 'paid_date' => 'date', 'method' => 'list:payment_method', 'reference' => 'str:80?'],
                'required' => ['invoice_id', 'amount', 'paid_date'], 'parent' => ['invoice_id', 'invoice'],
                'select' => 't.*, i.invoice_number', 'joins' => 'JOIN invoices i ON i.id = t.invoice_id',
                'filters' => ['invoice_id'], 'date_col' => 't.paid_date', 'order' => 't.paid_date DESC, t.id DESC',
                'before_create' => 'beforePayment', 'after_create' => 'afterPayment', 'before_delete' => 'rememberInvoice', 'after_delete' => 'afterPayment',
            ],
            'loans' => [
                'table' => 'loans', 'resource' => 'loans', 'audit' => 'LOAN',
                'fields' => ['lender' => 'str:150', 'purpose' => 'str:255?', 'principal' => 'dec', 'interest_rate_pct' => 'dec', 'term_months' => 'int', 'start_date' => 'date',
                             'status' => 'enum:active|paid_off|defaulted'],
                'required' => ['lender', 'principal', 'start_date'], 'ranges' => ['interest_rate_pct' => [0, 200], 'term_months' => [1, 600]],
                'select' => "t.*, ROUND(t.principal * t.interest_rate_pct / 100 * t.term_months / 12, 2) AS interest_total,
                    ROUND(t.principal + t.principal * t.interest_rate_pct / 100 * t.term_months / 12, 2) AS total_due,
                    COALESCE((SELECT SUM(r.amount) FROM loan_repayments r WHERE r.loan_id = t.id), 0) AS repaid,
                    ROUND(t.principal + t.principal * t.interest_rate_pct / 100 * t.term_months / 12
                          - COALESCE((SELECT SUM(r.amount) FROM loan_repayments r WHERE r.loan_id = t.id), 0), 2) AS outstanding,
                    DATE_ADD(t.start_date, INTERVAL t.term_months MONTH) AS end_date",
                'search' => ['t.lender', 't.purpose'], 'filters' => ['status'], 'order' => 't.start_date DESC, t.id DESC', 'after_delete' => 'afterLoanDelete',
            ],
            'loan-repayments' => [
                'table' => 'loan_repayments', 'resource' => 'loan_repayments', 'audit' => 'LOAN_REPAYMENT',
                'fields' => ['loan_id' => 'int', 'amount' => 'dec', 'paid_date' => 'date', 'notes' => 'str:255?'],
                'required' => ['loan_id', 'amount', 'paid_date'], 'parent' => ['loan_id', 'loan'],
                'select' => 't.*, l.lender', 'joins' => 'JOIN loans l ON l.id = t.loan_id',
                'filters' => ['loan_id'], 'date_col' => 't.paid_date', 'order' => 't.paid_date DESC, t.id DESC',
                'after_create' => 'afterRepayment',
            ],
            'budgets' => [
                'table' => 'budgets', 'resource' => 'budgets', 'audit' => 'BUDGET',
                'fields' => ['name' => 'str:150', 'category' => 'str:100?', 'type' => 'enum:expense|income', 'period_start' => 'date', 'period_end' => 'date', 'amount' => 'dec', 'notes' => 'str:255?'],
                'required' => ['name', 'period_start', 'period_end', 'amount'],
                'select' => "t.*, (SELECT COALESCE(SUM(f.amount), 0) FROM finance_transactions f
                                   WHERE f.farm_id = t.farm_id AND f.type = t.type AND f.date BETWEEN t.period_start AND t.period_end
                                     AND (t.category IS NULL OR t.category = '' OR f.category = t.category OR f.cost_type = t.category)) AS actual",
                'search' => ['t.name', 't.category'], 'filters' => ['type'], 'order' => 't.period_start DESC, t.id DESC', 'decorate' => 'decorateBudget',
            ],
            'quotations' => [
                'table' => 'quotations', 'resource' => 'quotations', 'audit' => 'QUOTATION',
                'fields' => ['supplier_id' => 'int', 'item_description' => 'str:255', 'quantity' => 'dec', 'unit_price' => 'dec', 'valid_until' => 'date?',
                             'status' => 'enum:requested|received|accepted|rejected', 'notes' => 'str:255?'],
                'required' => ['supplier_id', 'item_description'], 'refs' => ['supplier_id' => 'supplier'],
                'select' => 't.*, s.name AS supplier_name, ROUND(t.quantity * t.unit_price, 2) AS total',
                'joins' => 'JOIN suppliers s ON s.id = t.supplier_id',
                'search' => ['t.item_description', 's.name'], 'filters' => ['status', 'supplier_id'], 'order' => 't.id DESC',
                'before_create' => 'beforeQuotation', // status changes go through /accept and /reject, which need the approval permission
            ],
            'market-destinations' => [
                'table' => 'market_destinations', 'resource' => 'market_destinations', 'audit' => 'MARKET_DEST',
                'fields' => ['name' => 'str:150', 'type' => 'list:market_type', 'location' => 'str:255?', 'distance_km' => 'dec?',
                             'transport_cost_per_kg' => 'dec?', 'notes' => 'str:255?'],
                'required' => ['name'], 'search' => ['t.name', 't.location'], 'filters' => ['type'], 'order' => 't.name ASC',
            ],
            'market-prices' => [
                'table' => 'market_prices', 'resource' => 'market_prices', 'audit' => 'MARKET_PRICE',
                'fields' => ['crop_name' => 'str:100', 'destination_id' => 'int?', 'price_per_kg' => 'dec', 'price_date' => 'date', 'source' => 'str:100?'],
                'required' => ['crop_name', 'price_per_kg', 'price_date'], 'refs' => ['destination_id' => 'destination'],
                'select' => 't.*, d.name AS destination_name', 'joins' => 'LEFT JOIN market_destinations d ON d.id = t.destination_id',
                'search' => ['t.crop_name', 'd.name'], 'filters' => ['crop_name'], 'date_col' => 't.price_date', 'order' => 't.price_date DESC, t.id DESC',
            ],
            'contracts' => [
                'table' => 'contracts', 'resource' => 'contracts', 'audit' => 'CONTRACT',
                'fields' => ['contract_type' => 'enum:buyer|supplier|contract_farming', 'title' => 'str:150', 'customer_id' => 'int?', 'supplier_id' => 'int?', 'crop_name' => 'str:100?',
                             'quantity_kg' => 'dec?', 'price_per_kg' => 'dec?', 'start_date' => 'date', 'end_date' => 'date?', 'terms' => 'text?',
                             'status' => 'enum:draft|active|completed|cancelled'],
                'required' => ['title', 'start_date'], 'refs' => ['customer_id' => 'customer', 'supplier_id' => 'supplier'],
                'select' => "t.*, c.name AS customer_name, s.name AS supplier_name,
                    COALESCE((SELECT SUM(d.quantity_kg) FROM dispatches d WHERE d.contract_id = t.id AND d.status IN ('in_transit','delivered')), 0) AS delivered_kg",
                'joins' => 'LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN suppliers s ON s.id = t.supplier_id',
                'search' => ['t.title', 't.crop_name', 'c.name', 's.name'], 'filters' => ['status', 'contract_type'], 'order' => 't.start_date DESC, t.id DESC',
                'decorate' => 'decorateContract',
                'depends' => ['customer_id' => ['on' => 'contract_type', 'in' => ['buyer', 'contract_farming'], 'label' => 'customer', 'when' => 'buyer and contract-farming agreements'],
                              'supplier_id' => ['on' => 'contract_type', 'in' => ['supplier'], 'label' => 'supplier', 'when' => 'supplier agreements']],
            ],
            'dispatches' => [
                'table' => 'dispatches', 'resource' => 'dispatches', 'audit' => 'DISPATCH',
                'fields' => ['customer_id' => 'int?', 'contract_id' => 'int?', 'warehouse_id' => 'int?', 'destination_id' => 'int?', 'crop_name' => 'str:100?', 'quantity_kg' => 'dec',
                             'dispatch_date' => 'date', 'vehicle' => 'str:80?', 'driver' => 'str:100?', 'status' => 'enum:pending|in_transit|delivered|returned', 'notes' => 'str:255?'],
                'required' => ['quantity_kg', 'dispatch_date'],
                'refs' => ['customer_id' => 'customer', 'contract_id' => 'contract', 'warehouse_id' => 'warehouse', 'destination_id' => 'destination'],
                'select' => 't.*, c.name AS customer_name, w.name AS warehouse_name, d.name AS destination_name',
                'joins' => 'LEFT JOIN customers c ON c.id = t.customer_id LEFT JOIN warehouses w ON w.id = t.warehouse_id LEFT JOIN market_destinations d ON d.id = t.destination_id',
                'search' => ['t.crop_name', 'c.name', 't.vehicle', 't.driver'], 'filters' => ['status'], 'date_col' => 't.dispatch_date', 'order' => 't.dispatch_date DESC, t.id DESC',
            ],
            'equipment-assets' => [
                'table' => 'equipment_assets', 'resource' => 'equipment_assets', 'audit' => 'EQUIPMENT_ASSET', 'unique' => 'equipment_id',
                'fields' => ['equipment_id' => 'int', 'purchase_cost' => 'dec', 'salvage_value' => 'dec', 'useful_life_years' => 'dec'],
                'required' => ['equipment_id', 'purchase_cost'], 'parent' => ['equipment_id', 'equipment'], 'ranges' => ['useful_life_years' => [0.5, 100]],
                'select' => 't.*, e.name AS equipment_name, e.type AS equipment_type, e.purchase_date', 'joins' => 'JOIN equipment e ON e.id = t.equipment_id',
                'search' => ['e.name', 'e.type'], 'order' => 'e.name ASC', 'decorate' => 'decorateAsset',
            ],
            'equipment-allocations' => [
                'table' => 'equipment_allocations', 'resource' => 'equipment_allocations', 'audit' => 'EQUIPMENT_ALLOC',
                'fields' => ['equipment_id' => 'int', 'field_id' => 'int?', 'employee_id' => 'int?', 'from_date' => 'date', 'to_date' => 'date?', 'purpose' => 'str:255?'],
                'required' => ['equipment_id', 'from_date'], 'parent' => ['equipment_id', 'equipment'], 'refs' => ['field_id' => 'field', 'employee_id' => 'employee'],
                'select' => 't.*, e.name AS equipment_name, f.name AS field_name, emp.name AS employee_name',
                'joins' => 'JOIN equipment e ON e.id = t.equipment_id LEFT JOIN fields f ON f.id = t.field_id LEFT JOIN employees emp ON emp.id = t.employee_id',
                'search' => ['e.name', 'f.name', 'emp.name', 't.purpose'], 'filters' => ['equipment_id'], 'order' => 't.from_date DESC, t.id DESC',
                'worker_col' => 't.employee_id',
            ],
            'equipment-faults' => [
                'table' => 'equipment_faults', 'resource' => 'equipment_faults', 'audit' => 'EQUIPMENT_FAULT',
                'fields' => ['equipment_id' => 'int', 'reported_date' => 'date', 'severity' => 'enum:low|medium|high', 'description' => 'str:255', 'status' => 'enum:open|resolved', 'resolved_date' => 'date?'],
                'required' => ['equipment_id', 'description'], 'parent' => ['equipment_id', 'equipment'],
                'select' => 't.*, e.name AS equipment_name, u.name AS reported_by_name',
                'joins' => 'JOIN equipment e ON e.id = t.equipment_id LEFT JOIN users u ON u.id = t.reported_by',
                'search' => ['e.name', 't.description'], 'filters' => ['status', 'severity', 'equipment_id'], 'order' => "t.status ASC, t.reported_date DESC, t.id DESC",
                'defaults' => ['reported_date' => 'today'], 'before_create' => 'beforeFault', 'after_create' => 'afterFault', 'before_update' => 'beforeFaultUpdate',
                'depends' => ['resolved_date' => ['on' => 'status', 'in' => ['resolved'], 'label' => 'resolved date', 'when' => 'a resolved fault']],
            ],
            'pump-readings' => [
                'table' => 'pump_readings', 'resource' => 'pump_readings', 'audit' => 'PUMP_READING',
                'fields' => ['equipment_id' => 'int', 'reading_date' => 'date', 'flow_lpm' => 'dec?', 'pressure_bar' => 'dec?', 'hours_run' => 'dec?', 'notes' => 'str:255?'],
                'required' => ['equipment_id', 'reading_date'], 'parent' => ['equipment_id', 'equipment'],
                'select' => 't.*, e.name AS equipment_name', 'joins' => 'JOIN equipment e ON e.id = t.equipment_id',
                'search' => ['e.name', 't.notes'], 'filters' => ['equipment_id'], 'date_col' => 't.reading_date', 'order' => 't.reading_date DESC, t.id DESC',
            ],
            'feed-logs' => [
                'table' => 'feed_logs', 'farm_from' => [['animal_id', 'animal']], 'resource' => 'feed_logs', 'audit' => 'FEED_LOG',
                'fields' => ['animal_id' => 'int?', 'species' => 'str:100?', 'feed_item_id' => 'int?', 'quantity' => 'dec', 'log_date' => 'date', 'notes' => 'str:255?'],
                'required' => ['quantity', 'log_date'], 'refs' => ['animal_id' => 'animal', 'feed_item_id' => 'item'],
                'select' => 't.*, a.tag_number, i.item_name AS feed_name, i.unit AS feed_unit',
                'joins' => 'LEFT JOIN animals a ON a.id = t.animal_id LEFT JOIN inventory_items i ON i.id = t.feed_item_id',
                'search' => ['a.tag_number', 't.species', 'i.item_name'], 'date_col' => 't.log_date', 'order' => 't.log_date DESC, t.id DESC', 'after_create' => 'afterFeed',
            ],
            'livestock-production' => [
                'table' => 'livestock_production', 'farm_from' => [['animal_id', 'animal']], 'resource' => 'livestock_production', 'audit' => 'LIVESTOCK_PRODUCTION',
                'fields' => ['animal_id' => 'int?', 'species' => 'str:100?', 'product' => 'list:livestock_product', 'quantity' => 'dec', 'unit' => 'str:20', 'log_date' => 'date', 'notes' => 'str:255?'],
                'required' => ['quantity', 'log_date'], 'refs' => ['animal_id' => 'animal'],
                'select' => 't.*, a.tag_number', 'joins' => 'LEFT JOIN animals a ON a.id = t.animal_id',
                'search' => ['a.tag_number', 't.species'], 'filters' => ['product'], 'date_col' => 't.log_date', 'order' => 't.log_date DESC, t.id DESC',
            ],
            'employee-reviews' => [
                'table' => 'employee_reviews', 'resource' => 'employee_reviews', 'audit' => 'EMPLOYEE_REVIEW',
                'fields' => ['employee_id' => 'int', 'period_label' => 'str:60', 'rating' => 'int', 'notes' => 'str:500?', 'review_date' => 'date'],
                'required' => ['employee_id', 'period_label', 'rating', 'review_date'], 'parent' => ['employee_id', 'employee'], 'ranges' => ['rating' => [1, 5]],
                'select' => 't.*, e.name AS employee_name, e.role AS employee_role, u.name AS reviewed_by_name',
                'joins' => 'JOIN employees e ON e.id = t.employee_id LEFT JOIN users u ON u.id = t.reviewed_by',
                'search' => ['e.name', 't.period_label'], 'filters' => ['employee_id'], 'date_col' => 't.review_date', 'order' => 't.review_date DESC, t.id DESC',
            ],
            'land-use-plans' => [
                'table' => 'land_use_plans', 'resource' => 'land_use_plans', 'audit' => 'LAND_USE',
                'fields' => ['field_id' => 'int', 'season' => 'str:40', 'planned_use' => 'list:land_use', 'planned_crop' => 'str:100?', 'area_ha' => 'dec?',
                             'status' => 'enum:planned|active|done', 'notes' => 'str:255?'],
                'required' => ['field_id', 'season'], 'parent' => ['field_id', 'field'],
                'select' => 't.*, f.name AS field_name, f.size_hectares', 'joins' => 'JOIN fields f ON f.id = t.field_id',
                'search' => ['f.name', 't.season', 't.planned_crop'], 'filters' => ['status', 'season', 'planned_use'], 'order' => 't.season DESC, f.name ASC',
                'depends' => ['planned_crop' => ['on' => 'planned_use', 'not_in' => ['fallow', 'livestock'], 'label' => 'crop or pasture grown', 'when' => 'land that will be sown (not fallow or livestock)']],
            ],
            'postharvest-records' => [
                'table' => 'postharvest_records', 'resource' => 'postharvest_records', 'audit' => 'POSTHARVEST',
                'fields' => ['harvest_id' => 'int', 'record_date' => 'date', 'handling' => 'list:postharvest_handling', 'packaging' => 'str:80?', 'units' => 'int?',
                             'unit_weight_kg' => 'dec?', 'notes' => 'str:255?'],
                'required' => ['harvest_id', 'record_date'], 'parent' => ['harvest_id', 'harvest'],
                'select' => "t.*, c.crop_name, h.harvest_date, h.quantity_kg AS harvested_kg, ROUND(COALESCE(t.units, 0) * COALESCE(t.unit_weight_kg, 0), 1) AS packed_kg",
                'joins' => 'JOIN harvests h ON h.id = t.harvest_id JOIN crops c ON c.id = h.crop_id',
                'search' => ['c.crop_name', 't.packaging'], 'filters' => ['handling'], 'date_col' => 't.record_date', 'order' => 't.record_date DESC, t.id DESC',
            ],
            'reminders' => [
                'table' => 'reminders', 'resource' => 'reminders', 'audit' => 'REMINDER',
                'fields' => ['type' => 'list:reminder_type', 'title' => 'str:150', 'due_date' => 'date', 'crop_id' => 'int?', 'field_id' => 'int?',
                             'repeat_days' => 'int?', 'status' => 'enum:open|done'],
                'required' => ['title', 'due_date'], 'refs' => ['crop_id' => 'crop', 'field_id' => 'field'], 'ranges' => ['repeat_days' => [1, 730]],
                'select' => 't.*, c.crop_name, f.name AS field_name', 'joins' => 'LEFT JOIN crops c ON c.id = t.crop_id LEFT JOIN fields f ON f.id = t.field_id',
                'search' => ['t.title', 'c.crop_name', 'f.name'], 'filters' => ['status', 'type'], 'date_col' => 't.due_date', 'order' => "t.status ASC, t.due_date ASC",
                'worker_fields' => ['status'], 'after_update' => 'afterReminder',
            ],
            'soil-tests' => [
                'table' => 'soil_tests', 'resource' => 'soil_tests', 'audit' => 'SOIL_TEST',
                'fields' => ['field_id' => 'int', 'test_date' => 'date', 'ph' => 'dec?', 'nitrogen_mgkg' => 'dec?', 'phosphorus_mgkg' => 'dec?', 'potassium_mgkg' => 'dec?',
                             'organic_matter_pct' => 'dec?', 'notes' => 'str:255?'],
                'required' => ['field_id', 'test_date'], 'parent' => ['field_id', 'field'], 'ranges' => ['ph' => [0, 14], 'organic_matter_pct' => [0, 100]],
                'select' => 't.*, f.name AS field_name, f.soil_type', 'joins' => 'JOIN fields f ON f.id = t.field_id',
                'search' => ['f.name', 't.notes'], 'filters' => ['field_id'], 'date_col' => 't.test_date', 'order' => 't.test_date DESC, t.id DESC', 'decorate' => 'decorateSoil',
            ],
            'crop-measurements' => [
                'table' => 'crop_measurements', 'resource' => 'crop_measurements', 'audit' => 'CROP_MEASURE',
                'fields' => ['crop_id' => 'int', 'measure_date' => 'date', 'height_cm' => 'dec?', 'leaf_count' => 'int?', 'canopy_pct' => 'dec?', 'notes' => 'str:255?'],
                'required' => ['crop_id', 'measure_date'], 'parent' => ['crop_id', 'crop'], 'ranges' => ['canopy_pct' => [0, 100]],
                'select' => 't.*, c.crop_name, c.planting_date', 'joins' => 'JOIN crops c ON c.id = t.crop_id',
                'search' => ['c.crop_name', 't.notes'], 'filters' => ['crop_id'], 'date_col' => 't.measure_date', 'order' => 't.measure_date DESC, t.id DESC',
            ],
            'seed-lots' => [
                'table' => 'seed_lots', 'resource' => 'seed_lots', 'audit' => 'SEED_LOT',
                'fields' => ['crop_name' => 'str:100', 'variety' => 'str:100?', 'lot_number' => 'str:60?', 'supplier_id' => 'int?', 'item_id' => 'int?', 'quantity' => 'dec', 'unit' => 'str:20',
                             'germination_pct' => 'dec?', 'germination_test_date' => 'date?', 'purchase_date' => 'date?', 'expiry_date' => 'date?', 'treatment' => 'str:100?', 'notes' => 'str:255?'],
                'required' => ['crop_name', 'quantity', 'unit'], 'refs' => ['supplier_id' => 'supplier', 'item_id' => 'item'], 'ranges' => ['germination_pct' => [0, 100]],
                'select' => 't.*, s.name AS supplier_name', 'joins' => 'LEFT JOIN suppliers s ON s.id = t.supplier_id',
                'search' => ['t.crop_name', 't.variety', 't.lot_number', 's.name'], 'filters' => ['crop_name'], 'order' => 't.expiry_date IS NULL, t.expiry_date ASC, t.id DESC', 'decorate' => 'decorateSeed',
                'defaults' => ['unit' => 'kg'],
            ],
            'seedling-batches' => [
                'table' => 'seedling_batches', 'resource' => 'seedling_batches', 'audit' => 'NURSERY',
                'fields' => ['crop_name' => 'str:100', 'variety' => 'str:100?', 'seed_lot_id' => 'int?', 'sown_date' => 'date', 'quantity_sown' => 'int', 'germinated_qty' => 'int?', 'transplant_date' => 'date?',
                             'transplanted_qty' => 'int?', 'field_id' => 'int?', 'status' => 'enum:sown|hardening|transplanted|failed', 'notes' => 'str:255?'],
                'required' => ['crop_name', 'sown_date', 'quantity_sown'], 'refs' => ['seed_lot_id' => 'seedlot', 'field_id' => 'field'], 'ranges' => ['quantity_sown' => [1, 10000000]],
                'select' => 't.*, l.lot_number, f.name AS field_name', 'joins' => 'LEFT JOIN seed_lots l ON l.id = t.seed_lot_id LEFT JOIN fields f ON f.id = t.field_id',
                'search' => ['t.crop_name', 't.variety', 'f.name'], 'filters' => ['status'], 'date_col' => 't.sown_date', 'order' => 't.sown_date DESC, t.id DESC',
                'before_create' => 'checkNurseryCreate', 'before_update' => 'checkNurseryUpdate', 'decorate' => 'decorateNursery',
                'depends' => ['transplant_date' => ['on' => 'status', 'in' => ['transplanted'], 'label' => 'transplant date', 'when' => 'a transplanted batch'],
                              'transplanted_qty' => ['on' => 'status', 'in' => ['transplanted'], 'label' => 'number transplanted', 'when' => 'a transplanted batch', 'required' => true],
                              'field_id' => ['on' => 'status', 'in' => ['transplanted'], 'label' => 'field it went to', 'when' => 'a transplanted batch']],
            ],
            'animal-events' => [
                'table' => 'animal_events', 'farm_from' => [['animal_id', 'animal'], ['dam_id', 'animal']], 'resource' => 'animal_events', 'audit' => 'ANIMAL_EVENT',
                'fields' => ['event_type' => 'enum:birth|death|sold', 'animal_id' => 'int?', 'event_date' => 'date', 'dam_id' => 'int?', 'sire_id' => 'int?', 'birth_weight_kg' => 'dec?', 'litter_size' => 'int?',
                             'stillborn' => 'int?', 'cause' => 'list:death_cause?', 'details' => 'str:255?'],
                'required' => ['event_type', 'event_date'], 'refs' => ['animal_id' => 'animal', 'dam_id' => 'animal', 'sire_id' => 'animal'], 'ranges' => ['litter_size' => [1, 20], 'stillborn' => [0, 20]],
                'transient' => ['new_tag', 'new_sex', 'new_species', 'new_breed'],
                'select' => 't.*, a.tag_number, a.species, a.breed, d.tag_number AS dam_tag, sr.tag_number AS sire_tag',
                'joins' => 'LEFT JOIN animals a ON a.id = t.animal_id LEFT JOIN animals d ON d.id = t.dam_id LEFT JOIN animals sr ON sr.id = t.sire_id',
                'search' => ['a.tag_number', 'a.species', 't.details'], 'filters' => ['event_type', 'cause'], 'date_col' => 't.event_date', 'order' => 't.event_date DESC, t.id DESC',
                'before_create' => 'beforeAnimalEvent', 'after_create' => 'afterAnimalEvent', 'before_update' => 'beforeEventUpdate',
                'depends' => ['cause' => ['on' => 'event_type', 'in' => ['death'], 'label' => 'cause', 'when' => 'a death'],
                              'dam_id' => ['on' => 'event_type', 'in' => ['birth'], 'label' => 'mother', 'when' => 'a birth'],
                              'sire_id' => ['on' => 'event_type', 'in' => ['birth'], 'label' => 'father', 'when' => 'a birth'],
                              'birth_weight_kg' => ['on' => 'event_type', 'in' => ['birth'], 'label' => 'birth weight', 'when' => 'a birth'],
                              'litter_size' => ['on' => 'event_type', 'in' => ['birth'], 'label' => 'litter size', 'when' => 'a birth'],
                              'stillborn' => ['on' => 'event_type', 'in' => ['birth'], 'label' => 'number stillborn', 'when' => 'a birth']], 'before_delete' => 'rememberEvent', 'after_delete' => 'afterEventDelete',
            ],
            'animal-treatments' => [
                'table' => 'animal_treatments', 'farm_from' => [['animal_id', 'animal']], 'resource' => 'animal_treatments', 'audit' => 'ANIMAL_TREATMENT',
                'fields' => ['animal_id' => 'int?', 'species' => 'str:100?', 'condition_name' => 'str:150', 'symptoms' => 'str:255?', 'treatment' => 'str:150', 'dose' => 'str:80?',
                             'route' => 'list:treatment_route', 'start_date' => 'date', 'end_date' => 'date?', 'withdrawal_days' => 'int', 'medicine_item_id' => 'int?',
                             'quantity_used' => 'dec?', 'vet_name' => 'str:100?', 'outcome' => 'enum:ongoing|recovered|died|culled|chronic', 'follow_up_date' => 'date?', 'notes' => 'str:255?'],
                'required' => ['condition_name', 'treatment', 'start_date'], 'refs' => ['animal_id' => 'animal', 'medicine_item_id' => 'item'], 'ranges' => ['withdrawal_days' => [0, 365]],
                'select' => "t.*, a.tag_number, COALESCE(a.species, t.species) AS species_label, i.item_name AS medicine_name,
                    DATE_ADD(COALESCE(t.end_date, t.start_date), INTERVAL t.withdrawal_days DAY) AS withdrawal_until,
                    (t.withdrawal_days > 0 AND DATE_ADD(COALESCE(t.end_date, t.start_date), INTERVAL t.withdrawal_days DAY) >= CURDATE()) AS in_withdrawal",
                'joins' => 'LEFT JOIN animals a ON a.id = t.animal_id LEFT JOIN inventory_items i ON i.id = t.medicine_item_id',
                'search' => ['t.condition_name', 't.treatment', 'a.tag_number', 'a.species', 't.species'], 'filters' => ['outcome'], 'date_col' => 't.start_date', 'order' => 't.start_date DESC, t.id DESC',
                'before_create' => 'beforeTreatment', 'after_create' => 'afterTreatment',
                'depends' => ['follow_up_date' => ['on' => 'outcome', 'not_in' => ['died', 'culled'], 'label' => 'follow-up date', 'when' => 'an animal that is still alive (not died or culled)']],
            ],
            'scouting' => [
                'table' => 'scouting_observations', 'resource' => 'scouting_observations', 'audit' => 'SCOUTING',
                'fields' => ['field_id' => 'int', 'crop_id' => 'int?', 'scout_date' => 'date', 'sample_point' => 'str:60?', 'growth_stage' => 'str:60?', 'category' => 'list:scouting_category',
                             'finding' => 'str:150', 'plants_checked' => 'int', 'plants_affected' => 'int', 'severity' => 'int', 'action' => 'list:scouting_action', 'notes' => 'str:255?'],
                'required' => ['field_id', 'scout_date', 'finding', 'plants_checked'], 'parent' => ['field_id', 'field'], 'refs' => ['crop_id' => 'crop'],
                'ranges' => ['severity' => [0, 5], 'plants_checked' => [1, 100000], 'plants_affected' => [0, 100000]],
                'select' => 't.*, f.name AS field_name, c.crop_name', 'joins' => 'JOIN fields f ON f.id = t.field_id LEFT JOIN crops c ON c.id = t.crop_id',
                'search' => ['f.name', 't.finding', 'c.crop_name', 't.sample_point'], 'filters' => ['category', 'field_id'], 'date_col' => 't.scout_date', 'order' => 't.scout_date DESC, t.id DESC',
                'before_create' => 'checkScoutCreate', 'before_update' => 'checkScoutUpdate', 'after_create' => 'afterScouting', 'decorate' => 'decorateScouting',
            ],
            'harvest-plans' => [
                'table' => 'harvest_plans', 'resource' => 'harvest_plans', 'audit' => 'HARVEST_PLAN',
                'fields' => ['crop_id' => 'int', 'planned_start' => 'date', 'planned_end' => 'date', 'target_kg' => 'dec', 'crew_size' => 'int?', 'equipment_id' => 'int?', 'warehouse_id' => 'int?',
                             'status' => 'enum:planned|in_progress|done|postponed', 'notes' => 'str:255?'],
                'required' => ['crop_id', 'planned_start', 'planned_end', 'target_kg'], 'parent' => ['crop_id', 'crop'], 'refs' => ['equipment_id' => 'equipment', 'warehouse_id' => 'warehouse'],
                'ranges' => ['crew_size' => [1, 500]],
                'select' => "t.*, c.crop_name, c.expected_harvest_date AS crop_expected, f.name AS field_name, e.name AS equipment_name, w.name AS warehouse_name, w.capacity_kg,
                    (SELECT COUNT(*) FROM harvest_plans o WHERE o.id <> t.id AND t.equipment_id IS NOT NULL AND o.equipment_id = t.equipment_id AND o.status IN ('planned','in_progress')
                        AND o.planned_start <= t.planned_end AND o.planned_end >= t.planned_start) AS equipment_clashes,
                    CASE WHEN w.id IS NULL THEN NULL ELSE w.capacity_kg - COALESCE((SELECT SUM(ws.quantity_kg) FROM warehouse_stock ws WHERE ws.warehouse_id = w.id AND ws.date_out IS NULL), 0) END AS storage_free_kg,
                    (SELECT COALESCE(SUM(o.target_kg), 0) FROM harvest_plans o WHERE t.warehouse_id IS NOT NULL AND o.warehouse_id = t.warehouse_id AND o.status IN ('planned','in_progress')
                        AND o.planned_start <= DATE_ADD(t.planned_end, INTERVAL 14 DAY) AND o.planned_end >= DATE_SUB(t.planned_start, INTERVAL 14 DAY)) AS storage_planned_kg",
                'joins' => 'JOIN crops c ON c.id = t.crop_id JOIN fields f ON f.id = c.field_id LEFT JOIN equipment e ON e.id = t.equipment_id LEFT JOIN warehouses w ON w.id = t.warehouse_id',
                'search' => ['c.crop_name', 'f.name', 't.notes'], 'filters' => ['status'], 'date_col' => 't.planned_start', 'order' => "FIELD(t.status, 'in_progress', 'planned', 'postponed', 'done'), t.planned_start ASC",
                'before_create' => 'checkPlanCreate', 'before_update' => 'checkPlanUpdate', 'decorate' => 'decoratePlan',
            ],
            'quality-checks' => [
                'table' => 'quality_checks', 'resource' => 'quality_checks', 'audit' => 'QUALITY_CHECK',
                'fields' => ['harvest_id' => 'int', 'check_date' => 'date', 'grade_a_pct' => 'dec', 'grade_b_pct' => 'dec', 'grade_c_pct' => 'dec', 'reject_pct' => 'dec', 'moisture_pct' => 'dec?', 'brix' => 'dec?',
                             'avg_size_mm' => 'dec?', 'defects' => 'str:255?', 'notes' => 'str:255?'],
                'required' => ['harvest_id', 'check_date'], 'parent' => ['harvest_id', 'harvest'],
                'ranges' => ['grade_a_pct' => [0, 100], 'grade_b_pct' => [0, 100], 'grade_c_pct' => [0, 100], 'reject_pct' => [0, 100], 'moisture_pct' => [0, 100]],
                'select' => 't.*, c.crop_name, h.harvest_date, h.quantity_kg AS harvested_kg, h.grade AS harvest_grade', 'joins' => 'JOIN harvests h ON h.id = t.harvest_id JOIN crops c ON c.id = h.crop_id',
                'search' => ['c.crop_name', 't.defects', 't.notes'], 'date_col' => 't.check_date', 'order' => 't.check_date DESC, t.id DESC',
                'before_create' => 'checkQualityCreate', 'before_update' => 'checkQualityUpdate', 'after_create' => 'afterQuality', 'after_update' => 'afterQualityUpdate', 'decorate' => 'decorateQuality',
            ],
        ];
    }

    // ── Routing ──────────────────────────────────────────────────────────────

    public static function handles(string $slug): bool {
        return isset(self::registry()[$slug]);
    }

    public function dispatch(string $slug, ?int $id, ?string $sub, string $method): void {
        $cfg = self::registry()[$slug];
        if ($id === null) {
            if ($method === 'GET') $this->listRows($cfg);
            elseif ($method === 'POST') $this->createRow($cfg);
        } elseif ($sub === null) {
            if ($method === 'GET') $this->getRow($cfg, $id);
            elseif ($method === 'PUT' || $method === 'PATCH') $this->updateRow($cfg, $id);
            elseif ($method === 'DELETE') $this->deleteRow($cfg, $id);
        } elseif ($slug === 'quotations' && $method === 'POST' && ($sub === 'accept' || $sub === 'reject')) {
            $this->decideQuotation($id, $sub);
        }
        $this->sendError('NOT_FOUND', 'Endpoint not found.', 404);
    }

    // ── Generic CRUD ─────────────────────────────────────────────────────────

    private function baseSelect(array $cfg): string {
        return 'SELECT ' . ($cfg['select'] ?? 't.*') . ', fm.name AS farm_name FROM ' . $cfg['table'] . ' t '
             . ($cfg['joins'] ?? '') . ' JOIN farms fm ON fm.id = t.farm_id';
    }

    private function decorateAll(array $cfg, array $rows): array {
        if (!empty($cfg['decorate'])) {
            foreach ($rows as &$r) { $this->{$cfg['decorate']}($r); }
            unset($r);
        }
        return $rows;
    }

    private function listRows(array $cfg): void {
        $user = Middleware::authorize($cfg['resource'], 'list');
        $where = [$this->scopeWhere($user, 't.farm_id')];
        $params = [];
        if (!empty($_GET['farm_id'])) { $where[] = 't.farm_id = ?'; $params[] = (int)$_GET['farm_id']; }
        foreach ($cfg['filters'] ?? [] as $f) {
            if (isset($_GET[$f]) && $_GET[$f] !== '') { $where[] = "t.{$f} = ?"; $params[] = $_GET[$f]; }
        }
        if (!empty($_GET['search']) && !empty($cfg['search'])) {
            $like = [];
            foreach ($cfg['search'] as $col) { $like[] = "{$col} LIKE ?"; $params[] = '%' . trim($_GET['search']) . '%'; }
            $where[] = '(' . implode(' OR ', $like) . ')';
        }
        if (!empty($cfg['date_col'])) {
            if (!empty($_GET['from'])) { $where[] = "{$cfg['date_col']} >= ?"; $params[] = $_GET['from']; }
            if (!empty($_GET['to']))   { $where[] = "{$cfg['date_col']} <= ?"; $params[] = $_GET['to']; }
        }
        if (!empty($cfg['worker_col']) && $user['role'] === 'worker') {
            $emp = Scope::employeeIds($user);
            $where[] = $emp ? "{$cfg['worker_col']} IN (" . implode(',', $emp) . ')' : '1=0';
        }
        $sql = $this->baseSelect($cfg) . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . ($cfg['order'] ?? 't.id DESC') . ' LIMIT 1000';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $this->sendSuccess($this->decorateAll($cfg, $stmt->fetchAll()));
    }

    private function fetchRow(array $cfg, int $id): ?array {
        $stmt = $this->db->prepare($this->baseSelect($cfg) . ' WHERE t.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? $this->decorateAll($cfg, [$row])[0] : null;
    }

    /** Farm a stored record belongs to; unknown ids and other farms both answer 404. */
    private function guardRow(array $user, array $cfg, int $id): int {
        $stmt = $this->db->prepare("SELECT farm_id FROM {$cfg['table']} WHERE id = ?");
        $stmt->execute([$id]);
        $farmId = $stmt->fetchColumn();
        if ($farmId === false || !Scope::hasFarm($user, (int)$farmId)) {
            $this->sendError('NOT_FOUND', 'Record not found.', 404);
        }
        return (int)$farmId;
    }

    private function getRow(array $cfg, int $id): void {
        $user = Middleware::authorize($cfg['resource'], 'get');
        $this->guardRow($user, $cfg, $id);
        $row = $this->fetchRow($cfg, $id);
        if (!$row) $this->sendError('NOT_FOUND', 'Record not found.', 404);
        $this->sendSuccess($row);
    }

    private function createRow(array $cfg): void {
        $user = Middleware::authorize($cfg['resource'], 'create');
        $body = $this->getJsonBody();

        foreach ($cfg['defaults'] ?? [] as $k => $v) {
            if (!isset($body[$k]) || $body[$k] === '') $body[$k] = ($v === 'today') ? date('Y-m-d') : $v;
        }
        $this->validateRequired($body, $cfg['required'] ?? []);

        // The farm: taken from the parent record when there is one, otherwise from the request or the user's default
        if (!empty($cfg['parent'])) {
            [$col, $entity] = $cfg['parent'];
            $parentId = (int)($body[$col] ?? 0);
            $farmId = $parentId ? Scope::farmOf($entity, $parentId) : null;
            if ($farmId === null || !Scope::hasFarm($user, $farmId)) {
                $this->sendError('NOT_FOUND', 'The record you are attaching this to was not found.', 404);
            }
        } else {
            // A record about a particular animal belongs to that animal's farm, whatever farm the person is looking at
            $farmId = null;
            foreach ($cfg['farm_from'] ?? [] as [$col, $entity]) {
                if (empty($body[$col])) continue;
                $farmId = Scope::farmOf($entity, (int)$body[$col]);
                if ($farmId === null || !Scope::hasFarm($user, $farmId)) $this->sendError('NOT_FOUND', 'That record was not found.', 404);
                break;
            }
            if ($farmId === null) $farmId = $this->resolveFarmId($user, $body);
        }

        $this->reqBody = $body;
        $vals = $this->coerce($cfg, $body, true, $user);
        $this->applyDepends($cfg, $vals, $body, null);
        $this->checkRefs($cfg, $vals, $farmId);
        if (!empty($cfg['before_create'])) $this->{$cfg['before_create']}($vals, $farmId, $user);

        // Modules with a natural key (one cost per stock item, one asset record per machine) update instead of duplicating
        if (!empty($cfg['unique']) && isset($vals[$cfg['unique']])) {
            $stmt = $this->db->prepare("SELECT id FROM {$cfg['table']} WHERE {$cfg['unique']} = ?");
            $stmt->execute([$vals[$cfg['unique']]]);
            $existing = $stmt->fetchColumn();
            if ($existing) { $this->applyUpdate($cfg, (int)$existing, $vals); Middleware::logAudit($user['id'], $cfg['audit'] . '_UPDATE', (int)$existing, 'Updated via create'); $this->sendSuccess($this->fetchRow($cfg, (int)$existing)); }
        }

        $cols = array_merge(['farm_id'], array_keys($vals));
        $hasCreator = $this->hasColumn($cfg['table'], 'created_by') ? 'created_by' : ($this->hasColumn($cfg['table'], 'reported_by') ? 'reported_by' : ($this->hasColumn($cfg['table'], 'reviewed_by') ? 'reviewed_by' : null));
        $params = array_merge([$farmId], array_values($vals));
        if ($hasCreator) { $cols[] = $hasCreator; $params[] = $user['id']; }
        $sql = "INSERT INTO {$cfg['table']} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $this->db->prepare($sql)->execute($params);
        $id = (int)$this->db->lastInsertId();

        if (!empty($cfg['after_create'])) $this->{$cfg['after_create']}($id, $vals, $farmId, $user);
        Middleware::logAudit($user['id'], $cfg['audit'] . '_CREATE', $id, $this->summary($cfg, $vals));
        $this->sendSuccess($this->fetchRow($cfg, $id), 201);
    }

    private function updateRow(array $cfg, int $id): void {
        $user = Middleware::authorize($cfg['resource'], 'update');
        $farmId = $this->guardRow($user, $cfg, $id);
        $body = $this->getJsonBody();

        // Some roles may only change certain fields (a worker can tick a reminder off, not move its date)
        if ($user['role'] === 'worker' && isset($cfg['worker_fields'])) {
            $body = array_intersect_key($body, array_flip($cfg['worker_fields']));
        }
        if ($cfg['table'] === 'quotations') { unset($body['status']); }
        unset($body['farm_id']);

        $vals = $this->coerce($cfg, $body, false, $user);
        if (!$vals) $this->sendError('VALIDATION_ERROR', 'Nothing to update.', 400);
        // Parent links can't be moved to another farm's record
        if (!empty($cfg['parent']) && isset($vals[$cfg['parent'][0]])) unset($vals[$cfg['parent'][0]]);
        $this->checkRefs($cfg, $vals, $farmId);
        if (!empty($cfg['before_update'])) $this->{$cfg['before_update']}($id, $vals, $farmId, $user);
        $this->applyDepends($cfg, $vals, $body, $this->rowOf($cfg['table'], $id));

        $this->applyUpdate($cfg, $id, $vals);
        if (!empty($cfg['after_update'])) $this->{$cfg['after_update']}($id, $vals, $farmId, $user);
        Middleware::logAudit($user['id'], $cfg['audit'] . '_UPDATE', $id, $this->summary($cfg, $vals));
        $this->sendSuccess($this->fetchRow($cfg, $id));
    }

    private function applyUpdate(array $cfg, int $id, array $vals): void {
        if (!$vals) return;
        $set = implode(', ', array_map(function ($c) { return "{$c} = ?"; }, array_keys($vals)));
        $this->db->prepare("UPDATE {$cfg['table']} SET {$set} WHERE id = ?")->execute(array_merge(array_values($vals), [$id]));
    }

    private function deleteRow(array $cfg, int $id): void {
        $user = Middleware::authorize($cfg['resource'], 'delete');
        $farmId = $this->guardRow($user, $cfg, $id);
        $memo = null;
        if (!empty($cfg['before_delete'])) $memo = $this->{$cfg['before_delete']}($id);
        $this->db->prepare("DELETE FROM {$cfg['table']} WHERE id = ?")->execute([$id]);
        if (!empty($cfg['after_delete'])) $this->{$cfg['after_delete']}($id, [], $farmId, $user, $memo);
        Middleware::logAudit($user['id'], $cfg['audit'] . '_DELETE', $id, "Deleted {$cfg['table']} record {$id}");
        $this->sendSuccess(['message' => 'Deleted.']);
    }

    // ── Validation ───────────────────────────────────────────────────────────

    private function coerce(array $cfg, array $body, bool $creating, array $user): array {
        $out = [];
        foreach ($cfg['fields'] as $name => $spec) {
            if (!array_key_exists($name, $body)) {
                if ($creating && !in_array($name, $cfg['required'] ?? [], true)) continue;
                if (!$creating) continue;
            }
            $nullable = substr($spec, -1) === '?';
            $spec = rtrim($spec, '?');
            $raw = $body[$name] ?? null;
            if (strpos($spec, 'list:') === 0 && trim((string)$raw) === '' && trim((string)($body[$name . '_other'] ?? '')) !== '') $raw = OptionLists::OTHER;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if (in_array($name, $cfg['required'] ?? [], true)) $this->sendError('VALIDATION_ERROR', "{$name} is required.", 400);
                if ($nullable) { $out[$name] = null; }
                continue;
            }
            [$type, $arg] = array_pad(explode(':', $spec, 2), 2, null);
            switch ($type) {
                case 'int':
                    if (!is_numeric($raw) || (int)$raw != $raw) $this->sendError('VALIDATION_ERROR', "{$name} must be a whole number.", 400);
                    $v = (int)$raw; break;
                case 'dec':
                    if (!is_numeric($raw)) $this->sendError('VALIDATION_ERROR', "{$name} must be a number.", 400);
                    $v = round((float)$raw, 2);
                    if ($v < 0) $this->sendError('VALIDATION_ERROR', "{$name} cannot be negative.", 400);
                    break;
                case 'date':
                    $d = DateTime::createFromFormat('Y-m-d', (string)$raw);
                    if (!$d || $d->format('Y-m-d') !== $raw) $this->sendError('VALIDATION_ERROR', "{$name} must be a date (YYYY-MM-DD).", 400);
                    $v = $raw; break;
                case 'enum':
                    if (!in_array($raw, explode('|', $arg), true)) $this->sendError('VALIDATION_ERROR', "{$name} must be one of: " . str_replace('|', ', ', $arg) . '.', 400);
                    $v = $raw; break;
                case 'list':
                    try { $v = OptionLists::resolve($this->db, $arg, $raw, $body[$name . '_other'] ?? null, (int)$user['id']); }
                    catch (InvalidArgumentException $e) { $this->sendError('VALIDATION_ERROR', $e->getMessage(), 400, ['field' => $name]); }
                    break;
                case 'text':
                    $v = mb_substr(trim((string)$raw), 0, 4000); break;
                default: // str:LEN
                    $v = mb_substr(trim((string)$raw), 0, (int)($arg ?: 255));
            }
            if (isset($cfg['ranges'][$name]) && ($v < $cfg['ranges'][$name][0] || $v > $cfg['ranges'][$name][1])) {
                $this->sendError('VALIDATION_ERROR', "{$name} must be between {$cfg['ranges'][$name][0]} and {$cfg['ranges'][$name][1]}.", 400);
            }
            $out[$name] = $v;
        }
        return $out;
    }

    /**
     * Fields that only make sense for some values of another field (a cause only for a death, a resolved date only for a
     * resolved fault). The form hides them (sections.js showIf); here the rule is enforced whatever sent the request:
     *   - sent with a value while it does not apply: refused, so nothing contradictory is stored;
     *   - left over from before an edit changed the other field (an "ongoing" treatment's follow-up date after it is
     *     marked "recovered"): cleared;
     *   - 'required' and it applies, but empty: refused.
     * $row is the stored record on an update (null on create).
     */
    private function applyDepends(array $cfg, array &$vals, array $body, ?array $row): void {
        foreach ($cfg['depends'] ?? [] as $field => $rule) {
            $on = $rule['on'];
            $ctl = array_key_exists($on, $vals) ? $vals[$on] : ($row[$on] ?? ($cfg['defaults'][$on] ?? null));
            $applies = isset($rule['in']) ? in_array((string)$ctl, $rule['in'], true) : !in_array((string)$ctl, $rule['not_in'], true);
            $sent = array_key_exists($field, $body) && $body[$field] !== null && trim((string)$body[$field]) !== '';
            if (!$applies) {
                if ($sent) $this->bad(ucfirst($rule['label']) . " only applies to {$rule['when']}.");
                if (array_key_exists($field, $vals) || ($row && $row[$field] !== null)) $vals[$field] = null;
                continue;
            }
            if (!empty($rule['required'])) {
                $v = array_key_exists($field, $vals) ? $vals[$field] : ($row[$field] ?? null);
                if ($v === null || $v === '') $this->bad("Enter the {$rule['label']} for {$rule['when']}.");
            }
        }
    }

    /** Every link to another record must stay on the same farm, so a record can't be attached across farms. */
    private function checkRefs(array $cfg, array $vals, int $farmId): void {
        foreach ($cfg['refs'] ?? [] as $col => $entity) {
            if (!isset($vals[$col])) continue;
            $ref = Scope::farmOf($entity, (int)$vals[$col]);
            if ($ref === null || $ref !== $farmId) {
                $this->sendError('VALIDATION_ERROR', "{$col} refers to a record that is not on this farm.", 400);
            }
        }
    }

    private function hasColumn(string $table, string $col): bool {
        static $cache = [];
        if (!isset($cache[$table])) {
            $cache[$table] = $this->db->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN);
        }
        return in_array($col, $cache[$table], true);
    }

    private function summary(array $cfg, array $vals): string {
        $bits = [];
        foreach (['title', 'name', 'invoice_number', 'lender', 'description', 'item_description', 'crop_name', 'amount', 'quantity', 'status'] as $k) {
            if (isset($vals[$k])) $bits[] = "{$k}: " . mb_substr((string)$vals[$k], 0, 60);
        }
        return mb_substr($cfg['table'] . ($bits ? ' (' . implode(', ', $bits) . ')' : ''), 0, 250);
    }

    // ── Hooks ────────────────────────────────────────────────────────────────

    private function beforeInvoice(array &$vals, int $farmId, array $user): void {
        $this->beforeInvoice2($vals);
        if (empty($vals['invoice_number'])) {
            $n = (int)$this->db->query("SELECT COUNT(*) FROM invoices WHERE farm_id = " . $farmId)->fetchColumn() + 1;
            do {
                $num = 'INV-' . date('Y') . '-' . str_pad((string)$n++, 4, '0', STR_PAD_LEFT);
                $chk = $this->db->prepare('SELECT 1 FROM invoices WHERE farm_id = ? AND invoice_number = ?');
                $chk->execute([$farmId, $num]);
            } while ($chk->fetchColumn());
            $vals['invoice_number'] = $num;
        }
    }

    /** A new invoice starts as a draft or as sent; paid / partial come only from recorded payments. */
    private function beforeInvoice2(array &$vals): void {
        if (isset($vals['status']) && in_array($vals['status'], ['paid', 'partial'], true)) $vals['status'] = 'sent';
    }

    private function afterInvoiceDelete(int $id, array $vals, int $farmId, array $user, $memo = null): void {
        $this->db->prepare('DELETE FROM invoice_payments WHERE invoice_id = ?')->execute([$id]);
    }

    private function afterLoanDelete(int $id, array $vals, int $farmId, array $user, $memo = null): void {
        $this->db->prepare('DELETE FROM loan_repayments WHERE loan_id = ?')->execute([$id]);
    }

    /** Quotations are recorded as requested or received; accepting goes through /accept (it raises the purchase order). */
    private function beforeQuotation(array &$vals, int $farmId, array $user): void {
        if (!isset($vals['status']) || !in_array($vals['status'], ['requested', 'received'], true)) $vals['status'] = 'received';
    }

    private function beforePayment(array &$vals, int $farmId, array $user): void {
        $stmt = $this->db->prepare("SELECT status, amount - COALESCE((SELECT SUM(amount) FROM invoice_payments WHERE invoice_id = invoices.id), 0) AS balance FROM invoices WHERE id = ?");
        $stmt->execute([$vals['invoice_id']]);
        $inv = $stmt->fetch();
        if (!$inv || $inv['status'] === 'void') $this->sendError('VALIDATION_ERROR', 'That invoice cannot take payments.', 400);
        if ($vals['amount'] > (float)$inv['balance'] + 0.005) {
            $this->sendError('OVERPAYMENT', 'This payment is more than the balance still owed on the invoice (' . number_format((float)$inv['balance'], 2) . ').', 400);
        }
    }

    private function rememberInvoice(int $paymentId): ?int {
        $stmt = $this->db->prepare('SELECT invoice_id FROM invoice_payments WHERE id = ?');
        $stmt->execute([$paymentId]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    /** Keeps the stored invoice status in step with its payments (draft and void stay as set). */
    private function afterPayment(int $id, array $vals, int $farmId, array $user, $memo = null): void {
        $invoiceId = $vals['invoice_id'] ?? $memo;
        if (!$invoiceId) return;
        $stmt = $this->db->prepare("SELECT amount, status FROM invoices WHERE id = ?");
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if (!$inv || in_array($inv['status'], ['void', 'draft'], true)) return;
        $s = $this->db->prepare('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE invoice_id = ?');
        $s->execute([$invoiceId]);
        $paid = (float)$s->fetchColumn();
        $status = $paid + 0.005 >= (float)$inv['amount'] ? 'paid' : ($paid > 0 ? 'partial' : 'sent');
        $this->db->prepare('UPDATE invoices SET status = ? WHERE id = ?')->execute([$status, $invoiceId]);
    }

    private function afterRepayment(int $id, array $vals, int $farmId, array $user): void {
        $stmt = $this->db->prepare("
            SELECT ROUND(principal + principal * interest_rate_pct / 100 * term_months / 12, 2) AS due,
                   (SELECT COALESCE(SUM(amount), 0) FROM loan_repayments WHERE loan_id = loans.id) AS repaid
            FROM loans WHERE id = ?");
        $stmt->execute([$vals['loan_id']]);
        $l = $stmt->fetch();
        if ($l && (float)$l['repaid'] + 0.005 >= (float)$l['due']) {
            $this->db->prepare("UPDATE loans SET status = 'paid_off' WHERE id = ? AND status = 'active'")->execute([$vals['loan_id']]);
        }
    }

    private function beforeFault(array &$vals, int $farmId, array $user): void {
        $vals['status'] = 'open';
        unset($vals['resolved_date']);
    }

    /** Only management closes a fault; resolving stamps the date. */
    private function beforeFaultUpdate(int $id, array &$vals, int $farmId, array $user): void {
        if (($vals['status'] ?? '') === 'resolved' && empty($vals['resolved_date'])) $vals['resolved_date'] = date('Y-m-d');
        if (($vals['status'] ?? '') === 'open') $vals['resolved_date'] = null;
    }

    private function afterFault(int $id, array $vals, int $farmId, array $user): void {
        $stmt = $this->db->prepare('SELECT name FROM equipment WHERE id = ?');
        $stmt->execute([$vals['equipment_id']]);
        $name = $stmt->fetchColumn() ?: 'equipment';
        $this->notifyFarm($farmId, 'equipment', ucfirst($vals['severity'] ?? 'medium') . " fault reported on {$name}: " . mb_substr($vals['description'], 0, 120), ['farm_owner', 'manager']);
    }

    /** Feed given comes out of stock, with a proper stock movement so the inventory trail stays honest. */
    private function afterFeed(int $id, array $vals, int $farmId, array $user): void {
        if (empty($vals['feed_item_id'])) return;
        $this->deductStock((int)$vals['feed_item_id'], (float)$vals['quantity'], $vals['log_date'], 'Fed to livestock (feed log #' . $id . ')', $user, $farmId);
    }

    /** A repeating reminder that is ticked off schedules its next occurrence. */
    private function afterReminder(int $id, array $vals, int $farmId, array $user): void {
        if (($vals['status'] ?? '') !== 'done') return;
        $stmt = $this->db->prepare('SELECT * FROM reminders WHERE id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r || empty($r['repeat_days'])) return;
        $next = date('Y-m-d', strtotime($r['due_date'] . ' +' . (int)$r['repeat_days'] . ' days'));
        $dup = $this->db->prepare("SELECT 1 FROM reminders WHERE farm_id = ? AND title = ? AND due_date = ? AND status = 'open'");
        $dup->execute([$farmId, $r['title'], $next]);
        if ($dup->fetchColumn()) return;
        $this->db->prepare("INSERT INTO reminders (farm_id, type, title, due_date, crop_id, field_id, repeat_days, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'open', ?)")
            ->execute([$farmId, $r['type'], $r['title'], $next, $r['crop_id'], $r['field_id'], $r['repeat_days'], $user['id']]);
    }

    // ── Agronomy, animal health, planning and quality hooks ──────────────────

    private array $reqBody = [];

    private function rowOf(string $table, int $id): array {
        $s = $this->db->prepare("SELECT * FROM {$table} WHERE id = ?");
        $s->execute([$id]);
        return $s->fetch() ?: [];
    }

    private function bad(string $msg): void { $this->sendError('VALIDATION_ERROR', $msg, 400); }

    /** Take stock out of inventory with a proper stock movement, and raise the low-stock alert when it applies. */
    private function deductStock(int $itemId, float $qty, string $date, string $note, array $user, int $farmId): void {
        $stmt = $this->db->prepare('SELECT quantity, reorder_level, item_name, unit FROM inventory_items WHERE id = ?');
        $stmt->execute([$itemId]);
        $item = $stmt->fetch();
        if (!$item) return;
        $take = min($qty, (float)$item['quantity']);
        if ($take <= 0) return;
        $new = (float)$item['quantity'] - $take;
        $this->db->prepare('UPDATE inventory_items SET quantity = ? WHERE id = ?')->execute([$new, $itemId]);
        $this->db->prepare("INSERT INTO stock_movements (item_id, type, quantity, note, date, created_by) VALUES (?, 'stock_out', ?, ?, ?, ?)")->execute([$itemId, $take, $note, $date, $user['id']]);
        if ($new <= (float)$item['reorder_level']) {
            $this->notifyFarm($farmId, 'inventory', "Low Stock Alert: {$item['item_name']} balance is at {$new} {$item['unit']} (reorder level: {$item['reorder_level']})", ['farm_owner', 'manager']);
        }
    }

    // Seeds and nursery
    private function decorateSeed(array &$r): void {
        $days = $r['expiry_date'] ? (int)floor((strtotime($r['expiry_date']) - strtotime('today')) / 86400) : null;
        $r['days_to_expiry'] = $days;
        if ($days !== null && $days < 0) $r['state'] = 'Expired';
        elseif ($r['germination_pct'] !== null && (float)$r['germination_pct'] < 70) $r['state'] = 'Low germination';
        elseif ($days !== null && $days <= 60) $r['state'] = 'Expires soon';
        else $r['state'] = 'Good';
    }
    private function checkNursery(array $v): void {
        if (isset($v['germinated_qty']) && $v['germinated_qty'] !== null && $v['germinated_qty'] > $v['quantity_sown']) $this->bad('More seedlings germinated than were sown.');
        if (isset($v['transplanted_qty']) && $v['transplanted_qty'] !== null) {
            $limit = ($v['germinated_qty'] ?? null) !== null ? $v['germinated_qty'] : $v['quantity_sown'];
            if ($v['transplanted_qty'] > $limit) $this->bad('More seedlings were transplanted than germinated.');
        }
    }
    private function checkNurseryCreate(array &$vals, int $farmId, array $user): void {
        $this->checkNursery($vals);
        if (($vals['status'] ?? '') === 'transplanted' && empty($vals['transplant_date'])) $vals['transplant_date'] = date('Y-m-d');
    }
    private function checkNurseryUpdate(int $id, array &$vals, int $farmId, array $user): void {
        $this->checkNursery(array_merge($this->rowOf('seedling_batches', $id), $vals));
        if (($vals['status'] ?? '') === 'transplanted' && empty($vals['transplant_date']) && empty($this->rowOf('seedling_batches', $id)['transplant_date'])) $vals['transplant_date'] = date('Y-m-d');
    }
    private function decorateNursery(array &$r): void {
        $sown = (int)$r['quantity_sown'];
        $r['germination_pct'] = ($r['germinated_qty'] !== null && $sown > 0) ? round($r['germinated_qty'] / $sown * 100, 1) : null;
        $r['survival_pct'] = ($r['transplanted_qty'] !== null && $sown > 0) ? round($r['transplanted_qty'] / $sown * 100, 1) : null;
        $end = $r['transplant_date'] ?: date('Y-m-d');
        $r['days_in_nursery'] = max(0, (int)floor((strtotime($end) - strtotime($r['sown_date'])) / 86400));
    }

    // Births, deaths and sales of animals
    private function beforeAnimalEvent(array &$vals, int $farmId, array $user): void {
        $b = $this->reqBody; $type = $vals['event_type'];
        if ($vals['event_date'] > date('Y-m-d')) $this->bad('The date cannot be in the future.');
        if ($type === 'birth') {
            $tag = trim((string)($b['new_tag'] ?? ''));
            if ($tag === '') $this->bad('Give the newborn a tag number.');
            $species = null; $breed = null;
            if (!empty($vals['dam_id'])) {
                $d = $this->db->prepare('SELECT species, breed FROM animals WHERE id = ?'); $d->execute([$vals['dam_id']]);
                $dam = $d->fetch(); $species = $dam['species'] ?? null; $breed = $dam['breed'] ?? null;
            }
            $species = $species ?: trim((string)($b['new_species'] ?? ''));
            if ($species === '') $this->bad('Choose the mother, or say which species was born.');
            $breed = $breed ?: (trim((string)($b['new_breed'] ?? '')) ?: null);
            $sex = in_array($b['new_sex'] ?? '', ['male', 'female'], true) ? $b['new_sex'] : null;
            $born = min(20, max(1, (int)($vals['litter_size'] ?? 1) - (int)($vals['stillborn'] ?? 0)));
            $first = null;
            for ($i = 1; $i <= $born; $i++) {
                $t = $born > 1 ? "{$tag}-{$i}" : $tag;
                $chk = $this->db->prepare('SELECT 1 FROM animals WHERE farm_id = ? AND tag_number = ?'); $chk->execute([$farmId, $t]);
                if ($chk->fetchColumn()) $this->bad("Tag {$t} is already used on this farm.");
                $this->db->prepare("INSERT INTO animals (farm_id, tag_number, species, breed, dob, sex, status) VALUES (?, ?, ?, ?, ?, ?, 'alive')")
                    ->execute([$farmId, $t, $species, $breed, $vals['event_date'], $sex]);
                $first = $first ?: (int)$this->db->lastInsertId();
            }
            $vals['animal_id'] = $first;
        } else {
            if (empty($vals['animal_id'])) $this->bad('Choose the animal.');
            $st = $this->db->prepare('SELECT status FROM animals WHERE id = ?'); $st->execute([$vals['animal_id']]);
            $status = $st->fetchColumn();
            if ($status !== 'alive') $this->bad("That animal is already recorded as {$status}.");
            if ($type === 'death' && empty($vals['cause'])) $vals['cause'] = 'unknown';
            if ($type === 'sold') unset($vals['cause']);
        }
    }

    private function afterAnimalEvent(int $id, array $vals, int $farmId, array $user): void {
        $type = $vals['event_type'];
        if ($type === 'birth') return;
        $this->db->prepare('UPDATE animals SET status = ? WHERE id = ?')->execute([$type === 'death' ? 'dead' : 'sold', $vals['animal_id']]);
        if ($type !== 'death') return;
        $sp = $this->db->prepare('SELECT species FROM animals WHERE id = ?'); $sp->execute([$vals['animal_id']]);
        $species = $sp->fetchColumn();
        $n = $this->db->prepare("SELECT COUNT(*) FROM animal_events e JOIN animals a ON a.id = e.animal_id WHERE e.event_type = 'death' AND e.farm_id = ? AND a.species = ? AND e.event_date >= DATE_SUB(?, INTERVAL 14 DAY)");
        $n->execute([$farmId, $species, $vals['event_date']]);
        $cnt = (int)$n->fetchColumn();
        if ($cnt >= 3) {
            $this->notifyFarm($farmId, 'livestock', "Mortality Warning: {$cnt} {$species} deaths within 14 days. Call the vet and check for disease.", ['farm_owner', 'manager', 'agronomist']);
        }
    }

    private function beforeEventUpdate(int $id, array &$vals, int $farmId, array $user): void { unset($vals['event_type'], $vals['animal_id']); }

    private function rememberEvent(int $id): array { return $this->rowOf('animal_events', $id); }

    /** Deleting a death or sale entry that was a mistake puts the animal back on the books as alive. */
    private function afterEventDelete(int $id, array $vals, int $farmId, array $user, $memo = null): void {
        if (!$memo || !in_array($memo['event_type'], ['death', 'sold'], true) || empty($memo['animal_id'])) return;
        $o = $this->db->prepare("SELECT COUNT(*) FROM animal_events WHERE animal_id = ? AND event_type IN ('death','sold')"); $o->execute([$memo['animal_id']]);
        if ((int)$o->fetchColumn() === 0) $this->db->prepare("UPDATE animals SET status = 'alive' WHERE id = ?")->execute([$memo['animal_id']]);
    }

    // Treatments
    private function beforeTreatment(array &$vals, int $farmId, array $user): void {
        if (empty($vals['animal_id']) && empty($vals['species'])) $this->bad('Choose the animal, or name the group treated (for example "Goats").');
        if (!empty($vals['end_date']) && $vals['end_date'] < $vals['start_date']) $this->bad('The treatment cannot end before it starts.');
        if (!isset($vals['withdrawal_days'])) $vals['withdrawal_days'] = 0;
    }
    private function afterTreatment(int $id, array $vals, int $farmId, array $user): void {
        if (!empty($vals['medicine_item_id']) && !empty($vals['quantity_used']) && $vals['quantity_used'] > 0) {
            $this->deductStock((int)$vals['medicine_item_id'], (float)$vals['quantity_used'], $vals['start_date'], 'Used to treat: ' . mb_substr($vals['condition_name'], 0, 80) . " (treatment #{$id})", $user, $farmId);
        }
    }

    // Field scouting
    private function checkScout(array $v): void {
        if ((int)$v['plants_affected'] > (int)$v['plants_checked']) $this->bad('More plants are affected than were checked.');
    }
    private function checkScoutCreate(array &$vals, int $farmId, array $user): void {
        if (empty($vals['crop_id']) && !empty($vals['field_id'])) {
            require_once __DIR__ . '/../services/CropCycles.php';
            $vals['crop_id'] = CropCycles::cropOnField($this->db, (int)$vals['field_id'], $vals['scout_date'] ?? date('Y-m-d'));
        }
        $vals += ['plants_affected' => 0, 'severity' => 0];
        $this->checkScout($vals);
    }
    private function checkScoutUpdate(int $id, array &$vals, int $farmId, array $user): void { $this->checkScout(array_merge($this->rowOf('scouting_observations', $id), $vals)); }
    private function decorateScouting(array &$r): void {
        $inc = (int)$r['plants_checked'] > 0 ? (int)$r['plants_affected'] / (int)$r['plants_checked'] * 100 : 0;
        $r['incidence_pct'] = round($inc, 1);
        $r['level'] = ($inc >= 20 || (int)$r['severity'] >= 4) ? 'act' : (($inc >= 10 || (int)$r['severity'] === 3) ? 'watch' : 'ok');
    }
    private function afterScouting(int $id, array $vals, int $farmId, array $user): void {
        $row = $this->fetchRow(self::registry()['scouting'], $id);
        if ($row && $row['level'] === 'act' && in_array($row['category'], ['pest', 'disease', 'weed'], true)) {
            $this->notifyFarm($farmId, 'pest', "Scouting Alert: {$row['finding']} on {$row['field_name']} (" . $row['incidence_pct'] . "% of plants affected, severity {$row['severity']}). Consider treatment.", ['farm_owner', 'manager', 'agronomist']);
        }
    }

    // Harvest schedule
    private function checkPlan(array $v): void {
        if ($v['planned_end'] < $v['planned_start']) $this->bad('The harvest cannot end before it starts.');
        if ((float)$v['target_kg'] <= 0) $this->bad('Enter the amount you expect to harvest.');
    }
    private function checkPlanCreate(array &$vals, int $farmId, array $user): void {
        $this->checkPlan($vals);
        // Only a crop that will still be harvested can get a harvest plan (a Failed crop has no harvest)
        $st = $this->db->prepare('SELECT crop_name, status FROM crops WHERE id = ?'); $st->execute([$vals['crop_id']]);
        $crop = $st->fetch();
        if ($crop && $crop['status'] === 'failed') $this->bad("{$crop['crop_name']} is marked Failed, so there is no harvest to plan.");
    }
    private function checkPlanUpdate(int $id, array &$vals, int $farmId, array $user): void { $this->checkPlan(array_merge($this->rowOf('harvest_plans', $id), $vals)); }
    private function decoratePlan(array &$r): void {
        $w = [];
        if ((int)$r['equipment_clashes'] > 0) $w[] = $r['equipment_name'] . ' is also booked for another harvest in these dates.';
        if ($r['storage_free_kg'] !== null && (float)$r['storage_planned_kg'] > (float)$r['storage_free_kg']) {
            $w[] = 'Planned harvests going to ' . $r['warehouse_name'] . ' (' . number_format((float)$r['storage_planned_kg'], 0) . ' kg) are more than its free space (' . number_format(max(0, (float)$r['storage_free_kg']), 0) . ' kg).';
        }
        if ($r['crop_expected'] && abs((strtotime($r['planned_start']) - strtotime($r['crop_expected'])) / 86400) > 21 && in_array($r['status'], ['planned', 'in_progress'], true)) {
            $w[] = 'The crop was expected to be ready around ' . $r['crop_expected'] . ', which is more than three weeks from this plan.';
        }
        $r['warnings'] = $w;
        $r['days_until'] = (int)floor((strtotime($r['planned_start']) - strtotime('today')) / 86400);
    }

    // Grading and quality
    private function checkQuality(array $v): void {
        $sum = (float)($v['grade_a_pct'] ?? 0) + (float)($v['grade_b_pct'] ?? 0) + (float)($v['grade_c_pct'] ?? 0) + (float)($v['reject_pct'] ?? 0);
        if ($sum > 100.05) $this->bad('The grade percentages add up to ' . round($sum, 1) . '%; they cannot be more than 100%.');
    }
    private function checkQualityCreate(array &$vals, int $farmId, array $user): void { $this->checkQuality($vals); }
    private function checkQualityUpdate(int $id, array &$vals, int $farmId, array $user): void { $this->checkQuality(array_merge($this->rowOf('quality_checks', $id), $vals)); }
    /** The harvest carries the headline grade of its latest check. */
    private function gradeHarvest(int $harvestId): void {
        $q = $this->db->prepare('SELECT grade_a_pct a, grade_b_pct b, grade_c_pct c, reject_pct r FROM quality_checks WHERE harvest_id = ? ORDER BY check_date DESC, id DESC LIMIT 1');
        $q->execute([$harvestId]);
        $g = $q->fetch();
        if (!$g) return;
        $label = (float)$g['a'] >= 60 ? 'Grade A' : ((float)$g['a'] + (float)$g['b'] >= 60 ? 'Grade B' : ((float)$g['r'] >= 40 ? 'Reject' : 'Grade C'));
        $this->db->prepare('UPDATE harvests SET grade = ? WHERE id = ?')->execute([$label, $harvestId]);
    }
    private function afterQuality(int $id, array $vals, int $farmId, array $user): void { $this->gradeHarvest((int)$vals['harvest_id']); }
    private function afterQualityUpdate(int $id, array $vals, int $farmId, array $user): void { $this->gradeHarvest((int)$this->rowOf('quality_checks', $id)['harvest_id']); }
    private function decorateQuality(array &$r): void {
        $usable = (float)$r['grade_a_pct'] + (float)$r['grade_b_pct'] + (float)$r['grade_c_pct'];
        $r['usable_pct'] = round($usable, 1);
        $r['usable_kg'] = round((float)$r['harvested_kg'] * $usable / 100);
        $r['headline'] = (float)$r['grade_a_pct'] >= 60 ? 'Grade A' : ((float)$r['grade_a_pct'] + (float)$r['grade_b_pct'] >= 60 ? 'Grade B' : ((float)$r['reject_pct'] >= 40 ? 'Reject' : 'Grade C'));
    }

    // ── Computed values ──────────────────────────────────────────────────────

    private function decorateBudget(array &$r): void {
        $amount = (float)$r['amount'];
        $actual = (float)$r['actual'];
        $r['remaining'] = round($amount - $actual, 2);
        $r['pct_used'] = $amount > 0 ? round($actual / $amount * 100, 1) : 0;
        if ($r['type'] === 'expense') {
            $r['state'] = $r['pct_used'] > 100 ? 'Over budget' : ($r['pct_used'] >= 80 ? 'Close to limit' : 'On track');
        } else {
            $r['state'] = $r['pct_used'] >= 100 ? 'Target met' : 'In progress';
        }
    }

    private function decorateContract(array &$r): void {
        $qty = (float)($r['quantity_kg'] ?? 0);
        $r['progress_pct'] = $qty > 0 ? min(100, round((float)$r['delivered_kg'] / $qty * 100, 1)) : null;
        $r['days_left'] = !empty($r['end_date']) ? (int)floor((strtotime($r['end_date']) - strtotime('today')) / 86400) : null;
        $r['value'] = ($qty > 0 && $r['price_per_kg'] !== null) ? round($qty * (float)$r['price_per_kg'], 2) : null;
    }

    /** Straight-line depreciation from the purchase date (falls back to the day the record was made). */
    private function decorateAsset(array &$r): void {
        $cost = (float)$r['purchase_cost'];
        $salvage = min((float)$r['salvage_value'], $cost);
        $life = max(0.5, (float)$r['useful_life_years']);
        $from = $r['purchase_date'] ?: substr((string)$r['created_at'], 0, 10);
        $years = max(0, (time() - strtotime($from)) / (365.25 * 86400));
        $annual = ($cost - $salvage) / $life;
        $accum = min($cost - $salvage, $annual * $years);
        $r['annual_depreciation'] = round($annual, 2);
        $r['accumulated_depreciation'] = round($accum, 2);
        $r['book_value'] = round($cost - $accum, 2);
        $r['life_used_pct'] = round(min(100, $years / $life * 100), 1);
        $r['age_years'] = round($years, 1);
    }

    /** Plain reading of a soil test (rough guide values for common field crops). */
    private function decorateSoil(array &$r): void {
        $ph = $r['ph'];
        $r['ph_reading'] = $ph === null ? null : ((float)$ph < 5.5 ? 'Acidic (lime may help)' : ((float)$ph > 7.5 ? 'Alkaline' : 'Suitable for most crops'));
    }

    // ── Quotations: accept turns into a purchase order ───────────────────────

    private function decideQuotation(int $id, string $decision): void {
        $user = Middleware::authorize('quotations', 'update');
        $farmId = $this->guardRow($user, self::registry()['quotations'], $id);
        $stmt = $this->db->prepare('SELECT * FROM quotations WHERE id = ?');
        $stmt->execute([$id]);
        $q = $stmt->fetch();
        if (!in_array($q['status'], ['requested', 'received'], true)) {
            $this->sendError('INVALID_STATE', 'This quotation has already been decided.', 400);
        }
        if ($decision === 'reject') {
            $this->db->prepare("UPDATE quotations SET status = 'rejected' WHERE id = ?")->execute([$id]);
            Middleware::logAudit($user['id'], 'QUOTATION_REJECT', $id, "Rejected quotation {$id}");
        } else {
            if ((float)$q['unit_price'] <= 0) $this->sendError('VALIDATION_ERROR', 'Enter the quoted price before accepting.', 400);
            $total = round((float)$q['quantity'] * (float)$q['unit_price'], 2);
            $this->db->beginTransaction();
            $this->db->prepare("INSERT INTO purchase_orders (supplier_id, item_description, quantity, unit_cost, total, status, order_date, farm_id) VALUES (?, ?, ?, ?, ?, 'pending', CURDATE(), ?)")
                ->execute([$q['supplier_id'], $q['item_description'], $q['quantity'], $q['unit_price'], $total, $farmId]);
            $po = (int)$this->db->lastInsertId();
            $this->db->prepare("UPDATE quotations SET status = 'accepted', purchase_order_id = ? WHERE id = ?")->execute([$po, $id]);
            $this->db->commit();
            Middleware::logAudit($user['id'], 'QUOTATION_ACCEPT', $id, "Accepted quotation {$id}, purchase order {$po} raised");
        }
        $this->sendSuccess($this->fetchRow(self::registry()['quotations'], $id));
    }

    // ── Alert delivery preferences (each person controls their own) ──────────

    public function myPreferences(): void {
        $user = Middleware::authorize('my_preferences', 'view');
        $stmt = $this->db->prepare('SELECT email, phone, notify_email, notify_sms FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $r = $stmt->fetch();
        $this->sendSuccess([
            'email' => $r['email'], 'phone' => $r['phone'],
            'notify_email' => (bool)$r['notify_email'], 'notify_sms' => (bool)$r['notify_sms'],
            'sms_gateway_configured' => SMS_WEBHOOK_URL !== '',
        ]);
    }

    public function setMyPreferences(): void {
        $user = Middleware::authorize('my_preferences', 'update');
        $body = $this->getJsonBody();
        $email = !empty($body['notify_email']) ? 1 : 0;
        $sms = !empty($body['notify_sms']) ? 1 : 0;
        if ($sms) {
            $p = $this->db->prepare('SELECT phone FROM users WHERE id = ?');
            $p->execute([$user['id']]);
            if (!$p->fetchColumn()) $this->sendError('NO_PHONE', 'Add a phone number to your account before turning on SMS alerts.', 400);
        }
        $this->db->prepare('UPDATE users SET notify_email = ?, notify_sms = ? WHERE id = ?')->execute([$email, $sms, $user['id']]);
        Middleware::logAudit($user['id'], 'PREFERENCES_UPDATE', $user['id'], "Alert delivery: email={$email}, sms={$sms}");
        $this->myPreferences();
    }

    /** What was sent, to whom and whether it worked. Administrators only. */
    public function outbox(): void {
        Middleware::authorize('message_outbox', 'list');
        $this->sendSuccess($this->db->query('SELECT id, user_id, channel, recipient, subject, status, error, created_at, sent_at FROM message_outbox ORDER BY id DESC LIMIT 200')->fetchAll());
    }

    // ── Views that are not plain records ─────────────────────────────────────

    /** Stock valued at cost. Costs are kept in their own table so only finance roles ever see them. */
    public function inventoryValuation(): void {
        $user = Middleware::authorize('inventory_costs', 'list');
        $where = [$this->scopeWhere($user, 'i.farm_id')];
        if (!empty($_GET['farm_id'])) $where[] = 'i.farm_id = ' . (int)$_GET['farm_id'];
        if (!empty($_GET['category'])) { $where[] = 'i.category = ' . $this->db->quote($_GET['category']); }
        $stmt = $this->db->query("
            SELECT i.id, i.farm_id, fm.name AS farm_name, i.item_name, i.category, i.quantity, i.unit,
                   COALESCE(c.unit_cost, 0) AS unit_cost, ROUND(i.quantity * COALESCE(c.unit_cost, 0), 2) AS value,
                   (c.id IS NULL) AS cost_missing
            FROM inventory_items i JOIN farms fm ON fm.id = i.farm_id
            LEFT JOIN inventory_costs c ON c.item_id = i.id
            WHERE " . implode(' AND ', $where) . " ORDER BY value DESC, i.item_name ASC");
        $this->sendSuccess($stmt->fetchAll());
    }

    public function setItemCost(int $itemId): void {
        $user = Middleware::authorize('inventory_costs', 'update');
        $farmId = $this->guard($user, 'item', $itemId);
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['unit_cost']);
        if (!is_numeric($body['unit_cost']) || (float)$body['unit_cost'] < 0) $this->sendError('VALIDATION_ERROR', 'unit_cost must be zero or more.', 400);
        $this->db->prepare('INSERT INTO inventory_costs (farm_id, item_id, unit_cost) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE unit_cost = VALUES(unit_cost)')
            ->execute([$farmId, $itemId, round((float)$body['unit_cost'], 2)]);
        Middleware::logAudit($user['id'], 'INVENTORY_COST_SET', $itemId, "Unit cost set to " . round((float)$body['unit_cost'], 2));
        $this->sendSuccess(['item_id' => $itemId, 'unit_cost' => round((float)$body['unit_cost'], 2)]);
    }

    /** Forward calendar: what is due, when. Money events appear only for finance roles. */
    public function calendar(): void {
        $user = Middleware::authorize('calendar', 'view');
        $role = $user['role'];
        $from = !empty($_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-7 days'));
        $to = !empty($_GET['to']) ? $_GET['to'] : date('Y-m-d', strtotime('+60 days'));
        $farm = !empty($_GET['farm_id']) ? ' AND {c} = ' . (int)$_GET['farm_id'] : '';
        $ev = [];
        $add = function (string $sql, string $kind, string $label) use (&$ev) {
            foreach ($this->db->query($sql)->fetchAll() as $r) {
                $ev[] = ['date' => $r['d'], 'kind' => $kind, 'kind_label' => $label, 'title' => $r['title'], 'detail' => $r['detail'] ?? '', 'farm_name' => $r['farm_name'] ?? ''];
            }
        };
        $q = function (string $col) use ($user, $farm) { return $this->scopeWhere($user, $col) . str_replace('{c}', $col, $farm); };
        $range = function (string $col) use ($from, $to) { return "{$col} BETWEEN " . $this->db->quote($from) . ' AND ' . $this->db->quote($to); };

        if ($role !== 'accountant') {
            $add("SELECT r.due_date AS d, r.title, CONCAT(UCASE(LEFT(r.type,1)), SUBSTRING(r.type,2), COALESCE(CONCAT(' · ', c.crop_name), ''), COALESCE(CONCAT(' · ', f.name), '')) AS detail, fm.name AS farm_name
                  FROM reminders r JOIN farms fm ON fm.id = r.farm_id LEFT JOIN crops c ON c.id = r.crop_id LEFT JOIN fields f ON f.id = r.field_id
                  WHERE r.status = 'open' AND " . $q('r.farm_id') . ' AND ' . $range('r.due_date'), 'reminder', 'Reminder');
            $add("SELECT c.expected_harvest_date AS d, CONCAT('Harvest: ', c.crop_name) AS title, f.name AS detail, fm.name AS farm_name
                  FROM crops c JOIN fields f ON f.id = c.field_id JOIN farms fm ON fm.id = f.farm_id
                  WHERE c.status = 'growing' AND " . $q('f.farm_id') . ' AND ' . $range('c.expected_harvest_date'), 'harvest', 'Harvest');
            $add("SELECT c.planting_date AS d, CONCAT('Plant: ', c.crop_name) AS title, f.name AS detail, fm.name AS farm_name
                  FROM crops c JOIN fields f ON f.id = c.field_id JOIN farms fm ON fm.id = f.farm_id
                  WHERE c.status = 'planned' AND " . $q('f.farm_id') . ' AND ' . $range('c.planting_date'), 'planting', 'Planting');
            $add("SELECT v.next_due_date AS d, CONCAT('Vaccination: ', v.vaccine_name) AS title, CONCAT('Animal ', a.tag_number) AS detail, fm.name AS farm_name
                  FROM animal_vaccinations v JOIN animals a ON a.id = v.animal_id JOIN farms fm ON fm.id = a.farm_id
                  WHERE a.status = 'alive' AND " . Vaccinations::LATEST . " AND " . $q('a.farm_id') . ' AND ' . $range('v.next_due_date'), 'vaccination', 'Vaccination');
            $add("SELECT m.next_due_date AS d, CONCAT('Service: ', e.name) AS title, e.type AS detail, fm.name AS farm_name
                  FROM equipment_maintenance m JOIN equipment e ON e.id = m.equipment_id JOIN farms fm ON fm.id = e.farm_id
                  WHERE " . $q('e.farm_id') . ' AND ' . $range('m.next_due_date'), 'maintenance', 'Maintenance');
            $add("SELECT p.followup_date AS d, CONCAT('Follow-up: ', p.name) AS title, 'Pest / disease' AS detail, fm.name AS farm_name
                  FROM pest_disease_reports p LEFT JOIN fields f ON f.id = p.field_id LEFT JOIN animals a ON a.id = p.animal_id
                  JOIN farms fm ON fm.id = COALESCE(f.farm_id, a.farm_id)
                  WHERE p.resolved = 0 AND " . $q('COALESCE(f.farm_id, a.farm_id)') . ' AND ' . $range('p.followup_date'), 'pest', 'Pest follow-up');
            if ($role === 'worker') {
                $emp = Scope::employeeIds($user);
                if ($emp) {
                    $add("SELECT t.date AS d, t.description AS title, 'Your task' AS detail, fm.name AS farm_name FROM employee_tasks t JOIN employees e ON e.id = t.employee_id JOIN farms fm ON fm.id = e.farm_id
                          WHERE t.status = 'pending' AND t.employee_id IN (" . implode(',', $emp) . ') AND ' . $range('t.date'), 'task', 'Task');
                }
            } elseif (RBAC::allows($role, 'employee_tasks', 'list')) {
                $add("SELECT t.date AS d, t.description AS title, e.name AS detail, fm.name AS farm_name FROM employee_tasks t JOIN employees e ON e.id = t.employee_id JOIN farms fm ON fm.id = e.farm_id
                      WHERE t.status = 'pending' AND " . $q('e.farm_id') . ' AND ' . $range('t.date'), 'task', 'Task');
            }
        }
        if (RBAC::allows($role, 'invoices', 'list')) {
            $add("SELECT i.due_date AS d, CONCAT('Invoice due: ', i.invoice_number) AS title, CONCAT('Balance ', FORMAT(i.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = i.id), 0), 2)) AS detail, fm.name AS farm_name
                  FROM invoices i JOIN farms fm ON fm.id = i.farm_id
                  WHERE i.status IN ('sent','partial') AND i.amount - COALESCE((SELECT SUM(p.amount) FROM invoice_payments p WHERE p.invoice_id = i.id), 0) > 0.005 AND " . $q('i.farm_id') . ' AND ' . $range('i.due_date'), 'invoice', 'Invoice due');
        }
        if (RBAC::allows($role, 'contracts', 'list')) {
            $add("SELECT c.end_date AS d, CONCAT('Contract ends: ', c.title) AS title, c.contract_type AS detail, fm.name AS farm_name
                  FROM contracts c JOIN farms fm ON fm.id = c.farm_id WHERE c.status = 'active' AND " . $q('c.farm_id') . ' AND ' . $range('c.end_date'), 'contract', 'Contract');
        }
        usort($ev, function ($a, $b) { return strcmp($a['date'], $b['date']); });
        $this->sendSuccess($ev);
    }

    /** Task completion, attendance and review ratings per employee. Management only; no pay figures. */
    public function labourPerformance(): void {
        $user = Middleware::authorize('labour_performance', 'view');
        $from = !empty($_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-90 days'));
        $to = !empty($_GET['to']) ? $_GET['to'] : date('Y-m-d');
        $f = $this->db->quote($from); $t = $this->db->quote($to);
        $where = [$this->scopeWhere($user, 'e.farm_id')];
        if (!empty($_GET['farm_id'])) $where[] = 'e.farm_id = ' . (int)$_GET['farm_id'];
        $rows = $this->db->query("
            SELECT e.id, e.name, e.role, fm.name AS farm_name,
              (SELECT COUNT(*) FROM employee_tasks t WHERE t.employee_id = e.id AND t.date BETWEEN {$f} AND {$t}) AS tasks_total,
              (SELECT COUNT(*) FROM employee_tasks t WHERE t.employee_id = e.id AND t.status = 'done' AND t.date BETWEEN {$f} AND {$t}) AS tasks_done,
              (SELECT COUNT(*) FROM employee_attendance a WHERE a.employee_id = e.id AND a.status = 'present' AND a.date BETWEEN {$f} AND {$t}) AS days_present,
              (SELECT COUNT(*) FROM employee_attendance a WHERE a.employee_id = e.id AND a.status = 'half_day' AND a.date BETWEEN {$f} AND {$t}) AS days_half,
              (SELECT COUNT(*) FROM employee_attendance a WHERE a.employee_id = e.id AND a.status = 'absent' AND a.date BETWEEN {$f} AND {$t}) AS days_absent,
              (SELECT ROUND(AVG(r.rating), 1) FROM employee_reviews r WHERE r.employee_id = e.id) AS avg_rating,
              (SELECT r.rating FROM employee_reviews r WHERE r.employee_id = e.id ORDER BY r.review_date DESC, r.id DESC LIMIT 1) AS last_rating
            FROM employees e JOIN farms fm ON fm.id = e.farm_id
            WHERE " . implode(' AND ', $where) . " ORDER BY e.name")->fetchAll();
        foreach ($rows as &$r) {
            $r['completion_pct'] = (int)$r['tasks_total'] > 0 ? round($r['tasks_done'] / $r['tasks_total'] * 100) : null;
            $logged = (int)$r['days_present'] + (int)$r['days_half'] + (int)$r['days_absent'];
            $r['attendance_pct'] = $logged > 0 ? round(((int)$r['days_present'] + 0.5 * (int)$r['days_half']) / $logged * 100) : null;
        }
        unset($r);
        $this->sendSuccess(['from' => $from, 'to' => $to, 'employees' => $rows]);
    }

    /** How each supplier has performed: orders, how many were delivered, and how competitive their quotes were. */
    public function supplierPerformance(): void {
        $user = Middleware::authorize('supplier_performance', 'view');
        $where = [$this->scopeWhere($user, 's.farm_id')];
        if (!empty($_GET['farm_id'])) $where[] = 's.farm_id = ' . (int)$_GET['farm_id'];
        $rows = $this->db->query("
            SELECT s.id, s.name, s.category, s.rating, fm.name AS farm_name,
              (SELECT COUNT(*) FROM purchase_orders p WHERE p.supplier_id = s.id) AS orders,
              (SELECT COALESCE(SUM(p.total), 0) FROM purchase_orders p WHERE p.supplier_id = s.id) AS order_value,
              (SELECT COUNT(*) FROM purchase_orders p WHERE p.supplier_id = s.id AND p.status IN ('received','paid')) AS delivered,
              (SELECT COUNT(*) FROM quotations q WHERE q.supplier_id = s.id) AS quotes,
              (SELECT COUNT(*) FROM quotations q WHERE q.supplier_id = s.id AND q.status = 'accepted') AS quotes_won
            FROM suppliers s JOIN farms fm ON fm.id = s.farm_id WHERE " . implode(' AND ', $where) . " ORDER BY orders DESC, s.name")->fetchAll();
        foreach ($rows as &$r) {
            $r['delivery_pct'] = (int)$r['orders'] > 0 ? round($r['delivered'] / $r['orders'] * 100) : null;
            $r['quote_win_pct'] = (int)$r['quotes'] > 0 ? round($r['quotes_won'] / $r['quotes'] * 100) : null;
        }
        unset($r);
        $this->sendSuccess($rows);
    }
}
