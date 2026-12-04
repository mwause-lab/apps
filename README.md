# mwause-lab Apps – privater App-Store

**Hauptadresse (mit Anmeldung): https://apps.mwpages.eu** – Verwaltung unter `/admin.php`.
Die Action lädt Store und PHP-Dateien (`server/`) per FTPS zu all-inkl hoch.
Benutzerdaten und Einstellungen liegen dort in `_daten/` und werden beim Upload nie überschrieben.
Secrets: `STORE_TOKEN`, `FTP_HOST`, `FTP_USER`, `FTP_PASSWORD`, `STORE_SETUP_CODE` (nur für die Ersteinrichtung).

Schnittstelle für die Store-App (HTTP Basic Auth mit Store-Zugang):
`/api.php` (Katalog), `/api.php?pruefen=1` (Anmeldung prüfen), `/dl.php?app=<id>` (APK).

Die GitHub-Pages-Seite unten läuft vorerst parallel weiter.

Store-Seite (GitHub Pages) mit den freigegebenen Android-Apps aus den privaten mwause-lab-Repos.
Der Quellcode bleibt privat – hier liegen nur Katalog, Store-Seite und die Build-Logik.
Die APKs werden nicht ins Repo eingecheckt, sondern bei jedem Lauf frisch aus den Releases geholt.

## App freigeben oder sperren

**Per Schalter:** https://mwause-lab.github.io/apps/verwaltung.html öffnen, Token eingeben, Schalter setzen, speichern.
Der Token dafür braucht nur Zugriff auf das Repo `apps` mit **Contents: Read and write**
(eigener Token, nicht der `STORE_TOKEN`).

**Von Hand:** in `katalog.json` bei der App `"freigegeben": true` bzw. `false` setzen.
Nach dem Speichern baut die Action den Store automatisch neu – gesperrte Apps verschwinden dabei auch von der Seite.

Optionale Felder je App:

| Feld | Bedeutung |
|---|---|
| `apk_muster` | Regulärer Ausdruck für den APK-Dateinamen im Release (Standard: `\.apk$`) |
| `symbol` | Emoji als App-Symbol |

## Wann wird aktualisiert?

- bei jeder Änderung an `katalog.json`, `web/` oder `scripts/`
- automatisch alle 6 Stunden (neue Releases in den Quell-Repos)
- von Hand: Reiter **Actions → Store aktualisieren → Run workflow**

## Einrichtung (einmalig)

1. **Pages aktivieren:** Settings → Pages → *Source*: **GitHub Actions**
2. **Token anlegen:** github.com → Settings → Developer settings → Personal access tokens → *Fine-grained tokens* → Generate new token
   - Resource owner: mwause-lab
   - Repository access: *All repositories* (oder die App-Repos auswählen)
   - Permissions → Repository → **Contents: Read-only**
3. **Token hinterlegen:** in diesem Repo Settings → Secrets and variables → Actions → New repository secret
   - Name: `STORE_TOKEN`, Wert: der Token

## Für die spätere App-Zentrale

`apps.json` auf der Store-Seite enthält je App Version, Paketname, versionCode, Größe und SHA-256 –
daraus kann die Zentrale Updates erkennen und Downloads prüfen.
