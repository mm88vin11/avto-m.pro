<?php
if(!defined('AVTOM'))exit;

const CM_DOC_COLUMNS=['Заказ','Канал','Номер на площадке','Сверка','Выручка','Закупка','Комиссия','Доставка и возвраты','Эквайринг','Налоги','Реклама','Упаковка и прочее','Документ'];

function cm_doc_template(array $orders):array {
    $lines=[CM_DOC_COLUMNS];
    foreach($orders as $o){
        if($o['state']!=='done'||$o['waiting'])continue;
        $fees=$o['actual']??$o['expected']??[];
        $row=[$o['id'],$o['channel'],$o['remote']??'','v'.$o['version'],cm_decimal($o['revenue'])];
        foreach(CM_REAL as $key=>$_)$row[]=isset($fees[$key])?cm_decimal($fees[$key]):'';
        // Blank reference makes an untouched export a no-op, including previously verified sales.
        $row[]='';
        $lines[]=$row;
    }
    cm_require(count($lines)>1,'Нет полученных заказов, доступных для сверки. Проверьте период и неосмотренные возвраты.');
    return $lines;
}
function cm_docs_preview($file,array $period):array {
    $cols=fgetcsv($file,8192,';','"','');
    cm_require(is_array($cols),'Не удалось прочитать файл.');
    $cols[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$cols[0]);
    cm_require($cols===CM_DOC_COLUMNS,'Скачайте шаблон сверки. Сохраните названия и порядок столбцов, кодировку UTF-8 и разделитель «точка с запятой».');
    $rows=array_column(cm_fin_orders($period),null,'id');$preview=[];$ln=1;
    while(($row=fgetcsv($file,8192,';','"',''))!==false){
        $ln++;
        if($row===[null])continue;
        try{
            cm_require(count($row)===count($cols)&&mb_check_encoding($row,'UTF-8'),'Проверьте количество полей и кодировку.');
            if(trim($row[12])==='')continue;
            cm_require(count($preview)<500,'Разделите сверку на файлы по 500 заказов с документом.');
            $id=cm_int($row[0],1,2147483647);$o=$rows[$id]??null;
            cm_require(!isset($preview[$id]),'Заказ повторяется.');
            cm_require($o&&$o['state']==='done'&&!$o['waiting'],'Проверьте магазин, период и возвраты.');
            cm_require($row[1]===$o['channel']&&$row[2]===cm_fin_csv_cell($o['remote']??'')&&hash_equals('v'.$o['version'],$row[3])&&cm_cents($row[4])===$o['revenue'],
                'Заказ изменился или неверно определён. Скачайте свежую таблицу.');
            $data=['id'=>$id,'version'=>$o['version'],'reference'=>cm_text($row[12],120),'checked'=>1];
            $total=0;$i=5;
            foreach(CM_REAL as $key=>$_){
                $cents=cm_cents($row[$i++]);
                $data[$key]=cm_decimal($cents);$total+=$cents;
            }
            $preview[$id]=['values'=>$data,'revenue'=>$o['revenue'],'before'=>$o['profit'],'profit'=>$o['revenue']-$total,'basis'=>$o['basis']];
        }catch(DomainException $e){throw new DomainException("Строка $ln. ".$e->getMessage());}
    }
    cm_require(feof($file)&&$preview,'Нет готовых строк. В столбце «Документ» укажите номер отчёта для каждого проверенного заказа.');
    $token=cm_id();
    $_SESSION['cm_docs']=['token'=>$token,'until'=>time()+900,'batch'=>array_column($preview,'values')];
    return ['docs'=>$preview,'key'=>$token];
}
function cm_docs_apply(array $v,string $actor):array {
    $p=$_SESSION['cm_docs']??[];
    cm_require(!empty($v['confirm'])&&($p['until']??0)>time()&&hash_equals($p['token'],$v['key']??''),'Загрузите таблицу и подтвердите суммы ещё раз.');
    cm_tx(function()use($p,$actor){
        foreach($p['batch'] as $r)cm_fin_settle($r,$actor);
    });
    unset($_SESSION['cm_docs']);
    return ['text'=>'Сверено заказов по документам — '.count($p['batch']).'.'];
}
function cm_fin_assortment(array $sales):array {
    $rows=[];
    foreach($sales as $sale){
        if($sale['state']!=='done'||!$sale['lines'])continue;
        $weight=[];$qty=[];
        foreach($sale['lines'] as $i=>$line){
            $qty[$i]=max(0,$line['qty']-$line['restock']);
            $weight[$i]=$qty[$i]*$line['price'];
        }
        $sum=array_sum($weight);
        if(!$sum){$weight=array_column($sale['lines'],'qty');$sum=array_sum($weight);}
        $left=$sale['revenue'];$remaining=abs($sale['profit']??0);$unknown=$sale['profit']===null;
        foreach($sale['lines'] as $i=>$l){
            $id=$l['product'];$last=$i===array_key_last($sale['lines']);
            $rows[$id]??=['sku'=>$l['sku'],'count'=>0,'rev'=>0,'profit'=>0,'unknown'=>0,'est'=>0,'units'=>0];
            $portion=$weight[$i]/$sum;
            $revenue=$last?$left:min($left,(int)round($sale['revenue']*$portion));
            $profit=$last?$remaining:min($remaining,(int)round(abs($sale['profit']??0)*$portion));
            $left-=$revenue;$remaining-=$profit;
            $rows[$id]['rev']+=$revenue;$rows[$id]['units']+=$qty[$i];
            $rows[$id]['profit']+=$profit*($sale['profit']<0?-1:1);
            if($unknown)$rows[$id]['unknown']++;
            if($sale['basis']!=='actual'||count($sale['lines'])>1)$rows[$id]['est']++;
        }
    }
    uasort($rows,fn($a,$b)=>$b['rev']<=>$a['rev']);
    $total=array_sum(array_column($rows,'rev'));$before=0;
    foreach($rows as &$r){
        $r['class']=!$r['rev']?'—':($before<$total*0.8?'A':($before<$total*0.95?'B':'C'));
        $before+=$r['rev'];
        $r['share']=$total?round($r['rev']*100/$total,2):null;
    }
    return $rows;
}
