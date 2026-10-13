<?php
/**
 * Crop history: every growing cycle of a crop, compared, with an AI-assisted analysis grounded in the records.
 *   GET  /crop-history                     the crops on the person's farms, with how many cycles each has
 *   GET  /crop-history/cycles?crop=Maize   all cycles of that crop as figures, and the rule-based comparison
 *        &ids=1,2,3  only these cycles    &farm_id=  one farm
 *   POST /crop-history/analyse             { crop, ids?, farm_id?, refresh? }  the AI analysis (saved, and reused while the records are unchanged)
 *   GET  /crop-history/analyses?crop=      earlier analyses of a crop;  GET /crop-history/analyses/{id}  one of them
 * Costs are only included for roles that may see finance.
 */
require_once __DIR__ . '/../services/CropCycles.php';
require_once __DIR__ . '/../services/CropAnalysis.php';

class CropCycleController extends BaseController {

    private function scope(array $user): string {
        $s = $this->scopeWhere($user, 'f.farm_id');
        if (!empty($_GET['farm_id']) || !empty($this->getJsonBody()['farm_id'])) {
            $farm = (int)($_GET['farm_id'] ?? $this->getJsonBody()['farm_id']);
            $this->guardFarm($user, $farm);
            $s .= ' AND f.farm_id = ' . $farm;
        }
        return $s;
    }

    private function money(array $user): bool { return RBAC::allows($user['role'], 'finance_transactions', 'summary'); }

    private function ids($raw): ?array {
        if ($raw === null || $raw === '' || $raw === []) return null;
        $ids = array_values(array_filter(array_map('intval', is_array($raw) ? $raw : explode(',', (string)$raw))));
        return $ids ?: null;
    }

    public function crops(): void {
        $user = Middleware::authorize('crop_history', 'view');
        $this->sendSuccess(CropCycles::crops($this->db, $this->scope($user)));
    }

    public function cycles(): void {
        $user = Middleware::authorize('crop_history', 'view');
        $crop = trim((string)($_GET['crop'] ?? ''));
        if ($crop === '') $this->sendError('VALIDATION_ERROR', 'Choose a crop.', 400);
        $facts = CropCycles::facts($this->db, $this->scope($user), $crop, $this->ids($_GET['ids'] ?? null), $this->money($user));
        $this->sendSuccess(['facts' => $facts, 'comparison' => CropCycles::compare($facts), 'last_analysis' => $this->latest($facts['crop'], $user)]);
    }

    public function analyse(): void {
        $user = Middleware::authorize('crop_history', 'analyse');
        $b = $this->getJsonBody();
        $crop = trim((string)($b['crop'] ?? ''));
        if ($crop === '') $this->sendError('VALIDATION_ERROR', 'Choose a crop.', 400);
        $facts = CropCycles::facts($this->db, $this->scope($user), $crop, $this->ids($b['ids'] ?? null), $this->money($user));
        if (!$facts['cycles']) $this->sendError('NOT_FOUND', "No cycles of {$crop} are recorded on your farms.", 404);
        $cmp = CropCycles::compare($facts);

        // The same records give the same analysis: reuse it unless asked to run again
        $snapshot = $facts; unset($snapshot['generated_at']);
        $hash = hash('sha256', json_encode($snapshot));
        if (empty($b['refresh'])) {
            $s = $this->db->prepare('SELECT * FROM crop_cycle_analyses WHERE facts_hash = ? ORDER BY id DESC LIMIT 1');
            $s->execute([$hash]);
            if ($row = $s->fetch()) $this->sendSuccess($this->present($row, true));
        }
        $result = CropAnalysis::run($facts, $cmp);
        $result['cycles'] = array_map(function ($c) { return ['id' => $c['id'], 'label' => $c['label']]; }, $facts['cycles']);
        $result['cycles_with_yield'] = $cmp['cycles_with_yield'];
        $farm = !empty($b['farm_id']) ? (int)$b['farm_id'] : null;
        $this->db->prepare('INSERT INTO crop_cycle_analyses (crop_name, farm_id, cycle_ids, facts_hash, method, model, result, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$facts['crop'], $farm, implode(',', array_column($facts['cycles'], 'id')), $hash, $result['method'], $result['model'], json_encode($result, JSON_UNESCAPED_UNICODE), $user['id']]);
        $id = (int)$this->db->lastInsertId();
        Middleware::logAudit($user['id'], 'CROP_ANALYSIS', $id, "Analysed {$facts['crop']} (" . count($facts['cycles']) . " cycles, {$result['method']})");
        $s = $this->db->prepare('SELECT * FROM crop_cycle_analyses WHERE id = ?');
        $s->execute([$id]);
        $this->sendSuccess($this->present($s->fetch(), false), 201);
    }

    public function analyses(): void {
        $user = Middleware::authorize('crop_history', 'view');
        $crop = trim((string)($_GET['crop'] ?? ''));
        $rows = $this->visible($user, $crop);
        $this->sendSuccess(array_map(function ($r) { $x = $this->present($r, false); unset($x['result']); return $x; }, $rows));
    }

    public function analysis(int $id): void {
        $user = Middleware::authorize('crop_history', 'view');
        foreach ($this->visible($user, null) as $r) if ((int)$r['id'] === $id) $this->sendSuccess($this->present($r, false));
        $this->sendError('NOT_FOUND', 'That analysis was not found.', 404);
    }

    /** Analyses whose cycles are all on the person's farms (an analysis never shows another farm's figures). */
    private function visible(array $user, ?string $crop): array {
        $sql = 'SELECT a.*, u.name AS created_by_name FROM crop_cycle_analyses a LEFT JOIN users u ON u.id = a.created_by';
        $p = [];
        if ($crop) { $sql .= ' WHERE LOWER(a.crop_name) = LOWER(?)'; $p[] = $crop; }
        $s = $this->db->prepare($sql . ' ORDER BY a.id DESC LIMIT 50');
        $s->execute($p);
        $mine = $this->db->query('SELECT c.id FROM crops c JOIN fields f ON f.id = c.field_id WHERE ' . $this->scopeWhere($user, 'f.farm_id'))->fetchAll(PDO::FETCH_COLUMN);
        $mine = array_flip(array_map('intval', $mine));
        return array_values(array_filter($s->fetchAll(), function ($r) use ($mine) {
            foreach (explode(',', $r['cycle_ids']) as $id) if (!isset($mine[(int)$id])) return false;
            return true;
        }));
    }

    private function latest(string $crop, array $user): ?array {
        $rows = $this->visible($user, $crop);
        if (!$rows) return null;
        $x = $this->present($rows[0], false); unset($x['result']);
        return $x;
    }

    private function present(array $row, bool $cached): array {
        $result = json_decode($row['result'], true) ?: [];
        return ['id' => (int)$row['id'], 'crop' => $row['crop_name'], 'method' => $row['method'], 'model' => $row['model'], 'created_at' => $row['created_at'],
                'created_by_name' => $row['created_by_name'] ?? null, 'cycle_ids' => array_map('intval', explode(',', $row['cycle_ids'])), 'cached' => $cached, 'result' => $result];
    }
}
