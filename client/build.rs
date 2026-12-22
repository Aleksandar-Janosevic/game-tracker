//! Sets `APP_VERSION` and, for Windows, embeds the icon and version details in the exe.

use std::path::{Path, PathBuf};
use std::{env, fs};

// Only the idle icon is used here.
#[allow(dead_code)]
#[path = "src/icon_art.rs"]
mod icon_art;

/// Sizes Explorer picks from, from the details list up to extra large icons.
const ICON_SIZES: [u32; 8] = [16, 20, 24, 32, 40, 48, 64, 256];

fn main() {
    println!("cargo:rerun-if-changed=build.rs");
    println!("cargo:rerun-if-changed=src/icon_art.rs");
    println!("cargo:rerun-if-env-changed=GAME_TRACKER_VERSION");

    let [major, minor, patch] = version();
    let version = format!("{major}.{minor}.{patch}");
    println!("cargo:rustc-env=APP_VERSION={version}");

    if env::var("CARGO_CFG_TARGET_OS").as_deref() != Ok("windows") {
        return;
    }

    let ico = PathBuf::from(env::var("OUT_DIR").unwrap()).join("game-tracker.ico");
    write_ico(&ico);

    let packed = (major << 48) | (minor << 32) | (patch << 16);
    let mut res = winresource::WindowsResource::new();
    res.set_icon(ico.to_str().expect("UTF-8 build path"))
        .set("ProductName", "Game Tracker")
        .set("FileDescription", "Game Tracker")
        .set("ProductVersion", &version)
        .set("FileVersion", &version)
        .set_version_info(winresource::VersionInfo::PRODUCTVERSION, packed)
        .set_version_info(winresource::VersionInfo::FILEVERSION, packed);
    res.compile().expect("embed the Windows icon");
}

/// The release tag (`GAME_TRACKER_VERSION`, set by the release workflow), else Cargo.toml's version.
fn version() -> [u64; 3] {
    let tag = env::var("GAME_TRACKER_VERSION").unwrap_or_default();
    if tag.is_empty() {
        return parse(env!("CARGO_PKG_VERSION")).expect("Cargo.toml version is x.y.z");
    }
    // Fail the release rather than ship an exe that misreports its version.
    parse(&tag).unwrap_or_else(|| panic!("release tag {tag:?} is not vX.Y.Z"))
}

fn parse(s: &str) -> Option<[u64; 3]> {
    let parts: Vec<u64> = s
        .trim_start_matches('v')
        .split('.')
        .map(|p| p.parse::<u16>().ok().map(u64::from))
        .collect::<Option<_>>()?;
    parts.try_into().ok()
}

fn write_ico(path: &Path) {
    let images: Vec<Vec<u8>> = ICON_SIZES
        .iter()
        .map(|&size| {
            let rgba = icon_art::render(size, icon_art::IconState::Idle);
            if size == 256 { png(size, &rgba) } else { dib(size, &rgba) }
        })
        .collect();

    let mut out = Vec::new();
    for v in [0u16, 1, ICON_SIZES.len() as u16] {
        out.extend(v.to_le_bytes());
    }
    let mut offset = 6 + 16 * images.len();
    for (&size, data) in ICON_SIZES.iter().zip(&images) {
        let dim = size as u8; // 256 is stored as 0
        out.extend([dim, dim, 0, 0]);
        out.extend(1u16.to_le_bytes()); // planes
        out.extend(32u16.to_le_bytes()); // bits per pixel
        out.extend((data.len() as u32).to_le_bytes());
        out.extend((offset as u32).to_le_bytes());
        offset += data.len();
    }
    out.extend(images.concat());
    fs::write(path, out).expect("write icon");
}

fn png(size: u32, rgba: &[u8]) -> Vec<u8> {
    let mut out = Vec::new();
    let mut encoder = png::Encoder::new(&mut out, size, size);
    encoder.set_color(png::ColorType::Rgba);
    encoder.set_depth(png::BitDepth::Eight);
    encoder.write_header().and_then(|mut w| w.write_image_data(rgba)).expect("encode icon");
    out
}

/// 32-bit bitmap as stored in .ico files: header, bottom-up BGRA rows, then a 1-bit mask.
fn dib(size: u32, rgba: &[u8]) -> Vec<u8> {
    let mask_len = size.div_ceil(32) * 4 * size;
    let mut out = Vec::new();
    out.extend(40u32.to_le_bytes());
    out.extend(size.to_le_bytes());
    out.extend((size * 2).to_le_bytes()); // colour + mask
    out.extend(1u16.to_le_bytes());
    out.extend(32u16.to_le_bytes());
    out.extend(0u32.to_le_bytes()); // uncompressed
    out.extend((size * size * 4 + mask_len).to_le_bytes());
    out.extend([0; 16]);
    for row in rgba.chunks_exact(size as usize * 4).rev() {
        for px in row.chunks_exact(4) {
            out.extend([px[2], px[1], px[0], px[3]]);
        }
    }
    // The alpha channel does the masking, so the mask stays empty.
    out.resize(out.len() + mask_len as usize, 0);
    out
}
