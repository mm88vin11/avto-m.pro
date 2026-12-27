<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$old=$GLOBALS['avtom_admin_user']??null;
$session=$_SESSION??[];$cfg=$GLOBALS['CFG']['commerce'];$get=$_GET;
db()->beginTransaction();
try{
    $GLOBALS['CFG']['commerce']=['test'=>true,'network'=>false];
    $actor='Закупки · №1';
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'Закупки','id'=>1];
    $_SESSION=['csrf'=>'test'];
    $vendor=fn($name,$delay)=>cm_supplier(['name'=>$name,'delay'=>$delay,'tiers'=>'0=100;100=50;500=25']);
    $cheap=$vendor('Закупка · опт',2);$fast=$vendor('Закупка · срочно',1);
    $offer=fn($supplier,$sku,$cost,$qty,$days)=>cm_offer($supplier,compact('sku','cost','qty','days')+['brand'=>'ФЛАНЕЦ','title'=>'Ремонтная деталь '.$sku]);
    $op=$offer($cheap,'PRA-001',50,6,3);
    $alt=$offer($fast,'PRA-001',100,20,0);
    $ob=$offer($fast,'PRB-002',80,20,1);
    $a=cm_product_draft($op);$b=cm_product_draft($ob);
    $make=function($sku,$parts)use($offer,$cheap,$actor){
        $id=cm_product_draft($offer($cheap,$sku,800,20,1));
        cm_stock($id,0,0,92000,$actor);
        $plan=cm_package_action(['task'=>'package_preview','id'=>$id,'revision'=>1,'mode'=>'assemble','parts'=>$parts],$actor);
        cm_package_action(['task'=>'package_apply','token'=>$plan['token'],'confirm'=>'1'],$actor);
        return $id;
    };
    cm_stock($a,4,2,10000,$actor);cm_stock($b,0,0,14500,$actor);
    $kit1=$make('PR-KIT1',[['sku'=>'PRA-001','units'=>2],['sku'=>'PRB-002','units'=>1]]);
    $kit2=$make('PR-KIT2',[['sku'=>'PRA-001','units'=>3]]);
    $terms=fn($id,$minimum,$step)=>cm_admin_action(['task'=>'procurement_terms','stamp'=>hash('sha256',cm_json(cm_procurement_offer($id))),
        'offer'=>$id,'confirm'=>'1']+compact('minimum','step'),$actor);
    $plan=fn($args)=>cm_admin_action(['task'=>'procurement_preview']+$args,$actor);
    $apply=fn($r,$extra=[])=>cm_admin_action($extra+['task'=>'procurement_apply','token'=>$r['token'],'confirm'=>'1'],$actor);
    $today=date('Y-m-d');$day=fn($d)=>date('Y-m-d',strtotime("+$d days"));
    $base=['deadline'=>$day(7),'targets'=>[['sku'=>'PR-KIT1','qty'=>3],['sku'=>'PR-KIT2','qty'=>1],['sku'=>'PRA-001','qty'=>1]]];
    $GLOBALS['avtom_admin_user']['role']='manager';
    reject(fn()=>$plan($base));reject(fn()=>$terms($op,5,3));
    $GLOBALS['avtom_admin_user']['role']='owner';
    reject(fn()=>$terms($op,0,3));
    reject(fn()=>$plan(['deadline'=>'2026-02-31']+$base));
    reject(fn()=>$plan(['targets'=>[['sku'=>'PR-KIT1','qty'=>0]]]+$base));
    reject(fn()=>$plan(['targets'=>array_fill(0,11,['sku'=>'PRA-001','qty'=>1])]+$base));
    $terms($op,5,3);$terms($ob,2,2);
    $preview=$plan($base);$p=$preview['procurement'];
    check($p['ready']&&$p['materials'][$a]['target']===10&&$p['materials'][$a]['need']===8);
    check($p['materials'][$a]['chosen']===[$alt=>2,$op=>6]||$p['materials'][$a]['chosen']===[$op=>6,$alt=>2]);
    check($p['materials'][$a]['offers'][$alt]['retail']===15000&&$p['materials'][$a]['offers'][$op]['retail']===10000);
    check($p['total']===82000&&$p['extra']===1&&$p['arrival']===$day(5)&&count($p['orders'])===2);
    $rapid=$plan(['strategy'=>'speed']+$base)['procurement'];
    check($p['comparison']['speed']===['sum'=>112000,'date'=>$day(2)]);
    check($rapid['arrival']===$day(2)&&$rapid['total']===112000&&count($rapid['orders'])===1);
    check($plan(['deadline'=>$day(2)]+$base)['procurement']['total']===112000);
    check(!$plan(['deadline'=>$today]+$base)['procurement']['ready']);
    check(!$plan(['budget'=>'819.99']+$base)['procurement']['ready']);
    check(!$plan(['vendor'=>$cheap]+$base)['procurement']['ready']);
    check($plan(['omit'=>[$op]]+$base)['procurement']['total']===112000);
    $single=['deadline'=>$day(7),'targets'=>[['sku'=>'PRA-001','qty'=>3]]];
    $one=$plan($single)['procurement'];
    check($one['total']===10000&&$one['materials'][$a]['chosen']===[$alt=>1]);
    $count=q_val('SELECT count(*) FROM cm_purchase');
    $before=q_val('SELECT count(*) FROM cm_job');
    $stock=fn()=>q_all('SELECT * FROM cm_stock WHERE product IN (?,?,?,?) ORDER BY product',[$a,$b,$kit1,$kit2]);
    $start=$stock();
    reject(fn()=>$apply($plan($base)));
    $preview=$plan($base);
    reject(fn()=>$apply($preview,['confirm'=>'','extra'=>'1']));
    $preview=$plan($base);
    $_SESSION['cm_procurement']['until']=time()-1;
    reject(fn()=>$apply($preview,['extra'=>'1']));
    $preview=$plan($base);
    q_upd('cm_offer',['cost'=>5500],$op);
    reject(fn()=>$apply($preview,['extra'=>'1']));
    q_upd('cm_offer',['cost'=>5000],$op);
    $preview=$plan($base);
    q_upd('cm_supplier',['delay'=>9],$cheap);
    reject(fn()=>$apply($preview,['extra'=>'1']));
    q_upd('cm_supplier',['delay'=>2],$cheap);
    $preview=$plan($base);
    q_upd('cm_offer',['updated'=>1],$op);
    reject(fn()=>$apply($preview,['extra'=>'1']));
    q_upd('cm_offer',['updated'=>time()],$op);
    $preview=$plan($base);$saved=$_SESSION['cm_procurement'];
    $terms($ob,2,3);
    $_SESSION['cm_procurement']=$saved;
    reject(fn()=>$apply($preview,['extra'=>'1']));
    $terms($ob,2,2);
    check(q_val('SELECT count(*) FROM cm_purchase')===$count);
    $regular=['kind'=>'purchase','target'=>3,'vendor'=>$cheap,'tab'=>'stock','filters'=>cm_wh_filters('stock',[]),
        'selected'=>[$a=>q_val('SELECT revision FROM cm_stock WHERE product=?',[$a])]];
    check(cm_wh_plan($regular)['changed']===0);
    $preview=$plan($base);$saved=$_SESSION['cm_procurement'];
    $apply($preview,['extra'=>'1']);
    reject(fn()=>$apply($preview,['extra'=>'1']));
    $_SESSION['cm_procurement']=$saved;
    reject(fn()=>$apply($preview,['extra'=>'1']));
    check($stock()===$start&&q_val('SELECT count(*) FROM cm_job')===$before&&q_val('SELECT count(*) FROM cm_purchase')===$count+2);
    $run=q_val('SELECT max(id) FROM cm_procurement_run');
    $orders=array_column(q_all('SELECT p.id,p.supplier FROM cm_procurement_order c JOIN cm_purchase p ON p.id=c.purchase WHERE c.run=?',[$run]),'id','supplier');
    check(count($orders)===2);
    check(q_val('SELECT sum(qty) FROM cm_purchase_line WHERE product=?',[$a])===8);
    check(q_val('SELECT sum(qty) FROM cm_purchase_line WHERE product=?',[$b])===4);
    $duplicate=$plan($base)['procurement'];
    check(!$duplicate['ready']&&$duplicate['materials'][$a]['draft']===8);
    foreach($orders as $id)cm_wh_purchase_action(['id'=>$id,'task'=>'wh_order','rev'=>1],$actor);
    $incoming=$plan($base)['procurement'];
    check(!$incoming['orders']&&$incoming['materials'][$a]['used']===8&&$incoming['arrival']===$day(5));
    $earlier=$plan(['deadline'=>$day(2)]+$base);
    check($earlier['procurement']['risky']&&$earlier['procurement']['materials'][$a]['need']===6);
    reject(fn()=>$apply($earlier));
    $id=$orders[$cheap];$line=q_val('SELECT id FROM cm_purchase_line WHERE purchase=?',[$id]);
    cm_wh_purchase_action(['id'=>$id,'task'=>'wh_receive','rev'=>2,'receive'=>[$line=>1]],$actor);
    $partial=$plan($base)['procurement'];
    check(!$partial['orders']&&$partial['materials'][$a]['used']===7);
    cm_wh_purchase_action(['id'=>$id,'task'=>'wh_receive','rev'=>3,'receive_all'=>1],$actor);
    cm_wh_purchase_action(['id'=>$orders[$fast],'task'=>'wh_receive','rev'=>2,'receive_all'=>1],$actor);
    $after=$plan($base)['procurement'];
    check(!$after['orders']&&!$after['issues']&&$after['materials'][$a]['used']===0);
    check(cm_package_card($kit1)['available']===4&&cm_package_card($kit2)['available']===3);
    // Compare a bounded set of small lots with enumeration, including cases where
    // higher unit cost wins because buying a full low-price pack costs more.
    for($step=1;$step<=4;$step++)for($min=1;$min<=5;$min++){
        $capacity=intdiv(10,$step)*$step;
        $offers=[['id'=>1,'cost'=>7,'step'=>$step,'minimum'=>$min,'capacity'=>$capacity],
            ['id'=>2,'cost'=>11,'step'=>2,'minimum'=>2,'capacity'=>6],['id'=>3,'cost'=>15,'step'=>1,'minimum'=>1,'capacity'=>4]];
        for($need=1;$need<=15;$need++){
            $best=[PHP_INT_MAX,0];
            for($x=0;$x<=$capacity;$x+=$step)for($y=0;$y<=6;$y+=2)for($z=0;$z<=4;$z++){
                if(($x&&$x<$min)||$x+$y+$z<$need)continue;
                $best=min($best,[$x*7+$y*11+$z*15,$x+$y+$z-$need]);
            }
            $pick=cm_procurement_pick($need,$offers);
            check([($pick[1]??0)*7+($pick[2]??0)*11+($pick[3]??0)*15,array_sum($pick)-$need]===$best);
        }
    }
    check(!q_all('PRAGMA foreign_key_check'));
}finally{
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$old;$GLOBALS['CFG']['commerce']=$cfg;
    $_SESSION=$session;$_GET=$get;
}
