#!/usr/bin/env python3
"""
Делает чистые фото упоров из инфографики Ozon: на карточках маркетплейса упоры сняты на белом фоне,
но вокруг — названия, марки машин, «Комплект 2 шт», водяные знаки. Правило сайта: никакого текста в картинках.

Как работает: на белом фоне ищем тёмные вытянутые пятна — это упоры (буквы, машины и значки короткие или светлые).
Каждый упор вырезаем с мягкой прозрачностью и ставим на чистый белый кадр 900×1200 — как остальные фото каталога.
Если на снимке тёмный фон или упор не найден — берём следующий снимок карточки. Не нашли нигде — фото не будет
(на сайте заглушка «Фото скоро появится»).

python3 tools/ozon-photos.py <ozon.json> <папка_со_скачанными_jpg> <папка_результата>
  ozon.json — данные из tools/import-ozon.py: у каждого товара photos — ссылки на снимки по порядку.
  Файлы в папке со снимками называются по последней части URL (7117851186.jpg).
"""
import sys, os, json
import numpy as np
import cv2

W_OUT, H_OUT = 900, 1200


def load(path):
    img = cv2.imread(path)
    return img


def background(img):
    """Фон без тонких деталей: медиана по окну ~120 пикселей (считаем на уменьшенном кадре)."""
    H, W = img.shape[:2]
    small = cv2.resize(img, (W // 4, H // 4), interpolation=cv2.INTER_AREA)
    return cv2.resize(cv2.medianBlur(small, 31), (W, H), interpolation=cv2.INTER_LINEAR)


def is_white_bg(img):
    g = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    H, W = g.shape
    # фон — середина левого и правого края кадра без рамки с водяными знаками
    strips = np.concatenate([g[int(H * .3):int(H * .7), 25:60].ravel(), g[int(H * .3):int(H * .7), W - 60:W - 25].ravel()])
    if np.median(strips) > 100:      # белый или серый «металлический» фон
        return 'light'
    # синий фон (карточки капотных упоров): тёмный упор отличается от него отсутствием цвета
    hsv = cv2.cvtColor(img, cv2.COLOR_BGR2HSV)
    sat = np.concatenate([hsv[int(H * .3):int(H * .7), 25:60, 1].ravel(), hsv[int(H * .3):int(H * .7), W - 60:W - 25, 1].ravel()])
    return 'blue' if np.median(sat) > 120 else None


def struts(img):
    """Находит упоры: список (маска 0..255, рамка) для каждого вытянутого тёмного пятна."""
    H, W = img.shape[:2]
    g = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    hsv = cv2.cvtColor(img, cv2.COLOR_BGR2HSV)
    bgl = cv2.cvtColor(background(img), cv2.COLOR_BGR2GRAY).astype(np.int16)   # фон вокруг (упор медиана убирает)
    bgs = cv2.cvtColor(background(img), cv2.COLOR_BGR2HSV)[..., 1].astype(np.int16)
    dark = (((g < 150) & (bgl > 225)) | (g.astype(np.int16) < bgl - 90)) & (hsv[..., 1] < 90)
    dark |= (bgs > 120) & (hsv[..., 1].astype(np.int16) < bgs - 70) & (hsv[..., 2] < 110)   # на синем фоне
    dark = dark.astype(np.uint8) * 255                                 # тёмное и не цветное (красный текст и синие плашки отсекаются)
    # убираем рамку с водяными знаками по краям
    m = 22
    dark[:m] = 0; dark[-m:] = 0; dark[:, :m] = 0; dark[:, -m:] = 0
    # склеиваем блики на штоке
    closed = cv2.morphologyEx(dark, cv2.MORPH_CLOSE, cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (5, 5)))
    n, lab, st, _ = cv2.connectedComponentsWithStats(closed, 8)
    out = []
    for i in range(1, n):
        x, y, w, h, area = st[i]
        diag = (w * w + h * h) ** .5
        if diag < 0.22 * H:            # упор — длинный
            continue
        # тонкий: площадь мала относительно длины (буквы и машины — плотные)
        thick = area / diag
        if thick > 42 or thick < 5:
            continue
        # не касается краёв кадра
        if x < m + 2 or y < m + 2 or x + w > W - m - 2 or y + h > H - m - 2:
            continue
        mask = (lab == i).astype(np.uint8) * 255
        # проверка формы: точки маски лежат вдоль одной линии
        ys, xs = np.nonzero(mask)
        pts = np.stack([xs, ys], 1).astype(np.float32)
        c = pts.mean(0)
        u, s, vt = np.linalg.svd(pts - c, full_matrices=False)
        spread = s[1] / max(s[0], 1)
        if spread > 0.09:
            continue
        # рамка подписи («Диаметр штока…») — полая: после заливки площадь сильно растёт
        filled = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, cv2.getStructuringElement(cv2.MORPH_RECT, (25, 25)))
        if filled.sum() > 1.8 * mask.sum():
            continue
        out.append((mask, (x, y, w, h)))
    return out


