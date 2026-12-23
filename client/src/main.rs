// No console window on Windows, in debug and release builds alike.
#![windows_subsystem = "windows"]

//! game-tracker: a tray app that records how long you play non-Steam PC games
//! and uploads finished sessions to the Laravel playtime tracker.
//!
//! Threads:
//! * main      - eframe/winit event loop: egui window and (Windows) tray icon
//! * tracker   - polls processes, writes sessions to SQLite
//! * tokio x2  - uploads finished sessions, connection tests, sign-in, update check
//! * gtk-tray  - Linux only, hosts the tray icon's GTK main loop

mod app;
mod autostart;
mod config;
mod db;
mod discovery;
mod icon;
mod icon_art;
mod library;
mod sign_in;
mod state;
mod sync;
mod tracker;
mod tray;
mod update;

use std::fs::File;
use std::sync::Arc;

use eframe::egui;

use crate::app::{Channels, TrackerApp};
use crate::config::{AppPaths, load_config, load_games, log_line};
use crate::db::Db;
use crate::state::Shared;
use crate::sync::SyncTrigger;
use crate::tracker::{MIN_SESSION_SECS, Tracker};

fn main() {
    if let Err(e) = run() {
        fatal(&e);
    }
}

fn run() -> Result<(), String> {
    // ring keeps the build free of cmake/NASM on Windows. It lacks post-quantum key exchange,
    // which rustls flags as deprecated; plain TLS 1.2/1.3 to the API is what we need here.
    #[allow(deprecated)]
    let _ = rustls::crypto::ring::default_provider().install_default();

    let paths = AppPaths::resolve().map_err(|e| format!("Cannot create the data folder: {e}"))?;

    // One tracker per user session, otherwise playtime would be counted twice.
    let lock = File::create(&paths.lock).map_err(|e| format!("Cannot create lock file: {e}"))?;
    if lock.try_lock().is_err() {
        return Ok(());
    }

    log_line(&paths, concat!("starting game-tracker ", env!("APP_VERSION")));

    let config = load_config(&paths.config);
    let library = load_games(&paths.games);
    let start_visible = !config.is_configured() || std::env::args().any(|a| a == "--show");

    let db = Arc::new(Db::open(&paths.db).map_err(|e| format!("Cannot open {}: {e}", paths.db.display()))?);
    match db.recover_unfinished(MIN_SESSION_SECS) {
        Ok(0) => {}
        Ok(n) => log_line(&paths, format!("recovered {n} session(s) left open by a crash or power loss")),
        Err(e) => log_line(&paths, format!("crash recovery failed: {e}")),
    }

    let auto_discover = config.auto_discover;
    let shared = Arc::new(Shared::new(config, library.games));
    let ignored = library.ignored;
    shared.update_status(|s| s.queue = db.counts().unwrap_or_default());

    let runtime = tokio::runtime::Builder::new_multi_thread()
        .worker_threads(2)
        .thread_name("sync")
        .enable_all()
        .build()
        .map_err(|e| format!("Cannot start async runtime: {e}"))?;

    // Library artwork: show cached thumbnails immediately, refresh from the server in the background.
    let art_index = library::load_index(&paths);
    shared.put_images(library::load_cached_images(&paths, &art_index));
    shared.set_art_index(art_index);
    let (library_tx, library_rx) = tokio::sync::mpsc::unbounded_channel();
    runtime.spawn(library::run(Arc::clone(&shared), paths.clone(), library_rx));
    let _ = library_tx.send(library::LibraryTrigger::Refresh);

    let (sync_tx, sync_rx) = tokio::sync::mpsc::unbounded_channel();
    runtime.spawn(sync::run(Arc::clone(&shared), Arc::clone(&db), paths.clone(), sync_rx, library_tx.clone()));
    // Upload anything recovered or left over from the last run.
    let _ = sync_tx.send(SyncTrigger::Startup);

    // Ask GitHub once per launch whether a newer version is out.
    runtime.spawn(update::check_on_launch(Arc::clone(&shared), paths.clone()));

    let (tracker_tx, tracker_rx) = std::sync::mpsc::channel();
    let _tracker = Tracker::spawn(Arc::clone(&shared), Arc::clone(&db), paths.clone(), sync_tx.clone(), tracker_rx);

    let (tray_tx, tray_rx) = std::sync::mpsc::channel();

    #[cfg(target_os = "linux")]
    tray::spawn_gtk_tray(shared.is_paused());

    let options = eframe::NativeOptions {
        viewport: egui::ViewportBuilder::default()
            .with_title("Game Tracker")
            .with_inner_size([760.0, 580.0])
            .with_min_inner_size([520.0, 420.0])
            .with_icon(icon::window_icon())
            .with_visible(start_visible),
        ..Default::default()
    };

    let rt_handle = runtime.handle().clone();
    let creator_shared = Arc::clone(&shared);
    let creator_paths = paths.clone();
    let creator_db = Arc::clone(&db);

    eframe::run_native(
        "Game Tracker",
        options,
        Box::new(move |cc| {
            creator_shared.set_egui_ctx(cc.egui_ctx.clone());
            if auto_discover {
                app::spawn_discovery(Arc::clone(&creator_shared));
            }
            tray::install_handlers(tray_tx, Arc::clone(&creator_shared));

            // On Windows the tray must be created on the thread that runs the event loop.
            #[cfg(not(target_os = "linux"))]
            let tray = match tray::build(creator_shared.is_paused()) {
                Ok(t) => Some(t),
                Err(e) => {
                    log_line(&creator_paths, format!("tray icon unavailable: {e}"));
                    None
                }
            };
            #[cfg(target_os = "linux")]
            let tray = None;

            Ok(Box::new(TrackerApp::new(
                cc,
                creator_shared,
                creator_paths,
                rt_handle,
                Channels { tracker_tx, sync_tx, tray_rx, library_tx },
                creator_db,
                tray,
                start_visible,
                ignored,
            )))
        }),
    )
    .map_err(|e| format!("Cannot open the window: {e}"))?;

    // Normally unreachable: Quit calls process::exit after the tracker has flushed.
    drop(runtime);
    Ok(())
}

/// There is no console, so surface startup failures in a native dialog.
fn fatal(message: &str) {
    if let Ok(paths) = AppPaths::resolve() {
        log_line(&paths, format!("fatal: {message}"));
    }
    rfd::MessageDialog::new()
        .set_level(rfd::MessageLevel::Error)
        .set_title("Game Tracker")
        .set_description(message)
        .show();
}
