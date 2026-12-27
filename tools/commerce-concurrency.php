<?php
// Isolated CLI child. Sends a one-line reply for each locally generated test case.
if(PHP_SAPI!=='cli'||!str_starts_with(basename(dirname(getcwd())),'avtom_race_'))exit(2);
require getcwd().'/app/lib/bootstrap.php';
require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||cm_cfg('network')||!cm_cfg('test'))exit(3);
ini_set('error_log','php://stderr');
set_error_handler(function($severity,$s,$file,$line){
    if(error_reporting()&$severity)throw new ErrorException($s,0,$severity,$file,$line);
});
db();
if(($argv[1]??'')==='init'){
    $id=(int)q_val('SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1');
    cm_stock($id,1,0,10100,'QA');
    cm_link($id,'wb',0,'123456','56',false);
    for($i=1;$i<=12;$i++)q_ins('cm_customer',['id'=>$i,'email'=>"test-$i@example.invalid",'name'=>'Test','verified'=>1,'password'=>'disabled','created'=>time()]);
    echo $id,PHP_EOL;exit;
}
echo "READY\n";
while($msg=fgets(STDIN)){
    $v=json_decode($msg,true,20,JSON_THROW_ON_ERROR);
    $id=$v['id'];$op=$v['op'];$n=$v['round'];$user=$v['user'];
    $items=['items'=>[['id'=>$id,'qty'=>1]]];
    if(!empty($v['coupon']))$items['coupon']=$v['coupon'];
    if(!empty($v['bonus']))$items['bonus']='6';
    $time=hrtime(true);$ok=true;$message='';$result=null;
    try{
        switch($op){
            case 'sale':$result=cm_checkout($user,$items,$v['nonce'],$v['digest']);break;
            case 'paid':cm_paid($v['sale'],10100,'Проверка');break;
            case 'void':cm_state($v['sale'],'cancelled','QA');break;
            case 'receipt':$result=cm_external_order('wb',0,['id'=>'test-'.$n,'rid'=>'stock-reference-'.$n,
                'state'=>$v['state'],'created'=>time(),'version'=>$n*100+$v['step'],
                'items'=>[['remote'=>'123456','warehouse'=>56,'price'=>10100,'qty'=>1]]]);break;
            case 'snapshot':$result=hash('sha256',cm_json(cm_quote($user,$items)));break;
            case 'adjust':cm_stock($id,$v['qty'],0,10100,'Test',$v['rev']);break;
            case 'noop':$result=(int)q_val('SELECT count(*) FROM cm_order');break;
            default:throw new RuntimeException('Bad test command');
        }
    }catch(DomainException $e){$ok=false;$message=$e->getMessage();}
    $ms=(hrtime(true)-$time)/1e6;
    echo cm_json(compact('ok','message','ms','result')),PHP_EOL;
}
