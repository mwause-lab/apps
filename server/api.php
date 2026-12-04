<?php
// Schnittstelle für die Store-App (Anmeldung per HTTP Basic Auth)
//   api.php            → Katalog (Apps, Versionen, Download-Adressen)
//   api.php?pruefen=1  → nur Anmeldung prüfen
require __DIR__ . '/lib.php';
$user = require_basic_auth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if (isset($_GET['pruefen'])) {
    echo json_encode(['ok' => true, 'name' => $user['name'], 'admin' => $user['admin']], JSON_UNESCAPED_UNICODE);
    exit;
}

$store = store_data();
foreach ($store['apps'] as &$a) {
    $a['download'] = 'dl.php?app=' . rawurlencode($a['id']);
    if (!empty($a['icon'])) $a['icon'] = 'icon.php?app=' . rawurlencode($a['id']) . '&h=' . rawurlencode($a['icon_hash'] ?? '');
    unset($a['apk']);
}
unset($a);
echo json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
