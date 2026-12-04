<?php
// Admin-Tool: Zugänge, App-Freigabe, Status, Einstellungen
require __DIR__ . '/lib.php';
start_session();

$cfg = config();
$msg = null;   // [Text, 'ok'|'err']

function redirect_tab(string $tab, string $text, string $cls = 'ok'): void
{
    $_SESSION['flash'] = [$text, $cls];
    header('Location: admin.php?t=' . urlencode($tab));
    exit;
}

// ===================== Ersteinrichtung =====================
if (empty($cfg['admin'])) {
    $setup = json_load(DATA . '/setup_code.json', null);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $name = trim((string)$_POST['name']);
        $pw = (string)$_POST['passwort'];
        if (throttled()) {
            $msg = ['Zu viele Fehlversuche – bitte in 15 Minuten erneut versuchen.', 'err'];
        } elseif (!$setup || !hash_equals($setup['hash'], hash('sha256', (string)$_POST['code']))) {
            note_fail();
            $msg = ['Einrichtungscode falsch.', 'err'];
        } elseif (!valid_name($name)) {
            $msg = ['Name: 2–40 Zeichen, nur Buchstaben, Ziffern, Punkt, Minus, Unterstrich.', 'err'];
        } elseif (strlen($pw) < 10 || $pw !== $_POST['passwort2']) {
            $msg = ['Passwort zu kurz (mind. 10 Zeichen) oder Wiederholung stimmt nicht.', 'err'];
        } else {
            $cfg = ['admin' => ['name' => $name, 'hash' => password_hash($pw, PASSWORD_DEFAULT), 'v' => 1],
                    'github_token' => trim((string)($_POST['token'] ?? '')), 'eingerichtet' => date('c')];
            save_config($cfg);
            login_session(['name' => $name, 'admin' => true, 'v' => 1]);
            redirect_tab('zugaenge', 'Eingerichtet. Willkommen in der Verwaltung!');
        }
    }
    page_head('Store einrichten'); ?>
    <div class="login" style="max-width:460px">
      <header><h1>Store einrichten</h1><?= theme_select() ?></header>
      <?php if (!$setup): ?>
        <div class="msg err">Noch kein Einrichtungscode vorhanden. Bitte das Secret <code>STORE_SETUP_CODE</code>
          im Repo anlegen und die Action erneut laufen lassen.</div>
      <?php else: ?>
      <div class="card">
        <form method="post" autocomplete="off">
          <?= csrf_field() ?>
          <label>Einrichtungscode (Secret STORE_SETUP_CODE)</label>
          <input type="password" name="code" required>
          <label>Admin-Name</label>
          <input type="text" name="name" autocapitalize="none" required value="<?= h($_POST['name'] ?? '') ?>">
          <label>Admin-Passwort (mind. 10 Zeichen)</label>
          <input type="password" name="passwort" autocomplete="new-password" required>
          <label>Passwort wiederholen</label>
          <input type="password" name="passwort2" autocomplete="new-password" required>
          <label>GitHub-Token (Repo „apps“: Contents + Actions, Read and write) – optional, später änderbar</label>
          <input type="password" name="token">
          <?php if ($msg): ?><div class="msg <?= $msg[1] ?>"><?= h($msg[0]) ?></div><?php endif; ?>
          <div style="margin-top:14px"><button>Einrichten</button></div>
        </form>
      </div>
      <?php endif; ?>
    </div>
    <?php page_foot();
    exit;
}

// ===================== Admin-Anmeldung =====================
if (isset($_GET['abmelden'])) { logout(); header('Location: admin.php'); exit; }

$me = current_user();
if (!$me || !$me['admin']) {
    if (($_POST['aktion'] ?? '') === 'login') {
        check_csrf();
        $l = throttled() ? null : check_login(trim((string)$_POST['name']), (string)$_POST['passwort']);
        if ($l && $l['admin']) { login_session($l); header('Location: admin.php'); exit; }
        $msg = [throttled() ? 'Zu viele Fehlversuche – bitte in 15 Minuten erneut versuchen.' : 'Anmeldung fehlgeschlagen.', 'err'];
    }
    page_head('Store-Verwaltung'); ?>
    <div class="login">
      <header><h1>Store-Verwaltung</h1><?= theme_select() ?></header>
      <div class="card">
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="aktion" value="login">
          <label>Admin-Name</label><input type="text" name="name" autocomplete="username" autocapitalize="none" required autofocus>
          <label>Passwort</label><input type="password" name="passwort" autocomplete="current-password" required>
          <?php if ($msg): ?><div class="msg err"><?= h($msg[0]) ?></div><?php endif; ?>
          <div style="margin-top:14px"><button>Anmelden</button></div>
        </form>
      </div>
      <p class="muted"><a href="./" style="color:var(--accent)">Zum Store</a></p>
    </div>
    <?php page_foot();
    exit;
}

