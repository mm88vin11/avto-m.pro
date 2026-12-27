"""Optional isolated browser audit. The only channel settings are disposable and publishing remains off."""
import sqlite3
import subprocess
import zipfile
from playwright.sync_api import sync_playwright

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
conf=here/'site/app/config.php'
original=conf.read_text()
fixture=subprocess.check_output(php+['-r',"""require 'site/app/lib/bootstrap.php';require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(getcwd()),'avtom_test_')||function_exists('curl_init'))exit(2);
$p=cm_item(cm_product('LAP-10488'));
q('UPDATE products SET description=? WHERE id=?',['Текст для проверки набора.',$p['id']]);
setting_save('mp_api',['wb_token'=>'test','ymarket_token'=>'test','ymarket_business_id'=>678,'ozon_client_id'=>'1','ozon_api_key'=>'test']);
q("DELETE FROM cm_listing WHERE product=?",[$p['id']]);
q("DELETE FROM cm_category_schema");
echo $p['category_id'].' '.$p['id'];"""],cwd=here)
cat,product=map(int,fixture.split())
conf.write_text("""<?php
$config=['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'"""+url+"""','dev'=>true,
    'commerce'=>['test'=>true,'network_lock'=>true,'network'=>false]];
foreach(['wb.0','ozon.0','ym.0'] as $key)$config['commerce']['channels'][$key]=
    ['publish'=>false,'categories'=>["""+str(cat)+"""=>['category'=>123,'type'=>350,'defaults'=>['attributes'=>[],'characteristics'=>[]]]]];
return $config;""")
db=sqlite3.connect(here/'data/avtom.sqlite')
path=url+'/admin/commerce/cards?sku=LAP-10488'
old_photos=db.execute('SELECT * FROM product_photos WHERE product_id=? ORDER BY sort',(product,)).fetchall()
old_draft=db.execute("SELECT data FROM drafts WHERE entity='product' AND entity_id=?",(str(product),)).fetchone()
errors=[]

def send(button):
    with page.expect_navigation(wait_until='domcontentloaded'):
        button.click()
    page.wait_for_load_state('load')
    warning=page.locator('.cm-warning[role=alert]')
    assert not warning.count(),warning.first.inner_text()

def capture(name,section,width):
    page.set_viewport_size({'width':width,'height':950})
    page.locator(section).evaluate("(node)=>window.scrollBy({top:node.getBoundingClientRect().top-115,behavior:'instant'})")
    page.locator(section+' img:visible').evaluate_all('''async images => {
        await Promise.all(images.map(img => {
            img.loading = 'eager';
            return img.decode();
        }));
    }''')
    page.wait_for_timeout(150)
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
    page.screenshot(path=str(scr/('set-'+name+'.png')))
    assert not errors,errors

try:
    with sync_playwright() as pw:
        browser=pw.chromium.launch(args=['--no-sandbox'])
        page=browser.new_page(locale='ru-RU',viewport={'width':1440,'height':960})
        page.set_default_timeout(15000)
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
        page.on('pageerror',lambda err:errors.append(str(err)[:120]))
        page.goto(url+'/admin/login')
        page.locator('[name=login]').first.fill('test-ops')
        page.locator('[name=password]').first.fill(pwd)
        send(page.locator('form:has([name=login]) button[type=submit]').first)
        page.goto(path)
        skip=page.get_by_text('Пропустить',exact=True).first
        if skip.is_visible():skip.click()
        send(page.get_by_role('button',name='Собрать макеты',exact=True))
        pack=page.locator('#media-set')
        assert pack.locator('[name^="pick["]').count()>=5
        for idx in [0,2,4]:pack.locator('[name="pick['+str(idx)+']"]').check()
        capture('select','#media-set',1400)
        capture('select-mobile','#media-set',375)
        pack.locator('.pack-picker [name=checked]').check()
        send(pack.get_by_role('button',name='Сохранить набор',exact=True))
        assert pack.locator('.cm-media-strip img').count()==3
        with page.expect_download() as file:
            pack.get_by_text('Скачать набор в ZIP',exact=True).click()
        file.value.save_as(str(scr/'private-set.zip'))
        with zipfile.ZipFile(scr/'private-set.zip') as archive:
            assert archive.namelist()==['01-slide-01.jpg','02-slide-03.jpg','03-slide-05.jpg']
        capture('saved','#media-set',1400)
        version=db.execute('SELECT draft FROM cm_media_bundle WHERE product=?',(product,)).fetchone()[0]
        page.goto(url+'/admin/products/'+str(product)+'#photos')
        assert page.locator('[data-studio-bundle] img').count()==3
        assert page.locator('[data-studio-bundle] input').count()==0
        capture('editor','[data-studio-bundle]',1260)
        for market,album in [('ozon','mixed'),('wb','slides'),('ym','gallery')]:
            target=path+'&destination='+market+'.0'
            page.goto(target)
            form=page.locator('.cm-placement')
            assert form.locator('[name=album]').input_value()=='gallery'
            for key,value in [('price','1010,49'),('length','120'),('height','45'),('width','65'),('weight','385'),('barcode','4600000000000')]:
                form.locator('[name="'+key+'"]').fill(value)
            if market=='ozon':
                form.locator('[name=vat]').select_option('0')
                form.locator('[name=draft]').select_option(str(version))
            form.locator('[name=album]').select_option(album)
            if album!='gallery':
                form.locator('[name=slides_version]').select_option('bundle')
                assert form.locator('[name^=pick_bundle]:checked').count()==3
                form.locator('[name="pick_bundle[2]"]').uncheck()
                capture('select-'+market,'.cm-media-options',1366)
            send(form.get_by_role('button',name='Сохранить черновик',exact=True))
            page.goto(target)
            assert form.locator('[name=album]').input_value()==album
            if album!='gallery':
                assert form.locator('[name=slides_version]').input_value()=='bundle'
                assert form.locator('[name^=pick_bundle]:checked').count()==2
                assert not form.locator('[name="pick_bundle[2]"]').is_checked()
            if market=='ozon':assert form.locator('[name=draft]').input_value()==str(version)
            send(form.get_by_role('button',name='Проверить карточку',exact=True).last)
            result=page.locator('#listing-preview')
            assert result.is_visible() and not result.locator('form').count()
            assert result.locator('[src*="staged="]').count()==(2 if album!='gallery' else 0)
            if album!='gallery':
                assert 'Слайд №1' in result.inner_text() and 'Слайд №5' in result.inner_text()
            capture('preview-'+market,'#listing-preview',1300)
        assert not db.execute('SELECT 1 FROM cm_media_asset WHERE draft=? AND visible IS NOT NULL',(version,)).fetchone()
        assert db.execute('SELECT * FROM product_photos WHERE product_id=? ORDER BY sort',(product,)).fetchall()==old_photos
        assert db.execute("SELECT data FROM drafts WHERE entity='product' AND entity_id=?",(str(product),)).fetchone()==old_draft
        assert db.execute("SELECT description FROM products WHERE id=?",(product,)).fetchone()[0]=='Текст для проверки набора.'
        assert not db.execute("SELECT 1 FROM cm_job WHERE kind='publish'").fetchone()
        assert not errors,errors
        browser.close()
    print('PASS private media sets, ZIP, product editor and independent previews for three stores',flush=True)
finally:
    db.execute('PRAGMA foreign_keys=ON')
    db.execute('DELETE FROM cm_listing WHERE product=?',(product,))
    db.commit()
    db.close()
    conf.write_text(original)
