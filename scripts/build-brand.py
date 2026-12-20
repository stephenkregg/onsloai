#!/usr/bin/env python3
"""Builds the ONSLO logo files (the site uses the text-only wordmark; the Orbital O is the favicon/app icon) in public/assets/brand/ (and public/favicon.svg) from one set of shapes.

Orbital O: a thick metallic O with an electric-blue orbital ring that passes behind it at the top-left and in
front of it at the bottom-right, plus a small cluster of blue pixels at the upper left.
Wordmark: ONSLO in rounded geometric strokes. Every version shares exactly the same geometry; only colours change.

Run: python3 scripts/build-brand.py   (PNG favicons need rsvg-convert)
"""
import os
import subprocess

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, 'public', 'assets', 'brand')
BLUE, CYAN = '#087BFF', '#00B7FF'

THEMES = {
    # name: (O gradient stops, wordmark colour)
    'dark': ([(0, '#FFFFFF'), (0.45, '#C9CED6'), (0.7, '#8E96A3'), (1, '#EEF1F5')], '#F2F4F7'),
    'light': ([(0, '#2B3038'), (0.5, '#0B0D10'), (1, '#000000')], '#0B0D10'),
}


def gradients(theme: str, prefix: str) -> str:
    stops = ''.join(f'<stop offset="{o}" stop-color="{c}"/>' for o, c in THEMES[theme][0])
    return (
        f'<linearGradient id="{prefix}metal" x1="0" y1="0" x2="1" y2="1">{stops}</linearGradient>'
        f'<linearGradient id="{prefix}orbit" x1="0" y1="0" x2="1" y2="0">'
        f'<stop offset="0" stop-color="{CYAN}"/><stop offset="0.5" stop-color="{BLUE}"/><stop offset="1" stop-color="{CYAN}"/></linearGradient>'
        f'<clipPath id="{prefix}back" clipPathUnits="userSpaceOnUse"><rect x="-10" y="-10" width="150" height="75"/></clipPath>'
        f'<clipPath id="{prefix}front" clipPathUnits="userSpaceOnUse"><rect x="-10" y="65" width="150" height="75"/></clipPath>'
    )


def symbol(prefix: str, simple: bool = False, tiny: bool = False) -> str:
    """The Orbital O in a 130 x 130 box. simple: favicon weights; tiny: 16 px, no pixel cluster."""
    orbit = 'cx="65" cy="65" rx="62" ry="19"'
    width = 13 if tiny else (9 if simple else 7)
    back = f'<ellipse {orbit} fill="none" stroke="url(#{prefix}orbit)" stroke-width="{width}" opacity="0.55" clip-path="url(#{prefix}back)"/>'
    front = f'<ellipse {orbit} fill="none" stroke="url(#{prefix}orbit)" stroke-width="{width}" stroke-linecap="round" clip-path="url(#{prefix}front)"/>'
    o_ring = f'<circle cx="65" cy="65" r="{40 if tiny else 38}" fill="none" stroke="url(#{prefix}metal)" stroke-width="{30 if tiny else (24 if simple else 21)}"/>'
    shine = '' if simple else '<path d="M38 44 A38 38 0 0 1 65 27" fill="none" stroke="#FFFFFF" stroke-opacity="0.35" stroke-width="3" stroke-linecap="round"/>'
    pixels = '' if tiny else (
        f'<rect x="13" y="16" width="9" height="9" rx="1.5" fill="{BLUE}"/><rect x="25" y="9" width="7" height="7" rx="1.2" fill="{CYAN}"/>'
        f'<rect x="7" y="29" width="6" height="6" rx="1" fill="{CYAN}"/>'
        + ('' if simple else f'<rect x="26" y="20" width="5" height="5" rx="1" fill="{BLUE}" opacity="0.8"/><rect x="36" y="4" width="4" height="4" rx="0.8" fill="{BLUE}" opacity="0.7"/>')
    )
    return f'<g transform="rotate(-32 65 65)">{back}</g>{o_ring}{shine}<g transform="rotate(-32 65 65)">{front}</g>{pixels}'


def wordmark(colour: str) -> str:
    """ONSLO in rounded geometric strokes, cap height 52, starting at x = 0."""
    s = f'fill="none" stroke="{colour}" stroke-width="10" stroke-linecap="round" stroke-linejoin="round"'
    letters = [
        f'<circle cx="26" cy="26" r="24" {s}/>',                                                    # O
        f'<path d="M72 50 V2 L108 50 V2" {s}/>',                                                     # N
        f'<path d="M163 9 C157 3 150 2 144 2 C134 2 127 7 127 14.5 C127 23 135 25 145 27 C155 29 164 31 164 39.5 C164 46.5 156 50 146 50 C138 50 131 47.5 126 42" {s}/>',  # S
        f'<path d="M186 2 V50 H216" {s}/>',                                                          # L
        f'<circle cx="260" cy="26" r="24" {s}/>',                                                    # O
    ]
    return ''.join(letters)


def svg(width: int, height: int, body: str, defs: str, background: str | None, title: str) -> str:
    bg = f'<rect width="100%" height="100%" fill="{background}"/>' if background else ''
    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {width} {height}" width="{width}" height="{height}" role="img" aria-label="{title}">'
            f'<title>{title}</title><defs>{defs}</defs>{bg}{body}</svg>\n')


def horizontal(theme: str, prefix: str = '') -> tuple[str, str]:
    """Symbol left, wordmark right, in a 470 x 130 box."""
    body = symbol(prefix) + f'<g transform="translate(158 39)">{wordmark(THEMES[theme][1])}</g>'
    return body, gradients(theme, prefix)