// ===================== Aktionen =====================
$tab = $_GET['t'] ?? 'zugaenge';
if (!in_array($tab, ['zugaenge', 'apps', 'status', 'einstellungen'], true)) $tab = 'zugaenge';
if (!empty($_SESSION['flash'])) { $msg = $_SESSION['flash']; unset($_SESSION['flash']); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = (string)($_POST['aktion'] ?? '');
    $users = users();
    $name = trim((string)($_POST['name'] ?? ''));

    switch ($a) {
        case 'user_neu':
            $pw = (string)$_POST['passwort'];
            if (!valid_name($name)) redirect_tab('zugaenge', 'Name: 2–40 Zeichen, nur Buchstaben, Ziffern, Punkt, Minus, Unterstrich.', 'err');
            if (isset($users[$name]) || strcasecmp($name, $cfg['admin']['name']) === 0) redirect_tab('zugaenge', "„{$name}“ gibt es schon.", 'err');
            if (strlen($pw) < 8) redirect_tab('zugaenge', 'Passwort: mindestens 8 Zeichen.', 'err');
            $users[$name] = ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'aktiv' => true, 'v' => 1,
                             'angelegt' => date('c'), 'letzter_login' => null, 'notiz' => trim((string)($_POST['notiz'] ?? ''))];
            save_users($users);
            $_SESSION['zugang'] = ['name' => $name, 'pw' => $pw, 'neu' => true];
            redirect_tab('zugaenge', "Zugang „{$name}“ angelegt.");

        case 'user_pw':
            $pw = (string)$_POST['passwort'];
            if (!isset($users[$name])) redirect_tab('zugaenge', 'Unbekannter Zugang.', 'err');
            if (strlen($pw) < 8) redirect_tab('zugaenge', 'Passwort: mindestens 8 Zeichen.', 'err');
            $users[$name]['hash'] = password_hash($pw, PASSWORD_DEFAULT);
            $users[$name]['v'] = (int)($users[$name]['v'] ?? 1) + 1;   // bestehende Anmeldungen beenden
            save_users($users);
            $_SESSION['zugang'] = ['name' => $name, 'pw' => $pw, 'neu' => false];
            redirect_tab('zugaenge', "Neues Passwort für „{$name}“ gesetzt.");

        case 'user_aktiv':
            if (!isset($users[$name])) redirect_tab('zugaenge', 'Unbekannter Zugang.', 'err');
            $users[$name]['aktiv'] = empty($users[$name]['aktiv']);
            save_users($users);
            redirect_tab('zugaenge', "„{$name}“ " . ($users[$name]['aktiv'] ? 'entsperrt.' : 'gesperrt.'));

        case 'user_loeschen':
            unset($users[$name]);
            save_users($users);
            redirect_tab('zugaenge', "„{$name}“ gelöscht.");

        case 'apps_speichern':
            [$st, $file] = github('GET', '/repos/' . REPO . '/contents/katalog.json?ref=main');
            if ($st !== 200) redirect_tab('apps', 'Katalog konnte nicht geladen werden: ' . ($file['message'] ?? $st), 'err');
            $kat = json_decode(base64_decode($file['content']), true);
            $an = (array)($_POST['frei'] ?? []);
            $plus = $minus = [];
            foreach ($kat['apps'] as &$app) {
                $neu = in_array($app['id'], $an, true);
                if ($neu !== !empty($app['freigegeben'])) { if ($neu) $plus[] = $app['name']; else $minus[] = $app['name']; }
                $app['freigegeben'] = $neu;
            }
            unset($app);
            if (!$plus && !$minus) redirect_tab('apps', 'Keine Änderung.');
            $teile = [];
            if ($plus) $teile[] = 'freigegeben: ' . implode(', ', $plus);
            if ($minus) $teile[] = 'gesperrt: ' . implode(', ', $minus);
            [$st, $res] = github('PUT', '/repos/' . REPO . '/contents/katalog.json', [
                'message' => 'Store-Freigabe geändert – ' . implode('; ', $teile),
                'content' => base64_encode(json_encode($kat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"),
                'sha' => $file['sha'], 'branch' => 'main']);
            if ($st !== 200 && $st !== 201) redirect_tab('apps', 'Speichern fehlgeschlagen: ' . ($res['message'] ?? $st), 'err');
            redirect_tab('apps', 'Gespeichert – der Store wird jetzt neu gebaut (1–2 Minuten).');

        case 'store_bauen':
            [$st, $res] = github('POST', '/repos/' . REPO . '/actions/workflows/' . WORKFLOW . '/dispatches', ['ref' => 'main']);
            if ($st !== 204) redirect_tab('status', 'Konnte nicht gestartet werden: ' . ($res['message'] ?? $st) . ' (Token braucht „Actions: Read and write“).', 'err');
            redirect_tab('status', 'Aktualisierung gestartet – dauert 1–2 Minuten.');

        case 'admin_pw':
            if (!password_verify((string)$_POST['alt'], $cfg['admin']['hash'])) redirect_tab('einstellungen', 'Bisheriges Passwort falsch.', 'err');
            $pw = (string)$_POST['passwort'];
            if (strlen($pw) < 10 || $pw !== $_POST['passwort2']) redirect_tab('einstellungen', 'Neues Passwort zu kurz (mind. 10) oder Wiederholung stimmt nicht.', 'err');
            $cfg['admin']['hash'] = password_hash($pw, PASSWORD_DEFAULT);
            $cfg['admin']['v'] = (int)($cfg['admin']['v'] ?? 1) + 1;
            save_config($cfg);
            login_session(['name' => $cfg['admin']['name'], 'admin' => true, 'v' => $cfg['admin']['v']]);
            redirect_tab('einstellungen', 'Admin-Passwort geändert.');

        case 'token':
            $cfg['github_token'] = trim((string)$_POST['token']);
            save_config($cfg);
            redirect_tab('einstellungen', $cfg['github_token'] ? 'GitHub-Token gespeichert.' : 'GitHub-Token entfernt.');
    }
}

// ===================== Seite =====================
page_head('Store-Verwaltung');
$tabs = ['zugaenge' => '👥 Zugänge', 'apps' => '📦 Apps', 'status' => '📊 Status', 'einstellungen' => '⚙️ Einstellungen'];
?>
<header>
  <div><h1>Store-Verwaltung</h1><div class="muted">Angemeldet als <?= h($me['name']) ?></div></div>
  <div class="row"><?= theme_select() ?><a class="btn sec" href="./">Zum Store</a><a class="btn sec" href="?abmelden=1">Abmelden</a></div>
</header>
<nav class="tabs">
  <?php foreach ($tabs as $k => $v): ?><a href="?t=<?= $k ?>" class="<?= $k === $tab ? 'active' : '' ?>"><?= $v ?></a><?php endforeach; ?>
</nav>
<?php if ($msg): ?><div class="msg <?= h($msg[1]) ?>"><?= h($msg[0]) ?></div><?php endif; ?>

<?php if ($tab === 'zugaenge'): $users = users();
  $zg = $_SESSION['zugang'] ?? null; unset($_SESSION['zugang']);
  if ($zg):
    $url = 'https://' . $_SERVER['HTTP_HOST'] . '/';
    $text = ($zg['neu'] ? "Hallo! Hier ist dein Zugang zu meinem privaten App-Store:" : "Hallo! Hier sind deine neuen Zugangsdaten für meinen App-Store:")
          . "\n\n🌐 {$url}\n👤 Name: {$zg['name']}\n🔑 Passwort: {$zg['pw']}\n\n"
          . "Beim ersten Installieren fragt Android, ob der Browser Apps installieren darf – einfach einmal erlauben."; ?>
  <div class="card" style="border-color:var(--accent)">
    <h2>📨 Zugangsdaten für <?= h($zg['name']) ?></h2>
    <p class="muted" style="margin-top:0">Wird nur dieses eine Mal angezeigt – jetzt weitergeben oder notieren.</p>
    <pre id="zgtext" style="white-space:pre-wrap;font:inherit;background:var(--bg);border:1px solid var(--line);border-radius:10px;padding:12px;margin:0"><?= h($text) ?></pre>
    <div class="row" style="margin-top:12px">
      <button type="button" onclick="zgCopy(this)">📋 Kopieren</button>
      <button type="button" class="sec" id="zgShare" hidden onclick="zgShareNow()">📤 Teilen</button>
      <a class="btn sec" href="https://wa.me/?text=<?= rawurlencode($text) ?>" target="_blank" rel="noopener">💬 WhatsApp</a>
      <a class="btn sec" href="sms:?&body=<?= rawurlencode($text) ?>">✉️ SMS</a>
    </div>
  </div>
  <script>
    function zgText() { return document.getElementById('zgtext').textContent; }
    function zgCopy(btn) {
      var done = function () { btn.textContent = '✅ Kopiert'; setTimeout(function () { btn.textContent = '📋 Kopieren'; }, 2000); };
      if (navigator.clipboard) navigator.clipboard.writeText(zgText()).then(done, fallback); else fallback();
      function fallback() { var r = document.createRange(); r.selectNodeContents(document.getElementById('zgtext'));
        var s = getSelection(); s.removeAllRanges(); s.addRange(r); try { document.execCommand('copy'); done(); } catch (e) {} }
    }
    function zgShareNow() { navigator.share({ title: 'Zugang App-Store', text: zgText() }).catch(function () {}); }
    if (navigator.share) document.getElementById('zgShare').hidden = false;
  </script>
  <?php endif; ?>
  <div class="card">
    <h2>Neuer Zugang</h2>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="aktion" value="user_neu">
      <div class="grid2">
        <div><label>Name</label><input type="text" name="name" autocapitalize="none" required></div>
        <div><label>Passwort (mind. 8 Zeichen)</label>
          <div class="row" style="flex-wrap:nowrap"><input type="text" name="passwort" id="neupw" required>
            <button type="button" class="sec small" onclick="genPw('neupw')">🎲</button></div></div>
      </div>
      <label>Notiz (optional, z. B. wer das ist)</label><input type="text" name="notiz">
      <div style="margin-top:12px"><button>Anlegen</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Zugänge (<?= count($users) ?>)</h2>
    <?php if (!$users): ?><div class="muted">Noch keine Zugänge angelegt.</div><?php else: ?>
    <table>
      <tr><th>Name</th><th>Status</th><th>Letzte Anmeldung</th><th></th></tr>
      <?php foreach ($users as $n => $u): ?>
      <tr>
        <td><strong><?= h($n) ?></strong><?php if (!empty($u['notiz'])): ?><div class="muted"><?= h($u['notiz']) ?></div><?php endif; ?></td>
        <td><span class="badge <?= !empty($u['aktiv']) ? 'on' : 'off' ?>"><?= !empty($u['aktiv']) ? 'aktiv' : 'gesperrt' ?></span></td>
        <td class="muted"><?= format_datetime($u['letzter_login'] ?? null) ?></td>
        <td>
          <div class="row" style="justify-content:flex-end">
            <details style="grid-column:auto"><summary class="muted" style="cursor:pointer">Passwort</summary>
              <form method="post" class="row" style="margin-top:6px;flex-wrap:nowrap" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="aktion" value="user_pw"><input type="hidden" name="name" value="<?= h($n) ?>">
                <input type="text" name="passwort" id="pw_<?= h($n) ?>" required style="width:150px">
                <button type="button" class="sec small" onclick="genPw('pw_<?= h($n) ?>')">🎲</button>
                <button class="small">Setzen</button>
              </form>
            </details>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="aktion" value="user_aktiv"><input type="hidden" name="name" value="<?= h($n) ?>">
              <button class="sec small"><?= !empty($u['aktiv']) ? 'Sperren' : 'Entsperren' ?></button></form>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="aktion" value="user_loeschen"><input type="hidden" name="name" value="<?= h($n) ?>">
              <button class="danger small" data-confirm="Zugang „<?= h($n) ?>“ wirklich löschen?">Löschen</button></form>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
  <script>
    function genPw(id) {
      var c = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789', a = new Uint32Array(12), s = '';
      crypto.getRandomValues(a); for (var i = 0; i < a.length; i++) s += c[a[i] % c.length];
      document.getElementById(id).value = s.slice(0,4) + '-' + s.slice(4,8) + '-' + s.slice(8);
    }
  </script>

<?php elseif ($tab === 'apps'):
    [$st, $file] = github('GET', '/repos/' . REPO . '/contents/katalog.json?ref=main');
    $kat = $st === 200 ? json_decode(base64_decode($file['content']), true) : null;
    $live = [];
    foreach (store_data()['apps'] as $x) $live[$x['id']] = $x; ?>
  <div class="card">
    <h2>Freigabe</h2>
    <?php if (!$kat): ?>
      <div class="msg err">Katalog nicht erreichbar: <?= h($file['message'] ?? $st) ?></div>
    <?php else: ?>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="aktion" value="apps_speichern">
      <?php foreach ($kat['apps'] as $app): $l = $live[$app['id']] ?? null; ?>
        <label class="app" style="margin:0;color:inherit;font-size:1rem;cursor:pointer">
          <div class="icon"><?= h($app['symbol'] ?? '📦') ?></div>
          <div><div class="name"><?= h($app['name']) ?></div>
            <div class="muted"><?= h($app['repo']) ?><?= $l ? ' · im Store: ' . h($l['version']) : '' ?></div></div>
          <span class="sw"><input type="checkbox" name="frei[]" value="<?= h($app['id']) ?>" <?= !empty($app['freigegeben']) ? 'checked' : '' ?>><span></span></span>
        </label>
      <?php endforeach; ?>
      <div style="margin-top:14px"><button>Speichern &amp; Store aktualisieren</button></div>
    </form>
    <?php endif; ?>
  </div>

<?php elseif ($tab === 'status'): $s = store_data(); ?>
  <div class="card">
    <h2>Store</h2>
    <p class="muted" style="margin-top:0">Zuletzt gebaut: <?= format_datetime($s['erstellt'] ?? null) ?> · <?= count($s['apps']) ?> App(s) · <?= count(users()) ?> Zugang/Zugänge</p>
    <form method="post" class="row">
      <?= csrf_field() ?><input type="hidden" name="aktion" value="store_bauen">
      <button>🔄 Store jetzt aktualisieren</button>
      <a class="btn sec" href="https://github.com/<?= REPO ?>/actions" target="_blank" rel="noopener">Läufe auf GitHub</a>
    </form>
  </div>
  <div class="card">
    <h2>Apps im Store</h2>
    <?php if (!$s['apps']): ?><div class="muted">Keine.</div><?php else: ?>
    <table>
      <tr><th>App</th><th>Version</th><th>Release</th><th>Größe</th></tr>
      <?php foreach ($s['apps'] as $a): ?>
        <tr><td><?= h(($a['symbol'] ?? '') . ' ' . $a['name']) ?></td><td><?= h($a['version']) ?></td>
            <td class="muted"><?= format_date($a['datum'] ?? null) ?></td><td class="muted"><?= format_mb((int)$a['groesse']) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>

<?php else: $tok = (string)($cfg['github_token'] ?? ''); ?>
  <div class="card">
    <h2>GitHub-Token</h2>
    <p class="muted" style="margin-top:0">Für App-Freigabe und „Store jetzt aktualisieren“. Fine-grained Token, nur Repo <code>apps</code>,
      Rechte <strong>Contents</strong> und <strong>Actions</strong>: Read and write.<br>
      Aktuell: <?= $tok ? 'hinterlegt (…' . h(substr($tok, -4)) . ')' : '<span class="err">keiner</span>' ?></p>
    <form method="post" class="row" style="flex-wrap:nowrap" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="aktion" value="token">
      <input type="password" name="token" placeholder="Neuer Token (leer = entfernen)">
      <button>Speichern</button>
    </form>
  </div>
  <div class="card">
    <h2>Admin-Passwort ändern</h2>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="aktion" value="admin_pw">
      <label>Bisheriges Passwort</label><input type="password" name="alt" autocomplete="current-password" required>
      <div class="grid2">
        <div><label>Neues Passwort (mind. 10)</label><input type="password" name="passwort" autocomplete="new-password" required></div>
        <div><label>Wiederholen</label><input type="password" name="passwort2" autocomplete="new-password" required></div>
      </div>
      <div style="margin-top:12px"><button>Ändern</button></div>
    </form>
  </div>
<?php endif;

page_foot();
