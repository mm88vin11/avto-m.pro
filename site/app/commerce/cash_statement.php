<?php
if(!defined('AVTOM'))exit;

const CM_CF_SHEET=['Запись','Версия','Движение','Плановая дата','Назначение','По плану','Дата по выписке','По выписке','Номер операции','Причина расхождения'];
function cm_cf_sheet_row(array $row):array {
    $values=[(string)$row['id'],'v'.$row['revision'],$row['direction']==='in'?'Приход':'Расход',
        date('Y-m-d',$row['due']),$row['title'],str_replace('.',',',cm_decimal($row['amount']))];
    return array_map('cm_fin_csv_cell',$values);
}
function cm_cf_sheet(array $p):never {
    cm_require(is_owner(),'Сверка доступна владельцу.');
    $page=cm_cf_register($p);
    cm_require($page['rows']&&in_array($page['state'],['expected','late'],true),'Выберите страницу ожидаемых или просроченных платежей.');
    private_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avtom-expected-'.date('Y-m-d').'-'.$page['page'].'.csv"');
    $f=fopen('php://output','wb');
    fwrite($f,"\xEF\xBB\xBF");
    fputcsv($f,CM_CF_SHEET,';','"','');
    foreach($page['rows'] as $row)fputcsv($f,array_merge(cm_cf_sheet_row($row),['','','','']),';','"','');
    fclose($f);exit;
}
function cm_cf_parse($file,int $now):array {
    cm_require(is_owner(),'Сверка доступна владельцу.');
    $cols=fgetcsv($file,8192,';','"','');
    cm_require(is_array($cols),'Пустой файл. Скачайте шаблон ещё раз.');
    $cols[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$cols[0]);
    cm_require($cols===CM_CF_SHEET,'Используйте шаблон из календаря. Сохраните его в CSV с точкой с запятой и кодировкой UTF-8.');
    $line=1;$input=$skip=$refs=$ids=[];
    while(($parts=fgetcsv($file,8192,';','"',''))!==false){
        ++$line;
        cm_require($line<=201,'Проверьте до 200 строк за раз.');
        if($parts===[null])continue;
        if(count($parts)!==count(CM_CF_SHEET)||!mb_check_encoding($parts,'UTF-8')){
            $skip[$line]='Проверьте число столбцов и формат UTF-8.';continue;
        }
        if(!count(array_filter(array_slice($parts,6),static fn($v)=>trim((string)$v)!=='')))continue;
        try{
            $id=cm_int($parts[0],1,2147483647);
            $r=q_one('SELECT * FROM cm_cash_plan WHERE id=?',[$id]);
            cm_require($r&&$r['state']==='expected','План не найден или платёж уже отмечен.');
            cm_require(cm_cf_sheet_row($r)===array_slice($parts,0,6),'План или первые шесть столбцов изменились. Скачайте свежий шаблон.');
            cm_require(!cm_cf_alert($r),'Исходный документ изменился. Сверьте платёж отдельно.');
            $paid=cm_fin_date($parts[6]);
            $actual=cm_cents($parts[7],CM_CF_MAX);
            $document=cm_text($parts[8],80);
            $note=cm_text($parts[9],240,true);
            cm_require($paid<=cm_cf_day($now,0)&&$actual>0,'Проверьте дату по выписке и положительную сумму.');
            cm_require($actual===$r['amount']||$note!=='','Поясните разницу между фактической и ожидаемой суммой.');
            cm_require(!q_val("SELECT 1 FROM cm_cash_plan WHERE state='confirmed' AND paid=? AND document=? AND direction=?",[$paid,$document,$r['direction']]),
                'Такая операция уже подтверждена. Для разных строк выписки уточните номер строки.');
            $key=cm_json([$r['direction'],$paid,$document]);
            $refs[$key][]=$line;$ids[$id][]=$line;
            $input[$line]=['task'=>'cf_post','id'=>$id,'rev'=>$r['revision'],'title'=>$r['title'],'amount'=>$r['amount'],
                'paid'=>$parts[6],'actual'=>cm_decimal($actual),'sign'=>$r['direction'],'confirm'=>1,'document'=>$document,'note'=>$note];
        }catch(DomainException $e){$skip[$line]=cm_safe($e);}
    }
    foreach([$ids,$refs] as $groups)foreach($groups as $g)if(count($g)>1)foreach($g as $ln){
        unset($input[$ln]);$skip[$ln]='Повтор плана или операции. Оставьте одну строку и проверьте файл повторно.';
    }
    cm_require(feof($file)&&($input||$skip),'Заполните дату, сумму и номер операции в конце хотя бы одной строки.');
    ksort($skip);
    $key=cm_id();
    unset($_SESSION['cm_cf_preview']);
    if($input)$_SESSION['cm_cf_preview']=['key'=>$key,'until'=>$now+900,'lines'=>$input];
    return ['statement'=>compact('key','input','skip')];
}
function cm_cf_upload(int $now):array {
    $doc=$_FILES['sheet']??null;
    cm_require($doc&&($doc['error']??1)===UPLOAD_ERR_OK&&is_string($doc['tmp_name'])&&is_uploaded_file($doc['tmp_name'])&&$doc['size']<=524288,
        'Прикрепите заполненный CSV до 512 КБ.');
    $file=fopen($doc['tmp_name'],'rb');
    try{return cm_cf_parse($file,$now);}finally{fclose($file);}
}
function cm_cf_apply(array $v,string $actor,int $now):array {
    $preview=$_SESSION['cm_cf_preview']??[];
    cm_require(!empty($v['confirm'])&&$preview&&$preview['until']>$now&&hash_equals($preview['key'],cm_text($v['key']??'',32)),
        'Загрузите таблицу ещё раз и подтвердите выбранные строки. Проверка действует 15 минут.');
    $lines=$v['lines']??[];
    cm_require(is_array($lines)&&$lines&&!array_diff_key($lines,$preview['lines']),'Отметьте строки из последней проверки.');
    $saved=0;$errors=[];
    foreach($lines as $ln=>$enabled){
        cm_require((string)$enabled==='1','Проверьте выбранные строки.');
        try{cm_cf_transition($preview['lines'][$ln],$actor,$now);$saved++;}
        catch(DomainException $e){$errors[$ln]=cm_safe($e);}
    }
    unset($_SESSION['cm_cf_preview']);
    if($errors)return ['statement'=>['input'=>[],'skip'=>$errors,'saved'=>$saved]];
    return ['text'=>"Сверено платежей по выписке · $saved. Банковских операций не было."];
}
