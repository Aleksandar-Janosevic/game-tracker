//! On-disk configuration: `config.toml`, `games.toml`, `sessions.db` and `tracker.log`
//! all live in `%APPDATA%\GameTracker` (`~/.config/GameTracker` on Linux).

use std::fs::{self, OpenOptions};
use std::io::Write;
use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};

pub const APP_DIR_NAME: &str = "GameTracker";
pub const MIN_POLL_SECS: u64 = 2;
pub const MAX_POLL_SECS: u64 = 60;

#[derive(Debug, Clone)]
pub struct AppPaths {
    pub dir: PathBuf,
    pub config: PathBuf,
    pub games: PathBuf,
    pub db: PathBuf,
    pub lock: PathBuf,
    pub log: PathBuf,
}

impl AppPaths {
    pub fn resolve() -> std::io::Result<Self> {
        let base = directories::BaseDirs::new()
            .map(|d| d.config_dir().to_path_buf())
            .ok_or_else(|| std::io::Error::other("cannot locate the user config directory"))?;
        let dir = base.join(APP_DIR_NAME);
        fs::create_dir_all(&dir)?;

        Ok(Self {
            config: dir.join("config.toml"),
            games: dir.join("games.toml"),
            db: dir.join("sessions.db"),
            lock: dir.join("tracker.lock"),
            log: dir.join("tracker.log"),
            dir,
        })
    }
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq)]
#[serde(default)]
pub struct Config {
    /// Base URL of the Laravel app, e.g. `https://tracker.example.com`.
    pub api_url: String,
    /// Sanctum personal access token created on the web dashboard.
    pub api_token: String,
    /// How often running processes are scanned.
    pub poll_interval_secs: u64,
    /// How often an active session's end time is written to SQLite.
    pub checkpoint_interval_secs: u64,
    /// Mirrors the OS auto-start registration.
    pub launch_on_startup: bool,
}

impl Default for Config {
    fn default() -> Self {
        Self {
            api_url: String::new(),
            api_token: String::new(),
            poll_interval_secs: 5,
            checkpoint_interval_secs: 60,
            launch_on_startup: false,
        }
    }
}

impl Config {
    pub fn is_configured(&self) -> bool {
        !self.api_url.trim().is_empty() && !self.api_token.trim().is_empty()
    }

    /// `https://host/` -> `https://host/api/sessions`
    pub fn endpoint(&self, path: &str) -> String {
        format!("{}/api/{}", self.api_url.trim().trim_end_matches('/'), path.trim_start_matches('/'))
    }

    pub fn normalized(mut self) -> Self {
        self.api_url = self.api_url.trim().trim_end_matches('/').to_string();
        self.api_token = self.api_token.trim().to_string();
        self.poll_interval_secs = self.poll_interval_secs.clamp(MIN_POLL_SECS, MAX_POLL_SECS);
        self.checkpoint_interval_secs = self.checkpoint_interval_secs.clamp(15, 600);
        self
    }
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq, Default)]
pub struct TrackedGame {
    pub title: String,
    /// File name (`Hades.exe`) or a full path picked with "Browse .exe"; matching uses the file name.
    pub executable: String,
}

impl TrackedGame {
    /// Lower-case file name used to match running processes.
    pub fn match_key(&self) -> String {
        executable_key(&self.executable)
    }
}

pub fn executable_key(executable: &str) -> String {
    let trimmed = executable.trim();
    let name = trimmed.rsplit(['\\', '/']).next().unwrap_or(trimmed);
    name.to_lowercase()
}

#[derive(Debug, Clone, Serialize, Deserialize, Default)]
struct GamesFile {
    #[serde(default)]
    games: Vec<TrackedGame>,
}

pub fn load_config(path: &Path) -> Config {
    fs::read_to_string(path)
        .ok()
        .and_then(|s| toml::from_str::<Config>(&s).ok())
        .unwrap_or_default()
        .normalized()
}

pub fn save_config(path: &Path, config: &Config) -> std::io::Result<()> {
    let body = toml::to_string_pretty(config).map_err(std::io::Error::other)?;
    write_atomic(path, &body)
}

pub fn load_games(path: &Path) -> Vec<TrackedGame> {
    fs::read_to_string(path)
        .ok()
        .and_then(|s| toml::from_str::<GamesFile>(&s).ok())
        .map(|f| f.games)
        .unwrap_or_default()
        .into_iter()
        .filter(|g| !g.title.trim().is_empty() && !g.executable.trim().is_empty())
        .collect()
}

pub fn save_games(path: &Path, games: &[TrackedGame]) -> std::io::Result<()> {
    let body = toml::to_string_pretty(&GamesFile { games: games.to_vec() }).map_err(std::io::Error::other)?;
    write_atomic(path, &body)
}

/// Write to a sibling temp file and rename, so a crash never leaves a half-written file.
fn write_atomic(path: &Path, body: &str) -> std::io::Result<()> {
    let tmp = path.with_extension("tmp");
    {
        let mut f = fs::File::create(&tmp)?;
        f.write_all(body.as_bytes())?;
        f.sync_all()?;
    }
    fs::rename(tmp, path)
}

/// Tiny append-only log; the app has no console window.
pub fn log_line(paths: &AppPaths, message: impl AsRef<str>) {
    if fs::metadata(&paths.log).map(|m| m.len() > 1_000_000).unwrap_or(false) {
        let _ = fs::rename(&paths.log, paths.log.with_extension("log.old"));
    }
    if let Ok(mut f) = OpenOptions::new().create(true).append(true).open(&paths.log) {
        let _ = writeln!(f, "{} {}", chrono::Local::now().format("%Y-%m-%d %H:%M:%S"), message.as_ref());
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn executable_keys_ignore_path_and_case() {
        assert_eq!(executable_key(r"C:\Games\Hades\Hades.EXE"), "hades.exe");
        assert_eq!(executable_key("/opt/games/celeste"), "celeste");
        assert_eq!(executable_key("  Game.exe "), "game.exe");
    }

    #[test]
    fn endpoint_joins_cleanly() {
        let c = Config { api_url: "https://x.test/".into(), ..Default::default() };
        assert_eq!(c.endpoint("/sessions"), "https://x.test/api/sessions");
    }

    #[test]
    fn config_round_trips_and_clamps() {
        let c = Config { poll_interval_secs: 0, ..Default::default() }.normalized();
        assert_eq!(c.poll_interval_secs, MIN_POLL_SECS);
        let s = toml::to_string_pretty(&c).unwrap();
        assert_eq!(toml::from_str::<Config>(&s).unwrap(), c);
    }
}
