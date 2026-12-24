//! Library artwork and totals, fetched through the Laravel backend.
//!
//! The SteamGridDB API key lives only on the server. The tracker asks `POST /api/games/lookup`
//! for each tracked game's icon/cover URLs and this user's playtime, then downloads the images
//! from SteamGridDB's public CDN once and keeps them in `%APPDATA%\GameTracker\art`.
//! The same task also pushes pending renames (`/api/games/rename`) and history deletions
//! (`/api/games/forget`).
//!
//! The server is contacted at startup, after the game list changes, after a rename/remove,
//! after sessions were uploaded (the backend is awake then anyway), and on "Sync now".
//! Never on its own while a game runs.

use std::collections::HashMap;
use std::path::PathBuf;
use std::sync::Arc;
use std::time::Duration;

use eframe::egui::ColorImage;
use serde::{Deserialize, Serialize};
use tokio::sync::mpsc::UnboundedReceiver;

use crate::config::{AppPaths, Config, TrackedGame, log_line};
use crate::state::{Shared, now_unix};

/// Requests per lookup call (the server caps it at 25).
const LOOKUP_BATCH: usize = 20;
/// Long side of the decoded thumbnails; larger images are downscaled once on load.
/// Big enough for the 2:3 cover cards on a 150% display.
pub const THUMB_PX: u32 = 256;
/// Refresh totals and artwork at most this often without a specific trigger.
const STALE_AFTER_SECS: i64 = 6 * 3600;

#[derive(Debug, Clone)]
pub enum LibraryTrigger {
    /// Refresh if stale or if games are missing from the index.
    Refresh,
    /// Refresh now (new upload, rename, games changed).
    Force,
    /// Delete this user's history for a game on the server.
    Forget { title: String, executable: String },
}

/// What the server told us about a tracked game. Keyed by `TrackedGame::identity()`.
#[derive(Debug, Clone, Default, Serialize, Deserialize, PartialEq)]
pub struct ArtEntry {
    pub slug: String,
    pub server_title: String,
    pub icon_url: Option<String>,
    pub cover_url: Option<String>,
    pub total_seconds: i64,
    pub sessions_count: i64,
    /// File name inside the art folder, once downloaded.
    pub image_file: Option<String>,
    pub fetched_at: i64,
}

/// Result of a rename pushed to the server, applied by the UI thread to games.toml.
#[derive(Debug, Clone)]
pub struct RenameDone {
    pub identity: String,
    /// The title the server now has for this user's sessions.
    pub title: String,
}

#[derive(Serialize)]
struct LookupItem<'a> {
    title: &'a str,
    executable: &'a str,
}

#[derive(Deserialize)]
struct LookupResponse {
    data: Vec<LookupRow>,
}

#[derive(Deserialize)]
struct LookupRow {
    game: ServerGame,
    total_seconds: i64,
    sessions_count: i64,
}

#[derive(Deserialize)]
struct ServerGame {
    slug: String,
    title: String,
    icon_url: Option<String>,
    cover_url: Option<String>,
}

impl ArtEntry {
    /// The library shows 2:3 covers like the web app; the square icon is the fallback.
    pub fn art_url(&self) -> Option<&str> {
        self.cover_url.as_deref().or(self.icon_url.as_deref())
    }

    /// The file this entry's artwork should be stored in. Old cached icons have a different
    /// name, so they are downloaded again as covers.
    fn expected_file(&self) -> Option<String> {
        self.art_url().map(|url| image_file_name(&self.slug, url, self.cover_url.is_some()))
    }

    fn has_current_file(&self) -> bool {
        self.image_file.is_some() && self.image_file == self.expected_file()
    }
}

pub fn art_dir(paths: &AppPaths) -> PathBuf {
    paths.dir.join("art")
}

fn index_path(paths: &AppPaths) -> PathBuf {
    art_dir(paths).join("index.json")
}

