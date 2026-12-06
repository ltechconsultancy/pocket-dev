# PocketDev Bar

Always-on-top desktop sidebar for Windows. Two parts:

- **`/bar`** (`resources/views/bar.blade.php`, `BarController`, `BarStateService`): the whole UI.
  Rail with all sessions (icon/colour/label derived from the App Tray, status, sub-agents),
  click = all tabs of the session, tab = PocketDev's own session page in an iframe (mobile
  layout), App Tray, todo, Claude usage, notifications from status changes, settings.
  One poll: `GET /api/bar/state`. Works in a normal browser too.
- **`bar-shell/`**: thin Tauri shell, no plugins/updater/HTTP in Rust, fixed native API
  (see `bar-shell/README.md`). `public/js/bar-bridge.js` = `window.pdBar`.

Themes: Classic, Brutalism light/dark (`public/themes/brutalism.css`) and Glass
(`public/themes/glass.css`, variants via `data-glass`: warm, light, ultra, graphite).
`public/js/liquid-glass.js` adds Apple-like lens edges (SVG displacement in
`backdrop-filter`, Chromium/WebView2 only). The main app offers the same themes
(`pd-theme`); the bar has its own choice (`pd-bar-theme`, default "follow").

After login, users return to the page they asked for (`redirect()->guest()`), so the bar
lands back on `/bar`.

New Tailwind classes in `bar.blade.php` are compiled by `npm run build` at container start.
