<?php
/**
 * Advisor i18n: keyed templates with {placeholders}, falling back to English per key.
 */
class Lang {
    private static array $cache = [];
    public const SUPPORTED = ['en', 'bem'];

    private static function load(string $lang): array {
        if (!isset(self::$cache[$lang])) {
            $file = __DIR__ . '/lang/' . $lang . '.php';
            self::$cache[$lang] = is_file($file) ? (require $file) : [];
        }
        return self::$cache[$lang];
    }

    public static function normalise(?string $lang): string {
        return in_array($lang, self::SUPPORTED, true) ? $lang : 'en';
    }

    /** Render one template. Numbers and YYYY-MM-DD dates in $params are formatted for display. */
    public static function t(string $key, array $params = [], string $lang = 'en'): string {
        $tpl = self::load($lang)[$key] ?? self::load('en')[$key] ?? $key;
        $out = preg_replace_callback('/\{(\w+)\}/', function ($m) use ($params, $lang) {
            if (!array_key_exists($m[1], $params)) return $m[0];
            return self::fmt($m[1], $params[$m[1]], $lang);
        }, $tpl);
        return $out;
    }

    private static function fmt(string $name, $v, string $lang): string {
        // Nested template: ['key' => 'when.in_days', 'n' => 3]
        if (is_array($v) && isset($v['key'])) {
            return self::t($v['key'], $v, $lang);
        }
        if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return self::date($v);
        }
        if (is_int($v) || is_float($v)) {
            if (substr($name, -4) === '_raw') return (string)$v;
            $abs = abs($v);
            $dec = (floor($v) == $v || $abs >= 100) ? 0 : 1;
            return number_format($v, $dec, '.', ',');
        }
        return (string)$v;
    }

    /** "Tue 23 Sep" */
    public static function date(string $ymd): string {
        $ts = strtotime($ymd);
        return $ts ? date('D j M', $ts) : $ymd;
    }
}
