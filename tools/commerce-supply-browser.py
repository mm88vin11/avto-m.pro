"""Customer, manager and owner journey. Run via test-commerce.py --supply-browser."""
import json
import sqlite3
import subprocess
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
# Keep the test separate from the orders and customers created by --browser.
fixture=subprocess.check_output(php+['-r',"""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$pass=q_val("SELECT pass_hash FROM users WHERE login='test-ops'");
q_ins('users',['login'=>'supply-staff','pass_hash'=>$pass,'role'=>'manager','permissions'=>cm_json(['commerce']),'name'=>'Сотрудник']);
$customer=q_ins('cm_customer',['name'=>'Наталья Иванова','email'=>'supply@example.invalid','password'=>$pass,'verified'=>1,'phone'=>'+79998887766','created'=>time()]);
$source=cm_supplier(['name'=>'Закрытый источник','delay'=>2,'visible'=>1,'tiers'=>'0=50']);
$offer=cm_offer($source,['sku'=>'00-СЦ-48','brand'=>'Тест Бренд','title'=>'Фильтр салона для автомобиля','qty'=>12,'days'=>3,'cost'=>'100']);
q_upd('cm_supplier',['connector'=>'offline-test'],$source);
$product=cm_product_draft($offer);
q_upd('products',['published'=>1],$product);
echo cm_json(compact('customer','offer','product','source'));"""],cwd=here)
ids=json.loads(fixture)
db=sqlite3.connect(here/'data/avtom.sqlite')
errors=[]
layouts=0


def go(page,path):
    response=page.goto(url+path,wait_until='domcontentloaded')
    assert response.status==200,(response.status,path)


def form(page,task):
    return page.locator('form').filter(has=page.locator('input[name=task][value="'+task+'"]'))


def center(locator):
    # Focus the requested control above the mobile dock. Don't force clicks through sticky navigation.
    locator.evaluate("a=>a.scrollIntoView({block:'center',behavior:'instant'})")
    return locator


def follow(page,element):
    with page.expect_navigation(wait_until='domcontentloaded'):
        center(element).click()


def send(page,target,error=False):
    follow(page,target.locator('button[type=submit]').first)
    messages=page.locator('.cm-warning[role=alert]').all_inner_texts()
    assert bool(messages)==error,(page.url,messages)


def verify_layout(page,screen):
    global layouts
    page.evaluate('document.fonts.ready')
    for width in (1440,768,320,375):
        page.set_viewport_size({'width':width,'height':880})
        overflow=page.evaluate('''[document.documentElement.scrollWidth-innerWidth,...Array.from(document.querySelectorAll('.cm form,.cm section,.cm table,.cm nav,.cm label')).filter(v=>v.clientWidth&&v.scrollWidth>v.clientWidth+3).map(i=>i.tagName+i.className+':'+i.scrollWidth+'>'+i.clientWidth)]''')
        assert overflow[0]<=0 and len(overflow)==1,(screen,width,overflow)
        layouts+=1
        if width in (1440,375) and screen in ('queue','owner','ready','checkout','purchased','mapping','review','calendar','active'):
            page.screenshot(path=scr/f'supply-{screen}-{width}.png',full_page=True)


def fresh_page(browser):
    page=browser.new_page(locale='ru-RU',viewport={'width':375,'height':880},reduced_motion='reduce')
    page.set_default_timeout(12000)
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith((url+'/','data:','blob:')) else route.abort())
    page.on('pageerror',lambda err:errors.append(str(err)[:135]))
    return page


def login_staff(browser,user):
    page=fresh_page(browser)
    go(page,'/admin/login')
    page.locator('[name=login]').first.fill(user)
    page.locator('[name=password]').first.fill(pwd)
    send(page,page.locator('body'))
    go(page,'/admin/commerce/orders')
    skip=page.get_by_text('Пропустить',exact=True).first
    if skip.is_visible():
        skip.click()
        skip.wait_for(state='hidden')
    return page


def update_stock(owner,path,quantity):
    follow(owner,owner.locator('.cm-sheet a[href*="/stock?sku="]'))
    stock=form(owner,'stock')
    stock.locator('[name=qty]').fill(str(quantity))
    stock.locator('[name=buffer]').fill('1')
    stock.locator('[name=price]').fill('179')
    send(owner,stock)
    go(owner,path)


