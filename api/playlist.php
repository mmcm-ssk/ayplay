<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

$chiptunesDir = realpath(dirname(__DIR__) . '/chiptunes');
$action = $_GET['action'] ?? '';

// Beeper map: precomputed offline (scripts/scan-beeper-ay.js) — file -> 1 when ALL subsongs are beeper
$beeperMapFile = __DIR__ . '/ay_beeper_map.json';
$beeperMap = is_file($beeperMapFile) ? (json_decode(file_get_contents($beeperMapFile), true) ?: []) : [];
// Sample (digi voice) map: precomputed offline (scripts/build-beeper-cache.js)
$sampleMapFile = __DIR__ . '/ay_sample_map.json';
$sampleMap = is_file($sampleMapFile) ? (json_decode(file_get_contents($sampleMapFile), true) ?: []) : [];

// ---------------------------------------------------------------------------
// Virtual files: folders in chiptunes/ may be stored as <folder>.zip archives.
// Entries inside those archives are scanned as if they were real files: each
// entry gets a virtual path (<real folder>/<entry>) registered here, and the
// content helpers below read it from the archive instead of the filesystem.
// chiptunes/_serve.php uses the same layout to stream a track on request.
// ---------------------------------------------------------------------------
$GLOBALS['_ayZipVirtual'] = []; // virtual path => [zipPath, entryName]
$GLOBALS['_ayZipHandles'] = []; // zipPath => ZipArchive|null

function _ay_zip_handle($zipPath) {
    if (!array_key_exists($zipPath, $GLOBALS['_ayZipHandles'])) {
        $zip = class_exists('ZipArchive') ? new ZipArchive() : null;
        $GLOBALS['_ayZipHandles'][$zipPath] = ($zip && $zip->open($zipPath) === true) ? $zip : null;
    }
    return $GLOBALS['_ayZipHandles'][$zipPath];
}

function _ay_is_virtual($path) {
    return isset($GLOBALS['_ayZipVirtual'][$path]);
}

function _ay_read_content($path) {
    if (isset($GLOBALS['_ayZipVirtual'][$path])) {
        $ref = $GLOBALS['_ayZipVirtual'][$path];
        $zip = _ay_zip_handle($ref[0]);
        return $zip ? $zip->getFromName($ref[1]) : false;
    }
    return @file_get_contents($path);
}

// Maps may have been built from an older chiptunes/ folder layout, so a file
// moved between sections can still be found by its basename. Only use the
// basename fallback when every matching map entry has the same value.
function _ay_map_lookup($map, $mapId, $relative) {
    $relative = str_replace('\\', '/', $relative);
    if (array_key_exists($relative, $map)) return $map[$relative];
    if (!isset($GLOBALS['_ayMapBase'][$mapId])) {
        $idx = [];
        foreach ($map as $k => $v) {
            $b = basename(str_replace('\\', '/', $k));
            $idx[$b][] = $v;
        }
        $GLOBALS['_ayMapBase'][$mapId] = $idx;
    }
    $base = basename($relative);
    if (!isset($GLOBALS['_ayMapBase'][$mapId][$base])) return null;
    $vals = $GLOBALS['_ayMapBase'][$mapId][$base];
    $first = $vals[0];
    foreach ($vals as $v) {
        if ($v !== $first) return null;
    }
    return $first;
}

// Try writable location for cache
$cacheDir = is_writable(__DIR__) ? __DIR__ : sys_get_temp_dir();
$cacheFile = $cacheDir . '/ayPlayer_playlist' . ($action === 'all' ? '_all' : '') . '.v2.cache.json';
$cacheTsFile = $cacheDir . '/ayPlayer_playlist_ts';
$beeperMapMtime = is_file($beeperMapFile) ? filemtime($beeperMapFile) : 0;
$sampleMapMtime = is_file($sampleMapFile) ? filemtime($sampleMapFile) : 0;
$srcMtime = @filemtime(__FILE__) ?: 0;
$mapsMtime = max($beeperMapMtime, $sampleMapMtime, $srcMtime);

