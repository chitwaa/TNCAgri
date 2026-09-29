<?php
/**
 * Typical growing requirements and benchmarks for common Zambian crops.
 *
 * These are GUIDE values (rounded, from general agronomy references for the region), used when a farm has no
 * history of its own. Every place that uses them says so, and a farm's own records always take priority.
 * They are aids to judgement, not agronomic prescriptions: local extension advice and soil tests come first.
 *
 *   family        crop family, for rotation (never plant the same family twice in a row on a field)
 *   water_mm      seasonal water need [min, max]
 *   temp_c        comfortable mean temperature [min, max]
 *   ph            suitable soil pH [min, max]
 *   days          days from sowing (or transplanting) to harvest
 *   plant_months  months (1-12) when planting normally works in central Zambia
 *   irrigated     needs irrigation in the dry season, or is grown mainly under irrigation
 *   yield_t_ha    typical yield for a reasonably managed farm; price_kg an indicative farm-gate price (ZMW)
 *   seed_kg_ha    seed needed per hectare (tomato and other transplanted crops: seed for the nursery)
 */
final class CropKnowledge {
    public static function all(): array {
        return [
            'Maize'        => ['family' => 'cereal',        'water_mm' => [500, 800], 'temp_c' => [18, 30], 'ph' => [5.5, 7.0], 'days' => 130, 'plant_months' => [11, 12, 1],       'irrigated' => false, 'yield_t_ha' => 5.0,  'price_kg' => 5.5,  'seed_kg_ha' => 25,  'spacing' => '75 x 25 cm'],
            'Soya beans'   => ['family' => 'legume',        'water_mm' => [450, 700], 'temp_c' => [20, 30], 'ph' => [5.8, 7.0], 'days' => 115, 'plant_months' => [11, 12, 1],       'irrigated' => false, 'yield_t_ha' => 2.2,  'price_kg' => 10.5, 'seed_kg_ha' => 80,  'spacing' => '45 x 5 cm'],
            'Groundnuts'   => ['family' => 'legume',        'water_mm' => [500, 700], 'temp_c' => [22, 30], 'ph' => [5.5, 7.0], 'days' => 120, 'plant_months' => [11, 12],          'irrigated' => false, 'yield_t_ha' => 1.6,  'price_kg' => 18,   'seed_kg_ha' => 100, 'spacing' => '45 x 10 cm'],
            'Sunflower'    => ['family' => 'sunflower',     'water_mm' => [500, 750], 'temp_c' => [18, 28], 'ph' => [6.0, 7.5], 'days' => 110, 'plant_months' => [11, 12, 1],       'irrigated' => false, 'yield_t_ha' => 1.8,  'price_kg' => 7,    'seed_kg_ha' => 8,   'spacing' => '90 x 30 cm'],
            'Sorghum'      => ['family' => 'cereal',        'water_mm' => [400, 600], 'temp_c' => [22, 32], 'ph' => [5.5, 7.5], 'days' => 110, 'plant_months' => [11, 12],          'irrigated' => false, 'yield_t_ha' => 2.5,  'price_kg' => 4.5,  'seed_kg_ha' => 10,  'spacing' => '75 x 15 cm'],
            'Sugar beans'  => ['family' => 'legume',        'water_mm' => [400, 600], 'temp_c' => [15, 27], 'ph' => [6.0, 7.0], 'days' => 90,  'plant_months' => [12, 1, 4, 5],      'irrigated' => false, 'yield_t_ha' => 1.4,  'price_kg' => 16,   'seed_kg_ha' => 90,  'spacing' => '45 x 10 cm'],
            'Tomatoes'     => ['family' => 'nightshade',    'water_mm' => [400, 600], 'temp_c' => [18, 28], 'ph' => [6.0, 6.8], 'days' => 100, 'plant_months' => [3, 4, 5, 6, 7, 8, 9],'irrigated' => true,  'yield_t_ha' => 45,   'price_kg' => 9.5,  'seed_kg_ha' => 0.3, 'spacing' => '100 x 40 cm'],
            'Onions'       => ['family' => 'allium',        'water_mm' => [350, 550], 'temp_c' => [12, 28], 'ph' => [6.0, 7.0], 'days' => 150, 'plant_months' => [4, 5, 6],          'irrigated' => true,  'yield_t_ha' => 30,   'price_kg' => 11,   'seed_kg_ha' => 4,   'spacing' => '30 x 8 cm'],
            'Cabbage'      => ['family' => 'brassica',      'water_mm' => [380, 500], 'temp_c' => [15, 24], 'ph' => [6.0, 7.0], 'days' => 90,  'plant_months' => [2, 3, 4, 5, 6, 7],  'irrigated' => true,  'yield_t_ha' => 40,   'price_kg' => 4.6,  'seed_kg_ha' => 0.4, 'spacing' => '60 x 45 cm'],
            'Rape'         => ['family' => 'brassica',      'water_mm' => [300, 450], 'temp_c' => [15, 28], 'ph' => [6.0, 7.5], 'days' => 40,  'plant_months' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], 'irrigated' => true, 'yield_t_ha' => 20, 'price_kg' => 5.8, 'seed_kg_ha' => 4, 'spacing' => '45 x 10 cm'],
            'Irish potato' => ['family' => 'nightshade',    'water_mm' => [500, 700], 'temp_c' => [15, 22], 'ph' => [5.0, 6.5], 'days' => 100, 'plant_months' => [4, 5, 6, 11],      'irrigated' => true,  'yield_t_ha' => 25,   'price_kg' => 8,    'seed_kg_ha' => 2000,'spacing' => '75 x 30 cm'],
            'Sweet potato' => ['family' => 'morning-glory', 'water_mm' => [500, 750], 'temp_c' => [20, 30], 'ph' => [5.5, 6.5], 'days' => 120, 'plant_months' => [11, 12, 1, 2],    'irrigated' => false, 'yield_t_ha' => 15,   'price_kg' => 6,    'seed_kg_ha' => 0,   'spacing' => '90 x 30 cm (vines)'],
            'Wheat'        => ['family' => 'cereal',        'water_mm' => [450, 650], 'temp_c' => [10, 25], 'ph' => [6.0, 7.5], 'days' => 120, 'plant_months' => [5, 6],             'irrigated' => true,  'yield_t_ha' => 6.0,  'price_kg' => 8,    'seed_kg_ha' => 120, 'spacing' => '20 cm rows'],
        ];
    }

    /** Case-insensitive lookup by crop name ("soya", "Soya beans" and "soybean" all resolve). */
    public static function find(string $name): ?array {
        $n = strtolower(trim($name));
        $alias = ['soya' => 'soya beans', 'soybean' => 'soya beans', 'soybeans' => 'soya beans', 'groundnut' => 'groundnuts', 'tomato' => 'tomatoes', 'onion' => 'onions',
                  'bean' => 'sugar beans', 'beans' => 'sugar beans', 'potato' => 'irish potato', 'potatoes' => 'irish potato'];
        $n = $alias[$n] ?? $n;
        foreach (self::all() as $k => $v) if (strtolower($k) === $n) return ['name' => $k] + $v;
        return null;
    }

    /** Family of a crop by name, or null when unknown. */
    public static function family(string $name): ?string {
        $c = self::find($name);
        return $c ? $c['family'] : null;
    }
}
