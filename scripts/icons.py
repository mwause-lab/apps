"""Original-App-Symbole aus dem Quell-Repo rendern (für Store-Seite und AppCenter).

Liest das Launcher-Symbol aus dem Quellcode (AndroidManifest → @mipmap/...),
versteht adaptive Symbole (Hintergrund + Vordergrund), Vektor-Grafiken,
<shape> mit Farbe/Verlauf, Farb-Ressourcen sowie PNG/WebP – und erzeugt ein PNG
mit abgerundeten Ecken. Klappt etwas nicht, liefert render_icon() None
und der Store zeigt weiter das Emoji.
"""
import io
import math
import re
import xml.etree.ElementTree as ET

ANDROID = "http://schemas.android.com/apk/res/android"
AAPT = "http://schemas.android.com/aapt"
SIZE = 192          # Ausgabegröße in Pixel
CANVAS = 432        # Arbeitsgröße für 108dp-Flächen (4 px pro dp)


def A(el, name, default=None):
    return el.get(f"{{{ANDROID}}}{name}", default)


class Repo:
    """Dateizugriff auf ein Repo – über eine Funktion read(pfad) -> bytes | None und die Pfadliste."""

    def __init__(self, paths, read):
        self.paths = paths
        self.read = read

    def text(self, path):
        b = self.read(path)
        return b.decode("utf-8", "replace") if b is not None else None


# ---------------------------------------------------------------- Ressourcen finden

def find_manifest(repo):
    cands = [p for p in repo.paths if p.endswith("src/main/AndroidManifest.xml")]
    cands.sort(key=lambda p: (not p.startswith("app/"), len(p)))
    for p in cands:
        t = repo.text(p)
        if t and "android:icon" in t:
            return p, t
    return None, None


def res_dir(manifest_path):
    return manifest_path.rsplit("/", 1)[0] + "/res/"


def find_res(repo, res, kind, name):
    """Datei zu @kind/name – bevorzugt Vektor/XML, sonst größtes Rasterbild."""
    pat = re.compile(re.escape(res) + kind + r"(-[^/]+)?/" + re.escape(name) + r"\.(xml|png|webp)$")
    hits = [p for p in repo.paths if pat.match(p)]
    if not hits:
        return None
    dens = ["anydpi-v26", "anydpi", "xxxhdpi", "xxhdpi", "xhdpi", "hdpi", "mdpi", ""]

    def rank(p):
        q = p[len(res):].split("/")[0]
        q = q.split("-", 1)[1] if "-" in q else ""
        q = q.replace("night-", "")
        night = "night" in p
        d = next((i for i, x in enumerate(dens) if x and x in q), len(dens))
        return (night, not p.endswith(".xml") if "anydpi" in q else 0, d)

    hits.sort(key=rank)
    return hits[0]


def load_colors(repo, res):
    colors = {}
    for p in repo.paths:
        if p.startswith(res + "values/") and p.endswith(".xml"):
            t = repo.text(p)
            if not t or "<color" not in t:
                continue
            try:
                root = ET.fromstring(t)
            except ET.ParseError:
                continue
            for c in root.iter("color"):
                if c.get("name") and c.text:
                    colors[c.get("name")] = c.text.strip()
    return colors


# ---------------------------------------------------------------- Farben

ANDROID_COLORS = {"white": "#FFFFFFFF", "black": "#FF000000", "transparent": "#00000000"}


def parse_color(v, colors, depth=0):
    """→ (rgb '#RRGGBB', alpha 0..1) oder None"""
    if not v or depth > 5:
        return None
    v = v.strip()
    if v.startswith("@android:color/"):
        return parse_color(ANDROID_COLORS.get(v.split("/")[-1]), colors, depth + 1)
    if v.startswith("@color/"):
        return parse_color(colors.get(v.split("/")[-1]), colors, depth + 1)
    if not v.startswith("#"):
        return None
    h = v[1:]
    if len(h) == 3:
        h = "FF" + "".join(c * 2 for c in h)
    elif len(h) == 4:
        h = "".join(c * 2 for c in h)
    elif len(h) == 6:
        h = "FF" + h
    if len(h) != 8:
        return None
    return "#" + h[2:], int(h[:2], 16) / 255.0


# ---------------------------------------------------------------- Vektor → SVG

