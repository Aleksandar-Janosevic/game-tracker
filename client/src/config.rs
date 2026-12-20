//! On-disk configuration: `config.toml`, `games.toml`, `sessions.db` and `tracker.log`
//! all live in `%APPDATA%\GameTracker` (`~/.config/GameTracker` on Linux).

use std::fs::{self, OpenOptions};
use std::io::Write;
use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};

pub const APP_DIR_NAME: &str = "GameTracker";
/// The Laravel Cloud app every tracker talks to. Only the token is configurable.
pub const API_URL: &str = "https://game-tracker-production-pg7uia.laravel.cloud";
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
    /// Sanctum personal access token created on the web dashboard.
    pub api_token: String,
    /// How often running processes are scanned.
    pub poll_interval_secs: u64,
    /// How often an active session's end time is written to SQLite.
    pub checkpoint_interval_secs: u64,
    /// Mirrors the OS auto-start registration.
    pub launch_on_startup: bool,
    /// Scan for installed games at startup and add new ones automatically.
    pub auto_discover: bool,
}

impl Default for Config {
    fn default() -> Self {
        Self {
            api_token: String::new(),
            poll_interval_secs: 5,
            checkpoint_interval_secs: 60,
            launch_on_startup: false,
            auto_discover: true,
        }
    }
}

impl Config {
    pub fn is_configured(&self) -> bool {
        !self.api_token.trim().is_empty()
    }

    /// `sessions` -> `https://<API_URL>/api/sessions`
    pub fn endpoint(&self, path: &str) -> String {
        endpoint_for(&api_base(), path)
    }

    pub fn normalized(mut self) -> Self {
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
    /// Install folder. When set, any process running from inside it counts as this game,
    /// so launchers and `*-Shipping.exe` child processes are recognised too.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub install_dir: Option<String>,
    /// Where the game was found ("Epic Games", "GOG", ...). None when added by hand.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub source: Option<String>,
    /// Starred in the library grid (sorted first). Local only.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub favorite: bool,
    /// Set when the user renamed the game and the Cloud still knows it by this old title.
    /// Cleared once the rename has been pushed to the server.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub server_title: Option<String>,
}

impl TrackedGame {
    /// Lower-case file name used to match running processes.
    pub fn match_key(&self) -> String {
        executable_key(&self.executable)
    }

    /// Normalized install folder, if any.
    pub fn dir_key(&self) -> Option<String> {
        self.install_dir
            .as_deref()
            .map(crate::discovery::normalize_dir)
            .filter(|d| d.len() > 3) // never a bare drive like "c:"
    }

    /// The old title the server still uses, if a rename has not been pushed yet.
    pub fn pending_rename(&self) -> Option<&str> {
        self.server_title.as_deref().filter(|old| old.trim() != self.title.trim())
    }

    /// Stable identity: install folder when known, otherwise the executable name.
    pub fn identity(&self) -> String {
        self.dir_key().unwrap_or_else(|| self.match_key())
    }
}

/// The server base URL. Debug builds can point at a local server with `GAME_TRACKER_API_URL`;
/// release builds always use [`API_URL`].
pub fn api_base() -> String {
    #[cfg(debug_assertions)]
    if let Ok(url) = std::env::var("GAME_TRACKER_API_URL")
        && !url.trim().is_empty()
    {
        return url.trim().trim_end_matches('/').to_string();
    }
    API_URL.to_string()
}

fn endpoint_for(base: &str, path: &str) -> String {
    format!("{}/api/{}", base.trim_end_matches('/'), path.trim_start_matches('/'))
}

pub fn executable_key(executable: &str) -> String {
    let trimmed = executable.trim();
    let name = trimmed.rsplit(['\\', '/']).next().unwrap_or(trimmed);
    name.to_lowercase()
}

#[derive(Debug, Clone, Serialize, Deserialize, Default, PartialEq, Eq)]
pub struct GameLibrary {
    #[serde(default)]
    pub games: Vec<TrackedGame>,
    /// Identities of discovered games the user removed, so discovery does not re-add them.
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub ignored: Vec<String>,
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

pub fn load_games(path: &Path) -> GameLibrary {
    let mut lib = fs::read_to_string(path)
        .ok()
        .and_then(|s| toml::from_str::<GameLibrary>(&s).ok())
        .unwrap_or_default();
    lib.games.retain(|g| !g.title.trim().is_empty() && !g.executable.trim().is_empty());
    lib
}

pub fn save_games(path: &Path, lib: &GameLibrary) -> std::io::Result<()> {
    let body = toml::to_string_pretty(lib).map_err(std::io::Error::other)?;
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
        assert_eq!(endpoint_for("https://x.test/", "/sessions"), "https://x.test/api/sessions");
        assert!(API_URL.starts_with("https://") && !API_URL.ends_with('/'));
    }

    #[test]
    fn old_games_toml_still_loads_and_identity_prefers_folder() {
        let lib: GameLibrary = toml::from_str("[[games]]\ntitle = \"Hades\"\nexecutable = \"Hades.exe\"\n").unwrap();
        assert_eq!(lib.games[0].identity(), "hades.exe");
        let g = TrackedGame { install_dir: Some(r"D:\Games\Hades\".into()), ..lib.games[0].clone() };
        assert_eq!(g.identity(), "d:/games/hades");
    }

    #[test]
    fn config_round_trips_and_clamps() {
        let c = Config { poll_interval_secs: 0, ..Default::default() }.normalized();
        assert_eq!(c.poll_interval_secs, MIN_POLL_SECS);
        let s = toml::to_string_pretty(&c).unwrap();
        assert_eq!(toml::from_str::<Config>(&s).unwrap(), c);
    }

    #[test]
    fn old_config_with_api_url_still_loads() {
        let c: Config = toml::from_str("api_url = \"https://old.test\"\napi_token = \"1|abc\"\n").unwrap();
        assert_eq!(c.api_token, "1|abc");
        assert!(c.is_configured());
    }
}