def open_purchase(owner):
    ready=form(owner,'supply_ready')
    ready.locator('[name=price]').fill('159,25')
    center(ready.locator('[name=confirm]')).check()
    send(owner,ready)


def preview(customer,path):
    go(customer,'/account/requests')
    verify_layout(customer,'requests')
    follow(customer,customer.locator('a.cm-button[href="?id='+str(request_id)+'"]'))
    assert customer.url==url+path and 'Можно оформить' in customer.locator('.cm').inner_text()
    assert 'Закрытый источник' not in customer.locator('.cm').inner_text()
    verify_layout(customer,'ready')
    follow(customer,customer.locator('.cm [href*="supply="]'))
    assert customer.url.startswith(url+'/checkout?buy='+str(ids['product'])+'&supply='+str(request_id)+'.'),customer.url
    quote=form(customer,'quote')
    assert quote.locator('input[type=hidden][name=qty]').input_value()=='2'
    assert '159,25' in quote.inner_text()
    verify_layout(customer,'checkout')
    send(customer,quote)
    assert '318,50' in customer.locator('.cm').inner_text()
    buy=form(customer,'buy')
    center(buy.locator('[name=agreement]')).check()
    return buy


def check_mapping(owner):
    go(owner,'/admin/commerce/suppliers?mapping=1')
    verify_layout(owner,'mapping')
    assert 'test-supply.example.invalid' not in owner.locator('.cm').inner_html()
    editor=form(owner,'supplier_rest_preview')
    editor.locator('[name=path]').fill('data')
    editor.locator('[name="column[cost]"]').fill('base.cost')
    editor.locator('[name=cost_unit]').select_option('kop')
    editor.locator('[name=lead_unit]').select_option('hours')
    editor.locator('[name=sku]').fill('00-СЦ-48')
    editor.locator('[name=brand]').fill('Тест Бренд')
    example={'sku':'00-СЦ-48','brand':'Тест Бренд','title':'Фильтр',
             'base.cost':10505,'currency':'RUB','qty':7,'days':25,'warehouse':'008'}
    data=json.dumps({'data':[example,dict(example,warehouse='007')],'extra':'discard-raw-response'})
    editor.locator('[name=sample]').fill(data)
    send(owner,editor,error=True)
    assert 'несколько точных предложений' in owner.locator('.cm-warning[role=alert]').inner_text()
    assert editor.locator('[name=sample]').input_value()==''
    editor.locator('[name=warehouse_column]').fill('warehouse')
    editor.locator('[name=warehouse]').fill('008')
    editor.locator('[name=sample]').fill(data)
    send(owner,editor)
    preview=owner.locator('.cm').inner_text()
    assert '105,05 ₽' in preview and 'Поставка 2 дн.' in preview and '157,58 ₽' in preview
    assert 'discard-raw-response' not in owner.locator('.cm').inner_html()
    verify_layout(owner,'review')
    save=form(owner,'supplier_rest_save')
    center(save.locator('[name=confirm]')).check()
    send(owner,save)
    assert 'Поля заданы владельцем' in owner.locator('.cm').inner_text()
    assert 'Подключение выключено' in owner.locator('.cm').inner_text()
    assert editor.locator('[name=warehouse]').input_value()=='008'
    assert db.execute('SELECT cost FROM cm_offer WHERE id=?',(ids['offer'],)).fetchone()==(10000,)


