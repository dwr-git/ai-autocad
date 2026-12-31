#!/usr/bin/env python3
"""Готовит исходный проект (CADCraft) к сборке AI Чертежи. Запускается перед trunk (packaging/web/package.sh).

Исходный код в репозитории лежит БЕЗ наших правок — ровно как в storytold/cadcraft (ревизия в
studio/UPSTREAM). Всё, чем AI Чертежи отличается внутри редактора, — точечные замены ниже; они делаются в
рабочей копии на машине сборки. Обновление на свежий исходный проект: заменить дерево исходников, оставить
studio/, apps/cadcraft-web-boot/ и .github/, запустить сборку. Если исходный проект изменил место,
которое мы правим, сборка остановится здесь и назовёт его.

Мост страницы не нужен: свежий исходный проект сам даёт странице window.cadcraft (команды) и режим
«хозяина» (data-host="page" на холсте: открытие и сохранение файлов событиями) — ими пользуется studio.js.

Повторный запуск ничего не портит: сделанная замена распознаётся и пропускается.
"""
import re
import pathlib
import subprocess
import shutil
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
NAME = 'AI Чертежи'
UPSTREAM_NAME = 'CADCraft'
# Адрес-метка: по нему страница (studio/web/studio.js) узнаёт «Все приложения» и уходит на homeUrl.
HOME_MARK = 'https://studio.invalid/home'
done = []


def stop(path, what, detail):
    sys.exit(f'prepare.py: {path}: «{what}» — {detail}. Исходный проект изменил это место: поправьте studio/build/prepare.py.')


def edit(path, old, new, what, count=1):
    p = ROOT / path
    s = p.read_text(encoding='utf-8')
    grows = old in new  # замена дописывает к старому тексту: сделана, если новый текст уже есть
    if (new in s) if grows else (old not in s and (not new or new in s)):
        done.append(f'= {what}')
        return
    if s.count(old) != count:
        stop(path, what, f'ожидалось {count} вхождений, найдено {s.count(old)}')
    p.write_text(s.replace(old, new), encoding='utf-8')
    done.append(f'+ {what}')



W = 'apps/cadcraft-web/src/'
U = 'crates/ui-egui/src/'

# 1. Русский интерфейс по умолчанию («как в системе» = русский; выбор языка в настройках по-прежнему главнее).
s = (ROOT / W / 'main.rs').read_text(encoding='utf-8')
mark = 'app.system_languages = vec!["ru".to_string()];'
if mark in s:
    done.append('= русский по умолчанию')
else:
    a = s.find('app.system_languages =')
    b = s.find(';', a)
    if a < 0 or b < 0:
        stop(W + 'main.rs', 'русский по умолчанию', 'строка не найдена')
    (ROOT / W / 'main.rs').write_text(s[:a] + mark + s[b + 1:], encoding='utf-8')
    done.append('+ русский по умолчанию')

# 2. Наружу программа не ссылается.
edit(U + 'dialogs.rs', 'ui.hyperlink_to("getartcraft.com/apps/cadcraft", "https://getartcraft.com/apps/cadcraft");',
     f'ui.hyperlink_to("Все приложения", "{HOME_MARK}");', 'ссылка в «О программе»')
edit(U + 'dialogs.rs', '                    ui.hyperlink_to(crate::tl!("Join us on Discord"), "https://discord.gg/artcraft");\n', '', 'без ссылки на Discord')

# 3. Значок программы — наш.
for f in ('framework.rs', 'lib.rs'):
    edit(U + f, '../../../assets/app-icon/hicolor/128x128/apps/ai.storyteller.cadcraft.png', '../../../studio/web/apple-touch-icon.png', f'значок программы ({f})')

# 3а. DWG в браузере. Исходный проект в браузерной сборке читает и пишет только DXF: мост DWG (craft-dwg из общей
# библиотеки craft-libs, внутри — acadrust, MPL-2.0, без изменений) там выключен. Включаем: берём craft-libs той же ревизии,
# что в Cargo.toml, снимаем запрет для wasm32 и подставляем этот crate через [patch].
_cargo = ROOT / 'Cargo.toml'
_t = _cargo.read_text(encoding='utf-8')
if 'studio-craft-libs' in _t:
    done.append('= DWG в браузере')
