import subprocess
# Executed in a temporary test directory by test-commerce.py --browser only.
import sqlite3,secrets,json
from playwright.sync_api import sync_playwright
from pathlib import Path
if not globals().get('isolated') or not here.name.startswith('avtom_test_'):raise SystemExit(2)
db=sqlite3.connect(here/'data/avtom.sqlite')
scr.mkdir(parents=True,exist_ok=True)
email='buyer'+secrets.token_hex(3)+'@example.invalid'
with sync_playwright() as pw:
 b=pw.chromium.launch(headless=True,args=['--no-sandbox'])
 p=b.new_page(locale='ru-RU',viewport={'width':1440,'height':1000})
 p.set_default_timeout(18000)
 p.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url,'data:','blob:')) else r.abort())
 errors=[]
 p.on('pageerror',lambda err:errors.append(str(err)[:135]))
 def goto(path):
  r=p.goto(url+path,wait_until='domcontentloaded')
  assert r.status==200,(r.status,path,p.locator('body').inner_text()[:90])
 def shoot(name):
  p.wait_for_timeout(300)
  p.screenshot(path=str(scr/(name+'.png')))
 def inp(name,v):p.locator('form [name="'+name+'"]:visible').first.fill(str(v))
 def send(act):
  f=p.locator('input[name=task][value="'+act+'"]').first.locator('..')
  with p.expect_navigation(wait_until='domcontentloaded'):
   f.locator('button[type=submit]').last.click(force=True)
  assert p.locator('.cm-warning[role=alert]').count()==0, p.locator('.cm-warning[role=alert]').all_inner_texts()
 try:
  goto('/account/register')
  shoot('register')
  inp('name','Покупатель');inp('email',email);inp('password',pwd);p.locator('[name=terms]').check(force=True);send('register')
  link=subprocess.check_output(php+[str(project/'tools/test-access-link.php')],cwd=here,text=True)
  goto(link);inp('password',pwd);send('verify')
  inp('email',email);inp('password',pwd);send('login')
  print('login',p.url,flush=True)
  p.evaluate("localStorage.setItem('avtom-cart',JSON.stringify([{id:2,qty:3}]))")
  goto('/checkout?buy=1');inp('phone','+79990000001');inp('coupon','NOT-A-VALID-COUPON')
  try:send('quote')
  except AssertionError:pass
  assert p.locator('.cm-warning[role=alert]').count()==1 and p.url.endswith('?buy=1')
  inp('coupon','');send('quote')
  assert 'LAP-10488' in p.locator('.cm').inner_text()
  p.get_by_text('Изменить',exact=True).click()
  assert p.url.endswith('?buy=1')
  send('quote');shoot('direct')
  p.set_viewport_size({'width':375,'height':840});shoot('mobile-quote')
  assert p.evaluate('document.documentElement.scrollWidth <= innerWidth')
  p.set_viewport_size({'width':1440,'height':990});p.locator('[name=agreement]').check(force=True);send('buy')
  assert json.loads(p.evaluate("localStorage.getItem('avtom-cart')"))==[{'id':2,'qty':3}]
  p.evaluate("localStorage.setItem('avtom-cart',JSON.stringify([{id:1,qty:1}]))")
  goto('/checkout');inp('phone','+79990000001');send('quote');shoot('quote');p.locator('[name=agreement]').check(force=True);send('buy');shoot('orders')
  assert 'Заказ №' in p.locator('.cm').inner_text()
  assert p.evaluate("localStorage.getItem('avtom-cart')")=='[]'
  goto('/account/garage');inp('model','Ford Focus II');inp('year',2010);inp('engine','1.6');send('car')
  p.set_viewport_size({'width':375,'height':850})
  for tab in ['garage','profile','returns','orders','balance']:
   goto('/account/'+tab);shoot('buyer-'+tab)
   assert p.locator('main>#cookie').count()==1 and p.locator('.dock>#cookie').count()==0
   if tab=='garage':
    assert p.locator('.cm-public').evaluate("(v)=>v.getBoundingClientRect().top>=document.getElementById('cookie').getBoundingClientRect().bottom")
  p.set_viewport_size({'width':1440,'height':990})
  goto('/admin/login')
  inp('login','test-ops');inp('password',pwd)
  with p.expect_navigation(wait_until='domcontentloaded'):p.locator('button[type=submit]').first.click(force=True)
  print('admin',p.url,flush=True)
  goto('/admin/commerce/orders')
  skip=p.get_by_text('Пропустить',exact=True).first
  if skip.is_visible():skip.click(force=True)
  p.wait_for_timeout(350)
  shoot('admin-orders')
  goto('/admin/commerce/orders?id=1')
  if p.locator('input[name=task][value=pick]').count() and p.locator('input[name^=picked]').count():
   p.locator('input[name^=picked]').first.check(force=True)
   send('pick')
  goto('/admin/commerce/orders?id=1&print=pick')
  p.locator('input[name=confirm]').check()
  send('print')
  p.locator('#prints details summary').filter(has_text='История печати').click()
  assert 'Менеджер ·' in p.locator('#prints').inner_text()
  send('state')
  assert p.get_by_role('button',name='Готов к выдаче').count()==1
  send('state')
  assert 'Готов к выдаче' in p.locator('.cm').inner_text() and 'Самовывоз' in p.locator('.cm').inner_text()
  shoot('pickup')
  goto('/account/orders')
  assert 'Готов к выдаче' in p.locator('.cm').inner_text()
  shoot('customer-pickup')
  goto('/admin/commerce/cost?sku=LAP-10488')
  inp('cost','950');inp('price','1799');inp('commission','16');inp('logistics','120');inp('tax','6');inp('target','18')
  f=p.locator('input[name=task][value=estimate]').first.locator('..')
  with p.expect_navigation(wait_until='domcontentloaded'):
   f.locator('button[type=submit]').last.click(force=True)
  assert 'Рекомендуемая цена' in p.locator('.cm').inner_text()
  assert p.locator('[data-sum=profit]').inner_text().replace('\\xa0',' ')=='333,22 ₽',p.locator('[data-sum=profit]').inner_text()
  shoot('admin-cost')
  p.locator('[data-sum=recommended]').scroll_into_view_if_needed()
  inp('price','1000')
  assert p.locator('[data-sum=profit]').inner_text().startswith('-290')
  inp('price','1799')
  goto('/admin/commerce/cost?q=LAP-10488')
  assert p.locator('[data-price-row]').count()==1,p.locator('.cm').inner_text()[:300]
  p.locator('[data-price-all]').check()
  send('fin_preview')
  assert 'Изменения на сайте · 1' in p.locator('.cm').inner_text(),p.locator('.cm').inner_text()[:600]
  p.locator('[name=confirm]').check()
  send('fin_apply')
  assert db.execute('select price from cm_stock where product=1').fetchone()[0]==178400
  goto('/admin/commerce/cost?sku=LAP-10488');send('fin_undo')
  assert db.execute('select price from cm_stock where product=1').fetchone()[0]==179900
  goto('/admin/commerce/orders?id=1')
  f=p.locator('[name=task][value=cash]').locator('..')
  f.evaluate("f=>f.closest('details').open=true")
  f.locator('[name=amount]').fill('1799')
  p.once('dialog',lambda d:d.accept())
  send('cash');send('state')
  goto('/admin/commerce/finance?sale=1')
  for k,v in dict(purchase='950',commission='0',tax='107.94',ads='0',other='10',acquiring='37',shipping='30',reference='Отчёт по смене').items(): inp(k,v)
  p.locator('[name=checked]').check();send('fin_settle')
  assert 'По документам' in p.locator('.cm').inner_text()
  shoot('settle')
  goto('/admin/commerce/finance')
  p.locator('[data-expand]').click()
  inp('note','Аренда места хранения');inp('amount','125');send('fin_expense')
  assert '539,06' in p.locator('.cm').inner_text(),p.locator('.cm').inner_text()[-700:]
  p.evaluate('window.scrollTo(0,0)');shoot('dashboard')
  with p.expect_download() as down:p.get_by_text('Скачать CSV',exact=True).click()
  assert '664.06' in down.value.path().read_text(encoding='utf-8-sig')
  p.locator('#statement summary').click()
  with p.expect_download() as down:p.get_by_text('Скачать шаблон сверки',exact=True).click()
  template=down.value.path().read_text(encoding='utf-8-sig')
  assert template.rstrip().endswith(';')
  sheet=here/'statement.csv'
  sheet.write_text(template.rstrip()+'Смена 11\n',encoding='utf-8-sig')
  p.locator('input[name=sheet]').set_input_files(str(sheet))
  send('fin_import')
  assert 'Сверка по таблице · 1' in p.locator('.cm').inner_text()
  shoot('verify-batch')
  p.locator('[name=confirm]').first.check();send('fin_commit')
  assert db.execute('select reference from cm_settlement where sale=1').fetchone()[0]=='Смена 11'
  goto('/admin/commerce/finance')
  p.locator('.a-help summary').first.click()
  p.locator('.a-help [data-stour]').first.click()
  assert p.locator('.a-tour-card').first.is_visible()
  p.keyboard.press('Escape')
  print('PASS pricing, preview, commit, undo, paid pickup, actual costs, operating expenses and CSV',flush=True)
  goto('/admin/commerce/finance?mix=1')
  assert p.locator('.biz-mix').count()==1
  p.get_by_text('Рассчитать акцию',exact=True).click()
  inp('discount',5);inp('growth',10);inp('budget',50)
  with p.expect_navigation(wait_until='domcontentloaded'):p.get_by_role('button',name='Рассчитать акцию',exact=True).click()
  assert p.locator('#forecast').is_visible()
  shoot('campaign')
  goto('/admin/commerce/finance?mix=1')
  p.locator('.biz-mix-detail summary').first.click()
  p.get_by_text('Заказы и расходы',exact=True).first.click()
  assert p.get_by_text('Открыть сверку №1',exact=True).count()==1
  goto('/admin/commerce/cards?sku=LAP-10488')
  send('creative')
  assert p.locator('.studio-slide').count()==6
  with p.expect_download() as down: p.get_by_text('Скачать ZIP версии №').click(force=True)
  down.value.save_as(str(scr/'slides.zip'))
  inp('description','Проверенный текст для маркетплейса')
  send('card_edit')
  assert p.locator('textarea[name=description]').input_value()=='Проверенный текст для маркетплейса'
  assert db.execute('select count(*) from cm_draft').fetchone()[0]==2
  r=p.request.get(url+p.locator('.studio-slide .studio-preview').first.get_attribute('href').replace('?','/admin/commerce/cards?',1))
  assert r.headers['content-type'].startswith('image/jpeg') and len(r.body())>5000
  goto('/admin/commerce/stock?sku=LAP-10488')
  p.evaluate("document.documentElement.setAttribute('data-theme','dark')")
  shoot('stock-dark')
  goto('/admin/commerce')
  assert p.locator('.op-week').count()==1 and p.locator('.op-days [aria-current=date] b').inner_text()=='2'
  assert p.locator('.op-focus a[href$="?id=2"]').count()==1
  shoot('workday')
  p.set_viewport_size({'width':375,'height':820})
  shoot('workday-mobile')
  p.locator('.biz-open').click()
  assert p.locator('.biz-main').is_visible()
  p.locator('.biz-main a').first.focus(); p.keyboard.press('Escape')
  assert not p.locator('.biz-main').is_visible()
  p.locator('.biz-open').click()
  p.get_by_role('navigation',name='Управление продажами').get_by_text('Финансы',exact=True).click()
  assert p.url.endswith('/finance')
  p.set_viewport_size({'width':1440,'height':990})
  goto('/admin/commerce/cost?sku=LAP-10488&plan=1')
  assert not p.locator('.cm [role=alert]').count(),p.locator('.cm [role=alert]').all_inner_texts()
  inp('quantity','10'); inp('scenario_price','1899');inp('growth','5');inp('overhead','450');inp('objective','2000')
  with p.expect_navigation(wait_until='domcontentloaded'):p.get_by_role('button',name='Сравнить результат').click()
  inp('title','ТО в декабре')
  send('plan_save')
  assert 'ТО в декабре' in p.locator('.cm').inner_text()
  assert db.execute('select price from cm_stock where product=1').fetchone()[0]==179900
  p.get_by_text('Сравнение магазинов',exact=True).first.scroll_into_view_if_needed()
  shoot('plan')
  for route in ['/','/cart','/catalog','/search?q=LAP-10488','/product/gazovye-upory-bagazhnika-liftautopro-dlya-ford-focus-ii-sedan-lap-10488','/admin/products','/admin/avito']:
   goto(route)
   assert 'Ошибка сервера' not in p.locator('body').inner_text()
   print('existing',route,flush=True)
  for tab in ['overview','fbo','inventory','finance','finance?mix=1','finance?mix=1&promo=1','finance?compare=1','cost','stock','purchase','connections','orders','orders?id=1','stock?sku=LAP-10488','suppliers','returns','messages','crm','cost?sku=LAP-10488','cards?sku=LAP-10488','jobs']:
   goto('/admin/commerce/'+tab)
   assert p.locator('.cm').count(),(tab,p.locator('body').inner_text()[:100])
   assert not p.locator('.cm [role=alert]').count(),p.locator('.cm [role=alert]').all_inner_texts()
   if tab!='cost?sku=LAP-10488':shoot('admin-'+tab.split('?')[0]+('1' if 'id=' in tab else ('-one' if 'sku=' in tab else '')))
   print(tab,p.locator('h1').first.inner_text(),flush=True)
  p.set_viewport_size({'width':375,'height':820})
  for tab in ['finance','stock?sku=LAP-10488','orders','cost?sku=LAP-10488','crm']:
   goto('/admin/commerce/'+tab);shoot('mobile-'+tab.split('?')[0])
  layouts=0
  for theme in ['light','dark']:
   p.context.add_cookies([{'url':url,'name':'avtom_theme','value':theme}])
   for route in ['/admin/commerce','/admin/commerce/fbo','/admin/commerce/inventory','/admin/commerce/finance?report=0','/admin/commerce/cost?sku=LAP-10488&plan=1','/admin/commerce/crm?marketing=compose','/admin/commerce/crm?marketing=history','/admin/commerce/orders?id=1','/admin/commerce/finance','/admin/commerce/finance?sale=1','/admin/commerce/stock','/admin/commerce/purchase','/admin/commerce/cost','/admin/commerce/returns','/admin/commerce/connections','/admin/commerce/stock?sku=LAP-10488','/admin/commerce/orders','/account/login','/admin/commerce/cost?sku=LAP-10488','/admin/commerce/cards?sku=LAP-10488','/admin/commerce/suppliers','/admin/commerce/jobs','/admin/commerce/messages','/admin/commerce/crm']:
    goto(route)
    p.wait_for_load_state('load')
    assert p.locator('html').get_attribute('data-theme')==theme
    assert not p.locator('.cm [role=alert]').count(),(route,p.locator('.cm [role=alert]').all_inner_texts())
    for w in [1440,768,390,320]:
     p.set_viewport_size({'width':w,'height':980})
     p.wait_for_timeout(75)
     result=p.evaluate('''[document.documentElement.scrollWidth-innerWidth,...Array.from(document.querySelectorAll('.cm form,.cm section,.cm table,.cm nav,.cm label')).filter(v=>v.clientWidth&&v.scrollWidth>v.clientWidth+3).map(i=>i.tagName+i.className+':'+i.scrollWidth+'>'+i.clientWidth)]''')
     layouts+=1
     assert result==[0],(route,theme,w,result[:12])
     if route=='/admin/commerce/finance':shoot('report-'+theme+'-'+str(w))
     if route=='/admin/commerce/cost' and theme=='light' and w in [320,768]:shoot('prices-'+str(w))
     if w==1440 and theme=='dark' and 'stock' in route:shoot('stock-dark')
     if w==1440 and theme=='light' and 'orders' in route: shoot('admin-orders')
     if w==390 and theme=='dark' and 'orders' in route: shoot('mobile-dark')
     if w==390 and theme=='dark' and 'login' in route: shoot('login-dark')
  assert not errors,errors
  print(f'PASS browser checkout, pickup, workday, planner, {layouts} layout checks and existing routes',flush=True)
 except Exception:
  print(p.url.split('?')[0],p.locator('body').inner_text()[:490])
  shoot('error')
  raise
 finally:b.close()