class Svg:
    def __init__(self, colors):
        self.colors = colors
        self.defs = []
        self.n = 0

    def gid(self):
        self.n += 1
        return f"g{self.n}"

    def gradient(self, g):
        """<gradient> (Vektor über aapt:attr oder <shape>) → url(#id)"""
        gid = self.gid()
        typ = A(g, "type", "linear")
        stops = []
        items = list(g.findall("item"))
        if items:
            for it in items:
                c = parse_color(A(it, "color"), self.colors)
                if c:
                    stops.append((float(A(it, "offset", "0")), c))
        else:
            for off, key in ((0, "startColor"), (0.5, "centerColor"), (1, "endColor")):
                c = parse_color(A(g, key), self.colors)
                if c:
                    stops.append((off, c))
        st = "".join(f'<stop offset="{o}" stop-color="{c[0]}" stop-opacity="{c[1]:.3f}"/>' for o, c in stops)
        if typ == "radial":
            cx, cy, r = A(g, "centerX", "0.5"), A(g, "centerY", "0.5"), A(g, "gradientRadius", "0.5")
            self.defs.append(f'<radialGradient id="{gid}" gradientUnits="userSpaceOnUse" cx="{cx}" cy="{cy}" r="{r}">{st}</radialGradient>')
        else:
            sx, sy, ex, ey = (A(g, k) for k in ("startX", "startY", "endX", "endY"))
            self.defs.append(f'<linearGradient id="{gid}" gradientUnits="userSpaceOnUse" x1="{sx}" y1="{sy}" x2="{ex}" y2="{ey}">{st}</linearGradient>')
        return f"url(#{gid})"

    def paint(self, el, attr):
        """Farbe oder Verlauf für fillColor/strokeColor → (paint, opacity)"""
        for a in el.findall(f"{{{AAPT}}}attr"):
            if a.get("name") == f"android:{attr}":
                g = a.find("gradient")
                if g is not None:
                    return self.gradient(g), 1.0
        c = parse_color(A(el, attr), self.colors)
        return (c[0], c[1]) if c else ("none", 1.0)

    def walk(self, el, out):
        for c in el:
            tag = c.tag
            if tag == "group":
                tx, ty = float(A(c, "translateX", 0)), float(A(c, "translateY", 0))
                px, py = float(A(c, "pivotX", 0)), float(A(c, "pivotY", 0))
                sx, sy = float(A(c, "scaleX", 1)), float(A(c, "scaleY", 1))
                rot = float(A(c, "rotation", 0))
                out.append(f'<g transform="translate({tx + px},{ty + py}) rotate({rot}) scale({sx},{sy}) translate({-px},{-py})">')
                self.walk(c, out)
                out.append("</g>")
            elif tag == "clip-path":
                cid = self.gid()
                self.defs.append(f'<clipPath id="{cid}"><path d="{A(c, "pathData", "")}"/></clipPath>')
                out.append(f'<g clip-path="url(#{cid})">')
                out.append("\x00CLIP")   # Rest der Gruppe wird geclippt
            elif tag == "path":
                d = A(c, "pathData")
                if not d:
                    continue
                fill, fop = self.paint(c, "fillColor")
                stroke, sop = self.paint(c, "strokeColor")
                fop *= float(A(c, "fillAlpha", 1))
                sop *= float(A(c, "strokeAlpha", 1))
                attrs = [f'd="{d}"', f'fill="{fill}"', f'fill-opacity="{fop:.3f}"']
                if A(c, "fillType") == "evenOdd":
                    attrs.append('fill-rule="evenodd"')
                if stroke != "none":
                    attrs += [f'stroke="{stroke}"', f'stroke-opacity="{sop:.3f}"',
                              f'stroke-width="{A(c, "strokeWidth", "0")}"',
                              f'stroke-linecap="{A(c, "strokeLineCap", "butt")}"',
                              f'stroke-linejoin="{A(c, "strokeLineJoin", "miter")}"']
                out.append("<path " + " ".join(attrs) + "/>")
        # offene Clip-Gruppen schließen
        n = out.count("\x00CLIP")
        while "\x00CLIP" in out:
            out.remove("\x00CLIP")
        out.extend(["</g>"] * n)

    def vector(self, root, size):
        vw, vh = float(A(root, "viewportWidth")), float(A(root, "viewportHeight"))
        body = []
        self.walk(root, body)
        alpha = A(root, "alpha", "1")
        return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{size}" height="{size}" viewBox="0 0 {vw} {vh}">'
                f'<defs>{"".join(self.defs)}</defs><g opacity="{alpha}">{"".join(body)}</g></svg>')

    def shape(self, root, size):
        g = root.find("gradient")
        s = root.find("solid")
        if g is not None:
            angle = float(A(g, "angle", "0")) % 360
            # Winkel wie Android: 0 = links→rechts, 90 = unten→oben
            r = math.radians(angle)
            dx, dy = math.cos(r) / 2, -math.sin(r) / 2
            for k, v in (("startX", 0.5 - dx), ("startY", 0.5 - dy), ("endX", 0.5 + dx), ("endY", 0.5 + dy)):
                g.set(f"{{{ANDROID}}}{k}", str(v * size))
            if A(g, "type") == "radial":
                g.set(f"{{{ANDROID}}}centerX", str(float(A(g, "centerX", "0.5")) * size))
                g.set(f"{{{ANDROID}}}centerY", str(float(A(g, "centerY", "0.5")) * size))
                g.set(f"{{{ANDROID}}}gradientRadius", str(size / 2))
            fill = self.gradient(g)
            op = 1.0
        elif s is not None:
            c = parse_color(A(s, "color"), self.colors) or ("#000000", 0)
            fill, op = c
        else:
            fill, op = "none", 1.0
        return (f'<svg xmlns="http://www.w3.org/2000/svg" width="{size}" height="{size}">'
                f'<defs>{"".join(self.defs)}</defs><rect width="{size}" height="{size}" fill="{fill}" fill-opacity="{op}"/></svg>')