else:
    _m = re.search(r'craft-dwg = \{ git = "https://github\.com/storytold/craft-libs", rev = "([0-9a-f]{40})"', _t)
    if not _m:
        stop('Cargo.toml', 'DWG в браузере', 'не нашёл ревизию craft-dwg')
    _libs = ROOT / 'target/studio-craft-libs'
    _libs.mkdir(parents=True, exist_ok=True)
    for _args in (['init', '-q'], ['fetch', '-q', '--depth', '1', 'https://github.com/storytold/craft-libs', _m.group(1)], ['checkout', '-qf', 'FETCH_HEAD']):
        subprocess.run(['git', '-C', str(_libs), *_args], check=True)
    _dwg = _libs / 'crates/dwg'
    for _f, _old, _new in (
            ('Cargo.toml', """[target.'cfg(not(any(target_arch = "wasm32", all(target_os = "freebsd", target_arch = "aarch64"))))'.dependencies]""",
             """[target.'cfg(not(all(target_os = "freebsd", target_arch = "aarch64")))'.dependencies]"""),
            ('build.rs', 'if arch == "wasm32" || (os == "freebsd" && arch == "aarch64") {', 'if os == "freebsd" && arch == "aarch64" {')):
        _s = (_dwg / _f).read_text(encoding='utf-8')
        if _s.count(_old) != 1:
            stop('craft-libs/crates/dwg/' + _f, 'DWG в браузере', 'условие для wasm32 изменилось')
        (_dwg / _f).write_text(_s.replace(_old, _new), encoding='utf-8')
    if _t.count('exclude = ["vendor/wgpu-hal"]') != 1:
        stop('Cargo.toml', 'DWG в браузере', 'не нашёл список exclude')
    _t = _t.replace('exclude = ["vendor/wgpu-hal"]', 'exclude = ["vendor/wgpu-hal", "target"]')
    _cargo.write_text(_t.rstrip('\n') + '\n\n[patch."https://github.com/storytold/craft-libs"]\ncraft-dwg = { path = "target/studio-craft-libs/crates/dwg" }\n', encoding='utf-8')
    done.append('+ DWG в браузере: чтение и запись')
shutil.copyfile(ROOT / 'studio/bridge/studio_bridge.rs', ROOT / W / 'studio_bridge.rs')
edit(W + 'main.rs', 'pub mod download;\n', 'pub mod download;\n#[cfg(target_arch = "wasm32")]\nmod studio_bridge;\n', 'мост страницы')
edit(W + 'main.rs', '                        let control = crate::api::install(cc.egui_ctx.clone());\n',
     '                        let control = crate::api::install(cc.egui_ctx.clone());\n                        crate::studio_bridge::install(cc.egui_ctx.clone());\n                        cadcraft_io::dwg_worker::allow_in_process();\n', 'мост страницы и DWG включены')
edit(U + 'lib.rs', '    #[default]\n    Dxf,\n    Dwg,\n', '    Dxf,\n    #[default]\n    Dwg,\n', 'сохранение по умолчанию — DWG')

_p = ROOT / W / 'upload.rs'
_s = _p.read_text(encoding='utf-8')
_push = """    fn push(&self, upload: Upload) {
        let mut files = self.files.take();
        files.push(upload);
        self.files.set(files);
        self.ctx.request_repaint();
    }
"""
if 'fn check_then_push(' in _s:
    done.append('= проверка DWG в отдельном потоке')
elif _s.count(_push) != 1 or _s.count('fn is_shx(') != 1:
    stop(W + 'upload.rs', 'проверка DWG в отдельном потоке', 'исходный код изменился')
else:
    _new, _fns = (ROOT / 'studio/bridge/dwg_check.rs').read_text(encoding='utf-8').split('// ---\n')[1:3]
    _p.write_text(_s.replace(_push, _new.rstrip('\n') + '\n').rstrip('\n') + '\n\n' + _fns, encoding='utf-8')
    done.append('+ проверка DWG в отдельном потоке')

