<?php
/**
 * What-if scenarios: serves the baseline (the last N months of the farm's own income and costs) to the What-if page.
 * Money data, so it follows the same roles as the finance pages (owner, accountant, admin) and the same farm scope.
 */

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../services/WhatIf.php';

class WhatIfController extends BaseController {
    public function baseline(): void {
        $user = Middleware::authorize('whatif', 'view');
        $farm = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        if ($farm) $this->guardFarm($user, $farm);
        try {
            $this->sendSuccess(WhatIf::baseline($user, $farm, (int)($_GET['months'] ?? 12)));
        } catch (RuntimeException $e) {
            $this->sendError('VALIDATION_ERROR', $e->getMessage(), 400);
        }
    }
}
