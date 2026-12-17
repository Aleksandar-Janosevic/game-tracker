//! Process watcher. Runs on its own OS thread because `sysinfo` scans and SQLite writes block.
//!
//! * polls running processes every `poll_interval_secs` (default 5s)
//! * inserts a session row when a tracked game appears
//! * checkpoints `ended_at` / `duration_seconds` every `checkpoint_interval_secs` (default 60s)
//! * finishes the row when the game exits and pokes the sync task, which uploads it
//! * treats a long gap between polls (sleep / hibernate) as the end of every active session

use std::collections::HashMap;
use std::sync::Arc;
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender};
use std::time::{Duration, Instant};

use sysinfo::{ProcessRefreshKind, ProcessesToUpdate, System, UpdateKind};
use tokio::sync::mpsc::UnboundedSender;

use crate::config::{AppPaths, TrackedGame, log_line};
use crate::discovery::{is_helper_exe, is_within, normalize_dir};
use crate::db::{Db, SessionRow};
use crate::state::{ActiveSession, Shared, now_unix};
use crate::sync::SyncTrigger;

/// Sessions shorter than this (accidental launches, crashes on start) are discarded.
pub const MIN_SESSION_SECS: i64 = 30;

pub enum TrackerCmd {
    SetPaused(bool),
    /// Games list or intervals changed; re-read them from `Shared`.
    Reload,
    /// Close every active session, then acknowledge so the process can exit.
    Shutdown(Sender<()>),
}

struct Running {
    row: SessionRow,
    last_seen: i64,
    last_checkpoint: i64,
}

pub struct Tracker {
    shared: Arc<Shared>,
    db: Arc<Db>,
    paths: AppPaths,
    sync_tx: UnboundedSender<SyncTrigger>,
    system: System,
    running: HashMap<String, Running>,
    last_poll: Option<i64>,
}

impl Tracker {
    pub fn spawn(
        shared: Arc<Shared>,
        db: Arc<Db>,
        paths: AppPaths,
        sync_tx: UnboundedSender<SyncTrigger>,
        rx: Receiver<TrackerCmd>,
    ) -> std::thread::JoinHandle<()> {
        std::thread::Builder::new()
            .name("tracker".into())
            .spawn(move || {
                let system = match System::new() {
                    Ok(system) => system,
                    Err(e) => {
                        log_line(&paths, format!("process scanning unavailable: {e:?}"));
                        return;
                    }
                };
                let mut tracker = Tracker {
                    shared,
                    db,
                    paths,
                    sync_tx,
                    system,
                    running: HashMap::new(),
                    last_poll: None,
                };
                tracker.run(rx);
            })
            .expect("spawn tracker thread")
    }

    fn run(&mut self, rx: Receiver<TrackerCmd>) {
        let mut next_poll = Instant::now();

        loop {
            let timeout = next_poll.saturating_duration_since(Instant::now());

            match rx.recv_timeout(timeout) {
                Ok(TrackerCmd::SetPaused(paused)) => {
                    if paused {
                        self.finish_all(now_unix());
                        self.last_poll = None;
                    }
                    self.shared.set_paused(paused);
                    self.publish();
                    continue;
                }
                Ok(TrackerCmd::Reload) => {
                    // A game removed from the list ends its session on the next poll.
                    next_poll = Instant::now();
                    continue;
                }
                Ok(TrackerCmd::Shutdown(ack)) => {
                    self.finish_all(now_unix());
                    let _ = ack.send(());
                    return;
                }
                Err(RecvTimeoutError::Disconnected) => {
                    self.finish_all(now_unix());
                    return;
                }
                Err(RecvTimeoutError::Timeout) => {}
            }

            let poll = Duration::from_secs(self.shared.config().poll_interval_secs);
            next_poll = Instant::now() + poll;

            if !self.shared.is_paused() {
                self.poll(poll.as_secs() as i64);
            }
        }
    }

