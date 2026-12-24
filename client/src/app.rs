//! The egui window: Library, Status and Settings tabs, styled like the web app
//! (zinc-950 page, zinc-900 cards, emerald accent, Inter).
//!
//! Closing the window (X) only hides it; the tracker keeps running in the tray.
//! Only Tray -> Quit ends the process.

use std::collections::HashMap;
use std::sync::Arc;
use std::sync::mpsc::{Receiver, Sender};
use std::time::{Duration, Instant};

use eframe::egui::{
    self, Align, Color32, CornerRadius, FontFamily, FontId, Layout, Rect, RichText, Sense, Stroke, TextEdit, TextureHandle,
    TextureOptions, ViewportCommand, pos2, vec2,
};
use tokio::runtime::Handle;
use tokio::sync::mpsc::UnboundedSender;

use crate::autostart;
use crate::db::{Db, LocalTotal, QueueCounts};
use crate::library::{self, LibraryTrigger};
use crate::config::{
    AppPaths, Config, GameLibrary, MAX_POLL_SECS, MIN_POLL_SECS, TrackedGame, executable_key, log_line, save_config,
    save_games,
};
use crate::discovery::{self, Discovered};
use crate::icon::IconState;
use crate::sign_in::{Attempt, SignInState};
use crate::state::{ConnectionTest, DiscoveryState, Shared, SyncPhase, now_unix};
use crate::sync::{self, SyncTrigger};
use crate::tracker::{TrackerCmd, running_process_names};
use crate::tray::TrayAction;
use crate::update::Update;

const ZINC_950: Color32 = Color32::from_rgb(9, 9, 11);
const ZINC_900: Color32 = Color32::from_rgb(24, 24, 27);
const ZINC_800: Color32 = Color32::from_rgb(39, 39, 42);
const ZINC_700: Color32 = Color32::from_rgb(63, 63, 70);
const ZINC_500: Color32 = Color32::from_rgb(113, 113, 122);
const ZINC_400: Color32 = Color32::from_rgb(161, 161, 170);
/// Body text (the web theme's base-content).
const ZINC_200: Color32 = Color32::from_rgb(228, 228, 231);
const ZINC_100: Color32 = Color32::from_rgb(244, 244, 245);
/// Accent (Tailwind emerald-500), shared with the web dashboard.
const EMERALD: Color32 = Color32::from_rgb(16, 185, 129);
/// Hover and light accent text (emerald-400).
const EMERALD_LIGHT: Color32 = Color32::from_rgb(52, 211, 153);
const RED: Color32 = Color32::from_rgb(239, 68, 68);

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Tab {
    Games,
    Status,
    Settings,
}

pub struct Channels {
    pub tracker_tx: Sender<TrackerCmd>,
    pub sync_tx: UnboundedSender<SyncTrigger>,
    pub tray_rx: Receiver<TrayAction>,
    pub library_tx: UnboundedSender<LibraryTrigger>,
}

/// Library cover cards: at least this wide; the grid stretches them to fill the row.
const CARD_MIN_W: f32 = 112.0;
const CARD_MAX_W: f32 = 150.0;
const CARD_GAP: f32 = 12.0;
/// Space under the 2:3 cover for the title and playtime.
const CARD_TEXT_H: f32 = 42.0;

/// The "edit game" dialog opened by clicking a library card.
struct EditGame {
    identity: String,
    title: String,
    executable: String,
    install_dir: Option<String>,
    delete_cloud: bool,
    confirm_remove: bool,
}

pub struct TrackerApp {
    shared: Arc<Shared>,
    paths: AppPaths,
    rt: Handle,
    ch: Channels,
    db: Arc<Db>,
    /// Windows/macOS: the tray lives on this (event loop) thread. Linux: on the GTK thread.
    tray: Option<crate::tray::Tray>,
    tray_visual: Option<(IconState, String)>,
    tab: Tab,
    visible: bool,

    games_draft: Vec<TrackedGame>,
    /// Identities of discovered games the user removed; discovery will not re-add them.
    ignored: Vec<String>,
    /// Last scan results that are not tracked yet.
    discovered: Vec<Discovered>,
    new_game: TrackedGame,
    processes: Vec<String>,
    games_msg: Option<(bool, String)>,
    show_add: bool,
    editing: Option<EditGame>,
    /// Newer release to announce; shown as a dialog until dismissed.
    update: Option<Update>,
    /// Library thumbnails, uploaded to the GPU once per image generation.
    textures: HashMap<String, TextureHandle>,
    textures_gen: u64,
    /// Playtime recorded on this PC, by lower-case title.
    local_totals: HashMap<String, LocalTotal>,
    local_totals_at: Option<Instant>,
    /// The queue when they were read: any start, finish or upload means reading them again.
    local_totals_queue: QueueCounts,

    settings: Config,
    sign_in_task: Option<tokio::task::AbortHandle>,
    settings_msg: Option<(bool, String)>,
}

impl TrackerApp {
    #[allow(clippy::too_many_arguments)]
    pub fn new(
        cc: &eframe::CreationContext<'_>,
        shared: Arc<Shared>,
        paths: AppPaths,
        rt: Handle,
        ch: Channels,
        db: Arc<Db>,
        tray: Option<crate::tray::Tray>,
        start_visible: bool,
        ignored: Vec<String>,
    ) -> Self {
        apply_theme(&cc.egui_ctx);

        let mut settings = shared.config();
        settings.launch_on_startup = autostart::is_enabled();
        let first_run = !settings.is_configured();

        Self {
            games_draft: shared.games(),
            ignored,
            discovered: Vec::new(),
            shared,
            paths,
            rt,
            ch,
            db,
            tray,
            tray_visual: None,
            tab: if first_run { Tab::Settings } else { Tab::Games },
            visible: start_visible,
            new_game: TrackedGame::default(),
            processes: Vec::new(),
            games_msg: None,
            show_add: false,
            editing: None,
            update: None,
            textures: HashMap::new(),
            textures_gen: u64::MAX,
            local_totals: HashMap::new(),
            local_totals_at: None,
            local_totals_queue: QueueCounts::default(),
            settings,
            sign_in_task: None,
            settings_msg: None,
        }
    }

    fn show_window(&mut self, ctx: &egui::Context) {
        self.visible = true;
        ctx.send_viewport_cmd(ViewportCommand::Visible(true));
        ctx.send_viewport_cmd(ViewportCommand::Minimized(false));
        ctx.send_viewport_cmd(ViewportCommand::Focus);
    }

    fn set_paused(&mut self, paused: bool) {
        // Optimistic: reflect it now; the tracker confirms by setting the same flag.
        self.shared.set_paused(paused);
        let _ = self.ch.tracker_tx.send(TrackerCmd::SetPaused(paused));
        if let Some(tray) = &self.tray {
            tray.pause_item.set_checked(paused);
        }
    }

    fn quit(&mut self) -> ! {
        log_line(&self.paths, "quit requested from tray");
        let (ack_tx, ack_rx) = std::sync::mpsc::channel();
        if self.ch.tracker_tx.send(TrackerCmd::Shutdown(ack_tx)).is_ok() {
            // Active sessions are finished and written; they upload on next start.
            let _ = ack_rx.recv_timeout(Duration::from_secs(5));
        }
        // Dropping the tray removes the icon instead of leaving a ghost until hover.
        drop(self.tray.take());
        std::process::exit(0);
    }

