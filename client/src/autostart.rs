//! "Launch on computer startup" via the auto-launch crate
//! (HKCU\...\Run on Windows, an XDG autostart entry on Linux).

use auto_launch::{AutoLaunch, AutoLaunchBuilder, WindowsEnableMode};

fn handle() -> Result<AutoLaunch, String> {
    let exe = std::env::current_exe().map_err(|e| e.to_string())?;
    let exe = exe.to_str().ok_or("executable path is not valid UTF-8")?;

    AutoLaunchBuilder::new()
        .set_app_name("GameTracker")
        .set_app_path(exe)
        .set_windows_enable_mode(WindowsEnableMode::CurrentUser)
        .build()
        .map_err(|e| e.to_string())
}

pub fn is_enabled() -> bool {
    handle().and_then(|h| h.is_enabled().map_err(|e| e.to_string())).unwrap_or(false)
}

pub fn set_enabled(enabled: bool) -> Result<(), String> {
    let h = handle()?;
    let currently = h.is_enabled().unwrap_or(false);

    match (enabled, currently) {
        (true, false) => h.enable().map_err(|e| e.to_string()),
        (false, true) => h.disable().map_err(|e| e.to_string()),
        _ => Ok(()),
    }
}
