<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/lib/bootstrap.php';
require_once APP_DIR.'/commerce/core.php';
require_once APP_DIR.'/commerce/stock_batch.php';
try{
    if($argc===2&&$argv[1]==='--template'){
        fputcsv(STDOUT,['sku','revision','qty','buffer'],';','"','');
        foreach(q('SELECT p.sku,s.revision,s.qty,s.buffer FROM products p LEFT JOIN cm_sale_stock s ON s.product=p.id WHERE coalesce(s.package_version,0)=0 ORDER BY p.id') as $r){
            // Skip formula-like values in spreadsheet exports. Those SKUs can still be entered manually.
            if(preg_match('/^[=+@\\-\\s]/u',$r['sku']))continue;
            fputcsv(STDOUT,[$r['sku'],$r['revision']??0,$r['qty']??'',$r['buffer']??0],';','"','');
        }
        exit;
    }
    cm_require($argc===1||($argc===3&&$argv[1]==='--apply'),'Проверьте параметры --template или --apply HASH.');
    echo cm_json(cm_stock_batch(STDIN,$argv[2]??null)),PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,cm_safe($e).PHP_EOL);exit(1);}
