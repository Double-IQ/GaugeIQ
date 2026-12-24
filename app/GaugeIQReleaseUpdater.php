<?php
declare(strict_types=1);

/**
 * Safe, cPanel-native release installer.
 *
 * The installer runs only from the authenticated admin page. It downloads a
 * published ZIP/checksum pair, validates every archive path and PHP source,
 * then applies a journalled file transaction. Persistent configuration and
 * storage are never written by the release package.
 */
final class GaugeIQReleaseUpdater
{
    private const API = 'https://api.github.com/repos/Double-IQ/GaugeIQ/releases/latest';
    private const RETIRED_FILES = [
        'app/GaugeIQUpdater.php',
        'app/AutomaticReleaseUpdates.php',
        'public/admin-update.php',
        'public/admin-auto-updates.php',
        'public/api/update-check.php',
        'api/update-check.php',
        'cron/update-from-github.sh',
    ];

    private string $root;
    private string $workRoot;

    public function __construct(string $root)
    {
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('GaugeIQ installation directory could not be resolved.');
        }
        $this->root = rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->workRoot = $this->root . '/storage/update-work';
    }

    public function latestRelease(): array
    {
        $release = $this->requestJson(self::API);
        $tag = (string)($release['tag_name'] ?? '');
        if (!preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $match)) {
            throw new RuntimeException('GitHub returned an invalid production release tag.');
        }
        if (!empty($release['draft']) || !empty($release['prerelease'])) {
            throw new RuntimeException('The latest GitHub release is not a production release.');
        }

        $version = $match[1];
        $assets = [];
        foreach (($release['assets'] ?? []) as $asset) {
            if (isset($asset['name'], $asset['browser_download_url'])) {
                $assets[(string)$asset['name']] = (string)$asset['browser_download_url'];
            }
        }
        $zipName = 'GaugeIQ-' . $version . '.zip';
        $sumName = $zipName . '.sha256';
        if (empty($assets[$zipName]) || empty($assets[$sumName])) {
            throw new RuntimeException('The latest release is not ready: its ZIP and SHA-256 checksum must both be published.');
        }

        return [
            'version' => $version,
            'tag' => $tag,
            'name' => (string)($release['name'] ?? ('GaugeIQ ' . $tag)),
            'url' => (string)($release['html_url'] ?? ''),
            'zip_url' => $assets[$zipName],
            'checksum_url' => $assets[$sumName],
            'published_at' => (string)($release['published_at'] ?? ''),
        ];
    }

    public function install(array $release): string
    {
        if (!is_dir($this->workRoot) && !mkdir($this->workRoot, 0700, true) && !is_dir($this->workRoot)) {
            throw new RuntimeException('Could not create the updater lock directory.');
        }
        $lockPath = $this->workRoot . '/install.lock';
        $lockHandle = fopen($lockPath, 'c');
        if (!is_resource($lockHandle) || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockHandle)) fclose($lockHandle);
            throw new RuntimeException('Another GaugeIQ update is already running. No files were changed.');
        }
        try {
            return $this->installReleaseLocked($release);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function installReleaseLocked(array $release): string
    {
        if (!extension_loaded('curl') || !class_exists(ZipArchive::class)) {
            throw new RuntimeException('This hosting account needs the PHP cURL and ZIP extensions enabled before GaugeIQ can be updated.');
        }
        $version = (string)($release['version'] ?? '');
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            throw new RuntimeException('The selected release version is invalid.');
        }

        $this->recoverInterruptedInstall();
        if (!is_dir($this->workRoot) && !mkdir($this->workRoot, 0700, true) && !is_dir($this->workRoot)) {
            throw new RuntimeException('Could not create the temporary update workspace.');
        }
        if (!is_writable($this->workRoot)) {
            throw new RuntimeException('GaugeIQ storage is not writable by PHP; no files were changed.');
        }

        $transactionId = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
        $work = $this->workRoot . '/' . $transactionId;
        $stage = $work . '/stage';
        if (!mkdir($stage, 0700, true)) {
            $this->removeTree($work);
            throw new RuntimeException('Could not prepare the temporary update workspace.');
        }

        $zipPath = $work . '/release.zip';
        $sumPath = $work . '/release.sha256';
        try {
            $this->assertReleaseAssetUrl((string)$release['zip_url']);
            $this->assertReleaseAssetUrl((string)$release['checksum_url']);
            $this->download($release['zip_url'], $zipPath, 150 * 1024 * 1024);
            $this->download($release['checksum_url'], $sumPath, 4096);
            $checksumText = trim((string)file_get_contents($sumPath));
            if (!preg_match('/^([a-f0-9]{64})\s+\*?GaugeIQ-' . preg_quote($version, '/') . '\.zip$/i', $checksumText, $sumMatch)) {
                throw new RuntimeException('The release checksum file is malformed or does not match the package name.');
            }
            $actualHash = hash_file('sha256', $zipPath);
            if (!is_string($actualHash) || !hash_equals(strtolower($sumMatch[1]), strtolower($actualHash))) {
                throw new RuntimeException('The downloaded release failed SHA-256 verification. Your installation was not changed.');
            }

            $files = $this->extractAndValidate($zipPath, $stage, $version);
            $plan = [];
            foreach ($files as $relative => $stagedPath) {
                $plan[$relative] = $stagedPath;
            }
            foreach (self::RETIRED_FILES as $relative) {
                $plan[$relative] = null;
            }
            $this->applyTransaction($plan, $work, $work . '/journal.json');
            $this->removeTree($work);
            return $version;
        } catch (Throwable $error) {
            $journalPath = $work . '/journal.json';
            $journal = is_file($journalPath) ? json_decode((string)file_get_contents($journalPath), true) : null;
            if (is_array($journal) && empty($journal['complete'])) {
                throw new RuntimeException(
                    'The update was interrupted during activation. No backup copies were made; the staged transaction will resume automatically on the next updater run. Original error: '
                    . $error->getMessage(), 0, $error
                );
            }
            $this->removeTree($work);
            throw $error;
        }
    }

    private function assertReleaseAssetUrl(string $url): void
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (!str_starts_with($url, 'https://') ||
            !in_array($host, ['github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'], true)) {
            throw new RuntimeException('GitHub supplied an unexpected release asset URL.');
        }
    }

    private function requestJson(string $url): array
    {
        $body = $this->request($url, 1024 * 1024);
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('GitHub returned an unreadable release response.', 0, $error);
        }
        if (!is_array($data)) {
            throw new RuntimeException('GitHub returned an invalid release response.');
        }
        return $data;
    }

    private function request(string $url, int $maxBytes): string
    {
        if (!str_starts_with($url, 'https://')) {
            throw new RuntimeException('The release server must use HTTPS.');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Could not initialize the secure download connection.');
        }
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_USERAGENT => 'GaugeIQ-cPanel-Updater/1.0',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($ok === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Secure release request failed (HTTP ' . $status . '). ' . ($error ?: ''));
        }
        return $body;
    }

    private function download(string $url, string $destination, int $maxBytes): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw new RuntimeException('Release assets must be downloaded over HTTPS.');
        }
        $stream = fopen($destination, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Could not create a temporary release download.');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            fclose($stream);
            throw new RuntimeException('Could not initialize the release download.');
        }
        $written = 0;
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_USERAGENT => 'GaugeIQ-cPanel-Updater/1.0',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($stream, &$written, $maxBytes): int {
                $length = strlen($chunk);
                if ($written + $length > $maxBytes) {
                    return 0;
                }
                $count = fwrite($stream, $chunk);
                if ($count === false) {
                    return 0;
                }
                $written += $count;
                return $count;
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        fclose($stream);
        if ($ok === false || $status < 200 || $status >= 300 || $written < 1) {
            @unlink($destination);
            throw new RuntimeException('Release download failed (HTTP ' . $status . '). ' . ($error ?: ''));
        }
    }

    /** @return array<string,string> relative path => staged absolute path */
    private function extractAndValidate(string $zipPath, string $stage, string $version): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The downloaded release is not a valid ZIP archive.');
        }
        $prefix = 'GaugeIQ-' . $version . '/';
        $files = [];
        $versionFile = null;
        $expandedBytes = 0;
        if ($zip->numFiles > 10000) {
            $zip->close();
            throw new RuntimeException('The release ZIP contains too many entries.');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('~(^|/)\.\.(?:/|$)~', $name) || preg_match('/^[A-Za-z]:/', $name)) {
                    throw new RuntimeException('The release ZIP contains an unsafe file path.');
                }
                $entryStat = $zip->statIndex($i);
                $expandedBytes += (int)($entryStat['size'] ?? 0);
                if ($expandedBytes > 400 * 1024 * 1024) {
                    throw new RuntimeException('The release ZIP expands beyond the permitted package size.');
                }
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_starts_with($name, $prefix)) {
                    throw new RuntimeException('The release ZIP contains files outside its expected package folder.');
                }
                $relative = substr($name, strlen($prefix));
                if ($relative === '' || str_contains($relative, '\\')) {
                    throw new RuntimeException('The release ZIP contains an invalid path.');
                }
                $parts = explode('/', $relative);
                if (in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)) {
                    throw new RuntimeException('The release ZIP contains an unsafe path.');
                }

                $opsys = 0;
                $attributes = 0;
                $zip->getExternalAttributesIndex($i, $opsys, $attributes);
                $mode = ($attributes >> 16) & 0170000;
                if ($opsys === ZipArchive::OPSYS_UNIX && $mode === 0120000) {
                    throw new RuntimeException('The release ZIP contains a symbolic link; installation was stopped.');
                }

                if ($this->isPersistentPath($relative)) {
                    continue;
                }
                $target = $stage . '/' . $relative;
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                    throw new RuntimeException('Could not stage a release directory.');
                }
                $input = $zip->getStream($name);
                $output = fopen($target, 'xb');
                if ($input === false || $output === false) {
                    if (is_resource($input)) fclose($input);
                    throw new RuntimeException('Could not stage a release file.');
                }
                $copied = stream_copy_to_stream($input, $output);
                fclose($input);
                fclose($output);
                if ($copied === false) {
                    throw new RuntimeException('A release file could not be extracted completely.');
                }
                $permissions = ($attributes >> 16) & 0777;
                chmod($target, ($permissions & 0111) ? 0755 : 0644);
                if (str_ends_with(strtolower($relative), '.php')) {
                    $source = file_get_contents($target);
                    if (!is_string($source)) {
                        throw new RuntimeException('Could not validate a PHP release file.');
                    }
                    try {
                        token_get_all($source, TOKEN_PARSE);
                    } catch (ParseError $error) {
                        throw new RuntimeException('The release contains invalid PHP in ' . $relative . '.', 0, $error);
                    }
                }
                if ($relative === 'app/Version.php') {
                    $versionFile = file_get_contents($target);
                }
                $files[$relative] = $target;
            }
        } finally {
            $zip->close();
        }
        if (!isset($files['app/Version.php']) || !is_string($versionFile) ||
            !preg_match("/VERSION\s*=\s*['\"]" . preg_quote($version, '/') . "['\"]/", $versionFile)) {
            throw new RuntimeException('The package version does not match the verified release tag.');
        }
        if (!isset($files['vendor/autoload.php'])) {
            throw new RuntimeException('The release package is incomplete: Composer dependencies are missing.');
        }
        return $files;
    }

    private function isPersistentPath(string $relative): bool
    {
        return $relative === 'config/local.php'
            || $relative === 'config/observed-feeds.env'
            || $relative === 'config/installed.lock'
            || str_starts_with($relative, 'storage/')
            || $relative === 'storage'
            || str_starts_with($relative, '.git/')
            || str_starts_with($relative, '.github/');
    }

    private function applyTransaction(array $plan, string $work, string $journalPath): void
    {
        // Keep the version marker last: it is changed only after every other
        // application file and retired updater entry point is ready.
        $versionPath = 'app/Version.php';
        $versionFile = $plan[$versionPath] ?? null;
        unset($plan[$versionPath]);
        $ordered = [];
        foreach ($plan as $relative => $stagedPath) if ($stagedPath !== null) $ordered[$relative] = $stagedPath;
        foreach ($plan as $relative => $stagedPath) if ($stagedPath === null) $ordered[$relative] = null;
        if ($versionFile !== null) $ordered[$versionPath] = $versionFile;

        $entries = [];
        $preparedTemps = [];
        try {
            foreach ($ordered as $relative => $stagedPath) {
                $target = $this->safeTarget($relative);
                if (is_link($target) || (file_exists($target) && !is_file($target))) {
                    throw new RuntimeException('Refusing to replace a non-regular application path: ' . $relative);
                }
                if ($stagedPath === null) {
                    $entries[] = ['path' => $relative, 'delete' => true];
                    continue;
                }
                $directory = dirname($target);
                if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new RuntimeException('Could not create application directory for ' . $relative . '.');
                }
                $temporaryRelative = $relative . '.gaugeiq-new-' . bin2hex(random_bytes(5));
                $temporary = $this->safeTarget($temporaryRelative);
                if (!copy($stagedPath, $temporary)) {
                    throw new RuntimeException('Could not prepare application file ' . $relative . '.');
                }
                $mode = (fileperms($stagedPath) & 0111) ? 0755 : 0644;
                chmod($temporary, $mode);
                $preparedTemps[] = $temporary;
                $entries[] = [
                    'path' => $relative,
                    'temporary' => $temporaryRelative,
                    'staged' => 'stage/' . $relative,
                    'sha256' => hash_file('sha256', $stagedPath),
                    'mode' => $mode,
                    'delete' => false,
                ];
            }
            $this->writeJournal($journalPath, ['entries' => $entries, 'complete' => false]);
        } catch (Throwable $error) {
            foreach ($preparedTemps as $temporary) @unlink($temporary);
            throw $error;
        }
        $this->completeJournal($work, $journalPath);
    }

    private function completeJournal(string $work, string $journalPath): void
    {
        if (!is_file($journalPath)) return;
        $journal = json_decode((string)file_get_contents($journalPath), true);
        if (!is_array($journal) || !isset($journal['entries']) || !is_array($journal['entries'])) {
            throw new RuntimeException('The update transaction journal is unreadable.');
        }
        foreach ($journal['entries'] as $entry) {
            $relative = (string)($entry['path'] ?? '');
            if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
                throw new RuntimeException('The update transaction journal contains an unsafe path.');
            }
            $target = $this->safeTarget($relative);
            if (!empty($entry['delete'])) {
                if (is_link($target) || (file_exists($target) && !is_file($target))) {
                    throw new RuntimeException('Refusing to remove a non-regular application path: ' . $relative);
                }
                if (is_file($target) && !unlink($target)) {
                    throw new RuntimeException('Could not remove retired updater file ' . $relative . '.');
                }
                continue;
            }

            $temporaryRelative = (string)($entry['temporary'] ?? '');
            $stagedRelative = (string)($entry['staged'] ?? '');
            if ($temporaryRelative === '' || $stagedRelative === '' ||
                str_contains($temporaryRelative, '..') || str_contains($stagedRelative, '..') ||
                str_starts_with($temporaryRelative, '/') || str_starts_with($stagedRelative, '/')) {
                throw new RuntimeException('The update transaction journal contains an invalid staged path.');
            }
            $temporary = $this->safeTarget($temporaryRelative);
            $expectedHash = (string)($entry['sha256'] ?? '');
            if (!preg_match('/^[a-f0-9]{64}$/', $expectedHash)) {
                throw new RuntimeException('The update transaction journal contains an invalid file hash.');
            }
            if (is_file($temporary)) {
                $temporaryHash = hash_file('sha256', $temporary);
                if (!is_string($temporaryHash) || !hash_equals($expectedHash, $temporaryHash)) {
                    throw new RuntimeException('A prepared update file failed its integrity check: ' . $relative . '.');
                }
            } else {
                $targetHash = is_file($target) ? hash_file('sha256', $target) : false;
                if (is_string($targetHash) && hash_equals($expectedHash, $targetHash)) continue;
                $staged = $work . '/' . $stagedRelative;
                if (!is_file($staged) || !copy($staged, $temporary)) {
                    throw new RuntimeException('Could not recreate a prepared update file: ' . $relative . '.');
                }
                chmod($temporary, (int)($entry['mode'] ?? 0644));
            }
            if (!rename($temporary, $target)) {
                throw new RuntimeException('Could not activate application file ' . $relative . '.');
            }
            chmod($target, (int)($entry['mode'] ?? 0644));
        }
        $journal['complete'] = true;
        $this->writeJournal($journalPath, $journal);
    }

    public function recoverPendingInstall(): void
    {
        $this->recoverInterruptedInstall();
    }

    private function safeTarget(string $relative): string
    {
        $target = $this->root . '/' . $relative;
        $parent = dirname($target);
        $rootPrefix = $this->root . DIRECTORY_SEPARATOR;
        $probe = $parent;
        while ($probe !== $this->root && !is_dir($probe)) {
            $probe = dirname($probe);
        }
        $resolved = realpath($probe);
        if ($resolved === false || ($resolved !== $this->root && !str_starts_with($resolved . DIRECTORY_SEPARATOR, $rootPrefix))) {
            throw new RuntimeException('An application path resolves outside the GaugeIQ installation.');
        }
        return $target;
    }

    private function writeJournal(string $path, array $journal): void
    {
        $temporary = $path . '.tmp';
        $json = json_encode($journal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            throw new RuntimeException('Could not record the update transaction safely.');
        }
        chmod($path, 0600);
    }

    private function rollbackJournal(string $journalPath, string $rollback): void
    {
        if (!is_file($journalPath)) {
            return;
        }
        $journal = json_decode((string)file_get_contents($journalPath), true);
        if (!is_array($journal) || !isset($journal['entries']) || !is_array($journal['entries'])) {
            throw new RuntimeException('The update recovery journal is unreadable.');
        }
        foreach (array_reverse($journal['entries']) as $entry) {
            $relative = (string)($entry['path'] ?? '');
            if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
                throw new RuntimeException('The update recovery journal contains an unsafe path.');
            }
            $target = $this->safeTarget($relative);
            if (!empty($entry['had_old'])) {
                $backup = $rollback . '/' . $relative;
                if (!is_file($backup)) {
                    throw new RuntimeException('A rollback file is missing for ' . $relative . '.');
                }
                $directory = dirname($target);
                if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new RuntimeException('Could not restore an application directory.');
                }
                $temporary = $target . '.gaugeiq-restore-' . bin2hex(random_bytes(4));
                if (!copy($backup, $temporary) || !rename($temporary, $target)) {
                    @unlink($temporary);
                    throw new RuntimeException('Could not restore ' . $relative . '.');
                }
                chmod($target, (int)($entry['mode'] ?? 0644));
            } elseif (is_file($target) && !unlink($target)) {
                throw new RuntimeException('Could not remove partially installed file ' . $relative . '.');
            }
        }
    }

    private function recoverInterruptedInstall(): void
    {
        if (!is_dir($this->workRoot)) return;
        $items = glob($this->workRoot . '/*', GLOB_ONLYDIR) ?: [];
        foreach ($items as $work) {
            $journal = $work . '/journal.json';
            if (is_file($journal)) {
                $data = json_decode((string)file_get_contents($journal), true);
                if (!is_array($data)) {
                    throw new RuntimeException('An interrupted update has an unreadable journal in storage/update-work.');
                }
                if (empty($data['complete'])) $this->completeJournal($work, $journal);
            }
            $this->removeTree($work);
        }
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            if (is_file($path) || is_link($path)) @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $this->removeTree($path . '/' . $name);
        }
        @rmdir($path);
    }
}
