<?php
if(!defined('AVTOM'))exit;

const CM_WH_HEADERS=['stock'=>['sku','revision','qty','buffer'],'suppliers'=>['sku','brand','title','cost','qty','days']];

// Exported text that could start a spreadsheet formula is prefixed with a single quote.
function cm_wh_escape(string $s):string {
    return preg_match("/^(?:'|[\\s=+@＝＋＠－-])/u",$s)?"'".$s:$s;
}
function cm_wh_decode(string $s):string {
    return str_starts_with($s,"'")&&cm_wh_escape(substr($s,1))===$s?substr($s,1):$s;
}

function cm_wh_csv($stream,string $tab):Generator {
    $headers=fgetcsv($stream,4096,';','"','');
    cm_require(is_array($headers),'Нет заголовка файла.');
    $headers[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$headers[0]);
    cm_require($headers===CM_WH_HEADERS[$tab],'Нужен заголовок '.implode(';',CM_WH_HEADERS[$tab]));
    $line=1;$seen=[];$count=0;
    while(($r=fgetcsv($stream,8192,';','"',''))!==false){
        $line++;
        if($r===[null])continue;
        try{
            cm_require(count($r)===count($headers)&&count($seen)<10000,'Проверьте число полей и лимит 10 000 строк.');
            cm_require(mb_check_encoding($r,'UTF-8')&&!str_contains(implode('',$r),"\0"),'Нужен текст UTF-8.');
            $sku=cm_text(cm_wh_decode($r[0]),100);$key=strtoupper($sku);
            if($tab==='stock'){
                $rev=cm_int($r[1],0,2147483647);
                if(!$rev&&$r[2]===''&&$r[3]==='0')$data=null;
                else $data=compact('sku','rev')+['qty'=>cm_int($r[2]),'buffer'=>cm_int($r[3])];
            }else{
                $sku=cm_code($sku);$brand=cm_code(cm_wh_decode($r[1]));$key=$sku."\0".$brand;
                $cost=cm_cents($r[3]);
                cm_require($cost>0,'Закупочная цена должна быть положительной.');
                $data=compact('sku','brand','cost')+['title'=>cm_text(cm_wh_decode($r[2]),300),'qty'=>cm_int($r[4]),'days'=>cm_int($r[5],0,365)];
            }
            cm_require(!isset($seen[$key]),'Повтор позиции.');
            $seen[$key]=true;
            if($data!==null){$count++;yield $data;}
        }catch(DomainException $e){throw new DomainException("Строка $line. ".$e->getMessage());}
    }
    cm_require(feof($stream)&&$count,'Нет строк для загрузки или чтение прервано.');
}

// CLI contract. Web requests also require an owner session, CSRF and one-time preview.
function cm_stock_batch($stream,?string $approval=null):array {
    $records=iterator_to_array(cm_wh_csv($stream,'stock'));
    return cm_tx(function()use($records,$approval){
        $updates=[];$channels=0;$sellable=0;
        foreach($records as $r){
            $id=cm_product($r['sku']);
            cm_package_physical($id);
            $old=q_one('SELECT * FROM cm_stock WHERE product=?',[$id]);
            cm_require($r['rev']===($old['revision']??0),'Изменились остатки по артикулу '.$r['sku'].'. Проверьте версию.');
            if($old&&$old['qty']===$r['qty']&&$old['buffer']===$r['buffer'])continue;
            $links=q_all('SELECT id,market,shop,warehouse,remote FROM cm_link WHERE product=? AND enabled=1 ORDER BY id',[$id]);
            $links=array_merge($links,cm_package_destinations($id));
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
