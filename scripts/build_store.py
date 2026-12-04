#!/usr/bin/env python3
"""Baut die Store-Seite in _site/.

Liest katalog.json, holt fuer jede freigegebene App die APK aus dem neuesten
GitHub-Release des (privaten) Quell-Repos und schreibt _site/apps.json.
Nicht freigegebene Apps werden nie heruntergeladen oder veroeffentlicht.

Benoetigt: gh (GitHub CLI) mit GH_TOKEN, der Lesezugriff auf die Quell-Repos hat.
"""
import datetime
import glob
import hashlib
import json
import os
import pathlib
import re
import shutil
import subprocess
import sys
import tempfile

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from icons import Repo, render_icon  # noqa: E402

ROOT = pathlib.Path(__file__).resolve().parent.parent
OUT = ROOT / "_site"


def warn(msg):
    print(f"::warning::{msg}")


def gh_api(path):
    res = subprocess.run(["gh", "api", path], capture_output=True, text=True)
    if res.returncode != 0:
        raise RuntimeError(res.stderr.strip() or res.stdout.strip())
    return json.loads(res.stdout)


def find_aapt():
    home = os.environ.get("ANDROID_HOME") or os.environ.get("ANDROID_SDK_ROOT")
    if not home:
        return None
    tools = sorted(glob.glob(os.path.join(home, "build-tools", "*", "aapt2")))
    return tools[-1] if tools else None


AAPT = find_aapt()


def apk_info(apk):
    """Paketname, versionCode, versionName aus der APK (falls aapt2 vorhanden)."""
    if not AAPT:
        return {}
    res = subprocess.run([AAPT, "dump", "badging", str(apk)], capture_output=True, text=True)
    m = re.search(r"package: name='([^']*)' versionCode='([^']*)' versionName='([^']*)'", res.stdout)
    if not m:
        return {}
    return {"paket": m.group(1), "version_code": int(m.group(2) or 0), "version_name": m.group(3)}


def repo_files(repo):
    """Dateizugriff auf das Quell-Repo für das Symbol"""
    tree = gh_api(f"repos/{repo}/git/trees/HEAD?recursive=1")
    paths = [t["path"] for t in tree.get("tree", []) if t.get("type") == "blob"]

    def read(p):
        r = subprocess.run(["gh", "api", f"repos/{repo}/contents/{p}", "-H", "Accept: application/vnd.github.raw"],
                           capture_output=True)
        return r.stdout if r.returncode == 0 else None

    return Repo(paths, read)


def make_icon(app, icon_dir):
    """Original-Symbol rendern → (Dateiname, Hash) oder (None, None)"""
    try:
        png = render_icon(repo_files(app["repo"]))
    except Exception as e:  # Symbol ist nur Zierde – nie den Store daran scheitern lassen
        warn(f"{app['name']}: Symbol nicht erzeugt ({e})")
        return None, None
    if not png:
        print(f"  {app['name']}: kein Symbol gefunden – Emoji bleibt")
        return None, None
    icon_dir.mkdir(exist_ok=True)
    name = f"{safe(app['id'])}.png"
    (icon_dir / name).write_bytes(png)
    return name, hashlib.sha1(png).hexdigest()[:12]


def pick_asset(assets, pattern):
    matches = [a for a in assets if pattern.search(a["name"])]
    if not matches:
        return None
    # Release-Builds vor Debug-Builds bevorzugen
    matches.sort(key=lambda a: ("debug" in a["name"].lower(), a["name"]))
    return matches[0]


def safe(text):
    return re.sub(r"[^A-Za-z0-9._-]+", "_", text).strip("_") or "x"


def build_app(app, apk_dir, tmp):
    repo = app["repo"]
    pattern = re.compile(app.get("apk_muster", r"\.apk$"), re.IGNORECASE)
    releases = gh_api(f"repos/{repo}/releases?per_page=20")
    # Neueste zuerst – die Reihenfolge der GitHub-Liste ist nicht immer verlässlich
    releases.sort(key=lambda r: r.get("published_at") or r.get("created_at") or "", reverse=True)

    release = asset = None
    for rel in releases:
        # Entwürfe und Test-Versionen (Vorab-Releases aus Umbau-Zweigen) nie in den Store
        if rel.get("draft") or (rel.get("prerelease") and not app.get("vorabversionen")):
            continue
        asset = pick_asset(rel.get("assets", []), pattern)
        if asset:
            release = rel
            break
    if not release:
        warn(f"{app['name']}: kein Release mit APK in {repo} gefunden – App wird übersprungen")
        return None

    tag = release["tag_name"]
    subprocess.run(
        ["gh", "release", "download", tag, "-R", repo, "-p", asset["name"], "-D", tmp, "--clobber"],
        check=True,
    )
    src = pathlib.Path(tmp) / asset["name"]
    info = apk_info(src)
    version = info.get("version_name") or tag
    target = apk_dir / f"{safe(app['id'])}-{safe(version)}.apk"
    shutil.move(str(src), target)

    data = target.read_bytes()
    entry = {
        "id": app["id"],
        "name": app["name"],
        "symbol": app.get("symbol", "📦"),
        "beschreibung": app.get("beschreibung", ""),
        "version": version,
        "release": tag,
        "datum": release.get("published_at"),
        "groesse": len(data),
        "sha256": hashlib.sha256(data).hexdigest(),
        "apk": f"apks/{target.name}",
        "aenderungen": (release.get("body") or "")[:3000],
    }
    entry.update({k: v for k, v in info.items() if k in ("paket", "version_code")})
    icon, h = make_icon(app, apk_dir.parent / "icons")
    if icon:
        entry["icon"] = f"icons/{icon}"
        entry["icon_hash"] = h
    return entry


def main():
    katalog = json.loads((ROOT / "katalog.json").read_text(encoding="utf-8"))

    if OUT.exists():
        shutil.rmtree(OUT)
    shutil.copytree(ROOT / "web", OUT)
    apk_dir = OUT / "apks"
    apk_dir.mkdir()

    ids = [a["id"] for a in katalog["apps"]]
    if len(ids) != len(set(ids)):
        sys.exit("Fehler: doppelte id in katalog.json")

    apps = []
    with tempfile.TemporaryDirectory() as tmp:
        for app in katalog["apps"]:
            if not app.get("freigegeben"):
                print(f"– {app['name']}: nicht freigegeben")
                continue
            try:
                entry = build_app(app, apk_dir, tmp)
            except Exception as e:  # eine kaputte App soll den Store nicht stoppen
                warn(f"{app['name']}: {e}")
                continue
            if entry:
                print(f"✓ {app['name']} {entry['version']} paket={entry.get('paket')} code={entry.get('version_code')}")
                apps.append(entry)

    store = {
        "store": katalog.get("store", {}),
        "erstellt": datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds"),
        "apps": apps,
    }
    (OUT / "apps.json").write_text(json.dumps(store, ensure_ascii=False, indent=2), encoding="utf-8")
    (OUT / ".nojekyll").write_text("")
    print(f"Fertig: {len(apps)} App(s) im Store")


if __name__ == "__main__":
    main()