// Fast check: is cache valid? Compare newest mtime in chiptunes vs cache mtime
function getNewestMtime($dir) {
    $newest = filemtime($dir);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $file) {
        $mt = $file->getMTime();
        if ($mt > $newest) $newest = $mt;
    }
    return $newest;
}

clearstatcache(true, $cacheFile);
if (file_exists($cacheFile) && filesize($cacheFile) > 0) {
    $cacheMtime = filemtime($cacheFile);
    // Fast path: if chiptunes dir mtime <= cache mtime AND beeper map is not newer,
    // cache is fresh (no file was added/modified/deleted since cache was created)
    if ($mapsMtime <= $cacheMtime && filemtime($chiptunesDir) <= $cacheMtime) {
        readfile($cacheFile);
        return;
    }
    // Slow path: dir or beeper map changed, check if dependency is actually newer
    $newest = getNewestMtime($chiptunesDir);
    if ($mapsMtime > $newest) $newest = $mapsMtime;
    if ($newest <= $cacheMtime) {
        // Touch the cache to extend its life without regenerating
        touch($cacheFile);
        readfile($cacheFile);
        return;
    }
}

function _isPt3Ts($name) {
    return stripos($name, '[ts]') !== false || stripos($name, '_ts') !== false;
}

function _detectPt3TsByContent($fullPath) {
    if (_ay_is_virtual($fullPath)) {
        // Entry inside a ZIP archive: read the whole file and keep its tail.
        $all = _ay_read_content($fullPath);
        if ($all === false || strlen($all) < 22) return 0;
        $len = strlen($all);
        $start = max(0, $len - 260);
        $data = substr($all, $start);
    } else {
        if (!file_exists($fullPath) || filesize($fullPath) < 22) return 0;
        // Read only the tail of the file: TS tags live in the last ~220 bytes.
        $len = filesize($fullPath);
        $start = max(0, $len - 260);
        $fp = @fopen($fullPath, 'rb');
        if (!$fp) return 0;
        fseek($fp, $start);
        $data = fread($fp, 260);
        fclose($fp);
    }
    $dataLen = strlen($data);

    // Primary: check fixed footer at len - 22
    $tagOffset = $len - 22 - $start;
    $tag = substr($data, $tagOffset + 18, 4);
    if ($tag === '02TS') {
        $s1 = unpack('v', substr($data, $tagOffset + 10, 2))[1];
        $s2 = unpack('v', substr($data, $tagOffset + 16, 2))[1];
        if ($s1 + $s2 + 16 === $len && $s1 > 100 && $s2 > 6) return 2;
    } elseif ($tag === '03TS') {
        $s0 = unpack('v', substr($data, $tagOffset + 4, 2))[1];
        $s1 = unpack('v', substr($data, $tagOffset + 10, 2))[1];
        $s2 = unpack('v', substr($data, $tagOffset + 16, 2))[1];
        if ($s0 + $s1 + $s2 + 22 === $len && $s0 > 0 && $s1 > 0) return 3;
    }

    // Fallback: search for tag in last 220 bytes
    $loopStart = max(0, $dataLen - 220);
    for ($i = $loopStart; $i + 20 <= $dataLen; $i++) {
        $tag = substr($data, $i + 16, 4);
        if ($tag === '02TS') {
            $s1 = unpack('v', substr($data, $i + 10, 2))[1];
            $s2 = unpack('v', substr($data, $i + 16, 2))[1];
            if ($s1 + $s2 + 16 === $len && $s1 > 100 && $s2 > 6) return 2;
        } elseif ($tag === '03TS') {
            $s0 = unpack('v', substr($data, $i + 4, 2))[1];
            $s1 = unpack('v', substr($data, $i + 10, 2))[1];
            $s2 = unpack('v', substr($data, $i + 16, 2))[1];
            if ($s0 + $s1 + $s2 + 22 === $len && $s0 > 0 && $s1 > 0) return 3;
        }
    }
    return 0;
}

