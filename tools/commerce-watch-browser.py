"""Owner-only accrual scenarios using the disposable local configuration."""
import csv
import sqlite3
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)

scr.mkdir(parents=True,exist_ok=True)
conf=here/'site/app/config.php'
original=conf.read_text()
fixture="""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||cm_cfg('mail')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
setting_save('mp_api',['ymarket_token'=>'test','ymarket_business_id'=>678]);
$ts=time()-86400;
cm_fin_store(1,'ym.0',['commission'=>'15','cost'=>'850','target'=>'10'],'QA','qa');
for($j=0;$j<41;$j++)q_ins('cm_charge_run',['channel'=>'ym.0','state'=>'done','start'=>$ts-86400*($j+1),'finish'=>time(),'actor'=>'QA','created'=>$ts-$j,'updated'=>$ts]);
$run=q_ins('cm_charge_run',['channel'=>'ym.0','state'=>'done','start'=>$ts,'finish'=>time(),'actor'=>'QA','created'=>$ts,'updated'=>$ts]);
foreach([16200,13000,15000,-1700,12000] as $idx=>$amount){
    $remote='QA-MARKET-WATCH-'.$idx;
    $s=q_ins('cm_order',compact('remote')+['market'=>'ym','shop'=>0,'state'=>'done','delivery'=>'market','method'=>'market',
        'version'=>$ts,'created'=>$ts,'updated'=>$ts,'total'=>100000,'subtotal'=>100000,'payment'=>'external','address'=>'']);
    q_ins('cm_line',['sale'=>$s,'product'=>1,'sku'=>'LAP-10488','title'=>'Деталь','qty'=>1,'price'=>100000]);
    q_ins('cm_charge_row',compact('run')+cm_charge_row($remote,'charge'.$idx,0,date('Y-m-d',$ts),'fee','Комиссия',$amount,$idx===4?'unknown':'commission'));
}
echo $run;"""
rid=int(subprocess.check_output(php+['-r',fixture],cwd=here))
db=sqlite3.connect(here/'data/avtom.sqlite')
url_path='/admin/commerce/finance?report='
errors=[]


def go(path):
    resp=page.goto(url+path,wait_until='domcontentloaded')
    assert resp.status==200,resp.status
    assert not page.locator('.cm-warning[role=alert]').count(),page.locator('.cm-warning[role=alert]').all_inner_texts()


def follow(el):
    with page.expect_navigation(wait_until='domcontentloaded'):
        el.click()


def check_view(name):
    for width in (320,390,768,1440):
        page.set_viewport_size(dict(width=width,height=1030))
        page.evaluate("t=>document.documentElement.dataset.theme=t",'dark' if width==768 else 'light')
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"),(width,name)
        page.screenshot(path=scr/f'fees-{name}-{width}.png',full_page=True)


try:
    conf.write_text(original.replace('<?php return [','<?php $conf=[')+"""
$conf['commerce']['network_lock']=true;
$conf['commerce']['network']=false;
$conf['commerce']['channels']['ym.0']=['campaign'=>200,'accruals'=>true];
return $conf;
""")
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
        page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':950},reduced_motion='reduce')
        page.set_default_timeout(10000)
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
        page.on('pageerror',lambda err:errors.append(str(err)[:110]))
        go('/admin/login')
        page.locator('[name=login]').first.fill('test-ops')
        page.locator('[name=password]').first.fill(pwd)
        follow(page.locator('button[type=submit]').first)
        go(url_path+'0&schedule=ym.0')
        skip=page.get_by_text('Пропустить',exact=True).first
        if skip.is_visible():
            skip.click()
            skip.wait_for(state='hidden')
        h=page.locator('#history')
        h.locator('[name=store]').select_option('ym.0')
        h.locator('[name=state]').select_option('done')
        follow(h.get_by_text('Найти отчёты',exact=True))
        assert h.locator('a[href^="?report="]:not([href*="#history"])').count()==40
        follow(h.get_by_text('Далее →',exact=True))
        assert 'Страница 2 из' in h.inner_text()
        assert h.get_by_text('← Назад',exact=True).count()==1
        go(url_path+'0&schedule=ym.0')
        check_view('schedule')
        page.locator('#calendar [name=confirm]').check()
        follow(page.get_by_text('Включить расписание',exact=True))
        assert db.execute("SELECT enabled FROM cm_charge_schedule WHERE channel='ym.0'").fetchone()==(1,)
        page.on('dialog',lambda dlg:dlg.accept())
        follow(page.get_by_text('Выключить расписание',exact=True))
        assert db.execute("SELECT enabled FROM cm_charge_schedule WHERE channel='ym.0'").fetchone()==(0,)
        base_count=db.execute('SELECT COUNT(*) FROM cm_job').fetchone()[0]
        go(url_path+str(rid))
        follow(page.get_by_text('Сравнить удержания с расчётом',exact=True))
        assert '3 из 5' in page.locator('.cm').inner_text()
        check_view('compare')
        page.locator('.cm select[name=change]').select_option('above')
        follow(page.get_by_text('Найти заказы',exact=True))
        assert page.get_by_text('Сверить расходы',exact=True).count()==1
        with page.expect_download() as event:
            page.get_by_text('Скачать сверку CSV').click()
        with event.value.path().open(encoding='utf-8-sig') as file:
            rows=list(csv.reader(file,delimiter=';'))
        assert len(rows)==2 and rows[1][7:13]==['150,00','162,00','12,00','0,00','-12,00','-1,2'],rows
        follow(page.get_by_text('Сверить расходы',exact=True))
        assert 'Сверка заказа' in page.locator('.cm').inner_text()
        assert db.execute('SELECT COUNT(*) FROM cm_job').fetchone()[0]==base_count
        assert not errors, errors
        browser.close()
finally:
    conf.write_text(original)
    db.close()
print('PASS fee schedule, 5 order outcomes, CSV delta, drilldown, 8 layouts, no API or price mutations',flush=True)
