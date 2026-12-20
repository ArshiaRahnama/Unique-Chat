#!/usr/bin/env python3
import os, sys
from PIL import Image
HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.join(HERE, '..')
LOGO = sys.argv[1] if len(sys.argv) > 1 else os.path.join(ROOT, 'assets', 'logo', 'logo-1024.png')
PWA = os.path.join(ROOT, 'assets', 'pwa')
SPLASH = os.path.join(ROOT, 'assets', 'splash')
BG = (10, 10, 14)
DEVICES = [(440,956,3),(402,874,3),(430,932,3),(393,852,3),(428,926,3),(390,844,3),(375,812,3),(414,896,3),(414,896,2),(414,736,3),(375,667,2),(320,568,2)]
logo = Image.open(LOGO).convert('RGBA')
glyph = Image.open(os.path.join(os.path.dirname(LOGO), 'glyph-1024.png')).convert('RGBA')
glyph = glyph.crop(glyph.getbbox())
os.makedirs(PWA, exist_ok=True); os.makedirs(SPLASH, exist_ok=True)
for n in (192, 512):
    logo.resize((n, n), Image.LANCZOS).save(os.path.join(PWA, f'icon-{n}.png'), optimize=True)
logo.resize((512, 512), Image.LANCZOS).save(os.path.join(SPLASH, 'icon-src.png'), optimize=True)
def fit(img, box):
    k = box / max(img.size)
    return img.resize((max(1, int(img.width * k)), max(1, int(img.height * k))), Image.LANCZOS)
mono_src = fit(glyph, int(432 * 0.62))
mono = Image.new('RGBA', (432, 432), (0, 0, 0, 0))
mp = mono_src.load(); mm = mono.load()
ox, oy = (432 - mono_src.width) // 2, (432 - mono_src.height) // 2
for y in range(mono_src.height):
    for x in range(mono_src.width):
        r, g, b, a = mp[x, y]
        lum = 0.299 * r + 0.587 * g + 0.114 * b
        al = int(max(0.0, min(1.0, (lum - 95) / 90.0)) * a)
        if al and r > g * 0.9: mm[x + ox, y + oy] = (255, 255, 255, al)
mono.save(os.path.join(PWA, 'icon-monochrome-432.png'), optimize=True)
m = Image.new('RGBA', (512, 512), BG + (255,))
core = fit(glyph, int(512 * 0.56))
m.alpha_composite(core, ((512 - core.width) // 2, (512 - core.height) // 2))
m.convert('RGB').save(os.path.join(PWA, 'icon-maskable-512.png'), optimize=True)
for w, h, r in DEVICES:
    W, H = w * r, h * r
    for mode, bg in (('light', (255, 255, 255)), ('dark', BG)):
        im = Image.new('RGB', (W, H), bg)
        s = int(W * 0.26)
        ic = logo.resize((s, s), Image.LANCZOS)
        im.paste(ic, ((W - s) // 2, (H - s) // 2 - int(H * 0.02)), ic)
        im.save(os.path.join(SPLASH, f'ios-{w}x{h}x{r}-{mode}.png'), optimize=True)
fav = logo.resize((256, 256), Image.LANCZOS)
fav.save(os.path.join(ROOT, 'assets', 'logo', 'logo-256.png'), optimize=True)
logo.resize((512, 512), Image.LANCZOS).save(os.path.join(ROOT, 'assets', 'logo', 'logo-512.png'), optimize=True)
print('brand assets generated')
