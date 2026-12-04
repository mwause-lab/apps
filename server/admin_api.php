<?php
// Admin-Schnittstelle für das AppCenter – nur mit Admin-Zugangsdaten per HTTP Basic Auth
// (bewusst ohne Browser-Sitzung, damit fremde Webseiten nichts im Namen des Admins auslösen können)
//
//   GET  ?aktion=status | zugaenge | katalog
//   POST aktion=zugang_neu (name, passwort, notiz) | zugang_passwort (name, passwort)
//        aktion=zugang_sperren (name) | zugang_loeschen (name)
//        aktion=freigabe (frei[] = App-IDs) | store_bauen
require __DIR__ . '/ops.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function antwort(array $r, int $code = 200): void
{
    [$ok, $msg, $daten] = $r;
    unset($daten['_katalog'], $daten['sha']);
    http_response_code($ok ? $code : 400);
    echo json_encode(['ok' => $ok, 'meldung' => $msg] + $daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$b = basic_auth();
$login = $b ? check_login($b[0], $b[1]) : null;
if (!$login || !$login['admin']) {
    header('WWW-Authenticate: Basic realm="mwause-lab Apps Verwaltung", charset="UTF-8"');
    http_response_code(throttled() ? 429 : 401);
    echo json_encode(['ok' => false, 'meldung' => throttled() ? 'Zu viele Fehlversuche.' : 'Nur für den Admin.']);
    exit;
}

$aktion = (string)($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['aktion'] ?? '') : ($_GET['aktion'] ?? 'status'));
$name = trim((string)($_POST['name'] ?? ''));

switch ($aktion) {
    case 'status':          antwort(op_status());
    case 'zugaenge':        antwort(op_users_list());
    case 'katalog':         antwort(op_catalog_get());
    case 'zugang_neu':      antwort(op_user_create($name, (string)($_POST['passwort'] ?? ''), (string)($_POST['notiz'] ?? '')));
    case 'zugang_passwort': antwort(op_user_password($name, (string)($_POST['passwort'] ?? '')));
    case 'zugang_sperren':  antwort(op_user_toggle($name));
    case 'zugang_loeschen': antwort(op_user_delete($name));
    case 'freigabe':        antwort(op_catalog_set(array_map('strval', (array)($_POST['frei'] ?? []))));
    case 'store_bauen':     antwort(op_build());
    default:                antwort([false, 'Unbekannte Aktion.', []]);
}
