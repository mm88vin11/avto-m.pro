#!/usr/bin/env python3
"""Isolated AVTO-M browser audit. Requires PHP CLI, Playwright and Chromium."""
import argparse
import os
from pathlib import Path
import secrets
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
from contextlib import closing
from playwright.sync_api import sync_playwright

TOOLS = Path(__file__).resolve().parent
PHP = ['php', '-d', 'sendmail_path=/bin/false', '-d', 'allow_url_fopen=0', '-d',
       'disable_functions=curl_init,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect,mail']
BOOT = 'require "site/app/lib/bootstrap.php";require APP_DIR."/commerce/core.php";'
if not __debug__:
    raise SystemExit('Run without -O to enable test assertions.')


def install(src, root):
    if not (src / 'index.php').is_file():
        src = src / 'site'
    if not (src / 'app/commerce/checkout_guard.sql').is_file():
        raise SystemExit('Expected an AVTO-M project or site with checkout protection.')
    target = root / 'site'
    for path in src.rglob('*'):
        rel = path.relative_to(src)
        if rel.parts[0] not in ('assets', 'app', 'index.php', 'favicon.ico', 'admin-sw.js', 'admin.webmanifest'):
            continue
        if rel.parts[0] == 'app' and (len(rel.parts) < 2 or rel.parts[1] not in ('lib','commerce','views','seed','admin','jobs')):
            continue
        if path.name == 'config.php' or not path.is_file() or path.is_symlink():
            continue
        dest = target / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(path, dest)
    (root / 'tools').mkdir()
    shutil.copyfile(TOOLS / 'dev-router.php', root / 'tools/dev-router.php')
    shutil.copyfile(TOOLS / 'payment-browser-fixture.php', target / 'app/config.php')


