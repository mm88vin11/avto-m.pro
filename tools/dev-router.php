<?php
// Only for a local php -S 127.0.0.1:8080 -t site tools/dev-router.php session.
$root=realpath(__DIR__.'/../site');
$path=rawurldecode((string)parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
if(str_contains($path,"\0") || str_contains($path,'\\') || preg_match('~(?:^|/)(?:\.|app(?:/|$))~i',$path)){
    http_response_code(404);exit;
}
$file=realpath($root.$path);
if($file && str_starts_with($file,$root.'/') && !str_starts_with($file,$root.'/app/')
    && is_file($file) && preg_match('~\.(?:js|css|jpg|jpeg|webp|png|avif|svg|gif|ico|woff2?|ttf|webmanifest|txt|pdf|xml|json)$~iD',$file))return false;
require $root.'/index.php';
