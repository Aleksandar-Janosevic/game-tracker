//! Finds games that are installed on this PC, so users do not have to type each one in.
//!
//! Sources, most precise first:
//! * Epic Games Launcher manifests (`%ProgramData%\Epic\EpicGamesLauncher\Data\Manifests\*.item`)
//! * GOG Galaxy / GOG installers (`HKLM\SOFTWARE\WOW6432Node\GOG.com\Games`)
//! * Ubisoft Connect (`HKLM\SOFTWARE\WOW6432Node\Ubisoft\Launcher\Installs`)
//! * Uninstall entries from game publishers' launchers (Battle.net, EA, Riot, Rockstar, …)
//! * Common game folders on every drive (`X:\Games`, `X:\XboxGames`, `Epic Games`, `GOG Games`, `EA Games`, …)
//!
//! Steam is skipped on purpose: Steam already tracks playtime and this app is for non-Steam games.
//! Xbox / Game Pass titles are found through the `XboxGames` folders the Xbox app uses by default.
//!
//! Each result carries its install folder. The tracker treats any process running from inside
//! that folder as the game, so a wrong guess for the main .exe still records playtime.

use std::fs;
use std::path::{Path, PathBuf};

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Discovered {
    pub title: String,
    /// Full path of the most likely main executable.
    pub executable: String,
    pub install_dir: String,
    pub source: &'static str,
}

/// Executables that are never the game itself (installers, crash reporters, anti-cheat, runtimes).
const HELPER_PATTERNS: &[&str] = &[
    "unins", "setup", "install", "redist", "vcredist", "vc_redist", "dxsetup", "dxwebsetup", "directx",
    "crash", "report", "helper", "updater", "update", "patcher", "prereq", "dotnet", "ndp4", "oalinst",
    "easyanticheat", "eac_", "battleye", "beservice", "cefprocess", "cefsharp", "quicksfv", "touchup",
    "activation", "cleanup", "overlay", "uplay", "launcherpatcher", "physx", "ue4prereq", "ueprereq",
    "unitycrashhandler", "notification", "elevate", "service", "webhelper", "dowser", "register",
];

/// Folder names that hold engines or tooling rather than a game.
const SKIP_DIRS: &[&str] = &[
    "_commonredist", "commonredist", "redist", "redistributables", "directx", "vcredist", "__installer",
    "support", "easyanticheat", "battleye", "launcher", "epic online services", "steamworks shared",
];

/// True for executable names that are helpers rather than games.
pub fn is_helper_exe(file_name: &str) -> bool {
    let lower = file_name.to_lowercase();
    HELPER_PATTERNS.iter().any(|p| lower.contains(p))
}

/// Scan everything this platform supports. Blocking: call it off the UI thread.
pub fn discover() -> Vec<Discovered> {
    let mut found = Vec::new();

    #[cfg(windows)]
    {
        found.extend(windows::epic());
        found.extend(windows::gog());
        found.extend(windows::ubisoft());
        found.extend(windows::uninstall_entries());
    }

    for root in game_folder_roots() {
        found.extend(scan_folder_of_games(&root, "Game folder"));
    }

    dedupe(found)
}

/// Keep the first (most precise) result per install folder, and drop folders nested in another.
fn dedupe(mut found: Vec<Discovered>) -> Vec<Discovered> {
    let mut seen: Vec<String> = Vec::new();
    let mut out = Vec::new();

    for d in found.drain(..) {
        let key = normalize_dir(&d.install_dir);
        if key.is_empty() || seen.iter().any(|s| key == *s || is_within(&key, s) || is_within(s, &key)) {
            continue;
        }
        seen.push(key);
        out.push(d);
    }

    out.sort_by_key(|d| d.title.to_lowercase());
    out
}

/// Lower-case, forward slashes, no trailing slash: comparable across sources.
pub fn normalize_dir(dir: &str) -> String {
    dir.trim().replace('\\', "/").trim_end_matches('/').to_lowercase()
}

/// `child` is strictly inside `parent` (both normalized).
pub fn is_within(child: &str, parent: &str) -> bool {
    !parent.is_empty() && child.len() > parent.len() && child.starts_with(parent) && child.as_bytes()[parent.len()] == b'/'
}

