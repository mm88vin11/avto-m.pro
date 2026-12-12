<?php
if (!defined('AVTOM')) exit;

// The long-running request owns the PHP session lock. The polling route reads only
// that session's transient counters. Never expose IDs, errors, payloads or credentials.
function av_progress_path(): string {
  return cfg('data_dir').'/av-progress-'.hash('sha256',(string)($_COOKIE['avtom_admin'] ?? '')).'.json';
}
function av_progress_read(): void {
  private_headers();
  $file=av_progress_path();
  $data = !empty($_COOKIE['avtom_admin']) && is_file($file) && filemtime($file)>time()-180
    ? json_decode((string)@file_get_contents($file),true) : null;
  json_out($data ?: []);
}
function av_progress_begin(): void {
  if (empty($_COOKIE['avtom_admin'])) return;
  $file=av_progress_path();
  register_shutdown_function(static function () use ($file) { if (is_file($file)) @unlink($file); });
  $GLOBALS['avito_progress']=static function(string $stage, int $done=0, int $total=0) use ($file) {
    static $previous='', $last=0;
    $time=microtime(true);
    if ($previous===$stage && $done<$total && $time-$last<0.25) return;
    $previous=$stage;
    $last=$time;
    @file_put_contents($file,json_encode(compact('stage','done','total')),LOCK_EX);
  };
  ($GLOBALS['avito_progress'])('Загружаем данные Авито');
}