    fn handle_tray(&mut self, ctx: &egui::Context) {
        while let Ok(action) = self.ch.tray_rx.try_recv() {
            match action {
                TrayAction::Open => self.show_window(ctx),
                TrayAction::SyncNow => self.sync_now(),
                TrayAction::TogglePause => {
                    let paused = !self.shared.is_paused();
                    self.set_paused(paused);
                }
                TrayAction::Quit => self.quit(),
            }
        }
    }

    fn refresh_tray_visual(&mut self, status: &crate::state::Status) {
        let Some(tray) = &self.tray else { return };

        let (state, tooltip) = if self.shared.is_paused() {
            (IconState::Paused, "Game Tracker: paused".to_string())
        } else if let Some(a) = status.active.first() {
            (IconState::Playing, format!("Game Tracker: playing {}", a.title))
        } else {
            (IconState::Idle, "Game Tracker".to_string())
        };

        if self.tray_visual.as_ref() != Some(&(state, tooltip.clone())) {
            let _ = tray.icon.set_icon(crate::icon::tray_icon(state));
            let _ = tray.icon.set_tooltip(Some(&tooltip));
            tray.pause_item.set_checked(state == IconState::Paused);
            self.tray_visual = Some((state, tooltip));
        }
    }

    /* ------------------------------------------------------------------ tabs */