class Audit:
    def __init__(self, browser, root, url, password, db, shots, env):
        self.browser, self.root, self.url, self.password = browser, root, url, password
        self.db, self.shots, self.env = db, shots, env
        self.errors = []

    def page(self, width=375):
        p = self.browser.new_page(locale='ru-RU', viewport={'width': width, 'height': 820}, service_workers='block')
        p.set_default_timeout(30000)
        p.route('**/*', lambda r: r.continue_() if r.request.url.startswith((self.url + '/', 'data:', 'blob:')) else r.abort())
        p.on('pageerror', lambda e: self.errors.append(str(e)))
        self.p = p

    def calls(self):
        log = self.root / 'data/provider.calls'
        return log.read_text() if log.exists() else ''

    def get(self, path):
        response = self.p.goto(self.url + path, wait_until='domcontentloaded')
        assert response.status == 200 and self.p.url.startswith(self.url + '/'), (path, response.status)
        self.layout()

    def layout(self):
        assert self.p.evaluate('document.documentElement.scrollWidth <= innerWidth'), self.p.url

    def text(self):
        return self.p.locator('.cm').inner_text()

    def shoot(self, name, panel=None):
        if self.shots:
            (panel or self.p).screenshot(path=self.shots / (name + '.png'))

    def form(self, task):
        return self.p.locator('input[name=task][value="' + task + '"]').locator('..')

    def submit(self, task, selector='button[type=submit]:visible'):
        f = self.form(task)
        with self.p.expect_navigation(wait_until='domcontentloaded'):
            f.locator(selector).last.click()
        assert not self.p.locator('.cm-warning[role=alert]').count(), self.text()[:600]
        self.layout()

    def replay(self, path, fields):
        return self.p.request.post(self.url + path, form=fields, max_redirects=0)

    def first(self, query):
        return self.db.execute(query).fetchone()[0]

    def login(self, who='buyer'):
        assert '/account/login' in self.p.url
        self.p.locator('[name=email]:visible').first.fill(who + '@example.invalid')
        self.p.locator('[name=password]:visible').first.fill(self.password)
        self.submit('login')

    def admin(self, role, width):
        self.page(width)
        p = self.p
        self.get('/admin/login')
        p.locator('[name=login]:visible').first.fill(role)
        p.locator('[name=password]:visible').first.fill(self.password)
        with p.expect_navigation(wait_until='domcontentloaded'):
            p.locator('button[type=submit]').first.click()
        p.wait_for_timeout(750)
        skip = p.get_by_text('Пропустить', exact=True).first
        if skip.is_visible():
            skip.click()
        if role == 'test-catalog':
            before = self.calls()
            for path in ('orders?id=1','returns?sale=1','settlement','connections','jobs'):
                response = p.request.get(self.url + '/admin/commerce/' + path, max_redirects=0)
                assert response.status == 403 and 'OUT-100' not in response.text(), path
            assert self.replay('/admin/commerce/orders?id=1', dict(task='parcel', id='1')).status == 403
            assert self.calls() == before
            p.close()
            return
        self.get('/admin/commerce/orders?id=1&receipt=income#receipts')
        if role == 'test-manager':
            assert not p.locator('#receipts,#ozon-return,#yoo-receipts').count()
            before = self.calls()
            token = p.locator('input[name=_csrf]').first.input_value()
            for task in ['yoo_receipts', 'payment_check', 'shipping_status', 'ozon_delivery_return',
                         'ozon_delivery_search', 'payback_send', 'delivery']:
                response = self.replay('/admin/commerce/orders?id=1', dict(task=task, id='1', _csrf=token, confirm='1'))
                assert 'Это действие доступно владельцу' in response.text(), task
            assert self.calls() == before
            assert p.request.get(self.url + '/admin/commerce/connections', max_redirects=0).status in (403, 404)
            assert p.request.get(self.url + '/admin/commerce/settlement', max_redirects=0).status in (403, 404)
            assert not p.locator('a[href*="/admin/commerce/settlement"]').count()
            p.close()
            return
        panel = p.locator('#yoo-receipts')
        assert 'Чеки оплаты' in panel.inner_text() and 'ФД 741' not in panel.inner_text()
        before = self.calls()
        bad = self.form('yoo_receipts').evaluate('(f) => Object.fromEntries(new FormData(f))')
        assert self.replay('/admin/commerce/settlement', dict(bad, confirm='1')).status == 405
        bad.update(_csrf='bad', confirm='1')
        response = self.replay('/admin/commerce/orders?id=1', bad)
        assert response.status != 500 and self.calls() == before
        panel.locator('[name=confirm]').check()
        self.submit('yoo_receipts')
        assert 'ФД 741' in panel.inner_text() and 'совпадают' in panel.inner_text()
        assert not self.first('SELECT count(*) FROM cm_receipt_review')
        self.shoot('receipts-' + str(width), panel)
        self.get('/admin/commerce/orders?id=1#ozon-return')
        panel = p.locator('#ozon-return')
        if width == 375:
            panel.locator('[name=waybill]').fill('BACK-10')
            panel.locator('[name=confirm]').check()
            self.submit('ozon_delivery_return')
        self.submit('ozon_delivery_refresh')
        panel.locator('summary').first.click()
        assert 'Получен продавцом' in panel.inner_text()
        assert self.first('SELECT count(*) FROM cm_ozon_return_event') == 2
        assert not self.first('SELECT count(*) FROM cm_refund WHERE sale=1')
        self.shoot('reverse-' + str(width), panel)
        self.get('/admin/commerce/connections?section=delivery&key=ozon#ozon-methods')
        panel = p.locator('#ozon-methods')
        if width == 375:
            panel.locator('[name=query]').fill('Склад')
            self.submit('ozon_delivery_search')
            self.shoot('methods-choose', panel)
            panel.locator('[name=confirm]').check()
            self.submit('ozon_delivery_choose')
        self.submit('ozon_delivery_verify')
        assert 'Москва · Склад' in panel.inner_text() and 'private-' not in panel.inner_text()
        assert p.locator('[name=shipment_method_id]').input_value() == '42'
        assert not p.locator('[name=enabled]').is_checked()
        self.shoot('methods-' + str(width), panel)
        before = self.calls()
        self.get('/admin/commerce/settlement?ref=OUT-100')
        assert 'Чек оплаты' in self.text() and 'Ozon сообщил о возврате' in self.text(), self.text()[:900]
        assert 'private-' not in self.text() and 'PAYBACK-T1' not in self.text()
        self.shoot('settlement-' + str(width))
        p.locator('#task-filters summary').click()
        p.locator('.cm [name=kind]').select_option('reverse')
        with p.expect_navigation(wait_until='domcontentloaded'):
            p.get_by_role('button', name='Найти', exact=True).click()
        assert 'Чек оплаты' not in self.text() and 'Ozon сообщил о возврате' in self.text()
        with p.expect_navigation(wait_until='domcontentloaded'):
            p.locator('a[href*="#ozon-return"]').click()
        assert p.url.endswith('/admin/commerce/orders?id=1#ozon-return')
        assert self.calls() == before
        p.close()

    def payments(self):
        self.page()
        self.get('/account/login')
        self.login()
        for sale in (3, 4, 5, 2):
            self.get('/account/orders?id=' + str(sale))
            self.submit('pay')
            self.shoot('payment-' + str(sale))
            text = self.text()
            assert 'private-' not in text and '429' not in text
            if sale in (3, 4):
                assert 'Связаться с магазином' in text and not self.form('pay').count()
            if sale == 3:
                assert 'по Москве' in text
            if sale == 5:
                assert 'открыть не удалось' in text
            if sale == 2:
                assert 'Вернуться к заказу' in text and self.p.locator('a[href="https://yookassa.ru/pay/test"]').count() == 1
        invoice = self.first('SELECT id FROM cm_payment WHERE sale=2')
        self.p.close()
        self.page()
        callback = '/account/orders?check=' + str(invoice)
        self.get(callback)
        self.login()
        assert self.p.url.endswith('/account/orders?id=2') and 'Платёж подтверждён' in self.text()
        self.get(callback)
        assert self.first('SELECT COUNT(*) FROM cm_ledger WHERE sale=2 AND amount>0') == 1
        assert self.first('SELECT receipt_registration FROM cm_payment WHERE sale=2') == 'pending'
        for reference in ('check=', 'check[]=invalid', 'check=99999'):
            self.get('/account/orders?' + reference)
            assert 'Счёт не найден' in self.text() and self.p.locator('[name=query]').count()
        self.p.close()

    def returns(self):
        self.page()
        self.get('/account/orders?id=1')
        self.login()
        assert self.p.url.endswith('/account/orders?id=1')
        self.p.locator('summary:text-is("Оформить возврат")').first.click()
        form = self.form('return')
        form.locator('[name=reason]').fill('Повреждён корпус')
        fields = form.evaluate('(f) => Object.fromEntries(new FormData(f))')
        self.submit('return')
        assert self.p.url.endswith('/account/returns#claim-1') and 'На рассмотрении' in self.text()
        assert self.replay('/account/orders?id=1', fields).status == 303
        assert self.first('SELECT count(*) FROM cm_return') == 1
        self.shoot('return-registered')
        def staff(source):
            subprocess.run(PHP + ['-r', BOOT + source], cwd=self.root, env=self.env, check=True)
        staff("cm_return_update(1,'approved','QA');cm_return_update(1,'received','QA');cm_inspect_return(1,1,'','QA');")
        self.get('/account/returns?sale=1')
        assert 'Ожидает выплаты' in self.text() and 'PAYBACK-T1' not in self.text()
        self.shoot('return-awaiting')
        staff("cm_settle_return(1,(int)q_val('SELECT amount FROM cm_return WHERE id=1'),'BANK-123','QA');")
        self.get('/account/returns?sale=1')
        assert 'Выплата зарегистрирована' in self.text() and 'BANK-123' in self.text()
        self.shoot('return-paid')
        self.get('/account/orders?id=1')
        assert 'Часть товаров возвращена' in self.text()
        self.get('/account/returns?sale=6')
        assert 'Отмена заказа' in self.text() and 'PAYBACK-T1' in self.text() and 'BANK-123' not in self.text()
        self.shoot('return-cancelled')
        self.p.close()
        self.page()
        self.get('/account/login')
        self.login('other')
        before = self.calls()
        self.get('/account/orders?check=1')
        assert 'Счёт не найден' in self.text()
        self.get('/account/returns?sale=1')
        assert 'BANK-123' not in self.text() and 'не найдены' in self.text()
        self.get('/account/orders?id=1')
        assert 'Заказ не найден' in self.text()
        self.get('/account/profile')
        fields['_csrf'] = self.p.locator('[name=_csrf]').first.input_value()
        response = self.replay('/account/orders?id=1', fields)
        assert 'Заказ не найден' in response.text() and self.first('SELECT count(*) FROM cm_return') == 1
        assert self.calls() == before
        self.p.close()

    def checkout(self):
        self.page()
        self.get('/account/login')
        self.login()
        p = self.p
        self.get('/checkout?buy=1')
        p.locator('.cm [name=phone]').fill('+79000000000')
        self.submit('quote')
        p.locator('[name=agreement]').check()
        buy = self.form('buy').evaluate('(f) => Object.fromEntries(new FormData(f))')
        self.submit('buy')
        assert p.url.endswith('/account/orders?id=7') and 'Заказ №7 оформлен.' in self.text()
        replay = self.replay('/checkout?buy=1', buy)
        assert replay.status == 303 and replay.headers['location'].endswith('/account/orders?id=7')
        assert self.first('SELECT COUNT(*) FROM cm_order') == 7
        for key, code, price in [('search-cdek', 'MSK99', 29985), ('search-ozon', '101', 31110)]:
            self.get('/checkout?buy=1')
            p.locator('[name=delivery]').select_option(key)
            p.locator('.cm [name=phone]').fill('+79000000000')
            p.locator('[name=point_query]').fill('Москва Садовая')
            self.submit('quote', '[name=find_points]')
            p.locator('[name=point_choice]').select_option(index=1)
            assert code in p.locator('[data-selected-point]').inner_text()
            p.locator('[name=delivery]').select_option('pickup')
            assert p.locator('[name=point_choice]').is_disabled() and not p.locator('[name=point_query]').is_visible()
            p.locator('[name=delivery]').select_option(key)
            if key == 'search-ozon':
                p.locator('[name=ozon_check]').check()
            self.submit('quote')
            assert code in self.text()
            self.shoot(key)
            p.locator('[name=agreement]').check()
            self.submit('buy')
            row = self.db.execute('SELECT freight,address FROM cm_order WHERE delivery=? ORDER BY id DESC LIMIT 1', (key,)).fetchone()
            assert row[0] == price and code in row[1]
        for width in (320, 390, 1320):
            p.set_viewport_size({'width': width, 'height': 810})
            for path in ('/account/orders?id=1','/account/returns','/account/orders?id=3','/account/orders?id=6'):
                self.get(path)
        p.close()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', type=Path, default=TOOLS.parent / 'site')
    parser.add_argument('--screenshots', type=Path)
    args = parser.parse_args()
    if args.screenshots:
        args.screenshots.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='avtom_test_') as tmp:
        root = Path(tmp)
        install(args.source.resolve(), root)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            host = '127.0.0.1:' + str(sock.getsockname()[1])
        url = 'http://' + host
        env = dict(os.environ, AVTOM_PAYMENT_FIXTURE=url)
        password = secrets.token_hex(16)
        subprocess.run(PHP + ['-r', BOOT + 'payment_fixture_seed(trim(fgets(STDIN)));'],
                       input=password.encode(), cwd=root, env=env, check=True)
        server = subprocess.Popen(PHP + ['-S',host,'-t','site','tools/dev-router.php'], cwd=root, env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            time.sleep(.5)
            assert server.poll() is None
            with sync_playwright() as pw, closing(sqlite3.connect((root / 'data/avtom.sqlite').as_uri() + '?mode=ro', uri=True)) as db:
                browser = pw.chromium.launch(headless=True, args=['--no-sandbox'])
                audit = Audit(browser, root, url, password, db, args.screenshots, env)
                try:
                    for role, width in [('test-catalog',375),('test-manager',375),('test-ops',375),('test-ops',1320)]:
                        audit.admin(role, width)
                    print('PASS manager and owner permissions, YooKassa receipts and Ozon methods and reverse shipping', flush=True)
                    audit.payments()
                    audit.returns()
                    audit.checkout()
                    assert not audit.errors, audit.errors
                    print('PASS buyer isolation, payment recovery, duplicate orders and returns, pickup rates, 320/375/390/1320 px')
                finally:
                    browser.close()
            log = root / 'data/error.log'
            assert not log.exists() or not log.stat().st_size, 'PHP logged unexpected errors'
        finally:
            server.terminate()
            server.wait()


if __name__ == '__main__':
    main()
