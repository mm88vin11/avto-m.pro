"""Local cash forecast and register transitions. Must run in the isolated test runner."""
import csv, sqlite3, subprocess, io
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True, exist_ok=True)
db=sqlite3.connect(here/'data/avtom.sqlite')
errors=[]
base='/admin/commerce/finance?cash='
today=subprocess.check_output(php+['-r',"require 'site/app/lib/bootstrap.php';echo date('Y-m-d');"],cwd=here).decode()
def go(path):
    resp=page.goto(url+path,wait_until='domcontentloaded')
    assert resp.status==200,resp.status
    assert not page.locator('.cm-warning[role=alert]').count(),page.locator('.cm-warning[role=alert]').all_inner_texts()
def follow(el):
    with page.expect_navigation(wait_until='domcontentloaded'):
        el.click()
def form(key):
    return page.locator('form').filter(has=page.locator('[name=task][value='+key+']')).first
def check_view(name):
    for width in (320,390,768,1440):
        page.set_viewport_size(dict(width=width,height=940))
        page.evaluate("t=>document.documentElement.dataset.theme=t",'dark' if width==768 else 'light')
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"),(width,name)
        page.evaluate('window.scrollTo(0,0)')
        page.screenshot(path=scr/f'calendar-{name}-{width}.png',full_page=True)
def save(f):
    follow(f.locator('button[type=submit]').last)
    assert not page.locator('.cm-warning[role=alert]').count(),page.locator('.cm-warning[role=alert]').all_inner_texts()
def state():
    return tuple(db.execute('select count(*) from '+t).fetchone()[0] for t in ['cm_order','cm_payment','cm_ledger','cm_job','cm_expense'])

try:
    before=state()
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
        page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':950},reduced_motion='reduce')
        page.set_default_timeout(12000)
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
        page.on('pageerror',lambda err:errors.append(str(err)[:110]))
        go('/admin/login')
        page.locator('[name=login]').first.fill('test-ops')
        page.locator('[name=password]').first.fill(pwd)
        follow(page.locator('button[type=submit]').first)
        go('/admin/commerce/finance')
        skip=page.get_by_text('Пропустить',exact=True).first
        if skip.is_visible():
            skip.click()
            skip.wait_for(state='hidden')
        follow(page.get_by_text('Платёжный календарь',exact=True).first)
        follow(page.get_by_text('Указать остаток',exact=True))
        f=form('cf_cut')
        f.locator('[name=balance]').fill('150000')
        f.locator('[name=reserve]').fill('20000')
        f.locator('[name=confirm]').check()
        save(f)
        for category,title,amount in [('market','Поступление за неделю','85000'),('supplier','Колодки и диски','140000')]:
            go(base+'add')
            f=form('cf_add')
            f.locator('[name=category]').select_option(category)
            if category=='market':f.locator('[name=channel]').select_option('wb.0')
            f.locator('[name=title]').fill(title)
            f.locator('[name=amount]').fill(amount)
            if category=='supplier':
                f.locator('summary').click()
                f.locator('[name=term]').select_option('monthly')
                check_view('add')
            save(f)
        assert db.execute("select count(*) from cm_cash_plan").fetchone()==(3,)
        go(base+'plan')
        f=page.locator('#forecast form')
        f.locator('[name=delay]').fill('2')
        f.locator('[name=days]').select_option('7')
        f.locator('[name=loss]').fill('20')
        save(f)
        assert '10 000 ₽' in page.locator('#forecast').inner_text()
        marker=page.locator('[data-cash-marker]')
        marker.press('Home')
        marker.press('ArrowRight')
        marker.press('ArrowRight')
        assert '68 000 ₽' in page.locator('[data-cash-in]').inner_text()
        assert '78 000 ₽' in page.locator('[data-cash-end]').inner_text()
        check_view('forecast')
        with page.expect_download() as event:
            page.get_by_text('Скачать прогноз CSV',exact=True).click()
        with event.value.path().open(encoding='utf-8-sig') as file:
            rows=list(csv.reader(file,delimiter=';'))
        assert len(rows)==8 and rows[1][1:6]==['85000,00','140000,00','0,00','95000,00','10000,00'],rows[1]
        assert rows[3][3]=='68000,00' and rows[3][5]=='78000,00'
        go(base+'register')
        check_view('register')
        follow(page.get_by_text('Колодки и диски',exact=True).first)
        f=form('cf_post')
        f.locator('[name=document]').fill('QA-7782')
        f.locator('[name=confirm]').check()
        f.locator('[name=actual]').fill('138400')
        f.locator('[name=note]').fill('Скидка поставщика')
        check_view('record')
        save(f)
        assert db.execute("SELECT amount,actual FROM cm_cash_plan WHERE state='confirmed'").fetchall()==[(14000000,13840000)]
        page.get_by_text('Исправить ошибочную отметку',exact=True).click()
        f=form('cf_reopen')
        f.locator('[name=note]').fill('Ошибочная отметка')
        f.locator('[name=confirm]').check()
        save(f)
        assert db.execute("SELECT COUNT(*) FROM cm_cash_plan WHERE state='confirmed'").fetchone()[0]==0
        assert db.execute("SELECT COUNT(*) FROM cm_cash_audit").fetchone()[0]==5
        go(base+'register')
        page.locator('#statement summary').click()
        with page.expect_download() as event:
            page.get_by_text('Скачать шаблон платежей',exact=True).click()
        with event.value.path().open(encoding='utf-8-sig') as file:
            rows=list(csv.reader(file,delimiter=';'))
        assert len(rows)==4
        rows[1][-4:]=[today,rows[1][5],'TEST-001','']
        rows[2][-4:]=[today,'1,00','TEST-002','']
        out=io.StringIO()
        csv.writer(out,delimiter=';').writerows(rows)
        f=form('cf_upload')
        f.locator('[type=file]').set_input_files({'name':'cash.csv','mimeType':'text/csv','buffer':out.getvalue().encode('utf-8-sig')})
        save(f)
        assert 'Готово к сверке · 1' in page.locator('.cm').inner_text()
        assert 'Пропущено · 1' in page.locator('.cm').inner_text()
        check_view('review')
        f=form('cf_import')
        f.locator('[name=confirm]').check()
        save(f)
        assert db.execute("SELECT COUNT(*) FROM cm_cash_plan WHERE state='confirmed'").fetchone()[0]==1
        assert before==state()
        assert not errors, errors
        browser.close()
finally:
    db.close()
print('PASS calendar and scenario, recurrence, statement and reversal, CSV day balances, 20 layouts, no bank actions',flush=True)