    fn poll(&mut self, poll_secs: i64) {
        let now = now_unix();
        let config = self.shared.config();

        // The machine slept or hibernated: the wall clock jumped while we were frozen.
        // Close sessions at the moment we last saw the game; a still-running game simply
        // starts a fresh session below.
        let gap_limit = (poll_secs * 3).max(30);
        if let Some(prev) = self.last_poll
            && now - prev > gap_limit
        {
            log_line(&self.paths, format!("clock gap of {}s detected, closing active sessions", now - prev));
            let keys: Vec<String> = self.running.keys().cloned().collect();
            for key in keys {
                let end = self.running[&key].last_seen;
                self.finish(&key, end);
            }
        }
        self.last_poll = Some(now);

        let games = self.shared.games();
        let present = self.scan(&games);

        for game in &games {
            let key = game.identity();
            let Some(process_exe) = present.get(&key) else {
                continue;
            };

            match self.running.get_mut(&key) {
                Some(run) => {
                    run.last_seen = now;
                    if now - run.last_checkpoint >= config.checkpoint_interval_secs as i64 {
                        let duration = now - run.row.started_at;
                        if let Err(e) = self.db.checkpoint(&run.row.session_uuid, now, duration) {
                            log_line(&self.paths, format!("checkpoint failed: {e}"));
                        }
                        run.last_checkpoint = now;
                    }
                }
                None => self.start(game, key, process_exe.clone(), now),
            }
        }

        let ended: Vec<String> = self
            .running
            .keys()
            .filter(|k| !present.contains_key(*k) || !games.iter().any(|g| &g.identity() == *k))
            .cloned()
            .collect();
        for key in ended {
            self.finish(&key, now);
        }

        self.publish();
    }

    /// Tracked games that are running now: game identity -> executable name of the matching process.
    fn scan(&mut self, games: &[TrackedGame]) -> HashMap<String, String> {
        if games.is_empty() {
            return HashMap::new();
        }

        refresh_processes(&mut self.system);
        let processes: Vec<ProcessInfo> = self.system.processes().values().map(ProcessInfo::from).collect();

        games
            .iter()
            .filter_map(|g| match_game(g, &processes).map(|exe| (g.identity(), exe)))
            .collect()
    }

    fn start(&mut self, game: &TrackedGame, key: String, process_exe: String, now: i64) {
        let row = SessionRow {
            session_uuid: uuid::Uuid::new_v4().to_string(),
            title: game.title.trim().to_string(),
            executable: process_exe,
            started_at: now,
            ended_at: now,
            duration_seconds: 0,
        };

        if let Err(e) = self.db.insert_active(&row) {
            log_line(&self.paths, format!("could not record start of {}: {e}", row.title));
            return;
        }

        log_line(&self.paths, format!("started {} ({})", row.title, row.session_uuid));
        self.running.insert(key, Running { row, last_seen: now, last_checkpoint: now });
    }

    fn finish(&mut self, key: &str, ended_at: i64) {
        let Some(run) = self.running.remove(key) else { return };
        let ended_at = ended_at.max(run.row.started_at);
        let duration = ended_at - run.row.started_at;
        let uuid = &run.row.session_uuid;

        let result = if duration < MIN_SESSION_SECS {
            self.db.delete(uuid)
        } else {
            self.db.finish(uuid, ended_at, duration)
        };

        match result {
            Ok(()) if duration >= MIN_SESSION_SECS => {
                log_line(&self.paths, format!("finished {} after {duration}s", run.row.title));
                let _ = self.sync_tx.send(SyncTrigger::SessionFinished);
            }
            Ok(()) => {}
            Err(e) => log_line(&self.paths, format!("could not finish {}: {e}", run.row.title)),
        }
    }

    fn finish_all(&mut self, ended_at: i64) {
        let keys: Vec<String> = self.running.keys().cloned().collect();
        for key in keys {
            self.finish(&key, ended_at);
        }
    }

    fn publish(&self) {
        let mut active: Vec<ActiveSession> = self
            .running
            .values()
            .map(|r| ActiveSession {
                session_uuid: r.row.session_uuid.clone(),
                title: r.row.title.clone(),
                executable: r.row.executable.clone(),
                started_at: r.row.started_at,
            })
            .collect();
        active.sort_by_key(|a| a.started_at);
        let queue = self.db.counts().unwrap_or_default();

        self.shared.update_status(|s| {
            s.active = active;
            s.queue = queue;
        });
    }
}

fn refresh_processes(system: &mut System) {
    // Exe paths are read once per process (OnlyIfNotSet) and power install-folder matching.
    let kind = ProcessRefreshKind::nothing().with_exe(UpdateKind::OnlyIfNotSet);
    system.refresh_processes_specifics(ProcessesToUpdate::All, true, kind);
}

