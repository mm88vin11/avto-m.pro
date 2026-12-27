"""Check scanner input and paper picking lists. Run only via test-commerce.py --pick-browser."""
import json
import sqlite3
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
seed="""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$pass=q_val("SELECT pass_hash FROM users WHERE login='test-ops'");
q_ins('users',['login'=>'pick-staff','pass_hash'=>$pass,'role'=>'manager','permissions'=>cm_json(['commerce']),'name'=>'Сборщик']);
$cid=q_ins('cm_customer',['name'=>'Николай Петров','email'=>'pack@example.invalid','password'=>$pass,'verified'=>1,'created'=>time()]);
$source=cm_supplier(['name'=>'Тест подбора','delay'=>0,'tiers'=>'0=20']);
$offer=cm_offer($source,['sku'=>'00-PICK/78','brand'=>'Подбор','title'=>'Набор креплений капота','qty'=>12,'days'=>3,'cost'=>'100']);
$product=cm_product_draft($offer);
q_upd('products',['published'=>1],$product);
q_ins('product_attrs',['product_id'=>$product,'attribute_id'=>q_val("SELECT id FROM attributes WHERE code='trade-ean'"),'value_text'=>'4006381333931']);
cm_stock($product,12,1,13900,'QA');
$orders=[];
foreach([2,1] as $qty){
    $in=['items'=>[['id'=>$product,'qty'=>$qty]]];
    $orders[]=cm_checkout($cid,$in,cm_id(),hash('sha256',cm_json(cm_quote($cid,$in))));
}
$other=cm_product_draft(cm_offer($source,['sku'=>'SINGLE-PCK-12','brand'=>'Подбор','title'=>'Накладка','qty'=>8,'days'=>2,'cost'=>'20']));
q_upd('products',['published'=>1],$other);
cm_stock($other,4,0,4050,'QA');
$in=['items'=>[['id'=>$other,'qty'=>2]]];
$single=cm_checkout($cid,$in,cm_id(),hash('sha256',cm_json(cm_quote($cid,$in))));
$kit=cm_product_draft(cm_offer($source,['sku'=>'PACK-SET1','brand'=>'Подбор','title'=>'Комплект креплений','qty'=>10,'days'=>2,'cost'=>'110']));
q_upd('products',['published'=>1],$kit);
cm_stock($kit,0,0,22300,'QA');
$second=cm_supplier(['name'=>'Срочно со склада','delay'=>0,'tiers'=>'0=10']);
cm_offer($second,['sku'=>'00-PICK/78','brand'=>'Подбор','title'=>'Набор креплений','qty'=>6,'days'=>1,'cost'=>'150']);
echo cm_json(compact('orders','product','single','kit','offer'));"""
data=json.loads(subprocess.check_output(php+['-r',seed],cwd=here))
db=sqlite3.connect(here/'data/avtom.sqlite')
layouts=0
errors=[]


def go(path):
    response=page.goto(url+path,wait_until='domcontentloaded')
    assert response.status==200,(path,response.status)


def verify(screen):
    global layouts
    page.evaluate('document.fonts.ready')
    for width in (1440,768,320,375):
        page.set_viewport_size({'width':width,'height':850})
        overflow=page.evaluate('''[document.documentElement.scrollWidth-innerWidth,...Array.from(document.querySelectorAll('.cm form,.cm section,.cm table,.cm nav,.cm label')).filter(v=>v.clientWidth&&v.scrollWidth>v.clientWidth+3).map(i=>i.tagName+i.className+':'+i.scrollWidth+'>'+i.clientWidth)]''')
        assert overflow[0]<=0 and len(overflow)==1,(screen,width,overflow)
        layouts+=1
        if width in (1440,375):
            page.screenshot(path=scr/f'pick-{screen}-{width}.png',full_page=True)


def form(task):
    return page.locator('form').filter(has=page.locator('input[name=task][value=fulfill_pick_'+task+']'))


def control(locator):
    locator.evaluate("a=>a.scrollIntoView({block:'center',behavior:'instant'})")
    return locator


def follow(element):
    with page.expect_navigation(wait_until='domcontentloaded'):
        control(element).click()
    assert not page.locator('.cm-warning[role=alert]').count(),page.locator('.cm-warning[role=alert]').all_inner_texts()


