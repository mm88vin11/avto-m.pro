<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||function_exists('curl_init'))exit(2);
$session=$_SESSION??[];
$staff=$GLOBALS['avtom_admin_user']??null;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner','id'=>1,'name'=>'QA'];
    $now=strtotime('2028-01-31 14:32');
    $day=strtotime('2028-01-31');
    $act=static fn(array $v)=>cm_cf_action($v,'QA',$now);
    $forecast=static fn(array $p=[])=>cm_cf_forecast($p+['days'=>7],$now);
    $initial=['task'=>'cf_cut','day'=>'2028-01-31','balance'=>2500,'reserve'=>500,'confirm'=>1];
    $GLOBALS['avtom_admin_user']['role']='manager';
    reject(fn()=>$act($initial));
    $GLOBALS['avtom_admin_user']['role']='owner';
    check($forecast()['balance']===null&&$forecast()['gap']===null);
    foreach(['day'=>'2028-02-01','confirm'=>0,'balance'=>-5,'reserve'=>0.001] as $k=>$bad)reject(fn()=>$act([$k=>$bad]+$initial));
    $act($initial);reject(fn()=>$act($initial));
    check($forecast()['balance']===250000&&$forecast()['gap']===0);
    $row=['task'=>'cf_add','title'=>'Тест · сверка','due'=>'2028-01-31','amount'=>2200,'category'=>'supplier'];
    $out=$row+['nonce'=>cm_id()];$act($out);$act($out);
    $item=q_one('SELECT * FROM cm_cash_plan WHERE series=?',[$out['nonce']]);$id=$item['id'];
    $plan=['id'=>$id,'rev'=>1,'confirm'=>1];
    check($forecast()['due']===220000&&$forecast()['gap']===20000&&$forecast()['firstGap']===$day);
    foreach(['category'=>'market','nonce'=>'?', 'amount'=>[],'term'=>'daily','due'=>'2028-02-30','title'=>'','amount'=>-1] as $k=>$bad)
        reject(fn()=>$act([$k=>$bad]+$row+['nonce'=>cm_id()]));
    reject(fn()=>$act(['nonce'=>cm_id(),'amount'=>0]+$row));
    reject(fn()=>cm_cents(true));
    $nosale=q_val('SELECT COUNT(*) FROM cm_order');
    $nojobs=q_val('SELECT COUNT(*) FROM cm_job');
    $in=['category'=>'market','channel'=>'wb.0','amount'=>'1750.01','nonce'=>cm_id()]+$row;
    $act($in);
    $normal=$forecast();
    check($normal['balance']===250000&&$normal['minimum']===30000&&$normal['actualEnd']===205001);
    $scenario=$forecast(['loss'=>'15.01','delay'=>2]);
    check($scenario['actualEnd']===205001&&$scenario['timeline'][$day]['stress']===30000);
    check($scenario['scenarioIn']===175001-(int)ceil(175001*0.1501));
    check($scenario['timeline'][strtotime('2028-02-02')]['scenario']===$scenario['scenarioIn']);
    foreach([['loss'=>'100'],['delay'=>7],['exclude'=>1]] as $opts){
        $delayed=$forecast($opts);
        check($delayed['muted']===175001&&$delayed['scenarioEnd']===30000);
    }
    foreach([['loss'=>'100.1'],['days'=>111],['delay'=>-1],['delay'=>61]] as $bad)reject(fn()=>$forecast($bad));
    $post=['task'=>'cf_post','paid'=>'2028-01-31','actual'=>'2221.11','document'=>'TEST-01']+$plan;
    reject(fn()=>$act($post));
    reject(fn()=>$act(['paid'=>'2028-02-01','note'=>'Позже']+$post));
    $act(['note'=>'Доставка']+$post);
    reject(fn()=>$act(['note'=>'Повтор']+$post));
    $nowPaid=$forecast();
    check($nowPaid['balance']===27889&&$nowPaid['actualEnd']===202890&&$nowPaid['actual']['out']===222111);
    $act(['task'=>'cf_reopen','rev'=>2,'note'=>'Сверка']+$plan);
    check($forecast()['balance']===250000&&$forecast()['due']===220000);
    $act(['task'=>'cf_move','rev'=>3,'due'=>'2028-02-02','note'=>'Отсрочка']+$plan);
    check($forecast()['minimum']===205001&&$forecast()['firstGap']===null);
    check($forecast(['delay'=>3])['firstGap']===strtotime('2028-02-02'));
    $act(['task'=>'cf_void','rev'=>4,'note'=>'Отказ']+$plan);
    check($forecast()['due']===0&&q_val('SELECT COUNT(*) FROM cm_cash_audit WHERE plan=?',[$id])===5);
    $act(['due'=>'2028-01-01','nonce'=>cm_id(),'amount'=>'175.25','category'=>'income']+$row);
    $act(['due'=>'2028-01-01','nonce'=>cm_id(),'amount'=>'175.20']+$row);
    $late=$forecast();
    check($late['overdueIn']===17525&&$late['overdueOut']===17520&&$late['due']===17520&&$late['expected']===175001);
    $series=cm_id();
    $act(['category'=>'rent','nonce'=>$series,'term'=>'monthly','count'=>24]+$row);
    $dates=array_column(q_all('SELECT due FROM cm_cash_plan WHERE series=? ORDER BY id',[$series]),'due');
    check(count($dates)===24);
    check(date('Y-m-d',$dates[1])==='2028-02-29'&&date('Y-m-d',$dates[2])==='2028-03-31'&&date('Y-m-d',$dates[13])==='2029-02-28');
    check(cm_cf_term($day,'weekly',3)===strtotime('2028-02-21'));
    $expense=q_ins('cm_expense',['category'=>'rent','amount'=>15000,'channel'=>'','note'=>'Проверка','booked'=>$day,'actor'=>'QA','created'=>$now,'nonce'=>cm_id()]);
    $source=['origin'=>'expense','source_id'=>$expense];
    $new=cm_cf_origin($source);
    reject(fn()=>$act(['nonce'=>cm_id()]+$row+$source));
    $act(['nonce'=>cm_id(),'origin_stamp'=>$new['origin_stamp']]+$row+$source);
    reject(fn()=>$act(['nonce'=>cm_id(),'origin_stamp'=>$new['origin_stamp']]+$row+$source));
    $selected=q_one('SELECT * FROM cm_cash_plan WHERE expense=?',[$expense]);
    check(!$selected['purchase']&&$selected['expense']===$expense&&$selected['amount']===15000&&!cm_cf_alert($selected));
    q('UPDATE cm_expense SET voided=? WHERE id=?',[$now,$expense]);
    check((bool)cm_cf_alert($selected));
    reject(fn()=>$act(['id'=>$selected['id'],'actual'=>150]+$post));
    check(q_val('SELECT COUNT(*) FROM cm_order')===$nosale&&q_val('SELECT COUNT(*) FROM cm_job')===$nojobs);
    check(cm_cf_register(['find'=>'проверка'])['qty']===1);
    check(cm_cf_register(['show'=>'void','find'=>'ТЕСТ'])['qty']===1);
    $parse=static function(array $rows)use($now){
        $tmp=fopen('php://temp','w+b');
        try{
            fwrite($tmp,"\xEF\xBB\xBF");
            foreach([CM_CF_SHEET,...$rows] as $line)fputcsv($tmp,$line,';','"','');
            rewind($tmp);return cm_cf_parse($tmp,$now)['statement'];
        }finally{fclose($tmp);}
    };
    $due=q_all("SELECT * FROM cm_cash_plan WHERE series=? ORDER BY due",[$series]);
    $inputs=[];
    foreach(array_slice($due,0,8) as $i=>$r)$inputs[]=[...cm_cf_sheet_row($r),'2028-01-30','2200,00','Номер '.$i,''];
    reject(fn()=>$parse([[...cm_cf_sheet_row($due[0]),'','','','']]));
    $inputs[1][7]='2300';
    $inputs[2][6]='2028-02-01';
    $inputs[3][8]=$inputs[4][8];
    $inputs[5][4]='Подменено';
    $preview=$parse($inputs);
    check(count($preview['input'])===3&&count($preview['skip'])===5);
    $apply=['task'=>'cf_import','lines'=>[2=>1,8=>1],'key'=>$preview['key'],'confirm'=>1];
    reject(fn()=>$act(['key'=>'wrong']+$apply));
    reject(fn()=>$act(['lines'=>[3=>1]]+$apply));
    reject(fn()=>$act(['confirm'=>0]+$apply));
    reject(fn()=>cm_cf_action($apply,'QA',$now+901));
    $act(['task'=>'cf_move','id'=>$due[0]['id'],'due'=>'2028-02-02','rev'=>1,'note'=>'Срок изменился']);
    $result=$act($apply);
    check(isset($result['statement']['skip'][2])&&$result['statement']['saved']===1);
    reject(fn()=>$act($apply));
    check(q_val("SELECT COUNT(*) FROM cm_cash_plan WHERE state='confirmed'")===1);
    $inputs[0]=[...cm_cf_sheet_row($due[8]),'2028-01-30','2200,00','Номер 6',''];
    $preview=$parse([$inputs[0],$inputs[7],$inputs[7]]);
    check(count($preview['skip'])===3&&!$preview['input']);
    check(!isset($_SESSION['cm_cf_preview']));
    check($forecast()['balance']===250000); // A previous day's bank operation is in the opening figure.
}finally{
    $_SESSION=$session;
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$staff;
}
