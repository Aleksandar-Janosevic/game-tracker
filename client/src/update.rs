//! Launch check for a newer release on GitHub.

use std::sync::Arc;
use std::time::Duration;

use serde::Deserialize;

use crate::config::{AppPaths, log_line};
use crate::state::Shared;
use crate::sync::http_client;

/// GitHub leaves drafts and pre-releases out of "latest".
const LATEST_URL: &str = "https://api.github.com/repos/Aleksandar-Janosevic/game-tracker/releases/latest";
const REPO_PAGE: &str = "https://github.com/Aleksandar-Janosevic/game-tracker/";
const ASSET: &str = "game-tracker.exe";
/// When started with Windows the network may not be up yet, so try a few times, then give up
/// until the next launch.
const RETRY_SECS: [u64; 3] = [30, 120, 600];

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Update {
    pub version: String,
    pub download_url: String,
    pub page_url: String,
}

#[derive(Deserialize)]
struct Release {
    tag_name: String,
    html_url: String,
    #[serde(default)]
    assets: Vec<Asset>,
}

#[derive(Deserialize)]
struct Asset {
    name: String,
    browser_download_url: String,
}

pub async fn check_on_launch(shared: Arc<Shared>, paths: AppPaths) {
    let mut delays = RETRY_SECS.iter();
    loop {
        match latest_release().await {
            Ok(release) => {
                if let Some(update) = newer(release, env!("APP_VERSION")) {
                    log_line(&paths, format!("update available: {}", update.version));
                    shared.put_update(update);
                }
                return;
            }
            Err(e) => match delays.next() {
                Some(&secs) => tokio::time::sleep(Duration::from_secs(secs)).await,
                None => {
                    log_line(&paths, format!("update check failed: {e}"));
                    return;
                }
            },
        }
    }
}

async fn latest_release() -> Result<Release, reqwest::Error> {
    http_client()
        .get(LATEST_URL)
        .header(reqwest::header::ACCEPT, "application/vnd.github+json")
        .send()
        .await?
        .error_for_status()?
        .json()
        .await
}

/// The release as an [`Update`], if it is newer than `current` and its exe is already attached
/// (the build takes a few minutes after a release is created).
fn newer(release: Release, current: &str) -> Option<Update> {
    let latest = parse_version(&release.tag_name)?;
    if latest <= parse_version(current)? {
        return None;
    }
    let asset = release.assets.into_iter().find(|a| a.name == ASSET)?;
    // Both links are opened in the browser: never follow one that leaves the repository.
    if !asset.browser_download_url.starts_with(REPO_PAGE) || !release.html_url.starts_with(REPO_PAGE) {
        return None;
    }
    let (major, minor, patch) = latest;
    Some(Update {
        version: format!("{major}.{minor}.{patch}"),
        download_url: asset.browser_download_url,
        page_url: release.html_url,
    })
}

/// "v1.2.3" -> (1, 2, 3). Missing parts count as 0.
fn parse_version(s: &str) -> Option<(u64, u64, u64)> {
    let s = s.trim().trim_start_matches(['v', 'V']);
    let mut parts = s.split('.').map(|p| p.parse::<u64>().ok());
    let version = (parts.next()??, parts.next().unwrap_or(Some(0))?, parts.next().unwrap_or(Some(0))?);
    parts.next().is_none().then_some(version)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn release(tag: &str, asset: &str) -> Release {
        serde_json::from_value(serde_json::json!({
            "tag_name": tag,
            "html_url": format!("{REPO_PAGE}releases/tag/{tag}"),
            "assets": [{ "name": asset, "browser_download_url": format!("{REPO_PAGE}releases/download/{tag}/{asset}") }],
        }))
        .unwrap()
    }

    #[test]
    fn versions_compare_as_numbers() {
        assert_eq!(parse_version("v0.10.0"), Some((0, 10, 0)));
        assert_eq!(parse_version("1.2"), Some((1, 2, 0)));
        assert!(parse_version("v0.10.0") > parse_version("0.9.9"));
        assert_eq!(parse_version("nightly"), None);
        assert_eq!(parse_version("1.2.3.4"), None);
    }

    #[test]
    fn this_build_has_a_comparable_version() {
        assert!(parse_version(env!("APP_VERSION")).is_some());
    }

    #[test]
    fn only_a_newer_release_with_its_exe_is_offered() {
        let update = newer(release("v0.6.0", ASSET), "0.5.0").unwrap();
        assert_eq!(update.version, "0.6.0");
        assert!(update.download_url.ends_with("/v0.6.0/game-tracker.exe"));

        assert_eq!(newer(release("v0.5.0", ASSET), "0.5.0"), None);
        assert_eq!(newer(release("v0.4.0", ASSET), "0.5.0"), None);
        assert_eq!(newer(release("v0.6.0", "game-tracker.exe.sha256"), "0.5.0"), None, "still building");

        let mut foreign = release("v0.6.0", ASSET);
        foreign.assets[0].browser_download_url = "https://example.test/game-tracker.exe".into();
        assert_eq!(newer(foreign, "0.5.0"), None);
    }
}
