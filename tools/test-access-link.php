<?php
// Only the isolated browser fixture can capture an authentication message in memory.
if(PHP_SAPI!=='cli'||!str_starts_with(basename(getcwd()),'avtom_test_')||
    function_exists('mail')||function_exists('curl_init')||function_exists('stream_socket_client'))exit(2);
require getcwd().'/site/app/lib/bootstrap.php';
require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test')||cm_cfg('network')||cm_cfg('mail'))exit(2);
$path='';
$GLOBALS['CFG']['commerce']['mailer']=static function($recipient,$subject,$html)use(&$path){
    if(!str_ends_with($recipient,'@example.invalid')||!preg_match('~/account/(?:verify|reset)#[a-f0-9]{64}~',$html,$m))return false;
    $path=$m[0];return true;
};
$job=q_one("SELECT j.* FROM cm_job j JOIN cm_notice n ON n.uniq=j.uniq WHERE j.kind='email' AND n.topic IN ('verify','reset')
    AND j.state='pending' AND n.state='queued' ORDER BY j.id DESC LIMIT 1");
if(!$job||!cm_job($job)||!$path)exit(3);
q("UPDATE cm_job SET state='done',payload='{}',updated=? WHERE id=?",[time(),$job['id']]);
echo $path;