def cutout(img, mask, white=False):
    """RGBA-вырезка: прозрачность = насколько пиксель темнее фона вокруг (фон — белый или светлая текстура).
    На синем фоне прозрачность берём из маски, а цвет — серым, чтобы не было синей каймы."""
    grow = cv2.dilate(mask, cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (7, 7)))
    f = img.astype(np.float32) / 255
    bg = np.ones_like(f) if white else background(img).astype(np.float32) / 255
    bgs = cv2.cvtColor((bg * 255).astype(np.uint8), cv2.COLOR_BGR2HSV)[..., 1]
    if not white and np.median(bgs[mask > 0]) > 110:
        a = cv2.GaussianBlur(cv2.dilate(mask, np.ones((3, 3), np.uint8)).astype(np.float32) / 255, (5, 5), 0)
        gray = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY).astype(np.float32) / 255
        col = np.repeat(np.clip(gray * 0.9, 0, 1)[..., None], 3, axis=2)
        return col, a
    lum, bgl = f.min(axis=2), bg.min(axis=2)
    white = bgl > 0.9
    a = np.where(white, (0.97 - lum) / 0.82, (bgl - 0.04 - lum) / np.maximum(bgl - 0.12, 0.2))
    a = np.clip(a, 0, 1)
    a = np.where(grow > 0, a, 0)
    a = cv2.GaussianBlur(a, (3, 3), 0) * (grow > 0)
    # возвращаем цвет без примеси фона
    col = np.clip((f - (1 - a[..., None]) * bg) / np.maximum(a[..., None], 1e-3), 0, 1)
    col = np.where(a[..., None] > 0.02, col, 0)
    return col, a


# Левая и правая ручка — зеркальные детали. У левой на всех снимках надпись лежит на блике и не убирается,
# поэтому её фото — отражённый чистый снимок правой.
MIRROR = {'oz-77-24715-l': 'oz-77-24718-r'}

# Снимки, где упор на синем фоне сливается с машиной на картинке: вырезка захватывает лишнее — не берём их
BAD_PHOTOS = set()
BAD_KEYS = {'oz-11-10978-fmiii2', 'oz-11-10324-lrf2', 'oz-11-10497-lr-2', 'oz-11-10343-bme2', 'oz-11-10426-bek2'}

TILT = 24   # наклон упора на кадре, градусов от вертикали — одинаковый у всех карточек


def straighten(col, a):
    """Поворачивает упор так, чтобы он стоял под углом TILT к вертикали, и обрезает по содержимому."""
    ys, xs = np.nonzero(a > 0.05)
    pts = np.stack([xs, ys], 1).astype(np.float32)
    c = pts.mean(0)
    _, _, vt = np.linalg.svd(pts - c, full_matrices=False)
    dx, dy = vt[0]
    if dy < 0:
        dx, dy = -dx, -dy
    ang = np.degrees(np.arctan2(dx, dy))          # 0 — вертикально, + — низ уходит вправо
    rot = ang + TILT                               # хотим: верх правее низа (как на фото LIFTAUTOPRO)
    h, w = a.shape
    d = int((h * h + w * w) ** .5) + 4
    M = cv2.getRotationMatrix2D((w / 2, h / 2), -rot, 1.0)
    M[0, 2] += (d - w) / 2; M[1, 2] += (d - h) / 2
    col2 = cv2.warpAffine(col, M, (d, d), flags=cv2.INTER_CUBIC, borderValue=(0, 0, 0))
    a2 = np.clip(cv2.warpAffine(a, M, (d, d), flags=cv2.INTER_CUBIC, borderValue=0), 0, 1)
    ys, xs = np.nonzero(a2 > 0.02)
    y0, y1, x0, x1 = ys.min(), ys.max() + 1, xs.min(), xs.max() + 1
    return np.clip(col2[y0:y1, x0:x1], 0, 1), a2[y0:y1, x0:x1]


