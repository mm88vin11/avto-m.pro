<?php
// Loaded only from the disposable PHP commerce harness.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$cfgBackup=$GLOBALS['CFG']['commerce'];$user=$GLOBALS['avtom_admin_user']??null;
$session=$_SESSION??[];$get=$_GET;$post=$_POST;
db()->beginTransaction();
try{
    $endpoint='https://supplier.example.invalid/catalog';
    $secret='secret-fixture-'.cm_id();
    $api=['url'=>$endpoint,'label'=>'Склад фильтров','enabled'=>false,'token'=>$secret,
        'rest'=>['host'=>'supplier.example.invalid','header'=>'X-Api-Key','request'=>['sku'=>'article','brand'=>'make'],
            'fields'=>array_combine(array_keys(CM_SUPPLIER_FIELDS),array_keys(CM_SUPPLIER_FIELDS))]];
    $GLOBALS['CFG']['commerce']=['test'=>true,'network'=>false,'supplier_interval'=>600,'offer_ttl'=>14400,
        'suppliers'=>['catalog'=>$api,'manual'=>['url'=>$endpoint,'token'=>$secret]],
        'http'=>static function(){throw new LogicException('No HTTP in the mapping editor');}];
    $config=&$GLOBALS['CFG']['commerce'];
    $owner=['id'=>4,'name'=>'Владелец','role'=>'owner'];
    $GLOBALS['avtom_admin_user']=$owner;
    $_SESSION=['csrf'=>'fixture'];$_POST=[];
    cm_conn_read(true);
    $key='catalog';
    $current=fn()=>cm_conn_merge(cm_conn_read()['patch'])['suppliers']['catalog'];
    $stamp=fn()=>cm_supplier_revision(cm_conn_read(),$current());
    $action=fn($task,$values=[])=>cm_admin_action(['task'=>'supplier_rest_'.$task]+$values+['revision'=>$stamp(),'key'=>'catalog'],'QA');
    $render=function($result=[]){
        $_GET=['mapping'=>'1','key'=>'catalog'];
        ob_start();require APP_DIR.'/commerce/admin_suppliers.php';return ob_get_clean();
    };
    $html=$render();
    check(str_contains($html,'Поля ответа поставщика')&&!str_contains($html,$endpoint)&&!str_contains($html,$secret));
    $sku='00/17&X';$brand='ДЕТАЛЬ';
    $row=['article.code'=>$sku,'make'=>$brand,'title'=>'Фильтр <script>','buy'=>7901,'amount'=>7,'unit'=>'RUB','hours'=>25,'branch'=>'007'];
    $reply=fn($rows)=>['data'=>['result.items'=>$rows],'discarded'=>'sample-not-for-storage'];
    $sample=$reply([['article.code'=>'0017&X']+$row,['branch'=>7]+$row,$row]);
    $columns=['sku'=>'article.code','brand'=>'make','title'=>'title','cost'=>'buy','qty'=>'amount','currency'=>'unit','days'=>'hours'];
    $fields=['column'=>$columns,'sample'=>cm_json($sample),'sku'=>$sku,'brand'=>mb_strtolower($brand),'path'=>"data\nresult.items",
        'cost_unit'=>'kop','lead_unit'=>'hours','warehouse'=>'007','warehouse_column'=>'branch','interval'=>1200];
    $preview=fn($overrides=[])=>$action('preview',$overrides+$fields);
    $GLOBALS['avtom_admin_user']=['role'=>'manager','permissions'=>'["commerce"]'];
    reject(fn()=>$preview());
    reject(fn()=>cm_supplier_rest_action(['task'=>'supplier_rest_preview']+$fields,'QA'));
    $GLOBALS['avtom_admin_user']=$owner;
    foreach([['url'=>$endpoint],['token'=>$secret],['host'=>'fake'],['request'=>[]],['enabled'=>1],['header'=>'Authorization'],
            ['key'=>'manual'],['key'=>'unknown'],['column'=>[]],['path'=>"data\nmissing"],['cost_unit'=>'usd'],['lead_unit'=>'months'],
            ['column'=>['currency'=>'buy']+$columns],['column'=>['days'=>'wrong;field']+$columns],['warehouse_column'=>''],['warehouse'=>'7x'],
            ['sample'=>'{broken'],['sample'=>str_repeat(' ',262145)],['sample'=>'true'],['sample'=>'[]'],['sample'=>cm_json($reply([$row,$row]))],
            ['interval'=>300],['interval'=>2592001],['revision'=>'stale']] as $v)reject(fn()=>$preview($v));
    foreach([['unit'=>'EUR'],['unit'=>null],['amount'=>-1],['amount'=>true],['amount'=>'2.5'],['amount'=>[]],
            ['hours'=>8761],['hours'=>'-1'],['title'=>false],['buy'=>'79.01'],['buy'=>0],['article.code'=>null],['make'=>'ДРУГОЙ']] as $v)
        reject(fn()=>$preview(['sample'=>cm_json($reply([$v+$row]))]));
    $sp=cm_supplier(['name'=>'Тест API','delay'=>1,'visible'=>1,'tiers'=>'0=50']);
    q_upd('cm_supplier',['connector'=>'catalog'],$sp);
    $base=['sku'=>$sku,'brand'=>$brand,'title'=>'Исходное название','description'=>'Исходное описание','cost'=>'55.00','qty'=>1,'days'=>3];
    $first=cm_offer($sp,$base);
    $second=cm_offer($sp,['sku'=>'B-42','cost'=>'12.00','qty'=>6]+$base);
    $product=cm_product_draft($first);
    cm_part($product,$first,2);cm_part($product,$second,1);
    cm_stock($product,3,1,23000,'QA');
    $before=q_one('SELECT * FROM cm_stock WHERE product=?',[$product]);
    $review=$preview();
    $p=$review['supplier_preview'];
    check($p['row']['cost']==='79.01'&&$p['row']['days']===2&&$p['row']['qty']===7);
    check(!str_contains(cm_json($_SESSION),'sample-not-for-storage')&&!str_contains(cm_json($_SESSION),$secret));
    $impact=cm_supplier_impact('catalog',$p['row']);
    check($impact['suppliers'][0]['retail']===11852&&$impact['suppliers'][0]['eta']===3);
    check($impact['parts'][0]['initial']===12200&&$impact['parts'][0]['projected']===17002&&$impact['parts'][0]['capacity']===3);
    $html=$render($review);
    check(str_contains($html,'Фильтр &lt;script&gt;')&&str_contains($html,'170,02 ₽')&&!str_contains($html,'sample-not-for-storage'));
    check(!str_contains($html,$endpoint)&&!str_contains($html,$secret)&&!str_contains($html,'<script>'));
    $save=['review'=>$p['review'],'confirm'=>'1'];
    reject(fn()=>$action('save',['confirm'=>'0']+$save));
    reject(fn()=>$action('save',['review'=>'bogus']+$save));
    reject(fn()=>$action('save',['host'=>'new.example.invalid']+$save));
    $_SESSION['cm_supplier_map']['until']=time()-1;
    reject(fn()=>$action('save',$save));
    $save['review']=$preview()['supplier_preview']['review'];
    $config['suppliers']['catalog']['url']=$endpoint.'-moved';
    reject(fn()=>$action('save',$save));
    $config['suppliers']['catalog']['url']=$endpoint;
    $save['review']=$preview()['supplier_preview']['review'];
    cm_conn_write(['general'=>['supplier_interval'=>900]]);
    reject(fn()=>$action('save',$save));
    $save['review']=$preview()['supplier_preview']['review'];
    $action('save',$save);
    reject(fn()=>$action('save',$save));
    check(!isset(cm_cfg('suppliers')['catalog'])&&$current()['token']===$secret&&$current()['url']===$endpoint);
    check(!str_contains(setting_global(CM_CONN_KEY),'sample-not-for-storage'));
    check(q_val('SELECT cost FROM cm_offer WHERE id=?',[$first])===5500&&cm_cost($product)['cost']===12200);
    cm_admin_action(['task'=>'conn_supplier','key'=>'catalog','label'=>'Склад фильтров','enabled'=>1,'confirm'=>1,'revision'=>cm_conn_read()['revision']],'QA');
    check(cm_supplier_interval($current())===1200);
    $requests=[];
    $config['http']=static function($verb,$url,$headers,$body)use(&$requests,$sample){
        $requests[]=[$verb,$url,$headers,$body];return $sample;
    };
    check(cm_supplier_load($sp,$sku,$brand)===$first);
    check($requests===[['GET',$endpoint.'?article='.rawurlencode($sku).'&make='.rawurlencode($brand),['X-Api-Key: '.$secret],null]]);
    $actual=q_one('SELECT * FROM cm_offer WHERE id=?',[$first]);
    check($actual['cost']===7901&&$actual['qty']===7&&$actual['days']===2&&$actual['description']==='Исходное описание');
    check(cm_cost($product)['cost']===17002&&cm_cost($product)['capacity']===3);
    check(cm_public_offers($sku)[0]['retail']===11852&&cm_public_offers($sku)[0]['eta']===3);
    check(q_one('SELECT * FROM cm_stock WHERE product=?',[$product])===$before);
    $config['suppliers']['catalog']['url']=$endpoint.'-changed';
    reject(fn()=>cm_supplier_load($sp,$sku,$brand));
    check(count($requests)===1);
    $config['suppliers']['catalog']['url']=$endpoint;
    $config['http']=static function()use($sample,$sp,$base){
        cm_offer($sp,['cost'=>'61.00']+$base);
        return $sample;
    };
    reject(fn()=>cm_supplier_load($sp,$sku,$brand));
    check(cm_cost($product)['cost']===13400);
    $config['http']=static function()use($sample,$sp){
        q_upd('cm_supplier',['connector'=>'manual'],$sp);
        return $sample;
    };
    reject(fn()=>cm_supplier_load($sp,$sku,$brand));
    check(cm_cost($product)['cost']===13400);
    q_upd('cm_supplier',['connector'=>'catalog'],$sp);
    $config['http']=static function()use($sample,&$requests){$requests[]='ok';return $sample;};

    $off=cm_supplier(['name'=>'Выключенный','delay'=>1,'tiers'=>'0=10']);
    q_upd('cm_supplier',['connector'=>'disabled'],$off);
    for($i=0;$i<34;$i++)cm_offer($off,['sku'=>'disabled-'.$i]+$base);
    q('UPDATE cm_offer SET updated=1 WHERE supplier=?',[$off]);
    for($i=0;$i<32;$i++)cm_offer($sp,['sku'=>'batch-'.$i]+$base);
    q('UPDATE cm_offer SET updated=? WHERE supplier=?',[time()-1500,$sp]);
    q('UPDATE cm_offer SET updated=? WHERE id=?',[time()-1000,$second]);
    $queued=fn()=>q_all("SELECT * FROM cm_job WHERE kind='supplier' AND payload LIKE ? ORDER BY id",['%"supplier":'.$sp.',%']);
    cm_supplier_schedule();
    check(count($queued())===30);
    cm_supplier_schedule();cm_supplier_schedule();
    check(count($queued())===33);
    $job=$queued()[0];
    check(!str_contains($job['payload'],$secret)&&!str_contains($job['payload'],$endpoint));
    check(cm_job($job)&&!cm_job($job)&&cm_cost($product)['cost']===17002);
    $old=$queued()[1];
    $payload=json_decode($old['payload'],true);
    $count=count($requests);
    cm_offer($sp,['sku'=>$payload['sku'],'cost'=>'700']+$base);
    check(!cm_job($old)&&count($requests)===$count);
    check(!cm_supplier_process(['supplier'=>$sp,'sku'=>$sku,'brand'=>$brand]));
    $obsolete=$queued()[2];
    $action('reset',['confirm'=>1]);
    check(!isset($current()['mapping'])&&!cm_job($obsolete)&&count($requests)===$count);
    check(cm_supplier_interval($current())===900);
    $rest=cm_supplier_rest_config($current());
    $parsed=cm_supplier_parse($rest,['sku'=>'A','brand'=>'B','title'=>'Колодки','cost'=>'55,16','currency'=>'RUB','qty'=>0,'days'=>365],'A','B');
    check($parsed['cost']==='55.16'&&$parsed['qty']===0&&$parsed['days']===365);
    reject(fn()=>$action('reset',['confirm'=>1]));
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$cfgBackup;$GLOBALS['avtom_admin_user']=$user;
    $_SESSION=$session;$_GET=$get;$_POST=$post;
    unset($GLOBALS['cm_conn_cache']);
}
