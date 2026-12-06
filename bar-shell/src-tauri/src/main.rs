// PocketDev Bar: one thin Windows shell that never needs an update.
//
// The exe has NO interface and no logic of its own. It opens `{server}/bar` from bar.json
// in a frameless, transparent, always-on-top window and offers that page a FIXED set of
// native functions (API level 1, see COMMANDS in build.rs):
//
//   shell_info, shell_quit, bar_configure, bar_size, bar_hit_regions, bar_focus,
//   open_external, shortcut_set, autostart_set   (+ server_url / set_server for the loader)
//
// Layout, themes, notifications, hotkey, autostart: all decided by the server page.
//
// Security / CVE surface, on purpose:
// - No Tauri plugins, no updater, no HTTP or TLS code in Rust. All networking is done by
//   WebView2, which Windows keeps up to date (Evergreen runtime).
// - Only the server origin from bar.json gets access to the commands (capability added
//   at runtime). https only; plain http only for localhost and Tailscale 100.64.0.0/10.
// - open_external accepts http(s) and mailto only. No file system or process access.
// - Native features are direct Win32 calls (windows-sys), no extra crates.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

use std::path::PathBuf;
use std::sync::{Mutex, OnceLock};
use std::time::Duration;

use serde::{Deserialize, Serialize};
use tauri::ipc::CapabilityBuilder;
use tauri::{
    AppHandle, Emitter, Manager, PhysicalPosition, PhysicalSize, RunEvent, State, Url,
    WebviewUrl, WebviewWindow, WebviewWindowBuilder,
};

/// Raise only when a new native function is added (the page reads it via shell_info).
const API_LEVEL: u32 = 1;
const DEFAULT_SERVER: &str = "http://localhost:8080";

static APP: OnceLock<AppHandle> = OnceLock::new();

// ------------------------------------------------------------------ state

/// Layout as given by the page (bar_configure). CSS pixels.
#[derive(Deserialize, Serialize, Clone)]
#[serde(default)]
struct Layout {
    edge: String,
    width: f64,
    height_pct: f64,
    margin: f64,
    reserve: bool,
}

impl Default for Layout {
    fn default() -> Self {
        Self { edge: "left".into(), width: 56.0, height_pct: 92.0, margin: 8.0, reserve: false }
    }
}

#[derive(Deserialize, Clone, Copy)]
struct Rect {
    x: f64,
    y: f64,
    w: f64,
    h: f64,
}

struct Shared {
    server: String,
    layout: Mutex<Layout>,
    regions: Mutex<Vec<Rect>>,
}

#[derive(Deserialize, Serialize, Default)]
struct BootConfig {
    server: String,
}

// ------------------------------------------------------------------ config

fn config_paths(app: &AppHandle) -> Vec<PathBuf> {
    let mut v = Vec::new();
    if let Some(dir) = std::env::current_exe().ok().and_then(|p| p.parent().map(|d| d.to_path_buf())) {
        v.push(dir.join("bar.json"));
    }
    if let Ok(dir) = app.path().app_config_dir() {
        v.push(dir.join("bar.json"));
    }
    v
}

fn load_server(app: &AppHandle) -> String {
    config_paths(app)
        .iter()
        .filter_map(|p| std::fs::read_to_string(p).ok())
        .filter_map(|s| serde_json::from_str::<BootConfig>(&s).ok())
        .map(|c| c.server)
        .find(|s| !s.trim().is_empty())
        .unwrap_or_else(|| DEFAULT_SERVER.into())
}

/// https always; http only for localhost and Tailscale addresses (100.64.0.0/10,
/// traffic there is already encrypted by WireGuard).
fn validate_server(raw: &str) -> Result<Url, String> {
    let u = Url::parse(raw.trim()).map_err(|e| format!("ongeldige url: {e}"))?;
    let host = u.host_str().unwrap_or_default().to_string();
    let tailnet = host
        .parse::<std::net::Ipv4Addr>()
        .map(|ip| ip.octets()[0] == 100 && (64..=127).contains(&ip.octets()[1]))
        .unwrap_or(false);
    let local = host == "localhost" || host == "127.0.0.1";
    match u.scheme() {
        "https" => Ok(u),
        "http" if local || tailnet => Ok(u),
        _ => Err("gebruik https (http alleen voor localhost of een Tailscale 100.x-adres)".into()),
    }
}