# 3б. Метрические чертежи, «Чертёж1», название в заголовке, командная строка по-русски.
edit('crates/engine/src/settings.rs', '            measureinit: false,\n', '            measureinit: true,\n', 'новые чертежи — в миллиметрах')
edit('crates/engine/src/session/files.rs', 'format!("Drawing{}", self.untitled_counter)', 'format!("Чертёж{}", self.untitled_counter)', 'имя нового чертежа')
edit('crates/engine/src/cmd/file/template.rs', 'format!("Drawing{}", s.untitled_counter)', 'format!("Чертёж{}", s.untitled_counter)', 'имя чертежа из шаблона')
edit(U + 'lib.rs', 'format!("Drawing.{}", self.as_str())', 'format!("Чертёж.{}", self.as_str())', 'имя файла по умолчанию')
edit(U + 'chrome.rs', 'format!("CADCraft      {}{}"', f'format!("{NAME}      {{}}{{}}"', 'название в заголовке')
edit(U + 'chrome.rs', 'format!("CADCraft      {}", crate::tl!("Start"))', f'format!("{NAME}      {{}}", crate::tl!("Start"))', 'название в заголовке: начало')
edit(W + 'main.rs', 'format!("{name}{} — CADCraft", if dirty', f'format!("{{name}}{{}} — {NAME}", if dirty', 'название во вкладке браузера')
edit(W + 'main.rs', '        None => "CADCraft".to_string(),', f'        None => "{NAME}".to_string(),', 'название во вкладке: без чертежа')
_i = ROOT / U / 'i18n.rs'
_s = _i.read_text(encoding='utf-8')
if 'pub fn log_line(' in _s:
    done.append('= командная строка по-русски')
else:
    _i.write_text(_s.rstrip('\n') + '\n\n' + (ROOT / 'studio/bridge/log_lines.rs').read_text(encoding='utf-8').split('// ---\n', 1)[1], encoding='utf-8')
    done.append('+ командная строка по-русски')
edit(W + 'main.rs', 'let session = if app_bridge.is_some() { Session::empty() } else { Session::new() };',
     'let mut session = Session::empty();\n                        session.new_drawing(true);', 'при запуске открыт чистый чертёж')
edit('crates/doc/src/lib.rs', 'vec![Layout::new("Layout1", 1), Layout::new("Layout2", 2)]', 'vec![Layout::new("Лист1", 1), Layout::new("Лист2", 2)]', 'листы: «Лист1», «Лист2»')
edit('crates/doc/src/lib.rs', '        d.scales = metric_scales();\n        d.dim_styles.push(DimStyle::iso25());\n', '        d.scales = metric_scales();\n        // Studio: Arial, as in the usual metric template: the stroke font has no Russian letters.\n        d.text_styles = vec![TextStyle { font: "arial.ttf".into(), ..TextStyle::default() }].into();\n        d.dim_styles.push(DimStyle::iso25());\n', 'текст в новом чертеже — Arial')
edit('crates/engine/src/cmd/layout.rs', 'format!("Layout{i}")', 'format!("Лист{i}")', 'листы: следующий')
edit(U + 'cmdline.rs', 'egui::Align2::LEFT_TOP, l, crate::theme::small(), t.text_dim);', 'egui::Align2::LEFT_TOP, crate::i18n::log_line(l), crate::theme::small(), t.text_dim);', 'командная строка: последние строки')
edit(U + 'cmdline.rs', 'egui::Align2::LEFT_CENTER, l, crate::theme::small(), t.text_dim);', 'egui::Align2::LEFT_CENTER, crate::i18n::log_line(l), crate::theme::small(), t.text_dim);', 'командная строка: история')

# 4. Русский перевод: название программы и наши строки, которых в исходном переводе нет.
ru = ROOT / U / 'i18n/ru.tsv'


def rows(text):
    for line in text.split('\n'):
        if line.startswith('#') or line.count('\t') < 2:
            continue
        yield tuple(line.split('\t', 2))


lines = ru.read_text(encoding='utf-8').split('\n')
changed = 0
for i, line in enumerate(lines):
    if line.startswith('#') or line.count('\t') < 2:
        continue
    ctx, src, tr = line.split('\t', 2)
    if UPSTREAM_NAME in tr:
        lines[i] = '\t'.join([ctx, src, tr.replace(UPSTREAM_NAME, NAME)])
        changed += 1
have = {(c, s) for c, s, _ in rows('\n'.join(lines))}
extra = [(c, s, t.replace(UPSTREAM_NAME, NAME)) for c, s, t in rows((ROOT / 'studio/i18n/ru-extra.tsv').read_text(encoding='utf-8')) if t and (c, s) not in have]
if extra:
    while lines and lines[-1] == '':
        lines.pop()
    lines += ['\t'.join(e) for e in extra] + ['']
ru.write_text('\n'.join(lines), encoding='utf-8')
done.append(f'+ переводы: название в {changed} строках, добавлено наших строк: {len(extra)}')

# Слова общих элементов каркаса — по-русски (studio/bridge/framework_ru.rs и .tsv, одни на все наши программы).
for _e in ('rs', 'tsv'):
    shutil.copyfile(ROOT / f'studio/bridge/framework_ru.{_e}', ROOT / U / f'framework_ru.{_e}')
