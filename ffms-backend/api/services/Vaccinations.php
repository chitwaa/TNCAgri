<?php
/**
 * Vaccination history: what every screen and alert agrees on.
 *
 * Each record is one dose given to one animal. When the same vaccine is given again, the newer record replaces the
 * older one's "next due" date: only the LATEST dose of each vaccine says when the next one is due. Alerts, the calendar,
 * the animal list and the profile all use that rule, so a booster that was already given never shows as due.
 */
class Vaccinations {
    /**
     * SQL condition (on alias v) that holds for the latest dose of its vaccine for its animal. Vaccine names are
     * compared without regard to letter case, as the unique key on (animal_id, vaccine_name, date) does.
     */
    public const LATEST = "NOT EXISTS (SELECT 1 FROM animal_vaccinations vl
                             WHERE vl.animal_id = v.animal_id AND LOWER(vl.vaccine_name) = LOWER(v.vaccine_name)
                               AND (vl.date > v.date OR (vl.date = v.date AND vl.id > v.id)))";

    /** The next doses an animal is due for: [['vaccine_name', 'target_disease', 'next_due_date', 'days'], ...], soonest first. */
    public static function schedule(PDO $db, int $animalId): array {
        $s = $db->prepare("SELECT v.vaccine_name, v.target_disease, v.next_due_date, DATEDIFF(v.next_due_date, CURDATE()) AS days
                           FROM animal_vaccinations v
                           WHERE v.animal_id = ? AND v.next_due_date IS NOT NULL AND " . self::LATEST . "
                           ORDER BY v.next_due_date");
        $s->execute([$animalId]);
        return array_map(function ($r) { $r['days'] = (int)$r['days']; return $r; }, $s->fetchAll());
    }
}
