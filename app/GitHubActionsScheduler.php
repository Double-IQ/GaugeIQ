<?php
declare(strict_types=1);

/**
 * Keeps the observed H60B publisher moving when GitHub's native schedule
 * service drops an event. The existing cPanel monitor cron is the fallback
 * scheduler; a successful H60B run starts MTG-LI through workflow_run.
 */
final class GitHubActionsScheduler
{
    private const API = 'https://api.github.com/repos/Double-IQ/GaugeIQ';
    private string $token;

    public function __construct(string $token)
    {
        $this->token = trim($token);
        if ($this->token === '') {
            throw new InvalidArgumentException('A GitHub Actions token is required.');
        }
    }

    public function ensureH60BPublisherRecent(): array
    {
        $response = $this->request(
            'GET',
            '/actions/workflows/h60b-inspect.yml/runs?branch=main&per_page=10'
        );
        $runs = is_array($response['workflow_runs'] ?? null) ? $response['workflow_runs'] : [];
        $now = time();

        foreach ($runs as $run) {
            if (!is_array($run)) continue;
            $status = (string)($run['status'] ?? '');
            $createdAt = strtotime((string)($run['created_at'] ?? '')) ?: 0;
            if (in_array($status, ['queued', 'in_progress'], true) && $createdAt > 0 && ($now - $createdAt) < 1800) {
                return ['status' => 'already_running'];
            }
        }

        foreach ($runs as $run) {
            if (!is_array($run) || (string)($run['conclusion'] ?? '') !== 'success') continue;
            $updatedAt = strtotime((string)($run['updated_at'] ?? $run['created_at'] ?? '')) ?: 0;
            if ($updatedAt <= 0) break;
            $ageSeconds = max(0, $now - $updatedAt);
            // Give native scheduled runs a 20-minute grace window. A manual or
            // cPanel-dispatched run is refreshed every 15 minutes by design.
            $graceSeconds = (string)($run['event'] ?? '') === 'schedule' ? 1200 : 600;
            if ($ageSeconds < $graceSeconds) {
                return [
                    'status' => 'recent',
                    'event' => (string)($run['event'] ?? 'unknown'),
                    'age_seconds' => $ageSeconds,
                ];
            }
            break;
        }

        $this->request('POST', '/actions/workflows/h60b-inspect.yml/dispatches', ['ref' => 'main']);
        return ['status' => 'dispatched'];
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        $url = self::API . $path;
        $headers = [
            'Accept: application/vnd.github+json',
            'Authorization: Bearer ' . $this->token,
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: GaugeIQ-Observed-Feed-Scheduler',
        ];
        $body = null;
        $status = 0;
        $responseBody = '';

        if (extension_loaded('curl')) {
            $handle = curl_init($url);
            if ($handle === false) throw new RuntimeException('Could not initialize GitHub API request.');
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
                $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => $headers,
            ];
            if ($body !== null) $options[CURLOPT_POSTFIELDS] = $body;
            curl_setopt_array($handle, $options);
            $result = curl_exec($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = curl_error($handle);
            curl_close($handle);
            if ($result === false) throw new RuntimeException('GitHub API connection failed: ' . $error);
            $responseBody = (string)$result;
        } elseif (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
                $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $body ?? '',
                    'timeout' => 15,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $result = @file_get_contents($url, false, $context);
            foreach ($http_response_header ?? [] as $header) {
                if (preg_match('/^HTTP\\/\\S+\\s+(\\d{3})/', $header, $match)) $status = (int)$match[1];
            }
            if ($result === false && $status === 0) throw new RuntimeException('GitHub API HTTPS request failed.');
            $responseBody = $result === false ? '' : (string)$result;
        } else {
            throw new RuntimeException('PHP cURL or HTTPS stream support is required for GitHub Actions dispatch.');
        }

        if ($status === 204) return [];
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('GitHub Actions API returned HTTP ' . $status . '.');
        }
        if ($responseBody === '') return [];
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) throw new RuntimeException('GitHub Actions API returned invalid JSON.');
        return $decoded;
    }
}
