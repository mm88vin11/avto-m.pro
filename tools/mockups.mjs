// PDF-макеты для заказчика: каждая страница сайта — слайд 1920×1080 с окном браузера (компьютер) и телефоном.
// Снимки делаются с живого сайта, поэтому макеты всегда совпадают с текущей версией.
// Рамки не накладываются: размеры окон заданы в пикселях слайда, раскладка — сеткой без абсолютных сдвигов.
// node tools/mockups.mjs [адрес сайта] [файл.pdf]
//   по умолчанию: http://localhost:8080 → docs/mockups/AVTO-M-maketi-v<версия>.pdf
import { createRequire } from 'module';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
const { chromium } = createRequire(import.meta.url)('playwright');
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const base = (process.argv[2] || 'http://localhost:8080').replace(/\/$/, '');
const ver = fs.readFileSync(path.join(root, 'site/app/lib/bootstrap.php'), 'utf8').match(/APP_VERSION', '([^']+)/)[1].replace(/\.0$/, '');
const out = process.argv[3] || path.join(root, `docs/mockups/AVTO-M-maketi-v${ver}.pdf`);
const tmp = fs.mkdtempSync(path.join(process.env.TMPDIR || '/tmp', 'am-mock-'));

// страницы: адрес, название слайда, подпись; more — дополнительный слайд с продолжением страницы
const browser = await chromium.launch();
const probe = await browser.newPage();
await probe.goto(base + '/sitemap.xml');
const locs = [...(await probe.content()).matchAll(/<loc>([^<]+)/g)].map((m) => new URL(m[1].replace(/&amp;/g, '&')).pathname);
await probe.close();
const prod = locs.find((u) => u.startsWith('/product/gazovye')) || locs.find((u) => u.startsWith('/product/'));
const prod2 = locs.find((u) => u.startsWith('/product/rasshiritelnyy')) || prod;
const cat1 = locs.find((u) => u.startsWith('/catalog/gazovye')) || '/catalog';
const cat2 = locs.find((u) => u.startsWith('/catalog/rasshiritelnye')) || '/catalog';
const brand = locs.find((u) => u.startsWith('/brand/')) || '/catalog';
const car = locs.filter((u) => /^\/avto\/[^/]+\/[^/]+$/.test(u))[0] || '/avto';
const PAGES = [
  { u: '/', t: 'Главная', s: 'Баннеры заказчика, каталог, подбор по автомобилю, популярные товары, марки, вопросы', more: 2 },
  { u: '/catalog', t: 'Каталог', s: 'Все разделы с фото, фильтры по автомобилю и параметрам, сортировка', more: 1 },
  { u: cat1, t: 'Раздел: газовые упоры', s: 'Обложка раздела, фильтры, карточки как на маркетплейсе', more: 1 },
  { u: cat2, t: 'Раздел: расширительные бачки', s: 'Тот же шаблон раздела с другим фото и фильтрами' },
  { u: prod, t: 'Карточка товара', s: 'Фото, артикул, характеристики, совместимость, Wildberries и Ozon, запрос наличия', more: 1 },
  { u: prod2, t: 'Карточка товара: бачок', s: 'Карточка с другим набором характеристик' },
  { u: '/podbor', t: 'Подбор по автомобилю', s: 'Квиз «Подбор за 30 секунд» и подбор упора по старому', more: 1 },
  { u: '/avto', t: 'Автомобили', s: 'Марки и модели — подбор от машины к детали' },
  { u: car, t: 'Модель автомобиля', s: 'Детали, которые подходят к выбранной модели' },
  { u: brand, t: 'Производитель', s: 'Страница марки производителя и её товары' },
  { u: '/search?q=' + encodeURIComponent('упор'), t: 'Поиск', s: 'Поиск по названию, артикулу и номеру, с опечатками и в другой раскладке' },
  { u: '/search?q=' + encodeURIComponent('нетакойдетали'), t: 'Поиск: ничего не найдено', s: 'Подсказка, что делать дальше, и заявка на подбор' },
  { u: '/cart', t: 'Корзина', s: 'Список запроса сохраняется между страницами и уходит одной заявкой', fill: true },
  { u: '/cart', t: 'Корзина: пустая', s: 'Пустое состояние с иллюстрацией и путём в каталог' },
  { u: '/compare', t: 'Сравнение', s: 'Сравнение до шести товаров по характеристикам', fill: true },
  { u: '/about', t: 'О компании', s: 'Тексты, фото и преимущества из админки' },
  { u: '/partners', t: 'Автосервисам', s: 'Преимущества и сотрудничество: четыре карточки и обращение для партнёров' },
  { u: '/how-to-buy', t: 'Как купить', s: 'Шаги покупки на сайте и на маркетплейсах' },
  { u: '/contacts', t: 'Контакты', s: 'Телефон, почта, адрес, часы, форма и маршрут в Яндекс Картах' },
  { u: '/karta-sajta', t: 'Карта сайта', s: 'Все разделы, товары и автомобили одним списком' },
  { u: '/legal/privacy', t: 'Политика обработки данных', s: 'Документы по 152-ФЗ — отдельные страницы' },
  { u: '/takoy-stranicy-net', t: 'Страница 404', s: 'Иллюстрация, поиск и путь на главную' },
  { u: '/', t: 'Окно при уходе с сайта', s: 'Настраивается в админке: текст, промокод, задержка, показ на телефоне', xpop: true },
];

const DESK = { w: 1440, h: 900 }, PHONE = { w: 390, h: 844 };
async function ctxFor(mob) {
  const c = await browser.newContext({ viewport: mob ? { width: PHONE.w, height: PHONE.h } : { width: DESK.w, height: DESK.h }, deviceScaleFactor: mob ? 2 : 1, isMobile: mob, hasTouch: mob, reducedMotion: 'reduce' });
  const u = new URL(base);
  await c.addCookies([{ name: 'avtom_consent', value: 'necessary', domain: u.hostname, path: '/' }]);
  return c;
}
const desk = await ctxFor(false), phone = await ctxFor(true);
async function shoot(ctx, pg, i, mob) {
  const p = await ctx.newPage();
  await p.addInitScript((fill) => {
    try {
      localStorage.setItem('avtom-xpop', String(Date.now()));
      if (fill) { localStorage.setItem('avtom-cart', JSON.stringify([{ id: 1, qty: 2 }, { id: 2, qty: 1 }, { id: 3, qty: 1 }])); localStorage.setItem('avtom-cmp', JSON.stringify([1, 2, 3])); }
      else { localStorage.removeItem('avtom-cart'); localStorage.removeItem('avtom-cmp'); }
    } catch (e) {}
  }, !!pg.fill);
  await p.goto(base + pg.u, { waitUntil: 'networkidle' });
  // прогнать страницу: догрузить ленивые картинки и шрифты, вернуться наверх
  await p.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += 700) { scrollTo(0, y); await new Promise((r) => setTimeout(r, 50)); } scrollTo(0, 0); await document.fonts.ready; await Promise.all([...document.images].map((im) => im.complete ? 0 : new Promise((r) => { im.onload = im.onerror = r; setTimeout(r, 3000); }))); });
  await p.waitForTimeout(400);
  if (pg.xpop) { await p.evaluate(() => { const x = document.querySelector('[data-xpop]'); if (x && x.showModal) x.showModal(); }); await p.waitForTimeout(500); }
  const shots = [];
  const n = 1 + (pg.more || 0) * (mob ? 2 : 1);
  for (let k = 0; k < n; k++) {
    if (k) {
      const vh = mob ? PHONE.h : DESK.h;
      await p.evaluate((y) => { scrollTo(0, y); }, Math.round(k * vh * 0.92));
      await p.waitForTimeout(200);
      await p.evaluate(() => scrollBy(0, -30)); // лёгкое движение вверх — шапка на месте, как у человека
      await p.waitForTimeout(350);
    }
    const f = path.join(tmp, `${i}-${mob ? 'm' : 'd'}-${k}.jpg`);
    await p.screenshot({ path: f, type: 'jpeg', quality: 84 });
    shots.push(f);
  }
  await p.close();
  return shots;
}
const data = [];
for (const [i, pg] of PAGES.entries()) {
  const d = await shoot(desk, pg, i, false), m = await shoot(phone, pg, i, true);
  data.push({ ...pg, d, m });
  console.log('снято:', pg.t);
}
const b64 = (f) => 'data:image/jpeg;base64,' + fs.readFileSync(f).toString('base64');
const font = (f) => 'data:font/woff2;base64,' + fs.readFileSync(path.join(root, 'site/assets/fonts', f)).toString('base64');
const logo = 'data:image/png;base64,' + fs.readFileSync(path.join(root, 'site/assets/img/logo-white.png')).toString('base64');
const host = 'avto-m.pro';
const browserFrame = (img, url) => `<figure class="win"><div class="bar"><i></i><i></i><i></i><span>${host}${url === '/' ? '' : url.replace(/\?.*/, '')}</span></div><img src="${img}" alt=""></figure>`;
const phoneFrame = (img) => `<figure class="ph"><img src="${img}" alt=""></figure>`;
let num = 0;
const slides = [];
slides.push(`<section class="s cover"><img class="logo" src="${logo}" alt=""><h1>AVTO-M · макеты сайта</h1><p>Версия ${ver} · ${data.length} экранов · компьютер и телефон</p><p>Снимки сделаны с работающего сайта: что на слайде — то и на сайте</p><p class="dt">${new Date().toLocaleDateString('ru-RU', { day: 'numeric', month: 'long', year: 'numeric' })}</p></section>`);
for (const pg of data) {
  num++;
  const head = (cont) => `<header><b class="n">${String(num).padStart(2, '0')}</b><h2>${pg.t}${cont ? ' <em>· продолжение</em>' : ''}</h2><p>${pg.s}</p></header>`;
  slides.push(`<section class="s">${head(false)}<div class="row">${browserFrame(b64(pg.d[0]), pg.u)}${phoneFrame(b64(pg.m[0]))}</div></section>`);
  for (let k = 1; k <= (pg.more || 0); k++) {
    slides.push(`<section class="s">${head(true)}<div class="row">${browserFrame(b64(pg.d[k]), pg.u)}${phoneFrame(b64(pg.m[2 * k - 1]))}${phoneFrame(b64(pg.m[2 * k]))}</div></section>`.replace('class="row"', 'class="row three"'));
  }
}
const html = `<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>AVTO-M — макеты сайта, версия ${ver}</title><style>
@font-face{font-family:O;src:url(${font('onest-cyrillic-wght-normal.woff2')}) format("woff2");font-weight:100 900}
@font-face{font-family:O;src:url(${font('onest-latin-wght-normal.woff2')}) format("woff2");font-weight:100 900;unicode-range:U+0000-00FF}
@font-face{font-family:M;font-style:italic;font-weight:800;src:url(${font('montserrat-cyrillic-800-italic.woff2')}) format("woff2")}
@font-face{font-family:M;font-style:italic;font-weight:800;src:url(${font('montserrat-latin-800-italic.woff2')}) format("woff2");unicode-range:U+0000-00FF}
@page{size:1920px 1080px;margin:0}
*{box-sizing:border-box}html,body{margin:0;background:#eef3fb}
body{font:400 20px/1.4 O,sans-serif;color:#0d1a2d;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.s{width:1920px;height:1080px;overflow:hidden;break-after:page;padding:56px 80px 64px;display:flex;flex-direction:column;gap:36px;background:linear-gradient(180deg,#f4f7fc,#e8eef8)}
.s:last-child{break-after:auto}
header{display:grid;grid-template-columns:auto 1fr;column-gap:20px;align-items:center}
header .n{grid-row:span 2;display:grid;place-items:center;width:64px;height:64px;border-radius:18px;background:linear-gradient(180deg,#154aa8,#0b2c72);color:#fff;font:italic 800 26px/1 M}
header h2{margin:0;font:italic 800 38px/1.1 M;color:#0b2a6b}header h2 em{font-style:italic;color:#5d6c83}
header p{margin:4px 0 0;color:#46566e;font-size:21px}
.row{flex:1;min-height:0;display:flex;align-items:flex-start;justify-content:center;gap:56px}
.win{margin:0;flex:none;width:1180px;border-radius:18px;overflow:hidden;background:#fff;box-shadow:0 0 0 1px rgba(11,42,107,.12),0 30px 60px -30px rgba(11,44,114,.45)}
.win .bar{display:flex;align-items:center;gap:8px;height:40px;padding:0 16px;background:#f1f4f9;border-bottom:1px solid #e2e8f1}
.win .bar i{width:12px;height:12px;border-radius:50%;background:#d3dae6}
.win .bar span{margin-left:16px;flex:1;max-width:560px;height:26px;padding:0 14px;border-radius:13px;background:#fff;font-size:14px;line-height:26px;color:#5d6c83;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.win img{display:block;width:1180px;height:737.5px}
.ph{margin:0;flex:none;width:384px;padding:12px;border-radius:52px;background:#0d1a2d;box-shadow:0 30px 60px -28px rgba(11,44,114,.6)}
.ph img{display:block;width:360px;height:779px;border-radius:40px}
.three .win{width:1000px}.three .win img{width:1000px;height:625px}
.three{gap:40px}.three .ph{width:330px;padding:10px;border-radius:46px}.three .ph img{width:310px;height:671px;border-radius:36px}
.cover{justify-content:center;gap:10px;padding:0 140px;background:linear-gradient(120deg,#0b2c72,#1557d8);color:#dbe7ff}
.cover .logo{width:320px;height:auto;margin-bottom:40px}
.cover h1{margin:0 0 16px;font:italic 800 84px/1.05 M;color:#fff}.cover p{margin:0;font-size:28px}.cover .dt{margin-top:28px;color:#fff;font-weight:600}
</style></head><body>${slides.join('\n')}</body></html>`;
const hf = path.join(tmp, 'mockups.html');
fs.writeFileSync(hf, html);
const pp = await browser.newPage();
await pp.goto('file://' + hf, { waitUntil: 'load' });
await pp.evaluate(() => document.fonts.ready);
// проверка раскладки: ни одна рамка не выходит за слайд и не пересекает соседнюю
const bad = await pp.evaluate(() => {
  const out = [];
  document.querySelectorAll('.s').forEach((s, i) => {
    const sb = s.getBoundingClientRect(), fr = [...s.querySelectorAll('figure,header')].map((f) => f.getBoundingClientRect());
    fr.forEach((r, k) => {
      if (r.left < sb.left || r.right > sb.right || r.top < sb.top || r.bottom > sb.bottom) out.push(`слайд ${i + 1}: рамка ${k + 1} за краем`);
      fr.slice(k + 1).forEach((q, j) => { if (r.left < q.right - 1 && q.left < r.right - 1 && r.top < q.bottom - 1 && q.top < r.bottom - 1) out.push(`слайд ${i + 1}: рамки ${k + 1} и ${k + j + 2} пересекаются`); });
    });
  });
  return out;
});
if (bad.length) { console.error(bad.join('\n')); process.exit(1); }
await pp.pdf({ path: out, width: '1920px', height: '1080px', printBackground: true, preferCSSPageSize: true });
await browser.close();
fs.rmSync(tmp, { recursive: true, force: true });
console.log('Готово:', out, (fs.statSync(out).size / 1048576).toFixed(1) + ' МБ,', slides.length, 'слайдов');
