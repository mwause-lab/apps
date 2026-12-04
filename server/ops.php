<?php
// Admin-Funktionen – gemeinsam für admin.php (Browser) und admin_api.php (AppCenter)
// Jede Funktion liefert [bool ok, string meldung, array daten]
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

function op_users_list(): array
{
    $out = [];
    foreach (users() as $n => $u) {
        $out[] = ['name' => $n, 'aktiv' => !empty($u['aktiv']), 'notiz' => $u['notiz'] ?? '',
                  'angelegt' => $u['angelegt'] ?? null, 'letzter_login' => $u['letzter_login'] ?? null];
    }
    return [true, '', ['zugaenge' => $out]];
}

function op_user_create(string $name, string $pw, string $notiz): array
{
    $name = trim($name);
    $users = users();
    $admin = config()['admin']['name'] ?? '';
    if (!valid_name($name)) return [false, 'Name: 2–40 Zeichen, nur Buchstaben, Ziffern, Punkt, Minus, Unterstrich.', []];
    if (isset($users[$name]) || strcasecmp($name, $admin) === 0) return [false, "„{$name}“ gibt es schon.", []];
    if (strlen($pw) < 8) return [false, 'Passwort: mindestens 8 Zeichen.', []];
    $users[$name] = ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'aktiv' => true, 'v' => 1,
                     'angelegt' => date('c'), 'letzter_login' => null, 'notiz' => trim($notiz)];
    save_users($users);
    return [true, "Zugang „{$name}“ angelegt.", []];
}

function op_user_password(string $name, string $pw): array
{
    $users = users();
    if (!isset($users[$name])) return [false, 'Unbekannter Zugang.', []];
    if (strlen($pw) < 8) return [false, 'Passwort: mindestens 8 Zeichen.', []];
    $users[$name]['hash'] = password_hash($pw, PASSWORD_DEFAULT);
    $users[$name]['v'] = (int)($users[$name]['v'] ?? 1) + 1;   // bestehende Anmeldungen beenden
    save_users($users);
    return [true, "Neues Passwort für „{$name}“ gesetzt.", []];
}

function op_user_toggle(string $name): array
{
    $users = users();
    if (!isset($users[$name])) return [false, 'Unbekannter Zugang.', []];
    $users[$name]['aktiv'] = empty($users[$name]['aktiv']);
    save_users($users);
    return [true, "„{$name}“ " . ($users[$name]['aktiv'] ? 'entsperrt.' : 'gesperrt.'), ['aktiv' => $users[$name]['aktiv']]];
}

function op_user_delete(string $name): array
{
    $users = users();
    if (!isset($users[$name])) return [false, 'Unbekannter Zugang.', []];
    unset($users[$name]);
    save_users($users);
    return [true, "„{$name}“ gelöscht.", []];
}

/** Katalog aus GitHub holen; ergänzt die Version, die gerade im Store liegt */
function op_catalog_get(): array
{
    [$st, $file] = github('GET', '/repos/' . REPO . '/contents/katalog.json?ref=main');
    if ($st !== 200) return [false, 'Katalog nicht erreichbar: ' . ($file['message'] ?? $st), []];
    $kat = json_decode(base64_decode($file['content']), true);
    $live = [];
    foreach (store_data()['apps'] as $x) $live[$x['id']] = $x['version'];
    $apps = [];
    foreach ($kat['apps'] as $a) {
        $apps[] = ['id' => $a['id'], 'name' => $a['name'], 'repo' => $a['repo'], 'symbol' => $a['symbol'] ?? '📦',
                   'freigegeben' => !empty($a['freigegeben']), 'im_store' => $live[$a['id']] ?? null];
    }
    return [true, '', ['apps' => $apps, 'sha' => $file['sha'], '_katalog' => $kat]];
}

/** Freigaben speichern: $frei = Liste der freigegebenen App-IDs */
function op_catalog_set(array $frei): array
{
    [$ok, $msg, $d] = op_catalog_get();
    if (!$ok) return [false, $msg, []];
    $kat = $d['_katalog'];
    $plus = $minus = [];
    foreach ($kat['apps'] as &$app) {
        $neu = in_array($app['id'], $frei, true);
        if ($neu !== !empty($app['freigegeben'])) { if ($neu) $plus[] = $app['name']; else $minus[] = $app['name']; }
        $app['freigegeben'] = $neu;
    }
    unset($app);
    if (!$plus && !$minus) return [true, 'Keine Änderung.', []];
    $teile = [];
    if ($plus) $teile[] = 'freigegeben: ' . implode(', ', $plus);
    if ($minus) $teile[] = 'gesperrt: ' . implode(', ', $minus);
    [$st, $res] = github('PUT', '/repos/' . REPO . '/contents/katalog.json', [
        'message' => 'Store-Freigabe geändert – ' . implode('; ', $teile),
        'content' => base64_encode(json_encode($kat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"),
        'sha' => $d['sha'], 'branch' => 'main']);
    if ($st !== 200 && $st !== 201) return [false, 'Speichern fehlgeschlagen: ' . ($res['message'] ?? $st), []];
    return [true, 'Gespeichert – der Store wird jetzt neu gebaut (1–2 Minuten).', []];
}

function op_build(): array
{
    [$st, $res] = github('POST', '/repos/' . REPO . '/actions/workflows/' . WORKFLOW . '/dispatches', ['ref' => 'main']);
    if ($st !== 204) return [false, 'Konnte nicht gestartet werden: ' . ($res['message'] ?? $st) . ' (Token braucht „Actions: Read and write“).', []];
    return [true, 'Aktualisierung gestartet – dauert 1–2 Minuten.', []];
}

function op_status(): array
{
    $s = store_data();
    $apps = [];
    foreach ($s['apps'] as $a) {
        $apps[] = ['id' => $a['id'], 'name' => $a['name'], 'symbol' => $a['symbol'] ?? '📦', 'version' => $a['version'],
                   'datum' => $a['datum'] ?? null, 'groesse' => (int)$a['groesse']];
    }
    return [true, '', ['erstellt' => $s['erstellt'] ?? null, 'apps' => $apps, 'zugaenge' => count(users()),
                       'github_token' => (config()['github_token'] ?? '') !== '']];
}