fn origin_pattern(u: &Url) -> String {
    let host = u.host_str().unwrap_or_default();
    match u.port() {
        Some(p) => format!("{}://{}:{}/*", u.scheme(), host, p),
        None => format!("{}://{}/*", u.scheme(), host),
    }
}

// ------------------------------------------------------------------ placement

fn place_floating(win: &WebviewWindow, l: &Layout, width: f64) -> tauri::Result<()> {
    let Some(mon) = win.current_monitor()?.or(win.primary_monitor()?) else {
        return Ok(());
    };
    let scale = mon.scale_factor();
    let (mx, my) = (mon.position().x, mon.position().y);
    let (mw, mh) = (mon.size().width as i32, mon.size().height as i32);
    let w = (width * scale).round() as i32;
    let h = (mh as f64 * l.height_pct.clamp(20.0, 100.0) / 100.0).round() as i32;
    let m = (l.margin * scale).round() as i32;
    let x = if l.edge == "right" { mx + mw - w - m } else { mx + m };
    let y = my + (mh - h) / 2;
    win.set_size(PhysicalSize::new(w.max(1) as u32, h.max(1) as u32))?;
    win.set_position(PhysicalPosition::new(x, y))?;
    Ok(())
}

/// AppBar mode: the reserved strip stays at the collapsed width; wider panels overlap.
fn resize_reserved(win: &WebviewWindow, l: &Layout, width: f64) -> tauri::Result<()> {
    let pos = win.outer_position()?;
    let size = win.outer_size()?;
    let scale = win.scale_factor()?;
    let new_w = (width * scale).round() as i32;
    let x = if l.edge == "right" { pos.x + size.width as i32 - new_w } else { pos.x };
    win.set_size(PhysicalSize::new(new_w.max(1) as u32, size.height))?;
    win.set_position(PhysicalPosition::new(x, pos.y))?;
    Ok(())
}

// ------------------------------------------------------------------ commands

#[derive(Serialize)]
struct ShellInfo {
    version: &'static str,
    api: u32,
    os: &'static str,
    server: String,
    autostart: bool,
}

#[tauri::command]
fn shell_info(st: State<Shared>) -> ShellInfo {
    ShellInfo {
        version: env!("CARGO_PKG_VERSION"),
        api: API_LEVEL,
        os: std::env::consts::OS,
        server: st.server.clone(),
        autostart: win::autostart_enabled(),
    }
}

#[tauri::command]
fn server_url(st: State<Shared>) -> String {
    st.server.clone()
}

/// Loader page: save a new server and restart (the capability depends on the origin).
#[tauri::command]
fn set_server(app: AppHandle, url: String) -> Result<(), String> {
    let u = validate_server(&url)?;
    let dir = app.path().app_config_dir().map_err(|e| e.to_string())?;
    std::fs::create_dir_all(&dir).map_err(|e| e.to_string())?;
    let cfg = BootConfig { server: u.as_str().trim_end_matches('/').to_string() };
    std::fs::write(dir.join("bar.json"), serde_json::to_string_pretty(&cfg).unwrap_or_default())
        .map_err(|e| e.to_string())?;
    app.restart();
}

#[tauri::command]
fn shell_quit(app: AppHandle) {
    app.exit(0);
}

#[tauri::command]
fn bar_configure(window: WebviewWindow, st: State<Shared>, layout: Layout) -> Result<(), String> {
    let l = Layout { width: layout.width.clamp(20.0, 1600.0), ..layout };
    *st.layout.lock().unwrap() = l.clone();
    if cfg!(windows) && l.reserve {
        win::appbar_register(&window, &l)
    } else {
        win::appbar_remove();
        place_floating(&window, &l, l.width).map_err(|e| e.to_string())
    }
}