def compose(img, found):
    """Ставит найденные упоры на белый кадр. Один упор — дублируем: в комплекте два."""
    canvas = np.ones((H_OUT, W_OUT, 3), np.float32)
    layers = []
    # второй упор берём, только если он той же длины (иначе это другой предмет или упор в перспективе)
    if len(found) >= 2:
        l0 = max(found[0][1][2], found[0][1][3]); l1 = max(found[1][1][2], found[1][1][3])
        if min(l0, l1) / max(l0, l1) < 0.85:
            found = found[:1]
    for mask, (x, y, w, h) in found[:2]:
        col, a = cutout(img, mask)
        p = 8
        y0, x0 = max(0, y - p), max(0, x - p)
        layers.append(straighten(col[y0:y + h + p, x0:x + w + p], a[y0:y + h + p, x0:x + w + p]))
    if len(layers) == 1:
        layers = [layers[0], layers[0]]
    # общий масштаб: самый длинный упор занимает 78 % высоты кадра
    tallest = max(l[1].shape[0] for l in layers)
    total_w = sum(l[1].shape[1] for l in layers)
    sc = min(0.78 * H_OUT / tallest, 0.76 * W_OUT / (total_w + 60))
    sc = min(sc, 2.2)
    gap = 70 if len(layers) == 2 else 0
    scaled = []
    for col, a in layers:
        h, w = a.shape
        nh, nw = max(1, int(h * sc)), max(1, int(w * sc))
        scaled.append((cv2.resize(col, (nw, nh), interpolation=cv2.INTER_AREA), cv2.resize(a, (nw, nh), interpolation=cv2.INTER_AREA)))
    tw = sum(s[1].shape[1] for s in scaled) + gap * (len(scaled) - 1)
    x0 = (W_OUT - tw) // 2
    for col, a in scaled:
        h, w = a.shape
        y0 = int(H_OUT * 0.56 - h / 2)
        y0 = max(20, min(H_OUT - h - 20, y0))
        region = canvas[y0:y0 + h, x0:x0 + w]
        region[:] = region * (1 - a[..., None]) + col * a[..., None]
        x0 += w + gap
    return (canvas * 255).round().astype(np.uint8)


def object_mask(img):
    """Для деталей не вытянутой формы (ручки дверей): самое крупное пятно в центре кадра на белом фоне."""
    H, W = img.shape[:2]
    f = img.astype(np.float32)
    dist = 255 - f.min(axis=2)
    m = (dist > 40).astype(np.uint8) * 255
    b = int(W * 0.06)
    m[:b] = 0; m[-b:] = 0; m[:, :b] = 0; m[:, -b:] = 0
    m = cv2.morphologyEx(m, cv2.MORPH_CLOSE, cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (9, 9)))
    n, lab, st, _ = cv2.connectedComponentsWithStats(m, 8)
    if n < 2:
        return None
    i = 1 + int(np.argmax(st[1:, cv2.CC_STAT_AREA]))
    x, y, w, h, area = st[i]
    if area < 0.03 * H * W:
        return None
    mask = (lab == i).astype(np.uint8) * 255
    # заливаем дырки внутри детали
    ff = mask.copy()
    cv2.floodFill(ff, np.zeros((H + 2, W + 2), np.uint8), (0, 0), 255)
    mask = mask | cv2.bitwise_not(ff)
    return mask, (x, y, w, h)


def remove_watermark(img, mask):
    """Полупрозрачная надпись продавца поверх чёрного пластика: она светлее и с синим оттенком. Закрашиваем по соседям."""
    f = img.astype(np.int16)
    b, r = f[..., 0], f[..., 2]
    lum = img.max(axis=2).astype(np.int16)
    med = cv2.medianBlur(cv2.medianBlur(img, 31), 31).max(axis=2).astype(np.int16)
    body = (med < 110) & (mask > 0)
    wm = (((lum - med > 7) | (b - r > 7)) & body).astype(np.uint8) * 255
    wm = cv2.morphologyEx(wm, cv2.MORPH_OPEN, np.ones((2, 2), np.uint8))
    wm = cv2.dilate(wm, np.ones((7, 7), np.uint8))
    out = cv2.inpaint(img, wm, 9, cv2.INPAINT_TELEA)
    # чёрный пластик без синего отлива
    g = cv2.cvtColor(out, cv2.COLOR_BGR2GRAY)
    soft = cv2.GaussianBlur(body.astype(np.float32), (15, 15), 0)[..., None]
    out = (out * (1 - soft) + cv2.merge([g, g, g]) * soft).astype(np.uint8)
    return out


