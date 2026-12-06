# PocketDev Bar: one shell, everything server-side

A thin Windows app (Tauri 2, ~4 MB) you install once. It has no interface of its own: it
opens `{server}/bar` from PocketDev in a frameless, transparent, always-on-top window.
Everything you see and everything the bar does lives in PocketDev (`www/resources/views/bar.blade.php`,
`App\Services\BarStateService`, `public/js/bar-bridge.js`).

## Built to never need an update
| Changes without a new exe | Where |
|---|---|
| UI, sessions, tabs, chat, notifications, themes (Classic / Brutalism / Glass + liquid glass) | `/bar` page |
| Left/right, width, reserve screen space | page calls `pdBar.configure()` |
| Hotkey, autostart, Windows notifications | page calls `pdBar.shortcut()` / `autostart()` / web Notification |
| Click-through outside panels | `data-bar-hit` in the HTML |

A new exe is only needed for a new *native* function (API level in `main.rs`). The page
reads `shell_info().api` and can tell the user.

## Native API (fixed, API 1)
`shell_info`, `shell_quit`, `bar_configure`, `bar_size`, `bar_hit_regions`, `bar_focus`,
`open_external`, `shortcut_set`, `autostart_set` (+ `server_url`, `set_server` for the loader).

## Security / CVEs
- **No Tauri plugins, no updater, no HTTP/TLS code in Rust.** Dependencies: `tauri`, `serde`,
  `serde_json`, `raw-window-handle`, `windows-sys`. Hotkey, autostart, links, single instance
  and AppBar are direct Win32 calls.
- **All networking is WebView2**, the Evergreen runtime that Windows updates itself.
  Web-engine security fixes therefore arrive without touching this exe.
- **Only the server from `bar.json`** gets the native functions (capability added at start).
  `https://` only; plain `http://` only for `localhost` and Tailscale addresses (100.64.0.0/10).
- `open_external` only opens http(s) and mailto. No file, process or shell access for the page.
- CI runs `cargo audit --deny warnings` on every change and weekly on the locked dependencies.
  "Never update" means: as long as that audit stays green there is no reason to rebuild.
  If an advisory ever hits tauri/wry, rebuild once with the fixed version (same code).

## Tailscale
PocketDev runs behind Tailscale. Put the MagicDNS HTTPS name in `bar.json`, e.g.
`{ "server": "https://control-vps.tailXXXX.ts.net" }`. With Tailscale off the loader says so
and retries every 15 s. The shell itself opens no ports and makes no connections.

## Configure
`bar.json` next to the exe or in `%APPDATA%\nl.ltechconsultancy.pocketdev-bar\`. Without it
the loader shows a field and saves the URL itself. First start: log in once in the bar
(WebView2 keeps the session cookie; login returns to `/bar`).

## Build
GitHub Actions workflow `bar-shell` (windows-latest): audit, build, installer as artifact
(+ the generated `Cargo.lock`; commit it to pin the exact versions). Locally on Windows:
Rust + MSVC Build Tools, `cargo install tauri-cli --version "^2"`, `cd src-tauri && cargo tauri dev`.