with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
    try:
        buyer=fresh_page(browser)
        go(buyer,'/account/request?offer='+str(ids['offer']))
        login=form(buyer,'login')
        login.locator('[name=email]').fill('supply@example.invalid')
        login.locator('[name=password]').fill(pwd)
        send(buyer,login)
        verify_layout(buyer,'offer')
        buyer.evaluate("localStorage.setItem('avtom-cart',JSON.stringify([{id:2,qty:3}]))")
        request=form(buyer,'request')
        request.locator('[name=qty]').fill('2')
        send(buyer,request)
        request_id=int(parse_qs(urlsplit(buyer.url).query)['id'][0])
        path='/account/requests?id='+str(request_id)
        admin_path='/admin/commerce/requests?id='+str(request_id)
        assert buyer.url==url+path
        verify_layout(buyer,'created')

        manager=login_staff(browser,'supply-staff')
        go(manager,'/admin/commerce/requests?state=new')
        verify_layout(manager,'queue')
        follow(manager,manager.locator('.cm-sheet a[href="?id='+str(request_id)+'"]').first)
        assert 'Закрытый источник' not in manager.locator('.cm').inner_text()
        assert form(manager,'supply_ready').count()==0 and form(manager,'supply_confirm').count()==0
        verify_layout(manager,'manager')
        response=form(manager,'supply_review')
        response.locator('[name=message]').fill('Проверяем срок поставки')
        send(manager,response)

        owner=login_staff(browser,'test-ops')
        go(owner,admin_path)
        verify_layout(owner,'owner')
        approval=form(owner,'supply_confirm')
        approval.locator('[name=price]').fill('159,25')
        center(approval.locator('[name=confirm]')).check()
        send(owner,approval)
        go(buyer,path)
        assert 'Поставка подтверждена' in buyer.locator('.cm').inner_text()
        assert buyer.locator('[href*="supply="]').count()==0
        verify_layout(buyer,'confirmed')
        assert not db.execute('SELECT 1 FROM cm_stock WHERE product=?',(ids['product'],)).fetchone()

        update_stock(owner,admin_path,5)
        open_purchase(owner)
        buy=preview(buyer,path)
        # A different employee changes stock between quote and agreement.
        update_stock(owner,admin_path,6)
        send(buyer,buy,error=True)
        assert 'Изменились товар' in buyer.locator('.cm').inner_text()
        assert not db.execute('SELECT 1 FROM cm_order WHERE customer=?',(ids['customer'],)).fetchone()
        go(buyer,path)
        send(buyer,form(buyer,'supply_refresh'))
        go(owner,admin_path)
        open_purchase(owner)
        send(buyer,preview(buyer,path))
        sale,subtotal,total=db.execute('SELECT id,subtotal,total FROM cm_order WHERE customer=?',(ids['customer'],)).fetchone()
        assert subtotal==total==31850 and 'Заказ №'+str(sale) in buyer.locator('.cm').inner_text()
        assert db.execute('SELECT qty,buffer,price FROM cm_stock WHERE product=?',(ids['product'],)).fetchone()==(4,1,17900)
        assert db.execute('SELECT state,sale FROM cm_request WHERE id=?',(request_id,)).fetchone()==('purchased',sale)
        assert db.execute('SELECT count(*) FROM cm_payment WHERE sale=?',(sale,)).fetchone()==(0,)
        assert json.loads(buyer.evaluate("localStorage.getItem('avtom-cart')"))==[{'id':2,'qty':3}]
        go(buyer,path)
        assert 'Заказ оформлен' in buyer.locator('.cm').inner_text()
        assert buyer.locator('[href*="supply="]').count()==0
        verify_layout(buyer,'purchased')
        go(owner,admin_path)
        follow(owner,owner.locator('a[href="/admin/commerce/orders?id='+str(sale)+'"]'))
        assert '318,50' in owner.locator('.cm').inner_text()
        check_mapping(owner)
        go(owner,'/admin/commerce/suppliers?calendar='+str(ids['source']))
        schedule=form(owner,'supplier_review_calendar')
        verify_layout(owner,'calendar')
        center(schedule.locator('[name=enabled]')).check()
        schedule.locator('[name=cutoff]').fill('15:30')
        schedule.locator('[name=departure]').fill('13:30')
        send(owner,schedule,error=True)
        assert schedule.locator('[name=cutoff]').input_value()=='15:30'
        assert schedule.locator('[name=enabled]').is_checked()
        schedule.locator('[name=departure]').fill('17:00')
        send(owner,schedule)
        assert 'Ближайшая отгрузка' in owner.locator('.cm').inner_text()
        assert schedule.locator('[name=revision]').input_value()=='1'
        verify_layout(owner,'active')
        assert db.execute('SELECT enabled,cutoff,departure FROM cm_supplier_calendar WHERE supplier=?',(ids['source'],)).fetchone()==(1,'15:30','17:00')
        assert not errors,errors
        print(f'PASS supply request to order, roles, stale stock, reapproval, cart, JSON mapping and {layouts} layout checks')
    finally:
        db.close()
        browser.close()