_c = (ROOT / 'crates/ui-egui/Cargo.toml').read_text(encoding='utf-8')
if 'craft-i18n' not in _c:
    _rev = re.search(r'^name = "craft-host"\n(?:.*\n)*?source = "git\+https://github\.com/storytold/craft-libs\?rev=([0-9a-f]{40})', (ROOT / 'Cargo.lock').read_text(encoding='utf-8'), re.M)
    if not _rev:
        stop('Cargo.lock', 'слова каркаса', 'не найдена ревизия craft-host')
    edit('crates/ui-egui/Cargo.toml', '\n[dependencies]\n', f'\n[dependencies]\ncraft-i18n = {{ git = "https://github.com/storytold/craft-libs", rev = "{_rev[1]}" }}\n', 'слова каркаса: зависимость')
edit(U + 'lib.rs', 'pub mod framework;\n', 'pub mod framework;\nmod framework_ru;\n', 'слова каркаса: модуль')
_p = ROOT / (U + 'framework.rs')
_s = _p.read_text(encoding='utf-8')
if 'framework_ru::words' in _s:
    done.append('= слова каркаса')
else:
    _s, _n = re.subn(r'Host::builder\((AppInfo \{[^{}]*\})\)', r'crate::framework_ru::words(Host::builder(\1))', _s)
    if _n != 1:
        stop(U + 'framework.rs', 'слова каркаса', f'мест: {_n}')
    _p.write_text(_s, encoding='utf-8')
    done.append('+ слова каркаса')

# Картинки из PDF (сканы чертежей) кладутся в чертёж, а не пропускаются (studio/bridge/pdf_picture.rs).
shutil.copyfile(ROOT / 'studio/bridge/pdf_picture.rs', ROOT / 'crates/io/src/pdf_read/picture.rs')
P = 'crates/io/src/pdf_read.rs'
edit(P, 'mod fill;\n', 'mod fill;\nmod picture;\n', 'картинки из PDF: модуль')
edit(P, '    fn draw_image(&mut self, _: Image<\'a, \'_>, _: Affine) {\n        self.flush_text();\n        self.filled.clear();\n        self.left_out(LeftOut::Image);\n    }\n',
     """    fn draw_image(&mut self, image: Image<'a, '_>, to_page: Affine) {
        self.flush_text();
        self.filled.clear();
        if self.failure.is_some() {
            return;
        }
        match picture::place(self.pictures, &image, to_page, self.opts.unit) {
            Some((kind, shown)) => {
                self.pictures += 1;
                self.add("0", Color::ByLayer, Lineweight::ByLayer, kind, 0);
                if let Some((key, raster)) = shown {
                    self.drawing.rasters.insert_ole(key, raster);
                }
            }
            None => self.left_out(LeftOut::Image),
        }
    }
""", 'картинки из PDF')
edit(P, '    left_out: BTreeMap<LeftOut, usize>,\n', '    left_out: BTreeMap<LeftOut, usize>,\n    pictures: usize,\n', 'картинки из PDF: счёт')
edit(P, '            left_out: BTreeMap::new(),\n', '            left_out: BTreeMap::new(),\n            pictures: 0,\n', 'картинки из PDF: счёт с нуля')
edit('crates/engine/src/cmd/exchange.rs', '"PDF page 1 has no editable vector content; scanned drawings need manual tracing".to_string()', '"На первой странице PDF нет ни линий, ни картинок, которые можно открыть в чертеже".to_string()', 'PDF без содержимого')
edit('crates/engine/src/cmd/exchange.rs', 'format!("PDF page 1 has no editable vector content; scanned drawings need manual tracing. {notes}")', '"Эту страницу PDF не удалось прочитать как чертёж. Откройте её в AI PDF, сохраните картинкой и вставьте сюда (Ctrl+V)".to_string()', 'PDF без содержимого: подробности')

# === Фирменная тема внутри редактора ===

# Фирменная тема внутри редактора (studio/bridge/dwr_theme.rs, один на все наши программы): тёмная тема получает
# графитовые поверхности и приглушённый фиолетовый акцент, пока на странице выбрана «Фирменная».
U = 'crates/ui-egui/src/'
shutil.copyfile(ROOT / 'studio/bridge/dwr_theme.rs', ROOT / U / 'dwr_theme.rs')
edit(U + 'lib.rs', 'pub mod theme;\n', 'pub mod theme;\npub mod dwr_theme;\n', 'фирменная тема: модуль')
PAGE_BRAND = 'eframe::web_sys::window().and_then(|w| w.document()).and_then(|d| d.document_element()).is_some_and(|e| e.class_name().split_whitespace().any(|c| c == "studio-brand"))'