    fn status_tab(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        let now = now_unix();
        let paused = self.shared.is_paused();

        page_header(ui, "Status", "What is recording now and what is waiting to upload.", |ui| {
            if ui.button(if paused { "Resume tracking" } else { "Pause tracking" }).clicked() {
                self.set_paused(!paused);
            }
        });

        card(ui, "Now playing", |ui| {
            if paused {
                muted(ui, "Tracking is paused. Nothing is recorded until you resume.");
            } else if status.active.is_empty() {
                muted(ui, "No tracked game is running.");
            }
            for a in &status.active {
                ui.horizontal(|ui| {
                    ui.vertical(|ui| {
                        ui.spacing_mut().item_spacing.y = 2.0;
                        ui.label(RichText::new(&a.title).font(semibold(16.0)).color(ZINC_100));
                        ui.label(RichText::new(&a.executable).small().color(ZINC_500));
                    });
                    ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                        ui.label(RichText::new(clock(now - a.started_at)).font(semibold(22.0)).color(EMERALD_LIGHT));
                    });
                });
            }
        });

        card(ui, "Sync", |ui| {
            let (dot, text) = sync_summary(status, self.shared.config().is_configured());
            ui.horizontal(|ui| {
                ui.label(RichText::new("●").color(dot));
                ui.label(RichText::new(text).color(ZINC_100));
                ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                    let busy = status.sync.phase == SyncPhase::Syncing;
                    if ui.add_enabled(!busy, primary_button("Sync now")).clicked() {
                        self.sync_now();
                    }
                });
            });
            ui.add_space(2.0);

            grid(ui, "sync_grid", |ui| {
                kv(ui, "Waiting to upload", status.queue.queued.to_string());
                kv(ui, "Recording now", status.queue.active.to_string());
                kv(ui, "Last upload", status.sync.last_success.map(ago).unwrap_or_else(|| "Never".into()));
                if let Some(at) = status.sync.next_retry {
                    kv(ui, "Next retry", format!("in {}", clock((at - now).max(0))));
                }
            });
            ui.add_space(2.0);
            hint(ui, "Sessions upload after a game closes, so the server can sleep while you play.");
        });

        self.refused_card(ui, status);
    }

    /// Sessions the server refused: what they were, why, and a way to send them again, or to
    /// take them off the list when they cannot be uploaded.
    fn refused_card(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        if status.refused.is_empty() {
            return;
        }
        let idle = status.sync.phase == SyncPhase::Idle;
        let mut retry: Vec<String> = Vec::new();
        let mut dismiss = None;
        let retryable = || status.refused.iter().filter(|r| r.refusal.can_retry);

        card(ui, "Refused by the server", |ui| {
            ui.horizontal(|ui| {
                muted(ui, "These sessions are saved on this PC but don't count in your playtime.");
                if retryable().count() > 1 {
                    ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                        if ui.add_enabled(idle, egui::Button::new("Retry all")).clicked() {
                            retry = retryable().map(|r| r.row.session_uuid.clone()).collect();
                        }
                    });
                }
            });

            for r in status.refused.iter() {
                ui.separator();
                ui.horizontal(|ui| {
                    // Text wraps in what the button leaves free.
                    let text_w = ui.available_width() - 90.0;
                    ui.vertical(|ui| {
                        ui.set_width(text_w);
                        ui.spacing_mut().item_spacing.y = 2.0;
                        ui.add(egui::Label::new(RichText::new(&r.row.title).font(semibold(14.0)).color(ZINC_100)).truncate());
                        ui.label(RichText::new(session_when(r.row.started_at, r.row.duration_seconds)).small().color(ZINC_400));
                        ui.label(RichText::new(&r.refusal.reason).color(ZINC_200));
                    });
                    ui.with_layout(Layout::top_down(Align::Max), |ui| {
                        if r.refusal.can_retry && ui.add_enabled(idle, egui::Button::new("Retry")).clicked() {
                            retry.push(r.row.session_uuid.clone());
                        }
                        if r.refusal.can_dismiss && ui.add_enabled(idle, egui::Button::new("Dismiss")).clicked() {
                            dismiss = Some(r.row.session_uuid.clone());
                        }
                    });
                });
            }
        });

        if retry.is_empty() && dismiss.is_none() {
            return;
        }
        for uuid in &retry {
            if let Err(e) = self.db.retry_rejected(uuid) {
                log_line(&self.paths, format!("retry of refused session {uuid} failed: {e}"));
            }
        }
        if let Some(uuid) = &dismiss {
            match self.db.dismiss_rejected(uuid) {
                Ok(_) => log_line(&self.paths, format!("dismissed refused session {uuid}")),
                Err(e) => log_line(&self.paths, format!("dismissing refused session {uuid} failed: {e}")),
            }
        }
        self.shared.publish_queue(&self.db);
        if !retry.is_empty() {
            let _ = self.ch.sync_tx.send(SyncTrigger::Manual);
        }
    }

    /// The user asked for a sync: upload, and fetch totals again in case sessions were
    /// edited or deleted on the website.
    fn sync_now(&mut self) {
        let _ = self.ch.sync_tx.send(SyncTrigger::Manual);
        let _ = self.ch.library_tx.send(LibraryTrigger::Force);
    }

    /// Right side of the top bar: what the tracker is doing right now. Click for details.
    fn status_pill(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        let (dot, text) = if self.shared.is_paused() {
            (ZINC_500, "Paused".to_string())
        } else if let Some(a) = status.active.first() {
            (EMERALD, format!("{}  {}", a.title, clock(now_unix() - a.started_at)))
        } else if !self.shared.config().is_configured() {
            (RED, "Sign in".to_string())
        } else {
            let (dot, _) = sync_summary(status, true);
            (dot, if dot == RED { "Sync problem".into() } else { "Ready".into() })
        };
        let text = if text.chars().count() > 34 { text.chars().take(33).collect::<String>() + "…" } else { text };
        let resp = egui::Frame::new()
            .fill(ZINC_900)
            .stroke(Stroke::new(1.0, ZINC_800))
            .corner_radius(CornerRadius::same(255))
            .inner_margin(egui::Margin::symmetric(10, 3))
            .show(ui, |ui| {
                ui.spacing_mut().item_spacing.x = 6.0;
                ui.label(RichText::new(text).size(12.5).color(ZINC_200));
                ui.label(RichText::new("●").size(10.0).color(dot));
            })
            .response
            .interact(Sense::click())
            .on_hover_cursor(egui::CursorIcon::PointingHand);
        if resp.clicked() {
            self.tab = if self.shared.config().is_configured() { Tab::Status } else { Tab::Settings };
        }
    }

    fn is_tracked(&self, d: &Discovered) -> bool {
        let dir = discovery::normalize_dir(&d.install_dir);
        let exe = executable_key(&d.executable);
        self.games_draft
            .iter()
            .any(|g| g.dir_key().as_deref() == Some(dir.as_str()) || g.match_key() == exe)
    }

    fn take_discovery_results(&mut self) {
        let Some(found) = self.shared.take_discovered() else { return };

        let fresh: Vec<Discovered> = found
            .into_iter()
            .filter(|d| !self.is_tracked(d) && !self.ignored.contains(&discovery::normalize_dir(&d.install_dir)))
            .collect();

        if self.shared.config().auto_discover && !fresh.is_empty() {
            log_line(&self.paths, format!("discovery added {} game(s)", fresh.len()));
            for d in &fresh {
                self.games_draft.push(tracked_from(d));
            }
            self.save_games();
            self.games_msg = Some((true, format!("Found and added {} installed game(s).", fresh.len())));
            self.discovered.clear();
        } else {
            self.discovered = fresh;
        }
    }

    fn discovery_card(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        card(ui, "Installed games", |ui| {
            ui.horizontal(|ui| {
                let scanning = status.discovery == DiscoveryState::Scanning;
                if ui.add_enabled(!scanning, primary_button("Scan this PC")).clicked() {
                    spawn_discovery(Arc::clone(&self.shared));
                }
                match status.discovery {
                    DiscoveryState::NotRun => {}
                    DiscoveryState::Scanning => {
                        ui.spinner();
                        ui.label("Scanning launchers and game folders…");
                    }
                    DiscoveryState::Done(at) => muted(ui, format!("Last scan {}", ago(at))),
                }
            });

            let mut auto = self.settings.auto_discover;
            if ui
                .checkbox(&mut auto, "Add newly installed games automatically when the app starts")
                .changed()
            {
                self.settings.auto_discover = auto;
                let mut config = self.shared.config();
                config.auto_discover = auto;
                if save_config(&self.paths.config, &config).is_ok() {
                    self.shared.set_config(config);
                }
            }
            hint(ui, "Checks Epic, GOG, Ubisoft Connect, Battle.net, EA, Riot, the Xbox app and Games folders. Steam games are skipped.");

            if !self.discovered.is_empty() {
                ui.add_space(4.0);
                let mut add = None;
                egui::ScrollArea::vertical().id_salt("discovered").max_height(200.0).show(ui, |ui| {
                    egui::Grid::new("discovered_grid").num_columns(3).spacing([12.0, 6.0]).show(ui, |ui| {
                        for (i, d) in self.discovered.iter().enumerate() {
                            ui.label(RichText::new(&d.title).color(ZINC_100)).on_hover_text(&d.executable);
                            ui.label(RichText::new(d.source).small().color(ZINC_500));
                            if ui.button("Add").clicked() {
                                add = Some(i);
                            }
                            ui.end_row();
                        }
                    });
                });
                if let Some(i) = add {
                    let d = self.discovered.remove(i);
                    self.games_draft.push(tracked_from(&d));
                    self.save_games();
                }
                if ui.button(format!("Add all {}", self.discovered.len())).clicked() {
                    let all: Vec<_> = self.discovered.drain(..).collect();
                    self.games_draft.extend(all.iter().map(tracked_from));
                    self.save_games();
                }
            } else if matches!(status.discovery, DiscoveryState::Done(_)) {
                muted(ui, "Nothing new found.");
            }

            if !self.ignored.is_empty() && ui.small_button(format!("Allow {} removed game(s) to be found again", self.ignored.len())).clicked() {
                self.ignored.clear();
                self.save_games();
            }
        });
    }

    fn games_tab(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        let subtitle = match self.games_draft.len() {
            0 => "No games tracked on this PC yet.".to_string(),
            1 => "1 game tracked on this PC. Click it to rename or remove.".to_string(),
            n => format!("{n} games tracked on this PC. Click one to rename or remove."),
        };
        page_header(ui, "Game library", &subtitle, |ui| {
            let label = if self.show_add { "Done" } else { "+ Add games" };
            if ui.add(primary_button(label)).clicked() {
                self.show_add = !self.show_add;
            }
        });

        if self.show_add || self.games_draft.is_empty() {
            self.discovery_card(ui, status);
            self.add_game_card(ui);
        }

        if let Some((ok, msg)) = &self.games_msg {
            ui.label(RichText::new(msg).color(if *ok { EMERALD_LIGHT } else { RED }));
            ui.add_space(4.0);
        }

        self.library_grid(ui, status);
    }

    fn add_game_card(&mut self, ui: &mut egui::Ui) {
        card(ui, "Add a game", |ui| {
            grid(ui, "add_game", |ui| {
                field_label(ui, "Title");
                ui.add(TextEdit::singleline(&mut self.new_game.title).hint_text("Hades II").desired_width(f32::INFINITY));
                ui.end_row();
                field_label(ui, "Executable");
                ui.add(TextEdit::singleline(&mut self.new_game.executable).hint_text("Hades2.exe").desired_width(f32::INFINITY));
                ui.end_row();
            });

            ui.horizontal(|ui| {
                let picker = egui::ComboBox::from_id_salt("process_picker")
                    .width(260.0)
                    .selected_text("Pick a running program")
                    .show_ui(ui, |ui| {
                        if self.processes.is_empty() {
                            ui.label(RichText::new("No processes found").color(ZINC_500));
                        }
                        for name in &self.processes {
                            if ui.selectable_label(false, name).clicked() {
                                self.new_game.executable = name.clone();
                                if self.new_game.title.trim().is_empty() {
                                    self.new_game.title = guess_title(name);
                                }
                            }
                        }
                    });
                // Refresh the list each time the dropdown opens.
                if picker.response.clicked() {
                    self.processes = running_process_names();
                }

                if ui.button("Browse .exe…").clicked() {
                    let mut dialog = rfd::FileDialog::new().set_title("Choose the game executable");
                    if cfg!(windows) {
                        dialog = dialog.add_filter("Programs", &["exe"]);
                    }
                    if let Some(path) = dialog.pick_file() {
                        let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_default();
                        if self.new_game.title.trim().is_empty() {
                            self.new_game.title = guess_title(&name);
                        }
                        self.new_game.executable = path.to_string_lossy().into_owned();
                    }
                }
            });

            ui.add_space(4.0);
            let valid = !self.new_game.title.trim().is_empty() && !self.new_game.executable.trim().is_empty();
            if ui.add_enabled(valid, primary_button("Add game")).clicked() {
                let key = self.new_game.match_key();
                if self.games_draft.iter().any(|g| g.match_key() == key) {
                    self.games_msg = Some((false, format!("{key} is already tracked.")));
                } else {
                    let game = TrackedGame {
                        title: self.new_game.title.trim().to_string(),
                        executable: self.new_game.executable.trim().to_string(),
                        ..Default::default()
                    };
                    self.games_draft.push(game);
                    self.new_game = TrackedGame::default();
                    self.save_games();
                }
            }
        });

    }

    /// 2:3 cover cards like the web library: star, cover (or letter), title, total playtime.
    /// Click opens the editor.
    fn library_grid(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        if self.games_draft.is_empty() {
            ui.add_space(24.0);
            ui.vertical_centered(|ui| {
                ui.label(RichText::new("Your library is empty").font(semibold(16.0)).color(ZINC_100));
                muted(ui, "Scan this PC or add a game above.");
            });
            return;
        }

        // Favourites first, then A to Z.
        let mut order: Vec<usize> = (0..self.games_draft.len()).collect();
        order.sort_by_cached_key(|&i| {
            let g = &self.games_draft[i];
            (!g.favorite, g.title.to_lowercase())
        });

        // As many columns as fit, then stretch the cards to fill the row.
        // Leave room for the scroll bar, which floats over the right edge.
        let avail = ui.available_width() - 10.0;
        let cols = (((avail + CARD_GAP) / (CARD_MIN_W + CARD_GAP)).floor() as usize).max(1);
        let card_w = ((avail - CARD_GAP * (cols as f32 - 1.0)) / cols as f32).clamp(CARD_MIN_W, CARD_MAX_W).floor();
        let cover_h = (card_w * 1.5).round();

        let index = self.shared.art_index();
        let playing: Vec<String> = status.active.iter().map(|a| a.title.to_lowercase()).collect();
        let mut toggle_fav = None;
        let mut open = None;

        ui.horizontal_wrapped(|ui| {
            ui.spacing_mut().item_spacing = vec2(CARD_GAP, CARD_GAP);
            for &i in &order {
                let g = &self.games_draft[i];
                let identity = g.identity();
                let (rect, resp) = ui.allocate_exact_size(vec2(card_w, cover_h + CARD_TEXT_H), Sense::click());
                if !ui.is_rect_visible(rect) {
                    continue;
                }
                let resp = resp.on_hover_cursor(egui::CursorIcon::PointingHand);
                let p = ui.painter_at(rect);
                let hovered = resp.hovered();
                let radius = CornerRadius::same(8);
                p.rect_filled(rect, radius, ZINC_900);

                // Cover, or a first-letter tile.
                let cover = Rect::from_min_size(rect.min, vec2(card_w, cover_h));
                let cover_radius = CornerRadius { nw: 8, ne: 8, sw: 0, se: 0 };
                if let Some(tex) = self.textures.get(&identity) {
                    p.rect_filled(cover, cover_radius, ZINC_950);
                    egui::Image::new(tex).corner_radius(cover_radius).paint_at(ui, fill(tex.resolution_vec2(), cover));
                } else {
                    p.rect_filled(cover, cover_radius, ZINC_950);
                    let letter = g.title.trim().chars().next().map(|c| c.to_uppercase().to_string()).unwrap_or_default();
                    p.text(cover.center(), egui::Align2::CENTER_CENTER, letter, semibold(34.0), ZINC_500);
                }
                p.rect_stroke(rect, radius, Stroke::new(1.0, if hovered { EMERALD } else { ZINC_800 }), egui::StrokeKind::Inside);

                // Favourite star on a dark chip (its own click target, above the card).
                let star = Rect::from_min_size(rect.min + vec2(6.0, 6.0), vec2(22.0, 22.0));
                let star_resp = ui.interact(star, ui.scope_id().with(("fav", &identity)), Sense::click());
                if g.favorite || hovered || star_resp.hovered() {
                    p.circle_filled(star.center(), 11.0, Color32::from_black_alpha(170));
                    let star_color = if g.favorite { EMERALD_LIGHT } else { ZINC_200 };
                    paint_star(&p, star.center(), 7.0, g.favorite, star_color);
                }
                if star_resp.clicked() {
                    toggle_fav = Some(i);
                }

                if playing.contains(&g.title.to_lowercase()) {
                    let c = rect.right_top() + vec2(-14.0, 14.0);
                    p.circle_filled(c, 7.0, Color32::from_black_alpha(170));
                    p.circle_filled(c, 4.5, EMERALD);
                }

                // Title (one line, like the web cards) and total playtime.
                let mut job = egui::text::LayoutJob::simple_singleline(
                    g.title.clone(),
                    semibold(13.0),
                    if hovered { EMERALD_LIGHT } else { ZINC_100 },
                );
                job.wrap.max_width = card_w - 16.0;
                job.wrap.max_rows = 1;
                job.wrap.break_anywhere = true;
                let galley = ui.painter().layout_job(job);
                p.galley(pos2(rect.left() + 8.0, cover.bottom() + 6.0), galley, ZINC_100);

                let server = index.get(&identity).map(|e| (e.total_seconds, e.fetched_at));
                let secs = match self.local_totals.get(&g.title.trim().to_lowercase()) {
                    Some(local) => local.with_server(server),
                    None => server.map_or(0, |(total, _)| total),
                };
                p.text(
                    pos2(rect.left() + 8.0, rect.bottom() - 7.0),
                    egui::Align2::LEFT_BOTTOM,
                    hours(secs),
                    FontId::proportional(12.0),
                    if secs >= 60 { ZINC_400 } else { ZINC_500 },
                );

                if resp.clicked() && !star_resp.clicked() {
                    open = Some(i);
                }
                resp.on_hover_text(format!("{}\n{}", g.title, g.executable));
            }
        });

        if let Some(i) = toggle_fav {
            self.games_draft[i].favorite = !self.games_draft[i].favorite;
            self.save_games_quiet();
        } else if let Some(i) = open {
            let g = &self.games_draft[i];
            self.editing = Some(EditGame {
                identity: g.identity(),
                title: g.title.clone(),
                executable: g.executable.clone(),
                install_dir: g.install_dir.clone(),
                delete_cloud: false,
                confirm_remove: false,
            });
        }
    }

    /// Modal for the clicked game: rename (synced to the Cloud), change the .exe, or remove it.
    fn edit_modal(&mut self, ctx: &egui::Context) {
        let Some(edit) = self.editing.as_mut() else { return };
        let Some(pos) = self.games_draft.iter().position(|g| g.identity() == edit.identity) else {
            self.editing = None;
            return;
        };

        enum Action {
            None,
            Close,
            Save,
            Remove,
        }
        let mut action = Action::None;
        let current_title = self.games_draft[pos].title.clone();
        let source = self.games_draft[pos].source.clone();
        let texture = self.textures.get(&edit.identity).cloned();

        let modal = egui::Modal::new(egui::Id::unique("edit_game"))
            .frame(egui::Frame::new().fill(ZINC_900).stroke(Stroke::new(1.0, ZINC_800)).corner_radius(CornerRadius::same(8)).inner_margin(20))
            .show(ctx, |ui| {
                ui.set_width(420.0);
                ui.horizontal(|ui| {
                    if let Some(tex) = &texture {
                        ui.add(egui::Image::new(tex).fit_to_exact_size(vec2(32.0, 48.0)).corner_radius(CornerRadius::same(4)));
                    }
                    ui.vertical(|ui| {
                        ui.label(RichText::new(&current_title).font(semibold(17.0)).color(ZINC_100));
                        if let Some(src) = &source {
                            ui.label(RichText::new(format!("Found in {src}")).small().color(ZINC_500));
                        }
                    });
                });
                ui.add_space(8.0);

                field_label(ui, "Name");
                ui.add(TextEdit::singleline(&mut edit.title).desired_width(f32::INFINITY));
                if edit.title.trim() != current_title.trim() && !edit.title.trim().is_empty() {
                    ui.label(
                        RichText::new("Your play history in the Cloud moves to the new name. If that game already exists there, the two are merged.")
                            .small()
                            .color(ZINC_400),
                    );
                }
                ui.add_space(6.0);

                field_label(ui, "Executable");
                ui.horizontal(|ui| {
                    ui.add(TextEdit::singleline(&mut edit.executable).desired_width(320.0));
                    if ui.button("Browse…").clicked() {
                        let mut dialog = rfd::FileDialog::new().set_title("Choose the game executable");
                        if cfg!(windows) {
                            dialog = dialog.add_filter("Programs", &["exe"]);
                        }
                        if let Some(dir) = &edit.install_dir {
                            dialog = dialog.set_directory(dir);
                        }
                        if let Some(path) = dialog.pick_file() {
                            edit.executable = path.to_string_lossy().into_owned();
                        }
                    }
                });
                if let Some(dir) = edit.install_dir.clone() {
                    ui.horizontal(|ui| {
                        ui.label(RichText::new(format!("Also matches anything running from {dir}")).small().color(ZINC_500));
                        if ui.small_button("Only this .exe").clicked() {
                            edit.install_dir = None;
                        }
                    });
                }

                ui.add_space(12.0);
                ui.horizontal(|ui| {
                    let valid = !edit.title.trim().is_empty() && !executable_key(&edit.executable).is_empty();
                    if ui.add_enabled(valid, primary_button("Save")).clicked() {
                        action = Action::Save;
                    }
                    if ui.button("Cancel").clicked() {
                        action = Action::Close;
                    }
                    ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                        if !edit.confirm_remove && ui.add(egui::Button::new(RichText::new("Remove game").color(RED))).clicked() {
                            edit.confirm_remove = true;
                        }
                    });
                });

                if edit.confirm_remove {
                    ui.add_space(8.0);
                    egui::Frame::new().fill(ZINC_950).stroke(Stroke::new(1.0, RED)).corner_radius(CornerRadius::same(6)).inner_margin(12).show(ui, |ui| {
                        ui.set_width(ui.available_width());
                        ui.label(RichText::new(format!("Stop tracking {current_title}?")).color(ZINC_100));
                        ui.checkbox(&mut edit.delete_cloud, "Also delete its play history from the Cloud (can't be undone)");
                        ui.horizontal(|ui| {
                            if ui.add(egui::Button::new(RichText::new("Remove").color(ZINC_100).strong()).fill(RED)).clicked() {
                                action = Action::Remove;
                            }
                            if ui.button("Keep it").clicked() {
                                edit.confirm_remove = false;
                            }
                        });
                    });
                }
            });

        if modal.should_close() && matches!(action, Action::None) {
            action = Action::Close;
        }

        match action {
            Action::None => {}
            Action::Close => self.editing = None,
            Action::Save => {
                let edit = self.editing.take().expect("editing");
                let game = &mut self.games_draft[pos];
                let new_title = edit.title.trim().to_string();
                if new_title != game.title.trim() {
                    // Remember what the Cloud calls it until the rename is pushed.
                    let old = game.server_title.clone().unwrap_or_else(|| game.title.clone());
                    if let Err(e) = self.db.rename_unsynced(&game.title, &new_title) {
                        log_line(&self.paths, format!("rename of queued sessions failed: {e}"));
                    }
                    game.server_title = (old.trim() != new_title).then_some(old);
                    game.title = new_title;
                }
                game.executable = edit.executable.trim().to_string();
                game.install_dir = edit.install_dir;
                if self.save_games() {
                    self.local_totals_at = None;
                    // Refused sessions of this game now show, and retry, under the new name.
                    self.shared.publish_queue(&self.db);
                    let _ = self.ch.library_tx.send(LibraryTrigger::Force);
                }
            }
            Action::Remove => {
                let edit = self.editing.take().expect("editing");
                let game = self.games_draft.remove(pos);
                // Found games stay removed: remember them so the next scan skips them.
                if game.source.is_some() && !self.ignored.contains(&game.identity()) {
                    self.ignored.push(game.identity());
                }
                library::forget_local(&self.paths, &self.shared, &edit.identity);
                self.textures.remove(&edit.identity);
                if edit.delete_cloud {
                    let title = game.server_title.clone().unwrap_or_else(|| game.title.clone());
                    let _ = self.ch.library_tx.send(LibraryTrigger::Forget { title, executable: game.executable.clone() });
                }
                self.save_games();
                self.games_msg = Some((true, format!("Removed {}.", game.title)));
            }
        }
    }

    /// Open the "new version" dialog once the launch check has found one. The window usually
    /// starts hidden, so it is brought up, but never over a game: that waits until it closes.
    fn announce_update(&mut self, ctx: &egui::Context, status: &crate::state::Status) {
        if !status.active.is_empty() {
            return;
        }
        if let Some(update) = self.shared.take_update() {
            self.update = Some(update);
            self.show_window(ctx);
        }
    }

    fn update_modal(&mut self, ctx: &egui::Context) {
        // One dialog at a time: let the user finish editing a game first.
        if self.editing.is_some() {
            return;
        }
        let Some(update) = &self.update else { return };
        let mut close = false;

        let modal = egui::Modal::new(egui::Id::unique("update"))
            .frame(egui::Frame::new().fill(ZINC_900).stroke(Stroke::new(1.0, ZINC_800)).corner_radius(CornerRadius::same(8)).inner_margin(20))
            .show(ctx, |ui| {
                ui.set_width(380.0);
                ui.label(RichText::new("A new version is available").font(semibold(17.0)).color(ZINC_100));
                ui.add_space(4.0);
                ui.label(
                    RichText::new(format!("Version {} is ready to download. You have {}.", update.version, env!("APP_VERSION")))
                        .color(ZINC_200),
                );
                ui.add_space(4.0);
                hint(ui, "After downloading, choose Quit in the tray menu, then replace your old game-tracker.exe with the new one and open it.");
                ui.add_space(12.0);
                ui.horizontal(|ui| {
                    if ui.add(primary_button("Download")).clicked() {
                        ctx.open_url(egui::OpenUrl::new_tab(&update.download_url));
                        close = true;
                    }
                    if ui.button("Later").clicked() {
                        close = true;
                    }
                    ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                        ui.hyperlink_to(RichText::new("What's new").color(EMERALD_LIGHT), &update.page_url);
                    });
                });
            });

        if close || modal.should_close() {
            self.update = None;
        }
    }

    /// Upload new thumbnails and apply results of the background library task.
    fn sync_library(&mut self, ctx: &egui::Context) {
        let gen_now = self.shared.images_generation();
        if gen_now != self.textures_gen {
            self.textures_gen = gen_now;
            self.textures = self
                .shared
                .images()
                .into_iter()
                .map(|(id, img)| {
                    let tex = ctx.load_texture(format!("art-{id}"), Arc::unwrap_or_clone(img), TextureOptions::LINEAR);
                    (id, tex)
                })
                .collect();
        }

        let done = self.shared.take_renames_done();
        if !done.is_empty() {
            for d in done {
                if let Some(g) = self.games_draft.iter_mut().find(|g| g.identity() == d.identity) {
                    g.server_title = None;
                    // The server may normalise the title (or it merged into an existing game).
                    if !d.title.trim().is_empty() {
                        g.title = d.title;
                    }
                }
            }
            self.save_games_quiet();
        }

        if let Some(msg) = self.shared.take_library_message() {
            self.games_msg = Some((!msg.starts_with("Could not"), msg));
        }

        let queue = self.shared.status().queue;
        if self.visible
            && self.tab == Tab::Games
            && (queue != self.local_totals_queue || self.local_totals_at.is_none_or(|at| at.elapsed() > Duration::from_secs(15)))
        {
            self.local_totals_queue = queue;
            self.local_totals_at = Some(Instant::now());
            // Uploads older than every cached server total are in that total already.
            let oldest_fetch = self.shared.art_index().values().map(|e| e.fetched_at).min().unwrap_or(0);
            if let Ok(t) = self.db.local_totals(oldest_fetch) {
                self.local_totals = t;
            }
        }
    }

    fn save_games_quiet(&mut self) {
        let msg = self.games_msg.take();
        self.save_games();
        if self.games_msg.as_ref().is_some_and(|(ok, _)| *ok) {
            self.games_msg = msg;
        }
    }

    fn save_games(&mut self) -> bool {
        let before: Vec<String> = self.shared.games().iter().map(|g| g.identity()).collect();
        let games: Vec<TrackedGame> = self
            .games_draft
            .iter()
            .filter(|g| !g.title.trim().is_empty() && !executable_key(&g.executable).is_empty())
            .cloned()
            .collect();

        let lib = GameLibrary { games: games.clone(), ignored: self.ignored.clone() };
        match save_games(&self.paths.games, &lib) {
            Ok(()) => {
                let added = games.iter().any(|g| !before.contains(&g.identity()));
                self.shared.set_games(games);
                let _ = self.ch.tracker_tx.send(TrackerCmd::Reload);
                if added {
                    let _ = self.ch.library_tx.send(LibraryTrigger::Refresh);
                }
                self.games_msg = Some((true, "Saved.".into()));
                true
            }
            Err(e) => {
                self.games_msg = Some((false, format!("Could not save games.toml: {e}")));
                false
            }
        }
    }

    /// Browser sign-in and the state of the connection.
    fn account_card(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        let connected = self.shared.config().is_configured();
        card(ui, "Account", |ui| {
            if let SignInState::Waiting(url) = &status.sign_in {
                ui.horizontal(|ui| {
                    ui.spinner();
                    ui.label(RichText::new("Continue in your browser…").color(ZINC_100));
                });
                hint(ui, "Log in there if asked, then click Connect this PC.");
                ui.add_space(2.0);
                ui.horizontal(|ui| {
                    if ui.button("Cancel").clicked() {
                        self.cancel_sign_in();
                    }
                    if ui.button("Copy link").on_hover_text("Browser didn't open? Paste this link into it on this PC.").clicked() {
                        ui.ctx().copy_text(url.clone());
                    }
                });
                return;
            }

            if connected {
                ui.horizontal(|ui| {
                    let (dot, text) = match &status.connection {
                        ConnectionTest::Ok(msg) => (EMERALD, msg.as_str()),
                        ConnectionTest::Failed(msg) => (RED, msg.as_str()),
                        ConnectionTest::Testing => (ZINC_500, "Checking the connection…"),
                        ConnectionTest::Untested => (EMERALD, "This PC is connected to your account."),
                    };
                    ui.label(RichText::new("●").color(dot));
                    ui.label(RichText::new(text).color(ZINC_100));
                });
            } else {
                muted(ui, "Sign in with your browser to save this PC's playtime to your account.");
            }
            ui.add_space(2.0);

            ui.horizontal(|ui| {
                let label = if connected { "Sign in again" } else { "Sign in" };
                let button = if connected { egui::Button::new(label) } else { primary_button(label) };
                if ui.add(button).clicked() {
                    self.start_sign_in(ui.ctx());
                }
                if connected && ui.add_enabled(status.connection != ConnectionTest::Testing, egui::Button::new("Test connection")).clicked() {
                    self.rt.spawn(sync::test_connection(Arc::clone(&self.shared), self.settings.api_token.clone()));
                }
            });
            if let SignInState::Failed(msg) = &status.sign_in {
                ui.label(RichText::new(msg).color(RED));
            }
        });
    }

    fn start_sign_in(&mut self, ctx: &egui::Context) {
        self.cancel_sign_in();
        match Attempt::start() {
            Ok(attempt) => {
                self.shared.set_sign_in(SignInState::Waiting(attempt.url.clone()));
                ctx.open_url(egui::OpenUrl::new_tab(&attempt.url));
                let task = self.rt.spawn(attempt.finish(Arc::clone(&self.shared), self.paths.clone()));
                self.sign_in_task = Some(task.abort_handle());
            }
            Err(e) => self.shared.set_sign_in(SignInState::Failed(e)),
        }
    }

    fn cancel_sign_in(&mut self) {
        if let Some(task) = self.sign_in_task.take() {
            task.abort();
        }
        self.shared.set_sign_in(SignInState::Idle);
    }

    /// Save the token of a finished browser sign-in. Other unsaved edits in Settings stay unsaved.
    fn take_sign_in_result(&mut self, ctx: &egui::Context) {
        let Some(signed_in) = self.shared.take_signed_in() else { return };

        let mut config = self.shared.config();
        config.api_token = signed_in.token;
        self.settings.api_token = config.api_token.clone();
        self.settings_msg = match save_config(&self.paths.config, &config) {
            Ok(()) => None,
            Err(e) => Some((false, format!("Could not save config.toml: {e}"))),
        };
        self.shared.set_config(config);
        self.shared.update_status(|s| s.connection = ConnectionTest::Ok(format!("Connected as {}", signed_in.email)));
        log_line(&self.paths, "signed in through the browser");

        let _ = self.ch.sync_tx.send(SyncTrigger::ConfigChanged);
        let _ = self.ch.library_tx.send(LibraryTrigger::Force);
        self.tab = Tab::Settings;
        self.show_window(ctx);
    }

    fn settings_tab(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        page_header(ui, "Settings", "Connect this PC to your account and choose how tracking runs.", |_| {});

        self.account_card(ui, status);

        card(ui, "Tracking", |ui| {
            ui.horizontal(|ui| {
                field_label(ui, "Check for running games every");
                ui.add(egui::Slider::new(&mut self.settings.poll_interval_secs, MIN_POLL_SECS..=MAX_POLL_SECS).suffix(" s"));
            });
            ui.checkbox(&mut self.settings.launch_on_startup, "Start Game Tracker when Windows starts");
        });

        ui.horizontal(|ui| {
            if ui.add(primary_button("Save settings")).clicked() {
                self.save_settings();
            }
            if ui.button("Open data folder").on_hover_text(self.paths.dir.display().to_string()).clicked() {
                open_folder(&self.paths.dir);
            }
            if let Some((ok, msg)) = &self.settings_msg {
                ui.label(RichText::new(msg).color(if *ok { EMERALD_LIGHT } else { RED }));
            }
        });
    }

    fn save_settings(&mut self) {
        let config = self.settings.clone().normalized();
        let mut notes = Vec::new();

        if let Err(e) = autostart::set_enabled(config.launch_on_startup) {
            notes.push(format!("startup setting failed: {e}"));
        }

        match save_config(&self.paths.config, &config) {
            Ok(()) => {
                self.shared.set_config(config.clone());
                self.settings = config;
                let _ = self.ch.tracker_tx.send(TrackerCmd::Reload);
                let _ = self.ch.sync_tx.send(SyncTrigger::ConfigChanged);
                let msg = if notes.is_empty() { "Saved.".to_string() } else { format!("Saved, but {}", notes.join("; ")) };
                self.settings_msg = Some((notes.is_empty(), msg));
            }
            Err(e) => self.settings_msg = Some((false, format!("Could not save config.toml: {e}"))),
        }
    }
}

