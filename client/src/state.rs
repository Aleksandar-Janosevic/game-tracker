//! State shared between the UI thread, the tracker thread and the sync task.
//!
//! Locking rule: every lock is held only long enough to copy or replace a value.
//! No lock is ever held across an `.await`, a channel send, or a call into another module,
//! so the three threads cannot deadlock on each other.

use std::collections::HashMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Mutex, MutexGuard, OnceLock, RwLock};

use crate::config::{Config, TrackedGame};
use crate::db::{Db, QueueCounts, SessionRow};
use crate::discovery::Discovered;
use crate::library::{ArtEntry, RenameDone};
use crate::sign_in::{SignInState, SignedIn};
use crate::sync::{Refusal, explain_refusal};
use crate::update::Update;
use eframe::egui::ColorImage;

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

/// A session the server refused, why, and what can be done about it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Refused {
    pub row: SessionRow,
    pub refusal: Refusal,
}

#[derive(Debug, Clone, Default)]
pub struct Status {
    pub active: Vec<ActiveSession>,
    pub queue: QueueCounts,
    pub refused: Arc<Vec<Refused>>,
    pub sync: SyncStatus,
    pub connection: ConnectionTest,
    pub discovery: DiscoveryState,
    pub sign_in: SignInState,
}

#[derive(Default)]
pub struct Shared {
    status: Mutex<Status>,
    config: RwLock<Config>,
    games: RwLock<Vec<TrackedGame>>,
    paused: AtomicBool,
    /// Results of the last discovery scan, taken by the UI thread.
    discovered: Mutex<Option<Vec<Discovered>>>,
    /// Server artwork/totals per game identity.
    art_index: RwLock<HashMap<String, ArtEntry>>,
    /// Decoded thumbnails per game identity; `images_gen` bumps on every change.
    images: Mutex<HashMap<String, Arc<ColorImage>>>,
    images_gen: AtomicU64,
    /// Renames confirmed by the server, applied to games.toml by the UI thread.
    renames_done: Mutex<Vec<RenameDone>>,
    library_message: Mutex<Option<String>>,
    /// Newer release found by the launch check, taken by the UI thread.
    update: Mutex<Option<Update>>,
    /// Token from a finished browser sign-in, taken and saved by the UI thread.
    signed_in: Mutex<Option<SignedIn>>,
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

    /// Copy the upload queue and the refused sessions from the database into the status.
    pub fn publish_queue(&self, db: &Db) {
        let queue = db.counts().unwrap_or_default();
        let refused = db
            .rejected()
            .unwrap_or_default()
            .into_iter()
            .map(|(row, answer)| Refused { refusal: explain_refusal(&row, &answer), row })
            .collect();
        self.update_status(|s| {
            s.queue = queue;
            s.refused = Arc::new(refused);
        });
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

    pub fn art_index(&self) -> HashMap<String, ArtEntry> {
        self.art_index.read().unwrap_or_else(|e| e.into_inner()).clone()
    }

    pub fn set_art_index(&self, index: HashMap<String, ArtEntry>) {
        *self.art_index.write().unwrap_or_else(|e| e.into_inner()) = index;
        self.repaint();
    }

    pub fn put_image(&self, identity: String, image: Arc<ColorImage>) {
        self.images.lock().unwrap_or_else(|e| e.into_inner()).insert(identity, image);
        self.images_gen.fetch_add(1, Ordering::SeqCst);
        self.repaint();
    }

    pub fn put_images(&self, images: HashMap<String, Arc<ColorImage>>) {
        self.images.lock().unwrap_or_else(|e| e.into_inner()).extend(images);
        self.images_gen.fetch_add(1, Ordering::SeqCst);
        self.repaint();
    }

    pub fn remove_image(&self, identity: &str) {
        self.images.lock().unwrap_or_else(|e| e.into_inner()).remove(identity);
        self.images_gen.fetch_add(1, Ordering::SeqCst);
    }

    pub fn images_generation(&self) -> u64 {
        self.images_gen.load(Ordering::SeqCst)
    }

    pub fn images(&self) -> HashMap<String, Arc<ColorImage>> {
        self.images.lock().unwrap_or_else(|e| e.into_inner()).clone()
    }

    pub fn push_rename_done(&self, done: RenameDone) {
        self.renames_done.lock().unwrap_or_else(|e| e.into_inner()).push(done);
        self.repaint();
    }

    pub fn take_renames_done(&self) -> Vec<RenameDone> {
        std::mem::take(&mut *self.renames_done.lock().unwrap_or_else(|e| e.into_inner()))
    }

    pub fn set_library_message(&self, msg: String) {
        *self.library_message.lock().unwrap_or_else(|e| e.into_inner()) = Some(msg);
        self.repaint();
    }

    pub fn take_library_message(&self) -> Option<String> {
        self.library_message.lock().unwrap_or_else(|e| e.into_inner()).take()
    }

    pub fn put_update(&self, update: Update) {
        *self.update.lock().unwrap_or_else(|e| e.into_inner()) = Some(update);
        self.repaint();
    }

    pub fn take_update(&self) -> Option<Update> {
        self.update.lock().unwrap_or_else(|e| e.into_inner()).take()
    }

    pub fn set_sign_in(&self, state: SignInState) {
        self.update_status(|s| s.sign_in = state);
    }

    pub fn put_signed_in(&self, signed_in: SignedIn) {
        *self.signed_in.lock().unwrap_or_else(|e| e.into_inner()) = Some(signed_in);
        self.repaint();
    }

    pub fn take_signed_in(&self) -> Option<SignedIn> {
        self.signed_in.lock().unwrap_or_else(|e| e.into_inner()).take()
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
