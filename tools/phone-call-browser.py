"""Isolated buyer call flow. PHP networking and delivery are disabled by the commerce runner."""
from playwright.sync_api import sync_playwright
import secrets
import sqlite3
import subprocess

if not globals().get('isolated') or not here.name.startswith('avtom_test_') or not url.startswith('http://127.0.0.1:'):
    raise SystemExit(2)
scr.mkdir(parents=True,exist_ok=True)
original=(here/'site/app/config.php').read_text()
db=sqlite3.connect(here/'data/avtom.sqlite')
email='voice'+secrets.token_hex(4)+'@example.invalid'
number='+79000000016'
password=secrets.token_hex(10)
errors=[]
config="""<?php return ['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>'"""+url+"""','dev'=>true,'commerce'=>[
'test'=>true,'network_lock'=>true,'network'=>false,'mail'=>false,
'phone'=>['enabled'=>true,'daily_limit'=>20,'login'=>'buyer@example.invalid','key'=>'mock','sign'=>'AVTO-M',
    'call'=>['enabled'=>true,'daily_limit'=>10,'contract_checked'=>true,'privacy_checked'=>true,'route_checked'=>true,
        'operator'=>'Демо-оператор','jurisdiction'=>'Тестовая страна','policy_version'=>'test-browser-1',
        'key'=>'test-key','secret'=>'test-secret','from'=>'79000000015']],
'http'=>static function(){throw new LogicException('Delivery only via the offline fixture');}]];"""
bootstrap="""require 'site/app/lib/bootstrap.php';require_once APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||function_exists('curl_init')||function_exists('stream_socket_client'))exit(2);
"""

def fixture(program,stdin=''):
    return subprocess.check_output(php+['-r',bootstrap+program],cwd=here,input=stdin,text=True)

def dispatch():
    # The one-time mock code is used in this process only, never printed to the test log.
    code=fixture("""
    $otp='';
    $GLOBALS['CFG']['commerce']['http']=static function($method,$url,$headers,$body,$binary,$form)use(&$otp){
        if($url!=='https://api.zadarma.com/v1/verify'||!$form||$method!=='POST'||$body['channel']!=='call_code')exit(4);
        $otp=(string)$body['code'];
        return ['status'=>'success','request_id'=>'test-only'];
    };
    $job=q_one("SELECT j.* FROM cm_job j JOIN cm_notice n ON n.uniq=j.uniq
       WHERE j.kind='phone_code' AND j.state='pending' AND n.channel='call' AND n.terms='test-browser-1' AND n.state='queued'
       ORDER BY j.id DESC LIMIT 1");
    if(!$job||!cm_job($job)||cm_job($job)||!$otp)exit(3);
    q("UPDATE cm_job SET state='done',updated=? WHERE id=?",[time(),$job['id']]);
    echo $otp;""")
    assert len(code)==6 and code.isdigit()
    page.locator('[name=code]').fill(code)
    send('phone_confirm')

def send(task):
    form=page.locator('form:has(input[name=task][value="'+task+'"])').first
    with page.expect_navigation(wait_until='domcontentloaded'):
        form.locator('button[type=submit]').last.click(force=True)
    assert not page.locator('.cm-warning[role=alert]').count()

def capture(name,width):
    page.set_viewport_size({'width':width,'height':900})
    page.locator('.cm-call-choice').evaluate("(e)=>window.scrollBy({top:e.getBoundingClientRect().top-230,behavior:'instant'})")
    page.wait_for_timeout(150)
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
    page.screenshot(path=str(scr/('voice-'+name+'.png')))

try:
    (here/'site/app/config.php').write_text(config)
    fixture("""$email=trim(fgets(STDIN));$password=trim(fgets(STDIN));
        q_ins('cm_customer',['name'=>'Тест','email'=>$email,'password'=>cm_password($password),'verified'=>1,'created'=>time()]);
        q("DELETE FROM rate WHERE k LIKE 'phone:%' OR k LIKE 'cm-auth:%'");""",email+'\n'+password+'\n')
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=['--no-sandbox'])
        page=browser.new_page(locale='ru-RU',viewport={'width':1360,'height':940})
        page.set_default_timeout(12000)
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((url+'/','data:','blob:')) else r.abort())
        page.on('pageerror',lambda exc:errors.append(type(exc).__name__))
        page.goto(url+'/account/login')
        page.locator('.cm-auth [name=email]').fill(email)
        page.locator('.cm-auth [name=password]').fill(password)
        send('login')
        page.goto(url+'/account/profile')
        page.get_by_text('Привязать номер',exact=True).click()
        phone=page.locator('#sms')
        assert 'Демо-оператор' in phone.inner_text() and 'Тестовая страна' in phone.inner_text()
        assert not phone.locator('[name=voice]').is_checked()
        capture('profile',1360)
        phone.locator('[name=mobile]').fill(number)
        phone.locator('[name=password]').first.fill(password)
        phone.locator('[name=agree]').check()
        phone.locator('[name=voice]').check()
        send('phone_request')
        assert 'Код из звонка' in phone.inner_text() and number not in page.content()
        dispatch()
        assert '•••• 0016' in phone.inner_text() and number not in page.content()
        send('logout')
        fixture("""q("DELETE FROM rate WHERE k LIKE 'phone:%'");""")
        page.goto(url+'/account/login?phone=1')
        capture('login-mobile',360)
        assert not page.locator('[name=voice]').is_checked()
        page.locator('[name=mobile]').fill(number)
        page.locator('[name=voice]').check()
        send('phone_request')
        assert 'Код из звонка' in page.locator('.cm-auth').inner_text()
        dispatch()
        assert page.url.endswith('/account/orders')
        assert db.execute("SELECT COUNT(*) FROM cm_notice WHERE channel='call' AND terms='test-browser-1' AND state='accepted'").fetchone()[0]==2
        assert not db.execute("SELECT 1 FROM cm_job WHERE kind='phone_code' AND payload LIKE ?",('%'+number[1:]+'%',)).fetchone()
        assert not errors,errors
        browser.close()
    print('PASS optional voice OTP, explicit opt-in, protected phone binding and login',flush=True)
finally:
    db.close()
    (here/'site/app/config.php').write_text(original)
