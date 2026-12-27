"""Two separate users in an ephemeral shop. Run via test-commerce.py --buyer-browser."""
import csv
import json
import sqlite3
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True, exist_ok=True)
seed = """require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||cm_cfg('mail')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$pass=q_val("SELECT pass_hash FROM users WHERE login='test-ops'");
cm_stock(1,20,0,179900,'Тест');
foreach(['one','two'] as $who){
    $cid=q_ins('cm_customer',['name'=>'Покупатель теста','email'=>"buyer-$who@example.invalid",'password'=>$pass,'verified'=>1,'created'=>time()]);
    $in=['items'=>[['id'=>1,'qty'=>2]],'method'=>'offline','delivery'=>'pickup','recipient'=>'Иван Смирнов','phone'=>'+79990000001'];
    $quote=cm_quote($cid,$in);
    $sale=cm_checkout($cid,$in,cm_id(),hash('sha256',cm_json($quote)));
    cm_paid($sale,$quote['total'],"browser-$who");
    cm_state($sale,'packing','QA');
    q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);
    foreach(['packed','ready','done'] as $s)cm_state($sale,$s,'QA');
    for($i=0;$i<30;$i++)cm_entry($cid,null,"Подарок $who $i",0,100,"gift:b:$who:$i");
    $out[$who]=compact('cid','sale','quote');
}
echo cm_json($out);"""
fixture = json.loads(subprocess.check_output(php + ['-r', seed], cwd=here))
db = sqlite3.connect(here / 'data/avtom.sqlite')
errors = []


def go(path):
    response = page.goto(url + path, wait_until='domcontentloaded')
    assert response.status == 200, (response.status, path, page.locator('body').inner_text()[:120])
    assert 'no-store' in response.headers.get('cache-control', ''), response.headers.get('cache-control')


def layout(screen):
    page.evaluate('document.fonts.ready')
    for width in (320, 390, 768, 1440):
        page.set_viewport_size(dict(width=width, height=960))
        page.evaluate('(theme) => document.documentElement.dataset.theme=theme', 'dark' if width == 768 else 'light')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), (screen, width)
        if width != 320:
            page.screenshot(path=scr / f'buyer-{screen}-{width}.png')


def send(task, ok=True):
    form = page.locator(f'input[name=task][value="{task}"]').first.locator('..')
    with page.expect_navigation(wait_until='domcontentloaded'):
        form.locator('button[type=submit]').last.click()
    warnings = page.locator('.cm-warning[role=alert]')
    assert (warnings.count() == 0) == ok, (task, warnings.all_inner_texts(), page.url)


def body():
    return page.locator('.cm-public').inner_text()