def post(task):
    target=form(task).first
    if target.locator('[name=confirm]').count():
        control(target.locator('[name=confirm]')).check()
    follow(target.locator('button[type=submit]').first)


def scan(code,sale=0,qty=1,error=''):
    scanner=form('scan')
    scanner.locator('[name=sale]').select_option(str(sale))
    scanner.locator('[name=qty]').fill(str(qty))
    field=scanner.locator('[name=code]')
    field.fill(code)
    with page.expect_navigation(wait_until='domcontentloaded'):
        field.press('Enter')
    alerts=page.locator('.cm-warning[role=alert]').all_inner_texts()
    assert (error in ' '.join(alerts)) if error else not alerts,alerts


def quantities():
    return [r[0] for r in db.execute('SELECT picked FROM cm_line WHERE product=? ORDER BY sale',(data['product'],))]


with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
    page=browser.new_page(locale='ru-RU',viewport={'width':375,'height':850},reduced_motion='reduce')
    page.set_default_timeout(12000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
    page.on('pageerror',lambda err:errors.append(str(err)[:135]))
    try:
        first,second=data['orders']
        go('/admin/login')
        page.locator('[name=login]').first.fill('pick-staff')
        page.locator('[name=password]').first.fill(pwd)
        follow(page.locator('button[type=submit]').first)
        go('/admin/commerce/orders?q=00-PICK%2F78')
        skip=page.get_by_text('Пропустить',exact=True).first
        if skip.is_visible():
            skip.click()
            skip.wait_for(state='hidden')
        verify('orders')
        for sale in data['orders']:
            control(form('start').locator(f'[name="sales[{sale}]"]')).check()
        post('start')
        assert '?batch=' in page.url
        group=page.url
        verify('scan')
        scan('4006381333931',error='нескольких заказах')
        scan('UNKNOWN',first,error='Код не найден')
        scan('00-PICK/78',second,2,error='Превышено количество')
        assert quantities()==[0,0]
        scan('4006381333931',first)
        assert quantities()==[1,0]
        follow(page.get_by_text('Печать группы',exact=True))
        verify('print')
        assert 'Проверено 1 из 2 шт.' in page.locator('main').inner_text()
        assert 'Николай Петров' not in page.locator('main').inner_text()
        page.emulate_media(media='print')
        assert page.locator('[data-print]').is_hidden() and form('printed').is_hidden()
        assert len(page.pdf(path=scr/'pick.pdf',format='A4'))>5000
        page.emulate_media(media='screen')
        assert db.execute("SELECT count(*) FROM cm_print WHERE sale IN (?,?)",data['orders']).fetchone()==(0,)
        post('printed')
        assert db.execute("SELECT count(*) FROM cm_print WHERE sale IN (?,?)",data['orders']).fetchone()==(2,)
        scan('00-pick/78',first)
        scan('4006381333931',second)
        verify('complete')
        control(page.get_by_text('Исправить',exact=True).first).click()
        post('reduce')
        assert quantities()==[1,1]
        scan('00-PICK/78',first)
        post('done')
        assert quantities()==[2,1]
        assert db.execute("SELECT count(*) FROM cm_order WHERE id IN (?,?) AND state='packed'",data['orders']).fetchone()==(2,)
        assert db.execute('SELECT qty FROM cm_stock WHERE product=?',(data['product'],)).fetchone()==(9,)
        assert page.url==group and not form('scan').count()
        verify('history')
        follow(page.get_by_text('Все группы',exact=True))
        verify('list')
        # A regular order may still be completed through the original whole-line checkboxes.
        go('/admin/commerce/orders?id='+str(data['single']))
        verify('single')
        single=page.locator('form').filter(has=page.locator('input[name=task][value=pick]'))
        control(single.locator('input[type=checkbox]')).check()
        follow(single.locator('button[type=submit]'))
        assert db.execute('SELECT picked FROM cm_line WHERE sale=?',(data['single'],)).fetchone()==(2,)
        follow(page.get_by_text('Завершить сборку',exact=True))
        assert db.execute('SELECT state FROM cm_order WHERE id=?',(data['single'],)).fetchone()==('packed',)
        assert page.goto(url+'/admin/commerce/packages',wait_until='domcontentloaded').status==404
        page.context.clear_cookies()
        go('/admin/login')
        page.locator('[name=login]').first.fill('test-ops')
        page.locator('[name=password]').first.fill(pwd)
        follow(page.locator('button[type=submit]').first)
        go('/admin/commerce/packages')
        if skip.is_visible():
            skip.click()
            skip.wait_for(state='hidden')
        verify('packages')
        page.locator('.cm [name=sku]').first.fill('PACK-SET1')
        follow(page.get_by_text('Открыть товар',exact=True))
        verify('package-form')
        page.locator('[name="parts[0][sku]"]').fill('00-PICK/78')
        page.locator('[name="parts[0][units]"]').fill('2')
        follow(page.get_by_text('Проверить состав',exact=True))
        verify('package-plan')
        assert 'После подтверждения 4 шт.' in page.locator('.cm').inner_text()
        kit=(data['kit'],)
        def available():
            return db.execute("SELECT qty FROM cm_sale_stock WHERE product=?",kit).fetchone()[0]
        assert available()==0
        control(page.locator('.cm [name=confirm]')).check()
        follow(page.get_by_text('Подтвердить сборку по деталям',exact=True))
        assert available()==4
        go('/admin/commerce/stock?sku=PACK-SET1')
        verify('package-stock')
        assert 'Для продажи 4 шт.' in page.locator('.cm').inner_text()
        assert not page.locator('.cm [name=qty]').count()
        # Two independent buyers see enough pieces before either reservation starts.
        contender='''require 'site/app/lib/bootstrap.php'; require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$customer=q_val("SELECT id FROM cm_customer WHERE email='pack@example.invalid'");
$id=cm_product("PACK-SET1"); $in=['items'=>[['id'=>$id,'qty'=>3]]];
$check=hash('sha256',cm_json(cm_quote($customer,$in)));
echo "ready",PHP_EOL; fflush(STDOUT);
if(trim(fgets(STDIN))!=="buy")exit(2);
try {echo cm_checkout($customer,$in,cm_id(),$check);}
catch(DomainException $e){echo 0;}'''
        processes=[subprocess.Popen(php+['-r',contender],cwd=here,stdin=subprocess.PIPE,stdout=subprocess.PIPE) for _ in range(2)]
        try:
            assert all(p.stdout.readline()==b'ready\n' for p in processes)
            for p in processes:
                p.stdin.write(b'buy\n')
                p.stdin.flush()
            results=sorted(int(p.communicate(timeout=20)[0]) for p in processes)
            assert all(p.returncode==0 for p in processes)
            assert results[0]==0 and results[1]>0 and available()==1
            undo=contender.split('$customer=')[0]+'cm_state((int)$argv[1],"cancelled","QA");'
            subprocess.run(php+['-r',undo,str(results[1])],cwd=here,check=True)
            assert available()==4
        finally:
            for p in processes:
                if p.poll() is None:
                    p.kill()
                    p.wait()
        # A stale marketplace event cannot use a newer recipe without a reviewed decision.
        previous=db.execute("SELECT value FROM settings WHERE key='commerce.connections.v1'").fetchone()
        init=contender.split('$customer=')[0]
        late=init+'''
$patch=cm_conn_read()['patch'];
$patch['general']['network']=false;
$patch['channels']['wb.0']=['order'=>true,'stock'=>false,'warehouse'=>100,'since'=>time()-300];
cm_conn_write($patch);
cm_link(cm_product('PACK-SET1'),'wb',0,'9634857','100',true);
$event=['id'=>'late-97423','state'=>'new','created'=>time()-120,'version'=>time(),'items'=>[['remote'=>'9634857','qty'=>1,'price'=>20770,'warehouse'=>100]]];
try{cm_external_order('wb',0,$event);exit(3);}
catch(DomainException $e){
    cm_queue('order','order:wb:0:late-97423',['market'=>'wb','shop'=>0,'event'=>$event]);
    q("UPDATE cm_job SET state='review',error=? WHERE uniq='order:wb:0:late-97423'",[$e->getMessage()]);
}'''
        try:
            subprocess.run(php+['-r',late],cwd=here,check=True)
            go('/admin/commerce/jobs?state=review')
            follow(page.get_by_text('Сверить состав заказа',exact=True))
            verify('package-review')
            assert available()==4 and 'late-97423' in page.locator('.cm').inner_text()
            page.locator('.cm [name=reason]').fill('Сверен точный состав по накладной склада')
            control(page.locator('.cm [name=confirm]')).check()
            follow(page.get_by_text('Принять заказ и списать со склада',exact=True))
            assert available()==3
            assert '00-PICK/78 × 2' in page.locator('.cm').inner_text()
            cancel=init+'''
$event=json_decode(q_val("SELECT payload FROM cm_job WHERE uniq='order:wb:0:late-97423'"),true)['event'];
$event['state']='cancelled';$event['version']++;
cm_external_order('wb',0,$event);'''
            subprocess.run(php+['-r',cancel],cwd=here,check=True)
            assert available()==4
            # No remote calls, even while the local configuration contains a synthetic binding.
            change=init+'''
$patch=cm_conn_read()['patch'];
$patch['channels']['wb.0']['stock']=true;
cm_conn_write($patch);
setting_save('mp_api',['wb_token'=>'local-test-only']);'''
            subprocess.run(php+['-r',change],cwd=here,check=True)
            go('/admin/commerce/inventory?channel=wb.0')
            follow(page.get_by_text('Сверить кабинет',exact=True))
            verify('guard-account')
            control(page.locator('input[name^="ids["]')).check()
            follow(page.get_by_text('Проверить выбранные',exact=True))
            verify('guard-confirm')
            control(page.locator('.cm [name=confirm]')).check()
            follow(page.get_by_text('Подтвердить привязки',exact=True))
            assert 'Подтверждено' in page.locator('.cm').inner_text()
            follow(page.get_by_text('Все риски',exact=True))
            verify('guard-summary')
            follow(page.get_by_text('00-PICK/78',exact=True))
            verify('guard-item')
            page.locator('.cm [name=minutes]').select_option('15')
            follow(page.get_by_text('Проверить изменение',exact=True))
            verify('guard-preview')
            control(page.locator('.cm [name=confirm]')).check()
            follow(page.get_by_text('Сохранить настройку',exact=True))
            assert db.execute('SELECT minutes FROM cm_stock_guard WHERE product=?',(data['product'],)).fetchone()==(15,)
            assert available()==4 and not db.execute('SELECT 1 FROM cm_stock_receipt').fetchone()
        finally:
            if previous:
                db.execute("UPDATE settings SET value=? WHERE key='commerce.connections.v1'",previous)
            else:
                db.execute("DELETE FROM settings WHERE key='commerce.connections.v1'")
            db.commit()
        go('/admin/commerce/purchase?procurement=1&offer='+str(data['offer']))
        page.locator('.cm [name=minimum]').fill('5')
        page.locator('.cm [name=step]').fill('4')
        control(page.locator('.cm [name=confirm]')).check()
        verify('lots')
        follow(page.get_by_text('Сохранить условия',exact=True))
        go('/admin/commerce/purchase?procurement=1&sku=PACK-SET1')
        page.locator('[name="targets[0][qty]"]').fill('7')
        verify('kit-demand')
        follow(page.get_by_text('Сравнить предложения',exact=True))
        verify('kit-cost')
        assert 'выбрано 8 шт.' in page.locator('.cm').inner_text()
        page.locator('.cm [name=strategy]').first.select_option('speed')
        follow(page.get_by_text('Пересчитать с отбором',exact=True))
        assert 'выбрано 6 шт.' in page.locator('.cm').inner_text()
        page.locator('.cm [name=strategy]').first.select_option('cost')
        follow(page.get_by_text('Пересчитать с отбором',exact=True))
        control(page.locator('.cm [name=extra]')).check()
        control(page.locator('.cm [name=confirm]')).check()
        follow(page.get_by_text('Создать черновики закупок',exact=True))
        verify('kit-drafts')
        assert 'Черновик' in page.locator('.cm').inner_text() and available()==4
        assert db.execute("SELECT qty,cost FROM cm_purchase_line WHERE offer=?",(data['offer'],)).fetchall()==[(8,10000)]
        go('/admin/commerce/packages?sku=PACK-SET1')
        control(page.get_by_text('Вернуть отдельный учёт',exact=True)).click()
        follow(page.get_by_text('Проверить отключение',exact=True))
        control(page.locator('.cm [name=confirm]')).check()
        follow(page.get_by_text('Перейти на отдельный учёт',exact=True))
        assert available()==0
        single=str(data['single'])
        order='/admin/commerce/orders?id='+single
        ready=init+'''$id=(int)$argv[1];cm_paid($id,cm_order($id)['total'],'Касса');cm_state($id,'ready','QA');'''
        subprocess.run(php+['-r',ready,single],cwd=here,check=True)
        go(order+'&print=item')
        verify('item')
        def printed():
            return db.execute("SELECT count(*) FROM cm_dispatch_print WHERE sale=?",(single,)).fetchone()[0]
        label=page.locator('.cm-tag')
        assert label.count()==2
        code=label.first.locator('svg').get_attribute('aria-label').split()[-1]
        assert code.startswith('D'+single+'-') and not printed()
        page.emulate_media(media='print')
        assert page.locator('[data-print]').is_hidden() and page.locator('[name=confirm]').is_hidden()
        assert len(page.pdf(path=scr/'labels.pdf',prefer_css_page_size=True))>5000
        page.emulate_media(media='screen')
        control(page.locator('[name=confirm]')).check()
        follow(page.get_by_text('Подтвердить печать',exact=True))
        assert printed()==1
        go(order+'&print=item')
        page.locator('[name=reason]').fill('Повреждение наклейки')
        control(page.locator('[name=confirm]')).check()
        follow(page.get_by_text('Отметить повторную печать',exact=True))
        assert printed()==2
        follow(page.get_by_text('Контроль отгрузки',exact=True))
        verify('dispatch')
        page.locator('input[name=scan]').fill(code)
        follow(page.get_by_text('Проверить посылку',exact=True))
        verify('handoff')
        control(page.locator('.cm [name=confirm]')).check()
        follow(page.get_by_text('Отметить передачу',exact=True))
        assert db.execute('SELECT active FROM cm_dispatch_handoff WHERE sale=?',(single,)).fetchone()==(1,)
        assert db.execute('SELECT state FROM cm_order WHERE id=?',(single,)).fetchone()==('ready',)
        page.locator('input[name=scan]').fill(code)
        follow(page.get_by_text('Проверить посылку',exact=True))
        assert not page.get_by_text('Отметить передачу',exact=True).count()
        control(page.get_by_text('Исправить отметку',exact=True)).click()
        page.locator('.cm [name=reason]').fill('Товар вернулся к кладовщику')
        control(page.locator('.cm [name=confirm]')).check()
        verify('handoff-return')
        follow(page.get_by_text('Снять отметку',exact=True))
        assert db.execute('SELECT active FROM cm_dispatch_handoff WHERE sale=?',(single,)).fetchone()==(0,)
        # Two employees receive an identical preview, then confirm through separate DB connections.
        transfer=init+'''
$GLOBALS['avtom_admin_user']=['id'=>(int)$argv[2],'role'=>'manager','permissions'=>'["commerce"]'];
$id=(int)$argv[1];
$stamp=cm_dispatch_status(cm_order($id))['stamp'];
$command=['task'=>'dispatch_handoff','id'=>$id,'confirm'=>'1','code'=>cm_dispatch_code($id),'stamp'=>$stamp];
echo "ready",PHP_EOL;fflush(STDOUT);
if(trim(fgets(STDIN))!=="go")exit(2);
try{cm_dispatch_action($command,"Проверил №".$argv[2]);echo 1;}
catch(DomainException $e){echo 0;}'''
        contenders=[subprocess.Popen(php+['-r',transfer,single,str(n)],cwd=here,stdin=subprocess.PIPE,stdout=subprocess.PIPE) for n in (5,6)]
        try:
            assert all(p.stdout.readline()==b'ready\n' for p in contenders)
            for p in contenders:
                p.stdin.write(b'go\n')
                p.stdin.flush()
            assert sorted(int(p.communicate(timeout=20)[0]) for p in contenders)==[0,1]
            assert all(p.returncode==0 for p in contenders)
            assert db.execute('SELECT active,revision FROM cm_dispatch_handoff WHERE sale=?',(single,)).fetchone()==(1,3)
            assert db.execute('SELECT count(*) FROM cm_dispatch_event WHERE sale=?',(single,)).fetchone()==(3,)
        finally:
            for p in contenders:
                if p.poll() is None:
                    p.kill()
                    p.wait()
        assert not errors,errors
        print(f'PASS regular order, SKU, GTIN, corrections, PDF, confirmed print, kit setup, concurrent reservations, late order review, local purchasing, print receipts, dispatch, permissions and {layouts} layout checks')
    finally:
        browser.close()
        db.close()
