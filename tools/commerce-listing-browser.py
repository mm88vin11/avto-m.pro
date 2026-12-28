"""A local store and a local simulator of the three category contracts."""
import subprocess
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
# Last suite of the disposable fixture. Replace only its own config. External transports remain disabled.
fixture=subprocess.check_output(php+['-r',"""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$p=cm_item(cm_product('LAP-10488'));
q('UPDATE products SET description=? WHERE id=?',['Проверка размещения из карточки сайта.',$p['id']]);
setting_save('mp_api',['wb_token'=>'test','ymarket_token'=>'test','ymarket_business_id'=>678,'ozon_client_id'=>'1','ozon_api_key'=>'test']);
echo $p['category_id'];"""],cwd=here)
category=int(fixture.decode())
conf=here/'site/app/config.php'
start=conf.read_text().replace('<?php return [','<?php $config=[')
conf.write_text(start+r"""
$config['commerce']['network_lock']=true;
$config['commerce']['network']=false;
foreach(['ozon.0','wb.0','ym.0'] as $key)
 $config['commerce']['channels'][$key]=['publish'=>false,'categories'=>[__CAT__=>['category'=>123,'type'=>350,'defaults'=>[]]]];
$config['commerce']['http']=function($method,$url,$headers,$body){
 if(str_ends_with($url,'/v1/description-category/attribute')){
  $items=[['id'=>85,'name'=>'Бренд','type'=>'String','is_required'=>true,'dictionary_id'=>45],
      ['id'=>77,'name'=>'Модель','type'=>'String','is_required'=>true,'dictionary_id'=>26,'is_collection'=>true]];
  for($i=1;$i<=15;++$i)$items[]=['id'=>$i,'name'=>'Характеристика №'.$i,'type'=>'String'];
  return ['result'=>$items];
 }
 if(str_ends_with($url,'/values/search'))return ['result'=>[['id'=>1701,'value'=>'Завод'],['id'=>1802,'value'=>'Завод 2']]];
 if(str_contains($url,'/content/v2/object/charcs/123'))return ['data'=>[['charcID'=>20,'name'=>'Диаметр','unitName'=>'мм','required'=>true,'charcType'=>4]]];
 if(str_contains($url,'/v2/category/123/parameters'))return ['result'=>['categoryId'=>123,'parameters'=>[['id'=>21,'type'=>'ENUM','name'=>'Область применения','required'=>true,'values'=>[['id'=>71,'value'=>'Кузов'],['id'=>72,'value'=>'Двигатель']]]]]];
 throw new LogicException('Unexpected request');
};
return $config;
""".replace('__CAT__',str(category)))
errors=[]
checks=0
path='/admin/commerce/cards?sku=LAP-10488'

def send(locator):
    with page.expect_navigation(wait_until='domcontentloaded'):
        locator.click()
    page.wait_for_load_state('load')

def audit():
    global checks
    alert=page.locator('.cm-warning[role=alert]')
    assert not alert.count(),alert.first.inner_text()
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
    assert not errors,errors
    checks+=1

