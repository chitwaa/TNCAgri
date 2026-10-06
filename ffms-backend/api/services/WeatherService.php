<?php
/**
 * FFMS Weather Service — Open-Meteo (free, no API key).
 *
 *  - fetches 10 past days + 7 forecast days of daily weather for a farm's coordinates
 *  - caches the result per farm (3 hours) so pages don't hit the network on every load
 *  - if the service is unreachable it serves the last cached forecast marked stale, and backs off
 *    for 10 minutes instead of stalling every request
 *  - writes each observed past day into weather_logs (source 'api'), building the historical
 *    record that seasonal analysis and any future ML will need
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../config.php';

class WeatherService {
    const TTL_SECONDS      = 10800;  // 3 hours
    const LIVE_TTL_SECONDS = 900;    // 15 minutes: how old "current conditions" may be before the dashboard asks again
    const RETRY_AFTER_FAIL = 600;    // 10 minutes
    const PAST_DAYS        = 10;
    const FORECAST_DAYS    = 7;

    private const URL = 'https://api.open-meteo.com/v1/forecast';

    /**
     * @param int $ttl how old the saved forecast may be before it is fetched again (the dashboard asks for fresher current conditions)
     * @return array{available:bool, reason?:string, ...}  Always returns an array; never throws.
     */
    public static function forFarm(int $farmId, $lat, $lng, bool $force = false, int $ttl = self::TTL_SECONDS): array {
        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return ['available' => false, 'reason' => 'no_coordinates'];
        }
        $lat = (float)$lat;
        $lng = (float)$lng;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return ['available' => false, 'reason' => 'bad_coordinates'];
        }

        $db = getDbConnection();
        $row = $db->prepare("SELECT fetched_at, retry_after, payload FROM weather_cache WHERE farm_id = ?");
        $row->execute([$farmId]);
        $cache = $row->fetch();
        $now = time();

        $cached = ($cache && $cache['payload']) ? json_decode($cache['payload'], true) : null;
        $fresh = $cached && (strtotime($cache['fetched_at']) + $ttl > $now);
        $backingOff = $cache && $cache['retry_after'] && strtotime($cache['retry_after']) > $now;

        if ($fresh && !$force) {
            return self::wrap($cached, $cache['fetched_at'], false);
        }
        if ($backingOff && !$force) {
            return $cached ? self::wrap($cached, $cache['fetched_at'], true) : ['available' => false, 'reason' => 'service_unreachable'];
        }

        $data = self::fetch($lat, $lng);
        if ($data === null) {
            $retry = date('Y-m-d H:i:s', $now + self::RETRY_AFTER_FAIL);
            $up = $db->prepare("
                INSERT INTO weather_cache (farm_id, fetched_at, retry_after, payload) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE retry_after = VALUES(retry_after)
            ");
            $up->execute([$farmId, $cache['fetched_at'] ?? date('Y-m-d H:i:s', 0), $retry, $cache['payload'] ?? null]);
            return $cached ? self::wrap($cached, $cache['fetched_at'], true) : ['available' => false, 'reason' => 'service_unreachable'];
        }

        $fetchedAt = date('Y-m-d H:i:s');
        $up = $db->prepare("
            INSERT INTO weather_cache (farm_id, fetched_at, retry_after, payload) VALUES (?, ?, NULL, ?)
            ON DUPLICATE KEY UPDATE fetched_at = VALUES(fetched_at), retry_after = NULL, payload = VALUES(payload)
        ");
        $up->execute([$farmId, $fetchedAt, json_encode($data)]);
        // Never save observations for implausible coordinates: it would pollute the farm's history with another place's weather
        if (self::isPlausible($lat, $lng)) {
            self::recordObservations($farmId, $data);
        }
        return self::wrap($data, $fetchedAt, false);
    }

    /** Is this position inside the region the system is deployed in? (Always true if the check is disabled.) */
    public static function isPlausible($lat, $lng): bool {
        if (!defined('EXPECTED_REGION_ENABLED') || !EXPECTED_REGION_ENABLED) return true;
        [$latMin, $latMax, $lngMin, $lngMax] = EXPECTED_REGION_BBOX;
        return (float)$lat >= $latMin && (float)$lat <= $latMax && (float)$lng >= $lngMin && (float)$lng <= $lngMax;
    }

    private static function wrap(array $data, string $fetchedAt, bool $stale): array {
        return $data + [
            'available'  => true,
            'source'     => 'open-meteo',
            'fetched_at' => $fetchedAt,
            'stale'      => $stale,
        ];
    }

    private static function fetch(float $lat, float $lng): ?array {
        $query = http_build_query([
            'latitude'  => $lat,
            'longitude' => $lng,
            'current'   => 'temperature_2m,relative_humidity_2m,wind_speed_10m,precipitation,weather_code',
            'daily'     => 'temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,wind_speed_10m_max,et0_fao_evapotranspiration,relative_humidity_2m_mean',
            'past_days' => self::PAST_DAYS,
            'forecast_days' => self::FORECAST_DAYS,
            'timezone'  => 'auto',
        ]);
        $ch = curl_init(self::URL . '?' . $query);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => 'FFMS-Farm-Management/1.0',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            error_log("FFMS weather: Open-Meteo request failed (HTTP {$code})");
            return null;
        }
        $j = json_decode($body, true);
        if (!isset($j['daily']['time'], $j['current'])) {
            return null;
        }

        $today = date('Y-m-d');
        $d = $j['daily'];
        $daily = [];
        foreach ($d['time'] as $i => $date) {
            $daily[] = [
                'date'      => $date,
                'is_past'   => $date < ($j['current']['time'] ? substr($j['current']['time'], 0, 10) : $today),
                'tmax'      => self::n($d['temperature_2m_max'][$i] ?? null),
                'tmin'      => self::n($d['temperature_2m_min'][$i] ?? null),
                'rain_mm'   => self::n($d['precipitation_sum'][$i] ?? null),
                'rain_prob' => self::n($d['precipitation_probability_max'][$i] ?? null),
                'wind_kmh'  => self::n($d['wind_speed_10m_max'][$i] ?? null),
                'et0_mm'    => self::n($d['et0_fao_evapotranspiration'][$i] ?? null),
                'rh_mean'   => self::n($d['relative_humidity_2m_mean'][$i] ?? null),
            ];
        }
        return [
            'timezone' => $j['timezone'] ?? null,
            'today'    => substr($j['current']['time'], 0, 10),
            'current'  => [
                'time'         => $j['current']['time'] ?? null,    // the farm's own clock (timezone=auto), e.g. 2026-10-06T19:45
                'weather_code' => isset($j['current']['weather_code']) ? (int)$j['current']['weather_code'] : null,
                'temp_c'       => self::n($j['current']['temperature_2m'] ?? null),
                'humidity_pct' => self::n($j['current']['relative_humidity_2m'] ?? null),
                'wind_kmh'     => self::n($j['current']['wind_speed_10m'] ?? null),
                'precip_mm'    => self::n($j['current']['precipitation'] ?? null),
            ],
            'daily' => $daily,
        ];
    }

    private static function n($v): ?float {
        return $v === null ? null : (float)$v;
    }

    /** Save completed days as observations so the farm builds its own weather history. */
    private static function recordObservations(int $farmId, array $data): void {
        try {
            $db = getDbConnection();
            $exists = $db->prepare("SELECT 1 FROM weather_logs WHERE farm_id = ? AND date = ? AND source = 'api' LIMIT 1");
            $ins = $db->prepare("INSERT INTO weather_logs (farm_id, date, rainfall_mm, temp_c, humidity_pct, source) VALUES (?, ?, ?, ?, ?, 'api')");
            foreach ($data['daily'] as $day) {
                if (!$day['is_past'] || $day['tmax'] === null || $day['tmin'] === null) continue;
                $exists->execute([$farmId, $day['date']]);
                if ($exists->fetchColumn()) continue;
                $ins->execute([$farmId, $day['date'], $day['rain_mm'], round(($day['tmax'] + $day['tmin']) / 2, 1), $day['rh_mean']]);
            }
        } catch (Throwable $e) {
            error_log('FFMS weather: could not store observations: ' . $e->getMessage());
        }
    }
}