impl eframe::App for TrackerApp {
    /// Runs every frame and also while the window is hidden (after any `request_repaint`),
    /// which is how tray clicks reach us without a visible window.
    fn logic(&mut self, ctx: &egui::Context, _frame: &mut eframe::Frame) {
        self.handle_tray(ctx);
        self.take_discovery_results();
        self.sync_library(ctx);
        self.take_sign_in_result(ctx);

        // X button: hide to tray instead of exiting.
        if ctx.input(|i| i.viewport().close_requested()) {
            ctx.send_viewport_cmd(ViewportCommand::CancelClose);
            ctx.send_viewport_cmd(ViewportCommand::Visible(false));
            self.visible = false;
        }

        let status = self.shared.status();
        self.refresh_tray_visual(&status);
        self.announce_update(ctx, &status);

        // Tick the live timer once a second, but only while someone can see it.
        if self.visible && (!status.active.is_empty() || status.sync.next_retry.is_some()) {
            ctx.request_repaint_after(Duration::from_secs(1));
        }
    }

    fn ui(&mut self, ui: &mut egui::Ui, _frame: &mut eframe::Frame) {
        let status = self.shared.status();

        // The title bar already shows the icon and "Game Tracker", so the bar starts with the tabs.
        egui::Panel::top("tabs")
            .frame(
                egui::Frame::new()
                    .fill(ZINC_950)
                    .stroke(Stroke::new(1.0, ZINC_800))
                    .inner_margin(egui::Margin::symmetric(14, 8)),
            )
            .show(ui, |ui| {
                ui.horizontal(|ui| {
                    ui.spacing_mut().item_spacing.x = 4.0;
                    for (tab, label) in [(Tab::Games, "Library"), (Tab::Status, "Status"), (Tab::Settings, "Settings")] {
                        if nav_tab(ui, self.tab == tab, label).clicked() {
                            self.tab = tab;
                        }
                    }
                    ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                        self.status_pill(ui, &status);
                    });
                });
            });

        egui::CentralPanel::default_margins()
            .frame(egui::Frame::new().fill(ZINC_950).inner_margin(egui::Margin { left: 16, right: 16, top: 14, bottom: 16 }))
            .show(ui, |ui| {
                egui::ScrollArea::vertical().show(ui, |ui| match self.tab {
                    Tab::Status => self.status_tab(ui, &status),
                    Tab::Games => self.games_tab(ui, &status),
                    Tab::Settings => self.settings_tab(ui, &status),
                });
            });

        self.edit_modal(ui.ctx());
        self.update_modal(ui.ctx());
    }
}

