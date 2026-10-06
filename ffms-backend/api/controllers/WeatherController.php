<?php
/**
 * FFMS Weather Telemetry Controller
 * Database: MySQL 'ffms' (table: weather_logs)
 */

require_once __DIR__ . '/BaseController.php';
require_once __DIR__ . '/../services/WeatherService.php';

class WeatherController extends BaseController {

    public function getCurrentWeather(): void {
        $user = Middleware::authorize('weather', 'view');
        $farmId = $this->resolveFarmId($user, ['farm_id' => $_GET['farm_id'] ?? null]);

        $stmt = $this->db->prepare("
            SELECT * FROM weather_logs 
            WHERE farm_id = ? 
            ORDER BY date DESC, id DESC LIMIT 1
        ");
        $stmt->execute([$farmId]);
        $latest = $stmt->fetch();

        if ($latest) {
            $this->sendSuccess([
                'farm_id' => $farmId,
                'date' => $latest['date'],
                'temp_c' => (float)$latest['temp_c'],
                'humidity_pct' => (float)$latest['humidity_pct'],
                'rainfall_mm' => (float)$latest['rainfall_mm'],
                'source' => $latest['source'],
                'condition' => (float)$latest['rainfall_mm'] > 0 ? 'Rainy' : ((float)$latest['temp_c'] > 25 ? 'Sunny & Warm' : 'Mild & Clear')
            ]);
        } else {
            $this->sendSuccess([
                'farm_id' => $farmId,
                'date' => null,
                'temp_c' => null,
                'humidity_pct' => null,
                'rainfall_mm' => null,
                'source' => null,
                'condition' => null,
                'message' => 'No weather data available for this farm.'
            ]);
        }
    }

    /**
     * GET /weather/outlook — real forecast + last 10 days for a farm (Open-Meteo), with caching.
     * ?refresh=1 forces a fresh fetch. Falls back to the last saved forecast if the service is down.
     */
    public function outlook(): void {
        $user = Middleware::authorize('weather', 'view');
        $farmId = $this->resolveFarmId($user, ['farm_id' => $_GET['farm_id'] ?? null]);
        $f = $this->db->prepare("SELECT id, name, latitude, longitude FROM farms WHERE id = ?");
        $f->execute([$farmId]);
        $farm = $f->fetch();
        if (!$farm) $this->sendError('NOT_FOUND', 'Farm not found.', 404);
        $data = WeatherService::forFarm($farmId, $farm['latitude'], $farm['longitude'], !empty($_GET['refresh']));
        $plausible = ($farm['latitude'] === null || $farm['longitude'] === null) ? true : WeatherService::isPlausible($farm['latitude'], $farm['longitude']);
        $this->sendSuccess(['farm' => ['id' => (int)$farm['id'], 'name' => $farm['name'], 'latitude' => $farm['latitude'], 'longitude' => $farm['longitude']],
                            'location_plausible' => $plausible, 'region' => EXPECTED_REGION_NAME] + $data);
    }

    /**
     * GET /weather/now — what it is like at the farm right now, for the dashboard card (Open-Meteo, saved for 15 minutes).
     * Unlike /weather/current (the last figure someone logged, or yesterday's average) this changes through the day.
     * Always answers 200: when there is nothing live (no GPS position, service down and nothing saved) `available` is false
     * and `reason` says why, and the dashboard keeps showing the last logged reading.
     */
    public function now(): void {
        $user = Middleware::authorize('weather', 'view');
        $farmId = $this->resolveFarmId($user, ['farm_id' => $_GET['farm_id'] ?? null]);
        $f = $this->db->prepare("SELECT id, name, latitude, longitude FROM farms WHERE id = ?");
        $f->execute([$farmId]);
        $farm = $f->fetch();
        if (!$farm) $this->sendError('NOT_FOUND', 'Farm not found.', 404);
        $base = ['farm_id' => $farmId, 'farm_name' => $farm['name']];

        $w = WeatherService::forFarm($farmId, $farm['latitude'], $farm['longitude'], false, WeatherService::LIVE_TTL_SECONDS);
        if (empty($w['available'])) {
            $this->sendSuccess($base + ['available' => false, 'reason' => $w['reason'] ?? 'unavailable']);
        }

        $c = $w['current'] ?? [];
        $today = null;
        foreach ($w['daily'] ?? [] as $d) {
            if ($d['date'] === ($w['today'] ?? '')) { $today = $d; break; }
        }
        $this->sendSuccess($base + [
            'available'    => true,
            'stale'        => (bool)$w['stale'],
            'temp_c'       => $c['temp_c'] ?? null,
            'humidity_pct' => $c['humidity_pct'] ?? null,
            'wind_kmh'     => $c['wind_kmh'] ?? null,
            'precip_mm'    => $c['precip_mm'] ?? null,
            'weather_code' => $c['weather_code'] ?? null,
            'today'        => $today ? [
                'tmax' => $today['tmax'], 'tmin' => $today['tmin'], 'rain_mm' => $today['rain_mm'],
                'rain_prob' => $today['rain_prob'], 'wind_kmh' => $today['wind_kmh'],
            ] : null,
            'observed_at'  => $c['time'] ?? null,
            'age_minutes'  => max(0, (int)floor((time() - strtotime($w['fetched_at'])) / 60)),
            'source'       => 'open-meteo',
        ]);
    }

    /** Router alias */
    public function getCurrent(): void {
        $this->getCurrentWeather();
    }

    public function getForecast(): void {
        $user = Middleware::authorize('weather', 'view');
        $farmId = $this->resolveFarmId($user, ['farm_id' => $_GET['farm_id'] ?? null]);

        $stmt = $this->db->prepare("
            SELECT date, temp_c, humidity_pct, rainfall_mm, source
            FROM weather_logs
            WHERE farm_id = ?
            ORDER BY date DESC
            LIMIT 7
        ");
        $stmt->execute([$farmId]);
        $rows = array_reverse($stmt->fetchAll());

        $this->sendSuccess([
            'farm_id' => $farmId,
            'forecast' => $rows,
            'message' => empty($rows) ? 'No historical weather records to derive forecast.' : null
        ]);
    }

    /** Router alias */
    public function listLogs(): void {
        $this->getHistory();
    }

    /** Router alias */
    public function createLog(): void {
        $this->logWeather();
    }

    public function updateLog(int $id): void {
        $user = Middleware::authorize('weather', 'update');
        $this->guard($user, 'weather', $id);
        $body = $this->getJsonBody();

        $stmt = $this->db->prepare("SELECT id FROM weather_logs WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            $this->sendError('NOT_FOUND', 'Weather log not found.', 404);
        }

        $fields = [];
        $params = [];
        foreach (['date', 'rainfall_mm', 'temp_c', 'humidity_pct', 'source'] as $field) {
            if (array_key_exists($field, $body)) {
                $fields[] = "{$field} = ?";
                $params[] = $body[$field];
            }
        }
        if (empty($fields)) {
            $this->sendError('VALIDATION_ERROR', 'No fields to update.', 400);
        }
        $params[] = $id;
        $stmt = $this->db->prepare("UPDATE weather_logs SET " . implode(', ', $fields) . " WHERE id = ?");
        $stmt->execute($params);

        $stmt = $this->db->prepare("SELECT * FROM weather_logs WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch());
    }

    public function deleteLog(int $id): void {
        $user = Middleware::authorize('weather', 'delete');
        $this->guard($user, 'weather', $id);
        $stmt = $this->db->prepare("DELETE FROM weather_logs WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess(['message' => "Weather log {$id} deleted."]);
    }

    public function getHistory(): void {
        $user = Middleware::authorize('weather', 'history');
        $farmId = $this->resolveFarmId($user, ['farm_id' => $_GET['farm_id'] ?? null]);

        $stmt = $this->db->prepare("
            SELECT * FROM weather_logs 
            WHERE farm_id = ? 
            ORDER BY date DESC LIMIT 30
        ");
        $stmt->execute([$farmId]);
        $this->sendSuccess($stmt->fetchAll());
    }

    public function logWeather(): void {
        $user = Middleware::authorize('weather', 'create');
        $body = $this->getJsonBody();
        $this->validateRequired($body, ['farm_id', 'date']);

        $farmId = (int)$body['farm_id'];
        $this->guardFarm($user, $farmId);
        $date = $body['date'];
        $rain = isset($body['rainfall_mm']) ? (float)$body['rainfall_mm'] : 0.0;
        $temp = isset($body['temp_c']) ? (float)$body['temp_c'] : null;
        $hum = isset($body['humidity_pct']) ? (float)$body['humidity_pct'] : null;
        $source = in_array($body['source'] ?? '', ['manual', 'api']) ? $body['source'] : 'manual';

        $stmt = $this->db->prepare("
            INSERT INTO weather_logs (farm_id, date, rainfall_mm, temp_c, humidity_pct, source)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$farmId, $date, $rain, $temp, $hum, $source]);
        $id = (int)$this->db->lastInsertId();

        $stmt = $this->db->prepare("SELECT * FROM weather_logs WHERE id = ?");
        $stmt->execute([$id]);
        $this->sendSuccess($stmt->fetch(), 201);
    }
}
?>