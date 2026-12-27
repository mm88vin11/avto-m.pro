"""Status polls in an isolated owner session. No network or worker is enabled."""
import sqlite3, time, json
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True, exist_ok=True)
db = sqlite3.connect(here/'data/avtom.sqlite')
now = int(time.time())
ids = []
with db:
    db.execute("INSERT INTO cm_worker_run(started,finished,stage,received,handled,folded) VALUES(?,?,'done',8,15,3)",[now-75,now-55])
    for i,kind in enumerate(['payment','payment','shipping_status','refund_status','reply']):
        payload=json.dumps(dict(id=800000+i,private='never-render-this'))
        ids.append(db.execute("INSERT INTO cm_job(uniq,kind,payload,state,next,error,created,updated) VALUES (?,?,?,'review',?,'Сервис не ответил',?,?)",
                              [f'queue:browser:{i}',kind,payload,now+720,now-60,now]).lastrowid)
    db.execute("INSERT INTO cm_stock_gate VALUES('ym',0,?) ON CONFLICT(market,shop) DO UPDATE SET until=excluded.until",[now+360])


def goto(path):
    response=page.goto(url+path,wait_until='domcontentloaded')
    assert response.status==200,(path,response.status)
    assert 'never-render-this' not in page.content()


def click(button):
    with page.expect_navigation(wait_until='domcontentloaded'):
        button.click()


def states():
    return list(db.execute("SELECT state,next FROM cm_job WHERE uniq GLOB 'queue:browser:*' ORDER BY id"))


with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
    page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':960},reduced_motion='reduce')
    page.set_default_timeout(10000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
    errors=[]
    page.on('pageerror',lambda err:errors.append(str(err)[:100]))
    goto('/admin/login')
    page.locator('[name=login]').first.fill('test-ops')
    page.locator('[name=password]').first.fill(pwd)
    click(page.locator('button[type=submit]').first)
    goto('/admin/commerce/jobs?state=review')
    skip=page.get_by_text('Пропустить',exact=True).first
    if skip.is_visible():
        skip.click()
        skip.wait_for(state='hidden')
    assert 'Внешний обмен выключен' in page.locator('.cm').inner_text()
    assert len(states())==5
    for width in (320,390,768,1440):
        page.set_viewport_size(dict(width=width,height=980))
        page.evaluate('theme=>document.documentElement.dataset.theme=theme','dark' if width==768 else 'light')
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth'),width
        page.screenshot(path=scr/f'queue-{width}.png')
    page.locator('.cm select[name=kind]').select_option('payment')
    click(page.get_by_text('Найти операции',exact=True))
    button=page.locator('#cm-poll-jobs button[type=submit]')
    assert not button.is_enabled()
    page.locator('#cm-poll-all').check()
    assert button.is_enabled()
    selected=page.locator('input[form="cm-poll-jobs"]')
    for item in selected.all():
        if item.get_attribute('name') not in (f'checks[{ids[0]}]',f'checks[{ids[1]}]'):
            item.uncheck()
    with db:
        db.execute("UPDATE cm_job SET state='done' WHERE id=?",[ids[1]])
    click(button)
    assert states()==[(s,now+720) for s in ['pending','done','review','review','review']], states()
    goto('/admin/commerce/jobs?job='+str(ids[3]))
    assert page.locator('.cm-job').count()==1
    click(page.locator('.cm-job').get_by_text('Обновить статус',exact=True))
    assert states()[3]==('pending',now+720)
    goto('/admin/commerce/jobs?job='+str(ids[4]))
    assert not page.locator('#cm-poll-all').count()
    assert 'Повторить операцию' not in page.locator('.cm-job').inner_text()
    assert page.locator('.cm-job').get_by_text('Сверить ответ',exact=True).get_attribute('href')=='/admin/commerce/messages'
    with db:
        db.execute("UPDATE cm_job SET error='Сервис ограничил частоту запросов (429).' WHERE id=?", [ids[2]])
    goto('/admin/commerce/jobs?job='+str(ids[2]))
    assert 'не раньше' in page.locator('.cm-job').inner_text()
    assert not page.locator('.cm-job button').count()
    assert not errors,errors
    browser.close()
db.close()
print('PASS job status filters, bulk and single poll, protection against stale choices, seller cooldown and four widths',flush=True)