/* ---------------------------------------------------------------------- helpers */

const SEMIBOLD: &str = "semibold";

/// Inter (the web app's font), subset to Latin. egui's bundled fonts stay as fallbacks
/// for other scripts and emoji.
fn install_fonts(ctx: &egui::Context) {
    let mut fonts = egui::FontDefinitions::default();
    fonts.font_data.insert(
        "inter".into(),
        Arc::new(egui::FontData::from_static(include_bytes!("../assets/fonts/Inter-Regular.otf"))),
    );
    fonts.font_data.insert(
        "inter-semibold".into(),
        Arc::new(egui::FontData::from_static(include_bytes!("../assets/fonts/Inter-SemiBold.otf"))),
    );

    let fallbacks = fonts.families.get(&FontFamily::Proportional).cloned().unwrap_or_default();
    fonts.families.entry(FontFamily::Proportional).or_default().insert(0, "inter".into());
    let mut semi = vec!["inter-semibold".to_string()];
    semi.extend(fallbacks);
    fonts.families.insert(FontFamily::Name(SEMIBOLD.into()), semi);
    ctx.set_fonts(fonts);
}

fn semibold(size: f32) -> FontId {
    FontId::new(size, FontFamily::Name(SEMIBOLD.into()))
}

fn apply_theme(ctx: &egui::Context) {
    install_fonts(ctx);

    let mut v = egui::Visuals::dark();
    v.panel_fill = ZINC_950;
    v.window_fill = ZINC_900;
    v.extreme_bg_color = ZINC_950;
    v.faint_bg_color = ZINC_900;
    v.selection.bg_fill = EMERALD.linear_multiply(0.35);
    v.selection.stroke = Stroke::new(1.0, EMERALD_LIGHT);
    v.hyperlink_color = EMERALD_LIGHT;
    // Placeholder text must not look like a real value.
    v.weak_text_color = Some(ZINC_500);
    v.window_shadow = egui::Shadow::NONE;
    v.popup_shadow = egui::Shadow::NONE;
    v.window_stroke = Stroke::new(1.0, ZINC_800);
    for w in [&mut v.widgets.noninteractive, &mut v.widgets.inactive, &mut v.widgets.hovered, &mut v.widgets.active, &mut v.widgets.open] {
        w.corner_radius = CornerRadius::same(6);
    }
    // Brighter text than egui's default grey, like the web app's zinc-200 body text.
    v.widgets.noninteractive.fg_stroke = Stroke::new(1.0, ZINC_200);
    v.widgets.noninteractive.bg_stroke = Stroke::new(1.0, ZINC_800);
    v.widgets.inactive.fg_stroke = Stroke::new(1.0, ZINC_200);
    v.widgets.inactive.bg_fill = ZINC_800;
    v.widgets.inactive.weak_bg_fill = ZINC_800;
    v.widgets.inactive.bg_stroke = Stroke::new(1.0, ZINC_700);
    v.widgets.hovered.fg_stroke = Stroke::new(1.0, ZINC_100);
    v.widgets.hovered.bg_fill = Color32::from_rgb(52, 52, 58);
    v.widgets.hovered.weak_bg_fill = Color32::from_rgb(52, 52, 58);
    v.widgets.hovered.bg_stroke = Stroke::new(1.0, ZINC_500);
    v.widgets.active.fg_stroke = Stroke::new(1.0, ZINC_100);
    v.widgets.active.bg_stroke = Stroke::new(1.0, EMERALD);
    v.widgets.open.bg_fill = ZINC_800;
    ctx.set_visuals(v);

    ctx.global_style_mut(|s| {
        use egui::TextStyle;
        s.text_styles = [
            (TextStyle::Small, FontId::proportional(12.0)),
            (TextStyle::Body, FontId::proportional(14.0)),
            (TextStyle::Button, FontId::proportional(14.0)),
            (TextStyle::Heading, semibold(20.0)),
            (TextStyle::Monospace, FontId::monospace(13.0)),
        ]
        .into();
        s.spacing.item_spacing = vec2(8.0, 6.0);
        s.spacing.button_padding = vec2(12.0, 5.0);
        s.spacing.interact_size.y = 24.0;
        s.spacing.text_edit_width = 260.0;
    });
}