#[tauri::command]
fn bar_size(window: WebviewWindow, st: State<Shared>, width: f64) -> Result<(), String> {
    let width = width.clamp(20.0, 1600.0);
    let l = st.layout.lock().unwrap().clone();
    if cfg!(windows) && l.reserve {
        resize_reserved(&window, &l, width).map_err(|e| e.to_string())
    } else {
        place_floating(&window, &l, width).map_err(|e| e.to_string())
    }
}

/// Clickable parts of the window (CSS px). Everything else clicks through.
#[tauri::command]
fn bar_hit_regions(st: State<Shared>, rects: Vec<Rect>) {
    *st.regions.lock().unwrap() = rects.into_iter().take(64).collect();
}

#[tauri::command]
fn bar_focus(window: WebviewWindow) -> Result<(), String> {
    window.set_focus().map_err(|e| e.to_string())
}

/// Open a link in the default browser / mail program, never inside the bar.
#[tauri::command]
fn open_external(url: String) -> Result<(), String> {
    let u = Url::parse(&url).map_err(|e| e.to_string())?;
    if !matches!(u.scheme(), "https" | "http" | "mailto") {
        return Err("alleen http(s) en mailto".into());
    }
    win::open_url(u.as_str())
}

/// Global hotkey, e.g. "Ctrl+Shift+Space". null/empty = off. Pressing it focuses the
/// bar and sends the page the event "bar://shortcut".
#[tauri::command]
fn shortcut_set(accelerator: Option<String>) -> Result<(), String> {
    win::hotkey_set(accelerator.as_deref().map(str::trim).filter(|s| !s.is_empty()))
}

#[tauri::command]
fn autostart_set(enabled: bool) -> Result<(), String> {
    win::autostart_set(enabled)
}

// ------------------------------------------------------------------ click-through

fn spawn_hit_test(app: AppHandle) {
    std::thread::spawn(move || {
        let mut ignoring = false;
        loop {
            std::thread::sleep(Duration::from_millis(40));
            let Some(w) = app.get_webview_window("bar") else { continue };
            let regions = app.state::<Shared>().regions.lock().unwrap().clone();
            let want = if regions.is_empty() {
                false
            } else {
                match (w.cursor_position(), w.outer_position(), w.scale_factor()) {
                    (Ok(c), Ok(p), Ok(s)) => {
                        let x = (c.x - p.x as f64) / s;
                        let y = (c.y - p.y as f64) / s;
                        !regions.iter().any(|r| x >= r.x && x <= r.x + r.w && y >= r.y && y <= r.y + r.h)
                    }
                    _ => false,
                }
            };
            if want != ignoring && w.set_ignore_cursor_events(want).is_ok() {
                ignoring = want;
            }
        }
    });
}

fn on_hotkey() {
    if let Some(app) = APP.get() {
        if let Some(w) = app.get_webview_window("bar") {
            let _ = w.set_focus();
            let _ = w.emit("bar://shortcut", ());
        }
    }
}

// ------------------------------------------------------------------ main

fn main() {
    if !win::single_instance() {
        return; // already running
    }

    let app = tauri::Builder::default()
        .invoke_handler(tauri::generate_handler![
            shell_info,
            server_url,
            set_server,
            shell_quit,
            bar_configure,
            bar_size,
            bar_hit_regions,
            bar_focus,
            open_external,
            shortcut_set,
            autostart_set
        ])
        .setup(|app| {
            let handle = app.handle().clone();
            let _ = APP.set(handle.clone());
            let server = load_server(&handle);
            app.manage(Shared {
                server: server.clone(),
                layout: Mutex::new(Layout::default()),
                regions: Mutex::new(Vec::new()),
            });

            // Only YOUR PocketDev origin gets the native functions.
            if let Ok(u) = validate_server(&server) {
                app.add_capability(
                    CapabilityBuilder::new("pocketdev-remote")
                        .remote(origin_pattern(&u))
                        .window("bar")
                        .permission("bar-bridge")
                        .permission("core:event:allow-listen")
                        .permission("core:event:allow-unlisten"),
                )?;
            }

            // Start on the built-in loader; it goes on to {server}/bar when reachable.
            let w = WebviewWindowBuilder::new(app, "bar", WebviewUrl::App("index.html".into()))
                .title("PocketDev Bar")
                .decorations(false)
                .transparent(true)
                .shadow(false)
                .resizable(false)
                .always_on_top(true)
                .skip_taskbar(true)
                .focused(false)
                .visible(false)
                .build()?;
            place_floating(&w, &Layout::default(), Layout::default().width)?;
            w.show()?;

            win::hotkey_thread_start(on_hotkey);
            spawn_hit_test(handle);
            Ok(())
        })
        .build(tauri::generate_context!())
        .expect("kon PocketDev Bar niet starten");

    app.run(|_app, event| {
        if let RunEvent::Exit = event {
            win::appbar_remove(); // otherwise reserved screen space stays
        }
    });
}

