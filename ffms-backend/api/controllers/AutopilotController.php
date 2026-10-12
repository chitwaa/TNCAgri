<?php
/**
 * The Autopilot page and "Ready for you": what the system did on its own, what it has prepared for people to confirm,
 * and the switches that govern it. The work itself is in services/Autopilot.php and services/AssistantActions.php.
 *
 *   GET  /autopilot                      status, recent activity, what is waiting
 *   POST /autopilot/run                  run a pass now (owners, managers, admins)
 *   POST /autopilot/tick                 a page noticed it is overdue: catch up in the background
 *   GET  /autopilot/cron?token=...       for an external scheduler (AUTOPILOT_TOKEN must be set)
 *   PUT  /autopilot/settings             the switches (administrators)
 *   POST /autopilot/events/{id}/undo     put back something it changed
 *   GET  /actions/inbox                  prepared work this person may confirm
 *   POST /actions/{id}/confirm|dismiss   one step;  POST /actions/plans/{id}/confirm|dismiss   a whole plan
 */

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../services/Autopilot.php';

class AutopilotController extends BaseController {

    public function status(): void {
        $user = Middleware::authorize('autopilot', 'view');
        $farmId = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        if ($farmId) $this->guardFarm($user, $farmId);
        $last = Autopilot::lastRun();
        if ($last && $user['role'] !== 'admin' && !empty($last['summary']['farms'])) {
            // Only the farms this person belongs to
            $mine = Scope::farmIds($user);
            $last['summary']['farms'] = array_values(array_filter($last['summary']['farms'], function ($f) use ($mine) { return $mine === null || in_array((int)$f['id'], $mine, true); }));
            unset($last['summary']['errors']);
        }
        $s = Autopilot::settings();
        $this->sendSuccess([
            'enabled' => (bool)(int)$s['autopilot_enabled'],
            'settings' => RBAC::allows($user['role'], 'autopilot', 'settings') ? $s : null,
            'can_run' => RBAC::allows($user['role'], 'autopilot', 'run'),
            'last_run' => $last, 'due' => Autopilot::isDue(),
            'scheduler' => ['cli' => 'php ffms-backend/api/cron/autopilot.php', 'token_set' => (string)ffms_env('AUTOPILOT_TOKEN') !== ''],
            'inbox' => AssistantActions::inbox($user, $farmId),
            'events' => Autopilot::events($user, $farmId, 60),
            'today' => $this->today($user, $farmId),
        ]);
    }

    /** Counts for the header: what it did in the last 24 hours on this person's farms. */
    private function today(array $user, ?int $farmId): array {
        $farms = Scope::farmIds($user);
        $sc = $farms === null ? '1=1' : ($farms ? 'farm_id IN (' . implode(',', $farms) . ')' : '1=0');
        if ($farmId) $sc .= ' AND farm_id = ' . (int)$farmId;
        $out = ['acted' => 0, 'prepared' => 0, 'alerted' => 0];
        foreach ($this->db->query("SELECT kind, COUNT(*) n FROM autopilot_events WHERE created_at >= NOW() - INTERVAL 1 DAY AND {$sc} GROUP BY kind")->fetchAll() as $r) {
            if (isset($out[$r['kind']])) $out[$r['kind']] = (int)$r['n'];
        }
        $c = $this->db->query("SELECT COUNT(*) FROM assistant_actions WHERE source = 'autopilot' AND status = 'done' AND decided_at >= NOW() - INTERVAL 1 DAY AND {$sc}")->fetchColumn();
        $out['confirmed'] = (int)$c;
        return $out;
    }

    public function runNow(): void {
        $user = Middleware::authorize('autopilot', 'run');
        $admin = $user['role'] === 'admin';
        $r = Autopilot::run('manual', (int)$user['id'], !$admin, $admin ? null : (Scope::farmIds($user) ?? []));
        if (!$admin) { try { (new NotificationController())->generateSystemAlerts($user); } catch (Throwable $e) {} }
        if (isset($r['skipped'])) $this->sendError('AUTOPILOT_BUSY', $r['skipped'], 409);
        $this->sendSuccess($r);
    }

    /** Called by a page when the bell says the Autopilot is overdue. Cheap when it is not. */
    public function tick(): void {
        Middleware::authorize('autopilot', 'view');
        if (!Autopilot::isDue()) $this->sendSuccess(['ran' => false]);
        $r = Autopilot::run('page', null, true);
        $this->sendSuccess(['ran' => !isset($r['skipped'])] + $r);
    }

    /** For an external scheduler (cron-job.org, Render cron, a router). Needs AUTOPILOT_TOKEN; compared in constant time. */
    public function cron(): void {
        $token = (string)ffms_env('AUTOPILOT_TOKEN');
        $given = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_AUTOPILOT_TOKEN'] ?? ''));
        if ($token === '' || !hash_equals($token, $given)) $this->sendError('FORBIDDEN', 'Not allowed.', 403);
        $this->sendSuccess(Autopilot::run('scheduler', null, false));
    }

    public function updateSettings(): void {
        $user = Middleware::authorize('autopilot', 'settings');
        try { $s = Autopilot::saveSettings($this->getJsonBody(), (int)$user['id']); }
        catch (RuntimeException $e) { $this->sendError('VALIDATION_ERROR', $e->getMessage(), 400); }
        Middleware::logAudit($user['id'], 'AUTOPILOT_SETTINGS', null, 'Autopilot settings changed: ' . json_encode($s));
        $this->sendSuccess($s);
    }

    public function undo(int $id): void {
        $user = Middleware::authorize('autopilot', 'view');
        try { $this->sendSuccess(Autopilot::undo($user, $id)); }
        catch (RuntimeException $e) { $this->sendError('UNDO_FAILED', $e->getMessage(), 400); }
    }

    // ── Prepared work ────────────────────────────────────────────────────────

    public function inbox(): void {
        $user = Middleware::authorize('prepared_actions', 'list');
        $farmId = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        $this->sendSuccess(AssistantActions::inbox($user, $farmId));
    }

    public function decide(int $id, string $what): void {
        $user = Middleware::authorize('prepared_actions', 'decide');
        $b = $this->getJsonBody();
        try {
            $this->sendSuccess($what === 'confirm' ? AssistantActions::confirm($user, $id, (array)($b['override'] ?? [])) : AssistantActions::cancel($user, $id));
        } catch (RuntimeException $e) { $this->sendError('ACTION_FAILED', $e->getMessage(), 400); }
    }

    public function decidePlan(int $planId, string $what): void {
        $user = Middleware::authorize('prepared_actions', 'decide');
        $b = $this->getJsonBody();
        try {
            $this->sendSuccess($what === 'confirm' ? AssistantActions::confirmPlan($user, $planId, (array)($b['overrides'] ?? [])) : AssistantActions::cancelPlan($user, $planId));
        } catch (RuntimeException $e) { $this->sendError('ACTION_FAILED', $e->getMessage(), 400); }
    }
}
