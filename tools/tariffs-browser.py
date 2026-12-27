"""Tariff-only interactions in a disposable customer-free copy. No access to external transports."""
import sqlite3, subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True, exist_ok=True)
conf=here/'site/app/config.php'
original=conf.read_text()
db=sqlite3.connect(here/'data/avtom.sqlite')
errors=[]
slug='LAP-10488'
base='/admin/commerce/cost?channel=ym.0'
pid=int(subprocess.check_output(php+['-r',"""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
setting_save('mp_api',['wb_token'=>'test','ymarket_token'=>'test','ymarket_business_id'=>678,'ozon_client_id'=>'1','ozon_api_key'=>'test']);
echo cm_product('LAP-10488');"""],cwd=here))
def go(path):
    resp=page.goto(url+path,wait_until='domcontentloaded')
    assert resp.status==200,resp.status
    assert not page.locator('.cm-warning[role=alert]').count(),page.locator('.cm-warning[role=alert]').all_inner_texts()

def follow(el):
    with page.expect_navigation(wait_until='domcontentloaded'):
        el.click()

def check_view(name):
    for width in (320,390,768,1440):
        page.set_viewport_size(dict(width=width,height=950))
        page.evaluate("t=>document.documentElement.dataset.theme=t",'dark' if width==768 else 'light')
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"),(width,name)
        page.screenshot(path=scr/f'tariff-{name}-{width}.png',full_page=True)

try:
    conf.write_text(original.replace('<?php return [','<?php $config=[')+"""
$config['commerce']['network_lock']=true;
$config['commerce']['network']=false;
$config['commerce']['channels']['ym.0']=['campaign'=>200];
$config['commerce']['http']=static function($v,$url,$headers,$body){
    if(!str_ends_with($url,'/v2/tariffs/calculate')||$v!=='POST'||($body['parameters']['paymentDelayWeeks']??-1)!==2)
        throw new LogicException('Unexpected API call');
    return ['result'=>['offers'=>[['offer'=>$body['offers'][0],'tariffs'=>[
        ['type'=>'FEE','amount'=>'118.8','currency'=>'RUR'],['type'=>'SORTING','amount'=>15],
        ['type'=>'SORTING','amount'=>25],['type'=>'PAYMENT_TRANSFER','amount'=>21.2],['type'=>'MIDDLE_MILE','amount'=>114]
    ]]]]];
};
return $config;
""")
    before=db.execute("SELECT product,price,revision FROM cm_stock WHERE product=?",(pid,)).fetchone()
    jobs=db.execute('SELECT COUNT(*) FROM cm_job').fetchone()[0]
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
        page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':950},reduced_motion='reduce')
        page.set_default_timeout(11000)
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
        page.on('pageerror',lambda err:errors.append(str(err)[:110]))
        go('/admin/login')
        page.locator('[name=login]').first.fill('test-ops')
        page.locator('[name=password]').first.fill(pwd)
        follow(page.locator('button[type=submit]').first)
        go(base+'&sku='+slug)
        skip=page.get_by_text('Пропустить',exact=True).first
        if skip.is_visible():
            skip.click()
            skip.wait_for(state='hidden')
        f=page.locator('.biz-calc')
        box=f.locator('details').filter(has_text='Тарифы по API').first
        box.locator('summary').first.click()
        for field,value in [('price','1390'),('length','24,5'),('width','11'),('height','13'),('weight','1324'),('category','635')]:
            f.locator('[name='+field+']').fill(value)
        if f.locator('[name=cost]').is_editable():
            f.locator('[name=cost]').fill('700')
        f.locator('[name=payout]').select_option('2')
        follow(f.get_by_text('Загрузить тарифы',exact=True))
        assert f.locator('[name=logistics]').input_value()=='279.00',f.inner_text()
        assert 'Вариантов · 2' in f.inner_text() and 'При другой цене' in f.inner_text()
        assert 'Перед скидкой' in f.inner_text()
        f.locator('[name=price]').fill('1450')
        assert 'Изменилась цена' in f.inner_text()
        f.locator('[name=price]').fill('1390')
        check_view('quote')
        for mode in ['daily','once','off']:
            go(base+'&all=1&q='+slug)
            rows=page.locator('[data-price-row]')
            assert rows.count()==1,rows.count()
            rows.first.check()
            assert 'Нет цены продажи' in page.locator('.cm').inner_text()
            page.locator('[name=rate_mode]').select_option(mode)
            if mode=='daily': check_view('group')
            follow(page.locator('[data-rate-review]'))
            assert 'Подходит 1 из 1' in page.locator('.cm').inner_text(),page.locator('.cm').inner_text()
            if mode=='once':check_view('check')
            accept=page.locator('form:has([name=rate_key])')
            accept.locator('[name=confirm]').check()
            follow(accept.locator('button'))
            pending=db.execute("SELECT once_only,paused FROM cm_rateload WHERE product=? AND channel='ym.0'",(pid,)).fetchone()
            assert pending==(None if mode=='off' else (0,0)),pending
        assert db.execute("SELECT product,price,revision FROM cm_stock WHERE product=?",(pid,)).fetchone()==before
        assert db.execute('SELECT COUNT(*) FROM cm_job').fetchone()[0]==jobs
        assert not errors,errors
        browser.close()
finally:
    conf.write_text(original)
    db.close()
print('PASS Marketplace calculation, tariff alternatives, enable/change/stop, 12 layouts, no external changes',flush=True)
