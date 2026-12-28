<?php
if(!defined('AVTOM'))exit;

// Service mail has its own permissions. These controls apply only to campaigns.
function cm_mkt_policy():array {
    return q_one('SELECT * FROM cm_mkt_policy WHERE id=1');
}
function cm_mkt_block(array $policy,int $count,int $budget,int $duplicates=0):string {
    if(!$policy['active'])return 'Рекламные письма отключены владельцем.';
    if($count>$policy['audience'])return 'Превышен предел получателей на одну рассылку.';
    if($budget>$policy['budget'])return 'Бюджет бонусов превышает лимит на одну рассылку.';
    if($duplicates)return 'Совпадений с такой же рассылкой за сутки или в очереди · '.$duplicates.'. Проверьте историю перед новым запуском.';
    return '';
}
function cm_mkt_change(array $v,string $actor):void {
    cm_require(is_owner()&&($v['confirm']??'')==='1','Подтвердите настройки рассылок.');
    cm_require(in_array($v['active']??'',['','0','1'],true),'Проверьте разрешение на рассылки.');
    $active=($v['active']??'')==='1';
    $audience=cm_int($v['audience']??'',(int)$active,1000000);
    $budget=cm_cents($v['budget']??'',99999999999);
    $gap=cm_int($v['gap']??'',0,365);
    $version=cm_int($v['version']??'',1,2147483647);
    cm_tx(function()use($active,$audience,$budget,$gap,$version,$actor,$v){
        $old=cm_mkt_policy();
        cm_require($old['version']===$version,'Настройки уже изменились. Обновите страницу.');
        // An old pending audience must never start just because mail was switched back on.
        if($active&&!$old['active']){
            cm_require(!q_val("SELECT 1 FROM cm_mkt_member WHERE state='queued' LIMIT 1"),
                'Сначала проверьте и остановите оставшиеся письма в истории. Подготовьте новую выборку после включения.');
        }
        if(!$active){
            $queued=(int)q_val("SELECT COUNT(*) FROM cm_mkt_member WHERE state='queued'");
            cm_require(!$queued||(($v['stop_all']??'')==='1'&&$queued===cm_int($v['queued']??'',1,2147483647)),
                'Проверьте число ожидающих писем и подтвердите отмену очереди.');
            foreach(q_all("SELECT DISTINCT campaign FROM cm_mkt_member WHERE state='queued'") as $r)
                cm_mkt_stop($r['campaign'],$actor);
        }
        q("UPDATE cm_mkt_policy SET active=?,version=version+1,audience=?,budget=?,gap=?,actor=?,updated=? WHERE id=1",
            [(int)$active,$audience,$budget,$gap,$actor,time()]);
        cm_log('Настройки рекламных писем',$active?"До $audience адресатов · ".cm_rub($budget)." · перерыв $gap дн.":'Отправка отключена',$actor);
    });
    unset($_SESSION['cm_mkt_preview']);
}
function cm_mkt_stop(int $id,string $actor):void {
    cm_tx(function()use($id,$actor){
        $c=q_one('SELECT * FROM cm_mkt_campaign WHERE id=? AND cancelled IS NULL',[$id]);
        $now=time();
        cm_require($c&&q("UPDATE cm_mkt_member SET state='cancelled',updated=? WHERE campaign=? AND state='queued'",[$now,$id])->rowCount()>0,
            'Ожидающих писем уже нет. Проверьте историю рассылки.');
        q_upd('cm_mkt_campaign',['cancelled'=>$now,'cancelled_by'=>$actor],$id);
        q("UPDATE cm_job SET state='skipped',updated=?,payload='{}',error='' WHERE kind='email' AND uniq GLOB ?
            AND state IN ('pending','retry','review')",[$now,'campaign:'.$c['batch'].':*']);
        cm_log('Остановлены оставшиеся письма',"Рассылка №$id",$actor);
    });
}
// The same address must not receive the same final letter from two overlapping
// segments. Compare the approved body (including coupon and bonus) in SQLite.
function cm_mkt_collision(string $subject,string $body,int $when):array {
    $sql="EXISTS(SELECT 1 FROM cm_mkt_member m JOIN cm_mkt_campaign a ON a.id=m.campaign
        WHERE m.customer=c.id AND a.subject=? AND a.body=? AND
         ((m.state IN ('sent','sending','review') AND m.updated>?) OR
          (m.state='queued' AND a.cancelled IS NULL AND a.starts<? AND (a.starts>? OR CAST(? AS INTEGER)=1))))";
    return [$sql,[$subject,$body,$when-86400,$when+86400,$when-86400,(int)($when<=time()+86400)]];
}
function cm_mkt_conflict(int $customer,string $subject,string $body,int $when,int $dispatch):bool {
    return (bool)q_val("SELECT 1 FROM cm_mkt_member m JOIN cm_mkt_campaign a ON a.id=m.campaign
        WHERE m.customer=? AND a.subject=? AND a.body=? AND m.campaign<>?
        AND m.state IN ('sent','sending','review') AND m.updated>? LIMIT 1",[$customer,$subject,$body,$dispatch,$when-86400]);
}
