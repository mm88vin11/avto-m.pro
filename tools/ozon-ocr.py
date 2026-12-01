#!/usr/bin/env python3
"""
Размеры упоров со снимков Ozon. На многих карточках длина, ход, сила и диаметры есть только на картинке
(«Длина — 537 мм, Высота подъёма — 205 мм, Выталкивающая сила — 430 N»). Распознаём текст и складываем
в tools/ozon-specs.json — его читает tools/import-ozon.py. На сайте всё это идёт обычным текстом, не картинкой.

python3 tools/ozon-ocr.py <ozon.json> <папка_со_снимками> [tools/ozon-specs.json]      (нужны tesseract-ocr с русским, opencv)
"""
import sys, os, re, json, subprocess, tempfile, collections
import numpy as np
import cv2

meta, src = sys.argv[1], sys.argv[2]
dst = sys.argv[3] if len(sys.argv) > 3 else 'tools/ozon-specs.json'
items = json.load(open(meta, encoding='utf-8'))
items = items['products'] if isinstance(items, dict) else items
shared = collections.Counter(u for it in items for u in it['photos'])

PAT = {
    'length': r'Длин[аы]\s*[-–—:]?\s*(\d{3})\s*мм',
    'stroke': r'(?:Высота\s*под[ъь]?[её]ма|Ход\s*штока|Длин+а\s*хода)\s*[-–—:]?\s*(\d{2,3})\s*мм',
    'force': r'(?:Выталкивающая\s*сила|Усилие)\s*[-–—:]?\s*(\d{3,4})\s*[NНHМM№]',
    'body_d': r'Диаметр\s*корпуса\s*[-–—:]?\s*(\d{2})\s*мм',
    'rod_d': r'Диаметр\s*(?:поршневого\s*)?штока\s*[-–—:]?\s*(\d{1,2})\s*мм',
}
LIMITS = {'length': (150, 1000), 'stroke': (30, 450), 'force': (80, 2500), 'body_d': (10, 40), 'rod_d': (5, 20)}


def ocr(path):
    img = cv2.imread(path)
    if img is None:
        return ''
    g = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    if np.median(g) < 128:          # светлый текст на тёмном фоне — инвертируем
        g = 255 - g
    g = cv2.resize(g, None, fx=2, fy=2, interpolation=cv2.INTER_CUBIC)
    with tempfile.NamedTemporaryFile(suffix='.png', delete=False) as f:
        cv2.imwrite(f.name, g)
        try:
            try:
                    r = subprocess.run(['tesseract', f.name, '-', '-l', 'rus', '--psm', '11'], capture_output=True, text=True, timeout=120)
            except subprocess.TimeoutExpired:
                return ''
            return ' | '.join(x.strip() for x in r.stdout.split('\n') if x.strip())
        finally:
            os.unlink(f.name)


def specs_for(it):
    found = {}
    for url in it['photos']:
        if shared[url] > 3:            # общие снимки (сертификат, инструкция) — пропускаем
            continue
        p = os.path.join(src, url.rsplit('/', 1)[-1])
        if not os.path.isfile(p):
            continue
        t = ocr(p)
        t = re.sub(r'(\d)\s+(\d)', r'\1\2', t)
        # на старых карточках длина подписана у стрелки без слова: «| 484 мм |»
        if 'length' not in found and not re.search(r'Длин', t):
            m = re.search(r'(?:^|\|)\s*(\d{3})\s*мм\s*(?:\||$)', t)
            if m and 150 <= int(m.group(1)) <= 1000:
                found['length'] = int(m.group(1))
        for k, pat in PAT.items():
            if k in found:
                continue
            m = re.search(pat, t, re.I)
            if m:
                v = int(m.group(1))
                lo, hi = LIMITS[k]
                if lo <= v <= hi:
                    found[k] = v
        if 'length' in found and 'force' in found:
            break
    print(it['sku'], found, flush=True)
    return found


from concurrent.futures import ThreadPoolExecutor
todo = [it for it in items if it.get('kind') != 'handle']
with ThreadPoolExecutor(4) as ex:
    res = list(ex.map(specs_for, todo))
out = {it['sku']: f for it, f in zip(todo, res) if f}

json.dump(out, open(dst, 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
print(f'размеры найдены у {len(out)} из {len(items)}')
