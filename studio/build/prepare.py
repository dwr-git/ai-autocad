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

print('prepare.py:', NAME)
for d in done:
    print('  ', d)
