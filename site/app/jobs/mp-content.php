<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once APP_DIR . '/lib/mp_content.php';
if (in_array('--enable-auto', $argv, true)) setting_save('mp_content_auto', true);
backup_auto();
$last = setting_raw('mp_content_last');
$requested = setting_raw('mp_content_requested');
if (!$requested && setting_raw('mp_content_auto') === false) exit;
if (!$requested && isset($last['catalog_import']) && strtotime($last['at']) > time() - 86400) exit;
$report = mp_import_content();
if ($requested && $report['status'] !== 'busy') q('DELETE FROM settings WHERE key=? AND value=?', ['mp_content_requested', json_encode($requested)]);
