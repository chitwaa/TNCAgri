<?php
/**
 * Turns a raw recommendation (template keys + numbers) into display text in the user's language.
 * Pure: no database, no network.
 */
require_once __DIR__ . '/Lang.php';

class AdvisorRender {
    public static function rec(array $r, string $lang = 'en'): array {
        $p = $r['params'];
        return [
            'id'               => $r['id'],
            'rule'             => $r['rule'],
            'category'         => $r['category'],
            'category_label'   => Lang::t('cat.' . $r['category'], [], $lang),
            'priority'         => $r['priority'],
            'priority_label'   => Lang::t('prio.' . $r['priority'], [], $lang),
            'title'            => Lang::t($r['title_key'], $p, $lang),
            'body'             => Lang::t($r['body_key'], $p, $lang),
            'why'              => array_map(function ($w) use ($lang) { return Lang::t($w[0], $w[1], $lang); }, $r['why']),
            'confidence'       => $r['confidence'],
            'confidence_label' => Lang::t('conf.' . $r['confidence'], [], $lang),
            'confidence_note'  => $r['conf_key'] ? Lang::t($r['conf_key'], [], $lang) : null,
            'farm_id'          => $r['farm_id'],
            'farm_name'        => $r['farm_name'],
            'field_id'         => $r['field_id'],
            'field_name'       => $r['field_name'],
            'actions'          => array_map(function ($a) use ($lang) {
                return ['label' => Lang::t($a['label_key'], [], $lang), 'url' => $a['url']];
            }, $r['actions']),
        ];
    }

    public static function all(array $recs, string $lang = 'en'): array {
        return array_map(function ($r) use ($lang) { return self::rec($r, $lang); }, $recs);
    }
}
