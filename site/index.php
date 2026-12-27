<?php
/** AVTO-M · единая точка входа: витрина, API, служебные файлы и панель управления. */
require_once __DIR__ . '/app/lib/bootstrap.php';
require APP_DIR . '/lib/render.php';
ob_start('base_filter'); // сайт в подпапке: адреса от корня получают подпапку (в корне домена ничего не меняет)

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($path !== '/' && substr($path, -1) === '/') redirect(rtrim($path, '/') . (($qs = $_SERVER['QUERY_STRING'] ?? '') ? '?' . $qs : ''), 301);
if (preg_match('~//|\.\.~', $path)) not_found();
$seg = array_values(array_filter(explode('/', $path), 'strlen'));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
  if (($seg[0] ?? '') === 'admin') { require APP_DIR . '/admin/router.php'; exit; }
  if (in_array($seg[0]??'', ['account','checkout','payment-notification','shipping-notification'],true)) {
    require APP_DIR.'/commerce/public.php'; exit;
  }
  if (($seg[0] ?? '') === 'api') { $GLOBALS['public_catalog_cache']=!preview_mode(); require APP_DIR . '/lib/api.php'; api_route($seg[1] ?? '', $method); exit; }

  $GLOBALS['public_catalog_cache']=!preview_mode();
  site_headers();
  switch ($seg[0] ?? '') {
    case '': page('home'); break;
    case 'catalog':
      if (count($seg) === 1) page('catalog');
      elseif (count($seg) === 2 && ($cat = category_by_slug($seg[1]))) page('catalog', ['cat' => $cat]);
      else not_found();
      break;
    case 'product':
      $editRequested = (count($seg)===3 && $seg[2]==='admin') ||
        (count($seg)===2 && preg_match('~/admin/?$~D',$_SERVER['QUERY_STRING'] ?? ''));
      if ($editRequested && in_array($method,['GET','HEAD'],true) &&
          ($editId=q_val('SELECT id FROM products WHERE slug=? AND published=1',[$seg[1]]))) {
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        redirect('/admin/products/'.(int)$editId);
      }
      if (count($seg) === 2 && ($p = product_by_slug($seg[1]))) page('product', ['p' => $p]);
      else not_found();
      break;
    case 'brand':
      $b = count($seg) === 2 ? q_one('SELECT * FROM brands WHERE slug = ? AND published = 1', [$seg[1]]) : null;
      $b ? page('brand', ['b' => $b]) : not_found();
      break;
    case 'avto':
      if (count($seg) === 1) page('cars');
      elseif (count($seg) === 2 && ($mk = car_tree_find($seg[1]))) page('cars', ['make' => $mk]);
      elseif (count($seg) === 3 && ($m = car_tree_find($seg[1], $seg[2]))) page('car', ['make' => $m['make'], 'model' => $m['model']]);
      else not_found();
      break;
    case 'podbor': count($seg) === 1 ? page('pick') : not_found(); break;
    case 'search': page('search'); break;
    case 'cart': page('cart'); break;
    case 'compare': page('compare'); break;
    case 'about': page('about'); break;
    case 'partners': page('partners'); break;
    case 'contact-map': require APP_DIR.'/views/contact_map.php'; break;
    case 'contacts': page('contacts'); break;
    case 'how-to-buy': page('howto'); break;
    case 'novosti':
      if (count($seg) === 1) page('news');
      elseif (count($seg) === 2 && ($n = news_by_slug($seg[1]))) page('news', ['n' => $n]);
      else not_found();
      break;
    case 'podderzhka': count($seg) === 1 ? page('support') : not_found(); break;
    case 'karta-sajta': page('sitemap'); break;
    case 'legal':
      $map = ['privacy' => 'legal_privacy', 'consent' => 'legal_consent', 'cookies' => 'legal_cookies', 'terms' => 'legal_terms'];
      (count($seg) === 2 && isset($map[$seg[1]])) ? page('legal', ['key' => $map[$seg[1]], 'slug' => $seg[1]]) : not_found();
      break;
    case 'go':
      // переход на маркетплейс: считаем клик (без персональных данных) и уводим на карточку
      $mp = $seg[1] ?? ''; $id = (int)($seg[2] ?? 0);
      $p = products_all()[$id] ?? null;
      $mps = marketplaces_all(true);
      $url = $p && isset($mps[$mp]) ? (string)(product_links($p)[$mp] ?? '') : '';
      if (!$url || !mp_link_ok($url, $mp)) not_found();
      if (!preg_match('~bot|crawl|spider|preview~i', $_SERVER['HTTP_USER_AGENT'] ?? '')) {
        try { q('INSERT INTO clicks (day, product_id, mp, n) VALUES (?, ?, ?, 1) ON CONFLICT(day, product_id, mp) DO UPDATE SET n = n + 1', [date('Y-m-d'), $id, $mp]); } catch (Throwable $e) {}
      }
      header('X-Robots-Tag: noindex, nofollow');
      redirect(mp_tagged(mp_market_destination($mp,$url,$p)), 302);
    case 'avito': avito_route($seg); break; // файл автозагрузки и фото для Авито
    case 'share':
      if (count($seg)!==2) not_found();
      social_photo_response($seg[1],$method);
      break;
    case 'robots.txt': require APP_DIR . '/lib/seo_files.php'; robots_txt(); break;
    case 'sitemap.xml': require APP_DIR . '/lib/seo_files.php'; sitemap_xml(); break;
    case 'site.webmanifest': require APP_DIR . '/lib/seo_files.php'; webmanifest(); break;
    case 'cron':
      if (cfg('cron_key') && hash_equals((string)cfg('cron_key'), (string)($_GET['key'] ?? ''))) {
        $cronGuard=fopen(cfg('data_dir').'/market-jobs.lock','c');
        if (!$cronGuard || !flock($cronGuard,LOCK_EX|LOCK_NB)) { echo 'already running'; break; }
        $b = backup_auto(); echo $b ? "backup: $b" : 'ok';
        // подгрузка с маркетплейсов раз в сутки, если включена в «Товары → Маркетплейсы»
        header('Content-Type: text/plain; charset=utf-8');
        require_once APP_DIR . '/lib/mp_content.php';
        echo "\n".mp_run_shops();
        shop_run('mp', static function() {
        $mc = mp_api_settings(); $ml = setting_raw('mp_api_last');
        try {
          if ($mc['auto'] === '1' && (!$ml || strtotime($ml['at']) < time() - 20 * 3600)) { $r = mp_sync(false, 'Автоподгрузка'); echo "\nmarketplaces: " . count($r['changed']) . ' updated' . ($r['errors'] ? ', errors: ' . implode('; ', $r['errors']) : ''); }
        } catch (Throwable $e) { log_err('marketplaces cron: ' . $e->getMessage()); echo "\nmarketplaces: error"; }
        });
        try { require_once APP_DIR.'/lib/photo_scan.php'; $scan=gallery_scan_pending(120,[],15); echo "\nphoto scan: ".($scan['ready']??0); }
        catch(Throwable $e){ log_err('photo scan cron: '.$e->getMessage()); }
        echo "\n" . shop_run('avito','avito_cron'); // Авито: файл, фото, статусы, запуск загрузки
      }
      else not_found();
      break;
    default: not_found();
  }
} catch (Throwable $e) {
  log_err($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
  if (!headers_sent()) http_response_code(500);
  if (cfg('dev')) echo '<pre>' . h($e) . '</pre>';
  else readfile(__DIR__ . '/assets/500.html');
}
