//! System tray icon and menu.
//!
//! Tray callbacks never touch app state directly: they push a `TrayAction` onto a channel and
//! request a repaint. eframe then runs `App::logic` on the UI thread (even while the window is
//! hidden), which drains the channel. One owner for all state means no cross-thread locking.

use std::sync::Arc;
use std::sync::mpsc::Sender;

use tray_icon::menu::{CheckMenuItem, Menu, MenuEvent, MenuItem, PredefinedMenuItem};
use tray_icon::{MouseButton, MouseButtonState, TrayIcon, TrayIconBuilder, TrayIconEvent};

use crate::icon::{IconState, tray_icon};
use crate::state::Shared;

pub const ID_OPEN: &str = "open";
pub const ID_SYNC: &str = "sync";
pub const ID_PAUSE: &str = "pause";
pub const ID_QUIT: &str = "quit";

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum TrayAction {
    Open,
    SyncNow,
    TogglePause,
    Quit,
}

pub struct Tray {
    pub icon: TrayIcon,
    pub pause_item: CheckMenuItem,
}

/// Build the tray icon. Must run on the thread that pumps native events:
/// the eframe (winit) thread on Windows, the GTK thread on Linux.
pub fn build(paused: bool) -> Result<Tray, String> {
    let open = MenuItem::with_id(ID_OPEN, "Open Tracker", true, None);
    let sync = MenuItem::with_id(ID_SYNC, "Sync Now", true, None);
    let pause_item = CheckMenuItem::with_id(ID_PAUSE, "Pause Tracking", true, paused, None);
    let quit = MenuItem::with_id(ID_QUIT, "Quit", true, None);

    let menu = Menu::new();
    menu.append_items(&[
        &open,
        &sync,
        &pause_item,
        &PredefinedMenuItem::separator(),
        &quit,
    ])
    .map_err(|e| e.to_string())?;

    let icon = TrayIconBuilder::new()
        .with_menu(Box::new(menu))
        .with_menu_on_left_click(false)
        .with_tooltip("Game Tracker")
        .with_icon(tray_icon(if paused { IconState::Paused } else { IconState::Idle }).ok_or("bad icon")?)
        .build()
        .map_err(|e| e.to_string())?;

    Ok(Tray { icon, pause_item })
}

/// Route tray and menu events into `tx`, waking the UI thread for each one.
pub fn install_handlers(tx: Sender<TrayAction>, shared: Arc<Shared>) {
    let menu_tx = tx.clone();
    let menu_shared = Arc::clone(&shared);
    MenuEvent::set_event_handler(Some(Arc::new(move |event: MenuEvent| {
        let action = match event.id.as_ref() {
            ID_OPEN => TrayAction::Open,
            ID_SYNC => TrayAction::SyncNow,
            ID_PAUSE => TrayAction::TogglePause,
            ID_QUIT => TrayAction::Quit,
            _ => return,
        };
        let _ = menu_tx.send(action);
        menu_shared.repaint();
    })));

    TrayIconEvent::set_event_handler(Some(move |event: TrayIconEvent| {
        let open = matches!(
            event,
            TrayIconEvent::Click { button: MouseButton::Left, button_state: MouseButtonState::Up, .. }
                | TrayIconEvent::DoubleClick { button: MouseButton::Left, .. }
        );
        if open {
            let _ = tx.send(TrayAction::Open);
            shared.repaint();
        }
    }));
}

/// Linux: tray-icon needs a running GTK main loop, which must not be the winit thread.
#[cfg(target_os = "linux")]
pub fn spawn_gtk_tray(paused: bool) {
    std::thread::Builder::new()
        .name("gtk-tray".into())
        .spawn(move || {
            if gtk::init().is_err() {
                return;
            }
            // Keep the tray alive for the life of the GTK loop.
            let _tray = build(paused);
            gtk::main();
        })
        .expect("spawn GTK tray thread");
}
