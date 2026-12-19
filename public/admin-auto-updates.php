<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/AdminAuth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Schema.php';

AdminAuth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !AdminAuth::verifyCsrf((string)($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    exit('Invalid automatic-update settings request.');
}

$config = require __DIR__ . '/../config/local.php';
$db = new Database($config);
$pdo = $db->pdo();
migrateDatabase($pdo);

$enabled = (string)($_POST['enabled'] ?? '0') === '1' ? '1' : '0';
if ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $stmt = $pdo->prepare('INSERT INTO gaugeiq_settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
} else {
    $stmt = $pdo->prepare('INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)');
}
$stmt->execute(['automatic_release_updates', $enabled]);

header('Location: admin.php?updates_saved=1');
exit;
