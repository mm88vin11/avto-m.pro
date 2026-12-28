#!/usr/bin/env python3
"""Rehearse the seller-binding migration with pending, uncertain and completed submissions."""
import argparse
from pathlib import Path
import runpy
import tempfile

common=runpy.run_path(str(Path(__file__).with_name('test-order-upgrade.py')))
p=argparse.ArgumentParser()
p.add_argument('--upgrade',required=True,type=Path)
p.add_argument('--source',type=Path,default=Path(__file__).resolve().parents[1]/'site')
a=p.parse_args()
old,previous=common['release'](a.upgrade)
new,current=common['release'](a.source)
if not 36<=previous<=54 or current<55:
    p.error('Expected legacy schema 36..54 and a destination >=55')
seed=r"""
$product=q_val("SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1");
foreach(['pending','running','review','retry','done','skipped'] as $shop=>$state){
    $market='wb';
    $digest=hash('sha256','job'.$shop);
    $j=compact('market','shop','digest','product')+['actor'=>'QA'];
    cm_publication_record($j,$shop<4?'queued':'accepted');
    cm_queue('publish',"publish:wb:$shop:$digest",$j);
    q("UPDATE cm_job SET state=? WHERE uniq=?",[$state,"publish:wb:$shop:$digest"]);
    if($shop===4)cm_queue('wb_media',"media:$shop:$digest",$j);
}
cm_queue('ozon_import','ozon_import:77:legacy',['sku'=>'legacy']);
cm_queue('payment','payment:10000',['id'=>10000]);
"""
check=r"""
verify(q_val('SELECT COUNT(*) FROM cm_placement')===4,'Only unresolved approvals should migrate');
verify(q_val("SELECT COUNT(*) FROM cm_job WHERE state='review'")===6,'Job states');
verify(q_val("SELECT state FROM cm_job WHERE uniq='payment:10000'")==='pending','Unrelated job changed');
verify(q_val("SELECT count(*) FROM cm_job WHERE kind='publish' AND state IN ('skipped','done')")===2,'Terminal jobs');
foreach(q_all("SELECT * FROM cm_job WHERE state='review' ORDER BY id") as $j){
    $info=cm_placement_info($j);
    verify(!empty($info['actions']),'Missing operator recovery path');
    verify(!cm_placement_pollable($j['payload']),'Unsafe read in new seller');
    try{cm_retry_job($j['id'],'QA');throw new RuntimeException('Unsafe replay');}catch(DomainException $e){}
}
verify(q_all('PRAGMA foreign_key_check')===[],'Foreign keys');
"""
close=r"""
foreach(q_all("SELECT * FROM cm_job WHERE state='review'") as $j){
    $f=cm_placement_info($j);
    $choice=$j['kind']==='publish'?($j['id']%2===0?'absent':'exists'):'checked';
    cm_placement_action(['id'=>$j['id'],'decision'=>$choice,'stamp'=>$f['stamp'],'note'=>'Проверено','checked'=>'1'],'QA');
}
verify(q_val("SELECT COUNT(*) FROM cm_job WHERE state='review'")===0,'Review did not close');
verify(q_val("SELECT COUNT(*) FROM cm_placement_event")===4,'Lost reconciliation records');
verify(q_val("SELECT COUNT(*) FROM cm_job WHERE state='pending'")===1,'Unexpected tasks');
verify(q_val('PRAGMA integrity_check')==='ok','Integrity');
"""
with tempfile.TemporaryDirectory(prefix='avtom_test_') as d:
    before=Path(d)/'before'
    after=Path(d)/'after'
    common['install'](old,before)
    common['run'](before,seed)
    common['install'](new,after)
    common['run'](after,check)
    common['run'](after,check+close)
print(f'PASS {previous} -> {current}: 6 legacy placement checks resolved, no replay, unrelated payment and terminal jobs preserved. Offline.')