def brand_tokens(path, keep=(), **kinds):
    """Метод Tokens::brand(): каждое поле-цвет перекрашивается само (auto), кроме перечисленных."""
    s = (ROOT / path).read_text(encoding='utf-8')
    body = s.split('pub struct Tokens {', 1)[1].split('\n}', 1)[0]
    fields = [l.split(':')[0].replace('pub', '').strip() for l in body.splitlines() if l.strip().startswith('pub ') and l.strip().endswith(': Color32,')]
    how = {f: k for k, fs in kinds.items() for f in fs}
    lost = [f for f in list(how) + list(keep) if f not in fields]
    if lost or len(fields) < 15:
        stop(path, 'фирменная тема: цвета', f'нет полей: {lost}, всего {len(fields)}')
    fixed = {'solid': 'crate::dwr_theme::VIOLET', 'hover': 'crate::dwr_theme::VIOLET_HOVER', 'white': 'Color32::WHITE', 'ink': 'Color32::from_rgb(0x16, 0x12, 0x28)'}
    rows = ''.join(f'            {f}: ' + (fixed.get(how.get(f)) or f'crate::dwr_theme::{how.get(f, "auto")}(self.{f})') + ',\n' for f in fields if f not in keep)
    (ROOT / path).write_text(s + f"""
impl Tokens {{
    /// Эти же цвета в фирменной теме (crate::dwr_theme).
    pub(crate) fn brand(self) -> Self {{
        Tokens {{
{rows}            ..self
        }}
    }}
}}
""", encoding='utf-8')
    done.append(f'+ фирменная тема: {len(fields)} цветов')


brand_tokens(U + 'theme.rs', keep=('axis_x', 'axis_y', 'icon_point', 'selection', 'selection_faded', 'hover', 'grip', 'grip_hot', 'grip_dyn', 'snap', 'compare_this', 'compare_other', 'compare_area', 'window_stroke', 'crossing_stroke', 'crosshair', 'paper', 'warn'), surface=('chrome', 'chrome_dark', 'panel', 'tab_active', 'control', 'control_hover', 'border', 'canvas', 'grid_minor', 'grid_major', 'cmd_bg', 'field', 'cmd_history', 'cmd_border', 'list_bg', 'list_row'), solid=('accent', 'toggle_on', 'select_bg'), accent=('icon_accent', 'cmd_keyword', 'cmd_keyword_hover'))
edit(U + 'theme.rs', '            Theme::Dark => Tokens::DARK,\n            Theme::Light => Tokens::LIGHT,\n', """            // Фирменная тема (crate::dwr_theme); посчитана один раз.
            Theme::Dark if crate::dwr_theme::on() => {
                static BRAND_TOKENS: std::sync::LazyLock<Tokens> = std::sync::LazyLock::new(|| Tokens::DARK.brand());
                *BRAND_TOKENS
            }
            Theme::Dark => Tokens::DARK,
            Theme::Light => Tokens::LIGHT,
""", 'фирменная тема: тёмная палитра')
edit(U + 'framework.rs', 'let root = RootEnv::new().mode(mode).scale(Scale::new(self.options.interface_scale));\n', """let mut root = RootEnv::new().mode(mode).scale(Scale::new(self.options.interface_scale));
        if crate::dwr_theme::on()
            && let Some(def) = crate::dwr_theme::theme("craft.pro")
        {
            root = root.library_theme(def);
        }
""", 'фирменная тема: корень')
edit(W + 'main.rs', '            self.0.raw_input_hook(ctx, raw);\n', '            if cadcraft_ui_egui::dwr_theme::set(' + PAGE_BRAND + ') {\n                cadcraft_ui_egui::theme::apply(ctx, cadcraft_ui_egui::theme::active(), false);\n                ctx.request_repaint();\n            }\n            self.0.raw_input_hook(ctx, raw);\n', 'фирменная тема: со страницы')
edit(U + 'theme.rs', '    v.menu_corner_radius = egui::CornerRadius::same(5);\n    v\n', '    v.menu_corner_radius = egui::CornerRadius::same(5);\n    crate::dwr_theme::visuals(&mut v);\n    v\n', 'фирменная тема: заголовки окон')

print('prepare.py:', NAME)
for d in done:
    print('  ', d)
