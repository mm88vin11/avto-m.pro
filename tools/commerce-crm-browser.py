"""CRM and consent checks for an isolated shop. Run only via test-commerce.py --crm-browser."""
import datetime
import json
import sqlite3
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True, exist_ok=True)
seed = """require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||cm_cfg('mail')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$member=q_ins('cm_customer',['name'=>'Иван Орлов','email'=>'crm-member@example.invalid','verified'=>1,'consent'=>1,
    'password'=>q_val("SELECT pass_hash FROM users WHERE login='test-ops'"),'created'=>time()]);
$now=time();
foreach([60,10] as $age){
    $ts=$now-$age*86400;
    $sale=q_ins('cm_order',['market'=>'site','shop'=>0,'remote'=>cm_id(),'version'=>1,'customer'=>$member,'state'=>'done',
        'payment'=>'paid','method'=>'offline','delivery'=>'pickup','address'=>'','subtotal'=>25000,'discount'=>0,'bonus'=>0,
        'freight'=>0,'total'=>25000,'created'=>$ts,'updated'=>$ts+300,'coupon'=>'CRM30']);
    q('UPDATE cm_history SET created=? WHERE sale=? AND state=?',[$ts+300,$sale,'done']);
    q_ins('cm_line',['sale'=>$sale,'product'=>1,'sku'=>'CRM-QA','title'=>'Деталь','qty'=>1,'price'=>25000]);
}
$campaign=q_ins('cm_mkt_campaign',['batch'=>cm_id(),'actor'=>'QA','created'=>$now-25*86400,'starts'=>$now-20*86400,
    'subject'=>'Проверка отклика','body'=>'Предложения магазина','segment'=>'{}','coupon'=>'CRM30','bonus'=>0,'audience'=>1]);
q_ins('cm_mkt_member',['campaign'=>$campaign,'customer'=>$member,'version'=>0,'state'=>'sent','updated'=>$now-20*86400]);
$leave=cm_marketing_link(['id'=>$member,'consent_version'=>0],$campaign);
$planned=q_ins('cm_mkt_campaign',['batch'=>cm_id(),'actor'=>'QA','created'=>$now,'starts'=>$now+86400,
    'subject'=>'Письмо по расписанию','body'=>'Тест отмены','segment'=>'{}','coupon'=>'','bonus'=>0,'audience'=>1]);
q_ins('cm_mkt_member',['campaign'=>$planned,'customer'=>$member,'version'=>0,'state'=>'queued','updated'=>$now]);
echo cm_json(compact('campaign','member','planned','leave'));"""
fixture = json.loads(subprocess.check_output(php + ['-r', seed], cwd=here))
db = sqlite3.connect(here / 'data/avtom.sqlite')
errors = []


def go(path):
    response = page.goto(url + path, wait_until='domcontentloaded')
    assert response.status == 200, (path.split('#')[0], response.status)


def verify(screen):
    page.evaluate('document.fonts.ready')
    for width in (320, 390, 768, 1440):
        page.set_viewport_size(dict(width=width, height=1060))
        page.evaluate('(theme) => document.documentElement.dataset.theme=theme', 'dark' if width == 768 else 'light')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), (screen, width)
        if width in (390, 1440):
            page.screenshot(path=scr / f'crm-{screen}-{width}.png', full_page=True)


def send(task):
    form = page.locator(f'input[name=task][value="{task}"]').first.locator('..')
    with page.expect_navigation(wait_until='domcontentloaded'):
        form.locator('button[type=submit]').last.click()
    warnings = page.locator('.cm-warning[role=alert]')
    assert not warnings.count(), warnings.all_inner_texts()


