<?php
declare(strict_types=1);

/**
 * Safely extract EUMETSAT product ZIP archives into a private staging folder.
 * Rejects traversal, absolute paths, Windows drive paths, and symlink entries.
 */
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php extract_product_archives.php DOWNLOAD_DIR EXTRACT_DIR\n");
    exit(2);
}

$sourceRoot = realpath($argv[1]);
if ($sourceRoot === false || !is_dir($sourceRoot)) {
    fwrite(STDERR, "Download directory is unavailable.\n");
    exit(2);
}
$destination = $argv[2];
if (!is_dir($destination) && !mkdir($destination, 0700, true) && !is_dir($destination)) {
    fwrite(STDERR, "Could not create extraction directory.\n");
    exit(2);
}
$destinationRoot = realpath($destination);
if ($destinationRoot === false || !is_dir($destinationRoot)) {
    fwrite(STDERR, "Extraction directory is unavailable.\n");
    exit(2);
}

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "PHP ZipArchive extension is required for safe MTG-LI product extraction.\n");
    exit(3);
}

$archives = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if ($file->isFile() && strtolower($file->getExtension()) === 'zip') {
        $archives[] = $file->getPathname();
    }
}
sort($archives, SORT_STRING);
if ($archives === []) {
    fwrite(STDERR, "No EUMETSAT ZIP product archives were downloaded.\n");
    exit(4);
}

$extracted = 0;
foreach ($archives as $archivePath) {
    $zip = new ZipArchive();
    if ($zip->open($archivePath) !== true) {
        fwrite(STDERR, "Could not open downloaded product archive.\n");
        exit(5);
    }
    try {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || $name === '' || str_contains($name, "\0")) {
                throw new RuntimeException('Archive contains an invalid entry name.');
            }
            $normalized = str_replace('\\', '/', $name);
            if (str_starts_with($normalized, '/') ||
                preg_match('/^[A-Za-z]:\//', $normalized) === 1) {
                throw new RuntimeException('Archive contains an absolute path.');
            }
            $parts = explode('/', $normalized);
            foreach ($parts as $part) {
                if ($part === '..' || $part === '.') {
                    throw new RuntimeException('Archive path traversal was rejected.');
                }
            }
            if (str_ends_with($normalized, '/')) {
                $directory = $destinationRoot . '/' . rtrim($normalized, '/');
                if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                    throw new RuntimeException('Could not create an extracted directory.');
                }
                continue;
            }

            $attributes = 0;
            $opsys = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
                $unixMode = ($attributes >> 16) & 0170000;
                if ($unixMode === 0120000) {
                    throw new RuntimeException('Archive symlink entries are not permitted.');
                }
            }

            $target = $destinationRoot . '/' . $normalized;
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                throw new RuntimeException('Could not create an extracted parent directory.');
            }
            $parentReal = realpath($parent);
            if ($parentReal === false ||
                ($parentReal !== $destinationRoot && !str_starts_with($parentReal, $destinationRoot . DIRECTORY_SEPARATOR))) {
                throw new RuntimeException('Extracted entry escapes the staging directory.');
            }

            $input = $zip->getStream($name);
            if (!is_resource($input)) {
                throw new RuntimeException('Could not read an archive entry.');
            }
            $output = fopen($target, 'xb');
            if (!is_resource($output)) {
                fclose($input);
                throw new RuntimeException('Could not create an extracted file.');
            }
            $copied = stream_copy_to_stream($input, $output);
            fclose($input);
            if (!is_int($copied) || fflush($output) === false) {
                fclose($output);
                throw new RuntimeException('An archive entry was not fully extracted.');
            }
            fclose($output);
            $extracted++;
        }
    } finally {
        $zip->close();
    }
}

if ($extracted < 1) {
    fwrite(STDERR, "Product archives contained no files.\n");
    exit(6);
}
printf("Extracted %d files from %d product archive(s).\n", $extracted, count($archives));
