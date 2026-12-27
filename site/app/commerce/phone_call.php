<?php
if(!defined('AVTOM'))exit;

// The voice route is off by default. An enabled SMS adapter is not permission to call.
function cm_phone_call_enabled():bool {
    $base=cm_cfg('phone',[]);$call=$base['call']??[];
    if(!cm_phone_base()||!is_array($call))return false;
    foreach(['enabled','contract_checked','route_checked','privacy_checked'] as $flag)
        if(($call[$flag]??false)!==true)return false;
    foreach(['operator','jurisdiction'] as $key)
        if(!is_string($call[$key]??null)||trim($call[$key])===''||mb_strlen($call[$key])>140||
            !mb_check_encoding($call[$key],'UTF-8')||preg_match('/[<>\x00-\x1f\x7f]/',$call[$key]))return false;
    return is_int($call['daily_limit']??null)&&$call['daily_limit']>0&&$call['daily_limit']<=$base['daily_limit']
        &&is_string($call['key']??null)&&preg_match('/^[a-zA-Z0-9_-]{8,160}$/D',$call['key'])
        &&is_string($call['secret']??null)&&strlen(trim($call['secret']))>=8
        &&is_string($call['from']??null)&&preg_match('/^[1-9][0-9]{7,14}$/D',$call['from'])
        &&is_string($call['policy_version']??null)&&preg_match('/^[a-zA-Z0-9._-]{1,48}$/D',$call['policy_version']);
}
function cm_phone_available():bool {
    return cm_phone_enabled()||cm_phone_call_enabled();
}
function cm_phone_call_scope():string {
    cm_require(cm_phone_call_enabled(),CM_PHONE_UNAVAILABLE);
    $cfg=cm_cfg('phone')['call'];
    return cm_phone_hash('call-consent',cm_json(['call_code/v1',$cfg['operator'],$cfg['jurisdiction'],$cfg['policy_version'],
        $cfg['from'],$cfg['key']]));
}
function cm_phone_method_enabled(string $method,string $scope):bool {
    return match($method){
        'sms'=>cm_phone_enabled(),
        'call'=>cm_phone_call_enabled()&&hash_equals(cm_phone_call_scope(),$scope),
        default=>false,
    };
}
function cm_phone_call_fields():string {
    if(!cm_phone_call_enabled())return '';
    $c=cm_cfg('phone')['call'];$sms=cm_phone_enabled();
    $title=$sms?'Звонок вместо SMS':'Получить код звонком';
    $note=$sms?'Без отметки отправим SMS. ':'';
    $notice='Для звонка номер и одноразовый код получит '.trim($c['operator']).' через Zadarma. Место обработки — '.
        trim($c['jurisdiction']).'. Возможна передача данных за границу. Для входа без звонка можно использовать почту.';
    return '<fieldset class="cm-sheet cm-call-choice"><legend><strong>'.h($title).'</strong></legend><small>'.h($note.$notice).
        '</small><small><a href="/legal/consent" target="_blank" rel="noopener">Условия обработки данных</a> · '.h($c['policy_version']).'</small>'.
        cm_hidden('call_scope',cm_phone_call_scope()).
        cm_check('voice','Прошу позвонить один раз и согласен на передачу номера и кода для этого звонка',false,!$sms).'</fieldset>';
}
function cm_phone_call_send(string $phone,string $code,string $scope):void {
    cm_require(cm_phone_method_enabled('call',$scope)&&preg_match('/^\+79[0-9]{9}$/D',$phone)
        &&preg_match('/^[1-9][0-9]{5}$/D',$code),CM_PHONE_UNAVAILABLE);
    $c=cm_cfg('phone')['call'];
    // POST form and signature follow Zadarma OpenAPI and its PHP client. No
    // credentials, phone number or one-time code are placed in the request URI.
    $path='/v1/verify';
    $body=['channel'=>'call_code','code'=>(int)$code,'format'=>'json','from'=>$c['from'],'language'=>'ru','to'=>substr($phone,1)];
    ksort($body);
    $encoded=http_build_query($body,'','&',PHP_QUERY_RFC1738);
    $signature=base64_encode(hash_hmac('sha1',$path.$encoded.md5($encoded),$c['secret']));
    try{
        $result=cm_http('POST','https://api.zadarma.com'.$path,['Authorization: '.$c['key'].':'.$signature],$body,false,true);
        $id=$result['request_id']??null;
        if(($result['status']??'')==='success'&&is_string($id)&&trim($id)!==''&&strlen($id)<=512)return;
    }catch(Throwable){}
    // A provider may echo personal data. Drop its response including the request ID.
    throw new DomainException('Оператор не подтвердил звонок. Сверьте результат в кабинете провайдера.');
}
