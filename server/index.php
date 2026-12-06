<?php
// Store-Seite für Freunde und Familie
require __DIR__ . '/lib.php';
start_session();

$fehler = '';
if (isset($_GET['abmelden'])) {
    logout();
    header('Location: ./');
    exit;
}
if (($_POST['aktion'] ?? '') === 'login') {
    check_csrf();
    if (throttled()) {
        $fehler = 'Zu viele Fehlversuche – bitte in 15 Minuten erneut versuchen.';
    } elseif ($login = check_login(trim((string)$_POST['name']), (string)$_POST['passwort'])) {
        login_session($login);
        header('Location: ./');
        exit;
    } else {
        $fehler = 'Name oder Passwort falsch.';
    }
}

$user = current_user();
$store = store_data();
$titel = $store['store']['name'] ?? 'mwause-lab Apps';

page_head($titel);

if (!$user): ?>
  <div class="login">
    <header><h1><?= h($titel) ?></h1><?= theme_select() ?></header>
    <div class="card">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="aktion" value="login">
        <label for="n">Name</label>
        <input type="text" id="n" name="name" autocomplete="username" autocapitalize="none" required autofocus>
        <label for="p">Passwort</label>
        <input type="password" id="p" name="passwort" autocomplete="current-password" required data-pw data-eye
          placeholder="XXXX-XXXX-XXXX" autocapitalize="none" autocorrect="off" spellcheck="false">
        <?php if ($fehler): ?><div class="msg err"><?= h($fehler) ?></div><?php endif; ?>
        <div style="margin-top:14px"><button>Anmelden</button></div>
      </form>
    </div>
    <p class="muted">Privater App-Store – Zugang nur auf Einladung.</p>
  </div>
<?php else: ?>
  <header>
    <div>
      <h1><?= h($titel) ?></h1>
      <div class="muted">Angemeldet als <?= h($user['name']) ?></div>
    </div>
    <div class="row">
      <?= theme_select() ?>
      <?php if ($user['admin']): ?><a class="btn sec" href="admin.php">Verwaltung</a><?php endif; ?>
      <a class="btn sec" href="?abmelden=1">Abmelden</a>
    </div>
  </header>

  <div class="hint">
    Beim ersten Installieren fragt Android, ob der Browser Apps installieren darf
    („Unbekannte Apps installieren“) – einmal erlauben, dann geht es weiter.
  </div>

  <?php
    // AppCenter zuerst – damit kommen alle weiteren Updates automatisch
    usort($store['apps'], function ($x, $y) { return ($y['id'] === 'appzentrale') <=> ($x['id'] === 'appzentrale'); });
    if ($store['apps'] && $store['apps'][0]['id'] === 'appzentrale'): ?>
    <div class="hint">💡 <strong>Tipp:</strong> Installiere zuerst die <strong>AppZentrale</strong>. Dort meldest du dich mit
      denselben Zugangsdaten an und kannst alle Apps installieren und aktualisieren.
      Hast du noch das alte <strong>AppCenter</strong>? Bitte deinstallieren – es wird nicht mehr unterstützt.</div>
  <?php endif; ?>

  <div class="card">
    <?php if (!$store['apps']): ?>
      <div class="muted" style="text-align:center;padding:30px 0">Noch keine Apps verfügbar.</div>
    <?php endif; ?>
    <?php foreach ($store['apps'] as $a): ?>
      <div class="app">
        <?php if (!empty($a['icon'])): ?>
          <img class="icon" style="background:none" alt="" src="icon.php?app=<?= urlencode($a['id']) ?>&amp;h=<?= urlencode($a['icon_hash'] ?? '') ?>">
        <?php else: ?>
          <div class="icon"><?= h($a['symbol'] ?? '📦') ?></div>
        <?php endif; ?>
        <div>
          <div class="name"><?= h($a['name']) ?></div>
          <div class="muted">Version <?= h($a['version']) ?> · <?= format_date($a['datum'] ?? null) ?> · <?= format_mb((int)$a['groesse']) ?></div>
          <div class="desc"><?= h($a['beschreibung'] ?? '') ?></div>
        </div>
        <a class="btn" href="dl.php?app=<?= urlencode($a['id']) ?>">Installieren</a>
        <?php if (!empty($a['aenderungen'])): ?>
          <details><summary>Änderungen</summary><pre><?= h($a['aenderungen']) ?></pre></details>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="muted" style="text-align:center">Stand: <?= format_datetime($store['erstellt'] ?? null) ?></p>
<?php endif;

page_foot();
