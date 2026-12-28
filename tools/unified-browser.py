"""Owner's combined timeline on the isolated fixture. No marketplace calls or order mutations."""
import subprocess
import sqlite3
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
subprocess.run(php+['-r',r"""
require 'site/app/lib/bootstrap.php';
require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$day=strtotime('yesterday');
$pid=(int)q_val('SELECT min(id) FROM products WHERE published=1');
foreach([
    ['ozon','004182-0031-1',16,'shipping',176000,2],
    ['ym','710042316',15,'delivered',274900,1],
    ['wb','7846205.32.0',12,'processing',220800,1],
    ['ozon','004182-0031-2',11,'processing',104900,1]
] as [$market,$remote,$hour,$state,$total,$qty]){
    $created=$day+$hour*3600+1740;
    $sale=q_ins('cm_fbo',compact('market','remote','created','state','total','qty')+[
        'shop'=>0,'status'=>$state,'revision'=>1,'source'=>'{}','parent_no'=>$market==='ozon'?'004182-0031':'',
        'warehouse'=>'Склад площадки','updated'=>$created,'issue'=>'']);
    q_ins('cm_fbo_line',compact('sale','qty')+['remote'=>'GF-1749-TEST','catalog_id'=>'417031','article'=>'GF-1749-TEST',
        'title'=>'Газовый упор крышки багажника','amount'=>$total]);
}
foreach([['site','PRIVATE_UNIFIED_TEST',14,'packing'],['avito','95143027',13,'shipped']] as [$market,$remote,$hour,$state]){
    $created=$day+$hour*3600+420;
    $sale=q_ins('cm_order',compact('market','remote','created','state')+['shop'=>0,'payment'=>$market==='site'?'paid':'external',
        'method'=>$market==='site'?'card':'market','delivery'=>$market==='site'?'pickup':'market','version'=>1,
        'subtotal'=>120000,'total'=>120000,'address'=>'PRIVATE_UNIFIED_TEST','updated'=>$created]);
    q_ins('cm_line',compact('sale')+['product'=>$pid,'sku'=>'КОМПЛ-4617','title'=>'Комплект фильтров','qty'=>1,'price'=>120000]);
}
"""],cwd=here,check=True)
db=sqlite3.connect(here/'data/avtom.sqlite')
def snapshot():
    return [list(db.execute('SELECT * FROM '+table+' ORDER BY rowid'))
            for table in ('cm_fbo','cm_order','cm_line','cm_stock','cm_movement','cm_job','cm_payment')]
before=snapshot()
with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
    page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':960},reduced_motion='reduce')
    page.set_default_timeout(10000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
    errors=[]
    page.on('pageerror',lambda err:errors.append(str(err)[:160]))
    def goto(path):
        response=page.goto(url+path,wait_until='domcontentloaded')
        assert response.status==200,(path,response.status)
    def click(button):
        with page.expect_navigation(wait_until='domcontentloaded'):
            button.click()
    goto('/admin/login')
    page.locator('[name=login]').first.fill('test-ops')
    page.locator('[name=password]').first.fill(pwd)
    click(page.locator('button[type=submit]').first)
    goto('/admin/commerce/orders')
    skip=page.get_by_text('Пропустить',exact=True).first
    if skip.is_visible():
        skip.click()
        skip.wait_for(state='hidden')
    click(page.get_by_text('Общая лента заказов',exact=True).first)
    rows=page.locator('.cm tbody tr')
    assert 'PRIVATE_UNIFIED_TEST' not in page.content()
    assert rows.count()>=6
    date=db.execute("SELECT created FROM cm_fbo WHERE remote='004182-0031-1'").fetchone()[0]
    from datetime import datetime,timezone,timedelta
    day=datetime.fromtimestamp(date,tz=timezone(timedelta(hours=3))).date().isoformat()
    page.locator('.cm [name=from]').fill(day)
    page.locator('.cm [name=to]').fill(day)
    find=page.get_by_text('Найти заказы',exact=True)
    click(find)
    assert rows.count()>=6 and 'PRIVATE_UNIFIED_TEST' not in page.content()
    for theme in ('light','dark'):
        page.context.add_cookies([{'url':url,'name':'avtom_theme','value':theme}])
        page.reload()
        for width in (320,390,768,1440):
            page.set_viewport_size(dict(width=width,height=980))
            page.evaluate('document.fonts.ready')
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth'),width
            over=page.evaluate('''[...document.querySelectorAll(".cm .cm-sheet,.cm td,.cm form,.cm th")]
                .filter(e=>e.scrollWidth>e.clientWidth+2).map(e=>e.innerText.slice(0,32))''')
            assert not over,(width,over)
            if width in (390,1440) and theme=='light':
                target=page.locator('.cm .cm-sheet').last if width==390 else page.locator('.cm')
                target.screenshot(path=scr/f'unified-{width}.png')
    for q,count,kind in [('004182-0031',2,'fbo'),('компл-4617',2,'orders')]:
        page.locator('.cm [name=q]').fill(q)
        click(find)
        assert rows.count()==count
        click(rows.locator('a').first)
        assert '/admin/commerce/'+kind+'?id=' in page.url,page.url
        click(page.get_by_text('← К общей ленте заказов',exact=True))
        assert page.locator('.cm [name=q]').input_value()==q and rows.count()==count
    assert page.request.post(url+'/admin/commerce/orders?unified=1',form={'task':'no_action'}).status==405
    goto('/admin/commerce/orders?unified=1&q[]=bad')
    click(page.get_by_text('Сбросить фильтры',exact=True).first)
    page.locator('.cm [name=origin]').select_option('ozon')
    page.locator('.cm [name=channel]').select_option('ozon.0')
    page.locator('.cm [name=from]').fill(day)
    page.locator('.cm [name=to]').fill(day)
    page.locator('.cm [name=status]').select_option('shipping')
    click(find)
    assert '004182-0031-1' in rows.first.inner_text()
    assert snapshot()==before and not errors,errors
    browser.close()
    print('Unified browser OK')
db.close()