# ---------------------------------------------------------------- Rendern

def _png(svg):
    import cairosvg
    return cairosvg.svg2png(bytestring=svg.encode("utf-8"))


def drawable_layer(repo, res, ref, colors, size):
    """@drawable/… oder @color/… als PIL-Bild der Größe size×size"""
    from PIL import Image
    if ref.startswith("@color/") or ref.startswith("@android:color/") or ref.startswith("#"):
        c = parse_color(ref, colors)
        if not c:
            return None
        rgb = tuple(int(c[0][i:i + 2], 16) for i in (1, 3, 5))
        return Image.new("RGBA", (size, size), rgb + (int(c[1] * 255),))
    m = re.match(r"@(drawable|mipmap)/(.+)", ref)
    if not m:
        return None
    path = find_res(repo, res, m.group(1), m.group(2)) or find_res(repo, res, "drawable", m.group(2))
    if not path:
        return None
    if not path.endswith(".xml"):
        return Image.open(io.BytesIO(repo.read(path))).convert("RGBA").resize((size, size), Image.LANCZOS)
    root = ET.fromstring(repo.text(path))
    tag = root.tag
    if tag == "vector":
        return Image.open(io.BytesIO(_png(Svg(colors).vector(root, size)))).convert("RGBA")
    if tag == "shape":
        return Image.open(io.BytesIO(_png(Svg(colors).shape(root, size)))).convert("RGBA")
    if tag == "inset":
        inner = A(root, "drawable")
        frac = A(root, "inset", "0")
        f = float(frac.rstrip("%")) / 100 if frac.endswith("%") else float(re.sub(r"[^\d.]", "", frac) or 0) / 108
        img = Image.new("RGBA", (size, size), (0, 0, 0, 0))
        inner_size = max(1, int(size * (1 - 2 * f)))
        layer = drawable_layer(repo, res, inner, colors, inner_size) if inner else None
        if layer:
            img.alpha_composite(layer, (int(size * f), int(size * f)))
        return img
    if tag == "layer-list":
        img = Image.new("RGBA", (size, size), (0, 0, 0, 0))
        for it in root.findall("item"):
            ref2 = A(it, "drawable")
            layer = drawable_layer(repo, res, ref2, colors, size) if ref2 else None
            if layer:
                img.alpha_composite(layer)
        return img
    if tag == "bitmap":
        return drawable_layer(repo, res, A(root, "src", ""), colors, size)
    return None


def rounded(img, size=SIZE):
    from PIL import Image, ImageDraw
    img = img.resize((size, size), Image.LANCZOS)
    mask = Image.new("L", (size * 4, size * 4), 0)
    ImageDraw.Draw(mask).rounded_rectangle((0, 0, size * 4 - 1, size * 4 - 1), radius=int(size * 4 * 0.23), fill=255)
    mask = mask.resize((size, size), Image.LANCZOS)
    out = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    out.paste(img, (0, 0), mask)
    return out


def render_icon(repo):
    """→ PNG-Bytes oder None"""
    from PIL import Image
    mpath, mtext = find_manifest(repo)
    if not mpath:
        return None
    m = re.search(r'android:icon="@(mipmap|drawable)/([^"]+)"', mtext)
    if not m:
        return None
    res = res_dir(mpath)
    colors = load_colors(repo, res)
    path = find_res(repo, res, m.group(1), m.group(2))
    if not path:
        return None
    if path.endswith(".xml"):
        root = ET.fromstring(repo.text(path))
        if root.tag == "adaptive-icon":
            canvas = Image.new("RGBA", (CANVAS, CANVAS), (0, 0, 0, 0))
            for part in ("background", "foreground"):
                el = root.find(part)
                if el is None:
                    continue
                ref = A(el, "drawable")
                layer = None
                if ref:
                    layer = drawable_layer(repo, res, ref, colors, CANVAS)
                else:
                    inner = list(el)
                    if inner:
                        svg = Svg(colors)
                        s = svg.vector(inner[0], CANVAS) if inner[0].tag == "vector" else svg.shape(inner[0], CANVAS)
                        layer = Image.open(io.BytesIO(_png(s))).convert("RGBA")
                if layer:
                    canvas.alpha_composite(layer)
            # Sichtbarer Bereich eines adaptiven Symbols: mittlere 72 von 108 dp
            c0 = int(CANVAS * 18 / 108)
            img = canvas.crop((c0, c0, CANVAS - c0, CANVAS - c0))
        else:
            img = drawable_layer(repo, res, "@" + path.split("/")[-2].split("-")[0] + "/" + m.group(2), colors, CANVAS)
            if img is None:
                return None
    else:
        img = Image.open(io.BytesIO(repo.read(path))).convert("RGBA")
        out = io.BytesIO()
        img.resize((SIZE, SIZE), Image.LANCZOS).save(out, "PNG")   # klassisches Symbol – Form beibehalten
        return out.getvalue()
    out = io.BytesIO()
    rounded(img).save(out, "PNG", optimize=True)
    return out.getvalue()