def fill(name, value):
    page.locator(f'form [name="{name}"]:visible').first.fill(value)


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(headless=True, args=['--no-sandbox'])
    page = browser.new_page(locale='ru-RU', viewport=dict(width=1440, height=1000))
    page.set_default_timeout(16000)
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith((url+'/', 'data:', 'blob:')) else route.abort())
    page.on('pageerror', lambda error: errors.append(str(error)[:140]))
    page.on('dialog', lambda dialog: dialog.accept())
    try:
        go('/admin/login')
        fill('login', 'test-ops')
        fill('password', pwd)
        with page.expect_navigation(wait_until='domcontentloaded'):
            page.locator('button[type=submit]').first.click()
        go('/admin/commerce/orders')
        skip = page.get_by_text('Пропустить', exact=True).first
        if skip.is_visible():
            skip.click(force=True)
        go('/admin/commerce/crm')
        assert 'Повторные покупки' in page.locator('.cm').inner_text()
        verify('clients')
        page.locator('a[href*="group=top"]').click()
        assert page.locator('[name=purchases_from]').input_value() == '2'
        verify('audience')
        # The fixture need not rank in the top quintile when another browser suite ran first.
        fill('turnover_from', '')
        fill('bought_sku', 'CRM-QA')
        fill('quiet_days', '7')
        page.locator('select[name=previous]').select_option(str(fixture['campaign']))
        fill('starts', (datetime.datetime.now() + datetime.timedelta(days=2)).strftime('%Y-%m-%dT%H:%M'))
        fill('subject', 'Предложения магазина')
        fill('body', 'Проверка аудитории')
        before = db.execute('SELECT COUNT(*) FROM cm_mkt_campaign').fetchone()[0]
        send('mkt_preview')
        assert 'crm-member@example.invalid' in page.locator('.cm').inner_text()
        assert db.execute('SELECT COUNT(*) FROM cm_mkt_campaign').fetchone()[0] == before
        assert not page.locator('[value=mkt_confirm]').count()
        go('/admin/commerce/crm?marketing=history&run=' + str(fixture['planned']))
        page.locator('input[name=confirm]').first.check()
        send('mkt_cancel')
        assert db.execute('SELECT cancelled FROM cm_mkt_campaign WHERE id=?', (fixture['planned'],)).fetchone()[0]
        go('/admin/commerce/crm?marketing=settings')
        verify('limits')
        assert not page.locator('[name=active]').is_checked()
        fill('audience', '120')
        fill('budget', '7500')
        fill('gap', '7')
        page.locator('[name=active]').check()
        page.locator('[name=confirm]').check()
        send('mkt_policy')
        assert db.execute('SELECT active,audience,budget,gap FROM cm_mkt_policy').fetchone() == (1,120,750000,7)
        assert db.execute('SELECT COUNT(*) FROM cm_mkt_campaign').fetchone()[0] == before
        page.locator('[name=active]').uncheck()
        page.locator('[name=confirm]').check()
        send('mkt_policy')
        assert not db.execute('SELECT active FROM cm_mkt_policy').fetchone()[0]
        go('/account/unsubscribe#' + fixture['leave'].split('#')[1])
        page.wait_for_load_state('load')
        assert 'crm-member@example.invalid' not in page.content() and '#' not in page.url
        assert db.execute('SELECT consent FROM cm_customer WHERE id=?', (fixture['member'],)).fetchone()[0] == 1
        with page.expect_navigation(wait_until='domcontentloaded'):
            page.get_by_role('button', name='Отписаться').click()
        assert db.execute('SELECT consent FROM cm_customer WHERE id=?', (fixture['member'],)).fetchone()[0] == 0
        go('/admin/commerce/crm?marketing=history&run=' + str(fixture['campaign']))
        assert 'Отписались по ссылке · 1' in page.locator('.cm').inner_text()
        assert 'Заказов · 1' in page.locator('.cm').inner_text()
        verify('response')
        go('/admin/commerce/crm?id=' + str(fixture['member']))
        page.get_by_text('История согласия на рассылку').click()
        assert 'Ссылка в письме' in page.locator('.cm').inner_text()
        go('/account/login')
        fill('email', 'crm-member@example.invalid')
        fill('password', pwd)
        send('login')
        go('/account/profile')
        page.locator('form:has(input[name=task][value=consent]) input[name=consent]').check()
        send('consent')
        last = db.execute('SELECT source FROM cm_crm_consent WHERE customer=? ORDER BY id DESC LIMIT 1', (fixture['member'],))
        assert last.fetchone()[0] == 'profile'
        assert not errors, errors
        print('PASS CRM selection, preview, cancellation, consent, unsubscribe, attribution and four viewport widths')
    finally:
        browser.close()
        db.close()