def write(name: str, content: str) -> None:
    path = os.path.join(OUT, name) if not name.startswith('/') else os.path.join(ROOT, name.lstrip('/'))
    with open(path, 'w', encoding='utf-8') as handle:
        handle.write(content)


def main() -> None:
    os.makedirs(OUT, exist_ok=True)
    for theme, background in (('dark', '#000000'), ('light', '#FFFFFF')):
        body, defs = horizontal(theme)
        write(f'onslo-logo-{theme}.svg', svg(470, 130, body, defs, None, 'ONSLO'))             # transparent, for that theme
        write(f'onslo-logo-{theme}-background.svg', svg(470, 130, body, defs, background, 'ONSLO'))
        write(f'onslo-symbol-{theme}.svg', svg(130, 130, symbol(''), gradients(theme, ''), None, 'ONSLO'))

    # Text-only logo (used on the site): the ONSLO wordmark on its own.
    for theme, background in (('dark', '#000000'), ('light', '#FFFFFF')):
        mark = wordmark(THEMES[theme][1])
        write(f'onslo-wordmark-{theme}.svg', f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -6 298 64" width="298" height="64" role="img" aria-label="ONSLO"><title>ONSLO</title>{mark}</svg>\n')
        write(f'onslo-wordmark-{theme}-background.svg', f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="-40 -30 366 112" width="366" height="112" role="img" aria-label="ONSLO"><title>ONSLO</title><rect x="-40" y="-30" width="366" height="112" fill="{background}"/>{mark}</svg>\n')
    write('onslo-wordmark-presentation.svg',
          '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 900" width="1600" height="900" role="img" aria-label="ONSLO">'
          '<rect width="1600" height="450" fill="#000000"/><rect y="450" width="1600" height="450" fill="#FFFFFF"/>'
          f'<g transform="translate(514 168) scale(2)">{wordmark(THEMES["dark"][1])}</g><g transform="translate(514 618) scale(2)">{wordmark(THEMES["light"][1])}</g></svg>\n')

    # The "O" from the wordmark on its own: the collapsed-menu logo, the favicon and the app icons.
    ring = '<circle cx="{c}" cy="{c}" r="{r}" fill="none" stroke="{colour}" stroke-width="{w}"/>'
    for theme in ('dark', 'light'):
        write(f'onslo-o-{theme}.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-6 -6 64 64" width="64" height="64" role="img" aria-label="ONSLO"><title>ONSLO</title>'
              + ring.format(c=26, r=24, colour=THEMES[theme][1], w=10) + '</svg>\n')
    favicon = ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><title>ONSLO</title>'
               '<style>circle{stroke:#0B0D12}@media (prefers-color-scheme:dark){circle{stroke:#F2F4F7}}</style>'
               '<circle cx="32" cy="32" r="25" fill="none" stroke-width="11"/></svg>\n')
    write('/public/favicon.svg', favicon)
    write('favicon.svg', favicon)

    # 16:9 presentation of both versions, for sharing the identity.
    dark_body, dark_defs = horizontal('dark', 'pd')
    light_body, light_defs = horizontal('light', 'pl')
    presentation = (
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 900" width="1600" height="900" role="img" aria-label="ONSLO logo, dark and light">'
        f'<title>ONSLO logo, dark and light</title><defs>{dark_defs}{light_defs}</defs>'
        '<rect width="1600" height="450" fill="#000000"/><rect y="450" width="1600" height="450" fill="#FFFFFF"/>'
        f'<g transform="translate(565 160)">{dark_body}</g><g transform="translate(565 610)">{light_body}</g></svg>\n'
    )
    write('onslo-brand-presentation.svg', presentation)

    # PNG favicons (dark O, readable on light tabs) and app icons (white O on a black tile).
    write('onslo-icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64"><title>ONSLO</title><circle cx="32" cy="32" r="25" fill="none" stroke="#0B0D12" stroke-width="11"/></svg>\n')
    write('onslo-icon-tiny.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64"><title>ONSLO</title><circle cx="32" cy="32" r="24" fill="none" stroke="#0B0D12" stroke-width="14"/></svg>\n')
    write('onslo-app-icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" width="512" height="512"><title>ONSLO</title><rect width="512" height="512" rx="112" fill="#0B0D12"/><circle cx="256" cy="256" r="132" fill="none" stroke="#F2F4F7" stroke-width="56"/></svg>\n')
    for size in (16, 32, 64):
        source = 'onslo-icon-tiny.svg' if size == 16 else 'onslo-icon.svg'
        subprocess.run(['rsvg-convert', '-w', str(size), '-h', str(size), os.path.join(OUT, source), '-o', os.path.join(OUT, f'favicon-{size}.png')], check=True)
    for size in (180, 192, 512):
        subprocess.run(['rsvg-convert', '-w', str(size), '-h', str(size), os.path.join(OUT, 'onslo-app-icon.svg'), '-o', os.path.join(OUT, f'app-icon-{size}.png')], check=True)
    subprocess.run(['rsvg-convert', '-w', '1600', os.path.join(OUT, 'onslo-brand-presentation.svg'), '-o', os.path.join(OUT, 'onslo-brand-presentation.png')], check=True)
    subprocess.run(['rsvg-convert', '-w', '1600', os.path.join(OUT, 'onslo-wordmark-presentation.svg'), '-o', os.path.join(OUT, 'onslo-wordmark-presentation.png')], check=True)
    print('Built ONSLO brand files in public/assets/brand/')


if __name__ == '__main__':
    main()
