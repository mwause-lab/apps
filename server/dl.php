<?php
// APK-Download – nur mit Anmeldung (Browser-Sitzung oder Basic-Auth der App)
require __DIR__ . '/lib.php';
require_basic_auth();

$id = (string)($_GET['app'] ?? '');
$app = null;
foreach (store_data()['apps'] as $a) {
    if ($a['id'] === $id) { $app = $a; break; }
}
$file = $app ? realpath(STORE . '/' . $app['apk']) : false;
$root = realpath(STORE);
if (!$app || !$file || !$root || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404);
    exit('App nicht gefunden.');
}

header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="' . basename($file) . '"');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($file);