pub fn load_index(paths: &AppPaths) -> HashMap<String, ArtEntry> {
    std::fs::read_to_string(index_path(paths))
        .ok()
        .and_then(|s| serde_json::from_str(&s).ok())
        .unwrap_or_default()
}

fn save_index(paths: &AppPaths, index: &HashMap<String, ArtEntry>) {
    let _ = std::fs::create_dir_all(art_dir(paths));
    if let Ok(body) = serde_json::to_string_pretty(index) {
        let tmp = index_path(paths).with_extension("tmp");
        if std::fs::write(&tmp, body).is_ok() {
            let _ = std::fs::rename(tmp, index_path(paths));
        }
    }
}

/// Decode cached images for every entry that has one, without touching the network.
pub fn load_cached_images(paths: &AppPaths, index: &HashMap<String, ArtEntry>) -> HashMap<String, Arc<ColorImage>> {
    index
        .iter()
        .filter(|(_, e)| e.has_current_file())
        .filter_map(|(id, e)| {
            let file = art_dir(paths).join(e.image_file.as_ref()?);
            Some((id.clone(), Arc::new(decode_thumb(&std::fs::read(file).ok()?)?)))
        })
        .collect()
}

/// Decode PNG/JPEG/WebP bytes into a thumbnail no larger than THUMB_PX on its long side.
pub fn decode_thumb(bytes: &[u8]) -> Option<ColorImage> {
    let img = image::load_from_memory(bytes).ok()?;
    let img = if img.width().max(img.height()) > THUMB_PX {
        img.thumbnail(THUMB_PX, THUMB_PX)
    } else {
        img
    };
    let rgba = img.to_rgba8();
    Some(ColorImage::from_rgba_unmultiplied([rgba.width() as usize, rgba.height() as usize], rgba.as_raw()))
}

/// Only fetch images from SteamGridDB over HTTPS, never an arbitrary URL from a response.
pub fn is_allowed_image_url(url: &str) -> bool {
    let Some(rest) = url.strip_prefix("https://") else { return false };
    let host = rest.split(['/', '?', '#']).next().unwrap_or("").to_lowercase();
    !host.contains(':') && (host == "steamgriddb.com" || host.ends_with(".steamgriddb.com"))
}

fn image_file_name(slug: &str, url: &str, cover: bool) -> String {
    let ext = url.rsplit('.').next().filter(|e| e.len() <= 4 && e.chars().all(|c| c.is_ascii_alphanumeric())).unwrap_or("img");
    let safe: String = slug.chars().filter(|c| c.is_ascii_alphanumeric() || *c == '-').take(80).collect();
    let kind = if cover { "cover" } else { "icon" };
    format!("{safe}-{kind}.{}", ext.to_lowercase())
}

pub async fn run(shared: Arc<Shared>, paths: AppPaths, mut rx: UnboundedReceiver<LibraryTrigger>) {
    let client = crate::sync::http_client();

    while let Some(first) = rx.recv().await {
        // Collect a burst of triggers into one pass.
        let mut triggers = vec![first];
        tokio::time::sleep(Duration::from_millis(300)).await;
        while let Ok(t) = rx.try_recv() {
            triggers.push(t);
        }

        let config = shared.config();
        if !config.is_configured() {
            continue;
        }

        for t in &triggers {
            if let LibraryTrigger::Forget { title, executable } = t {
                let msg = match forget(&client, &config, title, executable).await {
                    Ok(n) => format!("Deleted {n} session(s) of {title} from the Cloud."),
                    Err(e) => format!("Could not delete {title} from the Cloud: {e}"),
                };
                log_line(&paths, &msg);
                shared.set_library_message(msg);
            }
        }

        let force = triggers.iter().any(|t| matches!(t, LibraryTrigger::Force));
        if let Err(e) = refresh(&client, &shared, &paths, &config, force).await {
            log_line(&paths, format!("library refresh failed: {e}"));
        }
    }
}

