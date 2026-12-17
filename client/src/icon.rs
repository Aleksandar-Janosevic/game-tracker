//! Programmatic RGBA icons, so the binary embeds no image files.
//! An emerald disc with a play triangle; grey with pause bars when paused;
//! a bright dot when a game is being recorded.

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
    let (cx, cy) = (x - 0.5, y - 0.5);
    let in_disc = cx * cx + cy * cy <= 0.47 * 0.47;

    if state == IconState::Playing {
        let (dx, dy) = (x - 0.80, y - 0.80);
        let d2 = dx * dx + dy * dy;
        if d2 <= 0.17 * 0.17 {
            return Some(ZINC_100);
        }
        if d2 <= 0.23 * 0.23 {
            // Dark ring separating the dot from the disc.
            return in_disc.then_some(ZINC_950);
        }
    }

    if !in_disc {
        return None;
    }

    let glyph = match state {
        IconState::Paused => {
            let in_y = (0.30..=0.70).contains(&y);
            in_y && ((0.33..=0.45).contains(&x) || (0.55..=0.67).contains(&x))
        }
        _ => {
            // Right-pointing triangle: left edge at x=0.38, tip at x=0.72.
            let t = (x - 0.38) / (0.72 - 0.38);
            (0.0..=1.0).contains(&t) && (y - 0.5).abs() <= 0.21 * (1.0 - t)
        }
    };

    Some(match (state, glyph) {
        (_, true) => ZINC_950,
        (IconState::Paused, false) => ZINC_500,
        _ => EMERALD,
    })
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
        assert_eq!(px[3], 0, "corner is transparent");
        let centre_left = ((16 * 32 + 6) * 4) as usize;
        assert_eq!(&px[centre_left..centre_left + 4], &[16, 185, 129, 255]);
    }
}
