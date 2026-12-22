#!/usr/bin/env python3
"""Собирает папку шрифтов, которые редактор подгружает по требованию: fonts.py <craft-fonts> <куда>.

Берёт из craft-fonts семейства с кириллицей и добавляет шрифты из fonts.txt (google/fonts, SIL OFL, суммы
проверяются). На выходе — <куда>/fonts/manifest.txt и файлы: в вид, который понимает packaging/web/package.sh.
Сами шрифты в репозиторий не кладутся.
"""
import hashlib
import pathlib
import shutil
import sys
import time
import urllib.parse
import urllib.request

HERE = pathlib.Path(__file__).resolve().parent
RAW = 'https://raw.githubusercontent.com/google/fonts/'
# Без кириллицы — в редакторе с русским интерфейсом только путают: буквы подменяются другим шрифтом.
LATIN_ONLY = {'Poppins', 'Caladea', 'Figtree'}


def get(url: str) -> bytes:
    for attempt in range(5):
        try:
            with urllib.request.urlopen(url, timeout=60) as r:
                return r.read()
        except OSError:
            if attempt == 4:
                raise
            time.sleep(3 * (attempt + 1))
    return b''


def main() -> int:
    if len(sys.argv) != 3:
        print(__doc__)
        return 2
    src, out = pathlib.Path(sys.argv[1]), pathlib.Path(sys.argv[2])
    lines, seen = [], set()
    for line in (src / 'fonts/latin-manifest.txt').read_text(encoding='utf-8').splitlines():
        if not line.strip() or line.startswith('#'):
            continue
        f = [x.strip() for x in line.split(' | ')]
        if f[0] in LATIN_ONLY:
            continue
        for rel in (f[2], f[5]):
            (out / rel).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(src / rel, out / rel)
        f[3] = 'Latn,Cyrl'
        lines.append(' | '.join(f))
        seen.add(f[0])
    revision = ''
    for line in (HERE / 'fonts.txt').read_text(encoding='utf-8').splitlines():
        if line.startswith('revision '):
            revision = line.split()[1]
        if ' | ' not in line or line.startswith('#'):
            continue
        family, style, path, sha = [x.strip() for x in line.split(' | ')]
        folder = pathlib.PurePosixPath(path).parent
        data = get(RAW + revision + '/' + urllib.parse.quote(path))
        if hashlib.sha256(data).hexdigest() != sha:
            print(f'ошибка: {path} — другая контрольная сумма')
            return 1
        rel = f'fonts/{folder.name}/' + pathlib.PurePosixPath(path).name.replace('[', '-').replace(']', '')
        lic = f'fonts/{folder.name}/OFL.txt'
        (out / rel).parent.mkdir(parents=True, exist_ok=True)
        (out / rel).write_bytes(data)
        if not (out / lic).exists():
            (out / lic).write_bytes(get(f'{RAW}{revision}/{folder}/OFL.txt'))
        lines.append(f'{family} | {style} | {rel} | Latn,Cyrl | OFL-1.1 | {lic} | {sha} | https://github.com/google/fonts/tree/{revision}/{folder}')
        seen.add(family)
    (out / 'fonts').mkdir(parents=True, exist_ok=True)
    (out / 'fonts/manifest.txt').write_text('\n'.join(lines) + '\n', encoding='utf-8')
    print(f'шрифты: семейств {len(seen)}, файлов {len(lines)}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
