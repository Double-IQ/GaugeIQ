<?php
declare(strict_types=1);

/**
 * Safely extract EUMETSAT product ZIP archives into a private staging folder.
 * Rejects traversal, absolute paths, symlinks and duplicate output paths.
 * All failures include the archive and entry being processed where available.
 */

function extractionError(string $message): never
{
    throw new RuntimeException($message);
}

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

try {
    // Convert PHP warnings (for example, stream and filesystem failures) into
    // catchable exceptions so the worker reports the real cause, not exit 255.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    foreach ($archives as $archivePath) {
        $currentArchive = basename($archivePath);
        $currentEntry = '(archive open)';
        $zip = new ZipArchive();
        $openResult = $zip->open($archivePath);
        if ($openResult !== true) {
            extractionError("Could not open ZIP archive (ZipArchive code " . (string)$openResult . ").");
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $currentEntry = "entry #" . $index;
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || $name === '' || str_contains($name, "\0")) {
                extractionError('Archive contains an invalid entry name.');
            }
            $currentEntry = $name;
            $normalized = str_replace('\\', '/', $name);
            if (str_starts_with($normalized, '/') ||
                preg_match('/^[A-Za-z]:/', $normalized) === 1) {
                extractionError('Archive contains an absolute path.');
            }

            $isDirectory = str_ends_with($normalized, '/');
            $pathForParts = $isDirectory ? rtrim($normalized, '/') : $normalized;
            $parts = explode('/', $pathForParts);
            foreach ($parts as $part) {
                if ($part === '' || $part === '..' || $part === '.') {
                    extractionError('Archive contains an unsafe or malformed path.');
                }
            }

            $target = $destinationRoot . '/' . implode('/', $parts);
            if ($isDirectory) {
                if (file_exists($target) && !is_dir($target)) {
                    extractionError('Directory entry conflicts with an existing file.');
                }
                if (!is_dir($target) && !mkdir($target, 0700, true) && !is_dir($target)) {
                    extractionError('Could not create extracted directory.');
                }
                $directoryReal = realpath($target);
                if ($directoryReal === false ||
                    ($directoryReal !== $destinationRoot &&
                     !str_starts_with($directoryReal, $destinationRoot . DIRECTORY_SEPARATOR))) {
                    extractionError('Extracted directory escapes the staging directory.');
                }
                continue;
            }

            $attributes = 0;
            $opsys = 0;
            if ($zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
                $unixMode = ($attributes >> 16) & 0170000;
                if ($unixMode === 0120000) {
                    extractionError('Archive symlink entries are not permitted.');
                }
            }

            // EUMETSAT product bundles can repeat ancillary filenames across
            // separate ZIPs. Never overwrite an earlier product's output.
            if (isset($seenFiles[$normalized]) || file_exists($target)) {
                extractionError('Duplicate archive output path; refusing to overwrite an earlier product.');
            }

            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                extractionError('Could not create extracted parent directory.');
            }
            $parentReal = realpath($parent);
            if ($parentReal === false ||
                ($parentReal !== $destinationRoot &&
                 !str_starts_with($parentReal, $destinationRoot . DIRECTORY_SEPARATOR))) {
                extractionError('Extracted entry escapes the staging directory.');
            }

            $input = $zip->getStream($name);
            if (!is_resource($input)) {
                extractionError('Could not open archive entry stream.');
            }
            $output = fopen($target, 'xb');
            if (!is_resource($output)) {
                fclose($input);
                extractionError('Could not create extracted output file.');
            }

            $copied = stream_copy_to_stream($input, $output);
            $inputClosed = fclose($input);
            $flushed = fflush($output);
            $outputClosed = fclose($output);
            if (!is_int($copied) || !$inputClosed || !$flushed || !$outputClosed) {
                @unlink($target);
                extractionError('Archive entry copy, flush, or close failed.');
            }

            $expectedSize = $zip->statIndex($index);
            $actualSize = filesize($target);
            if (!is_array($expectedSize) || !isset($expectedSize['size']) ||
                !is_int($actualSize) || $actualSize !== (int)$expectedSize['size'] ||
                $copied !== (int)$expectedSize['size']) {
                @unlink($target);
                extractionError('Extracted file size does not match the ZIP directory record.');
            }

            $seenFiles[$normalized] = true;
            $extracted++;
        }

        if (!$zip->close()) {
            $zip = null;
            extractionError('Could not close ZIP archive cleanly.');
        }
        $zip = null;
    }

    restore_error_handler();
} catch (Throwable $error) {
    if ($zip instanceof ZipArchive) {
        try { $zip->close(); } catch (Throwable $ignored) {}
    }
    restore_error_handler();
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