function _detectFymTsByContent($fullPath) {
    if (_ay_is_virtual($fullPath)) {
        $all = _ay_read_content($fullPath);
        return $all === false ? false : _detectFymTsByContentFull($all);
    }
    if (!file_exists($fullPath)) return false;
    $data = file_get_contents($fullPath);
    if (strlen($data) < 9) return false;
    // Stream-decompress only the start: offset+frameCount are in the first 8 bytes,
    // and TS detection only needs to know if data extends past a single-chip frame block.
    if (function_exists('inflate_init') && function_exists('inflate_add')) {
        $ctx = @inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($ctx) {
            $raw = '';
            $pos = 0;
            $len = strlen($data);
            $single = null;
            while ($pos < $len) {
                $chunk = substr($data, $pos, 8192);
                $pos += strlen($chunk);
                $out = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
                if ($out === false) break;
                $raw .= $out;
                if ($single === null && strlen($raw) >= 8) {
                    $offset = unpack('V', substr($raw, 0, 4))[1];
                    $frameCount = unpack('V', substr($raw, 4, 4))[1];
                    if (!$frameCount) return false;
                    $single = $offset + $frameCount * 14;
                }
                if ($single !== null && strlen($raw) > $single) return true;
                if (inflate_get_status($ctx) === ZLIB_STREAM_END) break;
            }
            if ($single !== null) return false;
            return _detectFymTsByContentFull($data);
        }
    }
    return _detectFymTsByContentFull($data);
}

function _detectFymTsByContentFull($data) {
    // Try gzip decompression
    $raw = @gzuncompress($data);
    if ($raw === false) return false;
    if (strlen($raw) < 20) return false;
    // FYM/PSG dump format: offset(uint32), frameCount(uint32), loopFrame(uint32),
    // clockRate(uint32), frameRate(uint32), then null-terminated strings
    $offset = unpack('V', substr($raw, 0, 4))[1];
    $frameCount = unpack('V', substr($raw, 4, 4))[1];
    if (!$frameCount) return false;
    // If data extends beyond single-chip frame data, it's TS
    return ($offset + $frameCount * 14) < strlen($raw);
}

function _guessChannelsFromName($file) {
    $lower = strtolower($file);
    if (preg_match('/\[ts\]|[-_]ts[\.\-]|6ch|turbosound/i', $lower)) return 6;
    if (preg_match('/\[9ch\]|3ay|\b9ch\b/i', $lower)) return 9;
    return 3;
}

function _detectVt2Chips($fullPath) {
    $content = _ay_read_content($fullPath);
    if ($content === false) return 1;
    // VT2 is text format; count [MODULE] sections to determine chip count
    $count = preg_match_all('/^\[MODULE\]/mi', $content);
    return max(1, $count);
}

function _detectMtcChips($fullPath) {
    $data = _ay_read_content($fullPath);
    if ($data === false) return 1;
    $len = strlen($data);
    if ($len < 8 || substr($data, 0, 4) !== 'MTC1') return 1;
    $chips = 0;
    $pos = 8;
    while ($pos + 8 <= $len) {
        $tag = substr($data, $pos, 4);
        $clen = unpack('N', substr($data, $pos + 4, 4))[1];
        $end = $pos + 8 + $clen;
        if ($end > $len) break;
        if ($tag === 'TRCK') {
            $sub = $pos + 8;
            while ($sub + 8 <= $end) {
                $st = substr($data, $sub, 4);
                $slen = unpack('N', substr($data, $sub + 4, 4))[1];
                $dataEnd = $sub + 8 + $slen;
                if ($dataEnd > $end) break;
                if ($st === 'DATA' && $slen > 0) {
                    // TFMcom dump = one OPN chip (2 chip slots / 6 FM channels),
                    // everything else (PSG dump, ProTrekkr, Vortex...) = one AY (3)
                    $chips += (substr($data, $sub + 8, 4) === 'TFMc') ? 2 : 1;
                }
                $sub = $dataEnd;
                if ($sub < $end && $data[$sub] === "\x00") $sub++;
            }
        }
        $pos = $end;
        if ($pos < $len && $data[$pos] === "\x00") $pos++;
    }
    return max(1, $chips);
}

