<?php
declare(strict_types=1);

final class GaugeIQUpdater
{
    private string $root;
    private string $storage;
    private string $githubToken = '';
    /** @var resource|null Held for the full lifetime of an update. */
    private $updateLockHandle = null;
    private ?string $publicBackupPath = null;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
        $this->storage = $this->root . '/storage/update';

        // Reuse the configured fine-grained token when available. Contents:read
        // authenticates release metadata requests; Actions:read/write is used
        // by the observed-feed scheduler.
        $configPath = $this->root . '/config/local.php';
        if (is_file($configPath)) {
            $config = require $configPath;
            $this->githubToken = is_array($config)
                ? trim((string)($config['github_actions']['token'] ?? ''))
                : '';
        }
    }

    private function readReleaseCache(): ?array
    {
        $path = $this->storage . '/latest-release.json';
        if (!is_file($path)) return null;
        $raw = @file_get_contents($path);
        if (!is_string($raw)) return null;
        $cached = json_decode($raw, true);
        if (!is_array($cached) || !is_numeric($cached['fetched_at'] ?? null) ||
            !is_array($cached['release'] ?? null)) {
            return null;
        }
        return $cached;
    }

    private function writeReleaseCache(array $release): void
    {
        // GitHub Releases are created before the ZIP and checksum finish uploading.
        // Never persist that temporary, incomplete state as the latest known release.
        if (($release['assets_ready'] ?? false) !== true) return;
        if (!is_dir($this->storage) && !@mkdir($this->storage, 0750, true) && !is_dir($this->storage)) {
            return;
        }
        $path = $this->storage . '/latest-release.json';
        $temporary = $path . '.tmp.' . getmypid();
        try {
            $encoded = json_encode([
                'fetched_at' => time(),
                'release' => $release,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $encoded, LOCK_EX) === false || !rename($temporary, $path)) {
                @unlink($temporary);
            }
        } catch (Throwable) {
            @unlink($temporary);
        }
    }


    /**
     * Retrieve the latest published stable GitHub Release and its expected assets.
     * Asset names and URLs are derived from the tag, never accepted from the browser.
     */
    public function latestReleaseInfo(bool $forceRefresh = false): array
    {
        $cached = $this->readReleaseCache();
        $cacheAge = is_array($cached) ? max(0, time() - (int)$cached['fetched_at']) : PHP_INT_MAX;
        $cachedReleaseReady = is_array($cached) && ($cached['release']['assets_ready'] ?? false) === true;
        if (!$forceRefresh && $cachedReleaseReady && $cacheAge <= 300) {
            return $cached['release'];
        }

        $url = 'https://api.github.com/repos/Double-IQ/GaugeIQ/releases/latest';
        $body = false;
        $status = 0;
        $errors = [];
        $requestHeaders = [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: GaugeIQ-Updater',
        ];
        if ($this->githubToken !== '') {
            $requestHeaders[] = 'Authorization: Bearer ' . $this->githubToken;
        }

        // Prefer cURL, but do not make it a hard requirement: some shared
        // hosting plans disable the extension while allowing HTTPS streams.
        if (extension_loaded('curl')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 20,
                    CURLOPT_USERAGENT => 'GaugeIQ-Updater',
                    CURLOPT_HTTPHEADER => $requestHeaders,
                ]);
                $curlBody = curl_exec($ch);
                $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                curl_close($ch);
                if ($curlBody !== false && $status === 200) {
                    $body = $curlBody;
                } else {
                    $errors[] = $curlError !== '' ? $curlError : 'GitHub returned HTTP ' . $status . ' through cURL.';
                }
            }
        } else {
            $errors[] = 'PHP cURL is unavailable.';
        }

        // Fall back to PHP's HTTPS stream transport if cURL is missing or
        // cannot reach GitHub. TLS certificate verification remains enabled.
        if ($body === false && filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 20,
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $requestHeaders) . "\r\n",
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $streamBody = @file_get_contents($url, false, $context);
            $responseHeaders = $http_response_header ?? [];
            foreach ($responseHeaders as $header) {
                if (preg_match('/^HTTP\\/\\S+\\s+(\\d{3})/', $header, $match)) {
                    $status = (int)$match[1];
                }
            }
            if ($streamBody !== false && $status === 200) {
                $body = $streamBody;
            } else {
                $errors[] = $streamBody === false
                    ? 'The HTTPS stream request to GitHub failed.'
                    : 'GitHub returned HTTP ' . $status . ' through the HTTPS stream.';
            }
        }
        if ($body === false) {
            // A recent known-good release record keeps the Admin update panel
            // usable during temporary GitHub API outages. Installation below
            // always bypasses this fallback and resolves GitHub live.
            if (!$forceRefresh && $cachedReleaseReady && $cacheAge <= 86400) {
                error_log('GaugeIQ release check used cached metadata after GitHub request failure: ' . implode(' ', array_unique($errors)));
                return $cached['release'];
            }
            throw new RuntimeException(
                'Unable to check the latest GaugeIQ release. ' . implode(' ', array_unique($errors))
            );
        }

        $release = json_decode((string)$body, true);
        if (!is_array($release) || !is_array($release['assets'] ?? null)) {
            throw new RuntimeException('GitHub returned an invalid GaugeIQ release response.');
        }

        $tag = (string)($release['tag_name'] ?? '');
        if (!preg_match('/^v([0-9]+\\.[0-9]+\\.[0-9]+(?:-[A-Za-z0-9.-]+)?)$/', $tag, $match)) {
            throw new RuntimeException('The latest GaugeIQ release has an invalid version tag.');
        }
        if (!empty($release['draft']) || !empty($release['prerelease'])) {
            throw new RuntimeException('The latest GaugeIQ release is not a stable published release.');
        }

        $version = $match[1];
        $expectedPackageName = 'GaugeIQ-' . $version . '.zip';
        $expectedChecksumName = $expectedPackageName . '.sha256';
        $expectedBaseUrl = 'https://github.com/Double-IQ/GaugeIQ/releases/download/' . $tag . '/';
        $packageUrl = null;
        $checksumUrl = null;

        foreach ($release['assets'] as $asset) {
            if (!is_array($asset)) continue;
            $name = (string)($asset['name'] ?? '');
            $assetUrl = (string)($asset['browser_download_url'] ?? '');
            if ($name === $expectedPackageName && $assetUrl === $expectedBaseUrl . $expectedPackageName) {
                $packageUrl = $assetUrl;
            } elseif ($name === $expectedChecksumName && $assetUrl === $expectedBaseUrl . $expectedChecksumName) {
                $checksumUrl = $assetUrl;
            }
        }

        $result = [
            'latest_version' => $version,
            'release_tag' => $tag,
            'release_url' => (string)($release['html_url'] ?? 'https://github.com/Double-IQ/GaugeIQ/releases'),
            'package_url' => $packageUrl,
            'checksum_url' => $checksumUrl,
            'assets_ready' => $packageUrl !== null && $checksumUrl !== null,
        ];
        $this->writeReleaseCache($result);
        return $result;
    }

    /**
     * Re-resolve the current latest release on the server before installing.
     * This prevents tampered hidden fields or stale browser data from selecting
     * arbitrary package URLs or an older release.
     */
    public function installRelease(string $expectedVersion): array
    {
        require_once $this->root . '/app/Version.php';
        $release = $this->latestReleaseInfo(true);
        $version = ltrim(trim($expectedVersion), 'v');

        if ($version === '') {
            throw new RuntimeException('No release version was selected.');
        }
        if (!hash_equals($release['latest_version'], $version)) {
            throw new RuntimeException('The latest GaugeIQ release changed. Refresh Admin and try again.');
        }
        if (!version_compare($release['latest_version'], GaugeIQVersion::VERSION, '>')) {
            throw new RuntimeException('GaugeIQ is already at the latest published stable release.');
        }
        if (!$release['assets_ready']) {
            throw new RuntimeException('The latest GaugeIQ release package or checksum is not ready yet.');
        }

        return $this->installLatest(
            $release['latest_version'],
            $release['package_url'],
            $release['checksum_url']
        );
    }

    public function installLatest(string $expectedVersion, string $packageUrl, string $checksumUrl): array
    {
        if (!extension_loaded('zip')) {
            throw new RuntimeException('The PHP ZIP extension is required for updates.');
        }

        $version = ltrim($expectedVersion, 'v');
        if ($version === '' || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]*$/', $version)) {
            throw new RuntimeException('Invalid release version.');
        }

        $expectedAssetBase = 'https://github.com/Double-IQ/GaugeIQ/releases/download/v' . $version . '/GaugeIQ-' . $version;
        if ($packageUrl !== $expectedAssetBase . '.zip' || $checksumUrl !== $expectedAssetBase . '.zip.sha256') {
            throw new RuntimeException('The package URLs do not match the official GaugeIQ release assets.');
        }

        $this->prepareWorkspace();
        $stage = $this->storage . '/stage';
        $zipPath = $this->storage . '/GaugeIQ-' . $version . '.zip';
        $checksumPath = $zipPath . '.sha256';
        $applicationHealthy = false;
        try {
        $this->download($packageUrl, $zipPath);
        $this->download($checksumUrl, $checksumPath);

        $expectedHash = $this->parseChecksum((string)file_get_contents($checksumPath));
        $actualHash = hash_file('sha256', $zipPath);
        if (!hash_equals(strtolower($expectedHash), strtolower($actualHash))) {
            throw new RuntimeException('The downloaded release checksum does not match.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The release package could not be opened.');
        }

        if (file_exists($stage) || is_link($stage)) {
            if (!$this->removeTree($stage)) {
                throw new RuntimeException('The previous update stage could not be fully removed; refusing to reuse it.');
            }
        }
        if (!mkdir($stage, 0750, true) && !is_dir($stage)) {
            throw new RuntimeException('The update staging directory could not be created.');
        }

        $prefix = $this->validateArchive($zip, $version);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || !str_starts_with($name, $prefix)) {
                $zip->close();
                throw new RuntimeException('The release package contains an entry outside its expected root folder.');
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            $relative = substr($name, strlen($prefix));
            if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')) {
                $zip->close();
                throw new RuntimeException('The release package contains an unsafe path.');
            }
            foreach (explode('/', $relative) as $part) {
                if ($part === '..' || $part === '') {
                    $zip->close();
                    throw new RuntimeException('The release package contains an unsafe path.');
                }
            }
            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) &&
                $opsys === ZipArchive::OPSYS_UNIX &&
                ((($attributes >> 16) & 0170000) === 0120000)) {
                $zip->close();
                throw new RuntimeException('The release package contains an unsupported symbolic link.');
            }
            $target = $stage . '/' . $relative;
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0750, true);
            }
            $stream = $zip->getStream($name);
            if ($stream === false) {
                $zip->close();
                throw new RuntimeException('The release package contains an unreadable file.');
            }
            $out = fopen($target, 'wb');
            if ($out === false) {
                fclose($stream);
                $zip->close();
                throw new RuntimeException('Unable to stage the release package.');
            }
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);
        }
        $zip->close();

        // Preserve the native lightning decoder's executable permission after ZIP extraction.
        $lightningDecoder = $stage . '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning';
        if (!is_file($lightningDecoder) || !@chmod($lightningDecoder, 0750) || !is_executable($lightningDecoder)) {
            throw new RuntimeException('The MTG lightning decoder could not be installed with executable permissions. The existing GaugeIQ installation was left unchanged.');
        }

        // Install without creating application or database backup copies.
        // The live config and storage directories are preserved by swapApplication().
        $this->swapApplication($stage);
        $this->runDatabaseMigration();
        $this->healthCheck($version);
        // Once the new application passes its health check, never roll it back
        // merely because removal of an obsolete backup encounters permissions errors.
        $applicationHealthy = true;
        $this->invalidateOpcache();
        $this->discardPublicBackup();
        $this->cleanupAbandonedPublicBackups();
        $this->cleanupDownloadedReleasePackages();

        return ['version' => $version];
        } finally {
            if (!$applicationHealthy) {
                $this->restorePublicBackup();
            }
            if (!$this->removeTree($stage)) {
                error_log('GaugeIQ updater: update staging directory could not be completely removed: ' . $stage);
            }
            @unlink($zipPath);
            @unlink($checksumPath);
            $this->releaseLock();
        }
    }

    private function validateArchive(ZipArchive $zip, string $version): string
    {
        $prefix = 'GaugeIQ-' . $version . '/';
        $required = ['app/', 'public/', 'composer.json', 'vendor/autoload.php', 'vendor/minishlink/web-push/'];
        $found = array_fill_keys($required, false);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || !str_starts_with($name, $prefix)) {
                continue;
            }

            // The ZIP contains an entry for its root folder (for example,
            // "GaugeIQ-1.0.1/"). It is the expected wrapper directory, not an
            // empty relative path, and must be allowed.
            if ($name === $prefix) {
                continue;
            }

            $relative = substr($name, strlen($prefix));
            $isDirectory = str_ends_with($name, '/');
            $checkedRelative = $isDirectory ? substr($relative, 0, -1) : $relative;
            if ($checkedRelative === '' || str_starts_with($checkedRelative, '/') || str_contains($relative, '\\')) {
                throw new RuntimeException('The release package contains an unsafe path.');
            }
            foreach (explode('/', $checkedRelative) as $part) {
                if ($part === '..' || $part === '.' || $part === '') {
                    throw new RuntimeException('The release package contains an unsafe path.');
                }
            }
            foreach ($required as $item) {
                if ($item === 'vendor/autoload.php') {
                    if ($relative === $item) {
                        $found[$item] = true;
                    }
                    continue;
                }
                if ($relative === $item || str_starts_with($relative, $item)) {
                    $found[$item] = true;
                }
            }
        }

        foreach ($found as $item => $ok) {
            if (!$ok) {
                throw new RuntimeException('The release package is missing required application files.');
            }
        }
        return $prefix;
    }

    private function swapApplication(string $stage): void
    {
        $preserve = ['config/local.php', 'config/installed.lock', 'storage'];
        $entries = array_diff(scandir($stage) ?: [], ['.', '..']);

        foreach ($entries as $entry) {
            if (in_array($entry, ['config', 'storage'], true)) {
                continue;
            }
            $this->replacePath($stage . '/' . $entry, $this->root . '/' . $entry);
        }

        foreach (['config', 'public', 'app', 'bin', 'cron', 'database'] as $dir) {
            $source = $stage . '/' . $dir;
            if (!is_dir($source)) {
                continue;
            }
            if ($dir === 'config') {
                foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $file) {
                    if (in_array('config/' . $file, $preserve, true)) {
                        continue;
                    }
                    $this->replacePath($source . '/' . $file, $this->root . '/config/' . $file);
                }
            } elseif ($dir === 'public') {
                $this->replacePublicDirectory($source, $this->root . '/public');
            } else {
                $this->replaceDirectory($source, $this->root . '/' . $dir);
            }
        }
    }

    private function isPublicPath(string $path): bool
    {
        $publicRoot = $this->root . '/public';
        return $path === $publicRoot || str_starts_with($path, $publicRoot . DIRECTORY_SEPARATOR);
    }

    private function directoryMode(string $path): int
    {
        // The web server must be able to traverse public/ and its subfolders.
        // Keep application/config/storage outside the document root private.
        return $this->isPublicPath($path) ? 0755 : 0750;
    }

    private function fileMode(string $path): int
    {
        // Apache must be able to read public/.htaccess and served assets on
        // hosts where the web server does not share the PHP-FPM group.
        return $this->isPublicPath($path) ? 0644 : 0640;
    }

    /**
     * Activate the staged public tree with same-filesystem directory renames.
     * Keep the previous tree only until the new release passes its health check.
     */
    private function replacePublicDirectory(string $source, string $target): void
    {
        $this->preparePublicPermissions($source);
        $backup = $this->root . '/.gaugeiq-public-backup-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (file_exists($backup)) {
            throw new RuntimeException('The temporary public update backup path already exists.');
        }

        if (file_exists($target)) {
            if (!@rename($target, $backup)) {
                throw new RuntimeException('Unable to move the current public directory into the temporary update backup.');
            }
            // Record it immediately so the finally handler can restore it even
            // if activation of the staged public tree fails.
            $this->publicBackupPath = $backup;
        }

        if (!@rename($source, $target)) {
            if (is_dir($backup) && !@rename($backup, $target)) {
                throw new RuntimeException('The new public directory could not be activated and the previous public directory could not be restored. Backup retained at ' . $backup);
            }
            $this->publicBackupPath = null;
            throw new RuntimeException('Unable to activate the staged public directory; the previous public directory was restored.');
        }

        if (!is_dir($backup)) {
            $this->publicBackupPath = null;
        }
    }

    /** Delete the temporary public backup only after the updated app is healthy. */
    private function discardPublicBackup(): void
    {
        if ($this->publicBackupPath === null) {
            return;
        }
        $backup = $this->publicBackupPath;
        if (!$this->removeTree($backup)) {
            error_log('GaugeIQ updater: could not completely delete temporary public backup; retained for later cleanup: ' . $backup);
            return;
        }
        $this->publicBackupPath = null;
    }

    /**
     * Retry cleanup of abandoned updater backups only after the currently
     * installed application has passed its health check.
     */
    /**
     * Remove only updater-owned release archives and checksum files after the
     * newly installed application has passed its health check.
     */
    private function cleanupDownloadedReleasePackages(): void
    {
        $files = glob($this->storage . '/GaugeIQ-*.zip*', GLOB_NOSORT);
        if (!is_array($files)) {
            error_log('GaugeIQ updater: unable to enumerate downloaded release packages.');
            return;
        }

        foreach ($files as $file) {
            $name = basename($file);
            if (!preg_match('/^GaugeIQ-[0-9]+\\.[0-9]+\\.[0-9]+(?:-[A-Za-z0-9.-]+)?\\.zip(?:\\.sha256)?$/', $name)) {
                continue;
            }
            if (!$this->removeTree($file)) {
                error_log('GaugeIQ updater: downloaded release package could not be deleted: ' . $file);
            }
        }
    }

    private function cleanupAbandonedPublicBackups(): void
    {
        $pattern = $this->root . '/.gaugeiq-public-backup-*';
        $backups = glob($pattern, GLOB_NOSORT);
        if (!is_array($backups)) {
            error_log('GaugeIQ updater: unable to enumerate abandoned public backups.');
            return;
        }

        foreach ($backups as $backup) {
            if (basename($backup) === '.' || basename($backup) === '..' ||
                !preg_match('/^\\.gaugeiq-public-backup-[A-Za-z0-9-]+$/', basename($backup))) {
                continue;
            }
            if (!$this->removeTree($backup)) {
                error_log('GaugeIQ updater: abandoned public backup still cannot be deleted: ' . $backup);
            } elseif ($this->publicBackupPath === $backup) {
                $this->publicBackupPath = null;
            }
        }
    }

    /** Restore the previous public tree if any update step fails before cleanup. */
    private function restorePublicBackup(): void
    {
        if ($this->publicBackupPath === null) {
            return;
        }
        $backup = $this->publicBackupPath;
        $target = $this->root . '/public';
        $this->removeTree($target);
        if (@rename($backup, $target)) {
            $this->publicBackupPath = null;
            return;
        }
        error_log('CRITICAL: GaugeIQ updater could not restore the previous public directory. Backup retained at ' . $backup);
    }

    private function preparePublicPermissions(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            throw new RuntimeException('The staged public directory is missing or invalid.');
        }
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->preparePublicPermissions($path);
                continue;
            }
            $mode = str_ends_with($path, '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning') ? 0750 : 0644;
            if (!@chmod($path, $mode) || ($mode === 0750 && !is_executable($path))) {
                throw new RuntimeException('Unable to apply web permissions to the staged public directory.');
            }
        }
        if (!@chmod($directory, 0755)) {
            throw new RuntimeException('Unable to apply web directory permissions to the staged public directory.');
        }
    }

    /**
     * Synchronise a staged directory into the live tree without removing the
     * live directory first. Files are prepared beside their destinations and
     * atomically renamed into place. Obsolete entries are removed only after
     * every replacement entry has been activated.
     */
    private function replaceDirectory(string $source, string $target): void
    {
        if (is_file($target) || is_link($target)) {
            @unlink($target);
        }
        $mode = $this->directoryMode($target);
        if (!is_dir($target) && !mkdir($target, $mode, true) && !is_dir($target)) {
            throw new RuntimeException('Unable to create an application directory.');
        }
        @chmod($target, $mode);

        $sourceEntries = array_diff(scandir($source) ?: [], ['.', '..']);
        $targetEntries = array_diff(scandir($target) ?: [], ['.', '..']);

        foreach ($sourceEntries as $entry) {
            $sourcePath = $source . '/' . $entry;
            $targetPath = $target . '/' . $entry;

            if (is_dir($sourcePath) && !is_link($sourcePath)) {
                if (is_file($targetPath) || is_link($targetPath)) {
                    @unlink($targetPath);
                }
                $this->replaceDirectory($sourcePath, $targetPath);
                continue;
            }

            if (is_dir($targetPath) && !is_link($targetPath)) {
                $this->removeTree($targetPath);
            }
            $temporary = dirname($targetPath) . '/.gaugeiq-update-tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
            if (!@copy($sourcePath, $temporary)) {
                @unlink($temporary);
                throw new RuntimeException('Unable to stage an application release file.');
            }

            $fileMode = str_ends_with(
                $targetPath,
                '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning'
            ) ? 0750 : $this->fileMode($targetPath);
            if (!@chmod($temporary, $fileMode) ||
                ($fileMode === 0750 && !is_executable($temporary)) ||
                !@rename($temporary, $targetPath)) {
                @unlink($temporary);
                throw new RuntimeException('Unable to activate an application release file.');
            }
        }

        foreach ($targetEntries as $entry) {
            if (in_array($entry, $sourceEntries, true)) {
                continue;
            }
            $obsolete = $target . '/' . $entry;
            if (is_dir($obsolete) && !is_link($obsolete)) {
                $this->removeTree($obsolete);
            } else {
                @unlink($obsolete);
            }
        }
    }

    private function replacePath(string $source, string $target): void
    {
        $parent = dirname($target);
        if (!is_dir($parent)) {
            $parentMode = $this->directoryMode($parent);
            if (!mkdir($parent, $parentMode, true) && !is_dir($parent)) {
                throw new RuntimeException('Unable to create an application directory.');
            }
        }
        if (is_dir($source)) {
            $this->replaceDirectory($source, $target);
            return;
        }
        if (is_dir($target) && !is_link($target)) {
            $this->removeTree($target);
        }

        $temporary = $parent . '/.gaugeiq-update-tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!@copy($source, $temporary)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to stage a release file.');
        }

        // Prepare the complete replacement beside the live file, then rename
        // it over the destination. Never unlink a live PHP entry point first.
        $mode = str_ends_with(
            $target,
            '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning'
        ) ? 0750 : $this->fileMode($target);
        if (!@chmod($temporary, $mode) ||
            ($mode === 0750 && !is_executable($temporary)) ||
            !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to activate a release file.');
        }
    }

    private function download(string $url, string $target): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException('The release download URL is invalid.');
        }
        $parts = parse_url($url);
        if (($parts['host'] ?? '') !== 'github.com' && ($parts['host'] ?? '') !== 'objects.githubusercontent.com') {
            throw new RuntimeException('Release downloads must come from GitHub.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_USERAGENT => 'GaugeIQ Updater',
            CURLOPT_HTTPHEADER => ['Accept: application/octet-stream'],
        ]);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        $data = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $error = curl_error($ch);
        curl_close($ch);
        if ($data === false || $code < 200 || $code >= 300) {
            throw new RuntimeException('Unable to download the GaugeIQ release.' . ($error !== '' ? ' ' . $error : ''));
        }
        $effectiveHost = strtolower((string)parse_url($effectiveUrl, PHP_URL_HOST));
        if (!in_array($effectiveHost, [
            'github.com',
            'objects.githubusercontent.com',
            'release-assets.githubusercontent.com',
        ], true)) {
            throw new RuntimeException('The release download redirected to an untrusted host.');
        }

        if (file_put_contents($target, $data, LOCK_EX) === false) {
            throw new RuntimeException('Unable to save the GaugeIQ release.');
        }
    }

    private function parseChecksum(string $content): string
    {
        if (!preg_match('/\b([a-fA-F0-9]{64})\b/', $content, $m)) {
            throw new RuntimeException('The release checksum is invalid.');
        }
        return $m[1];
    }

    private function prepareWorkspace(): void
    {
        if (!is_dir($this->storage) && !mkdir($this->storage, 0750, true) && !is_dir($this->storage)) {
            throw new RuntimeException('Unable to create the update workspace.');
        }

        // Use an OS-managed advisory lock rather than the lock file's age.
        // The previous timestamp-based lock could block updates for an hour
        // after a PHP worker crashed or was terminated. flock() is released
        // automatically when the process exits, so a stale file is harmless.
        $lock = $this->storage . '/update.lock';
        $handle = @fopen($lock, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the GaugeIQ update lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('Another GaugeIQ update is already in progress.');
        }

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string)getmypid());
        fflush($handle);
        $this->updateLockHandle = $handle;
    }

    private function releaseLock(): void
    {
        if (!is_resource($this->updateLockHandle)) {
            return;
        }
        flock($this->updateLockHandle, LOCK_UN);
        fclose($this->updateLockHandle);
        $this->updateLockHandle = null;
    }



    private function cliPhpBinary(): string
    {
        $runningBinary = (string)PHP_BINARY;
        $binaryName = strtolower(basename($runningBinary));
        if (is_executable($runningBinary) &&
            !str_contains($binaryName, 'fpm') &&
            !str_contains($binaryName, 'cgi')) {
            return $runningBinary;
        }

        $candidate = rtrim((string)PHP_BINDIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'php';
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }

        throw new RuntimeException('The PHP CLI executable could not be located for database migrations.');
    }

    private function runDatabaseMigration(): void
    {
        $script = $this->root . '/database/migrate.php';
        if (!is_file($script)) {
            throw new RuntimeException('The updated release is missing its database migration script.');
        }
        $pipes = [];
        $process = proc_open(
            [$this->cliPhpBinary(), $script],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->root
        );

        if (!is_resource($process)) {
            throw new RuntimeException('GaugeIQ could not run the database migration.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($code !== 0) {
            error_log('GaugeIQ migration failed: ' . trim((string)$stderr));
            throw new RuntimeException('The GaugeIQ database migration failed.');
        }
    }

    private function healthCheck(string $expectedVersion): void
    {
        $versionFile = $this->root . '/app/Version.php';
        $versionSource = is_file($versionFile) ? (string)file_get_contents($versionFile) : '';
        if (!preg_match('/VERSION\s*=\s*[\'"]([^\'"]+)[\'"]/', $versionSource, $match) || $match[1] !== $expectedVersion) {
            throw new RuntimeException('The updated GaugeIQ version could not be verified.');
        }

        // Verify the native decoder after the live tree has been swapped.
        // This catches permission regressions before an update is reported successful.
        $lightningDecoder = $this->root . '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning';
        clearstatcache(true, $lightningDecoder);
        if (!is_file($lightningDecoder) ||
            (fileperms($lightningDecoder) & 0777) !== 0750 ||
            !is_executable($lightningDecoder)) {
            throw new RuntimeException('The installed MTG lightning decoder does not have the required 0750 executable permissions.');
        }

        $autoload = $this->root . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('The updated GaugeIQ Web Push dependencies are missing.');
        }

        require_once $autoload;
        if (!class_exists('Minishlink\\WebPush\\WebPush')) {
            throw new RuntimeException('The updated GaugeIQ Web Push dependencies are invalid.');
        }

        $configPath = $this->root . '/config/local.php';
        if (!is_file($configPath)) {
            throw new RuntimeException('The existing GaugeIQ configuration was not preserved.');
        }

        require $this->root . '/app/Database.php';
        $config = require $configPath;
        $db = new Database($config);
        $pdo = $db->pdo();
        $pdo->query('SELECT 1');
        $pdo->query('SELECT version FROM gaugeiq_schema LIMIT 1')->fetchColumn();
    }

    /**
     * Clear PHP's shared opcode cache after replacing application files.
     * On shared hosting, opcache.validate_timestamps may be disabled, which
     * otherwise leaves old class constants (including the app version) live
     * after the files on disk have been replaced.
     */
    private function invalidateOpcache(): void
    {
        clearstatcache(true);
        if (function_exists('opcache_reset')) {
            if (@opcache_reset()) {
                return;
            }
            error_log('GaugeIQ update: OPcache reset was unavailable; attempting targeted invalidation.');
        }

        if (function_exists('opcache_invalidate')) {
            $criticalFiles = [
                $this->root . '/app/Version.php',
                $this->root . '/app/GaugeIQUpdater.php',
                $this->root . '/public/api/update-check.php',
            ];
            foreach ($criticalFiles as $file) {
                if (is_file($file)) {
                    @opcache_invalidate($file, true);
                }
            }
        }
    }

    /** Remove a file tree and report any failure instead of silently ignoring it. */
    private function removeTree(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path) && !file_exists($path) && !is_link($path);
        }
        if (!is_dir($path)) {
            return !file_exists($path) && !is_link($path);
        }

        $entries = @scandir($path);
        if (!is_array($entries)) {
            return false;
        }

        $removed = true;
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $item = $path . '/' . $entry;
            if (!$this->removeTree($item)) {
                $removed = false;
            }
        }

        if (!@rmdir($path) && is_dir($path)) {
            $removed = false;
        }
        return $removed && !file_exists($path) && !is_link($path);
    }
}