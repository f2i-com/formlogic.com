fn main() {
    // tauri-build embeds the Windows Common Controls manifest in the app and IPC tests.
    tauri_build::build();
}
