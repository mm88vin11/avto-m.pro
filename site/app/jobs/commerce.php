<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/lib/bootstrap.php';
require_once APP_DIR.'/commerce/core.php';
if(isset($argv[1])){
    if($argc!==2||$argv[1]!=='--check'){fwrite(STDERR,"Usage: commerce.php [--check]\n");exit(2);}
    require_once APP_DIR.'/commerce/preflight.php';
    echo json_encode(cm_preflight(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),PHP_EOL;
    exit;
}
if(cm_cfg('network')!==true){
    // Do not consume queued actions during maintenance or before activation.
    echo "Внешние операции выключены. Очередь сохранена.",PHP_EOL;exit;
}
$lock=fopen(cfg('data_dir').'/commerce.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
try{
    db();
    $n=cm_sync_cycle(20);
    $m=cm_work(20,20);
    echo "Получено $n, обработано заданий $m\n";
} finally {flock($lock,LOCK_UN);fclose($lock);}
