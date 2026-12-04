<?php
// Gemeinsame Funktionen für Store und Admin-Tool (apps.mwpages.eu)
declare(strict_types=1);

const REPO = 'mwause-lab/apps';
const WORKFLOW = 'store.yml';
const SPERR_VERSUCHE = 10;      // Fehlversuche pro IP …
const SPERR_SEKUNDEN = 900;     // … innerhalb von 15 Minuten

define('BASE', __DIR__);
define('DATA', BASE . '/_daten');
define('STORE', BASE . '/store');

// ---------- Dateien ----------
function json_load(string $f, $default)
{
    if (!is_file($f)) return $default;
    $d = json_decode((string)file_get_contents($f), true);
    return $d === null ? $default : $d;
}

function json_save(string $f, $data): void
{
    if (!is_dir(dirname($f))) mkdir(dirname($f), 0700, true);
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($tmp, $f);
}

function config(): array { return json_load(DATA . '/config.json', []); }
function save_config(array $c): void { json_save(DATA . '/config.json', $c); }
function users(): array { return json_load(DATA . '/benutzer.json', []); }
function save_users(array $u): void { ksort($u, SORT_NATURAL | SORT_FLAG_CASE); json_save(DATA . '/benutzer.json', $u); }
function store_data(): array { return json_load(STORE . '/apps.json', ['apps' => [], 'erstellt' => null]); }

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function valid_name(string $n): bool { return (bool)preg_match('/^[A-Za-z0-9._-]{2,40}$/', $n); }

/** Zugangs-Passwörter haben das Format XXXX-XXXX-XXXX (Buchstaben/Ziffern) */
const PW_FORMAT_TEXT = 'Passwort im Format XXXX-XXXX-XXXX (nur Buchstaben und Ziffern).';
function valid_user_pw(string $p): bool { return (bool)preg_match('/^[A-Za-z0-9]{4}-[A-Za-z0-9]{4}-[A-Za-z0-9]{4}$/', $p); }

/** Passwort prüfen – die Eingabefelder fügen Bindestriche automatisch ein,
 *  daher zählt auch die Variante ohne Bindestriche (für ältere/freie Passwörter). */
function pw_matches(string $pw, string $hash): bool
{
    if (password_verify($pw, $hash)) return true;
    return strpos($pw, '-') !== false && password_verify(str_replace('-', '', $pw), $hash);
}

// ---------- Sitzung ----------
function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = DATA . '/sitzungen';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    session_save_path($dir);
    session_name('mwstore');
    session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function check_csrf(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Sitzung abgelaufen – bitte Seite neu laden.');
    }
}

// ---------- Schutz gegen Passwort-Raten ----------
function ip_key(): string { return hash('sha256', $_SERVER['REMOTE_ADDR'] ?? ''); }

function throttled(): bool
{
    $e = json_load(DATA . '/sperren.json', [])[ip_key()] ?? null;
    return $e && $e['n'] >= SPERR_VERSUCHE && time() - $e['t'] < SPERR_SEKUNDEN;
}

function note_fail(): void
{
    $d = json_load(DATA . '/sperren.json', []);
    foreach ($d as $k => $e) if (time() - $e['t'] > SPERR_SEKUNDEN) unset($d[$k]);
    $e = $d[ip_key()] ?? ['n' => 0, 't' => 0];
    $d[ip_key()] = ['n' => $e['n'] + 1, 't' => time()];
    json_save(DATA . '/sperren.json', $d);
    usleep(400000);
}

function clear_fail(): void
{
    $d = json_load(DATA . '/sperren.json', []);
    if (isset($d[ip_key()])) { unset($d[ip_key()]); json_save(DATA . '/sperren.json', $d); }
}

// ---------- Anmeldung ----------
/** Prüft Zugangsdaten. Rückgabe: ['name'=>…, 'admin'=>bool, 'v'=>int] oder null */
function check_login(string $name, string $pw): ?array
{
    if (throttled()) return null;
    $cfg = config();
    if (!empty($cfg['admin']) && hash_equals($cfg['admin']['name'], $name) && pw_matches($pw, $cfg['admin']['hash'])) {
        clear_fail();
        return ['name' => $name, 'admin' => true, 'v' => (int)($cfg['admin']['v'] ?? 1)];
    }
    $u = users();
    if (isset($u[$name]) && !empty($u[$name]['aktiv']) && pw_matches($pw, $u[$name]['hash'])) {
        clear_fail();
        $u[$name]['letzter_login'] = date('c');
        save_users($u);
        return ['name' => $name, 'admin' => false, 'v' => (int)($u[$name]['v'] ?? 1)];
    }
    note_fail();
    return null;
}

