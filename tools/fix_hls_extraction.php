<?php
/**
 * CLI and Web Maintenance Tool: Fix HLS Video Directory and Extraction Artifacts
 * Resolves Windows backslash filenames (e.g. "hash\index.m3u8") and un-renamed directories.
 */

if (php_sapi_name() !== 'cli') {
    require_once __DIR__ . '/../db.php';
    $user = require_role(['admin']);
} else {
    require_once __DIR__ . '/../db.php';
}

require_once __DIR__ . '/../includes/video_helper.php';

$storage_base = lms_get_video_storage_dir();
echo "Scanning HLS video storage directory: " . $storage_base . "\n";

if (!is_dir($storage_base)) {
    echo "Directory does not exist: {$storage_base}\n";
    exit(1);
}

$entries = scandir($storage_base);
if ($entries === false) {
    echo "Failed to read storage directory.\n";
    exit(1);
}

$fixed_count = 0;

foreach ($entries as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }

    $entry_path = $storage_base . '/' . $entry;
    if (!is_dir($entry_path)) {
        continue;
    }

    // Inspect files inside this subfolder
    $files = scandir($entry_path);
    if ($files === false) {
        continue;
    }

    foreach ($files as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }

        // Check for backslash in filename, e.g. "d31b7a2dd5922df913a90b0bf2874e34\index.m3u8"
        if (str_contains($file, '\\')) {
            $parts = explode('\\', $file, 2);
            $target_hash = $parts[0];
            $clean_file = $parts[1];

            $target_dir = $storage_base . '/' . $target_hash;
            if (!is_dir($target_dir)) {
                if (@mkdir($target_dir, 0755, true)) {
                    echo "Created target directory: {$target_dir}\n";
                }
            }

            $source_file = $entry_path . '/' . $file;
            $dest_file = $target_dir . '/' . $clean_file;

            if (@rename($source_file, $dest_file)) {
                echo "Moved: {$file} -> {$target_hash}/{$clean_file}\n";
                $fixed_count++;
            } else {
                echo "FAILED to move: {$source_file}\n";
            }
        }
    }

    // If source folder was a temp extraction name like "hls_free_lecture_d31b" and is now empty, remove it
    $remaining = scandir($entry_path);
    if ($remaining !== false && count($remaining) <= 2 && $entry !== 'hls') {
        @rmdir($entry_path);
        echo "Cleaned up empty directory: {$entry}\n";
    }
}

echo "Scan complete. Successfully normalized {$fixed_count} video segment/playlist files.\n";