/// Folders whose sub-folders are usually one game each.
fn game_folder_roots() -> Vec<PathBuf> {
    let mut roots = Vec::new();

    #[cfg(windows)]
    {
        const SUFFIXES: &[&str] = &[
            r"Games",
            r"XboxGames",
            r"GOG Games",
            r"Epic Games",
            r"Riot Games",
            r"Program Files\Epic Games",
            r"Program Files (x86)\Epic Games",
            r"Program Files (x86)\GOG Galaxy\Games",
            r"Program Files\EA Games",
            r"Program Files (x86)\EA Games",
            r"Program Files\Rockstar Games",
            r"Program Files (x86)\Ubisoft\Ubisoft Game Launcher\games",
        ];
        for letter in b'C'..=b'Z' {
            let drive = format!("{}:\\", letter as char);
            if !Path::new(&drive).exists() {
                continue;
            }
            for suffix in SUFFIXES {
                let p = Path::new(&drive).join(suffix);
                if p.is_dir() {
                    roots.push(p);
                }
            }
        }
    }

    #[cfg(not(windows))]
    if let Some(home) = directories::BaseDirs::new().map(|d| d.home_dir().to_path_buf()) {
        let p = home.join("Games");
        if p.is_dir() {
            roots.push(p);
        }
    }

    roots
}

/// Each sub-folder of `root` that contains a plausible game executable.
pub fn scan_folder_of_games(root: &Path, source: &'static str) -> Vec<Discovered> {
    let Ok(entries) = fs::read_dir(root) else { return Vec::new() };

    entries
        .flatten()
        .filter(|e| e.file_type().map(|t| t.is_dir()).unwrap_or(false))
        .filter_map(|e| {
            let dir = e.path();
            let name = e.file_name().to_string_lossy().into_owned();
            if name.starts_with('.') || SKIP_DIRS.contains(&name.to_lowercase().as_str()) {
                return None;
            }
            // Xbox app layout: XboxGames\<Game>\Content\<files>
            let content = dir.join("Content");
            let search = if content.is_dir() { content } else { dir.clone() };
            let exe = best_executable(&search, &name)?;
            Some(Discovered {
                title: title_from_folder(&name),
                executable: exe.to_string_lossy().into_owned(),
                install_dir: dir.to_string_lossy().into_owned(),
                source,
            })
        })
        .collect()
}

/// Pick the most likely main executable inside an install folder (searched 4 levels deep).
///
/// Heuristic, not exact: name similarity to the folder wins, then shallower paths, then bigger
/// files. Unreal games' `*-Win64-Shipping.exe` gets a bonus because that is the real game process.
pub fn best_executable(dir: &Path, folder_name: &str) -> Option<PathBuf> {
    let wanted = squash(folder_name);
    let mut best: Option<(i64, PathBuf)> = None;
    let mut stack = vec![(dir.to_path_buf(), 0usize)];
    let mut visited = 0usize;

    while let Some((path, depth)) = stack.pop() {
        visited += 1;
        if visited > 2000 {
            break; // Huge folders (asset dumps): stop rather than stall the scan.
        }
        let Ok(entries) = fs::read_dir(&path) else { continue };

        for entry in entries.flatten() {
            let p = entry.path();
            let Ok(kind) = entry.file_type() else { continue };
            let name = entry.file_name().to_string_lossy().into_owned();
            let lower = name.to_lowercase();

            if kind.is_dir() {
                if depth < 4 && !SKIP_DIRS.contains(&lower.as_str()) && !lower.starts_with('.') {
                    stack.push((p, depth + 1));
                }
                continue;
            }

            if !lower.ends_with(".exe") || is_helper_exe(&lower) {
                continue;
            }

            let stem = squash(lower.trim_end_matches(".exe"));
            let mut score = 0i64;
            if !wanted.is_empty() && !stem.is_empty() && (stem.contains(&wanted) || wanted.contains(&stem)) {
                score += 100;
            }
            if lower.contains("shipping") {
                score += 60;
            }
            if lower.contains("launcher") {
                score -= 40;
            }
            score -= depth as i64 * 10;
            let size_mb = entry.metadata().map(|m| m.len() / 1_000_000).unwrap_or(0) as i64;
            score += size_mb.min(50);

            if best.as_ref().is_none_or(|(s, _)| score > *s) {
                best = Some((score, p));
            }
        }
    }

    best.map(|(_, p)| p)
}

/// "Hades_II" -> "Hades II", "the-witcher-3" -> "the witcher 3"
pub fn title_from_folder(name: &str) -> String {
    name.replace(['_', '-'], " ").split_whitespace().collect::<Vec<_>>().join(" ")
}

