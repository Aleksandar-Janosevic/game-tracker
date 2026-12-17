//! The egui window: Status, Tracked Games and Settings tabs.
//!
//! Closing the window (X) only hides it; the tracker keeps running in the tray.
//! Only Tray -> Quit ends the process.

use std::sync::Arc;
use std::sync::mpsc::{Receiver, Sender};
use std::time::Duration;

use eframe::egui::{
    self, Align, Color32, CornerRadius, Layout, RichText, Stroke, TextEdit, ViewportCommand,
};
use tokio::runtime::Handle;
use tokio::sync::mpsc::UnboundedSender;

use crate::autostart;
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
const AMBER: Color32 = Color32::from_rgb(245, 158, 11);
const EMERALD: Color32 = Color32::from_rgb(16, 185, 129);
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
}

pub struct TrackerApp {
    shared: Arc<Shared>,
    paths: AppPaths,
    rt: Handle,
    ch: Channels,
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
            tray,
            tray_visual: None,
            tab: if first_run { Tab::Settings } else { Tab::Status },
            visible: start_visible,
            new_game: TrackedGame::default(),
            processes: Vec::new(),
            games_msg: None,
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
                ui.label(RichText::new("Tracking is paused").color(AMBER));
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
                (SyncPhase::Syncing, _) => (AMBER, "Syncing…".to_string()),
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
        self.discovery_card(ui, status);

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

        card(ui, "Tracked games", |ui| {
            if self.games_draft.is_empty() {
                ui.label(RichText::new("No games yet. Add one above.").color(ZINC_400));
                return;
            }

            let mut remove = None;
            let mut changed = false;
            egui::ScrollArea::vertical().max_height(260.0).show(ui, |ui| {
                grid(ui, "games_grid", |ui| {
                    ui.label(RichText::new("Title").color(ZINC_500));
                    ui.label(RichText::new("Executable").color(ZINC_500));
                    ui.label("");
                    ui.end_row();
                    for (i, game) in self.games_draft.iter_mut().enumerate() {
                        changed |= ui.add(TextEdit::singleline(&mut game.title).desired_width(180.0)).lost_focus();
                        let exe = ui.add(TextEdit::singleline(&mut game.executable).desired_width(220.0));
                        changed |= exe.lost_focus();
                        if let Some(dir) = &game.install_dir {
                            exe.on_hover_text(format!(
                                "{}\nAny program running from this folder counts as {}.",
                                dir, game.title
                            ));
                        }
                        if ui.add(egui::Button::new(RichText::new("Remove").color(RED))).clicked() {
                            remove = Some(i);
                        }
                        ui.end_row();
                    }
                });
            });

            if let Some(i) = remove {
                let game = self.games_draft.remove(i);
                // Found games stay removed: remember them so the next scan skips them.
                if game.source.is_some() && !self.ignored.contains(&game.identity()) {
                    self.ignored.push(game.identity());
                }
                changed = true;
            }
            if changed {
                self.save_games();
            }
        });

        if let Some((ok, msg)) = &self.games_msg {
            ui.label(RichText::new(msg).color(if *ok { EMERALD } else { RED }));
        }
    }

    fn save_games(&mut self) {
        let games: Vec<TrackedGame> = self
            .games_draft
            .iter()
            .filter(|g| !g.title.trim().is_empty() && !executable_key(&g.executable).is_empty())
            .cloned()
            .collect();

        let lib = GameLibrary { games: games.clone(), ignored: self.ignored.clone() };
        match save_games(&self.paths.games, &lib) {
            Ok(()) => {
                self.shared.set_games(games);
                let _ = self.ch.tracker_tx.send(TrackerCmd::Reload);
                self.games_msg = Some((true, "Saved.".into()));
            }
            Err(e) => self.games_msg = Some((false, format!("Could not save games.toml: {e}"))),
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
                    ui.selectable_value(&mut self.tab, Tab::Games, "Tracked Games");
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
    }
}

/* ---------------------------------------------------------------------- helpers */

fn apply_theme(ctx: &egui::Context) {
    let mut v = egui::Visuals::dark();
    v.panel_fill = ZINC_950;
    v.window_fill = ZINC_900;
    v.extreme_bg_color = ZINC_900;
    v.faint_bg_color = ZINC_900;
    v.selection.bg_fill = AMBER.linear_multiply(0.35);
    v.selection.stroke = Stroke::new(1.0, AMBER);
    v.hyperlink_color = AMBER;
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
    v.widgets.active.bg_stroke = Stroke::new(1.0, AMBER);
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
    egui::Button::new(RichText::new(text).color(ZINC_950).strong()).fill(AMBER)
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
        assert_eq!(guess_title("hades_ii.exe"), "Hades Ii");
        assert_eq!(guess_title(r"C:\Games\Celeste.exe"), "Celeste");
    }
}
