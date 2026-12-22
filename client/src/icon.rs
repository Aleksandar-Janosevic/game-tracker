//! Tray and window icons, drawn by [`crate::icon_art`].

pub use crate::icon_art::{IconState, render};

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
