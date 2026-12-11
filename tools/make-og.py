#!/usr/bin/env python3
"""Draws the share pictures of devorba.rt.md: site/assets/og/og-{ro,en,ru}.png, 1200x630.

White, the 3D logo on the right, the page title in Inter Tight Semibold (the woff2 files the
site serves, fonts/inter-tight/). Needs Python 3 and Pillow built with FreeType.

    python3 tools/make-og.py [path/to/logo.png]

The logo defaults to site/assets/logo.webp; a larger PNG of the same logo looks sharper.
"""
import os
import sys

from PIL import Image, ImageDraw, ImageFont

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SITE = os.path.join(ROOT, 'site')
FONTS = os.path.join(SITE, 'fonts', 'inter-tight')
W, H = 1200, 630
INK = (10, 10, 10)
MUTE = (118, 118, 118)

TITLES = {
	'ro': ['Site-ul tău,', 'în toate', 'limbile lui.'],
	'en': ['Your site,', 'in all of its', 'languages.'],
	'ru': ['Ваш сайт —', 'на всех', 'его языках.'],
}
TAGS = {
	'ro': 'Plugin WordPress gratuit · Import din WPML',
	'en': 'Free WordPress plugin · Import from WPML',
	'ru': 'Бесплатный плагин WordPress · Импорт из WPML',
}


def subset(ch):
	"""The woff2 subset that holds a character (the unicode ranges of style.css)."""
	c = ord(ch)
	if 0x0400 <= c <= 0x045F or c in (0x0490, 0x0491, 0x04B0, 0x04B1, 0x2116):
		return 'cyrillic'
	if 0x0100 <= c <= 0x02FF and c not in (0x0131, 0x0152, 0x0153, 0x02BB, 0x02BC, 0x02C6, 0x02DA, 0x02DC):
		return 'latin-ext'
	return 'latin'


_cache = {}


def font(name, size, weight):
	key = (name, size, weight)
	if key not in _cache:
		f = ImageFont.truetype(os.path.join(FONTS, 'inter-tight-normal-%s.woff2' % name), size)
		f.set_variation_by_axes([weight])
		_cache[key] = f
	return _cache[key]


def runs(text):
	out = []
	for ch in text:
		s = subset(ch)
		if out and out[-1][0] == s:
			out[-1][1] += ch
		else:
			out.append([s, ch])
	return out


def width(text, size, weight, track=0.0):
	return sum(font(s, size, weight).getlength(t) for s, t in runs(text)) + track * size * max(0, len(text) - 1)


def draw_text(d, xy, text, size, weight, fill, track=0.0):
	x, y = xy
	for s, t in runs(text):
		f = font(s, size, weight)
		for ch in t:
			d.text((x, y), ch, font=f, fill=fill, anchor='ls')
			x += f.getlength(ch) + track * size


def make(lang, logo_path, out):
	im = Image.new('RGB', (W, H), (255, 255, 255))
	logo = Image.open(logo_path).convert('RGBA')
	side = 500
	logo = logo.resize((side, side), Image.LANCZOS).rotate(-6, resample=Image.BICUBIC, expand=True)
	im.paste(logo, (W - logo.width + 70, (H - logo.height) // 2 + 10), logo)
	d = ImageDraw.Draw(im)
	pad = 72
	track = -0.04
	# Brand, top left.
	draw_text(d, (pad, pad + 26), 'DeVorbaWP', 34, 600, INK, -0.02)
	# Title, in its lines: the largest size (at most 104px) whose longest line fits left of the logo.
	maxw = 650
	lines = TITLES[lang]
	size = 104
	while any(width(l, size, 600, track) > maxw for l in lines):
		size -= 2
	lh = round(size * 1.02)
	y = H - pad - 64 - lh * (len(lines) - 1)
	for l in lines:
		draw_text(d, (pad - round(size * 0.05), y), l, size, 600, INK, track)
		y += lh
	draw_text(d, (pad, H - pad + 4), TAGS[lang] + ' · devorba.rt.md', 24, 450, MUTE, -0.005)
	im = im.quantize(colors=256, method=Image.FASTOCTREE, dither=Image.FLOYDSTEINBERG)
	im.save(out, optimize=True)


def main():
	logo = sys.argv[1] if len(sys.argv) > 1 else os.path.join(SITE, 'assets', 'logo.webp')
	outdir = os.path.join(SITE, 'assets', 'og')
	os.makedirs(outdir, exist_ok=True)
	for lang in TITLES:
		out = os.path.join(outdir, 'og-%s.png' % lang)
		make(lang, logo, out)
		print('%s %d bytes' % (os.path.relpath(out, ROOT), os.path.getsize(out)))


if __name__ == '__main__':
	main()