// ------------------------------------------------------------------ Win32

#[cfg(windows)]
mod win {
    use super::Layout;
    use raw_window_handle::{HasWindowHandle, RawWindowHandle};
    use std::mem::{size_of, zeroed};
    use std::ptr::{null, null_mut};
    use std::sync::atomic::{AtomicIsize, AtomicU32, Ordering};
    use std::sync::{mpsc, Mutex};
    use windows_sys::Win32::Foundation::{GetLastError, ERROR_ALREADY_EXISTS, ERROR_SUCCESS, HWND};
    use windows_sys::Win32::Graphics::Gdi::{GetMonitorInfoW, MonitorFromWindow, MONITORINFO, MONITOR_DEFAULTTOPRIMARY};
    use windows_sys::Win32::System::Registry::{
        RegDeleteKeyValueW, RegGetValueW, RegSetKeyValueW, HKEY_CURRENT_USER, REG_SZ, RRF_RT_REG_SZ,
    };
    use windows_sys::Win32::System::Threading::{CreateMutexW, GetCurrentThreadId};
    use windows_sys::Win32::UI::HiDpi::GetDpiForWindow;
    use windows_sys::Win32::UI::Input::KeyboardAndMouse::{
        RegisterHotKey, UnregisterHotKey, MOD_ALT, MOD_CONTROL, MOD_NOREPEAT, MOD_SHIFT, MOD_WIN,
    };
    use windows_sys::Win32::UI::Shell::{
        SHAppBarMessage, ShellExecuteW, ABE_LEFT, ABE_RIGHT, ABM_NEW, ABM_QUERYPOS, ABM_REMOVE, ABM_SETPOS, APPBARDATA,
    };
    use windows_sys::Win32::UI::WindowsAndMessaging::{
        GetMessageW, PeekMessageW, PostThreadMessageW, SetWindowPos, HWND_TOPMOST, MSG, PM_NOREMOVE,
        SWP_NOACTIVATE, SW_SHOWNORMAL, WM_HOTKEY, WM_USER,
    };

    fn w(s: &str) -> Vec<u16> {
        s.encode_utf16().chain(std::iter::once(0)).collect()
    }

    // ---------- single instance
    pub fn single_instance() -> bool {
        let name = w("Local\\PocketDevBar.SingleInstance");
        unsafe {
            CreateMutexW(null(), 0, name.as_ptr()); // handle kept for the process lifetime
            GetLastError() != ERROR_ALREADY_EXISTS
        }
    }

    // ---------- open link
    pub fn open_url(url: &str) -> Result<(), String> {
        let (op, file) = (w("open"), w(url));
        let r = unsafe { ShellExecuteW(null_mut(), op.as_ptr(), file.as_ptr(), null(), null(), SW_SHOWNORMAL) };
        if r as isize > 32 { Ok(()) } else { Err("kon de link niet openen".into()) }
    }

    // ---------- autostart (HKCU\...\Run, no admin rights needed)
    const RUN: &str = "Software\\Microsoft\\Windows\\CurrentVersion\\Run";
    const VALUE: &str = "PocketDev Bar";

    pub fn autostart_enabled() -> bool {
        let (key, val) = (w(RUN), w(VALUE));
        let mut size: u32 = 0;
        unsafe {
            RegGetValueW(HKEY_CURRENT_USER, key.as_ptr(), val.as_ptr(), RRF_RT_REG_SZ, null_mut(), null_mut(), &mut size)
                == ERROR_SUCCESS
        }
    }