def compose_object(img, found):
    mask, (x, y, w, h) = found
    img = remove_watermark(img, mask)
    col, a = cutout(img, mask, white=True)
    a = np.where(cv2.erode(mask, np.ones((3, 3), np.uint8)) > 0, np.maximum(a, 0.0), a)
    col, a = col[y:y + h, x:x + w], a[y:y + h, x:x + w]
    sc = min(0.8 * W_OUT / w, 0.7 * H_OUT / h)
    nw, nh = int(w * sc), int(h * sc)
    col = cv2.resize(col, (nw, nh), interpolation=cv2.INTER_AREA); a = cv2.resize(a, (nw, nh), interpolation=cv2.INTER_AREA)
    canvas = np.ones((H_OUT, W_OUT, 3), np.float32)
    x0, y0 = (W_OUT - nw) // 2, int(H_OUT * 0.5 - nh / 2)
    region = canvas[y0:y0 + nh, x0:x0 + nw]
    region[:] = region * (1 - a[..., None]) + col * a[..., None]
    return (canvas * 255).round().astype(np.uint8)


def main():
    meta, src, dst = sys.argv[1], sys.argv[2], sys.argv[3]
    os.makedirs(dst, exist_ok=True)
    items = json.load(open(meta, encoding='utf-8'))
    if isinstance(items, dict):
        items = items['products']
    report = {}
    for it in items:
        key = it['photo_key']
        best = None
        if it.get('kind') == 'handle':
            # первый снимок — с надписями поверх детали; из остальных берём тот, где после чистки меньше всего следов надписи
            cands = []
            for url in it['photos'][1:]:
                p = os.path.join(src, url.rsplit('/', 1)[-1])
                img = load(p) if os.path.isfile(p) else None
                if img is None or not is_white_bg(img):
                    continue
                found = object_mask(img)
                if not found:
                    continue
                out = compose_object(img, found)
                f = out.astype(np.int16)
                blue = int((((f[..., 0] - f[..., 2]) > 8) & (out.max(axis=2) < 200)).sum())
                cands.append((blue, url, out))
            if cands:
                cands.sort(key=lambda c: c[0])
                cv2.imwrite(os.path.join(dst, key + '.jpg'), cands[0][2], [cv2.IMWRITE_JPEG_QUALITY, 90])
                report[key] = cands[0][1]
            else:
                report[key] = None
            continue
        for url in it['photos']:
            p = os.path.join(src, url.rsplit('/', 1)[-1])
            if not os.path.isfile(p) or url in BAD_PHOTOS:
                continue
            img = load(p)
            kind = is_white_bg(img) if img is not None else None
            if not kind or (kind == 'blue' and key in BAD_KEYS):
                continue
            found = struts(img)
            if not found:
                continue
            found.sort(key=lambda f: -f[1][3])
            # лучше снимок с двумя упорами одинаковой длины
            score = (2 if len(found) >= 2 else 1, 1 if len(found) <= 2 else 0)
            if best is None or score > best[0]:
                best = (score, img, found, url)
            if score[0] == 2 and score[1] == 1:
                break
        if best is None:
            report[key] = None
            continue
        out = compose(best[1], best[2])
        cv2.imwrite(os.path.join(dst, key + '.jpg'), out, [cv2.IMWRITE_JPEG_QUALITY, 90])
        report[key] = best[3]
    for left, right in MIRROR.items():
        rp = os.path.join(dst, right + '.jpg')
        if os.path.isfile(rp):
            cv2.imwrite(os.path.join(dst, left + '.jpg'), cv2.flip(cv2.imread(rp), 1), [cv2.IMWRITE_JPEG_QUALITY, 90])
            report[left] = 'отражение ' + right
    json.dump(report, open(os.path.join(dst, 'report.json'), 'w'), ensure_ascii=False, indent=1)
    ok = sum(1 for v in report.values() if v)
    print(f'фото готово: {ok} из {len(report)}')


if __name__ == '__main__':
    main()
