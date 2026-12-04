# mwause-lab Apps – privater App-Store

**Hauptadresse (mit Anmeldung): https://apps.mwpages.eu** – Verwaltung unter `/admin.php`.
Die Action lädt Store und PHP-Dateien (`server/`) per FTPS zu all-inkl hoch.
Benutzerdaten und Einstellungen liegen dort in `_daten/` und werden beim Upload nie überschrieben.
Secrets: `STORE_TOKEN`, `FTP_HOST`, `FTP_USER`, `FTP_PASSWORD`, `STORE_SETUP_CODE` (nur für die Ersteinrichtung).

Schnittstelle für die Store-App (HTTP Basic Auth mit Store-Zugang):
`/api.php` (Katalog), `/api.php?pruefen=1` (Anmeldung prüfen), `/dl.php?app=<id>` (APK).

## App freigeben oder sperren

Im Admin-Tool (https://apps.mwpages.eu/admin.php → Apps) oder von Hand in `katalog.json` (`"freigegeben": true/false`).
Optionale Felder je App: `apk_muster` (Regex für den APK-Namen, Standard `\.apk$`), `symbol` (Emoji).

## Wann wird aktualisiert?

- bei jeder Änderung an `katalog.json`, `server/`, `web/` oder `scripts/`
- automatisch alle 6 Stunden (neue Releases in den Quell-Repos)
- im Admin-Tool unter Status oder auf GitHub: Actions → Store aktualisieren → Run workflow
