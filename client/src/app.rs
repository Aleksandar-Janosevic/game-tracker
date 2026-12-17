//! The egui window: Status, Library and Settings tabs.
//!
//! Closing the window (X) only hides it; the tracker keeps running in the tray.
//! Only Tray -> Quit ends the process.

use std::collections::HashMap;
use std::sync::Arc;
use std::sync::mpsc::{Receiver, Sender};
use std::time::{Duration, Instant};

use eframe::egui::{
    self, Align, Color32, CornerRadius, FontId, Layout, Rect, RichText, Sense, Stroke, TextEdit, TextureHandle,
    TextureOptions, ViewportCommand, pos2, vec2,
};
use tokio::runtime::Handle;
use tokio::sync::mpsc::UnboundedSender;

use crate::autostart;
use crate::db::Db;
use crate::library::{self, LibraryTrigger};
use crate::config::{
    AppPaths, Config, GameLibrary, MAX_POLL_SECS, MIN_POLL_SECS, TrackedGame, executable_key, log_line, save_config, save_games,
};
use crate::discovery::{self, Discovered};
use crate::icon::IconState;
use crate::state::{ConnectionTest, DiscoveryState, Shared, SyncPhase, now_unix};
use crate::sync::{self, SyncTrigger};
use crate::tracker::{TrackerCmd, running_process_names};
use crate::tray::TrayAction;

const ZINC_950: Color32 = Color32::from_rgb(9, 9, 11);
const ZINC_900: Color32 = Color32::from_rgb(24, 24, 27);
const ZINC_800: Color32 = Color32::from_rgb(39, 39, 42);
const ZINC_500: Color32 = Color32::from_rgb(113, 113, 122);
const ZINC_400: Color32 = Color32::from_rgb(161, 161, 170);
const ZINC_100: Color32 = Color32::from_rgb(244, 244, 245);
/// Accent (Tailwind emerald-500), shared with the web dashboard.
const EMERALD: Color32 = Color32::from_rgb(16, 185, 129);
/// Hover and light accent text (emerald-400).
const EMERALD_LIGHT: Color32 = Color32::from_rgb(52, 211, 153);
const RED: Color32 = Color32::from_rgb(239, 68, 68);

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Tab {
    Status,
    Games,
    Settings,
}

pub struct Channels {
    pub tracker_tx: Sender<TrackerCmd>,
    pub sync_tx: UnboundedSender<SyncTrigger>,
    pub tray_rx: Receiver<TrayAction>,
    pub library_tx: UnboundedSender<LibraryTrigger>,
}

