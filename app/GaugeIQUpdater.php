<?php
declare(strict_types=1);

final class GaugeIQUpdater
{
    private string $root;
    private string $storage;
    private ?string $githubToken = null;
    private const RELEASE_CACHE_TTL = 60;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
        $this->storage = $this->root . '/storage/update';
        $configPath = $this->root . '/config/local.php';
        if (is_file($configPath)) {
            $config = require $configPath;
            $token = is_array($config) ? ($config['github_actions']['token'] ?? null) : null;
            if (is_string($token) && trim($token) !== '') {
                $this->githubToken = trim($token);
            }
        }
    }

    /** Return only a recently verified release metadata cache. */
    private function readReleaseCache(): ?array
    {
        $path = $this->storage . '/latest-release.json';
        if (!is_file($path) || (time() - (int)@filemtime($path)) > self::RELEASE_CACHE_TTL) {
            return null;
        }
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data) || !is_array($data['release'] ?? null)) {
            return null;
        }
        return $data;
    }

    /** Cache only complete, correctly-shaped release assets. */
    private function writeReleaseCache(array $release): void
    {
        if (empty($release['assets_ready']) ||
            !is_string($release['package_url'] ?? null) ||
            !is_string($release['checksum_url'] ?? null) ||
            !preg_match('/^\\d+\\.\\d+\\.\\d+(?:-[A-Za-z0-9.-]+)?$/', (string)($release['latest_version'] ?? '')) ||
            ($release['release_tag'] ?? '') !== 'v' . $release['latest_version']) {
            return;
        }
        if (!is_dir($this->storage) && !@mkdir($this->storage, 0750, true) && !is_dir($this->storage)) {
            return;
        }
        $path = $this->storage . '/latest-release.json';
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $payload = json_encode(['cached_at' => time(), 'release' => $release], JSON_UNESCAPED_SLASHES);
        if ($payload !== false && @file_put_contents($temporary, $payload, LOCK_EX) !== false) {
            @chmod($temporary, 0640);
            if (!@rename($temporary, $path)) @unlink($temporary);
        } else {
            @unlink($temporary);
        }
    }


    /**
     * Retrieve the latest published stable GitHub Release and its expected assets.
     * Asset names and URLs are derived from the tag, never accepted from the browser.
     */
    public function latestReleaseInfo(bool $forceRefresh = false): array
    {
        if (!$forceRefresh) {
            $cached = $this->readReleaseCache();
            if (is_array($cached['release'] ?? null)) {
                return $cached['release'];
            }
        }
        $url = 'https://api.github.com/repos/Double-IQ/GaugeIQ/releases/latest';
        $body = false;
        $status = 0;
        $errors = [];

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
                    CURLOPT_HTTPHEADER => [
                        'Accept: application/vnd.github+json',
                        'X-GitHub-Api-Version: 2022-11-28',
                        ...($this->githubToken !== null ? ['Authorization: Bearer ' . $this->githubToken] : []),
                    ],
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
                    'header' => "Accept: application/vnd.github+json\r\n" .
                        "X-GitHub-Api-Version: 2022-11-28\r\n" .
                        "User-Agent: GaugeIQ-Updater\r\n" .
                        ($this->githubToken !== null ? "Authorization: Bearer " . $this->githubToken . "\r\n" : ''),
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
            if (!is_array($asset)) {
                continue;
            }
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

        $publicBackup = $this->createPublicBackup();
        try {
            $this->swapApplication($stage);
            $this->runDatabaseMigration();
            $this->healthCheck($version);
        } catch (Throwable $e) {
            try {
                $this->restorePublicBackup($publicBackup);
            } catch (Throwable $rollbackError) {
                error_log('GaugeIQ public-file rollback failed: ' . $rollbackError->getMessage());
            }
            throw $e;
        }

        $this->discardPublicBackup($publicBackup);
        $this->invalidateOpcache();
        return ['version' => $version];
        } finally {
            $this->removeTree($stage);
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

    /**
     * Keep a short-lived rollback copy of public assets only while activation
     * is being verified. Application files and the database are never backed up.
     */
    private function createPublicBackup(): string
    {
        $source = $this->root . '/public';
        if (!is_dir($source)) {
            throw new RuntimeException('The existing public directory is missing.');
        }

        $backup = $this->storage . '/.gaugeiq-public-backup-' . bin2hex(random_bytes(6));
        if (!mkdir($backup, 0750, true)) {
            throw new RuntimeException('Unable to create the temporary public rollback directory.');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $target = $backup . '/' . $relative;
            if ($item->isDir()) {
                if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                    $this->discardPublicBackup($backup);
                    throw new RuntimeException('Unable to stage the temporary public rollback directory.');
                }
            } elseif ($item->isFile()) {
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                    $this->discardPublicBackup($backup);
                    throw new RuntimeException('Unable to stage the temporary public rollback directory.');
                }
                if (!copy($item->getPathname(), $target)) {
                    $this->discardPublicBackup($backup);
                    throw new RuntimeException('Unable to copy a public file for temporary rollback.');
                }
                @chmod($target, 0644);
            }
        }
        return $backup;
    }

    private function restorePublicBackup(string $backup): void
    {
        if (!is_dir($backup)) {
            throw new RuntimeException('The temporary public rollback directory is missing.');
        }
        $public = $this->root . '/public';
        $this->removeTree($public);
        if (!mkdir($public, 0755, true)) {
            throw new RuntimeException('Unable to restore the public directory.');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($backup, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($backup) + 1);
            $target = $public . '/' . $relative;
            if ($item->isDir()) {
                if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                    throw new RuntimeException('Unable to restore a public directory.');
                }
            } elseif ($item->isFile()) {
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
                    throw new RuntimeException('Unable to restore a public directory.');
                }
                if (!copy($item->getPathname(), $target)) {
                    throw new RuntimeException('Unable to restore a public file.');
                }
                @chmod($target, 0644);
            }
        }
        $this->discardPublicBackup($backup);
    }

    private function discardPublicBackup(string $backup): void
    {
        $expectedPrefix = $this->storage . '/.gaugeiq-public-backup-';
        if (str_starts_with($backup, $expectedPrefix)) {
            $this->removeTree($backup);
        }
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
        @chmod($target, $this->fileMode($target));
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
        $output = @fopen($target, 'wb');
        if ($output === false) {
            throw new RuntimeException('Unable to open the GaugeIQ release file for writing.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FILE => $output,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_USERAGENT => 'GaugeIQ Updater',
            CURLOPT_HTTPHEADER => ['Accept: application/octet-stream'],
        ]);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        $downloaded = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $error = curl_error($ch);
        curl_close($ch);
        if (!fflush($output)) {
            $downloaded = false;
            $error = $error !== '' ? $error : 'Unable to flush the downloaded release to disk.';
        }
        fclose($output);

        if ($downloaded !== true || $code < 200 || $code >= 300) {
            @unlink($target);
            throw new RuntimeException('Unable to download the GaugeIQ release.' . ($error !== '' ? ' ' . $error : ''));
        }

        $effectiveHost = strtolower((string)parse_url($effectiveUrl, PHP_URL_HOST));
        if (!in_array($effectiveHost, [
            'github.com',
            'objects.githubusercontent.com',
            'release-assets.githubusercontent.com',
        ], true)) {
            @unlink($target);
            throw new RuntimeException('The release download redirected to an untrusted host.');
        }

        if (!is_file($target) || filesize($target) === 0) {
            @unlink($target);
            throw new RuntimeException('The downloaded GaugeIQ release is empty.');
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

        $lock = $this->storage . '/update.lock';
        if (is_file($lock) && (time() - (int)@filemtime($lock)) < 3600) {
            throw new RuntimeException('Another GaugeIQ update is already in progress.');
        }
        if (is_file($lock)) {
            @unlink($lock);
        }
        $handle = @fopen($lock, 'x');
        if ($handle === false) {
            throw new RuntimeException('Unable to lock the GaugeIQ update process.');
        }
        fwrite($handle, (string)getmypid());
        fclose($handle);
    }

    private function releaseLock(): void
    {
        @unlink($this->storage . '/update.lock');
    }



    /**
     * Clear stale PHP bytecode after the release files have been replaced.
     */
    private function invalidateOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->root . '/app/Version.php', true);
        }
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
