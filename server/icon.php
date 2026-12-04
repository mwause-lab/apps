<?php
// Original-App-Symbol (PNG) – nur mit Anmeldung, wie die Downloads
require __DIR__ . '/lib.php';
require_basic_auth();

$id = (string)($_GET['app'] ?? '');
$app = null;
foreach (store_data()['apps'] as $a) {
    if ($a['id'] === $id && !empty($a['icon'])) { $app = $a; break; }
}
$file = $app ? realpath(STORE . '/' . $app['icon']) : false;
$root = realpath(STORE);
if (!$file || !$root || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=604800');   // Adresse enthält den Hash → lange cachebar
header('X-Content-Type-Options: nosniff');
readfile($file);
