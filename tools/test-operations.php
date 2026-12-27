<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
$tabs=array_flip(['overview','orders','requests','stock','returns','inventory','packages','cards','messages','fbo','crm','cost','finance','suppliers','purchase','jobs','connections']);
foreach($tabs as $tab=>$idx){
    $v=cm_business_links($tabs,$tab,[]);
    check(isset($v['nav'][$v['active']]));
    check($tab==='overview'||isset($v['sub'][$v['current']]));
}
$staff=array_flip(['orders','requests','stock','returns','messages','fbo']);
foreach($staff as $tab=>$idx){
    $v=cm_business_links($staff,$tab,[]);
    check(!array_diff_key($v['nav'],$staff)&&!array_diff_key($v['sub'],$staff));
}
check(cm_business_links($tabs,'finance',['report'=>17])['current']==='finance?report=0');
check(cm_business_links($tabs,'crm',['marketing'=>'compose'])['current']==='crm?marketing=history');
db()->beginTransaction();
try{
    $at=strtotime('2030-01-02 00:03:00');
    $base=['market'=>'site','shop'=>0,'method'=>'offline','delivery'=>'pickup','address'=>'','version'=>1,'subtotal'=>20000,'total'=>20000,'updated'=>$at,'recipient'=>'QA','phone'=>'','payment'=>'pending'];
    foreach([['A','new',0],['B','packing',190],['C','done',180],['D','cancelled',179],['E','shipped',86400*7],['F','new',-1]] as [$num,$state,$ago]){
        q_ins('cm_order',$base+['remote'=>'ops-'.$num,'state'=>$state,'created'=>$at-$ago]);
    }
    $v=cm_workday(true,$at);
    check(count($v['days'])===7);
    check($v['days']['2030-01-02']==['orders'=>2,'value'=>40000,'cancelled'=>1]);
    check($v['days']['2030-01-01']['value']===20000);
    check(array_sum(array_column($v['days'],'orders'))===3);
    check(array_sum(array_column($v['days'],'cancelled'))===1);
    check(in_array('/admin/commerce/orders?state=new',array_column($v['queue'],'href')));
    check(isset($v['focus'][0])&&count($v['focus'])<=6);
    foreach(cm_workday(false,$at)['queue'] as $link){
        check($link['qty']>0);
        check(!str_contains($link['href'],'jobs')&&!str_contains($link['href'],'refund_due'));
    }
}finally{db()->rollBack();}
