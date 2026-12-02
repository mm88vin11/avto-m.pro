#!/usr/bin/env python3
"""
Тёмная тема: собирает site/assets/css/style.css (и admin-style.css) — основные стили плюс тёмная тема.

Как работает. Проходим по всем правилам site.css (включая @media), находим объявления с «жёсткими» светлыми
цветами — белые и голубые фоны, тёмный текст, светлые рамки и тени — и пишем для того же селектора
тёмный вариант под html[data-theme="dark"]. Цвета переводятся по одной палитре (таблица DARK ниже), поэтому
всё сочетается и проходит контраст WCAG AA. Тёмное правило стоит сразу за своим светлым и не повышает
специфичность (:where), поэтому каскад работает как в светлой теме. Токены (--bg, --card, --ink…) переопределены в dark-base.css,
ручные доработки — там же. Запускать после правок site.css: python3 tools/theme-dark.py
"""
import re, sys, os, colorsys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
JOBS = [('site/assets/css/site.css', 'site/assets/css/dark-base.css', 'site/assets/css/style.css'),
        ('site/assets/css/admin.css', 'site/assets/css/admin-dark-base.css', 'site/assets/css/admin-style.css')]

PFX = ':where(html[data-theme="dark"])'

# Палитра тёмной темы
P = {
    'bg': '#0b1220', 'card': '#121b2d', 'card2': '#172238', 'soft': '#16264a', 'soft2': '#1c2f5a',
    'line': '#263249', 'line2': '#33415c',
    'ink': '#e7edf7', 'ink2': '#c4cfdf', 'muted': '#9aabc2', 'head': '#dbe6ff', 'link': '#8ab4ff',
}


def hex_rgb(h):
    h = h.lstrip('#')
    if len(h) == 3: h = ''.join(c * 2 for c in h)
    return tuple(int(h[i:i + 2], 16) / 255 for i in (0, 2, 4))


def lum(rgb):
    f = lambda v: v / 12.92 if v <= .03928 else ((v + .055) / 1.055) ** 2.4
    r, g, b = (f(x) for x in rgb)
    return .2126 * r + .7152 * g + .0722 * b


def sat(rgb):
    return colorsys.rgb_to_hls(*rgb)[2]


def map_hex(h, role):
    """role: bg | fg | line | shadow"""
    rgb = hex_rgb(h); L = lum(rgb); S = sat(rgb)
    hue = colorsys.rgb_to_hls(*rgb)[0] * 360
    if role == 'bg':
        if L > .93: return P['card'] if S < .35 or L > .985 else P['soft']
        if L > .78:
            if S < .25: return P['card2']
            if 30 <= hue <= 70: return '#33270d'    # жёлтые плашки
            if 90 <= hue <= 170: return '#12301f'   # зелёные
            if hue < 20 or hue > 340: return '#3a1714'  # красные
            return P['soft2']
        return None   # насыщенные и тёмные фоны (синие кнопки, тёмные полосы) не трогаем
    if role == 'fg':
        if L < .05: return P['ink']
        if L < .12: return P['ink2'] if S < .5 else P['head']
        if L < .32 and S < .45: return P['muted']
        if L < .32 and S >= .45:
            # насыщенный тёмный цвет текста (тёмно-синий, коричневый) → светлее
            if 30 <= hue <= 60: return '#f0c46a'
            if 90 <= hue <= 170: return '#5fd69a'
            if hue < 20 or hue > 340: return '#ff8f84'
            return P['link']
        return None
    if role == 'line':
        if L > .6: return P['line'] if L > .8 else P['line2']
        return None
    return None


RGBA = re.compile(r'rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*(?:,\s*([\d.]+)\s*)?\)')
HEX = re.compile(r'#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b')


def map_value(prop, val):
    prop = prop.strip().lower()
    v = val
    if prop in ('color', 'fill', 'stroke', 'caret-color', '-webkit-text-fill-color', 'text-decoration-color'):
        role = 'fg'
    elif prop.startswith('background') or prop in ('--glass',):
        role = 'bg'
    elif prop in ('outline', 'outline-color'):
        # рамка фокуса — всегда яркая и заметная
        nv = RGBA.sub('var(--link)', HEX.sub('var(--link)', val))
        return nv if nv != val else None
    elif prop.startswith('border') or prop == 'column-rule':
        role = 'line'
    elif prop == 'box-shadow':
        role = 'shadow'
    else:
        return None
    # текст ссылок и акцента: светлее, чтобы читался на тёмном
    if role == 'fg':
        v2 = re.sub(r'var\(--(navy|navy-t|navy-2|bar)\)', 'var(--head-ink)', v)
        v2 = re.sub(r'var\(--primary\)', 'var(--link)', v2)
        v2 = re.sub(r'var\(--primary-h\)', 'var(--link-h)', v2)
        if v2 != v: v = v2
    if role == 'bg':
        v = re.sub(r'var\(--navy-t\)', 'var(--navy-t)', v)

    def rep_hex(m):
        if role == 'shadow':
            return m.group(0)
        r = map_hex(m.group(0), role)
        return r or m.group(0)

    def rep_rgba(m):
        r, g, b = int(m.group(1)), int(m.group(2)), int(m.group(3))
        a = float(m.group(4)) if m.group(4) is not None else 1.0
        L = lum((r / 255, g / 255, b / 255))
        if role == 'shadow':
            if L < .1: return 'rgba(0, 0, 0, %s)' % round(min(.85, a * 2.2 + .05), 2)
            if L > .9 and a > .3: return 'rgba(255, 255, 255, %s)' % round(min(.08, a * .1), 3)
            return m.group(0)
        if role == 'bg' and L > .9: return 'rgba(18, 27, 45, %s)' % a
        if role == 'bg' and L < .1 and a < .2: return 'rgba(255, 255, 255, %s)' % round(min(.12, a * 1.6), 3)
        if role == 'line' and L > .85 and a > .4: return 'rgba(255, 255, 255, %s)' % round(a * .14, 3)
        if role == 'line' and L < .2: return 'rgba(255, 255, 255, %s)' % round(min(.16, a * 1.6), 3)
        if role == 'fg' and L < .15: return 'rgba(231, 237, 247, %s)' % a
        return m.group(0)

    if role == 'shadow':
        v = HEX.sub(lambda m: (P['line'] if lum(hex_rgb(m.group(0))) > .7 else m.group(0)), v)
    else:
        v = HEX.sub(rep_hex, v)
    v = RGBA.sub(rep_rgba, v)
    return v if v != val else None