/// Like the web app's page header: title, subtitle, actions on the right, then a rule.
fn page_header(ui: &mut egui::Ui, title: &str, subtitle: &str, actions: impl FnOnce(&mut egui::Ui)) {
    ui.horizontal(|ui| {
        ui.vertical(|ui| {
            ui.spacing_mut().item_spacing.y = 2.0;
            ui.label(RichText::new(title).font(semibold(20.0)).color(ZINC_100));
            ui.label(RichText::new(subtitle).color(ZINC_400));
        });
        ui.with_layout(Layout::right_to_left(Align::Center), actions);
    });
    ui.add_space(4.0);
    ui.separator();
    ui.add_space(6.0);
}

fn card(ui: &mut egui::Ui, title: &str, add: impl FnOnce(&mut egui::Ui)) {
    egui::Frame::new()
        .fill(ZINC_900)
        .stroke(Stroke::new(1.0, ZINC_800))
        .corner_radius(CornerRadius::same(8))
        .inner_margin(egui::Margin::symmetric(14, 12))
        .show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.label(RichText::new(title).font(semibold(14.0)).color(ZINC_100));
            add(ui);
        });
    ui.add_space(10.0);
}

/// Top bar tab: emerald text on a subtle chip when active, grey otherwise.
fn nav_tab(ui: &mut egui::Ui, active: bool, label: &str) -> egui::Response {
    let text = RichText::new(label).font(if active { semibold(14.0) } else { FontId::proportional(14.0) });
    let button = egui::Button::new(text.color(if active { EMERALD_LIGHT } else { ZINC_400 }))
        .fill(if active { ZINC_900 } else { Color32::TRANSPARENT })
        .stroke(if active { Stroke::new(1.0, ZINC_800) } else { Stroke::NONE });
    ui.add(button).on_hover_cursor(egui::CursorIcon::PointingHand)
}

