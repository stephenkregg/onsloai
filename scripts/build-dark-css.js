// Builds public/assets/css/dark.css from public/assets/css/app.css.
//
// Every rule's color-related declarations are copied under html[data-theme="dark"] with
// light colors turned dark and dark text turned light. Brand colors (buttons, icons, status
// dots) keep their hue. Run again after changing app.css: `npm run build` or
// `node scripts/build-dark-css.js`. Hand-tuned fixes live in DARK_EXTRA at the bottom.
'use strict';

const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const sourcePath = path.join(root, 'public', 'assets', 'css', 'app.css');
const outputPath = path.join(root, 'public', 'assets', 'css', 'dark.css');
const SCOPE = 'html[data-theme="dark"]';

const COLOR_PROPS = /^(color|background|background-color|background-image|border|border-(top|right|bottom|left|color|top-color|right-color|bottom-color|left-color|block|inline|block-start|block-end|inline-start|inline-end)|outline|outline-color|box-shadow|text-shadow|fill|stroke|caret-color|accent-color|text-decoration|text-decoration-color|column-rule|scrollbar-color|-webkit-text-fill-color|--.*)$/;
const NAMED = { white: [255, 255, 255], black: [0, 0, 0] };

function rgbToHsl(r, g, b) {
    r /= 255; g /= 255; b /= 255;
    const max = Math.max(r, g, b), min = Math.min(r, g, b);
    const l = (max + min) / 2;
    if (max === min) return [0, 0, l];
    const d = max - min;
    const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
    let h;
    if (max === r) h = (g - b) / d + (g < b ? 6 : 0);
    else if (max === g) h = (b - r) / d + 2;
    else h = (r - g) / d + 4;
    return [h * 60, s, l];
}

function hslToRgb(h, s, l) {
    const c = (1 - Math.abs(2 * l - 1)) * s;
    const x = c * (1 - Math.abs(((h / 60) % 2) - 1));
    const m = l - c / 2;
    const [r, g, b] = h < 60 ? [c, x, 0] : h < 120 ? [x, c, 0] : h < 180 ? [0, c, x] : h < 240 ? [0, x, c] : h < 300 ? [x, 0, c] : [c, 0, x];
    return [r, g, b].map((v) => Math.round((v + m) * 255));
}

function toHex([r, g, b], a) {
    const hex = '#' + [r, g, b].map((v) => Math.max(0, Math.min(255, v)).toString(16).padStart(2, '0')).join('');
    return a === undefined || a >= 1 ? hex : `rgba(${r}, ${g}, ${b}, ${+a.toFixed(3)})`;
}

/** The heart of the theme: one light-mode color in, its dark-mode partner out. */
function mapColor(rgb, alpha, prop) {
    const [h, s, l] = rgbToHsl(...rgb);
    const isText = prop === 'color' || prop === 'fill' || prop === '-webkit-text-fill-color' || prop === 'caret-color';
    const isLine = /border|outline|column-rule/.test(prop);
    const isShadow = /shadow/.test(prop);
    let nl = l;
    let ns = s;
    if (isShadow) {
        // Shadows stay dark; light glows become faint dark ones.
        return toHex(l > 0.5 ? [0, 0, 0] : rgb, Math.min(alpha ?? 1, 0.5));
    }
    if (isText && l >= 0.85) {
        return toHex(rgb, alpha);                                         // light text already sits on a dark or colored fill
    }
    if (s < 0.2 && !isText && !isLine && l < 0.25) {
        return toHex(rgb, alpha);                                         // dark filled buttons and chips stay dark
    }
    if (s < 0.2) {
        if (isLine && l >= 0.75) nl = 0.27 - (l - 0.75) * 0.25;          // light borders → subtle dark borders
        else if (l >= 0.9) nl = 0.16 - (l - 0.9) * 0.6;                  // white/near-white surfaces → dark surfaces
        else nl = 0.95 - l * (0.79 / 0.9);                                // gray text and dark fills flip
        if (isText) nl = Math.max(nl, 0.6);                               // text always readable
    } else if (l >= 0.86) {
        nl = isLine ? 0.3 : 0.18;                                         // pale tints (badges, alerts) → deep tints
        ns = Math.min(s, 0.5);
    } else if (isText && l < 0.5) {
        nl = 0.72;                                                         // dark colored text → lighter same hue
    } else if (l < 0.18) {
        nl = isText ? 0.85 : 0.2;
    }
    return toHex(hslToRgb(h, ns, nl), alpha);
}

const COLOR_RE = /#([0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})\b|rgba?\(([^)]+)\)|\b(white|black)\b/g;

function mapValue(value, prop) {
    return value.replace(COLOR_RE, (match, hex, rgbArgs, named) => {
        let rgb;
        let alpha;
        if (hex) {
            let full = hex;
            if (hex.length <= 4) full = hex.split('').map((c) => c + c).join('');
            rgb = [0, 2, 4].map((i) => parseInt(full.slice(i, i + 2), 16));
            if (full.length === 8) alpha = parseInt(full.slice(6, 8), 16) / 255;
        } else if (rgbArgs) {
            const parts = rgbArgs.split(/[\s,/]+/).filter(Boolean);
            if (parts.some((p) => p.includes('var('))) return match;
            rgb = parts.slice(0, 3).map((p) => (p.endsWith('%') ? Math.round(parseFloat(p) * 2.55) : parseFloat(p)));
            if (parts[3] !== undefined) alpha = parts[3].endsWith('%') ? parseFloat(parts[3]) / 100 : parseFloat(parts[3]);
        } else {
            rgb = NAMED[named];
        }
        return mapColor(rgb, alpha, prop.startsWith('--') ? 'background' : prop);
    });
}

