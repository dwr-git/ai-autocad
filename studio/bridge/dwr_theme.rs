//! Фирменная тема AI-программ внутри редактора. Наш файл: studio/bridge/dwr_theme.rs (один на все программы).
//!
//! Страница выбирает тему и помечает её классом `studio-brand`; веб-оболочка каждый кадр сообщает об этом
//! сюда ([`set`]). Пока тема фирменная, тёмная тема редактора перекрашивается: серые поверхности получают
//! тёмно-синий оттенок панели помощника, а синий, зелёный или оранжевый акцент исходной программы становится
//! нашим фиолетовым. Яркость цветов сохраняется, поэтому контраст текста остаётся прежним. Цвета документа
//! (лист, рисунок, слои) этот файл не трогает.
#![allow(dead_code)]

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, PoisonError};

use egui::Color32;
use craft_theme::{ColorToken, Rgba, ThemeDef};

/// Акцент для заливок с белым текстом (контраст 4,6:1).
pub const VIOLET: Color32 = Color32::from_rgb(0x63, 0x66, 0xE8);
/// Он же под указателем.
pub const VIOLET_HOVER: Color32 = Color32::from_rgb(0x78, 0x7B, 0xF2);

static ON: AtomicBool = AtomicBool::new(false);

/// Фирменная тема выбрана на странице.
pub fn on() -> bool {
    ON.load(Ordering::Relaxed)
}

/// Сообщает выбор страницы; `true`, если он изменился.
pub fn set(on: bool) -> bool {
    ON.swap(on, Ordering::Relaxed) != on
}

fn channel(v: f32) -> u8 {
    (v * 255.0).round().clamp(0.0, 255.0) as u8
}

fn luminance([r, g, b]: [f32; 3]) -> f32 {
    let f = |v: f32| if v <= 0.04045 { v / 12.92 } else { ((v + 0.055) / 1.055).powf(2.4) };
    0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
}

/// Оттенок фирменного фиолетового с насыщенностью `sat` и светлотой `l` (HSL, 239°).
fn violet(sat: f32, l: f32) -> [f32; 3] {
    let c = (1.0 - (2.0 * l - 1.0).abs()) * sat;
    let m = l - c / 2.0;
    [m + c * 0.017, m, m + c]
}

/// Фиолетовый той же видимой яркости, что и `rgb`.
fn violet_as_bright(rgb: [f32; 3], sat: f32) -> [f32; 3] {
    let want = luminance(rgb);
    let (mut lo, mut hi) = (0.0_f32, 1.0_f32);
    for _ in 0..18 {
        let mid = (lo + hi) / 2.0;
        if luminance(violet(sat, mid)) < want { lo = mid } else { hi = mid }
    }
    violet(sat, (lo + hi) / 2.0)
}

/// Серый той же яркости с тёмно-синим оттенком панели: чем темнее, тем заметнее.
fn navy(rgb: [f32; 3]) -> [f32; 3] {
    let v = 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
    let t = (1.0 - v).clamp(0.0, 1.0).powf(1.2);
    let base = v * (1.0 - 0.14 * t);
    [base, base, (v * (1.0 + 0.62 * t)).min(1.0)]
}

fn saturation([r, g, b]: [f32; 3]) -> f32 {
    let max = r.max(g).max(b);
    if max <= 0.0 { 0.0 } else { (max - r.min(g).min(b)) / max }
}

fn hue([r, g, b]: [f32; 3]) -> f32 {
    let (max, min) = (r.max(g).max(b), r.min(g).min(b));
    let d = (max - min).max(1e-6);
    let h = if max == r {
        (g - b) / d
    } else if max == g {
        (b - r) / d + 2.0
    } else {
        (r - g) / d + 4.0
    };
    (h * 60.0).rem_euclid(360.0)
}

fn map(c: Color32, f: impl Fn([f32; 3]) -> [f32; 3]) -> Color32 {
    let [r, g, b, a] = c.to_srgba_unmultiplied();
    if a == 0 {
        return c;
    }
    let [r, g, b] = f([f32::from(r) / 255.0, f32::from(g) / 255.0, f32::from(b) / 255.0]);
    Color32::from_rgba_unmultiplied(channel(r), channel(g), channel(b), a)
}

/// Поверхность, линия, текст: серое — с оттенком панели.
pub fn surface(c: Color32) -> Color32 {
    map(c, navy)
}

/// Акцент любого цвета — фиолетовый той же яркости.
pub fn accent(c: Color32) -> Color32 {
    map(c, |rgb| violet_as_bright(rgb, saturation(rgb).clamp(0.55, 0.82)))
}

/// Акцент для подписей и значков: чуть темнее исходного, зато насыщенный.
pub fn vivid(c: Color32) -> Color32 {
    map(c, |rgb| violet_as_bright(rgb.map(|v| v * 0.88), 0.9))
}

