<?php
if (!defined('AVTOM')) exit;

// The long-running request owns the PHP session lock. The polling route reads only
// that session's transient counters. Never expose IDs, errors, payloads or credentials.
function av_progress_path(int $shop): string {
  return cfg('data_dir').'/av-progress-'.hash('sha256',$shop.'|'.(string)($_COOKIE['avtom_admin'] ?? '')).'.json';
}
function av_progress_read(int $shop): void {
  $file=av_progress_path($shop);
  $data = !empty($_COOKIE['avtom_admin']) && is_file($file) && filemtime($file)>time()-180
    ? json_decode((string)@file_get_contents($file),true) : null;
  // No live operation: let the router perform its ordinary session and permission checks.
  if (!isset($data['uid'], $data['version'])) return;
  $u = q_one('SELECT role,permissions FROM users WHERE id=? AND auth_version=? AND active=1', [$data['uid'],$data['version']]);
  private_headers();
  if (!$u || !in_array('avito', admin_user_permissions($u), true)) json_out([], 403);
  json_out(array_intersect_key($data, array_flip(['stage','done','total'])));
}
// Standard hosting often adds a 4 KiB PHP buffer below the URL rewriter.
// Flush both only at complete HTML boundaries, preserving the rewriter for forms.
function av_progress_flush(): void {
  if (ob_list_handlers() === ['default output handler','base_filter']) {
    ob_end_flush();
    ob_flush();
    ob_start('base_filter');
  } elseif (ob_get_level()) ob_flush();
  flush();
}

// Deliver the indicator in the first HTML chunk. Waiting for another HTTP request
// here can stall the parser until the only PHP worker finishes the whole list.
function av_progress_entry_script(): void {
  // The full stylesheet loads after the dialog. Critical styles keep the same
  // geometry on a cold connection, then give way to the regular admin theme.
  ?>
<style>
@layer av-entry {
body.adm {margin:0;background:#f2f4f8;color:#0d1a2d;font:400 16px/1.5 system-ui,sans-serif}
.av-progress-panel {box-sizing:border-box;position:fixed;inset:0;margin:auto;width:min(440px,calc(100% - 32px));max-height:calc(100% - 32px);border:0;border-radius:16px;padding:24px;background:#fff;color:inherit;overflow-wrap:anywhere}
.av-progress-head h2 {margin:0;font-size:20px;line-height:1.3;outline:none}
.av-progress-track progress {display:block;width:100%;height:8px;margin:18px 0 12px;accent-color:#0a5cff}
.av-progress-foot {display:flex;justify-content:space-between;align-items:center;gap:12px;font-size:15px}
.av-progress-foot button {min-height:44px;border:0;border-radius:12px;padding:0 18px;font:inherit;font-weight:650;color:#0a1f4d;background:#e9f0ff;cursor:pointer}
html[data-theme="dark"] body.adm {background:#0b1220;color:#e7edf7}
html[data-theme="dark"] .av-progress-panel {background:#121b2d}
html[data-theme="dark"] .av-progress-foot button {color:#dbe6ff;background:#16264a}
@media(max-width:420px){.av-progress-panel{padding:18px}.av-progress-head h2{font-size:18px}}
}
</style>
<script data-initial><?php
  readfile(WEB_DIR.'/assets/js/avito-progress.js');
  echo '</script>';
}

function av_progress_begin(bool $stream=false): void {
  if (empty($_COOKIE['avtom_admin'])) return;
  $file=av_progress_path(shop_id('avito'));
  $uid=(int)admin_user()['id'];
  $version=(int)admin_user()['auth_version'];
  if (!$stream) register_shutdown_function(static function () use ($file) { if (is_file($file)) @unlink($file); });
  $GLOBALS['avito_progress']=static function(string $stage, int $done=0, int $total=0) use ($file,$uid,$version,$stream) {
    static $previous='', $last=0;
    $time=microtime(true);
    if ($previous===$stage && $done<$total && $time-$last<($stream?0.15:0.25)) return;
    $previous=$stage;
    $last=$time;
    // Initial HTML already has the authorized shop context. Send measured counters
    // inline so a second PHP worker is not needed to display the operation.
    if ($stream) {
      $state=json_encode(compact('stage','done','total'),JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
      echo '<script>window.avProgress?.update?.('.$state.')</script>';
      av_progress_flush();
      return;
    }
    @file_put_contents($file,json_encode(compact('stage','done','total','uid','version')),LOCK_EX);
  };
  if (!$stream) ($GLOBALS['avito_progress'])('Загружаем данные Авито');
}