/// Lower-case alphanumerics only: "Hollow Knight" and "hollow_knight" compare equal.
fn squash(s: &str) -> String {
    s.chars().filter(|c| c.is_ascii_alphanumeric()).collect::<String>().to_lowercase()
}

#[cfg(windows)]
mod windows {
    use super::{Discovered, best_executable, title_from_folder};
    use std::path::Path;
    use winreg::RegKey;
    use winreg::enums::{HKEY_CURRENT_USER, HKEY_LOCAL_MACHINE, KEY_READ};

    pub fn epic() -> Vec<Discovered> {
        let program_data = std::env::var("ProgramData").unwrap_or_else(|_| r"C:\ProgramData".into());
        let dir = Path::new(&program_data).join(r"Epic\EpicGamesLauncher\Data\Manifests");
        let Ok(entries) = std::fs::read_dir(dir) else { return Vec::new() };

        entries
            .flatten()
            .filter(|e| e.path().extension().is_some_and(|x| x.eq_ignore_ascii_case("item")))
            .filter_map(|e| {
                let json: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(e.path()).ok()?).ok()?;
                let is_game = json["AppCategories"]
                    .as_array()
                    .is_some_and(|c| c.iter().any(|v| v.as_str() == Some("games")));
                if !is_game || json["bIsIncompleteInstall"].as_bool() == Some(true) {
                    return None;
                }
                let install = json["InstallLocation"].as_str()?;
                let launch = json["LaunchExecutable"].as_str()?;
                Some(Discovered {
                    title: json["DisplayName"].as_str()?.to_string(),
                    executable: Path::new(install).join(launch).to_string_lossy().into_owned(),
                    install_dir: install.to_string(),
                    source: "Epic Games",
                })
            })
            .collect()
    }

    pub fn gog() -> Vec<Discovered> {
        subkeys(HKEY_LOCAL_MACHINE, r"SOFTWARE\WOW6432Node\GOG.com\Games")
            .into_iter()
            .filter_map(|key| {
                // DLC entries point at their parent game.
                if key.get_value::<String, _>("dependsOn").is_ok_and(|v| !v.trim().is_empty()) {
                    return None;
                }
                let title: String = key.get_value("gameName").ok()?;
                let path: String = key.get_value("path").ok()?;
                let exe: String = key.get_value("exe").ok().filter(|e: &String| !e.is_empty())?;
                Some(Discovered { title, executable: exe, install_dir: path, source: "GOG" })
            })
            .collect()
    }

    pub fn ubisoft() -> Vec<Discovered> {
        subkeys(HKEY_LOCAL_MACHINE, r"SOFTWARE\WOW6432Node\Ubisoft\Launcher\Installs")
            .into_iter()
            .filter_map(|key| {
                let dir: String = key.get_value("InstallDir").ok()?;
                let dir = dir.replace('/', "\\");
                let name = Path::new(dir.trim_end_matches('\\')).file_name()?.to_string_lossy().into_owned();
                let exe = best_executable(Path::new(&dir), &name)?;
                Some(Discovered {
                    title: title_from_folder(&name),
                    executable: exe.to_string_lossy().into_owned(),
                    install_dir: dir,
                    source: "Ubisoft Connect",
                })
            })
            .collect()
    }

    /// Uninstall entries whose publisher is a game company with its own launcher.
    /// A publisher allow-list keeps ordinary apps (browsers, drivers) out.
    pub fn uninstall_entries() -> Vec<Discovered> {
        const PUBLISHERS: &[&str] = &[
            "blizzard entertainment", "electronic arts", "riot games", "rockstar games",
            "bethesda", "square enix", "bandai namco", "cd projekt", "paradox interactive",
            "2k", "sega", "capcom", "mihoyo", "hoyoverse", "cognosphere", "wargaming",
            "gaijin", "grinding gear games", "digital extremes", "mojang", "innersloth",
        ];
        const PATHS: &[(winreg::HKEY, &str)] = &[
            (HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall"),
            (HKEY_LOCAL_MACHINE, r"SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall"),
            (HKEY_CURRENT_USER, r"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall"),
        ];

        PATHS
            .iter()
            .flat_map(|(hive, path)| subkeys(*hive, path))
            .filter_map(|key| {
                let publisher: String = key.get_value("Publisher").ok()?;
                let p = publisher.to_lowercase();
                if !PUBLISHERS.iter().any(|known| p.contains(known)) {
                    return None;
                }
                let title: String = key.get_value("DisplayName").ok()?;
                let lower = title.to_lowercase();
                if ["launcher", "battle.net", "ea app", "origin", "redistributable", "runtime", "anticheat", "anti-cheat"]
                    .iter()
                    .any(|w| lower.contains(w))
                {
                    return None;
                }
                let dir: String = key.get_value("InstallLocation").ok().filter(|d: &String| !d.trim().is_empty())?;
                let dir = dir.trim_matches('"').to_string();
                let folder = Path::new(dir.trim_end_matches('\\')).file_name()?.to_string_lossy().into_owned();
                let exe = best_executable(Path::new(&dir), &folder)?;
                Some(Discovered {
                    title,
                    executable: exe.to_string_lossy().into_owned(),
                    install_dir: dir,
                    source: "Installed programs",
                })
            })
            .collect()
    }

    fn subkeys(hive: winreg::HKEY, path: &str) -> Vec<RegKey> {
        let Ok(root) = RegKey::predef(hive).open_subkey_with_flags(path, KEY_READ) else { return Vec::new() };
        root.enum_keys()
            .flatten()
            .filter_map(|name| root.open_subkey_with_flags(name, KEY_READ).ok())
            .collect()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn touch(path: &Path, bytes: usize) {
        fs::create_dir_all(path.parent().unwrap()).unwrap();
        fs::write(path, vec![0u8; bytes]).unwrap();
    }

    #[test]
    fn picks_the_game_exe_over_helpers() {
        let root = std::env::temp_dir().join(format!("gt-discovery-{}", std::process::id()));
        let _ = fs::remove_dir_all(&root);

        // Unreal-style layout plus junk.
        touch(&root.join("Hollow Quest/HollowQuest.exe"), 10);
        touch(&root.join("Hollow Quest/HollowQuest/Binaries/Win64/HollowQuest-Win64-Shipping.exe"), 2_000_000);
        touch(&root.join("Hollow Quest/unins000.exe"), 5_000_000);
        touch(&root.join("Hollow Quest/Engine/Extras/Redist/UEPrereqSetup_x64.exe"), 9_000_000);
        // Xbox app layout.
        touch(&root.join("Forza Racer/Content/ForzaRacer.exe"), 10);
        touch(&root.join("Forza Racer/Content/gamelaunchhelper.exe"), 10);
        // No executable at all: ignored.
        touch(&root.join("Wallpapers/readme.txt"), 10);
        // Commonredist folder at the root is skipped.
        touch(&root.join("_CommonRedist/vc_redist.x64.exe"), 10);

        let found = scan_folder_of_games(&root, "Game folder");
        let titles: Vec<_> = found.iter().map(|d| d.title.as_str()).collect();
        assert!(titles.contains(&"Hollow Quest") && titles.contains(&"Forza Racer"), "{titles:?}");
        assert_eq!(found.len(), 2, "{found:?}");

        let hq = found.iter().find(|d| d.title == "Hollow Quest").unwrap();
        assert!(hq.executable.ends_with("HollowQuest-Win64-Shipping.exe"), "{}", hq.executable);
        let fr = found.iter().find(|d| d.title == "Forza Racer").unwrap();
        assert!(fr.executable.ends_with("ForzaRacer.exe"), "{}", fr.executable);

        let _ = fs::remove_dir_all(&root);
    }

    #[test]
    fn dedupe_keeps_precise_source_and_drops_nested() {
        let d = |dir: &str, source| Discovered { title: dir.into(), executable: String::new(), install_dir: dir.into(), source };
        let out = dedupe(vec![
            d(r"C:\Games\Hades", "Epic Games"),
            d(r"c:\games\hades\", "Game folder"),
            d(r"C:\Games\Hades\Extras", "Game folder"),
            d(r"C:\Games\Celeste", "Game folder"),
        ]);
        assert_eq!(out.len(), 2);
        assert_eq!(out.iter().find(|x| x.title.contains("Hades")).unwrap().source, "Epic Games");
    }

    #[test]
    fn helpers_and_paths() {
        assert!(is_helper_exe("UnityCrashHandler64.exe"));
        assert!(is_helper_exe("unins000.exe"));
        assert!(!is_helper_exe("Hades.exe"));
        assert!(is_within("c:/games/hades/bin", "c:/games/hades"));
        assert!(!is_within("c:/games/hadesii", "c:/games/hades"));
        assert_eq!(title_from_folder("Hades_II"), "Hades II");
    }
}
