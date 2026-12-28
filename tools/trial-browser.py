"""Owner-only, offline what-if basket. No test customer or external order is created."""
import subprocess,sqlite3
from playwright.sync_api import sync_playwright
if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
subprocess.run(php+['-r',r"""
require 'site/app/lib/bootstrap.php';
require APP_DIR.'/commerce/core.php';
require APP_DIR.'/commerce/admin_actions.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$GLOBALS['avtom_admin_user']=['role'=>'owner','id'=>1,'name'=>'Владелец'];
$_SESSION=[];
$s=cm_supplier(['name'=>'Склад запчастей','delay'=>0,'tiers'=>'0=35']);
foreach([['GF-1749-NXT30','Газовый упор крышки багажника Nissan X-Trail T30',22,2,90000],
         ['GF-1749/2','Комплект упоров Nissan X-Trail T30',0,0,176000]] as [$sku,$title,$qty,$buffer,$price]){
    $p=cm_product_draft(cm_offer($s,compact('sku','title')+['brand'=>'Zekkert','qty'=>12,'days'=>1,'cost'=>'450']));
    q_upd('products',['published'=>1],$p);
    cm_stock($p,$qty,$buffer,$price,'QA');
}
$v=['id'=>$p,'task'=>'package_preview','mode'=>'assemble','revision'=>q_val('SELECT revision FROM cm_stock WHERE product=?',[$p]),
    'parts'=>[['sku'=>'GF-1749-NXT30','units'=>2]]];
$plan=cm_admin_action($v,'QA');
cm_admin_action(['task'=>'package_apply','token'=>$plan['token'],'confirm'=>'1'],'QA');
cm_link($p,'wb',0,'98999587','150',false);
"""],cwd=here,check=True)
db=sqlite3.connect(here/'data/avtom.sqlite')
def current():
    return [(t,list(db.execute('SELECT * FROM '+t+' ORDER BY rowid'))) for t in ('cm_job','cm_movement','cm_order','cm_event','cm_stock','cm_package')]
snapshot=current()
with sync_playwright() as pw:
    browser=pw.chromium.launch(args=['--no-sandbox'])
    page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':960})
    page.set_default_timeout(8000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
    errors=[]
    page.on('pageerror',lambda exc:errors.append(str(exc)[:160]))
    def click(loc):
        loc.evaluate('el=>el.scrollIntoView({block:"center",behavior:"instant"})')
        with page.expect_navigation(wait_until='domcontentloaded'):
            loc.click()
    page.goto(url+'/admin/login')
    page.locator('[name=login]').first.fill('test-ops')
    page.locator('[name=password]').first.fill(pwd)
    click(page.locator('button[type=submit]').first)
    path='/admin/commerce/connections?section=trial'
    page.goto(url+path)
    skip=page.get_by_text('Пропустить',exact=True).first
    if skip.is_visible():skip.click()
    form=page.locator('#trial-form')
    title=form.locator('[name="article[]"]')
    qty=form.locator('[name="quantity[]"]')
    result=page.locator('#trial-result')
    submit=form.get_by_role('button',name='Рассчитать остатки',exact=True)
    title.first.fill('GF-1749-NXT30')
    click(submit)
    assert result.locator('.trial-record strong').all_text_contents()==['Продажа19','Продажа9']
    click(form.locator('[name=add]'))
    title.nth(1).fill('GF-1749/2')
    qty.nth(1).fill('3')
    with page.expect_navigation(wait_until='domcontentloaded'):
        qty.nth(1).press('Enter')
    assert result.locator('.trial-record strong').all_text_contents()==['Продажа13','Продажа6']
    assert 'передача по товару выключена' in result.inner_text().lower()
    assert 'Оформление на сайте выключено' in result.inner_text()
    full=page.url
    for theme in ('light','dark'):
        page.context.add_cookies([{'url':url,'name':'avtom_theme','value':theme}])
        page.goto(full)
        for width in (320,375,390,768,1280,1440):
            page.set_viewport_size({'width':width,'height':935})
            page.evaluate('document.fonts.ready')
            issue=page.evaluate('''[document.documentElement.scrollWidth-innerWidth,...Array.from(document.querySelectorAll(".trial-record,.cm form,.cm label,.trial-line,.cm section")).filter(e=>e.clientWidth&&e.scrollWidth>e.clientWidth+2).map(e=>e.className)]''')
            assert issue==[0],(width,issue)
            if width in [390,1440]:
                page.locator('.cn-wrap').screenshot(path=scr/f'trial-{theme}-{width}.png')
    page.goto(full.replace('=3', '=100') if '=3' in full else full)
    assert title.first.input_value()=='GF-1749-NXT30' and title.nth(1).input_value()=='GF-1749/2'
    assert not result.count() and 'от 1 до 99' in page.locator('.cm [role=alert]').inner_text()
    qty.nth(1).fill('10')
    click(submit)
    assert 'Не хватает 1 шт.' in result.inner_text()
    assert result.locator('.trial-record strong').all_text_contents()==['Продажа—','Продажа—']
    qty.nth(1).fill('')
    click(form.locator('[name=drop]').last)
    assert title.count()==1 and title.first.input_value()=='GF-1749-NXT30'
    title.first.fill('NO-SUCH-SKU')
    click(submit)
    assert 'Не найден артикул' in page.locator('.cm [role=alert]').inner_text()
    assert title.first.input_value()=='NO-SUCH-SKU'
    assert not result.count()
    assert not errors,errors
    assert current()==snapshot
    db.close()
    browser.close()
print('PASS trial basket, repeated inputs, enter, shortage, error recovery and no changes in six tables. 12 layouts, two themes.')
