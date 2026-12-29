<?php
/**
 * Last modification date of the player.
 *
 * Scans player/ recursively and returns the newest file mtime, so the
 * "Updated: YYYY-MM-DD" line in the Options dialog changes by itself
 * whenever any player file is modified.
 *
 * Response: {"ts": <unix time>, "date": "YYYY-MM-DD" (UTC)}
 * The client formats ts into the visitor's local date.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

$dir = realpath(__DIR__ . '/../player');
$newest = 0;
if ($dir !== false && is_dir($dir)) {
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            $name = $file->getFilename();
            if ($name === '' || $name[0] === '.' || $name === 'Thumbs.db' || $name === 'desktop.ini') continue;
            $mt = $file->getMTime();
            if ($mt > $newest) $newest = $mt;
        }
    } catch (Exception $e) {
        // fall through to the error response below
    }
}

if ($newest <= 0) {
    http_response_code(500);
    echo json_encode(['error' => 'player files not found']);
    exit;
}

echo json_encode([
    'ts' => $newest,
    'date' => gmdate('Y-m-d', $newest),
]);