// AY (ZXAYEMUL) header: byte 16 holds (number of subsongs - 1).
// Returned only for multi-subsong files so the player can show them as folders.
function _detectAySubsongs($fullPath) {
    if (_ay_is_virtual($fullPath)) {
        $all = _ay_read_content($fullPath);
        if ($all === false) return 1;
        $data = substr($all, 0, 17);
    } else {
        $fp = @fopen($fullPath, 'rb');
        if (!$fp) return 1;
        $data = fread($fp, 17);
        fclose($fp);
    }
    if (!is_string($data) || strlen($data) < 17 || substr($data, 0, 8) !== 'ZXAYEMUL') return 1;
    return ord($data[16]) + 1;
}

function _guessChannelsWithContent($relative, $fullPath) {
    $ext = strtolower(substr($relative, -4));
    if ($ext === '.pt3') {
        $chips = _detectPt3TsByContent($fullPath);
        if ($chips >= 2) return $chips * 3;
    } elseif ($ext === '.fym') {
        if (_detectFymTsByContent($fullPath)) return 6;
    } elseif ($ext === '.vt2') {
        $chips = _detectVt2Chips($fullPath);
        return $chips * 3;
    } elseif ($ext === '.mtc') {
        $chips = _detectMtcChips($fullPath);
        return $chips * 3;
    } elseif ($ext === '.tfc') {
        return 6;
    } elseif ($ext === '.stp') {
        return 3;
    } elseif ($ext === '.pt1') {
        return 3;
    } elseif ($ext === '.fxm') {
        return 3;
    }
    return 3;
}

// Expand a ZIP archive into a virtual folder listing (same shape as the items
// array built by _ay_scanDir for a real directory).
function _ay_zip_items($zipPath, $zipBase) {
    $zip = _ay_zip_handle($zipPath);
    if (!$zip) return [];
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $st = $zip->statIndex($i);
        if (!$st) continue;
        $entry = str_replace('\\', '/', $st['name']);
        if ($entry === '' || substr($entry, -1) === '/') continue;
        $entries[] = $entry;
    }
    if (!$entries) return [];

    // If every entry sits inside one top-level folder named like the archive
    // (as produced by 7-Zip / Explorer "add folder to archive"), strip it.
    $prefix = $zipBase . '/';
    $wrapped = true;
    foreach ($entries as $entry) {
        if (strncmp($entry, $prefix, strlen($prefix)) !== 0) { $wrapped = false; break; }
    }

    // Ordered tree: insertion order is preserved (the packer writes entries
    // in the same order the on-disk folder scan used to produce).
    $tree = [];
    foreach ($entries as $entry) {
        if ($wrapped) $entry = substr($entry, strlen($prefix));
        if (strncmp($entry, '__MACOSX/', 9) === 0) continue;
        $parts = explode('/', $entry);
        $valid = true;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') { $valid = false; break; }
        }
        if (!$valid) continue;
        if (end($parts) === '.DS_Store' || end($parts) === 'Thumbs.db') continue;
        _ay_zip_insert($tree, $parts, $entry);
    }
    return _ay_zip_node_items($tree, $zipPath);
}

function _ay_zip_insert(&$node, $parts, $entry) {
    $name = array_shift($parts);
    if (!$parts) {
        if (!isset($node[$name])) $node[$name] = ['kind' => 'file', 'entry' => $entry];
        return;
    }
    if (!isset($node[$name])) $node[$name] = ['kind' => 'dir', 'children' => []];
    if ($node[$name]['kind'] === 'dir') {
        _ay_zip_insert($node[$name]['children'], $parts, $entry);
    }
}

