// Run against a local installation with a configured owner. Uses only dummy input.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const base = 'http://127.0.0.1:' + Number(process.argv[2] || 8814);

(async () => {
  const browser = await chromium.launch();
  try {
    for (const mode of ['old', 'blocked', 'normal']) {
      const page = await browser.newPage();
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.addInitScript(mode => {
        if (mode === 'old') {
          localStorage.setItem('avtom-cart', '[null,{"id":"17","qty":"2"}]');
          localStorage.setItem('avtom-cmp', '{}');
          localStorage.setItem('avtom-recent', '[null]');
        }
        if (mode === 'blocked') {
          const denied = { get() { throw new DOMException('Blocked', 'SecurityError'); } };
          Object.defineProperty(window, 'localStorage', denied);
          Object.defineProperty(window, 'sessionStorage', denied);
          Object.defineProperty(document, 'cookie', denied);
        }
      }, mode);
      for (const path of ['/', '/catalog', '/cart', '/compare', '/admin/login']) {
        const response = await page.goto(base + path);
        assert.equal(response.status(), 200);
        assert(await page.locator('h1').first().isVisible(), path);
        if (mode === 'old' && path === '/') {
          assert.equal(await page.locator('[data-count="cart"]').first().textContent(), '1');
        }
      }
      if (mode === 'blocked') {
        await page.context().clearCookies();
        await page.fill('[name=login]', 'fixture');
        await page.fill('[name=password]', 'fixture');
        await page.click('button[type=submit]');
        assert.match(await page.locator('.a-flash-err').innerText(), /cookie/);
      }
      assert.deepEqual(errors, []);
      console.log('OK: browser storage', mode);
      await page.close();
    }
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
