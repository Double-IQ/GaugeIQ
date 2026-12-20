<?php
declare(strict_types=1);

/**
 * Downloads published native H60B grids through the GitHub API's raw blob
 * endpoint, with raw.githubusercontent.com as a fallback. Some shared-hosting
 * networks cannot resolve or reach raw.githubusercontent.com even though
 * api.github.com is reachable by GaugeIQ's release updater.
 */
final class GitHubH60BDataDownloader
{
    private const API = 'https://api.github.com/repos/Double-IQ/GaugeIQ';
    private const RAW = 'https://raw.githubusercontent.com/Double-IQ/GaugeIQ/h60b-data/';
    private static ?array $tree = null;

    public static function download(string $path, string $token = ''): ?string
    {
        $apiBody = self::downloadFromApi($path, $token);
        if (is_string($apiBody)) {
            return $apiBody;
        }

        if (!self::isAllowedPath($path)) {
            throw new InvalidArgumentException('Only published native H60B grid paths may be downloaded.');
        }
        [$status, $body] = self::request(
            self::RAW . $path,
            self::apiHeaders('', 'application/octet-stream'),
            45
        );
        return $status === 200 && self::isValidPayload($path, $body) ? $body : null;
    }

    /**
     * Fetch only through api.github.com. Exposed separately so CI can prove
     * production's shared-hosting fallback does not depend on raw.githubusercontent.com.
     */
    public static function downloadFromApi(string $path, string $token = ''): ?string
    {
        if (!self::isAllowedPath($path)) {
            throw new InvalidArgumentException('Only published native H60B grid paths may be downloaded.');
        }
        $token = trim($token);
        try {
            $tree = self::publishedTree($token);
            $sha = (string)($tree[$path] ?? '');
            if (preg_match('/^[a-f0-9]{40}$/i', $sha) !== 1) {
                return null;
            }
            $blobUrl = self::API . '/git/blobs/' . $sha;
            $blobHeaders = self::apiHeaders($token, 'application/vnd.github.raw');
            [$status, $body] = self::request($blobUrl, $blobHeaders, 60);
            if (in_array($status, [401, 403], true) && $token !== '') {
                [$status, $body] = self::request(
                    $blobUrl,
                    self::apiHeaders('', 'application/vnd.github.raw'),
                    60
                );
            }
            if ($status === 200 && self::isValidPayload($path, $body)) {
                return $body;
            }
            if ($status === 200) {
                $blob = json_decode($body, true);
                if (is_array($blob) && ($blob['encoding'] ?? '') === 'base64' &&
                    is_string($blob['content'] ?? null)) {
                    $decoded = base64_decode(preg_replace('/\\s+/', '', $blob['content']), true);
                    if (is_string($decoded) && self::isValidPayload($path, $decoded)) {
                        return $decoded;
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    private static function isAllowedPath(string $path): bool
    {
        return $path === 'latest.h60b.gz' || $path === 'manifest.json' ||
            preg_match('#^observations/\\d{8}T\\d{4}Z\\.h60b\\.gz$#D', $path) === 1;
    }

    private static function publishedTree(string $token): array
    {
        if (self::$tree !== null) {
            return self::$tree;
        }
        $treeUrl = self::API . '/git/trees/h60b-data?recursive=1';
        [$status, $body] = self::request(
            $treeUrl,
            self::apiHeaders($token, 'application/vnd.github+json'),
            30
        );
        if (in_array($status, [401, 403], true) && $token !== '') {
            [$status, $body] = self::request(
                $treeUrl,
                self::apiHeaders('', 'application/vnd.github+json'),
                30
            );
        }
        if ($status !== 200 || !is_string($body)) {
            throw new RuntimeException('GitHub API could not list the published H60B archive (HTTP ' . $status . ').');
        }
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !is_array($decoded['tree'] ?? null) ||
            !empty($decoded['truncated'])) {
            throw new RuntimeException('GitHub API returned an incomplete H60B archive index.');
        }
        $tree = [];
        foreach ($decoded['tree'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $path = (string)($entry['path'] ?? '');
            $sha = (string)($entry['sha'] ?? '');
            if (($path === 'latest.h60b.gz' || $path === 'manifest.json' ||
                preg_match('#^observations/\d{8}T\d{4}Z\.h60b\.gz$#D', $path) === 1) &&
                preg_match('/^[a-f0-9]{40}$/i', $sha) === 1) {
                $tree[$path] = $sha;
            }
        }
        if (!isset($tree['latest.h60b.gz']) || !isset($tree['manifest.json'])) {
            throw new RuntimeException('The published H60B archive does not contain its latest native grid and manifest.');
        }
        self::$tree = $tree;
        return $tree;
    }

    private static function apiHeaders(string $token, string $accept): array
    {
        $headers = [
            'Accept: ' . $accept,
            'User-Agent: GaugeIQ-H60B-Native-Grid/1.0',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return $headers;
    }

    /** @return array{0:int,1:string} */
    private static function request(string $url, array $headers, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => $timeout,
                    'follow_location' => 0,
                    'ignore_errors' => true,
                    'header' => implode("\r\n", $headers),
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            $status = 0;
            foreach (($http_response_header ?? []) as $header) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $header, $match) === 1) {
                    $status = (int)$match[1];
                }
            }
            return [$status, is_string($body) ? $body : ''];
        }

        $curl = curl_init($url);
        if ($curl === false) {
            return [0, ''];
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'GaugeIQ-H60B-Native-Grid/1.0',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return [$status, is_string($body) ? $body : ''];
    }

    private static function isValidPayload(string $path, string $body): bool
    {
        if ($path === 'manifest.json') {
            $manifest = json_decode($body, true);
            return is_array($manifest) &&
                ($manifest['source'] ?? '') === 'H-SAF H60B native NetCDF' &&
                is_array($manifest['frames'] ?? null);
        }
        return self::isGzip($body);
    }

    private static function isGzip(string $body): bool
    {
        return strlen($body) > 20 && substr($body, 0, 2) === "\x1f\x8b";
    }
}