def strip_comments(css):
    return re.sub(r'/\*.*?\*/', '', css, flags=re.S)


def parse(css):
    """Возвращает список (prelude, body) верхнего уровня; для @media/@supports body — вложенный список."""
    out, i, n = [], 0, len(css)
    while i < n:
        j = css.find('{', i)
        if j < 0: break
        pre = css[i:j].strip()
        depth, k = 1, j + 1
        while k < n and depth:
            if css[k] == '{': depth += 1
            elif css[k] == '}': depth -= 1
            k += 1
        body = css[j + 1:k - 1]
        if pre.startswith('@media') or pre.startswith('@supports') or pre.startswith('@layer'):
            out.append((pre, parse(body)))
        elif pre.startswith('@'):
            out.append((pre, '\0' + body))   # @font-face, @keyframes — как есть
        else:
            out.append((pre, body))
        i = k
    return out


def prefix_sel(sel):
    parts = []
    for s in split_sel(sel):
        s = s.strip()
        if not s: continue
        if s.startswith(':root'): s = ':root:where([data-theme="dark"])' + s[5:]
        elif s.startswith('html'): s = 'html:where([data-theme="dark"])' + s[4:]
        else: s = PFX + ' ' + s
        parts.append(s)
    return ', '.join(parts)


def split_sel(sel):
    parts, depth, cur = [], 0, ''
    for ch in sel:
        if ch == '(': depth += 1
        elif ch == ')': depth -= 1
        if ch == ',' and depth == 0: parts.append(cur); cur = ''
        else: cur += ch
    parts.append(cur)
    return parts


def decls(body):
    res = []
    for d in split_decl(body):
        if ':' not in d: continue
        p, v = d.split(':', 1)
        res.append((p.strip(), v.strip()))
    return res


def split_decl(body):
    parts, depth, cur = [], 0, ''
    for ch in body:
        if ch == '(': depth += 1
        elif ch == ')': depth -= 1
        if ch == ';' and depth == 0: parts.append(cur); cur = ''
        else: cur += ch
    parts.append(cur)
    return [p.strip() for p in parts if p.strip()]


def gen(rules, indent=''):
    """Полный файл: каждое исходное правило, а сразу за ним — его тёмный вариант (тот же порядок каскада)."""
    out = []
    for pre, body in rules:
        if isinstance(body, list):
            inner = gen(body, indent + '  ')
            out.append(indent + pre + ' {\n' + '\n'.join(inner) + '\n' + indent + '}')
            continue
        if body.startswith('\0'):
            out.append(indent + pre + ' {' + body[1:] + '}')
            continue
        out.append(indent + pre + ' {' + body.strip() + '}')
        if pre.startswith(':root') and '--' in body:
            continue   # токены — в dark-base.css
        ch = []
        for p, v in decls(body):
            if p.startswith('--'): continue
            nv = map_value(p, v)
            if nv is not None: ch.append('%s: %s' % (p, nv))
        if ch:
            out.append(indent + prefix_sel(pre) + ' { ' + '; '.join(ch) + '; }')
    return out


def main():
    for src, base, dst in JOBS:
        sp, bp, dp = (os.path.join(ROOT, x) for x in (src, base, dst))
        if not os.path.isfile(sp): continue
        css = strip_comments(open(sp, encoding='utf-8').read())
        rules = gen(parse(css))
        head = '/* Собрано tools/theme-dark.py: %s + тёмная тема. Не править руками — правьте %s и %s и запустите скрипт */\n' % (src, src, base)
        tail = open(bp, encoding='utf-8').read() if os.path.isfile(bp) else ''
        open(dp, 'w', encoding='utf-8').write(head + '\n'.join(rules) + '\n\n' + tail)
        print('%s: %d правил, тёмных %d' % (dst, len(rules), sum(1 for r in rules if 'data-theme="dark"' in r)))


if __name__ == '__main__':
    main()
