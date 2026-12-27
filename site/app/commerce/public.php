<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/core.php';
require_once __DIR__.'/forms.php';
if($seg===['shipping-notification']){
    header('Cache-Control: no-store');
    if($method!=='POST'){http_response_code(405);exit;}
    if(rate_hit('cmship'.ip_hash(),120,60)){
        $event=json_decode(file_get_contents('php://input',false,null,0,32768),true,12);
        cm_shipping_hint($_GET,is_array($event)?$event:[]);
    }
    http_response_code(200);exit;
}
if($seg===['payment-notification']){
    // The callback is a hint only. The merchant account is queried directly.
    header('Cache-Control: no-store');
    if($method!=='POST'){http_response_code(405);exit;}
    if(!rate_hit('cmhook'.ip_hash(),100,60)){http_response_code(429);exit;}
    $event=json_decode(file_get_contents('php://input',false,null,0,65536),true,20);
    if(is_array($event))cm_payment_hint($event);
    http_response_code(200);exit;
}
if($seg===['account','unsubscribe'])cm_marketing_unsubscribe_page($method);
if(!shop_checkout_open())redirect('/cart');
unset($_GET['preview']);
site_headers();header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex,nofollow');
cm_session();
$tabs=['orders'=>'Заказы','requests'=>'Поставки','garage'=>'Гараж','returns'=>'Возвраты','balance'=>'Баланс','profile'=>'Профиль'];
$section=$seg[0]==='checkout'?'checkout':($seg[1]??'orders');
if(!isset($tabs[$section])&&!in_array($section,['checkout','request','register','login','forgot','verify','reset'],true))not_found();
$cid=(int)($_SESSION['client']??0);
$client=$cid?q_one('SELECT * FROM cm_customer WHERE id=? AND generation=?',[$cid,$_SESSION['generation']??0]):null;
if(!$client){
    $cid=0;
    unset($_SESSION['client'],$_SESSION['generation']);
}
$note=$_SESSION['cm_note']??'';unset($_SESSION['cm_note']);
$clear=[];
if($method==='GET'&&$section==='orders'){
    $clear=$_SESSION['completed']??[];
    unset($_SESSION['completed']);
}
$error='';$quote=null;
$buy=isset($_GET['buy'])?(int)$_GET['buy']:null;
$selection=$section==='checkout'?($_GET['items']??''):'';
if(!is_string($selection)||($selection!==''&&!preg_match('/^[1-9]\d{0,9}(?:,[1-9]\d{0,9}){0,99}$/D',$selection)))not_found();
$checkoutPath='/checkout'.($buy!==null?'?buy='.$buy:($selection!==''?'?items='.$selection:''));
$repeat=$section==='checkout'&&isset($_GET['repeat'])?$_GET['repeat']:null;
if($repeat!==null){
    if($buy!==null||$selection!==''||!is_string($repeat)||!preg_match('/^[1-9]\d{0,9}$/D',$repeat)||(int)$repeat>2147483647)not_found();
    $repeat=(int)$repeat;$checkoutPath='/checkout?repeat='.$repeat;
}
$supply=$section==='checkout'?($_GET['supply']??null):null;
if($supply!==null){
    if($buy===null||!is_string($supply)||!preg_match('/^[1-9]\d{0,9}\.[1-9]\d{0,9}$/D',$supply))not_found();
    $checkoutPath.='&supply='.$supply;
}
$saved=$_SESSION['checkout']??[];
$values=($saved['path']??null)===$checkoutPath?$saved['input']:[];
if($method==='POST'&&($_POST['task']??'')==='quote')$values=array_filter($_POST,'is_string');
$payUrl=null;$in=$_POST;$id=(int)($in['id']??0);
function cm_back(string $path,string $note=''):never {$_SESSION['cm_note']=$note;redirect($path,303);}
if(!$client&&!in_array($section,['register','login','forgot','verify','reset'],true)){
    $_SESSION['destination']=match($section){
        'checkout'=>$checkoutPath,
        'orders'=>'/account/orders'.(is_string($_GET['check']??null)&&preg_match('/^[1-9]\d{0,9}$/D',$_GET['check'])
            ?'?check='.$_GET['check']:(is_string($_GET['id']??null)&&preg_match('/^[1-9]\d{0,9}$/D',$_GET['id'])?'?id='.$_GET['id']:'')),
        'returns'=>'/account/returns'.(is_string($_GET['sale']??null)&&preg_match('/^[1-9]\d{0,9}$/D',$_GET['sale'])?'?sale='.$_GET['sale']:''),
        'garage'=>'/account/garage'.(($ref=cm_garage_reference($_GET))?'?'.http_build_query($ref).'#edit-car':''),
        'request'=>'/account/request?offer='.(int)($_GET['offer']??0),
        'requests'=>'/account/requests'.(isset($_GET['id'])?'?id='.(int)$_GET['id']:''),
        default=>'/account/'.$section
    };
    redirect('/account/login');
}
if($client&&in_array($section,['register','login','forgot'],true))redirect('/account/orders');
try{
    if($method==='GET'&&$section==='garage'&&$client&&isset($_GET['parts']))
        redirect(cm_garage_destination($cid,cm_int($_GET['parts'],1,2147483647)));
    if($method==='GET'&&$section==='balance'&&$client&&isset($_GET['download']))cm_wallet_csv($cid,$_GET);
    if($method==='POST'){
        cm_require(csrf_ok(),'Страница устарела. Обновите её и попробуйте ещё раз.');
        $task=$in['task']??'';
        if(in_array($task,['register','login','forgot','verify','reset','resend'],true)){
            cm_require(rate_hit('cm-auth:'.ip_hash(),24,900),'Много попыток. Повторите через 15 минут.');
            if(in_array($task,['register','forgot','resend'],true))cm_require(rate_hit('cm-mail:'.ip_hash(),6,3600),'Слишком много писем. Проверьте почту и папку «Спам».');
        }
        if(in_array($task,['phone_request','phone_confirm','phone_cancel','phone_remove','phone_notices'],true)){
            $bind=$section==='profile'&&$client&&!empty($client['verified']);
            cm_require($bind||($section==='login'&&!$client),'Откройте настройки входа в профиле.');
            $purpose=$bind?'bind':'login';
            $path=$bind?'/account/profile#sms':'/account/login?phone=1';
            $pass=is_string($in['password']??null)?$in['password']:'';
            if($task==='phone_request'){
                $voice=$in['voice']??'';
                cm_require(in_array($voice,['','1'],true),'Выберите способ получения кода.');
                cm_phone_request(is_string($in['mobile']??null)?$in['mobile']:'',$purpose,$pass,($in['agree']??'')==='1',
                    $voice==='1',is_string($in['call_scope']??null)?$in['call_scope']:'');
                cm_back($path);
            }
            if($task==='phone_cancel'||$task==='phone_confirm'){
                cm_require((cm_phone_pending($purpose)['id']??null)===($in['challenge']??''),CM_PHONE_WRONG);
                if($task==='phone_cancel'){
                    cm_phone_cancel();
                    cm_back($path);
                }
                $r=cm_phone_verify($purpose,is_string($in['code']??null)?$in['code']:'');
                if(!$bind){
                    $dest=$_SESSION['destination']??'/account/orders';
                    session_regenerate_id(true);
                    $_SESSION=['client'=>$r['id'],'generation'=>$r['generation'],'csrf'=>cm_id(),'seen'=>time()];
                    cm_back($dest);
                }
                $generation=$r['generation'];
                $message='Вход по коду на телефон подключён. В других браузерах нужно войти заново.';
            }elseif($task==='phone_remove'&&$bind){
                cm_require(($in['remove']??'')==='1','Подтвердите отключение входа по коду на телефон.');
                $generation=cm_phone_remove($pass);
                $message='Вход по коду на телефон и уведомления отключены. В других браузерах нужно войти заново.';
            }else{
                cm_require($bind,'Войдите в кабинет.');
                cm_phone_opt(($in['notices']??'')==='1');
                cm_back('/account/profile','Настройки SMS о заказах сохранены.');
            }
            session_regenerate_id(true);
            unset($_SESSION['phone_pending']);
            $_SESSION['generation']=$generation;
            $_SESSION['csrf']=cm_id();
            cm_back('/account/profile',$message);
        }
        switch($task){
            case 'register':
                cm_require(!$client&&!empty($in['terms']),'Подтвердите согласие на обработку данных.');
                cm_register($in['name'],$in['email'],$in['password'],($in['consent']??null)==='1');
                cm_back('/account/login','Если адрес новый, мы направим письмо для подтверждения. Если вы уже зарегистрированы, войдите или восстановите пароль.');
            case 'login':
                $r=cm_auth($in['email'],$in['password']);
                $dest=$_SESSION['destination']??'/account/orders';
                session_regenerate_id(true);
                $_SESSION=['client'=>$r['id'],'generation'=>$r['generation'],'csrf'=>cm_id(),'seen'=>time()];
                cm_back($dest);
            case 'logout':
                $_SESSION=[];session_regenerate_id(true);cm_back('/account/login');
            case 'forgot':
                $c=q_val('SELECT id FROM cm_customer WHERE email=?',[cm_email($in['email'])]);
                if($c)cm_mail_token($c,'reset');
                cm_back('/account/login','Если такая почта зарегистрирована, на неё придёт ссылка для смены пароля.');
            case 'verify':case 'reset':
                cm_confirm((string)$in['token'],$task,$in['password']);
                cm_back($client&&$task==='verify'?'/account/orders':'/account/login',$task==='verify'?'Почта подтверждена.':'Пароль изменён.');
        }
        cm_require($client,'Войдите в кабинет.');
        if($task==='resend'&&!$client['verified']){
            cm_mail_token($cid,'verify');cm_back('/account/profile','Проверьте почту и папку «Спам». Новое письмо можно запросить через минуту.');
        }
        if($task==='consent'){
            cm_marketing_consent($cid,($in['consent']??null)==='1');
            cm_back('/account/profile','Настройки сохранены.');
        }
        cm_require($client['verified'],'Подтвердите почту. Новое письмо можно запросить в профиле.');
        switch($task){
            case 'profile':
                $phone=trim($in['phone']??'');
                $address=trim($in['address']??'');
                q_upd('cm_customer',['name'=>cm_recipient($in['name']??''),'phone'=>$phone===''?'':cm_phone($phone),
                    'address'=>$address===''?'':cm_address($address)],$cid);
                unset($_SESSION['checkout']);
                cm_back('/account/profile','Данные для новых заказов сохранены.');
            case 'car':
            case 'chooseCar':
            case 'removeCar':
                cm_back('/account/garage',cm_garage_action($cid,$task,$in));
            case 'return':
                $claim=cm_return($cid,cm_int($in['line']??'',1,2147483647),cm_int($in['qty']??'',1,99),
                    cm_text($in['reason']??'',1200),cm_text($in['token']??'',32));
                cm_back('/account/returns#claim-'.$claim,'Заявка №'.$claim.' зарегистрирована.');
            case 'cancel':
                cm_tx(function()use($id,$cid){
                    $o=cm_order($id,$cid);
                    cm_require($o['state']==='new'&&$o['payment']==='pending'&&!q_val("SELECT id FROM cm_payment WHERE sale=? AND state IN ('pending','opening')",[$id]),'Для отмены свяжитесь с менеджером.');
                    cm_state($id,'cancelled','Покупатель №'.$cid);
                });
                cm_back('/account/orders','Заказ отменён.');
            case 'request':
                cm_require(rate_hit('cm-supply:'.$cid,12,3600),'Слишком много заявок. Проверьте список заказов.');
                cm_back('/account/requests?id='.cm_supply_create($cid,$in),'Запрос принят. Следите за ответом в кабинете.');
            case 'supply_decline':
            case 'supply_refresh':
                cm_back('/account/requests?id='.$id,cm_supply_customer($cid,$in));
            case 'pay':
                $sale=cm_int($in['id']??0,1,2147483647);
                cm_order($sale,$cid);
                if(!rate_hit('cm-payment:'.$cid,12,60))cm_back('/account/orders?id='.$sale,'Много обращений к банку. Повторите через минуту.');
                try{$payUrl=cm_pay_open($sale,$cid);}
                catch(Throwable $e){cm_back('/account/orders?id='.$sale,cm_buyer_payment_problem($sale,$cid,$e));}
                $_GET=['id'=>$sale];$section='orders';break;
            case 'check':
                cm_back(...cm_buyer_payment_check($cid,$in['id']??null));
            case 'quote':
                $section='checkout';
                if(isset($in['find_points'])){
                    cm_require(rate_hit('cm-points:'.$cid,30,60),'Слишком много запросов ПВЗ. Повторите поиск через минуту.');
                    cm_points_search($cid,cm_text($in['delivery']??'',64),cm_text($in['point_query']??'',100,true));
                    unset($values['point_choice']);
                    break;
                }
                if(!empty($in['point_choice']))cm_require(rate_hit('cm-point-rate:'.$cid,12,60),'Слишком много проверок тарифа. Повторите через минуту.');
                if($repeat!==null)$in['items']=cm_repeat_items($cid,$repeat,$in);
                else{
                    cm_require($buy!==null||(is_string($in['cart']??null)&&strlen($in['cart'])<=16384),'Проверьте состав корзины.');
                    $in['items']=$buy===null?json_decode($in['cart'],true,8):[['id'=>$buy,'qty'=>cm_int($in['qty']??1,1,99)]];
                }
                $in['recipient']=$in['recipient']??'';
                $in['phone']=$in['phone']??'';
                unset($in['supply']);
                if($supply!==null)$in['supply']=$supply;
                $quote=cm_quote($cid,$in);
                $in['items']=array_map(static fn($line)=>['id'=>$line['product'],'qty'=>$line['qty']],$quote['lines']);
                if($buy===null&&$selection!==''){
                    $chosen=explode(',',$selection);
                    cm_require(count($chosen)===count($in['items'])&&!array_diff(array_column($in['items'],'id'),$chosen),
                        'Корзина изменилась. Выберите товары ещё раз.');
                }
                $nonce=cm_id();
                $_SESSION['checkout']=['nonce'=>$nonce,'path'=>$checkoutPath,'direct'=>$buy!==null||$repeat!==null,'input'=>array_intersect_key($in,array_flip(['items','supply','qty','recipient','phone','delivery','method','address','shipping_postcode','coupon','bonus','point_query','point_choice','ozon_check'])),'check'=>hash('sha256',cm_json($quote))];
                break;
            case 'buy':
                cm_require(cm_conn_tick($in,'agreement'),'Подтвердите условия покупки.');
                if($sale=cm_checkout_existing($cid,$in['nonce']??null))
                    cm_back('/account/orders?id='.$sale,'Заказ №'.$sale.' уже оформлен.');
                $draft=$_SESSION['checkout']??[];
                cm_require(($draft['path']??null)===$checkoutPath&&!empty($draft['input']['phone'])&&hash_equals($draft['nonce']??'',$in['nonce']),'Проверьте заказ и подтвердите условия покупки.');
                if(!empty($draft['input']['point_choice']))cm_require(rate_hit('cm-point-rate:'.$cid,12,60),'Повторите проверку тарифа через минуту.');
                $sale=cm_checkout($cid,$draft['input'],$draft['nonce'],$draft['check']);
                if(empty($draft['direct']))$_SESSION['completed']=$draft['input']['items'];
                unset($_SESSION['checkout']);
                cm_back('/account/orders?id='.$sale,'Заказ №'.$sale.' оформлен.');
            default:throw new DomainException('Проверьте действие.');
        }
    }
    if($method==='GET'&&$section==='orders'&&array_key_exists('check',$_GET)&&$client)
        cm_back(...cm_buyer_payment_check($cid,$_GET['check']));
}catch(Throwable $e){$quote=null;$error=cm_safe($e);}
page('account',compact('section','repeat','checkoutPath','supply','values','buy','selection','client','cid','tabs','note','error','clear','quote','payUrl'));