with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, args=['--no-sandbox'])
    for who, other in [('one', 'two'), ('two', 'one')]:
        ctx = browser.new_context(locale='ru-RU', viewport=dict(width=1440, height=960))
        page = ctx.new_page()
        page.set_default_timeout(8000)
        page.route('**/*', lambda r: r.continue_() if r.request.url.startswith((url+'/', 'data:', 'blob:')) else r.abort())
        page.on('pageerror', lambda err: errors.append(str(err)[:125]))
        cid, sale, quote = (fixture[who][k] for k in ('cid', 'sale', 'quote'))
        foreign = fixture[other]['sale']
        go('/account/balance')
        assert page.url.endswith('/account/login')
        page.locator('form [name=email]:visible').first.fill(f'buyer-{who}@example.invalid')
        page.locator('form [name=password]:visible').first.fill(pwd)
        send('login')
        assert page.url.endswith('/account/balance')
        assert f'Подарок {who}' in body() and f'Подарок {other}' not in body()
        assert page.locator('.cm-money-entry').count() == 25
        if who == 'one':
            layout('balance')
        page.get_by_text('Дальше →', exact=True).click()
        assert page.locator('.cm-money-entry').count() == 7
        go(f'/account/balance?sale={sale}')
        assert page.locator('.cm-money-entry').count() == 2
        page.locator('.cm-money-entry summary').first.click()
        assert 'LAP-10488' in body()
        if who == 'one':
            layout('receipt')
        with page.expect_download() as event:
            page.get_by_text('Скачать операции CSV').click()
        with event.value.path().open(encoding='utf-8-sig') as f:
            entries = list(csv.reader(f, delimiter=';'))
        assert len(entries) == 3 and all(r[2] == str(sale) and 'LAP-10488' in r[5] for r in entries[1:]), entries
        go(f'/account/balance?sale={foreign}&download=1')
        assert 'LAP-10488' not in body() and not page.locator('.cm-money-entry').count()
        go(f'/account/orders?id={foreign}')
        assert 'Заказ не найден' in body() and 'LAP-10488' not in body()
        go(f'/checkout?repeat={foreign}')
        assert not page.locator('.cm-repeat-item').count() and 'LAP-10488' not in body()
        go('/account/orders?query=lap-10488&state=done')
        assert 'LAP-10488' in body()
        if who == 'one':
            layout('orders')
        page.locator('a[href="/checkout?repeat='+str(sale)+'"]').first.click()
        assert page.locator('[name="pieces[1]"]').input_value() == '2'
        page.evaluate("localStorage.setItem('avtom-cart',JSON.stringify([{id:2,qty:3}]))")
        if who == 'one':
            layout('repeat')
        page.locator('[name="pieces[1]"]').fill('2' if who == 'one' else '1')
        send('quote')
        assert 'LAP-10488' in body()
        with db:
            db.execute('UPDATE cm_stock SET qty=0 WHERE product=1')
        page.locator('[name=agreement]').check()
        send('buy', ok=False)
        assert db.execute('SELECT COUNT(*) FROM cm_order WHERE customer=?', [cid]).fetchone()[0] == 1
        assert not page.locator('.cm-repeat-item').count()
        with db:
            db.execute('UPDATE cm_stock SET qty=1, price=170000 WHERE product=1')
        go(f'/checkout?repeat={sale}')
        assert page.locator('[name="pieces[1]"]').input_value() == '1' and ('уменьшено до доступного' in body()) == (who == 'one')
        send('quote')
        page.locator('[name=agreement]').check()
        send('buy')
        assert db.execute('SELECT total FROM cm_order WHERE customer=? ORDER BY id DESC', [cid]).fetchall() == [(170000,), (359800,)]
        assert json.loads(page.evaluate("localStorage.getItem('avtom-cart')")) == [{'id': 2, 'qty': 3}]
        with db:
            db.execute('UPDATE cm_stock SET qty=8,price=179900 WHERE product=1')
        go('/account/garage')
        options = page.locator('#cm-cars option').evaluate_all('els=>els.map(e=>e.value)')
        assert options
        model = next(v for v in options if 'Focus' in v) if any('Focus' in v for v in options) else options[0]
        page.locator('form [name=model]:visible').fill(model)
        page.locator('form [name=year]:visible').fill('2010')
        page.locator('form [name=engine]:visible').fill('J20A')
        send('car')
        assert 'Код двигателя остаётся' in body() and 'Основной' in body()
        if who == 'one':
            layout('garage')
        car_id = db.execute('SELECT id FROM cm_car WHERE customer=?',[cid]).fetchone()[0]
        if who == 'one':
            first_car = car_id
        else:
            go(f'/account/garage?edit={first_car}')
            assert 'Автомобиль не найден' in body() and page.locator('form [name=model]:visible').input_value() == ''
        go(f'/account/garage?edit={car_id}#edit-car')
        page.locator('form [name=engine]:visible').fill('1,6')
        send('car')
        assert '1.6 л' in body()
        page.locator('form [name=model]:visible').fill('Мой автомобиль')
        page.locator('form [name=year]:visible').fill('2023')
        send('car')
        assert 'Поиск по названию' in body()
        send('chooseCar')
        assert 'Мой автомобиль' in page.locator('.cm-public article').first.inner_text()
        ctx.close()
    browser.close()
assert not errors, errors
db.close()
print('PASS buyer account isolation, CSV, repeat checkout, stock change, cart preservation and responsive layouts', flush=True)