/// What the matcher needs from a process, all lower-case.
#[derive(Debug, Clone)]
pub struct ProcessInfo {
    /// Process name (truncated to 15 chars on Linux).
    pub name: String,
    /// File name of the executable, when the path is readable.
    pub exe_file: Option<String>,
    /// Normalized folder containing the executable.
    pub exe_dir: Option<String>,
}

impl From<&sysinfo::Process> for ProcessInfo {
    fn from(p: &sysinfo::Process) -> Self {
        let exe = p.exe();
        Self {
            name: p.name().to_string_lossy().to_lowercase(),
            exe_file: exe.and_then(|e| e.file_name()).map(|n| n.to_string_lossy().to_lowercase()),
            exe_dir: exe.and_then(|e| e.parent()).map(|d| normalize_dir(&d.to_string_lossy())),
        }
    }
}

/// The executable name of the first process that belongs to `game`, if any.
///
/// A process belongs to a game when its name or file name equals the game's executable, or,
/// for games with a known install folder, when it runs from inside that folder (helpers such as
/// crash reporters excluded). Folder matching catches launchers and Unreal `-Shipping` children.
pub fn match_game(game: &TrackedGame, processes: &[ProcessInfo]) -> Option<String> {
    let key = game.match_key();
    let dir = game.dir_key();

    processes.iter().find_map(|p| {
        let file = p.exe_file.clone().unwrap_or_else(|| p.name.clone());
        if p.name == key || p.exe_file.as_deref() == Some(key.as_str()) {
            return Some(file);
        }
        let dir = dir.as_deref()?;
        let pdir = p.exe_dir.as_deref()?;
        ((pdir == dir || is_within(pdir, dir)) && !is_helper_exe(&file)).then_some(file)
    })
}

/// Sorted, de-duplicated process names for the "Pick from Running Processes" dropdown.
pub fn running_process_names() -> Vec<String> {
    let Ok(mut system) = System::new() else {
        return Vec::new();
    };
    refresh_processes(&mut system);

    let mut names: Vec<String> = system
        .processes()
        .values()
        .map(|p| {
            p.exe()
                .and_then(|e| e.file_name())
                .map(|n| n.to_string_lossy().into_owned())
                .unwrap_or_else(|| p.name().to_string_lossy().into_owned())
        })
        .filter(|n| !n.is_empty())
        .filter(|n| !cfg!(windows) || n.to_lowercase().ends_with(".exe"))
        .collect();

    names.sort_by_key(|n| n.to_lowercase());
    names.dedup_by(|a, b| a.eq_ignore_ascii_case(b));
    names
}

#[cfg(test)]
mod tests {
    use super::*;

    fn proc(name: &str, path: Option<&str>) -> ProcessInfo {
        let path = path.map(std::path::Path::new);
        ProcessInfo {
            name: name.to_lowercase(),
            exe_file: path.and_then(|p| p.file_name()).map(|n| n.to_string_lossy().to_lowercase()),
            exe_dir: path.and_then(|p| p.parent()).map(|d| normalize_dir(&d.to_string_lossy())),
        }
    }

    #[test]
    fn matches_by_name_or_install_folder() {
        let manual = TrackedGame { title: "Hades".into(), executable: "Hades.exe".into(), ..Default::default() };
        let found = TrackedGame {
            title: "Hollow Quest".into(),
            executable: "/games/Hollow Quest/HollowQuest.exe".into(),
            install_dir: Some("/games/Hollow Quest".into()),
            source: Some("Game folder".into()),
            ..Default::default()
        };

        let procs = vec![
            proc("explorer.exe", Some("/windows/explorer.exe")),
            proc("HollowQuest-Win", Some("/games/Hollow Quest/Bin/Win64/HollowQuest-Win64-Shipping.exe")),
        ];
        assert_eq!(match_game(&manual, &procs), None);
        assert_eq!(match_game(&found, &procs).as_deref(), Some("hollowquest-win64-shipping.exe"));

        // A crash reporter left in the folder does not keep the session alive.
        let crash = vec![proc("CrashReporter", Some("/games/Hollow Quest/CrashReporter.exe"))];
        assert_eq!(match_game(&found, &crash), None);

        // A sibling folder with a shared prefix is not the same game.
        let sibling = vec![proc("x", Some("/games/Hollow Quest 2/x.exe"))];
        assert_eq!(match_game(&found, &sibling), None);

        let hades = vec![proc("Hades.exe", None)];
        assert_eq!(match_game(&manual, &hades).as_deref(), Some("hades.exe"));
    }
}
