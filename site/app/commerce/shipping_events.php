<?php
if(!defined('AVTOM'))exit;

// Callbacks can only advance one read-only job for a known active shipment.
// Provider payloads, free text, credentials and callback URLs never enter the queue.
function cm_shipping_hint(array $query,array $body):void {
    if(cm_cfg('network')!==true)return;
    $express=isset($query['claim_id']);
    $driver=$express?'yandex-express':'cdek-v2';
    if($express){
        $remote=$query['claim_id'];$date=$query['updated_ts']??null;$ticket=$query['ticket']??null;
        if(!is_string($ticket)||!preg_match('/^[a-f0-9]{32}$/D',$ticket))return;
    }else{
        $attr=$body['attributes']??[];
        if(($body['type']??'')!=='ORDER_STATUS'||!is_array($attr)||!empty($attr['is_return'])||!empty($attr['is_reverse'])||!empty($attr['is_client_return']))return;
        $remote=$body['uuid']??null;$date=$attr['status_date_time']??null;
    }
    if(!is_string($remote)||!is_string($date))return;
    try{
        $remote=cm_shipping_identifier($remote,!$express);
        // Query decoding can turn a positive timezone offset into a space.
        $stamp=cm_shipping_timestamp(preg_replace('/ (?=\d\d:?\d\d$)/D','+',$date));
    }catch(DomainException){return;}
    if($stamp>(time()+300)*1000000)return;
    $s=q_one('SELECT s.*,o.delivery FROM cm_shipment s JOIN cm_order o ON o.id=s.sale WHERE s.driver=? AND s.remote=?',[$driver,$remote]);
    if(!$s||!$s['next_check']||!$s['account_ref']||$stamp<=max($s['status_at'],$s['hint_at']))return;
    $g=cm_cfg('delivery',[])[$s['delivery']]??[];
    if(empty($g['enabled'])||empty($g['status_push'])||$s['account_ref']!==cm_carrier_account($g))return;
    if($express){
        if(!$s['callback_ref']||!hash_equals($s['callback_ref'],hash('sha256',$ticket)))return;
    }else{
        if(($attr['number']??null)!=='avtom-'.$s['sale']||($s['tracking']&&($attr['cdek_number']??null)!==$s['tracking']))return;
    }
    cm_tx(function()use($s,$stamp){
        $id=$s['sale'];$now=time();$key="shipping_status:$id";
        // Limit even correctly formed, unique hints to one per order per 30s.
        if(!q('UPDATE cm_shipment SET hint_at=?,hint_received=?,next_check=MIN(next_check,?)
            WHERE sale=? AND remote=? AND next_check IS NOT NULL AND hint_at<? AND status_at<? AND hint_received<=?',
            [$stamp,$now,$now,$id,$s['remote'],$stamp,$stamp,$now-30])->rowCount())return;
        cm_queue('shipping_status',$key,compact('id'));
        q("UPDATE cm_job SET state='pending',next=?,updated=?,error='',attempts=0 WHERE uniq=? AND state IN ('done','skipped','pending')",
            [$now,$now,$key]);
    });
}
function cm_shipping_event_insert(int $id,string $status,string $title,int $at):void {
    // Migrated rows originally had second precision.
    $second=intdiv($at,1000000);
    if(q_val('SELECT 1 FROM cm_shipping_event WHERE sale=? AND status=? AND (event_at=? OR (event_at IS NULL AND created=?))',
        [$id,$status,$at,$second]))return;
    q_ins('cm_shipping_event',['sale'=>$id,'status'=>$status,'title'=>$title,'event_at'=>$at,'created'=>$second]);
}
function cm_ozon_shipping_history(array $headers,array $data):array {
    $r=cm_http('POST',CM_OZON_DELIVERY.'v1/posting/status-history',$headers,['posting_number'=>$data['tracking']]);
    cm_require(is_array($r['history']??null)&&array_is_list($r['history'])&&count($r['history'])<=500,'Проверьте историю отправления Ozon.');
    $history=[];
    foreach($r['history'] as $event){
        $code=$event['status']??null;
        cm_require(is_string($code)&&isset(CM_OZON_SHIPPING_STATUS[$code]),'Сверьте новый статус отправления в Ozon.');
        $at=cm_shipping_timestamp($event['status_changed_at']??'');
        // Never show historical rows more recent than the verified current state.
        if($at<$data['at'])$history[]=[$code,CM_OZON_SHIPPING_STATUS[$code],$at];
    }
    return $history;
}