function scopeSelector(selector) {
    return selector.split(',').map((part) => {
        const sel = part.trim();
        if (sel === '' || /^(from|to|\d+%)$/.test(sel)) return sel;
        if (sel.startsWith(':root')) return SCOPE + sel.slice(5);
        if (/^html\b/.test(sel)) return SCOPE + sel.slice(4);
        return `${SCOPE} ${sel}`;
    }).join(', ');
}

function splitDeclarations(body) {
    const out = [];
    let depth = 0;
    let current = '';
    for (const ch of body) {
        if (ch === '(') depth++;
        if (ch === ')') depth--;
        if (ch === ';' && depth === 0) { out.push(current); current = ''; } else current += ch;
    }
    if (current.trim()) out.push(current);
    return out;
}

/** Walks the stylesheet, keeping @media/@supports wrappers and skipping @keyframes/@font-face. */
function transform(css) {
    let i = 0;
    function block() {
        let result = '';
        while (i < css.length) {
            const open = css.indexOf('{', i);
            const close = css.indexOf('}', i);
            if (close !== -1 && (open === -1 || close < open)) { i = close + 1; return result; }
            if (open === -1) { i = css.length; return result; }
            const prelude = css.slice(i, open).trim();
            i = open + 1;
            if (/^@(media|supports|container|layer)/.test(prelude)) {
                const inner = block();
                if (inner.trim()) result += `${prelude} {\n${inner}}\n`;
            } else if (prelude.startsWith('@')) {
                let depth = 1;
                while (i < css.length && depth > 0) { if (css[i] === '{') depth++; else if (css[i] === '}') depth--; i++; }
            } else {
                const end = css.indexOf('}', i);
                const body = css.slice(i, end);
                i = end + 1;
                const decls = splitDeclarations(body).map((d) => {
                    const colon = d.indexOf(':');
                    if (colon === -1) return null;
                    const prop = d.slice(0, colon).trim().toLowerCase();
                    const value = d.slice(colon + 1).trim();
                    if (!COLOR_PROPS.test(prop)) return null;
                    if (prop.startsWith('--') && !COLOR_RE.test(value)) { COLOR_RE.lastIndex = 0; return null; }
                    COLOR_RE.lastIndex = 0;
                    return `${prop}: ${mapValue(value, prop)}`;
                }).filter(Boolean);
                if (decls.length) result += `${scopeSelector(prelude)} { ${decls.join('; ')}; }\n`;
            }
        }
        return result;
    }
    return block();
}

// Hand-tuned values that read better than the automatic mapping.
const DARK_EXTRA = `
${SCOPE} {
    color-scheme: dark;
    --page: #111316;
    --surface: #1a1d21;
    --sidebar: #15171a;
    --ink: #e6e8eb;
    --muted: #a2a7af;
    --soft: #868b93;
    --line: #2b2f35;
    --blue: #3b82f6;
    --blue-hover: #2f6fd9;
    --blue-light: #17243a;
    --success: #4ade80;
    --error: #f87171;
}
${SCOPE} body { background: var(--page); color: var(--ink); }
${SCOPE} .brand img { filter: invert(1) hue-rotate(180deg) brightness(1.1); }
${SCOPE} input, ${SCOPE} select, ${SCOPE} textarea { background-color: #15181c; color: var(--ink); border-color: #343941; }
${SCOPE} input::placeholder, ${SCOPE} textarea::placeholder { color: #7d828a; }
${SCOPE} input[type="file"] { background: transparent; border: 0; }
${SCOPE} code { color: #f0a6ca; }
${SCOPE} dialog { background: var(--surface); color: var(--ink); }
${SCOPE} .sidebar-nav .nav-link[href="/admin"]:hover, ${SCOPE} .sidebar-nav .nav-link[href="/admin"].active { background: #7f1d1d; color: #fff; }
${SCOPE} .sidebar-nav .nav-link[href="/admin"]:hover svg, ${SCOPE} .sidebar-nav .nav-link[href="/admin"]:hover .icon-tile,
${SCOPE} .sidebar-nav .nav-link[href="/admin"].active svg, ${SCOPE} .sidebar-nav .nav-link[href="/admin"].active .icon-tile { color: #fff; }
${SCOPE} .two-factor-qr { background: #fff; }
`;

const css = fs.readFileSync(sourcePath, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/@import[^;]+;/g, '');
const output = '/* Generated by scripts/build-dark-css.js from app.css. Do not edit by hand. */\n'
    + transform(css) + DARK_EXTRA;
fs.writeFileSync(outputPath, output);
console.log(`Built ${path.relative(root, outputPath)} (${output.split('\n').length} lines)`);
