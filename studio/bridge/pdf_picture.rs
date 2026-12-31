//! AI Чертежи: растровые картинки из PDF (скан чертежа, логотип, печать) кладутся в чертёж картинкой на своё место, а не
//! пропускаются: по скану можно чертить поверх. Наш файл (studio/bridge/pdf_picture.rs), в исходный код его кладёт
//! studio/build/prepare.py.
use std::sync::Arc;

use cadcraft_doc::{EntityKind, Raster, RawTag, Unknown};
use cadcraft_geom::Vec2;
use craft_pdf::interpret::{Image, ImageData};
use kurbo::{Affine, Point};

/// Картинок со страницы.
const MAX_PICTURES: usize = 80;
/// Точек в одной картинке: больше — уменьшаем вдвое.
const MAX_PIXELS: u64 = 12_000_000;
/// Картинка мельче этого (точек PDF) не нужна.
const LEAST_PT: f64 = 2.0;
/// Байтов в одной группе 310 DXF.
const CHUNK_BYTES: usize = 127;

/// Точки картинки RGBA и её размеры.
struct Pixels {
    w: u32,
    h: u32,
    rgba: Vec<u8>,
}

fn at(data: &[u8], i: usize) -> u8 {
    data.get(i).copied().unwrap_or(255)
}

fn pixels(image: &Image<'_, '_>) -> Option<Pixels> {
    let mut out = None;
    match image {
        Image::Raster(r) => r.with_rgba(
            |data, alpha| {
                let (w, h) = (data.width(), data.height());
                let n = (w as usize).saturating_mul(h as usize);
                let same = alpha.as_ref().is_some_and(|a| a.width == w && a.height == h);
                let mut rgba = Vec::with_capacity(n.saturating_mul(4));
                for i in 0..n {
                    let [r, g, b] = match &data {
                        ImageData::Rgb(d) => [at(&d.data, i * 3), at(&d.data, i * 3 + 1), at(&d.data, i * 3 + 2)],
                        ImageData::Luma(d) => [at(&d.data, i); 3],
                    };
                    let a = alpha.as_ref().filter(|_| same).map_or(255, |a| at(&a.data, i));
                    rgba.extend_from_slice(&[r, g, b, a]);
                }
                out = Some(Pixels { w, h, rgba });
            },
            None,
        ),
        Image::Stencil(s) => s.with_stencil(
            |mask, _| {
                let n = (mask.width as usize).saturating_mul(mask.height as usize);
                let mut rgba = Vec::with_capacity(n.saturating_mul(4));
                for i in 0..n {
                    let v = 255 - at(&mask.data, i);
                    rgba.extend_from_slice(&[v, v, v, 255]);
                }
                out = Some(Pixels { w: mask.width, h: mask.height, rgba });
            },
            None,
        ),
    }
    out.filter(|p| p.w > 0 && p.h > 0)
}

/// Вдвое меньше: каждая точка — среднее четырёх, поверх белого.
fn halved(p: &Pixels) -> Pixels {
    let (w, h) = ((p.w / 2).max(1), (p.h / 2).max(1));
    let mut rgba = Vec::with_capacity((w as usize).saturating_mul(h as usize).saturating_mul(4));
    for y in 0..h {
        for x in 0..w {
            for c in 0..4usize {
                let mut sum = 0u32;
                for (dx, dy) in [(0, 0), (1, 0), (0, 1), (1, 1)] {
                    let (sx, sy) = ((x * 2 + dx).min(p.w - 1) as usize, (y * 2 + dy).min(p.h - 1) as usize);
                    sum += u32::from(at(&p.rgba, (sy * p.w as usize + sx) * 4 + c));
                }
                rgba.push(((sum + 2) / 4).min(255) as u8);
            }
        }
    }
    Pixels { w, h, rgba }
}

