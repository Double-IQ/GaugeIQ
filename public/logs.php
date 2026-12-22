<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/AdminAuth.php';
AdminAuth::requireLogin();

function logViewerH(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$projectRoot = dirname(__DIR__);
$logsDirectory = $projectRoot . '/storage/logs';
$resolvedLogsDirectory = realpath($logsDirectory);
$files = [];
$selectedName = trim((string)($_GET['file'] ?? ''));
$content = '';
$error = '';
$truncated = false;
$maxBytes = 262144;
$maxLines = 500;

if ($resolvedLogsDirectory !== false && is_dir($resolvedLogsDirectory)) {
    foreach (new DirectoryIterator($resolvedLogsDirectory) as $entry) {
        if ($entry->isDot() || !$entry->isFile() || $entry->isLink()) {
            continue;
        }
        $name = $entry->getFilename();
        if ($name === '' || str_contains($name, '/') || str_contains($name, "\\\\") || str_contains($name, "\0")) {
            continue;
        }
        $files[] = $name;
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
} elseif (file_exists($logsDirectory)) {
    $error = 'The storage/logs path exists but is not an accessible directory.';
}

if ($selectedName !== '') {
    if (!in_array($selectedName, $files, true)) {
        $error = 'That log file is not available.';
    } else {
        $candidate = $resolvedLogsDirectory . DIRECTORY_SEPARATOR . $selectedName;
        $resolvedFile = realpath($candidate);
        if ($resolvedFile === false || dirname($resolvedFile) !== $resolvedLogsDirectory || !is_file($resolvedFile) || is_link($candidate) || !is_readable($resolvedFile)) {
            $error = 'The selected log file cannot be read.';
        } else {
            $handle = fopen($resolvedFile, 'rb');
            if ($handle === false) {
                $error = 'The selected log file could not be opened.';
            } else {
                $size = (int)filesize($resolvedFile);
                $offset = max(0, $size - $maxBytes);
                $truncated = $offset > 0;
                if ($offset > 0) {
                    fseek($handle, $offset);
                    fgets($handle);
                }
                $content = (string)stream_get_contents($handle, $maxBytes);
                fclose($handle);
                $lines = preg_split('/\\r\\n|\\n|\\r/', $content) ?: [];
                if (count($lines) > $maxLines) {
                    $lines = array_slice($lines, -$maxLines);
                    $truncated = true;
                }
                $content = implode("\\n", $lines);
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#07131d">
<link rel="stylesheet" href="css/app.css?v=20261101-admin-action-buttons-v2">
<link rel="stylesheet" href="css/admin-console.css?v=20261205-eumetsat-service-theme">
<title>GaugeIQ — System logs</title>
<style>
.log-viewer{display:grid;gap:16px}
.log-viewer-toolbar{display:flex;flex-wrap:wrap;align-items:end;gap:10px}
.log-viewer-toolbar label{display:grid;gap:6px;flex:1 1 240px;color:var(--muted);font-size:12px;font-weight:700}
.log-viewer-toolbar select{width:100%;min-height:42px;padding:9px 12px;border:1px solid var(--border);border-radius:10px;background:var(--card);color:var(--text)}
.log-viewer-output{max-height:68vh;min-height:180px;overflow:auto;margin:0;padding:14px;border:1px solid var(--border);border-radius:12px;background:#07111d;color:#d5e5f5;font:11px/1.6 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;overflow-wrap:anywhere;tab-size:4}
.log-viewer-empty{padding:18px;border:1px dashed var(--border);border-radius:12px;color:var(--muted);font-size:13px}
.log-viewer-note{margin:0;color:var(--muted);font-size:11px;line-height:1.5}
.log-viewer-warning{padding:11px 13px;border:1px solid rgba(217,145,45,.3);border-radius:10px;background:rgba(217,145,45,.08);color:var(--text);font-size:12px}
</style>
</head>
<body class="gaugeiq-admin-page">
<main class="shell admin-shell admin-console">
<header class="admin-console-header">
    <a class="admin-brand" href="./" aria-label="GaugeIQ dashboard"><img src="branding/icon-192.png" alt="GaugeIQ app icon" width="64" height="64"></a>
    <div class="admin-console-heading"><p class="admin-kicker">SYSTEM CONTROL CENTRE</p><div class="admin-heading-title-row"><h1>System logs</h1></div></div>
    <nav class="admin-console-nav" aria-label="Admin navigation"><a class="admin-console-link" href="admin.php">Back to Admin</a></nav>
</header>
<section class="admin-panel log-viewer" aria-labelledby="logsTitle">
    <div class="admin-panel-heading"><div><p class="admin-kicker">CONFIGURATION · DIAGNOSTICS</p><h2 id="logsTitle">Application log files</h2><p class="admin-muted">Read the latest entries written to <code>storage/logs/</code>.</p></div></div>
    <?php if ($error !== ''): ?><div class="log-viewer-warning" role="alert"><?= logViewerH($error) ?></div><?php endif; ?>
    <?php if (!$files && $error === ''): ?><div class="log-viewer-empty">No log files are currently present in <code>storage/logs/</code>.</div><?php endif; ?>
    <?php if ($files): ?>
    <form method="get" class="log-viewer-toolbar">
        <label for="logFile">Select log file
            <select id="logFile" name="file" required>
                <option value="">Choose a log file…</option>
                <?php foreach ($files as $file): ?><option value="<?= logViewerH($file) ?>" <?= $selectedName === $file ? 'selected' : '' ?>><?= logViewerH($file) ?></option><?php endforeach; ?>
            </select>
        </label>
        <button class="admin-console-button" type="submit">View log</button>
        <?php if ($selectedName !== ''): ?><a class="admin-console-link" href="logs.php?file=<?= rawurlencode($selectedName) ?>">Refresh</a><?php endif; ?>
    </form>
    <?php endif; ?>
    <?php if ($selectedName !== '' && $error === ''): ?>
        <?php if ($truncated): ?><p class="log-viewer-warning">Showing a limited tail of this file (up to 256 KB and the latest 500 lines). Older entries are not displayed.</p><?php endif; ?>
        <pre class="log-viewer-output" tabindex="0" aria-label="Selected log contents"><?= logViewerH($content) ?></pre>
    <?php elseif ($files && $error === ''): ?>
        <div class="log-viewer-empty">Choose a file above to inspect its latest entries.</div>
    <?php endif; ?>
    <p class="log-viewer-note">Read-only access. Only regular files directly inside <code>storage/logs/</code> are shown. Files elsewhere in storage, subdirectories and symbolic links are not accessible here.</p>
</section>
<footer class="admin-console-footer"><span>GAUGEIQ · SYSTEM LOGS</span><a href="admin.php">Return to Administration</a></footer>
</main>
</body>
</html>