async fn refresh(client: &reqwest::Client, shared: &Shared, paths: &AppPaths, config: &Config, force: bool) -> Result<(), String> {
    let games = shared.games();
    let mut index = shared.art_index();

    // 1. Push renames the server has not seen yet.
    for g in games.iter().filter(|g| g.pending_rename().is_some()) {
        let old = g.pending_rename().unwrap_or_default();
        match rename(client, config, old, &g.executable, &g.title).await {
            Ok(title) => {
                index.remove(&g.identity());
                shared.push_rename_done(RenameDone { identity: g.identity(), title });
            }
            Err(e) => log_line(paths, format!("rename {old} -> {} failed: {e}", g.title)),
        }
    }

    // 2. Look up artwork and totals for games that are new or stale.
    let now = now_unix();
    let todo: Vec<&TrackedGame> = games
        .iter()
        .filter(|g| force || index.get(&g.identity()).is_none_or(|e| now - e.fetched_at > STALE_AFTER_SECS))
        .collect();

    for chunk in todo.chunks(LOOKUP_BATCH) {
        let items: Vec<LookupItem> = chunk
            .iter()
            .map(|g| LookupItem { title: g.title.trim(), executable: &g.executable })
            .collect();
        let rows = lookup(client, config, &items).await?;

        for (g, row) in chunk.iter().zip(rows) {
            let prev = index.remove(&g.identity()).unwrap_or_default();
            // Keep the cached file unless the artwork URL changed.
            let keep_file = prev
                .image_file
                .clone()
                .filter(|_| prev.has_current_file() && prev.icon_url == row.game.icon_url && prev.cover_url == row.game.cover_url);
            index.insert(
                g.identity(),
                ArtEntry {
                    slug: row.game.slug,
                    server_title: row.game.title,
                    icon_url: row.game.icon_url,
                    cover_url: row.game.cover_url,
                    total_seconds: row.total_seconds,
                    sessions_count: row.sessions_count,
                    image_file: keep_file,
                    fetched_at: now,
                },
            );
        }
        shared.set_art_index(index.clone());
    }

    // 3. Download images that are not on disk yet.
    let dir = art_dir(paths);
    let _ = std::fs::create_dir_all(&dir);
    for (id, entry) in index.iter_mut() {
        let has_file = entry.has_current_file() && entry.image_file.as_ref().is_some_and(|f| dir.join(f).exists());
        if has_file {
            continue;
        }
        let (Some(url), Some(name)) = (entry.art_url().map(str::to_string), entry.expected_file()) else { continue };
        if !is_allowed_image_url(&url) {
            continue;
        }
        match download(client, &url).await {
            Ok(bytes) => {
                if let Some(img) = decode_thumb(&bytes) {
                    if std::fs::write(dir.join(&name), &bytes).is_ok() {
                        entry.image_file = Some(name);
                    }
                    shared.put_image(id.clone(), Arc::new(img));
                }
            }
            Err(e) => log_line(paths, format!("artwork download failed for {}: {e}", entry.slug)),
        }
    }

    save_index(paths, &index);
    shared.set_art_index(index);
    Ok(())
}

async fn post_json<T: for<'de> Deserialize<'de>>(client: &reqwest::Client, config: &Config, path: &str, body: &impl Serialize) -> Result<T, String> {
    let r = client
        .post(config.endpoint(path))
        .bearer_auth(&config.api_token)
        .header(reqwest::header::ACCEPT, "application/json")
        .json(body)
        .send()
        .await
        .map_err(|e| e.to_string())?;
    if !r.status().is_success() {
        return Err(format!("HTTP {}", r.status().as_u16()));
    }
    r.json::<T>().await.map_err(|e| e.to_string())
}