function basic_auth(): ?array
{
    $user = $_SERVER['PHP_AUTH_USER'] ?? null;
    $pw = $_SERVER['PHP_AUTH_PW'] ?? null;
    if ($user === null) {
        $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (stripos($hdr, 'Basic ') === 0) {
            $dec = base64_decode(substr($hdr, 6), true) ?: '';
            if (strpos($dec, ':') !== false) [$user, $pw] = explode(':', $dec, 2);
        }
    }
    return $user === null ? null : [(string)$user, (string)$pw];
}

/** Sitzung noch gültig? (Konto gesperrt/gelöscht oder Passwort geändert → abgemeldet) */
function session_valid(array $s): bool
{
    if ($s['admin']) {
        $a = config()['admin'] ?? null;
        return $a && $a['name'] === $s['name'] && (int)($a['v'] ?? 1) === $s['v'];
    }
    $u = users()[$s['name']] ?? null;
    return $u && !empty($u['aktiv']) && (int)($u['v'] ?? 1) === $s['v'];
}

/** Angemeldeter Nutzer (Sitzung im Browser oder Basic-Auth der App) */
function current_user(): ?array
{
    start_session();
    if (!empty($_SESSION['login'])) {
        if (session_valid($_SESSION['login'])) return $_SESSION['login'];
        unset($_SESSION['login']);
    }
    $b = basic_auth();
    return $b ? check_login($b[0], $b[1]) : null;
}

function login_session(array $login): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['login'] = $login;
}

function logout(): void
{
    start_session();
    $_SESSION = [];
    session_destroy();
}

function require_basic_auth(): array
{
    $u = current_user();
    if ($u) return $u;
    header('WWW-Authenticate: Basic realm="mwause-lab Apps", charset="UTF-8"');
    http_response_code(throttled() ? 429 : 401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['fehler' => throttled() ? 'Zu viele Fehlversuche – bitte später erneut versuchen.' : 'Anmeldung erforderlich']);
    exit;
}