/// Library card size in points.
const CARD_W: f32 = 132.0;
const CARD_H: f32 = 168.0;
const CARD_ICON: f32 = 64.0;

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
    /// Library thumbnails, uploaded to the GPU once per image generation.
    textures: HashMap<String, TextureHandle>,
    textures_gen: u64,
    /// Seconds recorded on this PC, by lower-case title (used before the server answers).
    local_totals: HashMap<String, i64>,
    local_totals_at: Option<Instant>,

    settings: Config,
    show_token: bool,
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
            tab: if first_run { Tab::Settings } else { Tab::Status },
            visible: start_visible,
            new_game: TrackedGame::default(),
            processes: Vec::new(),
            games_msg: None,
            show_add: false,
            editing: None,
            textures: HashMap::new(),
            textures_gen: u64::MAX,
            local_totals: HashMap::new(),
            local_totals_at: None,
            settings,
            show_token: false,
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
                TrayAction::SyncNow => {
                    let _ = self.ch.sync_tx.send(SyncTrigger::Manual);
                }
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

        card(ui, "Now playing", |ui| {
            if self.shared.is_paused() {
                ui.label(RichText::new("Tracking is paused").color(ZINC_400));
            } else if status.active.is_empty() {
                ui.label(RichText::new("No tracked game running").color(ZINC_400));
            }
            for a in &status.active {
                ui.horizontal(|ui| {
                    ui.label(RichText::new("●").color(EMERALD));
                    ui.label(RichText::new(&a.title).strong().color(ZINC_100));
                    ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                        ui.label(RichText::new(clock(now - a.started_at)).monospace().size(20.0).color(ZINC_100));
                    });
                });
                ui.label(RichText::new(&a.executable).small().color(ZINC_500));
            }
        });

        card(ui, "Sync", |ui| {
            let (dot, text) = match (&status.sync.phase, status.sync.last_ok) {
                (SyncPhase::Syncing, _) => (EMERALD_LIGHT, "Syncing…".to_string()),
                (_, Some(true)) => (EMERALD, status.sync.message.clone()),
                (_, Some(false)) => (RED, status.sync.message.clone()),
                (_, None) if !self.shared.config().is_configured() => (ZINC_500, "Not configured".to_string()),
                (_, None) => (ZINC_500, "Waiting for the first finished session".to_string()),
            };
            ui.horizontal(|ui| {
                ui.label(RichText::new("●").color(dot));
                ui.label(text);
            });

            grid(ui, "sync_grid", |ui| {
                kv(ui, "Queued sessions", status.queue.queued.to_string());
                kv(ui, "Recording now", status.queue.active.to_string());
                if status.queue.rejected > 0 {
                    kv(ui, "Rejected by server", status.queue.rejected.to_string());
                }
                kv(ui, "Last successful sync", status.sync.last_success.map(ago).unwrap_or_else(|| "never".into()));
                if let Some(at) = status.sync.next_retry {
                    kv(ui, "Next retry", format!("in {}", clock((at - now).max(0))));
                }
            });

            ui.add_space(8.0);
            let busy = status.sync.phase == SyncPhase::Syncing;
            if ui.add_enabled(!busy, primary_button("Sync Now")).clicked() {
                let _ = self.ch.sync_tx.send(SyncTrigger::Manual);
            }
            ui.label(
                RichText::new("Sessions upload only after a game closes, so the server can sleep while you play.")
                    .small()
                    .color(ZINC_500),
            );
        });

        ui.horizontal(|ui| {
            let paused = self.shared.is_paused();
            if ui.button(if paused { "Resume tracking" } else { "Pause tracking" }).clicked() {
                self.set_paused(!paused);
            }
        });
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
                    DiscoveryState::Done(at) => {
                        ui.label(RichText::new(format!("Last scan {}", ago(at))).color(ZINC_400));
                    }
                }
            });

            let mut auto = self.settings.auto_discover;
            if ui
                .checkbox(&mut auto, "Add newly installed games automatically (scans at startup)")
                .changed()
            {
                self.settings.auto_discover = auto;
                let mut config = self.shared.config();
                config.auto_discover = auto;
                if save_config(&self.paths.config, &config).is_ok() {
                    self.shared.set_config(config);
                }
            }
            ui.label(
                RichText::new("Looks at Epic, GOG, Ubisoft Connect, Battle.net/EA/Riot installs, Xbox app (XboxGames) and Games folders. Steam is skipped.")
                    .small()
                    .color(ZINC_500),
            );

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
                ui.label(RichText::new("Nothing new found.").color(ZINC_400));
            }

            if !self.ignored.is_empty() && ui.small_button(format!("Allow {} removed game(s) to be found again", self.ignored.len())).clicked() {
                self.ignored.clear();
                self.save_games();
            }
        });
    }

    fn games_tab(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        ui.horizontal(|ui| {
            ui.label(RichText::new(format!("Library ({})", self.games_draft.len())).strong().size(18.0).color(ZINC_100));
            ui.with_layout(Layout::right_to_left(Align::Center), |ui| {
                let label = if self.show_add { "Done adding" } else { "+ Add games" };
                if ui.add(primary_button(label)).clicked() {
                    self.show_add = !self.show_add;
                }
            });
        });
        ui.add_space(8.0);

        if self.show_add || self.games_draft.is_empty() {
            self.discovery_card(ui, status);
            self.add_game_card(ui);
        }

        if let Some((ok, msg)) = &self.games_msg {
            ui.label(RichText::new(msg).color(if *ok { EMERALD_LIGHT } else { RED }));
        }

        self.library_grid(ui, status);
    }

    fn add_game_card(&mut self, ui: &mut egui::Ui) {
        card(ui, "Add a game", |ui| {
            grid(ui, "add_game", |ui| {
                ui.label("Title");
                ui.add(TextEdit::singleline(&mut self.new_game.title).hint_text("Hades II").desired_width(f32::INFINITY));
                ui.end_row();
                ui.label("Executable");
                ui.add(TextEdit::singleline(&mut self.new_game.executable).hint_text("Hades2.exe").desired_width(f32::INFINITY));
                ui.end_row();
            });

            ui.horizontal(|ui| {
                let picker = egui::ComboBox::from_id_salt("process_picker")
                    .width(260.0)
                    .selected_text("Pick from Running Processes")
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

    /// Square cards: star, icon (or letter), title, total playtime. Click opens the editor.
    fn library_grid(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        if self.games_draft.is_empty() {
            ui.label(RichText::new("No games yet. Scan this PC or add one above.").color(ZINC_400));
            return;
        }

        // Favourites first, then A to Z.
        let mut order: Vec<usize> = (0..self.games_draft.len()).collect();
        order.sort_by_cached_key(|&i| {
            let g = &self.games_draft[i];
            (!g.favorite, g.title.to_lowercase())
        });

        let index = self.shared.art_index();
        let playing: Vec<String> = status.active.iter().map(|a| a.title.to_lowercase()).collect();
        let mut toggle_fav = None;
        let mut open = None;

        ui.horizontal_wrapped(|ui| {
            ui.spacing_mut().item_spacing = vec2(12.0, 12.0);
            for &i in &order {
                let g = &self.games_draft[i];
                let identity = g.identity();
                let (rect, resp) = ui.allocate_exact_size(vec2(CARD_W, CARD_H), Sense::click());
                if !ui.is_rect_visible(rect) {
                    continue;
                }
                let resp = resp.on_hover_cursor(egui::CursorIcon::PointingHand);
                let p = ui.painter_at(rect);
                let hovered = resp.hovered();
                p.rect(
                    rect,
                    CornerRadius::same(8),
                    if hovered { ZINC_800 } else { ZINC_900 },
                    Stroke::new(1.0, if hovered { EMERALD } else { ZINC_800 }),
                    egui::StrokeKind::Inside,
                );

                // Icon or a first-letter tile.
                let icon = Rect::from_center_size(pos2(rect.center().x, rect.top() + 22.0 + CARD_ICON / 2.0), vec2(CARD_ICON, CARD_ICON));
                if let Some(tex) = self.textures.get(&identity) {
                    let fitted = fit(tex.resolution_vec2(), icon);
                    egui::Image::new(tex).corner_radius(CornerRadius::same(6)).paint_at(ui, fitted);
                } else {
                    p.rect_filled(icon, CornerRadius::same(6), ZINC_800);
                    let letter = g.title.trim().chars().next().map(|c| c.to_uppercase().to_string()).unwrap_or_default();
                    p.text(icon.center(), egui::Align2::CENTER_CENTER, letter, FontId::proportional(28.0), EMERALD_LIGHT);
                }

                // Favourite star (its own click target, above the card).
                let star = Rect::from_min_size(rect.min + vec2(4.0, 4.0), vec2(20.0, 20.0));
                let star_resp = ui.interact(star, ui.scope_id().with(("fav", &identity)), Sense::click());
                let star_color = if g.favorite { EMERALD_LIGHT } else if star_resp.hovered() { ZINC_400 } else { ZINC_500 };
                paint_star(&p, star.center(), 7.0, g.favorite, star_color);
                if star_resp.clicked() {
                    toggle_fav = Some(i);
                }

                if playing.contains(&g.title.to_lowercase()) {
                    p.circle_filled(rect.right_top() + vec2(-12.0, 12.0), 4.5, EMERALD);
                }

                // Title, at most two lines.
                let mut job = egui::text::LayoutJob::simple(g.title.clone(), FontId::proportional(13.0), ZINC_100, CARD_W - 16.0);
                job.wrap.max_rows = 2;
                job.halign = Align::Center;
                let galley = ui.painter().layout_job(job);
                p.galley(pos2(rect.center().x, icon.bottom() + 8.0), galley, ZINC_100);

                let secs = index
                    .get(&identity)
                    .map(|e| e.total_seconds)
                    .unwrap_or(0)
                    .max(self.local_totals.get(&g.title.trim().to_lowercase()).copied().unwrap_or(0));
                p.text(pos2(rect.center().x, rect.bottom() - 28.0), egui::Align2::CENTER_CENTER, "Play Total", FontId::proportional(10.5), ZINC_500);
                p.text(pos2(rect.center().x, rect.bottom() - 14.0), egui::Align2::CENTER_CENTER, hours(secs), FontId::proportional(13.0), EMERALD_LIGHT);

                if resp.clicked() && !star_resp.clicked() {
                    open = Some(i);
                }
                resp.on_hover_text(&g.executable);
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
                        ui.add(egui::Image::new(tex).fit_to_exact_size(vec2(40.0, 40.0)).corner_radius(CornerRadius::same(4)));
                    }
                    ui.vertical(|ui| {
                        ui.label(RichText::new(&current_title).strong().size(16.0).color(ZINC_100));
                        if let Some(src) = &source {
                            ui.label(RichText::new(format!("Found in {src}")).small().color(ZINC_500));
                        }
                    });
                });
                ui.add_space(8.0);

                ui.label(RichText::new("Name").small().color(ZINC_500));
                ui.add(TextEdit::singleline(&mut edit.title).desired_width(f32::INFINITY));
                if edit.title.trim() != current_title.trim() && !edit.title.trim().is_empty() {
                    ui.label(
                        RichText::new("Your play history in the Cloud moves to the new name. If that game already exists there, the two are merged.")
                            .small()
                            .color(ZINC_400),
                    );
                }
                ui.add_space(6.0);

                ui.label(RichText::new("Executable").small().color(ZINC_500));
                ui.horizontal(|ui| {
                    ui.add(TextEdit::singleline(&mut edit.executable).desired_width(300.0));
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

        if self.visible
            && self.tab == Tab::Games
            && self.local_totals_at.is_none_or(|at| at.elapsed() > Duration::from_secs(15))
        {
            self.local_totals_at = Some(Instant::now());
            if let Ok(t) = self.db.local_totals() {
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

    fn settings_tab(&mut self, ui: &mut egui::Ui, status: &crate::state::Status) {
        card(ui, "Server", |ui| {
            grid(ui, "server_grid", |ui| {
                ui.label("API URL");
                ui.horizontal(|ui| {
                    ui.add(TextEdit::singleline(&mut self.settings.api_url).hint_text("https://your-app.laravel.cloud").desired_width(300.0));
                    if ui.button("Paste").clicked()
                        && let Some(text) = clipboard_text()
                    {
                        self.settings.api_url = text;
                    }
                });
                ui.end_row();
                ui.label("API Token");
                ui.horizontal(|ui| {
                    ui.add(
                        TextEdit::singleline(&mut self.settings.api_token)
                            .password(!self.show_token)
                            .hint_text("Paste the token from Tracker Setup")
                            .desired_width(300.0),
                    );
                    if ui.button("Paste").clicked()
                        && let Some(text) = clipboard_text()
                    {
                        self.settings.api_token = text;
                    }
                    ui.checkbox(&mut self.show_token, "Show");
                });
                ui.end_row();
            });

            ui.horizontal(|ui| {
                let testing = status.connection == ConnectionTest::Testing;
                if ui.add_enabled(!testing, egui::Button::new("Test Connection")).clicked() {
                    let shared = Arc::clone(&self.shared);
                    let (url, token) = (self.settings.api_url.clone(), self.settings.api_token.clone());
                    self.rt.spawn(sync::test_connection(shared, url, token));
                }
                match &status.connection {
                    ConnectionTest::Untested => {}
                    ConnectionTest::Testing => {
                        ui.spinner();
                    }
                    ConnectionTest::Ok(msg) => {
                        ui.label(RichText::new(msg).color(EMERALD));
                    }
                    ConnectionTest::Failed(msg) => {
                        ui.label(RichText::new(msg).color(RED));
                    }
                }
            });
        });

        card(ui, "Tracking", |ui| {
            ui.add(
                egui::Slider::new(&mut self.settings.poll_interval_secs, MIN_POLL_SECS..=MAX_POLL_SECS)
                    .text("seconds between process scans"),
            );
            ui.checkbox(&mut self.settings.launch_on_startup, "Launch on computer startup");
        });

        ui.horizontal(|ui| {
            if ui.add(primary_button("Save settings")).clicked() {
                self.save_settings();
            }
            if ui.button("Open data folder").clicked() {
                open_folder(&self.paths.dir);
            }
        });

        if let Some((ok, msg)) = &self.settings_msg {
            ui.label(RichText::new(msg).color(if *ok { EMERALD } else { RED }));
        }

        ui.add_space(8.0);
        ui.label(RichText::new(self.paths.dir.display().to_string()).small().color(ZINC_500));
    }

    fn save_settings(&mut self) {
        let url = self.settings.api_url.trim();
        if !url.is_empty() && !(url.starts_with("https://") || url.starts_with("http://")) {
            self.settings_msg = Some((false, "The API URL must start with https://".into()));
            return;
        }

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

        // X button: hide to tray instead of exiting.
        if ctx.input(|i| i.viewport().close_requested()) {
            ctx.send_viewport_cmd(ViewportCommand::CancelClose);
            ctx.send_viewport_cmd(ViewportCommand::Visible(false));
            self.visible = false;
        }

        let status = self.shared.status();
        self.refresh_tray_visual(&status);

        // Tick the live timer once a second, but only while someone can see it.
        if self.visible && (!status.active.is_empty() || status.sync.next_retry.is_some()) {
            ctx.request_repaint_after(Duration::from_secs(1));
        }
    }

    fn ui(&mut self, ui: &mut egui::Ui, _frame: &mut eframe::Frame) {
        let status = self.shared.status();

        egui::Panel::top("tabs")
            .frame(egui::Frame::new().fill(ZINC_950).inner_margin(egui::Margin::symmetric(16, 10)))
            .show(ui, |ui| {
                ui.horizontal(|ui| {
                    ui.label(RichText::new("Game Tracker").strong().size(16.0).color(ZINC_100));
                    ui.add_space(16.0);
                    ui.selectable_value(&mut self.tab, Tab::Status, "Status");
                    ui.selectable_value(&mut self.tab, Tab::Games, "Library");
                    ui.selectable_value(&mut self.tab, Tab::Settings, "Settings");
                });
            });

        egui::CentralPanel::default_margins()
            .frame(egui::Frame::new().fill(ZINC_950).inner_margin(16))
            .show(ui, |ui| {
                egui::ScrollArea::vertical().show(ui, |ui| match self.tab {
                    Tab::Status => self.status_tab(ui, &status),
                    Tab::Games => self.games_tab(ui, &status),
                    Tab::Settings => self.settings_tab(ui, &status),
                });
            });

        self.edit_modal(ui.ctx());
    }
}

/* ---------------------------------------------------------------------- helpers */

fn apply_theme(ctx: &egui::Context) {
    let mut v = egui::Visuals::dark();
    v.panel_fill = ZINC_950;
    v.window_fill = ZINC_900;
    v.extreme_bg_color = ZINC_900;
    v.faint_bg_color = ZINC_900;
    v.selection.bg_fill = EMERALD.linear_multiply(0.35);
    v.selection.stroke = Stroke::new(1.0, EMERALD_LIGHT);
    v.hyperlink_color = EMERALD_LIGHT;
    v.window_shadow = egui::Shadow::NONE;
    v.popup_shadow = egui::Shadow::NONE;
    for w in [&mut v.widgets.inactive, &mut v.widgets.hovered, &mut v.widgets.active, &mut v.widgets.open] {
        w.corner_radius = CornerRadius::same(4);
    }
    v.widgets.noninteractive.bg_stroke = Stroke::new(1.0, ZINC_800);
    v.widgets.inactive.bg_fill = ZINC_900;
    v.widgets.inactive.weak_bg_fill = ZINC_900;
    v.widgets.inactive.bg_stroke = Stroke::new(1.0, ZINC_800);
    v.widgets.hovered.bg_stroke = Stroke::new(1.0, ZINC_500);
    v.widgets.active.bg_stroke = Stroke::new(1.0, EMERALD);
    ctx.set_visuals(v);

    ctx.global_style_mut(|s| {
        s.spacing.item_spacing = egui::vec2(8.0, 8.0);
        s.spacing.button_padding = egui::vec2(10.0, 4.0);
    });
}

fn card(ui: &mut egui::Ui, title: &str, add: impl FnOnce(&mut egui::Ui)) {
    egui::Frame::new()
        .fill(ZINC_900)
        .stroke(Stroke::new(1.0, ZINC_800))
        .corner_radius(CornerRadius::same(6))
        .inner_margin(16)
        .show(ui, |ui| {
            ui.set_width(ui.available_width());
            ui.label(RichText::new(title).small().color(ZINC_500));
            ui.add_space(4.0);
            add(ui);
        });
    ui.add_space(12.0);
}

fn grid(ui: &mut egui::Ui, id: &str, add: impl FnOnce(&mut egui::Ui)) {
    egui::Grid::new(id).num_columns(2).spacing([12.0, 6.0]).show(ui, add);
}

fn kv(ui: &mut egui::Ui, key: &str, value: String) {
    ui.label(RichText::new(key).color(ZINC_400));
    ui.label(RichText::new(value).monospace());
    ui.end_row();
}

fn primary_button(text: &str) -> egui::Button<'_> {
    egui::Button::new(RichText::new(text).color(ZINC_950).strong()).fill(EMERALD)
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

/// Read the system clipboard directly. Ctrl+V works too; this backs up the Paste buttons.
fn clipboard_text() -> Option<String> {
    let text = arboard::Clipboard::new().ok()?.get_text().ok()?;
    let text = text.trim().to_string();
    (!text.is_empty()).then_some(text)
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
