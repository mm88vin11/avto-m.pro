"""Offline shared inbox. Run only by test-commerce.py on a temporary shop."""
import sqlite3
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True, exist_ok=True)
config=here/'site/app/config.php'
original=config.read_text()
db=sqlite3.connect(here/'data/avtom.sqlite')
errors=[]
prefix='/admin/commerce/messages'
try:
    config.write_text("""<?php return ['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'"""+url+"""','dev'=>true,
        'commerce'=>['test'=>true,'network'=>false,'network_lock'=>true,'mail'=>false,'channels'=>[
        'ym.0'=>['reply'=>true,'question'=>true,'review'=>true]]]];""")
    seed="""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
    if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||function_exists('curl_init'))exit(2);
    $sku=q_val("SELECT remote FROM cm_link WHERE market='ym' AND shop=0 AND product=1");
    if(!$sku){
        $sku='QA-INBOX-101';
        q_ins('cm_link',['market'=>'ym','shop'=>0,'product'=>1,'remote'=>$sku,'warehouse'=>'','enabled'=>0]);
    }
    cm_message('ym',0,'review',['id'=>'7128','sku'=>$sku,'rating'=>2,'body'=>'Подойдёт ли эта деталь к моему автомобилю?',
        'created'=>time()-92000]);
    cm_message('ym',0,'question',['id'=>'7129','body'=>'<script>Вопрос</script>','created'=>time()]);
    q_ins('cm_template',['title'=>'Проверка совместимости QA','body'=>'Уточните модель автомобиля и год выпуска.']);
    echo q_val("SELECT id FROM cm_thread WHERE market='ym' AND remote='7128'");"""
    thread=int(subprocess.check_output(php+['-r',seed],cwd=here,text=True))
    def go(path):
        assert page.goto(url+path,wait_until='domcontentloaded').status==200
    def form(task):
        return page.locator('form:has(input[name=task][value="'+task+'"])').first
    def submit(task):
        f=form(task)
        if f.locator('[name=confirm]').count(): f.locator('[name=confirm]').check(force=True)
        with page.expect_navigation(wait_until='domcontentloaded'):
            f.locator('button[type=submit]').last.click(force=True)
    def capture(name,width):
        page.set_viewport_size({'width':width,'height':980})
        page.wait_for_timeout(140)
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        page.screenshot(path=str(scr/('replies-'+name+'.png')))
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
        page=browser.new_page(locale='ru-RU',viewport=dict(width=1440,height=980))
        page.set_default_timeout(14000)
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
        page.on('pageerror',lambda exc:errors.append(type(exc).__name__))
        page.on('dialog',lambda d:d.accept())
        go('/admin/login')
        page.locator('[name=login]').first.fill('test-ops')
        page.locator('[name=password]').first.fill(pwd)
        with page.expect_navigation(wait_until='domcontentloaded'):
            page.locator('button[type=submit]').first.click()
        go(prefix)
        skip=page.get_by_text('Пропустить',exact=True).first
        if skip.is_visible():skip.click(force=True)
        assert 'План ответов' in page.locator('body').inner_text() and '<script>Вопрос</script>' in page.locator('body').inner_text()
        capture('list',1440)
        page.get_by_role('link',name='Дольше суток',exact=True).click()
        assert 'view=late' in page.url and page.locator('#thread-'+str(thread)).is_visible()
        page.locator('#thread-'+str(thread)).get_by_text('Открыть обращение',exact=True).click()
        assert 'Остатки товара' in page.locator('body').inner_text()
        form('reply_draft').locator('[name=template]').select_option(label='Проверка совместимости QA')
        assert 'год выпуска' in form('reply_draft').locator('[name=answer]').input_value()
        submit('reply_draft')
        assert not form('reply').locator('[name=confirm]').is_checked()
        assert not db.execute('SELECT 1 FROM cm_job WHERE uniq=?',('reply:'+str(thread),)).fetchone()
        form('reply').scroll_into_view_if_needed()
        capture('confirm',390)
        submit('reply')
        assert db.execute("SELECT count(*) FROM cm_job WHERE uniq=? AND state='pending'",('reply:'+str(thread),)).fetchone()[0]==1
        submit('reply_cancel')
        assert db.execute('SELECT outcome FROM cm_reply_work WHERE thread=?',(thread,)).fetchone()[0]=='draft'
        assert db.execute('SELECT state FROM cm_job WHERE uniq=?',('reply:'+str(thread),)).fetchone()[0]=='skipped'
        assert not errors
        browser.close()
    print('PASS inbox browser. Draft, explicit approval, product context and cancellation. No external requests.',flush=True)
finally:
    db.close()
    config.write_text(original)
