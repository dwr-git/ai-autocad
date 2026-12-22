//! AI Чертежи: what the page hands the editor besides drawings. Our file (studio/bridge/studio_bridge.rs), copied into
//! `apps/cadcraft-web/src/` by `studio/build/prepare.py`; the upstream sources stay untouched.
//!
//! - `window.__aiautocadNative.addFont(name, bytes)`: a TrueType, OpenType or SHX font for text styles; returns whether it
//!   was taken. The open twins of Microsoft's fonts answer to those fonts' file names too.
//! - the module's `checkDrawing(name, bytes)`: reads a drawing and throws the result away. The page runs it in a separate
//!   copy of the app inside a Web Worker (studio/dwgcheck.js) before the app opens a DWG: a crash of the third-party DWG
//!   reader can't be caught in the browser, and there it stops only the worker.

use wasm_bindgen::{JsCast as _, JsValue, closure::Closure, prelude::wasm_bindgen};

/// The largest font file taken from the page.
const MAX_FONT_BYTES: u32 = 64 << 20;

/// See the module's documentation. Always `true` when it returns.
#[wasm_bindgen(js_name = checkDrawing)]
pub fn check_drawing(name: &str, bytes: &[u8]) -> bool {
    cadcraft_io::dwg_worker::allow_in_process();
    let _ = cadcraft_io::read(bytes, name);
    true
}

/// The file names text styles use for the fonts an open twin stands in for.
fn aliases(stem: &str) -> &'static [&'static str] {
    match stem {
        "liberationsans-regular" => &["arial", "helvetica", "tahoma", "verdana", "segoeui"],
        "liberationsans-bold" => &["arialbd"],
        "liberationsans-italic" => &["ariali"],
        "liberationsans-bolditalic" => &["arialbi"],
        "liberationserif-regular" => &["times", "timesnewroman", "georgia"],
        "liberationserif-bold" => &["timesbd"],
        "liberationserif-italic" => &["timesi"],
        "liberationserif-bolditalic" => &["timesbi"],
        "liberationmono-regular" => &["cour", "couriernew"],
        "liberationmono-bold" => &["courbd"],
        "carlito-regular" => &["calibri"],
        "carlito-bold" => &["calibrib"],
        "carlito-italic" => &["calibrii"],
        "caladea-regular" => &["cambria"],
        _ => &[],
    }
}

/// The file name text styles use for a font of this computer, which the browser names by its PostScript name.
fn local_file(postscript: &str) -> &str {
    match postscript {
        "arialmt" => "arial",
        "arial-boldmt" => "arialbd",
        "arial-italicmt" => "ariali",
        "arial-bolditalicmt" => "arialbi",
        "arialnarrow" => "arialn",
        "arialnarrow-bold" => "arialnb",
        "timesnewromanpsmt" => "times",
        "timesnewromanps-boldmt" => "timesbd",
        "timesnewromanps-italicmt" => "timesi",
        "timesnewromanps-bolditalicmt" => "timesbi",
        "couriernewpsmt" => "cour",
        "couriernewps-boldmt" => "courbd",
        "calibri-bold" => "calibrib",
        "calibri-italic" => "calibrii",
        "calibri-bolditalic" => "calibriz",
        "tahoma-bold" => "tahomabd",
        "verdana-bold" => "verdanab",
        "georgia-bold" => "georgiab",
        "segoeui-bold" => "segoeuib",
        other => other,
    }
}

fn add_font(name: &str, bytes: Vec<u8>) -> bool {
    let lower = name.trim().to_lowercase();
    if let Some(local) = lower.strip_prefix("pc-") {
        let stem = local.trim_end_matches(".ttf");
        if stem.is_empty() {
            return false;
        }
        cadcraft_fonts::ttf::register(local_file(stem), bytes);
        return true;
    }
    if lower.is_empty() {
        return false;
    }
    if lower.ends_with(".shx") {
        return cadcraft_fonts::shx::register(name, &bytes).map_err(|e| log::info!("font {name}: {e}")).is_ok();
    }
    let stem = lower.trim_end_matches(".ttf").trim_end_matches(".otf").to_string();
    for alias in aliases(&stem) {
        cadcraft_fonts::ttf::register(alias, bytes.clone());
    }
    cadcraft_fonts::ttf::register(name, bytes);
    if stem == "liberationsans-regular" {
        if cadcraft_fonts::ttf::font_alt().is_empty() {
            cadcraft_fonts::ttf::set_font_alt(name);
        }
        if cadcraft_fonts::ttf::fallback_fonts().is_empty() {
            cadcraft_fonts::ttf::set_fallback_fonts(name);
        }
    }
    true
}

/// Installs `window.__aiautocadNative`.
pub fn install(ctx: egui::Context) {
    let Some(window) = web_sys::window() else { return };
    let add = Closure::<dyn FnMut(String, js_sys::Uint8Array) -> bool>::new(move |name: String, bytes: js_sys::Uint8Array| {
        let taken = bytes.length() > 0 && bytes.length() <= MAX_FONT_BYTES && add_font(&name, bytes.to_vec());
        if taken {
            ctx.request_repaint();
        }
        taken
    });
    let api = js_sys::Object::new();
    let _ = js_sys::Reflect::set(&api, &JsValue::from_str("addFont"), add.as_ref().unchecked_ref());
    let _ = js_sys::Reflect::set(&window, &JsValue::from_str("__aiautocadNative"), &api);
    // The page lives as long as the app: the closure is never dropped.
    add.forget();
}