    pub fn autostart_set(enabled: bool) -> Result<(), String> {
        let (key, val) = (w(RUN), w(VALUE));
        let r = unsafe {
            if enabled {
                let exe = std::env::current_exe().map_err(|e| e.to_string())?;
                let data = w(&format!("\"{}\"", exe.display()));
                RegSetKeyValueW(HKEY_CURRENT_USER, key.as_ptr(), val.as_ptr(), REG_SZ, data.as_ptr().cast(), (data.len() * 2) as u32)
            } else {
                let r = RegDeleteKeyValueW(HKEY_CURRENT_USER, key.as_ptr(), val.as_ptr());
                if r == 2 { ERROR_SUCCESS } else { r } // ERROR_FILE_NOT_FOUND = already off
            }
        };
        if r == ERROR_SUCCESS { Ok(()) } else { Err(format!("register: fout {r}")) }
    }

    // ---------- global hotkey: own thread with a message queue (RegisterHotKey(NULL, ...))
    static HOTKEY_THREAD: AtomicU32 = AtomicU32::new(0);
    static REPLY: Mutex<Option<mpsc::Sender<bool>>> = Mutex::new(None);
    const WM_SET_HOTKEY: u32 = WM_USER + 1;
    const HOTKEY_ID: i32 = 1;

    pub fn hotkey_thread_start(on_press: fn()) {
        std::thread::spawn(move || unsafe {
            let mut msg: MSG = zeroed();
            PeekMessageW(&mut msg, null_mut(), 0, 0, PM_NOREMOVE); // create the queue first
            HOTKEY_THREAD.store(GetCurrentThreadId(), Ordering::SeqCst);
            while GetMessageW(&mut msg, null_mut(), 0, 0) > 0 {
                match msg.message {
                    WM_HOTKEY => on_press(),
                    WM_SET_HOTKEY => {
                        UnregisterHotKey(null_mut(), HOTKEY_ID);
                        let (mods, vk) = (msg.wParam as u32, msg.lParam as u32);
                        let ok = vk == 0 || RegisterHotKey(null_mut(), HOTKEY_ID, mods | MOD_NOREPEAT, vk) != 0;
                        if let Some(tx) = REPLY.lock().unwrap().take() {
                            let _ = tx.send(ok);
                        }
                    }
                    _ => {}
                }
            }
        });
    }

    fn parse_accelerator(s: &str) -> Result<(u32, u32), String> {
        let (mut mods, mut vk) = (0u32, 0u32);
        for part in s.split('+').map(|p| p.trim().to_ascii_lowercase()) {
            match part.as_str() {
                "ctrl" | "control" => mods |= MOD_CONTROL,
                "alt" => mods |= MOD_ALT,
                "shift" => mods |= MOD_SHIFT,
                "win" | "super" | "meta" => mods |= MOD_WIN,
                "space" => vk = 0x20,
                "enter" | "return" => vk = 0x0D,
                "tab" => vk = 0x09,
                "esc" | "escape" => vk = 0x1B,
                "up" => vk = 0x26,
                "down" => vk = 0x28,
                "left" => vk = 0x25,
                "right" => vk = 0x27,
                k if k.len() == 1 && k.chars().all(|c| c.is_ascii_alphanumeric()) => {
                    vk = k.to_ascii_uppercase().as_bytes()[0] as u32
                }
                k if k.starts_with('f') && k[1..].parse::<u32>().map(|n| (1..=24).contains(&n)).unwrap_or(false) => {
                    vk = 0x70 + k[1..].parse::<u32>().unwrap() - 1
                }
                other => return Err(format!("onbekende toets: {other}")),
            }
        }
        if vk == 0 || mods == 0 {
            return Err("gebruik minstens één modifier plus een toets, bv. Ctrl+Shift+Space".into());
        }
        Ok((mods, vk))
    }

