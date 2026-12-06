// The complete native API the PocketDev page may use (API level 1). Each command gets a
// permission `allow-<name>`; permissions/bar.toml groups them. Keep this list short.
const COMMANDS: &[&str] = &[
    "shell_info",
    "server_url",
    "set_server",
    "shell_quit",
    "bar_configure",
    "bar_size",
    "bar_hit_regions",
    "bar_focus",
    "open_external",
    "shortcut_set",
    "autostart_set",
];

fn main() {
    tauri_build::try_build(
        tauri_build::Attributes::new()
            .app_manifest(tauri_build::AppManifest::new().commands(COMMANDS)),
    )
    .expect("tauri build failed");
}