with sync_playwright() as pw:
    browser=pw.chromium.launch(args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1440,'height':980})
    page.set_default_timeout(10000)
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith((url+'/','data:','blob:')) else route.abort())
    page.on('pageerror',lambda err:errors.append(str(err)[:135]))
    page.goto(url+'/admin/login')
    page.locator('[name=login]').first.fill('test-ops')
    page.locator('[name=password]').first.fill(pwd)
    send(page.locator('form:has([name=login]) button[type=submit]').first)
    page.goto(url+path)
    skip=page.get_by_text('Пропустить',exact=True).first
    if skip.is_visible():skip.click()
    for market in ('wb','ym','ozon'):
        where=page.locator('#placement')
        where.locator('select[name=destination]').select_option(market+'.0')
        send(where.get_by_text('Открыть условия магазина',exact=True))
        audit()
        send(where.get_by_text('Загрузить требования',exact=True))
        audit()
        form=page.locator('.cm-placement')
        for key,value in [('title','Название для '+market),('price','1010,49'),('length','120'),('height','45'),('width','65'),('weight','385'),('barcode','4600000000000')]:
            form.locator('[name="'+key+'"]').fill(value)
        if market=='wb':
            field=form.locator('#param-20 input')
            field.fill('5 см')
            send(form.get_by_text('Проверить карточку',exact=True).last)
            assert 'Диаметр' in where.locator('[data-placement-warning]').inner_text()
            assert field.input_value()=='5 см'
            field.fill('5')
        if market=='ym':
            form.locator('#param-21 select').select_option(label='Кузов')
        if market=='ozon':
            form.locator('[name=vat]').select_option('0')
            form.locator('summary').filter(has_text='Дополнительные характеристики').click()
            search=form.locator('.cm-param-filter input')
            search.fill('№15')
            assert form.locator('.cm-param:visible').count()==3
            form.locator('#param-15 input').fill('Замена')
            for key in ['85','77']:
                group=form.locator('#param-'+key)
                group.locator('input,textarea').first.fill('Зав')
                send(group.locator('[name=search_option]'))
                audit()
                group.locator('[data-add-param]').last.click()
                if key=='77':
                    group.locator('[data-add-param]').first.click()
                    assert group.locator('textarea').input_value().count('\n')==1
            assert form.locator('#param-15 input').input_value()=='Замена'
        send(form.get_by_text('Сохранить черновик',exact=True))
        audit()
        assert form.locator('[name=revision]').input_value()=='1'
        assert form.locator('[name=title]').input_value()=='Название для '+market
        send(form.get_by_text('Проверить карточку',exact=True).last)
        audit()
        preview=page.locator('#listing-preview')
        assert preview.is_visible() and not preview.locator('form').count()
        assert 'Название для '+market in preview.inner_text()
        assert 'Проверка размещения' in preview.locator('.cm-list-body').text_content()
        for width in (320,390,768,1440):
            page.set_viewport_size({'width':width,'height':980})
            audit()
            if market=='ozon' and width in (390,1440):
                where.screenshot(path=scr/f'listing-{width}.png')
        page.goto(url+path)
    # An owner can abandon an approved but unsent version, without contacting the seller.
    subprocess.run(php+['-r',"""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(getcwd()),'avtom_test_'))exit(2);
$product=cm_product('LAP-10488');
$cfg=&$GLOBALS['CFG']['commerce']['channels']['ozon.0'];
$cfg['publish']=true;
$cfg['categories'][cm_item($product)['category_id']]['defaults']=['attributes'=>[]];
$input=['price'=>'1010.49','package'=>['length'=>120,'height'=>45,'width'=>65,'weight'=>385],
    'fields'=>[],'vat'=>'0','barcode'=>'4600000000000'];
$market='ozon'; $shop=0;
$scope=cm_placement_scope($market,$shop);
$digest=cm_publication_digest($product,$market,$input,cm_publication($product,$market,$shop,$input));
cm_placement_enqueue(compact('product','market','shop','input','scope','digest'),'Владелец');
"""],cwd=here,check=True)
    page.goto(url+'/admin/commerce/cards?placements=1')
    audit()
    page.locator('summary').filter(has_text='Отменить задание').first.click()
    cancel=page.locator('form:has([value=placement_review])').first
    cancel.locator('[name=checked]').check()
    for width in (320,390,768,1440):
        page.set_viewport_size({'width':width,'height':980})
        audit()
        if width in (390,1440):cancel.locator('xpath=ancestor::section[1]').screenshot(path=scr/f'placements-{width}.png')
    send(cancel.locator('button'))
    audit()
    assert 'Передача отменена' in page.locator('body').inner_text()
    assert not page.locator('form:has([value=placement_review])').count()
    browser.close()
print('PASS',checks,'placement checks, three channels, separate non-live drafts and human validation',flush=True)
