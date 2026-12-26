<?php
if(!defined('AVTOM')||PHP_SAPI!=='cli')exit;

// The file can only change listed stock rows. Product prices, channel links and permissions stay intact.
function cm_stock_batch($stream,?string $approval=null):array {
    $headers=fgetcsv($stream,4096,';','"','');
    cm_require(is_array($headers),'Нет заголовка файла.');
    $headers[0]=preg_replace('/^\xEF\xBB\xBF/','',$headers[0]);
    cm_require($headers===['sku','revision','qty','buffer'],'Нужен заголовок sku;revision;qty;buffer');
    $line=1;$records=[];
    while(($r=fgetcsv($stream,4096,';','"',''))!==false){
        $line++;
        if($r===[null])continue;
        cm_require(count($r)===4&&$line<=10001,"Строка $line. Проверьте число полей и лимит 10 000 строк.");
        try{
            $sku=cm_text($r[0],100);
            cm_require(!isset($records[$sku]),'Повтор артикула.');
            $records[$sku]=['sku'=>$sku,'rev'=>cm_int($r[1],0,2147483647),'qty'=>cm_int($r[2]),'buffer'=>cm_int($r[3])];
        }catch(DomainException $e){throw new DomainException("Строка $line. ".$e->getMessage());}
    }
    cm_require($records,'Файл пуст.');
    return cm_tx(function()use($records,$approval){
        $updates=[];$channels=0;$sellable=0;
        foreach($records as $r){
            $id=cm_product($r['sku']);
            $old=q_one('SELECT * FROM cm_stock WHERE product=?',[$id]);
            cm_require($r['rev']===($old['revision']??0),'Изменились остатки по артикулу '.$r['sku'].'. Проверьте версию.');
            if($old&&$old['qty']===$r['qty']&&$old['buffer']===$r['buffer'])continue;
            $links=q_all('SELECT id,market,shop,warehouse,remote FROM cm_link WHERE product=? AND enabled=1 ORDER BY id',[$id]);
            $channels+=count($links);
            $sellable+=max(0,$r['qty']-$r['buffer']);
            $updates[$id]=$r+['price'=>$old['price']??null,'links'=>$links];
        }
        $digest=hash('sha256',cm_json($updates));
        if($approval!==null){
            cm_require(hash_equals($digest,$approval),'Состав изменился. Повторите предварительную проверку.');
            foreach($updates as $id=>$r)cm_stock($id,$r['qty'],$r['buffer'],$r['price'],'Загрузка остатков из CSV',$r['rev']);
        }
        return ['rows'=>count($records),'changed'=>count($updates),'sellable_in_changed_rows'=>$sellable,
            'channel_tasks'=>$channels,'applied'=>$approval!==null,'digest'=>$digest];
    });
}
