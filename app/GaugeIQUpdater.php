<?php
declare(strict_types=1);

final class GaugeIQUpdater
{
    private string $root;
    private string $storage;
    private string $githubToken = '';
    /** @var resource|null Held for the full lifetime of an update. */
    private $updateLockHandle = null;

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
        $backup = null;
        $preserveBackup = false;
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

        if (is_dir($stage)) {
            $this->removeTree($stage);
        }
        mkdir($stage, 0750, true);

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

        // The updater streams ZIP entries into newly-created files, which means
        // the server umask strips Git's executable bit. Restore the one native
        // runtime executable explicitly before the staged release can be swapped in.
        $lightningDecoder = $stage . '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning';
        if (!is_file($lightningDecoder) || !@chmod($lightningDecoder, 0750) || !is_executable($lightningDecoder)) {
            throw new RuntimeException('The MTG lightning decoder could not be installed with executable permissions. The existing GaugeIQ installation was left unchanged.');
        }

        $backup = $this->storage . '/backup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        if (!mkdir($backup, 0750, true) && !is_dir($backup)) {
            throw new RuntimeException('Unable to create the update backup.');
        }
        $this->backupApplication($backup);
        $databaseBackup = $this->backupDatabase($backup);

        try {
            $this->swapApplication($stage);
            $this->runDatabaseMigration();
            $this->healthCheck($version);
            $this->invalidateOpcache();
        } catch (Throwable $e) {
            $rollbackSucceeded = true;
            try {
                $this->restoreApplication($backup);
            } catch (Throwable $rollbackError) {
                $rollbackSucceeded = false;
                error_log('GaugeIQ application rollback failed: ' . $rollbackError->getMessage());
            }
            if (is_array($databaseBackup)) {
                try {
                    $this->restoreDatabase($databaseBackup);
                } catch (Throwable $databaseRollbackError) {
                    $rollbackSucceeded = false;
                    error_log('GaugeIQ database rollback failed: ' . $databaseRollbackError->getMessage());
                }
            }
            // Keep the recovery snapshot only if rollback itself failed. It may
            // be needed for manual recovery; otherwise it is safe to discard.
            $preserveBackup = !$rollbackSucceeded;
            throw $e;
        }

        // The new release has passed its health check; the rollback snapshot
        // is no longer needed and must not accumulate between updates.
        $this->removeTree($backup);
        $backup = null;
        return ['version' => $version];
        } finally {
            $this->removeTree($stage);
            @unlink($zipPath);
            @unlink($checksumPath);
            if (is_string($backup) && !$preserveBackup) {
                $this->removeTree($backup);
            }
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

    private function backupApplication(string $backup): void
    {
        foreach (array_diff(scandir($this->root) ?: [], ['.', '..', 'storage', '.git', '.github']) as $entry) {
            if ($entry === 'config') {
                $this->backupConfig($backup . '/config');
                continue;
            }
            $source = $this->root . '/' . $entry;
            $target = $backup . '/' . $entry;
            if ($entry === 'tools' && is_dir($source)) {
                // H60B inspection scripts are a temporary acquisition/diagnostic
                // worker, not application state. Do not duplicate their large
                // dependency/tool tree in every update rollback snapshot.
                // Other native tools (including the MTG-LI decoder) retain the
                // normal rollback behaviour.
                if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
                    throw new RuntimeException('Unable to create the update backup.');
                }
                foreach (array_diff(scandir($source) ?: [], ['.', '..', 'h60b-inspect']) as $toolEntry) {
                    $this->copyTree($source . '/' . $toolEntry, $target . '/' . $toolEntry);
                }
            } elseif (is_dir($source)) {
                $this->copyTree($source, $target);
            } elseif (is_file($source)) {
                copy($source, $target);
            }
        }
    }

    private function backupConfig(string $target): void
    {
        if (!is_dir($target)) {
            mkdir($target, 0750, true);
        }
        $source = $this->root . '/config';
        foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $entry) {
            if (in_array($entry, ['local.php', 'installed.lock'], true)) {
                continue;
            }
            $this->copyTree($source . '/' . $entry, $target . '/' . $entry);
        }
    }

    private function restoreApplication(string $backup): void
    {
        // Release packages do not replace repository metadata. Keep the live
        // cPanel Git checkout intact during rollback rather than copying .git.
        foreach (array_diff(scandir($this->root) ?: [], ['.', '..', 'storage', '.git', '.github']) as $entry) {
            if ($entry === 'config') {
                continue;
            }
            $path = $this->root . '/' . $entry;
            // The H60B inspection worker is intentionally excluded from update
            // backups. Keep the live tools tree during rollback and merge the
            // backed-up tool files into it, leaving tools/h60b-inspect in place.
            if ($entry === 'tools') {
                continue;
            }
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        foreach (array_diff(scandir($backup) ?: [], ['.', '..']) as $entry) {
            if ($entry === '.database') {
                continue;
            }
            $this->copyTree($backup . '/' . $entry, $this->root . '/' . $entry);
        }

        $backupConfig = $backup . '/config';
        if (is_dir($backupConfig)) {
            foreach (array_diff(scandir($backupConfig) ?: [], ['.', '..']) as $entry) {
                $this->copyTree($backupConfig . '/' . $entry, $this->root . '/config/' . $entry);
            }
        }
    }

    private function copyTree(string $source, string $target): void
    {
        if (is_dir($source)) {
            $mode = $this->directoryMode($target);
            if (!is_dir($target) && !mkdir($target, $mode, true) && !is_dir($target)) {
                throw new RuntimeException('Unable to create the update backup.');
            }
            @chmod($target, $mode);
            foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $entry) {
                $this->copyTree($source . '/' . $entry, $target . '/' . $entry);
            }
            return;
        }
        $parent = dirname($target);
        if (!is_dir($parent)) {
            $parentMode = $this->directoryMode($parent);
            if (!mkdir($parent, $parentMode, true) && !is_dir($parent)) {
                throw new RuntimeException('Unable to create the update backup.');
            }
        }
        if (!copy($source, $target)) {
            throw new RuntimeException('Unable to create the update backup.');
        }
        @chmod($target, $this->fileMode($target));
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

    private function replaceDirectory(string $source, string $target): void
    {
        if (is_dir($target)) {
            $this->removeTree($target);
        } elseif (file_exists($target)) {
            unlink($target);
        }
        $mode = $this->directoryMode($target);
        if (!mkdir($target, $mode, true) && !is_dir($target)) {
            throw new RuntimeException('Unable to create an application directory.');
        }
        @chmod($target, $mode);
        foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $entry) {
            $this->replacePath($source . '/' . $entry, $target . '/' . $entry);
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
        if (file_exists($target)) {
            unlink($target);
        }
        if (!copy($source, $target)) {
            throw new RuntimeException('Unable to install a release file.');
        }

        // Application files normally use the restrictive 0640 mode, but the
        // native MTG decoder must retain its executable bit after the staged
        // tree is copied into the live installation.
        $mode = str_ends_with(
            $target,
            '/tools/mtg-lightning/native/linux-x86_64/bin/decode_lightning'
        ) ? 0750 : $this->fileMode($target);
        if (!@chmod($target, $mode) || ($mode === 0750 && !is_executable($target))) {
            throw new RuntimeException('Unable to apply the required permissions to a release file.');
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



    private function backupDatabase(string $backup): ?array
    {
        $configPath = $this->root . '/config/local.php';
        if (!is_file($configPath)) {
            throw new RuntimeException('The existing GaugeIQ configuration is missing.');
        }
        $config = require $configPath;
        $database = is_array($config) ? ($config['database'] ?? []) : [];
        if (strtolower((string)($database['driver'] ?? 'sqlite')) !== 'sqlite') {
            // Automatic deployment is currently gated to SQLite. The manual
            // updater retains its existing MySQL support, but no MySQL dump is
            // claimed to exist when rollback is attempted.
            return null;
        }

        $databasePath = (string)($database['path'] ?? '');
        if ($databasePath === '' || !is_file($databasePath)) {
            throw new RuntimeException('The existing SQLite database could not be found for backup.');
        }

        $backupDirectory = $backup . '/.database';
        if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0750, true) && !is_dir($backupDirectory)) {
            throw new RuntimeException('Unable to create the database backup directory.');
        }
        $backupPath = $backupDirectory . '/gaugeiq.sqlite';
        $pdo = new PDO('sqlite:' . $databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->exec('PRAGMA wal_checkpoint(FULL)');

        try {
            // VACUUM INTO creates a compact, transactionally consistent backup,
            // but it is unavailable in SQLite versions older than 3.27.0.
            $pdo->exec('VACUUM INTO ' . $pdo->quote($backupPath));
        } catch (PDOException $e) {
            $message = $e->getMessage();
            $unsupportedVacuumInto =
                stripos($message, 'near "INTO": syntax error') !== false ||
                (stripos($message, 'syntax error') !== false && stripos($message, 'INTO') !== false);

            if (!$unsupportedVacuumInto) {
                throw $e;
            }

            // Compatibility path for older SQLite libraries: checkpoint WAL,
            // hold a write lock while copying the database file, then verify
            // the copied database before allowing the update to continue.
            @unlink($backupPath);
            $journalMode = strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
            $copied = false;

            for ($attempt = 0; $attempt < 3; $attempt++) {
                $checkpoint = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM);
                if (!is_array($checkpoint) || (int)($checkpoint[0] ?? 1) !== 0) {
                    throw new RuntimeException('SQLite could not safely checkpoint the database before the update backup.');
                }

                $pdo->exec('BEGIN IMMEDIATE');
                $transactionOpen = true;
                try {
                    if ($journalMode === 'wal') {
                        $walPath = $databasePath . '-wal';
                        clearstatcache(true, $walPath);
                        if (is_file($walPath) && (int)filesize($walPath) > 0) {
                            $pdo->exec('ROLLBACK');
                            $transactionOpen = false;
                            continue;
                        }
                    }

                    if (!copy($databasePath, $backupPath)) {
                        throw new RuntimeException('Unable to copy the SQLite database for the update backup.');
                    }

                    $pdo->exec('COMMIT');
                    $transactionOpen = false;
                    $copied = true;
                    break;
                } catch (Throwable $copyError) {
                    if ($transactionOpen) {
                        try {
                            $pdo->exec('ROLLBACK');
                        } catch (Throwable) {
                            // Preserve the original copy/lock error.
                        }
                    }
                    @unlink($backupPath);
                    throw $copyError;
                }
            }

            if (!$copied) {
                throw new RuntimeException('SQLite kept receiving writes while the backup was being created. Retry the update when the monitor is idle.');
            }

            $verify = new PDO('sqlite:' . $backupPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $integrity = (string)$verify->query('PRAGMA integrity_check')->fetchColumn();
            $verify = null;
            if ($integrity !== 'ok') {
                @unlink($backupPath);
                throw new RuntimeException('The copied SQLite database backup failed its integrity check.');
            }
        }

        $pdo = null;

        if (!is_file($backupPath) || filesize($backupPath) === 0) {
            throw new RuntimeException('The SQLite database backup could not be verified.');
        }

        return [
            'driver' => 'sqlite',
            'path' => $databasePath,
            'backup' => $backupPath,
        ];
    }

    private function restoreDatabase(array $databaseBackup): void
    {
        if (($databaseBackup['driver'] ?? '') !== 'sqlite') {
            return;
        }
        $source = (string)($databaseBackup['path'] ?? '');
        $backup = (string)($databaseBackup['backup'] ?? '');
        if ($source === '' || !is_file($backup)) {
            throw new RuntimeException('The SQLite rollback snapshot is missing.');
        }

        $temporary = $source . '.restore-' . bin2hex(random_bytes(6));
        if (!copy($backup, $temporary)) {
            throw new RuntimeException('Unable to prepare the SQLite rollback snapshot.');
        }

        // The updater runs without an open application DB connection here.
        // Clear SQLite sidecars before replacing the database with its snapshot.
        @unlink($source . '-wal');
        @unlink($source . '-shm');
        if (!rename($temporary, $source)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to restore the SQLite database snapshot.');
        }
        @chmod($source, 0640);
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

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $item = $path . '/' . $entry;
            is_dir($item) && !is_link($item) ? $this->removeTree($item) : @unlink($item);
        }
        @rmdir($path);
    }
}
