<?php
declare(strict_types=1);

/**
 * Safely extract EUMETSAT product ZIP archives into a private staging folder.
 * Rejects traversal, absolute paths, symlinks and duplicate output paths.
 * Failures identify the archive and entry instead of terminating with an opaque
 * PHP fatal error (exit 255).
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
try {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'zip') {
            $archives[] = $file->getPathname();
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Could not scan downloaded product directory: " . $error->getMessage() . "\n");
    exit(4);
}
sort($archives, SORT_STRING);
if ($archives === []) {
    fwrite(STDERR, "No EUMETSAT ZIP product archives were downloaded.\n");
    exit(4);
}

$extracted = 0;
$seenFiles = [];
$currentArchive = '(not opened)';
$currentEntry = '(none)';
$zip = null;
$handlerInstalled = false;

try {
    // Turn filesystem/stream warnings into catchable exceptions so the cron
    // log records the actual failure rather than only PHP exit code 255.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    $handlerInstalled = true;

    foreach ($archives as $archivePath) {
        $currentArchive = basename($archivePath);
        $currentEntry = '(archive open)';
        $zip = new ZipArchive();
        $openResult = $zip->open($archivePath);
        if ($openResult !== true) {
            throw new RuntimeException("Could not open ZIP archive (ZipArchive code " . (string)$openResult . ").");
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $currentEntry = "entry #" . $index;
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || $name === '' || str_contains($name, "\0")) {
                throw new RuntimeException('Archive contains an invalid entry name.');
            }
            $currentEntry = $name;
            $normalized = str_replace('\\', '/', $name);
            if (str_starts_with($normalized, '/') ||
                preg_match('/^[A-Za-z]:/', $normalized) === 1) {
                throw new RuntimeException('Archive contains an absolute path.');
            }

            $isDirectory = str_ends_with($normalized, '/');
            $pathForParts = $isDirectory ? rtrim($normalized, '/') : $normalized;
            $parts = explode('/', $pathForParts);
            foreach ($parts as $part) {
                if ($part === '' || $part === '..' || $part === '.') {
                    throw new RuntimeException('Archive contains an unsafe or malformed path.');
                }
            }

            $target = $destinationRoot . '/' . implode('/', $parts);
            if ($isDirectory) {
                if (file_exists($target) && !is_dir($target)) {
                    throw new RuntimeException('Directory entry conflicts with an existing file.');
                }
                if (!is_dir($target) && !mkdir($target, 0700, true) && !is_dir($target)) {
                    throw new RuntimeException('Could not create extracted directory.');
                }
                $directoryReal = realpath($target);
                if ($directoryReal === false ||
                    ($directoryReal !== $destinationRoot &&
                     !str_starts_with($directoryReal, $destinationRoot . DIRECTORY_SEPARATOR))) {
                    throw new RuntimeException('Extracted directory escapes the staging directory.');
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

            // Every EUMETSAT product ZIP carries repeated root-level
            // catalogue metadata (manifest.xml and EOPMetadata.xml). These
            // files are not decoder input; omit them. Keep duplicate checks
            // strict for all product data paths.
            if (!str_contains($normalized, '/') &&
                in_array(strtolower($normalized), ['manifest.xml', 'eopmetadata.xml'], true)) {
                continue;
            }

            // Product data paths must remain unique across all downloaded ZIPs.
            if (isset($seenFiles[$normalized]) || file_exists($target)) {
                throw new RuntimeException('Duplicate archive output path; refusing to overwrite an earlier product.');
            }

            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                throw new RuntimeException('Could not create extracted parent directory.');
            }
            $parentReal = realpath($parent);
            if ($parentReal === false ||
                ($parentReal !== $destinationRoot &&
                 !str_starts_with($parentReal, $destinationRoot . DIRECTORY_SEPARATOR))) {
                throw new RuntimeException('Extracted entry escapes the staging directory.');
            }

            $input = $zip->getStream($name);
            if (!is_resource($input)) {
                throw new RuntimeException('Could not open archive entry stream.');
            }
            $output = fopen($target, 'xb');
            if (!is_resource($output)) {
                fclose($input);
                throw new RuntimeException('Could not create extracted output file.');
            }

            $copied = stream_copy_to_stream($input, $output);
            $inputClosed = fclose($input);
            $flushed = fflush($output);
            $outputClosed = fclose($output);
            if (!is_int($copied) || !$inputClosed || !$flushed || !$outputClosed) {
                @unlink($target);
                throw new RuntimeException('Archive entry copy, flush, or close failed.');
            }

            $expected = $zip->statIndex($index);
            $actualSize = filesize($target);
            if (!is_array($expected) || !isset($expected['size']) ||
                !is_int($actualSize) || $actualSize !== (int)$expected['size'] ||
                $copied !== (int)$expected['size']) {
                @unlink($target);
                throw new RuntimeException('Extracted file size does not match ZIP directory metadata.');
            }

            $seenFiles[$normalized] = true;
            $extracted++;
        }

        if (!$zip->close()) {
            $zip = null;
            throw new RuntimeException('Could not close ZIP archive cleanly.');
        }
        $zip = null;
    }

    if ($handlerInstalled) {
        restore_error_handler();
        $handlerInstalled = false;
    }
} catch (Throwable $error) {
    if ($zip instanceof ZipArchive) {
        try { $zip->close(); } catch (Throwable $ignored) {}
    }
    if ($handlerInstalled) {
        restore_error_handler();
    }
    fwrite(
        STDERR,
        "MTG-LI archive extraction failed: " . get_class($error) . ": " .
        $error->getMessage() . " [archive=" . $currentArchive .
        "; entry=" . $currentEntry . "]\n"
    );
    exit(1);
}

if ($extracted < 1) {
    fwrite(STDERR, "Product archives contained no files.\n");
    exit(6);
}
printf("Extracted %d files from %d product archive(s).\n", $extracted, count($archives));
