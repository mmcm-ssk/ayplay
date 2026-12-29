<?php
/**
 * AY Player - serve tracks stored inside ZIP archives on the fly.
 *
 * Storage layout: any folder inside chiptunes/ may be replaced by a ZIP
 * archive named after it, e.g.  chiptunes/<Author>/<Section>/  ->
 * chiptunes/<Author>/<Section>.zip  (or  chiptunes/<Author>.zip  for the
 * whole author folder).  ZIP entries are stored relative to the folder.
 *
 * chiptunes/.htaccess rewrites every request for a file that does not exist
 * on disk to this script.  The script walks up the requested path looking for
 * the nearest matching <folder>.zip, streams the requested entry straight
 * from the archive (no extraction to disk) with ETag / Range support.
 */

// Path of the request relative to chiptunes/ (URL-decoded, '/'-separated)
$scriptName = str_replace('\\', '/', isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '');
$base = rtrim(dirname($scriptName), '/') . '/';
$uriPath = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);
$uriPath = rawurldecode($uriPath);

function ay_fail($code, $message)
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if (strncmp($uriPath, $base, strlen($base)) !== 0) {
    ay_fail(404, 'Not found');
}
$rel = substr($uriPath, strlen($base));
if ($rel === '' || strpos($rel, "\0") !== false) {
    ay_fail(404, 'Not found');
}

$segments = explode('/', $rel);
foreach ($segments as $segment) {
    // Reject empty, traversal and backslash path segments
    if ($segment === '' || $segment === '.' || $segment === '..' || strpos($segment, '\\') !== false) {
        ay_fail(404, 'Not found');
    }
}
$count = count($segments);
if ($count < 2) {
    ay_fail(404, 'Not found');
}

$root = __DIR__;
$foundZip = null;
$foundEntry = null;

// Walk up from the deepest folder: <dir>.zip holding the remaining path
for ($i = $count - 2; $i >= 0; $i--) {
    $zipRelDir = implode('/', array_slice($segments, 0, $i));
    $zipBaseName = $segments[$i];
    $entry = implode('/', array_slice($segments, $i + 1));
    $zipRel = ($zipRelDir === '' ? '' : $zipRelDir . '/') . $zipBaseName . '.zip';
    $zipAbs = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $zipRel);
    if (!is_file($zipAbs)) {
        continue;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipAbs) !== true) {
        continue;
    }
    // Normal entry, then archive where the folder itself is the top-level
    // directory (7-Zip / Explorer "add folder to archive" style), then
    // case-insensitive lookups.
    $candidates = array($entry, $zipBaseName . '/' . $entry);
    $idx = false;
    foreach ($candidates as $candidate) {
        $idx = $zip->locateName($candidate);
        if ($idx !== false) {
            break;
        }
    }
    if ($idx === false) {
        foreach ($candidates as $candidate) {
            $idx = $zip->locateName($candidate, ZipArchive::FL_NOCASE);
            if ($idx !== false) {
                break;
            }
        }
    }
    if ($idx !== false) {
        $stat = $zip->statIndex($idx);
        if ($stat && substr($stat['name'], -1) !== '/') {
            $foundZip = $zip;
            $foundEntry = $stat['name'];
            $foundStat = $stat;
            $foundZipAbs = $zipAbs;
            break;
        }
    }
    $zip->close();
}

if ($foundZip === null) {
    ay_fail(404, 'Not found');
}

$size = (int) $foundStat['size'];
$mtime = (int) $foundStat['mtime'];
$zipMtime = @filemtime($foundZipAbs);
if ($zipMtime && $zipMtime > $mtime) {
    $mtime = $zipMtime;
}
$etag = '"' . substr(md5($foundEntry . '|' . $size . '|' . $foundStat['crc'] . '|' . $mtime), 0, 24) . '"';

$ext = strtolower(pathinfo($foundEntry, PATHINFO_EXTENSION));
$contentType = ($ext === 'vt2') ? 'text/plain; charset=utf-8' : 'application/octet-stream';

header_remove('X-Powered-By');
header('Content-Type: ' . $contentType);
header('Accept-Ranges: bytes');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('Cache-Control: public, max-age=86400');
header('X-Track-Source: zip');

$ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : '';
if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag)) {
    $foundZip->close();
    http_response_code(304);
    exit;
}

// Single-range support: bytes=start-end | bytes=start- | bytes=-suffix
$start = 0;
$end = $size - 1;
$partial = false;
if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m)) {
    $rangeStart = $m[1];
    $rangeEnd = $m[2];
    if ($rangeStart === '' && $rangeEnd !== '') {
        $suffix = (int) $rangeEnd;
        if ($suffix > 0) {
            $start = max(0, $size - $suffix);
        }
        $partial = true;
    } elseif ($rangeStart !== '') {
        $start = (int) $rangeStart;
        if ($rangeEnd !== '') {
            $end = min($size - 1, (int) $rangeEnd);
        }
        $partial = true;
    }
    if ($partial && ($start > $end || $start >= $size)) {
        $foundZip->close();
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    if (!$partial) {
        $start = 0;
        $end = $size - 1;
    }
}

$length = $size > 0 ? ($end - $start + 1) : 0;
if ($partial) {
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
header('Content-Length: ' . $length);

if (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'HEAD') {
    $foundZip->close();
    exit;
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
set_time_limit(0);
ignore_user_abort(false);

$stream = $foundZip->getStream($foundEntry);
if (!$stream) {
    $foundZip->close();
    ay_fail(500, 'Failed to read archive entry');
}

$skip = $start;
$remaining = $length;
$chunkSize = 65536;
while ($skip > 0 && !feof($stream)) {
    $buf = fread($stream, min($chunkSize, $skip));
    if ($buf === false || $buf === '') {
        break;
    }
    $skip -= strlen($buf);
}
while ($remaining > 0 && !feof($stream)) {
    $buf = fread($stream, min($chunkSize, $remaining));
    if ($buf === false || $buf === '') {
        break;
    }
    echo $buf;
    $remaining -= strlen($buf);
    flush();
}
fclose($stream);
$foundZip->close();
