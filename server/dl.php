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
// Prüfsumme und Version der Datei, die gerade ausgeliefert wird – das AppCenter prüft damit,
// auch wenn seine App-Liste schon älter ist (neuer Build mit gleicher Versionsnummer)
if (!empty($app['sha256'])) header('X-APK-SHA256: ' . $app['sha256']);
header('X-APK-Version: ' . rawurlencode((string)($app['version'] ?? '')));
header('X-Content-Type-Options: nosniff');
readfile($file);