/// Приглушённая подложка выделения — фиолетовая той же яркости.
pub fn soft(c: Color32) -> Color32 {
    map(c, |rgb| violet_as_bright(rgb, 0.38))
}

/// Сам решает: серое — поверхность, синее — акцент, остальные цвета (красный, жёлтый, зелёный) не меняются.
pub fn auto(c: Color32) -> Color32 {
    let [r, g, b, _] = c.to_srgba_unmultiplied();
    let rgb = [f32::from(r) / 255.0, f32::from(g) / 255.0, f32::from(b) / 255.0];
    if saturation(rgb) < 0.24 {
        surface(c)
    } else if (190.0..=262.0).contains(&hue(rgb)) {
        accent(c)
    } else {
        c
    }
}

/// Стиль egui: то, что программа не задала сама (заголовки окон, открытые списки), остаётся серым из набора
/// egui — эти серые тоже получают оттенок панели. Цвета, которые программа уже задала, не меняются.
pub fn visuals(v: &mut egui::Visuals) {
    if !on() || !v.dark_mode {
        return;
    }
    let grey = |c: &mut Color32| {
        if c.r() == c.g() && c.g() == c.b() {
            *c = surface(*c);
        }
    };
    for w in [&mut v.widgets.noninteractive, &mut v.widgets.inactive, &mut v.widgets.hovered, &mut v.widgets.active, &mut v.widgets.open] {
        grey(&mut w.bg_fill);
        grey(&mut w.weak_bg_fill);
        grey(&mut w.bg_stroke.color);
    }
    grey(&mut v.window_fill);
    grey(&mut v.panel_fill);
    grey(&mut v.faint_bg_color);
    grey(&mut v.extreme_bg_color);
    grey(&mut v.code_bg_color);
    grey(&mut v.window_stroke.color);
}

fn on_rgba(c: Rgba, f: fn(Color32) -> Color32) -> Rgba {
    let [r, g, b, a] = c.0;
    Rgba(f(Color32::from_rgba_unmultiplied(r, g, b, a)).to_srgba_unmultiplied())
}

fn solid(c: Color32) -> Rgba {
    Rgba(c.to_srgba_unmultiplied())
}

fn token(token: ColorToken, c: Rgba) -> Rgba {
    match token {
        ColorToken::AccentSolid | ColorToken::AccentStrong => solid(VIOLET),
        ColorToken::TextOnAccent | ColorToken::TextOnStrong => solid(Color32::WHITE),
        ColorToken::AccentText | ColorToken::AccentBorder => on_rgba(c, accent),
        ColorToken::AccentSoft | ColorToken::StateSelected => on_rgba(c, soft),
        _ => on_rgba(c, auto),
    }
}

/// Тема каркаса `base` (`craft.pro`, `craft.artcraft`…) в фирменных цветах; светлая её половина не меняется.
/// Для каждой темы — одно и то же выделение памяти: по нему каркас находит уже посчитанные цвета.
pub fn theme(base: &str) -> Option<Arc<ThemeDef>> {
    static MADE: Mutex<Vec<Arc<ThemeDef>>> = Mutex::new(Vec::new());
    let mut made = MADE.lock().unwrap_or_else(PoisonError::into_inner);
    if let Some(def) = made.iter().find(|def| def.id.as_str() == base) {
        return Some(Arc::clone(def));
    }
    let mut def = craft_theme::builtins().iter().find(|def| def.id.as_str() == base)?.clone();
    recolor(&mut def);
    let def = Arc::new(def);
    made.push(Arc::clone(&def));
    Some(def)
}

/// Перекрашивает тёмную половину темы.
pub fn recolor(def: &mut ThemeDef) {
    // Общие зёрна светлой половины остаются прежними: в неё переносится то, что тема брала из общих.
    let (neutral, accent_seed) = (def.seeds.neutral, def.seeds.accent);
    def.mode_seeds.light.neutral.get_or_insert(neutral);
    def.mode_seeds.light.accent.get_or_insert(accent_seed);
    def.seeds.neutral = on_rgba(def.mode_seeds.dark.neutral.unwrap_or(neutral), surface);
    def.mode_seeds.dark.neutral = Some(def.seeds.neutral);
    def.seeds.accent = solid(VIOLET);
    def.mode_seeds.dark.accent = Some(solid(VIOLET));
    for (t, c) in &mut def.pins.dark.colors {
        *c = token(*t, *c);
    }
    // Подписи-ссылки: цвет, посчитанный из зерна акцента, на тёмно-синем читался бы плохо.
    def.pins.dark.colors.entry(ColorToken::AccentText).or_insert(Rgba([0xB0, 0xB2, 0xFA, 0xFF]));
    for app in def.apps.values_mut() {
        for (t, c) in &mut app.pins.dark.colors {
            *c = token(*t, *c);
        }
    }
}
