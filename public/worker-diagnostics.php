<?php
declare(strict_types=1);

/*
 * Private capability URL for read-only worker diagnostics.
 * A high-entropy URL token is verified by hash; no account login or password
 * prompt is used. Keep the token private and rotate its hash if it is shared.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");

function diagnosticEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$expectedTokenHash = 'db90af3a9c62ee35e4a1f587ebc018518c3e9faaecf351626155fa5bf45b7425';
$providedToken = (string)($_GET['key'] ?? '');
if ($providedToken === '' || !hash_equals($expectedTokenHash, hash('sha256', $providedToken))) {
    http_response_code(404);
    exit('Not found');
}

$root = dirname(__DIR__);
$logRoot = $root . '/storage/logs';
$allowedLogs = [
    'MTG-LI lightning worker' => 'mtg-li-lightning.log',
    'H-SAF H60B precipitation worker' => 'h60b-native-refresh.log',
];
$maxBytes = 262144;
$maxLines = 500;
$sections = [];

foreach ($allowedLogs as $label => $filename) {
    $path = $logRoot . DIRECTORY_SEPARATOR . $filename;
    $realLogRoot = realpath($logRoot);
    $realFile = is_file($path) && !is_link($path) ? realpath($path) : false;
    $entry = [
        'label' => $label,
        'filename' => $filename,
        'content' => '',
        'modified' => null,
        'error' => '',
        'truncated' => false,
    ];

    if ($realLogRoot === false || $realFile === false || dirname($realFile) !== $realLogRoot || !is_readable($realFile)) {
        $entry['error'] = 'No readable log file yet.';
        $sections[] = $entry;
        continue;
    }

    $size = filesize($realFile);
    $handle = fopen($realFile, 'rb');
    if ($handle === false || $size === false) {
        $entry['error'] = 'The log file could not be opened.';
        $sections[] = $entry;
        continue;
    }

    $offset = max(0, (int)$size - $maxBytes);
    $entry['truncated'] = $offset > 0;
    if ($offset > 0) {
        fseek($handle, $offset);
        fgets($handle);
    }
    $raw = (string)stream_get_contents($handle, $maxBytes);
    fclose($handle);

    $lines = preg_split('/\r\n|\n|\r/', $raw) ?: [];
    if (count($lines) > $maxLines) {
        $lines = array_slice($lines, -$maxLines);
        $entry['truncated'] = true;
    }
    $entry['content'] = implode("\n", $lines);
    $entry['modified'] = filemtime($realFile) ?: null;
    $sections[] = $entry;
}

$lightningStatusPath = $root . '/storage/observed-feed-state/lightning-refresh.json';
$lightningStatus = null;
if (is_file($lightningStatusPath) && !is_link($lightningStatusPath)) {
    $statusRoot = realpath(dirname($lightningStatusPath));
    $statusFile = realpath($lightningStatusPath);
    if ($statusRoot !== false && $statusFile !== false && dirname($statusFile) === $statusRoot && is_readable($statusFile)) {
        $decoded = json_decode((string)file_get_contents($statusFile), true);
        $lightningStatus = is_array($decoded) ? $decoded : null;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">\n<meta http-equiv="refresh" content="30">
<title>GaugeIQ · Private Worker Diagnostics</title>
<style>
:root{color-scheme:dark;--bg:#07131d;--panel:#0d1d2a;--border:#203849;--text:#e5eef5;--muted:#91a8b8;--good:#45d6a0}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:14px/1.5 system-ui,-apple-system,sans-serif}
main{width:min(1100px,100%);margin:auto;padding:24px 16px 48px}.eyebrow{color:#78b8d7;font-size:11px;font-weight:800;letter-spacing:.16em}
h1{font-size:clamp(24px,5vw,34px);margin:5px 0}.intro{color:var(--muted);margin:0 0 22px}
.status,.log{background:var(--panel);border:1px solid var(--border);border-radius:14px;padding:16px;margin:14px 0}
.status-grid{display:flex;flex-wrap:wrap;gap:10px 22px}.status-grid span{color:var(--muted)}.status-grid strong{color:var(--text)}
h2{font-size:16px;margin:0 0 4px}.meta{color:var(--muted);font-size:11px;margin:0 0 12px}
pre{margin:0;max-height:58vh;overflow:auto;padding:14px;border-radius:9px;background:#040b12;color:#d5e5f5;font:11px/1.6 ui-monospace,SFMono-Regular,Menlo,monospace;white-space:pre-wrap;overflow-wrap:anywhere}
.empty{color:var(--muted);padding:14px;background:#081520;border-radius:9px}.warning{color:#ffd18a}
footer{color:var(--muted);font-size:11px;margin-top:24px}
</style>
</head>
<body>
<main>
<p class="eyebrow">GAUGEIQ · PRIVATE DIAGNOSTICS</p>
<h1>Worker logs</h1>
<p class="intro">Read-only live tails from the production worker log files. This page does not require an account login.</p>
<?php if ($lightningStatus !== null): ?>
<section class="status" aria-label="Lightning worker status">
<p class="eyebrow">LATEST LIGHTNING WORKER STATUS</p>
<div class="status-grid">
<div><span>Status </span><strong><?= diagnosticEscape((string)($lightningStatus['status'] ?? 'unknown')) ?></strong></div>
<div><span>Stage </span><strong><?= diagnosticEscape((string)($lightningStatus['stage'] ?? 'unknown')) ?></strong></div>
<div><span>Updated </span><strong><?= diagnosticEscape((string)($lightningStatus['updated_at'] ?? 'unknown')) ?></strong></div>
</div>
<p><?= diagnosticEscape((string)($lightningStatus['message'] ?? '')) ?></p>
</section>
<?php endif; ?>
<?php foreach ($sections as $section): ?>
<section class="log">
<h2><?= diagnosticEscape($section['label']) ?></h2>
<p class="meta"><?= diagnosticEscape($section['filename']) ?><?php if ($section['modified'] !== null): ?> · Last write <?= diagnosticEscape(date('Y-m-d H:i:s T', (int)$section['modified'])) ?><?php endif; ?></p>
<?php if ($section['error'] !== ''): ?>
<div class="empty"><?= diagnosticEscape($section['error']) ?></div>
<?php else: ?>
<?php if ($section['truncated']): ?><p class="meta warning">Showing only the latest 256 KB / 500 lines.</p><?php endif; ?>
<pre><?= diagnosticEscape($section['content']) ?></pre>
<?php endif; ?>
</section>
<?php endforeach; ?>
<footer>Automatic refresh every 30 seconds · Sensitive credentials are not displayed · Read-only</footer>
</main>

</body>
</html>
