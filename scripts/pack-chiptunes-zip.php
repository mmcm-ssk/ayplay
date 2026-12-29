<?php
/**
 * Pack folders inside chiptunes/ into <folder>.zip archives.
 *
 * The site then lists the tracks from the archives (api/playlist.php) and
 * streams each requested track straight out of its archive without extracting
 * anything to disk (chiptunes/_serve.php via chiptunes/.htaccess).
 *
 * Usage (from the project root):
 *   php scripts/pack-chiptunes-zip.php                    pack every top-level folder
 *   php scripts/pack-chiptunes-zip.php AER Mast           only the listed folders
 *   php scripts/pack-chiptunes-zip.php --move-to=D:/bak   pack, then move source folders to D:/bak
 *   php scripts/pack-chiptunes-zip.php --remove           pack, then delete source folders
 *
 * Without --remove / --move-to the source folders are kept (and the site keeps
 * serving real files from disk until the folders are gone).
 *
 * Every archive is written to a temp file, fully re-read to verify integrity,
 * and only then put in place; the source folder is touched only after that.
 * Entries are written in the same order as an alphabetical folder scan and
 * stored relative to the folder, so <folder>.zip is a drop-in replacement
 * for <folder>/.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "PHP zip extension is required (enable extension=zip in php.ini)\n");
    exit(1);
}

$root = dirname(__DIR__);
$chiptunesDir = $root . '/chiptunes';
if (!is_dir($chiptunesDir)) {
    fwrite(STDERR, "chiptunes/ folder not found: $chiptunesDir\n");
    exit(1);
}

$usage = "Usage: php scripts/pack-chiptunes-zip.php [--remove | --move-to=DIR] [FOLDER ...]\n";
$remove = false;
$moveTo = null;
$names = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--remove') {
        $remove = true;
    } elseif (strncmp($arg, '--move-to=', 10) === 0) {
        $moveTo = rtrim(substr($arg, 10), "/\\");
        if ($moveTo === '') {
            fwrite(STDERR, "--move-to needs a directory\n");
            exit(1);
        }
    } elseif ($arg === '--help' || $arg === '-h') {
        echo $usage;
        exit(0);
    } elseif ($arg !== '' && $arg[0] !== '-') {
        $names[] = $arg;
    } else {
        fwrite(STDERR, "Unknown option: $arg\n" . $usage);
        exit(1);
    }
}
if ($remove && $moveTo !== null) {
    fwrite(STDERR, "Use either --remove or --move-to, not both\n");
    exit(1);
}
if ($moveTo !== null && !is_dir($moveTo) && !@mkdir($moveTo, 0777, true)) {
    fwrite(STDERR, "Cannot create directory: $moveTo\n");
    exit(1);
}

if (!$names) {
    foreach (scandir($chiptunesDir) as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        if (is_dir($chiptunesDir . '/' . $entry)) $names[] = $entry;
    }
}

function ay_pack_is_junk($name) {
    return $name === 'Thumbs.db' || $name === 'desktop.ini' || $name === '.DS_Store' || strncmp($name, '._', 2) === 0;
}

// Collect files in the same order an alphabetical directory scan yields:
// scandir order, recursing into sub-folders where they appear.
function ay_pack_collect($dir, $prefix, &$out) {
    $names = scandir($dir);
    if ($names === false) return;
    foreach ($names as $name) {
        if ($name === '.' || $name === '..' || ay_pack_is_junk($name)) continue;
        $abs = $dir . '/' . $name;
        $rel = $prefix === '' ? $name : $prefix . '/' . $name;
        if (is_dir($abs)) {
            if (!is_link($abs)) ay_pack_collect($abs, $rel, $out);
        } elseif (is_file($abs) && !is_link($abs)) {
            $out[] = [$abs, $rel];
        }
    }
}

function ay_pack_rrmdir($dir) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $path = $item->getPathname();
        if ($item->isDir() && !$item->isLink()) {
            @chmod($path, 0777);
            @rmdir($path);
        } else {
            @chmod($path, 0666);
            @unlink($path);
        }
    }
    @chmod($dir, 0777);
    return @rmdir($dir);
}

function ay_pack_bytes($bytes) {
    if ($bytes >= 1048576) return sprintf('%.1f MB', $bytes / 1048576);
    if ($bytes >= 1024) return sprintf('%.0f KB', $bytes / 1024);
    return $bytes . ' B';
}

$okCount = 0;
$failCount = 0;
$totalFiles = 0;
$totalOrig = 0;
$totalZip = 0;

foreach ($names as $name) {
    if ($name !== basename($name) || $name === '.' || $name === '..') {
        echo "[skip] $name: not a plain folder name\n";
        $failCount++;
        continue;
    }
    $srcDir = $chiptunesDir . '/' . $name;
    if (!is_dir($srcDir)) {
        echo "[skip] $name: folder not found\n";
        $failCount++;
        continue;
    }
    $zipPath = $chiptunesDir . '/' . $name . '.zip';
    $files = [];
    ay_pack_collect($srcDir, '', $files);
    if (!$files) {
        echo "[skip] $name: no files\n";
        continue;
    }

    $tmpZip = $chiptunesDir . '/.' . $name . '.zip.part';
    @unlink($tmpZip);
    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        echo "[FAIL] $name: cannot create archive\n";
        $failCount++;
        continue;
    }
    $origBytes = 0;
    foreach ($files as $file) {
        list($abs, $rel) = $file;
        $origBytes += (int) filesize($abs);
        $zip->addFile($abs, $rel);
        @$zip->setCompressionName($rel, ZipArchive::CM_DEFLATE, 9);
    }
    if (!$zip->close()) {
        echo "[FAIL] $name: write error\n";
        @unlink($tmpZip);
        $failCount++;
        continue;
    }

    // Verify the archive before touching the source folder: same entry count
    // and every entry decompresses with a valid CRC.
    $verify = new ZipArchive();
    $verified = false;
    if ($verify->open($tmpZip) === true) {
        $verified = ($verify->numFiles === count($files));
        if ($verified) {
            for ($i = 0; $i < $verify->numFiles; $i++) {
                if ($verify->getFromIndex($i) === false) {
                    $verified = false;
                    break;
                }
            }
        }
        $verify->close();
    }
    if (!$verified) {
        echo "[FAIL] $name: archive verification failed (source kept)\n";
        @unlink($tmpZip);
        $failCount++;
        continue;
    }

    // Swap the new archive in, keeping the previous one until the rename worked
    $oldZip = null;
    if (is_file($zipPath)) {
        $oldZip = $tmpZip . '.old';
        @unlink($oldZip);
        if (!@rename($zipPath, $oldZip)) {
            echo "[FAIL] $name: cannot replace existing archive\n";
            @unlink($tmpZip);
            $failCount++;
            continue;
        }
    }
    if (!@rename($tmpZip, $zipPath)) {
        if ($oldZip !== null) @rename($oldZip, $zipPath);
        echo "[FAIL] $name: cannot move archive into place\n";
        @unlink($tmpZip);
        $failCount++;
        continue;
    }
    if ($oldZip !== null) @unlink($oldZip);

    $zipBytes = (int) filesize($zipPath);
    $note = '';
    if ($remove) {
        if (ay_pack_rrmdir($srcDir)) {
            $note = ' (source removed)';
        } else {
            $note = ' (WARN: could not fully remove source folder)';
        }
    } elseif ($moveTo !== null) {
        $dest = rtrim($moveTo, "/\\") . DIRECTORY_SEPARATOR . $name;
        if (file_exists($dest)) {
            $note = ' (source kept: destination already exists)';
        } elseif (@rename($srcDir, $dest)) {
            $note = ' (source moved)';
        } else {
            $note = ' (WARN: could not move source folder)';
        }
    }

    $totalFiles += count($files);
    $totalOrig += $origBytes;
    $totalZip += $zipBytes;
    $okCount++;
    printf(
        "[ok]   %-28s files=%4d  %10s -> %10s (%3d%%)%s\n",
        $name,
        count($files),
        ay_pack_bytes($origBytes),
        ay_pack_bytes($zipBytes),
        $origBytes > 0 ? (int) round($zipBytes * 100 / $origBytes) : 0,
        $note
    );
}

echo "\nPacked $okCount folder(s), $failCount failure(s): $totalFiles files, "
    . ay_pack_bytes($totalOrig) . ' -> ' . ay_pack_bytes($totalZip) . "\n";
if (!$remove && $moveTo === null && $okCount > 0) {
    echo "Note: source folders were kept. While a real file exists it is served from disk;\n"
       . "      run with --remove or --move-to=DIR to switch the site to the archives.\n";
}
exit($failCount > 0 ? 1 : 0);
