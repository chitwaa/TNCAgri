<?php
/**
 * Thin client for Google's Gemini API (generateContent with function calling).
 *
 * The API key is read from the GEMINI_API_KEY environment variable or from api/.ai_key (a dot-file the web server never
 * serves, like .jwt_secret). It is only ever used here, on the server: it never reaches the browser.
 * Models are tried in order, so when one is busy (429/503) or retired (404) the next one answers.
 */

require_once __DIR__ . '/../config.php';

class AiUnavailable extends Exception {
    public string $reason;
    public function __construct(string $reason, string $message = '') { parent::__construct($message ?: $reason); $this->reason = $reason; }
}

final class GeminiService {
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';
    private const DEFAULT_MODELS = ['gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite'];

    public static function key(): ?string {
        $k = ffms_env('GEMINI_API_KEY');
        if (!$k) {
            $f = __DIR__ . '/../.ai_key';
            if (is_file($f)) $k = trim((string)file_get_contents($f));
        }
        return $k ? (string)$k : null;
    }

    public static function configured(): bool { return self::key() !== null; }

    public static function models(): array {
        $env = ffms_env('AI_MODELS');
        if ($env) { $m = array_values(array_filter(array_map('trim', explode(',', (string)$env)))); if ($m) return $m; }
        return self::DEFAULT_MODELS;
    }

    /**
     * Send one generateContent request. Returns ['data' => decoded response, 'model' => model that answered].
     * Throws AiUnavailable when no model can answer (no key, rejected key, quota, network).
     */
    public static function generate(array $body): array {
        $key = self::key();
        if (!$key) throw new AiUnavailable('not_configured', 'No AI key is configured on the server.');
        if (!function_exists('curl_init')) throw new AiUnavailable('no_curl', 'PHP curl is not enabled.');
        $lastReason = 'unavailable'; $lastMsg = 'The AI service did not answer.';
        foreach (self::models() as $model) {
            $ch = curl_init(self::ENDPOINT . rawurlencode($model) . ':generateContent');
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 8,
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) { $lastReason = 'network'; $lastMsg = 'Could not reach the AI service: ' . $err; continue; }
            $j = json_decode($raw, true);
            if ($code === 200 && is_array($j)) return ['data' => $j, 'model' => $model];
            $msg = is_array($j) ? ($j['error']['message'] ?? '') : '';
            error_log("FFMS AI: model {$model} answered HTTP {$code}: " . mb_substr($msg, 0, 200));
            if ($code === 401 || $code === 403) throw new AiUnavailable('key_rejected', 'The AI service rejected the API key.');
            if ($code === 400) throw new AiUnavailable('bad_request', 'The AI service could not process the request.');
            $lastReason = $code === 429 ? 'quota' : 'unavailable';
            $lastMsg = $code === 429 ? 'The AI service is busy or its free limit has been reached.' : 'The AI service is temporarily unavailable.';
            // 404 (model retired), 429 (quota), 5xx (busy): try the next model
        }
        throw new AiUnavailable($lastReason, $lastMsg);
    }
}