/// Картинка прямо: точки, повёрнутые и отражённые так, как их кладёт страница. Возвращает её и рамку в точках страницы.
fn upright(p: &Pixels, to_page: Affine) -> Option<(Pixels, Point, Point)> {
    let corner = |x: f64, y: f64| to_page * Point::new(x, y);
    let (w, h) = (f64::from(p.w), f64::from(p.h));
    let c = [corner(0.0, 0.0), corner(w, 0.0), corner(w, h), corner(0.0, h)];
    let (x0, x1) = (c.iter().map(|q| q.x).fold(f64::MAX, f64::min), c.iter().map(|q| q.x).fold(f64::MIN, f64::max));
    let (y0, y1) = (c.iter().map(|q| q.y).fold(f64::MAX, f64::min), c.iter().map(|q| q.y).fold(f64::MIN, f64::max));
    if ![x0, x1, y0, y1].iter().all(|v| v.is_finite()) || x1 - x0 < LEAST_PT || y1 - y0 < LEAST_PT || to_page.determinant().abs() < 1e-12 {
        return None;
    }
    let m = to_page.as_coeffs();
    let turned = m[0].abs() < m[1].abs();
    let (ow, oh) = if turned { (p.h, p.w) } else { (p.w, p.h) };
    let back = to_page.inverse();
    let mut rgba = Vec::with_capacity((ow as usize).saturating_mul(oh as usize).saturating_mul(4));
    for y in 0..oh {
        for x in 0..ow {
            let page = Point::new(x0 + (f64::from(x) + 0.5) / f64::from(ow) * (x1 - x0), y1 - (f64::from(y) + 0.5) / f64::from(oh) * (y1 - y0));
            let q = back * page;
            if q.x < 0.0 || q.y < 0.0 || q.x >= w || q.y >= h {
                rgba.extend_from_slice(&[255, 255, 255, 0]);
                continue;
            }
            let i = (q.y as usize * p.w as usize + q.x as usize) * 4;
            rgba.extend_from_slice(&[at(&p.rgba, i), at(&p.rgba, i + 1), at(&p.rgba, i + 2), at(&p.rgba, i + 3)]);
        }
    }
    Some((Pixels { w: ow, h: oh, rgba }, Point::new(x0, y0), Point::new(x1, y1)))
}

fn tags(ul: Vec2, lr: Vec2, data: &[u8]) -> Vec<RawTag> {
    let tag = |code: i32, value: String| RawTag { code, value };
    let mut tags = vec![
        tag(100, "AcDbEntity".into()),
        tag(8, "0".into()),
        tag(100, "AcDbOle2Frame".into()),
        tag(70, "2".into()),
        tag(3, "Picture (Device Independent Bitmap)".into()),
        tag(10, ul.x.to_string()),
        tag(20, ul.y.to_string()),
        tag(30, "0".into()),
        tag(11, lr.x.to_string()),
        tag(21, lr.y.to_string()),
        tag(31, "0".into()),
        tag(71, "2".into()),
        tag(72, "0".into()),
        tag(73, "1".into()),
        tag(90, data.len().to_string()),
    ];
    for chunk in data.chunks(CHUNK_BYTES) {
        tags.push(tag(310, chunk.iter().map(|b| format!("{b:02X}")).collect()));
    }
    tags.push(tag(1, "OLE".into()));
    tags
}

/// Положить картинку в чертёж. `false`: её не удалось прочитать или она не нужна.
pub(super) fn place(drawn: usize, image: &Image<'_, '_>, to_page: Affine, unit: f64) -> Option<(EntityKind, Option<(cadcraft_doc::OleKey, Arc<Raster>)>)> {
    if drawn >= MAX_PICTURES || u64::from(image.width()) * u64::from(image.height()) > MAX_PIXELS * 16 {
        return None;
    }
    let source = pixels(image)?;
    // Преобразование — от точек исходной картинки; декодер мог отдать её меньше.
    let fit = to_page * Affine::scale_non_uniform(f64::from(image.width()) / f64::from(source.w), f64::from(image.height()) / f64::from(source.h));
    let mut p = source;
    let mut m = fit;
    while u64::from(p.w) * u64::from(p.h) > MAX_PIXELS || !cadcraft_doc::dib_fits(p.w, p.h) {
        if p.w < 4 || p.h < 4 {
            return None;
        }
        let next = halved(&p);
        m = m * Affine::scale_non_uniform(f64::from(p.w) / f64::from(next.w), f64::from(p.h) / f64::from(next.h));
        p = next;
    }
    let (p, low, high) = upright(&p, m)?;
    let (ul, lr) = (Vec2::new(low.x * unit, high.y * unit), Vec2::new(high.x * unit, low.y * unit));
    let corners = [(ul.x, ul.y), (lr.x, ul.y), (lr.x, lr.y), (ul.x, lr.y)];
    let dib = cadcraft_doc::dib_of_rgba(p.w, p.h, &p.rgba)?;
    let data = cadcraft_doc::ole_frame_data(corners, &dib)?;
    let tags = tags(ul, lr, &data);
    // Показывается то, что сохранится: без прозрачности, поверх белого.
    let mut flat = p.rgba;
    for q in flat.chunks_exact_mut(4) {
        let a = u32::from(q[3]);
        for v in q.iter_mut().take(3) {
            *v = ((u32::from(*v) * a + 255 * (255 - a)) / 255).min(255) as u8;
        }
        q[3] = 255;
    }
    let shown = cadcraft_doc::ole_key(&tags).zip(Raster::new(p.w, p.h, flat).map(Arc::new));
    Some((EntityKind::Unknown(Unknown { dxf_type: "OLE2FRAME".into(), tags, graphics: Vec::new() }), shown))
}
