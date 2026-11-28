// Документы для заказчика и исполнителя: docs/print/*.html → PDF в docs/.
// node tools/pdf.mjs
import { createRequire } from 'module';
import path from 'path';
import { fileURLToPath } from 'url';
const { chromium } = createRequire(import.meta.url)('playwright');
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DOCS = [
  ['zakazchiku.html', 'AVTO-M — что нужно от вас.pdf'],
  ['razrabotchiku.html', 'AVTO-M — план запуска и сдачи.pdf'],
];
const browser = await chromium.launch();
const page = await browser.newPage();
for (const [src, out] of DOCS) {
  await page.goto('file://' + path.join(root, 'docs/print', src), { waitUntil: 'load' });
  await page.evaluate(() => document.fonts.ready);
  const title = await page.title();
  await page.pdf({
    path: path.join(root, 'docs', out), preferCSSPageSize: true, printBackground: true, displayHeaderFooter: true,
    headerTemplate: '<span></span>',
    footerTemplate: `<div style="width:100%;padding:0 15mm;font:8px sans-serif;color:#8a97ab;display:flex;justify-content:space-between"><span>${title.replace(/</g, '&lt;')}</span><span><span class="pageNumber"></span> / <span class="totalPages"></span></span></div>`,
  });
  console.log('Готово:', out);
}
await browser.close();