async fn lookup(client: &reqwest::Client, config: &Config, items: &[LookupItem<'_>]) -> Result<Vec<LookupRow>, String> {
    let res: LookupResponse = post_json(client, config, "games/lookup", &serde_json::json!({ "games": items })).await?;
    if res.data.len() != items.len() {
        return Err("lookup returned a different number of games".into());
    }
    Ok(res.data)
}

async fn rename(client: &reqwest::Client, config: &Config, old: &str, executable: &str, new: &str) -> Result<String, String> {
    #[derive(Deserialize)]
    struct R {
        game: ServerGame,
    }
    let r: R = post_json(client, config, "games/rename", &serde_json::json!({ "title": old, "executable": executable, "new_title": new })).await?;
    Ok(r.game.title)
}

async fn forget(client: &reqwest::Client, config: &Config, title: &str, executable: &str) -> Result<i64, String> {
    #[derive(Deserialize)]
    struct R {
        deleted_sessions: i64,
    }
    let r: R = post_json(client, config, "games/forget", &serde_json::json!({ "title": title, "executable": executable })).await?;
    Ok(r.deleted_sessions)
}

async fn download(client: &reqwest::Client, url: &str) -> Result<Vec<u8>, String> {
    let r = client.get(url).send().await.map_err(|e| e.to_string())?;
    if !r.status().is_success() {
        return Err(format!("HTTP {}", r.status().as_u16()));
    }
    let bytes = r.bytes().await.map_err(|e| e.to_string())?;
    if bytes.len() > 8_000_000 {
        return Err("image too large".into());
    }
    Ok(bytes.to_vec())
}

/// Remove a game's cached image file and index entry (used by "Remove game").
pub fn forget_local(paths: &AppPaths, shared: &Shared, identity: &str) {
    let mut index = shared.art_index();
    if let Some(e) = index.remove(identity) {
        if let Some(f) = e.image_file {
            let _ = std::fs::remove_file(art_dir(paths).join(f));
        }
        save_index(paths, &index);
        shared.set_art_index(index);
    }
    shared.remove_image(identity);
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_steamgriddb_https_images() {
        assert!(is_allowed_image_url("https://cdn2.steamgriddb.com/icon/abc.png"));
        assert!(!is_allowed_image_url("http://cdn2.steamgriddb.com/icon/abc.png"));
        assert!(!is_allowed_image_url("https://evil.com/steamgriddb.com.png"));
        assert!(!is_allowed_image_url("https://steamgriddb.com.evil.com/x.png"));
        assert!(!is_allowed_image_url("https://cdn2.steamgriddb.com:8443/x.png"));
    }

    #[test]
    fn decodes_and_downscales() {
        let mut png = Vec::new();
        let img = image::RgbaImage::from_pixel(512, 256, image::Rgba([16, 185, 129, 255]));
        image::DynamicImage::ImageRgba8(img)
            .write_to(&mut std::io::Cursor::new(&mut png), image::ImageFormat::Png)
            .unwrap();
        let thumb = decode_thumb(&png).unwrap();
        assert_eq!(thumb.resolution(), [256, 128]);
        assert!(decode_thumb(b"not an image").is_none());
    }

    #[test]
    fn image_names_are_safe() {
        assert_eq!(image_file_name("hades-ii", "https://cdn2.steamgriddb.com/grid/x.png", true), "hades-ii-cover.png");
        assert_eq!(image_file_name("../../etc", "https://cdn2.steamgriddb.com/icon/x", false), "etc-icon.img");
    }

    #[test]
    fn prefers_covers_and_refetches_old_icon_files() {
        let e = ArtEntry {
            slug: "hades".into(),
            icon_url: Some("https://cdn2.steamgriddb.com/icon/i.png".into()),
            cover_url: Some("https://cdn2.steamgriddb.com/grid/c.webp".into()),
            image_file: Some("hades.png".into()),
            ..Default::default()
        };
        assert_eq!(e.art_url(), Some("https://cdn2.steamgriddb.com/grid/c.webp"));
        assert!(!e.has_current_file());
        let fresh = ArtEntry { image_file: Some("hades-cover.webp".into()), ..e };
        assert!(fresh.has_current_file());
    }
}
