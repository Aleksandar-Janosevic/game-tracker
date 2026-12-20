//! Programmatic RGBA icons, so the binary embeds no image files.
//! An emerald rounded square with the web app's puzzle-piece logo; grey with pause bars
//! when paused; a bright dot when a game is being recorded.

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum IconState {
    Idle,
    Playing,
    Paused,
}

const ZINC_100: [u8; 3] = [244, 244, 245];
const ZINC_500: [u8; 3] = [113, 113, 122];
const ZINC_950: [u8; 3] = [9, 9, 11];
const EMERALD: [u8; 3] = [16, 185, 129];

/// Square RGBA image (unpremultiplied alpha), anti-aliased with 4x4 supersampling.
pub fn render(size: u32, state: IconState) -> Vec<u8> {
    let s = size as f32;
    let mut rgba = vec![0u8; (size * size * 4) as usize];
    const SS: usize = 4;

    for y in 0..size {
        for x in 0..size {
            // Accumulate premultiplied colour across subsamples.
            let (mut r, mut g, mut b, mut a) = (0f32, 0f32, 0f32, 0f32);

            for sy in 0..SS {
                for sx in 0..SS {
                    let px = (x as f32 + (sx as f32 + 0.5) / SS as f32) / s;
                    let py = (y as f32 + (sy as f32 + 0.5) / SS as f32) / s;
                    if let Some(c) = shade(px, py, state) {
                        r += c[0] as f32;
                        g += c[1] as f32;
                        b += c[2] as f32;
                        a += 1.0;
                    }
                }
            }

            let i = ((y * size + x) * 4) as usize;
            if a > 0.0 {
                rgba[i] = (r / a) as u8;
                rgba[i + 1] = (g / a) as u8;
                rgba[i + 2] = (b / a) as u8;
                rgba[i + 3] = (a / (SS * SS) as f32 * 255.0) as u8;
            }
        }
    }

    rgba
}

/// Colour at normalised coordinates (0..1), or None for transparent.
fn shade(x: f32, y: f32, state: IconState) -> Option<[u8; 3]> {
    let in_tile = in_rounded_square(x, y, 0.04, 0.20);

    if state == IconState::Playing {
        let (dx, dy) = (x - 0.80, y - 0.80);
        let d2 = dx * dx + dy * dy;
        if d2 <= 0.17 * 0.17 {
            return Some(ZINC_100);
        }
        if d2 <= 0.23 * 0.23 {
            // Dark ring separating the dot from the tile.
            return in_tile.then_some(ZINC_950);
        }
    }

    if !in_tile {
        return None;
    }

    let glyph = match state {
        IconState::Paused => {
            let in_y = (0.30..=0.70).contains(&y);
            in_y && ((0.33..=0.45).contains(&x) || (0.55..=0.67).contains(&x))
        }
        _ => in_puzzle_piece(x, y),
    };

    Some(match (state, glyph) {
        (_, true) => ZINC_950,
        (IconState::Paused, false) => ZINC_500,
        _ => EMERALD,
    })
}

/// Square inset by `inset` on every side, with corners of radius `r`.
fn in_rounded_square(x: f32, y: f32, inset: f32, r: f32) -> bool {
    let (lo, hi) = (inset + r, 1.0 - inset - r);
    let dx = (lo - x).max(x - hi).max(0.0);
    let dy = (lo - y).max(y - hi).max(0.0);
    x >= inset && x <= 1.0 - inset && y >= inset && y <= 1.0 - inset && dx * dx + dy * dy <= r * r
}

/// The web app's logo: a puzzle piece with knobs on top and right, notches left and bottom.
fn in_puzzle_piece(x: f32, y: f32) -> bool {
    let circle = |cx: f32, cy: f32, r: f32| (x - cx).powi(2) + (y - cy).powi(2) <= r * r;
    let body = (0.23..=0.65).contains(&x) && (0.37..=0.77).contains(&y);
    let knobs = circle(0.44, 0.31, 0.105) || circle(0.69, 0.57, 0.105);
    let notches = circle(0.23, 0.57, 0.075) || circle(0.44, 0.77, 0.075);
    (body || knobs) && !notches
}

pub fn tray_icon(state: IconState) -> Option<tray_icon::Icon> {
    tray_icon::Icon::from_rgba(render(32, state), 32, 32).ok()
}

pub fn window_icon() -> eframe::egui::IconData {
    eframe::egui::IconData { rgba: render(64, IconState::Idle), width: 64, height: 64 }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn icons_have_expected_shape() {
        let px = render(32, IconState::Idle);
        assert_eq!(px.len(), 32 * 32 * 4);
        assert_eq!(px[3], 0, "rounded corner is transparent");
        let edge_left = ((16 * 32 + 3) * 4) as usize;
        assert_eq!(&px[edge_left..edge_left + 4], &[16, 185, 129, 255], "square edge, not a disc");
        let near_corner = ((4 * 32 + 6) * 4) as usize;
        assert_eq!(px[near_corner + 3], 255, "square reaches close to the corner");
    }
}
