//! State shared between the UI thread, the tracker thread and the sync task.
//!
//! Locking rule: every lock is held only long enough to copy or replace a value.
//! No lock is ever held across an `.await`, a channel send, or a call into another module,
//! so the three threads cannot deadlock on each other.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Mutex, MutexGuard, OnceLock, RwLock};

use crate::config::{Config, TrackedGame};
use crate::db::QueueCounts;
use crate::discovery::Discovered;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ActiveSession {
    pub session_uuid: String,
    pub title: String,
    pub executable: String,
    /// Unix seconds.
    pub started_at: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Default)]
pub enum SyncPhase {
    #[default]
    Idle,
    Syncing,
}

#[derive(Debug, Clone, Default)]
pub struct SyncStatus {
    pub phase: SyncPhase,
    /// Unix seconds of the last attempt / last fully successful run.
    pub last_attempt: Option<i64>,
    pub last_success: Option<i64>,
    /// `Some(true)` = last run succeeded, `Some(false)` = failed, `None` = never ran.
    pub last_ok: Option<bool>,
    pub message: String,
    /// Unix seconds of the next automatic retry, when one is scheduled.
    pub next_retry: Option<i64>,
}

#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub enum ConnectionTest {
    #[default]
    Untested,
    Testing,
    Ok(String),
    Failed(String),
}

#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub enum DiscoveryState {
    #[default]
    NotRun,
    Scanning,
    /// Unix seconds of the finished scan.
    Done(i64),
}

#[derive(Debug, Clone, Default)]
pub struct Status {
    pub active: Vec<ActiveSession>,
    pub queue: QueueCounts,
    pub sync: SyncStatus,
    pub connection: ConnectionTest,
    pub discovery: DiscoveryState,
}

#[derive(Default)]
pub struct Shared {
    status: Mutex<Status>,
    config: RwLock<Config>,
    games: RwLock<Vec<TrackedGame>>,
    paused: AtomicBool,
    /// Results of the last discovery scan, taken by the UI thread.
    discovered: Mutex<Option<Vec<Discovered>>>,
    egui_ctx: OnceLock<eframe::egui::Context>,
}

impl Shared {
    pub fn new(config: Config, games: Vec<TrackedGame>) -> Self {
        Self {
            config: RwLock::new(config),
            games: RwLock::new(games),
            ..Default::default()
        }
    }

    fn status_lock(&self) -> MutexGuard<'_, Status> {
        self.status.lock().unwrap_or_else(|e| e.into_inner())
    }

    /// Copy of the current status for rendering.
    pub fn status(&self) -> Status {
        self.status_lock().clone()
    }

    /// Mutate the status, then wake the UI (even if the window is hidden).
    pub fn update_status(&self, f: impl FnOnce(&mut Status)) {
        f(&mut self.status_lock());
        self.repaint();
    }

    pub fn config(&self) -> Config {
        self.config.read().unwrap_or_else(|e| e.into_inner()).clone()
    }

    pub fn set_config(&self, config: Config) {
        *self.config.write().unwrap_or_else(|e| e.into_inner()) = config;
    }

    pub fn games(&self) -> Vec<TrackedGame> {
        self.games.read().unwrap_or_else(|e| e.into_inner()).clone()
    }

    pub fn set_games(&self, games: Vec<TrackedGame>) {
        *self.games.write().unwrap_or_else(|e| e.into_inner()) = games;
    }

    pub fn put_discovered(&self, found: Vec<Discovered>) {
        *self.discovered.lock().unwrap_or_else(|e| e.into_inner()) = Some(found);
    }

    pub fn take_discovered(&self) -> Option<Vec<Discovered>> {
        self.discovered.lock().unwrap_or_else(|e| e.into_inner()).take()
    }

    pub fn is_paused(&self) -> bool {
        self.paused.load(Ordering::SeqCst)
    }

    pub fn set_paused(&self, paused: bool) {
        self.paused.store(paused, Ordering::SeqCst);
        self.repaint();
    }

    pub fn set_egui_ctx(&self, ctx: eframe::egui::Context) {
        let _ = self.egui_ctx.set(ctx);
    }

    /// Ask eframe for another frame. When the window is hidden this still runs `App::logic`.
    pub fn repaint(&self) {
        if let Some(ctx) = self.egui_ctx.get() {
            ctx.request_repaint();
        }
    }
}

pub fn now_unix() -> i64 {
    chrono::Utc::now().timestamp()
}
