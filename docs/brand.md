# ONSLO AI brand assets

The official logo is `public/assets/onslo-ai-logo.png` (2161 × 728, white "ONSLO" and blue "AI" on black).
It is kept exactly as supplied. Everything else is derived from it by
`scripts/build-onslo-ai-logo.py`; nothing is redrawn, recoloured or stretched.

| File | What it is | Used for |
|---|---|---|
| `onslo-ai-logo.png` | Original, unchanged | Source of truth, downloads |
| `onslo-ai-logo-web.png` | Same logo, empty black margin trimmed, black made transparent, 1200 × 209 | Every on-screen logo |
| `onslo-icon-16/32/48/64/128/256.png` | ONSLO symbol on the logo's black, rounded | Favicons, collapsed menu |
| `onslo-icon-180/192/512.png` | ONSLO symbol on black, full-bleed | iPhone home screen, Android / installed app |
| `favicon.ico` (also `public/favicon.ico`) | 16–256 px in one file | Browser tabs |

The white letters need a dark surface. On dark screens the logo sits directly on the interface; on light
screens it sits on its own black (`onslo-logo-badge`, or the light-mode sidebar rule).

## Where it appears

All pages use the helpers in `app/helpers.php` (`brand_logo()`, `brand_icon()`, `brand_asset_url()`) and
the favicon partial `resources/views/partials/brand-head.php`, so changing a file updates every page.

- Public header (landing, terms, privacy, login, register, password reset, email verification, team invitation, errors): `resources/views/layout.php`
- Member and Admin side menu (full logo expanded, symbol collapsed) and the phone top bar: `resources/views/layout.php`
- Offline page, shared Assistant answers: `resources/views/offline.php`, `resources/views/assistant/shared.php`
- Team invitation email: `resources/views/emails/team-invitation.php`
- Installed-app icons: `public/site.webmanifest`

The older files in `public/assets/brand/` are no longer used by any page and can be deleted later.
