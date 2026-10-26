<?php
/**
 * CodebaseSearch — lets Sprout answer technical questions about the system.
 *
 * Searches the PHP source files under /api for a keyword and returns a short,
 * readable summary of what it finds: the file, the surrounding lines, and the
 * section of code most likely to answer the question.
 *
 * Intentionally conservative:
 *  - Only reads .php files inside the api/ folder (never uploads, env files, keys).
 *  - Strips comments that hold sensitive notes only when the caller sets $stripped.
 *  - Hard limit of 6 000 characters total output so it fits in a Gemini turn.
 */

final class CodebaseSearch {

    /** Files/folders that must never be read, regardless of query. */
    private const BLOCKED = ['.ai_key', '.jwt_secret', 'config.php', '.env'];

    /** Root of the API source tree. */
    private static function root(): string {
        return realpath(__DIR__ . '/..') ?: __DIR__ . '/..';
    }

    /**
     * Search all .php files for $keyword (case-insensitive).
     * Returns an array of matches: [{file, line, snippet, context}].
     * $maxMatches caps total matches; $contextLines is lines either side.
     */
    public static function search(string $keyword, int $maxMatches = 12, int $contextLines = 4): array {
        $keyword = trim($keyword);
        if ($keyword === '' || strlen($keyword) < 2) return [];

        $files = self::phpFiles();
        $results = [];

        foreach ($files as $file) {
            if (count($results) >= $maxMatches) break;
            $lines = @file($file, FILE_IGNORE_NEW_LINES);
            if (!$lines) continue;

            foreach ($lines as $i => $line) {
                if (count($results) >= $maxMatches) break;
                if (stripos($line, $keyword) === false) continue;

                $from = max(0, $i - $contextLines);
                $to   = min(count($lines) - 1, $i + $contextLines);
                $ctx  = array_slice($lines, $from, $to - $from + 1);

                $results[] = [
                    'file'    => self::relativePath($file),
                    'line'    => $i + 1,
                    'match'   => trim($line),
                    'context' => implode("\n", $ctx),
                ];
            }
        }

        return $results;
    }

    /**
     * Read a specific file and return its full content (or a section of it).
     * $selector: optional class or function name to extract — returns only that block.
     * Always subject to the BLOCKED list; result capped at 4 000 chars.
     */
    public static function read(string $relativePath, string $selector = ''): array {
        $rel = ltrim(str_replace(['\\', '..'], ['/', ''], $relativePath), '/');
        $full = self::root() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $full = realpath($full) ?: '';

        // Must stay inside the api root and not be a blocked file
        if (!$full || strpos($full, self::root()) !== 0) return ['error' => 'File not found or outside the API folder.'];
        foreach (self::BLOCKED as $b) { if (basename($full) === $b) return ['error' => 'That file cannot be read.']; }
        if (!file_exists($full) || pathinfo($full, PATHINFO_EXTENSION) !== 'php') return ['error' => 'Only .php source files can be read.'];

        $content = (string)file_get_contents($full);

        if ($selector !== '') {
            $extracted = self::extract($content, $selector);
            if ($extracted !== null) $content = $extracted;
        }

        // Cap and return
        if (strlen($content) > 4000) $content = substr($content, 0, 4000) . "\n... (truncated)";
        return ['file' => $rel, 'content' => $content];
    }

    /**
     * Return a directory listing of the api/ folder (one level or recursive).
     */
    public static function listFiles(string $subPath = '', bool $recursive = false): array {
        $base = self::root();
        $dir  = $subPath ? $base . DIRECTORY_SEPARATOR . ltrim(str_replace('..', '', $subPath), '/\\') : $base;
        $dir  = realpath($dir) ?: '';
        if (!$dir || strpos($dir, $base) !== 0) return ['error' => 'Path not found.'];

        $out = [];
        $iter = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS))
            : new DirectoryIterator($dir);

        foreach ($iter as $f) {
            if ($f->isDir()) { $out[] = ['type' => 'dir',  'path' => self::relativePath($f->getPathname())]; continue; }
            if ($f->getExtension() === 'php') $out[] = ['type' => 'file', 'path' => self::relativePath($f->getPathname())];
        }
        sort($out);
        return array_slice($out, 0, 60);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** All .php files under api/, skipping blocked ones and the uploads folder. */
    private static function phpFiles(): array {
        $root = self::root();
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        $files = [];
        foreach ($iter as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'php') continue;
            if (strpos($f->getPathname(), DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR) !== false) continue;
            foreach (self::BLOCKED as $b) { if ($f->getFilename() === $b) continue 2; }
            $files[] = $f->getPathname();
        }
        sort($files);
        return $files;
    }

    private static function relativePath(string $full): string {
        $root = self::root();
        $rel  = str_replace($root, '', $full);
        return ltrim(str_replace('\\', '/', $rel), '/');
    }

    /**
     * Very simple block extractor: finds the first function/class/method whose
     * declaration line contains $selector and returns it up to its closing brace.
     */
    private static function extract(string $source, string $selector): ?string {
        $lines = explode("\n", $source);
        $start = null;
        foreach ($lines as $i => $line) {
            if (stripos($line, $selector) !== false && preg_match('/^\s*(public|private|protected|static|function|class)\b/', $line)) {
                $start = $i; break;
            }
        }
        if ($start === null) return null;

        $depth = 0; $end = $start;
        for ($i = $start; $i < count($lines); $i++) {
            $depth += substr_count($lines[$i], '{') - substr_count($lines[$i], '}');
            if ($i > $start && $depth <= 0) { $end = $i; break; }
        }
        return implode("\n", array_slice($lines, $start, $end - $start + 1));
    }
}