function _ay_zip_node_items($node, $zipPath) {
    $items = [];
    foreach ($node as $name => $child) {
        if ($child['kind'] === 'dir') {
            $items[] = ['name' => (string) $name, 'kind' => 'dir', 'items' => _ay_zip_node_items($child['children'], $zipPath)];
        } else {
            $items[] = ['name' => (string) $name, 'kind' => 'file', 'zip' => $zipPath, 'entry' => $child['entry']];
        }
    }
    return $items;
}

function _ay_scanDir($dir, $baseDir, $chiptunesDir = null, $parentAuthor = null, $isRoot = null) {
    if (!is_dir($dir)) return [];
    if ($isRoot === null) $isRoot = $chiptunesDir !== null && realpath($dir) === realpath($chiptunesDir);
    $names = scandir($dir);
    if ($names === false) return [];
    $items = [];
    foreach ($names as $name) {
        if ($name === '.' || $name === '..') continue;
        $fullPath = $dir . '/' . $name;
        if (is_dir($fullPath)) {
            $items[] = ['name' => $name, 'kind' => 'dir', 'path' => $fullPath];
        } elseif ($isRoot && substr($name, -4) === '.zip' && is_file($fullPath)) {
            // Author folder stored as <folder>.zip: expose archive entries as that folder
            $zipItems = _ay_zip_items($fullPath, substr($name, 0, -4));
            if ($zipItems) $items[] = ['name' => substr($name, 0, -4), 'kind' => 'dir', 'items' => $zipItems];
        } else {
            $items[] = ['name' => $name, 'kind' => 'file', 'path' => $fullPath];
        }
    }
    // A zip archive stands for the folder without its ".zip" suffix; re-sort
    // by that virtual name so zipped folders keep the plain folder scan order.
    usort($items, function ($a, $b) {
        return strcmp($a['name'], $b['name']);
    });
    return _ay_scanItems($dir, $items, $baseDir, $chiptunesDir, $parentAuthor, $isRoot);
}

