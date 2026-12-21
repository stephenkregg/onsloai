# Builds the ONSLO AI web logo, icons and favicon from the official logo, without redrawing it.
# Usage: python3 scripts/build-onslo-ai-logo.py public/assets/onslo-ai-logo.png public/assets && cp public/assets/favicon.ico public/favicon.ico
# Needs Pillow (pip install pillow). See docs/brand.md.
import sys
from PIL import Image, ImageDraw
src, out = sys.argv[1], sys.argv[2]
logo = Image.open(src).convert('RGBA')
W, H = logo.size

def keyed(img):
    """Black background -> transparent. The art is premultiplied over pure black, so alpha = max channel
    and colour = channel / alpha. Fills keep their exact colours; anti-aliased edges keep their softness."""
    px = img.load(); w, h = img.size
    res = Image.new('RGBA', (w, h)); rp = res.load()
    for y in range(h):
        for x in range(w):
            r, g, b, _ = px[x, y]
            m = max(r, g, b)
            if m < 14:
                rp[x, y] = (0, 0, 0, 0); continue
            a = m / 255
            rp[x, y] = (min(255, round(r / a)), min(255, round(g / a)), min(255, round(b / a)), m)
    return res

# 1) Full logo for the web: content box (70,186)-(2089,497) + even padding, transparent, 1200 px wide.
pad = 24
box = (70 - pad, 186 - pad, 2089 + 1 + pad, 497 + 1 + pad)
full = keyed(logo.crop(box))
full_w = 1200
full = full.resize((full_w, round(full.height * full_w / full.width)), Image.LANCZOS)
full.save(f'{out}/onslo-ai-logo-web.png', optimize=True)
print('web logo', full.size, 'ratio', round((box[2]-box[0])/(box[3]-box[1]), 4), '->', round(full.width/full.height, 4))

# 2) Symbol (x 70-439, y 186-496) centred on the logo's own black, as rounded or full-bleed squares.
sym = logo.crop((70, 186, 440, 497))
def icon(size, rounded, fill=0.64):
    big = 1024
    canvas = Image.new('RGBA', (big, big), (0, 0, 0, 0))
    mask = Image.new('L', (big, big), 0)
    ImageDraw.Draw(mask).rounded_rectangle((0, 0, big - 1, big - 1), radius=int(big * 0.22) if rounded else 0, fill=255)
    canvas.paste((0, 0, 0, 255), (0, 0), mask)
    s = fill * big / max(sym.size)
    art = sym.resize((round(sym.width * s), round(sym.height * s)), Image.LANCZOS)
    art_keyed = keyed(art)
    canvas.alpha_composite(art_keyed, ((big - art.width) // 2, (big - art.height) // 2))
    canvas.putalpha(Image.composite(canvas.getchannel('A'), Image.new('L', (big, big), 0), mask))
    return canvas.resize((size, size), Image.LANCZOS)
for s in (16, 32, 48, 64, 128, 256):
    icon(s, True, 0.70 if s <= 32 else 0.64).save(f'{out}/onslo-icon-{s}.png', optimize=True)
for s in (180, 192, 512):          # app / home-screen icons: full-bleed, symbol inside the maskable safe zone
    icon(s, False, 0.58).save(f'{out}/onslo-icon-{s}.png', optimize=True)
ico = icon(256, True, 0.64)
ico.save(f'{out}/favicon.ico', sizes=[(16, 16), (32, 32), (48, 48), (64, 64), (128, 128), (256, 256)])
print('icons done')
