<?php
/**
 * Loads .sql text into a database: splits it into statements and sends them in batches.
 *
 * Used by database/import_sql.php (putting the schema and demo data on a hosted database from a laptop) and by the
 * admin "reset demo data" action. Over the internet every statement is a round trip, so statements are joined into
 * batches of a few hundred KB; that turns about 800 round trips into a handful.
 *
 * Batching has one trap this class handles: PDO only reports an error from the FIRST statement of a multi-statement
 * query unless every result set is walked with nextRowset(), so a failure half-way through a batch would otherwise be
 * silently ignored and leave a half-loaded database.
 */
class SqlLoader {

    /** Split SQL text into statements on ';' that sit outside quotes and comments. */
    public static function statements(string $sql): Generator {
        if (substr($sql, 0, 3) === "\xEF\xBB\xBF") $sql = substr($sql, 3);                 // UTF-8 BOM
        $len = strlen($sql); $buf = ''; $i = 0;
        while ($i < $len) {
            $c = $sql[$i]; $n = $sql[$i + 1] ?? '';
            if ($c === "'" || $c === '"' || $c === '`') {                                  // quoted string / identifier
                $q = $c; $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '\\' && $q !== '`') { $j += 2; continue; }
                    if ($sql[$j] === $q) { if (($sql[$j + 1] ?? '') === $q) { $j += 2; continue; } break; }
                    $j++;
                }
                $buf .= substr($sql, $i, $j - $i + 1); $i = $j + 1; continue;
            }
            if (($c === '-' && $n === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n" || ($sql[$i + 2] ?? '') === "\r")) || $c === '#') {
                $e = strpos($sql, "\n", $i); $i = $e === false ? $len : $e + 1; continue;   // line comment
            }
            if ($c === '/' && $n === '*') {                                                // block comment; /*! ... */ is executable, keep it
                $e = strpos($sql, '*/', $i + 2); $e = $e === false ? $len - 2 : $e;
                if (($sql[$i + 2] ?? '') === '!') $buf .= substr($sql, $i, $e + 2 - $i);
                $i = $e + 2; continue;
            }
            if ($c === ';') { $s = trim($buf); $buf = ''; $i++; if ($s !== '') yield $s; continue; }
            $buf .= $c; $i++;
        }
        $s = trim($buf); if ($s !== '') yield $s;
    }

    /** The session settings every load needs (the same SQL mode the application itself runs with). */
    public static function prepare(PDO $pdo): void {
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->exec("SET time_zone='+00:00'");
    }

    /**
     * Run every statement of $sql. $batchBytes <= 0 sends one statement at a time (slow, but the error then names the
     * exact statement). Throws RuntimeException naming where it stopped. Returns the number of statements run.
     * $progress(int $done) is called after each batch.
     */
    public static function load(PDO $pdo, string $sql, int $batchBytes = 300000, ?callable $progress = null): int {
        $done = 0; $batch = []; $size = 0; $first = 1;
        $flush = function () use ($pdo, &$batch, &$size, &$done, &$first, $progress) {
            if (!$batch) return;
            try {
                if (count($batch) === 1) {
                    $pdo->exec($batch[0]);
                } else {
                    $st = $pdo->query(implode(";\n", $batch));
                    do { /* walking the result sets is what raises an error from a later statement */ } while ($st->nextRowset());
                    $st->closeCursor();
                }
            } catch (PDOException $e) {
                $where = count($batch) === 1 ? 'statement ' . $first : 'the batch of statements ' . $first . '-' . ($first + count($batch) - 1);
                throw new RuntimeException('Failed in ' . $where . ' (starts: ' . substr(preg_replace('/\s+/', ' ', $batch[0]), 0, 120) . '): ' . $e->getMessage(), 0, $e);
            }
            $done += count($batch); $first = $done + 1; $batch = []; $size = 0;
            if ($progress) $progress($done);
        };
        foreach (self::statements($sql) as $stmt) {
            $batch[] = $stmt; $size += strlen($stmt) + 2;
            if ($batchBytes <= 0 || $size >= $batchBytes) $flush();
        }
        $flush();
        return $done;
    }
}
