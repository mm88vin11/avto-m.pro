<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/lib/bootstrap.php';
require APP_DIR.'/lib/marketplace.php';
$lock = fopen(cfg('data_dir').'/mp-prices.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;
try {
  shop_run('mp',static function() {
  $errors = [];
  mp_refresh_prices(mp_api_settings(), $errors);
  setting_save('mp_prices_last_run', ['at'=>time(), 'errors'=>$errors]);
  });
} finally {
  fclose($lock);
}