function _ay_scanItems($dir, $items, $baseDir, $chiptunesDir, $parentAuthor, $isRoot) {
    global $beeperMap, $sampleMap;
    $entries = [];
    $fymFiles = [];
    $pt3Map = [];
    $sectionOverride = $parentAuthor ? basename($dir) : null;
    $author = $parentAuthor ?? basename($dir);

    // Register all virtual (zip-stored) files of this folder up front
    foreach ($items as $item) {
        if ($item['kind'] === 'file' && isset($item['zip'])) {
            $GLOBALS['_ayZipVirtual'][$dir . '/' . $item['name']] = [$item['zip'], $item['entry']];
        }
    }

    foreach ($items as $item) {
        if ($item['kind'] !== 'file') continue;
        $name = $item['name'];
        if (substr($name, -4) === '.pt3') {
            $key = preg_replace('/[^a-z0-9]/', '', strtolower(substr($name, 0, -4)));
            $pt3Map[$key] = $name;
        } elseif (substr($name, -4) === '.fym') {
            $fymFiles[$name] = true;
        }
    }

    $handledPt3 = [];
    foreach ($items as $item) {
        $name = $item['name'];
        if ($item['kind'] === 'dir') {
            $nextParent = $isRoot ? null : $author;
            if (isset($item['items'])) {
                $entries = array_merge($entries, _ay_scanItems($dir . '/' . $name, $item['items'], $baseDir, $chiptunesDir, $nextParent, false));
            } else {
                $entries = array_merge($entries, _ay_scanDir($item['path'], $baseDir, $chiptunesDir, $nextParent, false));
            }
            continue;
        }
        $fullPath = $dir . '/' . $name;
        if (substr($name, -4) === '.fym') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $fymKey = preg_replace('/[^a-z0-9]/', '', strtolower(substr($name, 0, -4)));
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => isset($pt3Map[$fymKey]),
                'pt3File' => $pt3Map[$fymKey] ?? null
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = _guessChannelsWithContent($entry['file'], $fullPath);
            }
            $entries[] = $entry;

            if ($entry['pt3']) {
                $pt3Name = $entry['pt3File'];
                $pt3Relative = preg_replace('/[^\/]+$/', $pt3Name, $entry['file']);
                $pt3Full = $dir . '/' . $pt3Name;
                $pt3Entry = [
                    'name' => $pt3Name,
                    'file' => $pt3Relative,
                    'pt3' => false, 'pt3File' => null,
                    'turbo' => _isPt3Ts($pt3Name),
                    'title' => $entry['title'] ?? null,
                    'time' => $entry['time'] ?? '',
                    'year' => $entry['year'] ?? '',
                    'download' => $entry['download'] ?? '',
                    'section' => $entry['section'] ?? null,
                    'channels' => _guessChannelsWithContent($pt3Relative, $pt3Full),
                    'author' => $author
                ];
                $entries[] = $pt3Entry;
                $handledPt3[] = $pt3Name;
            }
        } elseif (substr($name, -4) === '.vt2') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = _guessChannelsWithContent($entry['file'], $fullPath);
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.pt3' && !in_array($name, $handledPt3)) {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = _guessChannelsWithContent($entry['file'], $fullPath);
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.psg') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = _guessChannelsWithContent($entry['file'], $fullPath);
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.stc') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = _guessChannelsWithContent($entry['file'], $fullPath);
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.pt2') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -3) === '.ay') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $bMap = _ay_map_lookup($beeperMap, 'beeper', $relative);
            if (is_array($bMap)) {
                $bSub = array_map(function ($v) { return $v ? 1 : 0; }, $bMap);
                $bAll = count($bSub) > 0 && array_sum($bSub) === count($bSub);
            } else {
                $bSub = null;
                $bAll = !empty($bMap);
            }
            $sMap = _ay_map_lookup($sampleMap, 'sample', $relative);
            if (is_array($sMap)) {
                $sSub = array_map(function ($v) { return $v ? 1 : 0; }, $sMap);
                $sAll = count($sSub) > 0 && array_sum($sSub) === count($sSub);
            } else {
                $sSub = null;
                $sAll = !empty($sMap);
            }
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false,
                'beeper' => $bAll,
                'channels' => $bAll ? 1 : 3
            ];
            $subsongs = _detectAySubsongs($fullPath);
            if ($subsongs > 1) $entry['subsongs'] = $subsongs;
            if ($bSub !== null) $entry['beeperSub'] = $bSub;
            if ($sAll) $entry['sample'] = true;
            if ($sSub !== null) $entry['sampleSub'] = $sSub;
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.snd') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.asc') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.mtc') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = _guessChannelsWithContent($entry['file'], $fullPath);
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.tfc') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 6;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.stp') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.pt1') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.psc') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.ftc') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.fxm') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        } elseif (substr($name, -4) === '.sqt') {
            $relative = substr($fullPath, strlen($baseDir) + 1);
            $entry = [
                'name' => $name,
                'file' => str_replace('\\', '/', $relative),
                'pt3' => false
            ];
            if (!isset($entry['author'])) $entry['author'] = $author;
            if (!isset($entry['section'])) $entry['section'] = $sectionOverride ?? null;
            if (!isset($entry['channels']) || $entry['channels'] === null) {
                $entry['channels'] = 3;
            }
            $entries[] = $entry;
        }
    }
    return $entries;
}

$playlist = _ay_scanDir($chiptunesDir, realpath(__DIR__ . '/..'), $chiptunesDir);

// Release archive handles opened during the scan
foreach ($GLOBALS['_ayZipHandles'] as $zipHandle) {
    if ($zipHandle instanceof ZipArchive) {
        @$zipHandle->close();
    }
}
$GLOBALS['_ayZipHandles'] = [];

if ($action === 'all') {
    $result = ['entries' => $playlist];
} else {
    $result = $playlist;
}

$json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
file_put_contents($cacheFile, $json);
echo $json;