// ---------- GitHub ----------
function github(string $method, string $path, ?array $body = null): array
{
    $token = config()['github_token'] ?? '';
    if ($token === '') return [0, ['message' => 'Kein GitHub-Token hinterlegt (Admin → Einstellungen).']];
    $ch = curl_init('https://api.github.com' . $path);
    $hdr = ['Authorization: Bearer ' . $token, 'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: mwause-lab-store'];
    if ($body !== null) { $hdr[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr,
                            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $res = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) return [0, ['message' => 'Verbindung zu GitHub fehlgeschlagen: ' . $err]];
    return [$status, json_decode((string)$res, true) ?? []];
}

// ---------- Darstellung ----------
function format_mb(int $b): string { return str_replace('.', ',', sprintf('%.1f MB', $b / 1048576)); }
function format_date(?string $d): string { return $d ? date('d.m.Y', strtotime($d)) : '–'; }
function format_datetime(?string $d): string { return $d ? date('d.m.Y H:i', strtotime($d)) : '–'; }

function page_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    ?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?></title>
<style>
  :root { --bg:#0f1419; --card:#1a2129; --line:#2a333d; --text:#e6edf3; --muted:#8b98a5;
          --accent:#3b9eff; --accent-text:#fff; --hint:#1d2a38; --ok:#3fb950; --err:#f85149; }
  :root[data-theme="light"] { --bg:#f4f6f8; --card:#fff; --line:#dde3e9; --text:#1a2129; --muted:#5c6b7a;
          --accent:#0a6fd6; --hint:#e6f0fb; --ok:#1a7f37; --err:#cf222e; }
  @media (prefers-color-scheme: light) { :root:not([data-theme="dark"]):not([data-theme="light"]) {
          --bg:#f4f6f8; --card:#fff; --line:#dde3e9; --text:#1a2129; --muted:#5c6b7a;
          --accent:#0a6fd6; --hint:#e6f0fb; --ok:#1a7f37; --err:#cf222e; } }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--text); font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
  .wrap { max-width:820px; margin:0 auto; padding:0 16px 40px; }
  header { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:20px 0 8px; flex-wrap:wrap; }
  h1 { font-size:1.4rem; margin:0; } h2 { font-size:1.1rem; margin:0 0 10px; }
  .muted { color:var(--muted); font-size:.85rem; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:14px; margin:12px 0; }
  .hint { background:var(--hint); border-radius:12px; padding:12px 14px; font-size:.9rem; margin:12px 0; }
  .ok { color:var(--ok); } .err { color:var(--err); }
  .msg { border-radius:10px; padding:10px 12px; margin:12px 0; background:var(--hint); }
  .msg.err { color:var(--err); } .msg.ok { color:var(--ok); }
  input, select { background:var(--bg); color:var(--text); border:1px solid var(--line); border-radius:8px;
                  padding:8px 10px; font:inherit; font-size:.95rem; }
  input[type=text], input[type=password] { width:100%; }
  label { display:block; font-size:.85rem; color:var(--muted); margin:8px 0 4px; }
  button, a.btn { background:var(--accent); color:var(--accent-text); border:0; border-radius:10px; padding:9px 14px;
                  font:inherit; font-size:.9rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-block; white-space:nowrap; }
  button.sec, a.sec { background:transparent; color:var(--text); border:1px solid var(--line); }
  button.danger { background:transparent; color:var(--err); border:1px solid var(--line); }
  button.small { padding:5px 10px; font-size:.8rem; }
  .row { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
  .grid2 { display:grid; grid-template-columns:1fr 1fr; gap:0 12px; }
  @media (max-width:560px) { .grid2 { grid-template-columns:1fr; } }
  nav.tabs { display:flex; gap:6px; flex-wrap:wrap; margin:8px 0; }
  nav.tabs a { padding:8px 12px; border-radius:10px; color:var(--text); text-decoration:none; border:1px solid var(--line); font-size:.9rem; }
  nav.tabs a.active { background:var(--accent); color:var(--accent-text); border-color:var(--accent); }
  table { width:100%; border-collapse:collapse; font-size:.9rem; }
  th, td { text-align:left; padding:8px 6px; border-bottom:1px solid var(--line); vertical-align:middle; }
  th { color:var(--muted); font-weight:500; font-size:.8rem; }
  .app { display:grid; grid-template-columns:48px 1fr auto; gap:12px; align-items:center; padding:12px 0; border-bottom:1px solid var(--line); }
  .app:last-child { border-bottom:0; }
  .icon { width:48px; height:48px; border-radius:12px; background:var(--bg); display:grid; place-items:center; font-size:26px; }
  .name { font-weight:600; } .desc { font-size:.9rem; }
  details { grid-column:1/-1; font-size:.85rem; color:var(--muted); }
  details pre { white-space:pre-wrap; font:inherit; margin:6px 0 0; }
  .sw { position:relative; width:48px; height:28px; display:inline-block; }
  .sw input { opacity:0; width:0; height:0; }
  .sw span { position:absolute; inset:0; background:var(--line); border-radius:28px; transition:.15s; cursor:pointer; }
  .sw span::before { content:""; position:absolute; width:22px; height:22px; left:3px; top:3px; background:#fff; border-radius:50%; transition:.15s; }
  .sw input:checked + span { background:var(--accent); }
  .sw input:checked + span::before { transform:translateX(20px); }
  .badge { font-size:.75rem; padding:2px 8px; border-radius:20px; border:1px solid var(--line); color:var(--muted); }
  .badge.on { color:var(--ok); border-color:var(--ok); } .badge.off { color:var(--err); border-color:var(--err); }
  .login { max-width:380px; margin:40px auto; }
  code { font-size:.85em; }
</style>
</head>
<body>
<div class="wrap">
<?php
}

function theme_select(): string
{
    return '<select id="theme" aria-label="Darstellung"><option value="system">System</option>'
         . '<option value="light">Hell</option><option value="dark">Dunkel</option></select>';
}

function page_foot(): void
{
    ?>
</div>
<script>
  (function () {
    var sel = document.getElementById('theme');
    function apply(t) { if (t === 'system') document.documentElement.removeAttribute('data-theme');
                        else document.documentElement.setAttribute('data-theme', t); }
    var saved = 'system'; try { saved = localStorage.getItem('theme') || 'system'; } catch (e) {}
    apply(saved);
    if (sel) { sel.value = saved; sel.onchange = function () { apply(sel.value); try { localStorage.setItem('theme', sel.value); } catch (e) {} }; }
    // Bindestriche XXXX-XXXX-XXXX beim fortlaufenden Tippen bzw. Einfügen
    document.querySelectorAll('input[data-pw]').forEach(function (el) {
      el.addEventListener('input', function (ev) {
        var v = el.value;
        if (ev.inputType === 'insertText' && /^([A-Za-z0-9]{4}|[A-Za-z0-9]{4}-[A-Za-z0-9]{4})$/.test(v)) el.value = v + '-';
        else if (ev.inputType === 'insertFromPaste' && /^[A-Za-z0-9]{12}$/.test(v)) el.value = v.replace(/(.{4})(.{4})(.{4})/, '$1-$2-$3');
      });
    });
    // Passwort sichtbar machen
    document.querySelectorAll('input[type=password][data-eye]').forEach(function (el) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'sec small'; b.textContent = '👁'; b.title = 'Passwort zeigen';
      b.style.marginLeft = '6px';
      var wrap = document.createElement('div'); wrap.className = 'row'; wrap.style.flexWrap = 'nowrap';
      el.parentNode.insertBefore(wrap, el); wrap.appendChild(el); wrap.appendChild(b);
      b.onclick = function () { var t = el.type === 'password'; el.type = t ? 'text' : 'password'; b.textContent = t ? '🙈' : '👁'; };
    });
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
      el.addEventListener('click', function (ev) { if (!confirm(el.getAttribute('data-confirm'))) ev.preventDefault(); });
    });
  })();
</script>
</body>
</html>
<?php
}