    pub fn hotkey_set(acc: Option<&str>) -> Result<(), String> {
        let (mods, vk) = match acc {
            Some(a) => parse_accelerator(a)?,
            None => (0, 0),
        };
        let tid = HOTKEY_THREAD.load(Ordering::SeqCst);
        if tid == 0 {
            return Err("sneltoets nog niet klaar".into());
        }
        let (tx, rx) = mpsc::channel();
        *REPLY.lock().unwrap() = Some(tx);
        unsafe { PostThreadMessageW(tid, WM_SET_HOTKEY, mods as usize, vk as isize) };
        match rx.recv_timeout(std::time::Duration::from_secs(2)) {
            Ok(true) => Ok(()),
            Ok(false) => Err("sneltoets is al in gebruik door een ander programma".into()),
            Err(_) => Err("sneltoets: geen antwoord".into()),
        }
    }

    // ---------- AppBar: reserve screen space like the taskbar
    static BAR: AtomicIsize = AtomicIsize::new(0);

    fn hwnd_of(win: &impl HasWindowHandle) -> Result<HWND, String> {
        match win.window_handle().map_err(|e| e.to_string())?.as_raw() {
            RawWindowHandle::Win32(h) => Ok(h.hwnd.get() as HWND),
            _ => Err("geen Win32-venster".into()),
        }
    }

    fn data(hwnd: HWND) -> APPBARDATA {
        let mut d: APPBARDATA = unsafe { zeroed() };
        d.cbSize = size_of::<APPBARDATA>() as u32;
        d.hWnd = hwnd;
        d
    }

    pub fn appbar_register(win: &impl HasWindowHandle, l: &Layout) -> Result<(), String> {
        let hwnd = hwnd_of(win)?;
        unsafe {
            if BAR.load(Ordering::SeqCst) == 0 {
                let mut d = data(hwnd);
                d.uCallbackMessage = WM_USER + 0x42;
                SHAppBarMessage(ABM_NEW, &mut d);
                BAR.store(hwnd as isize, Ordering::SeqCst);
            }
            let mut mi: MONITORINFO = zeroed();
            mi.cbSize = size_of::<MONITORINFO>() as u32;
            GetMonitorInfoW(MonitorFromWindow(hwnd, MONITOR_DEFAULTTOPRIMARY), &mut mi);
            let m = mi.rcMonitor;
            let dpi = GetDpiForWindow(hwnd).max(96) as f64;
            let t = (l.width * dpi / 96.0).round() as i32;
            let right = l.edge == "right";

            let mut d = data(hwnd);
            d.uEdge = if right { ABE_RIGHT } else { ABE_LEFT };
            d.rc = m;
            if right { d.rc.left = m.right - t } else { d.rc.right = m.left + t }
            SHAppBarMessage(ABM_QUERYPOS, &mut d);
            if right { d.rc.left = d.rc.right - t } else { d.rc.right = d.rc.left + t }
            SHAppBarMessage(ABM_SETPOS, &mut d);
            let r = d.rc;
            SetWindowPos(hwnd, HWND_TOPMOST, r.left, r.top, r.right - r.left, r.bottom - r.top, SWP_NOACTIVATE);
        }
        Ok(())
    }

    pub fn appbar_remove() {
        let h = BAR.swap(0, Ordering::SeqCst);
        if h != 0 {
            let mut d = data(h as HWND);
            unsafe { SHAppBarMessage(ABM_REMOVE, &mut d) };
        }
    }
}

/// Non-Windows builds (development only): the native extras are unavailable.
#[cfg(not(windows))]
mod win {
    use super::Layout;
    pub fn single_instance() -> bool { true }
    pub fn open_url(_: &str) -> Result<(), String> { Err("alleen op Windows".into()) }
    pub fn autostart_enabled() -> bool { false }
    pub fn autostart_set(_: bool) -> Result<(), String> { Err("alleen op Windows".into()) }
    pub fn hotkey_thread_start(_: fn()) {}
    pub fn hotkey_set(_: Option<&str>) -> Result<(), String> { Err("alleen op Windows".into()) }
    pub fn appbar_register(_: &impl raw_window_handle::HasWindowHandle, _: &Layout) -> Result<(), String> { Err("alleen op Windows".into()) }
    pub fn appbar_remove() {}
}