fn sync_summary(status: &crate::state::Status, configured: bool) -> (Color32, String) {
    match (&status.sync.phase, status.sync.last_ok) {
        (SyncPhase::Syncing, _) => (EMERALD_LIGHT, "Uploading…".to_string()),
        (_, Some(true)) => (EMERALD, status.sync.message.clone()),
        (_, Some(false)) => (RED, status.sync.message.clone()),
        (_, None) if !configured => (ZINC_500, "Sign in under Settings".to_string()),
        (_, None) => (ZINC_500, "Waiting for the first finished session".to_string()),
    }
}

fn muted(ui: &mut egui::Ui, text: impl Into<String>) {
    ui.label(RichText::new(text.into()).color(ZINC_400));
}

fn hint(ui: &mut egui::Ui, text: &str) {
    ui.label(RichText::new(text).small().color(ZINC_500));
}

fn field_label(ui: &mut egui::Ui, text: &str) {
    ui.label(RichText::new(text).color(ZINC_400));
}

fn grid(ui: &mut egui::Ui, id: &str, add: impl FnOnce(&mut egui::Ui)) {
    egui::Grid::new(id).num_columns(2).spacing([24.0, 4.0]).show(ui, add);
}

fn kv(ui: &mut egui::Ui, key: &str, value: String) {
    ui.label(RichText::new(key).color(ZINC_400));
    ui.label(RichText::new(value).color(ZINC_100));
    ui.end_row();
}

