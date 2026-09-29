<?php
/**
 * FFMS Advisor Controller
 *   GET  /advisor            recommendations for the user's farms (?farm_id, ?category, ?lang, ?limit, ?refresh=1)
 *   POST /advisor/feedback   "was this useful?" — evidence for evaluating and later improving the advisor
 */

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../advisor_core/Advisor.php';

class AdvisorController extends BaseController {

    public function index(): void {
        $user = Middleware::authorize('advisor', 'view');
        $farmId = !empty($_GET['farm_id']) ? (int)$_GET['farm_id'] : null;
        if ($farmId) {
            $this->guardFarm($user, $farmId);
        }
        $cats = ['irrigation', 'weather', 'spraying', 'disease', 'stock', 'harvest', 'data'];
        $category = in_array($_GET['category'] ?? '', $cats, true) ? $_GET['category'] : null;
        $lang = Lang::normalise($_GET['lang'] ?? null);
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));

        $result = Advisor::forUser($user, $farmId, $lang, $category, $limit, !empty($_GET['refresh']));
        $result['lang'] = $lang;
        $result['disclaimer'] = 'Suggestions based on your records and the weather forecast. They support your judgement and do not replace advice from a local agronomist or veterinarian.';
        $this->sendSuccess($result);
    }

    public function feedback(): void {
        $user = Middleware::authorize('advisor', 'feedback');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['rec_id', 'rule']);
        $farmId = !empty($body['farm_id']) ? (int)$body['farm_id'] : null;
        if ($farmId) {
            $this->guardFarm($user, $farmId);
        }
        $stmt = $this->db->prepare("INSERT INTO advisor_feedback (user_id, farm_id, rec_id, rule, helpful, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $user['id'], $farmId, mb_substr((string)$body['rec_id'], 0, 120), mb_substr((string)$body['rule'], 0, 60),
            !empty($body['helpful']) ? 1 : 0,
            !empty($body['note']) ? mb_substr(trim((string)$body['note']), 0, 255) : null,
        ]);
        $this->sendSuccess(['message' => 'Thanks — your feedback helps improve the advice.'], 201);
    }
}
