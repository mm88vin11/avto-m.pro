# Run only inside the isolated test-commerce.py harness. No delivery provider is used.
import re
import secrets
import sqlite3
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
db = sqlite3.connect(here/'data/avtom.sqlite')
scr.mkdir(parents=True, exist_ok=True)
email = 'service'+secrets.token_hex(4)+'@example.invalid'
secret = 'Пароль🔑'+secrets.token_hex(8)
replacement = 'Новый🔑'+secrets.token_hex(8)
with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, args=['--no-sandbox'])
    page = browser.new_page(locale='ru-RU', viewport={'width': 1360, 'height': 950})
    page.set_default_timeout(10000)
    requests = []
    errors = []
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith((url+'/', 'blob:', 'data:')) else route.abort())
    page.on('request', lambda req: requests.append(req.url))
    page.on('pageerror', lambda e: errors.append(type(e).__name__))

    def open_page(path):
        response = page.goto(url+path, wait_until='domcontentloaded')
        assert response.status == 200

    def fill(name, value):
        page.locator('form [name="'+name+'"]:visible').first.fill(value)

    def submit(task, success=True):
        form = page.locator('input[name=task][value="'+task+'"]').first.locator('..')
        with page.expect_navigation(wait_until='domcontentloaded'):
            form.locator('button[type=submit]').last.click(force=True)
        assert (page.locator('.cm-warning[role=alert]').count() == 0) == success

    def receive(topic):
        path = subprocess.check_output(php+[str(project/'tools/test-access-link.php')], cwd=here, text=True)
        assert re.fullmatch('/account/'+topic+'#[a-f0-9]{64}', path)
        key = path.split('#')[1]
        open_page(path)
        assert page.url == url+'/account/'+topic
        assert page.locator('input[type=hidden][name=token]').input_value() == key
        assert not any(key in req for req in requests)
        assert not db.execute("SELECT 1 FROM cm_job WHERE payload LIKE ?", ('%'+key+'%',)).fetchone()
        return path

    def capture(name):
        page.wait_for_timeout(300)
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        page.screenshot(path=str(scr/('notice-'+name+'.png')))

    try:
        open_page('/account/register')
        fill('name', 'Александра'); fill('email', email); fill('password', secret)
        page.locator('[name=terms]').check(force=True)
        submit('register')
        verify = receive('verify')
        fill('password', 'wrong-password')
        submit('verify', False)
        assert page.locator('input[type=hidden][name=token]').input_value() == verify.split('#')[1]
        fill('password', secret)
        submit('verify')
        assert page.url.endswith('/account/login')
        # A previously issued query link still opens. The consumed code cannot be reused.
        open_page('/account/verify?token='+verify.split('#')[1])
        assert page.url == url+'/account/verify'
        assert page.locator('input[type=hidden][name=token]').input_value() == verify.split('#')[1]
        fill('password', secret)
        submit('verify', False)
        for _ in range(2):
            open_page('/account/forgot')
            fill('email', email)
            submit('forgot')
        customer = db.execute('SELECT id FROM cm_customer WHERE email=?', (email,)).fetchone()[0]
        assert db.execute("SELECT COUNT(*) FROM cm_notice WHERE topic='reset' AND customer=?", (customer,)).fetchone()[0] == 1
        reset = receive('reset')
        page.set_viewport_size({'width': 375, 'height': 820})
        capture('password-mobile')
        fill('password', replacement)
        submit('reset')
        assert page.url.endswith('/account/login')
        assert not any(reset.split('#')[1] in req for req in requests)
        fill('email', email); fill('password', secret)
        submit('login', False)
        fill('email', email); fill('password', replacement)
        submit('login')
        assert page.url.endswith('/account/orders')
        # A user with JS disabled can paste the fragment manually.
        manual = browser.new_page(java_script_enabled=False)
        manual.route('**/*', lambda route: route.continue_() if route.request.url.startswith(url+'/') else route.abort())
        manual.goto(url+'/account/verify', wait_until='domcontentloaded')
        assert manual.locator('input[type=text][name=token]').is_visible()
        manual.close()
        page.set_viewport_size({'width': 1360, 'height': 950})
        open_page('/admin/login')
        fill('login', 'test-ops'); fill('password', pwd)
        with page.expect_navigation(wait_until='domcontentloaded'):
            page.locator('button[type=submit]').first.click(force=True)
        open_page('/admin/commerce/jobs')
        skip = page.get_by_text('Пропустить', exact=True).first
        if skip.is_visible():
            skip.click(force=True)
        with page.expect_navigation(wait_until='domcontentloaded'):
            page.get_by_role('link', name='Служебные уведомления', exact=True).first.click()
        page.locator('select[name=channel]').select_option('email')
        page.locator('select[name=result]').select_option('accepted')
        fill('customer', str(customer))
        with page.expect_navigation(wait_until='domcontentloaded'):
            page.get_by_role('button', name='Показать', exact=True).click()
        journal = page.locator('.cm').inner_text()
        assert 'Подтверждение адреса' in journal and 'Восстановление пароля' in journal
        assert all(s not in page.content() for s in (email, reset.split('#')[1], verify.split('#')[1]))
        capture('history')
        page.set_viewport_size({'width': 360, 'height': 820})
        page.get_by_text('История уведомлений', exact=True).scroll_into_view_if_needed()
        capture('history-mobile')
        assert not errors
        print('PASS notifications browser. No external requests.', flush=True)
    finally:
        browser.close()
        db.close()