fn primary_button(text: &str) -> egui::Button<'_> {
    egui::Button::new(RichText::new(text).font(semibold(14.0)).color(Color32::from_rgb(2, 44, 34))).fill(EMERALD)
}

/// Five-point star, filled or outlined (the default fonts have no star glyph).
fn paint_star(p: &egui::Painter, c: egui::Pos2, r: f32, filled: bool, color: Color32) {
    let pts: Vec<egui::Pos2> = (0..10)
        .map(|i| {
            let rad = if i % 2 == 0 { r } else { r * 0.45 };
            let a = std::f32::consts::PI * (i as f32 / 5.0) - std::f32::consts::FRAC_PI_2;
            c + vec2(a.cos(), a.sin()) * rad
        })
        .collect();
    if filled {
        // Not convex: fill the inner pentagon plus one triangle per point.
        let inner: Vec<egui::Pos2> = pts.iter().skip(1).step_by(2).copied().collect();
        p.add(egui::Shape::convex_polygon(inner, color, Stroke::NONE));
        for i in (0..10).step_by(2) {
            let tri = vec![pts[(i + 9) % 10], pts[i], pts[i + 1]];
            p.add(egui::Shape::convex_polygon(tri, color, Stroke::NONE));
        }
    } else {
        p.add(egui::Shape::closed_line(pts, Stroke::new(1.2, color)));
    }
}

/// Fit an image of `size` inside `bounds`, keeping its aspect ratio.
fn fit(size: egui::Vec2, bounds: Rect) -> Rect {
    let scale = (bounds.width() / size.x.max(1.0)).min(bounds.height() / size.y.max(1.0));
    Rect::from_center_size(bounds.center(), size * scale)
}

/// Covers are 2:3 and fill their slot. A square icon (used when a game has no cover)
/// is shown whole, centred, instead of being cropped.
fn fill(size: egui::Vec2, bounds: Rect) -> Rect {
    let aspect = size.x / size.y.max(1.0);
    if (aspect - bounds.aspect_ratio()).abs() < 0.08 {
        bounds
    } else {
        fit(size, bounds.shrink(bounds.width() * 0.15))
    }
}

/// Library card total: "Not played", "25 min", "3.4 h", "128 h".
fn hours(secs: i64) -> String {
    match secs {
        ..=59 => "Not played".into(),
        60..=3599 => format!("{} min", secs / 60),
        3600..=359_999 => format!("{:.1} h", secs as f64 / 3600.0),
        _ => format!("{} h", secs / 3600),
    }
}

/// 3725 -> "1:02:05"
fn clock(secs: i64) -> String {
    let s = secs.max(0);
    format!("{}:{:02}:{:02}", s / 3600, (s % 3600) / 60, s % 60)
}

/// "24 Dec 2026, 21:15 · 2.3 h", in this PC's time zone.
fn session_when(started_at: i64, secs: i64) -> String {
    let start = chrono::DateTime::from_timestamp(started_at, 0).unwrap_or_default().with_timezone(&chrono::Local);
    let length = if secs < 60 { format!("{secs} s") } else { hours(secs) };
    format!("{} · {length}", start.format("%-d %b %Y, %H:%M"))
}

fn ago(unix: i64) -> String {
    let d = (now_unix() - unix).max(0);
    match d {
        0..=59 => "just now".into(),
        60..=3599 => format!("{} min ago", d / 60),
        3600..=86_399 => format!("{} h ago", d / 3600),
        _ => format!("{} days ago", d / 86_400),
    }
}

/// "HollowKnight.exe" -> "HollowKnight", "hades_ii.exe" -> "Hades Ii"
fn guess_title(exe: &str) -> String {
    let stem = exe.rsplit(['\\', '/']).next().unwrap_or(exe);
    let stem = stem.strip_suffix(".exe").or_else(|| stem.strip_suffix(".EXE")).unwrap_or(stem);
    stem.split(['_', '-', '.'])
        .filter(|w| !w.is_empty())
        .map(|w| {
            let mut c = w.chars();
            c.next().map(|f| f.to_uppercase().collect::<String>() + c.as_str()).unwrap_or_default()
        })
        .collect::<Vec<_>>()
        .join(" ")
}

fn tracked_from(d: &Discovered) -> TrackedGame {
    TrackedGame {
        title: d.title.clone(),
        executable: d.executable.clone(),
        install_dir: Some(d.install_dir.clone()),
        source: Some(d.source.to_string()),
        ..Default::default()
    }
}

/// Run a discovery scan on a background thread; results arrive via `Shared::take_discovered`.
pub fn spawn_discovery(shared: Arc<Shared>) {
    shared.update_status(|s| s.discovery = DiscoveryState::Scanning);
    std::thread::Builder::new()
        .name("discovery".into())
        .spawn(move || {
            let found = discovery::discover();
            shared.put_discovered(found);
            shared.update_status(|s| s.discovery = DiscoveryState::Done(now_unix()));
        })
        .expect("spawn discovery thread");
}

fn open_folder(path: &std::path::Path) {
    #[cfg(windows)]
    let cmd = "explorer";
    #[cfg(target_os = "macos")]
    let cmd = "open";
    #[cfg(all(unix, not(target_os = "macos")))]
    let cmd = "xdg-open";
    let _ = std::process::Command::new(cmd).arg(path).spawn();
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn helpers() {
        assert_eq!(clock(3725), "1:02:05");
        assert_eq!(hours(0), "Not played");
        assert_eq!(hours(1500), "25 min");
        assert_eq!(hours(12_240), "3.4 h");
        assert_eq!(hours(460_800), "128 h");
        assert_eq!(guess_title("hades_ii.exe"), "Hades Ii");
        assert_eq!(guess_title(r"C:\Games\Celeste.exe"), "Celeste");
    }
}
