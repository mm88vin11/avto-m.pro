<?php
/**
 * Площадки (маркетплейсы) и кнопки «Купить на …».
 * Список площадок ведётся в админке («Товары» → «Маркетплейсы» → «Кнопки площадок»): название, цвет, логотип, порядок, вкл/выкл.
 * Wildberries, Ozon, Авито и Яндекс Маркет заведены сразу; можно добавить любую свою площадку или магазин.
 * Ссылки товара на площадки — таблица product_links; у WB, Ozon и Авито ссылка дублируется в столбцах товара (для подгрузки по API).
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

require_once __DIR__.'/mp_identity.php';

/** Все площадки по порядку: [code => row]. $active — только включённые */
function marketplaces_all($active = false) {
  static $c = null;
  if ($c === null) {
    try { $c = array_column(q_all('SELECT * FROM marketplaces ORDER BY sort, id'), null, 'code'); }
    catch (Throwable $e) { $c = []; }
  }
  return $active ? array_filter($c, fn($m) => (int)$m['active'] === 1) : $c;
}

/** Цвет текста на кнопке: тёмный на светлом фоне, белый на тёмном (контраст WCAG) */
function mp_ink($hex) {
  $hex = ltrim((string)$hex, '#');
  if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
  if (!preg_match('~^[0-9a-f]{6}$~i', $hex)) return '#ffffff';
  $l = [];
  foreach ([0, 2, 4] as $i) { $v = hexdec(substr($hex, $i, 2)) / 255; $l[] = $v <= .03928 ? $v / 12.92 : (($v + .055) / 1.055) ** 2.4; }
  $lum = .2126 * $l[0] + .7152 * $l[1] + .0722 * $l[2];
  return (1.05 / ($lum + .05)) >= 4.5 ? '#ffffff' : '#0d1a2d';
}
function mp_color_ok($c) { return (bool)preg_match('~^#[0-9a-f]{6}$~i', (string)$c); }

/** Ссылки товара: [code => url] — из таблицы, а если её ещё нет — из старых столбцов */
function product_links_load(array &$list) {
  if (!$list) return;
  $ids = implode(',', array_map('intval', array_keys($list)));
  foreach ($list as &$p) {
    $p['links'] = [];
    foreach (['wb','ozon','avito'] as $market) {
      $url=$p[$market.'_url'] ?? '';
      if ($url!=='' && mp_link_ok($url,$market)) $p['links'][$market]=$url;
    }
    $p['market_ids'] = [];
  }
  unset($p);
  try {
    foreach (q_all("SELECT pl.product_id, pl.url, m.code FROM product_links pl JOIN marketplaces m ON m.id = pl.mp_id WHERE pl.product_id IN ($ids)") as $r)
      $list[$r['product_id']]['links'][$r['code']] = $r['url'];
    foreach (q_all("SELECT product_id,market,external_id,shop_id FROM mp_product_ids WHERE retired=0 AND product_id IN ($ids)") as $r) {
      $list[$r['product_id']]['market_ids'][$r['market']] = $r['external_id'];
      if ($r['shop_id']) $list[$r['product_id']]['market_shops'][$r['market']] = (int)$r['shop_id'];
    }
  } catch (Throwable $e) {
    foreach ($list as &$p) foreach (['wb', 'ozon', 'avito'] as $k) if (!empty($p[$k . '_url'])) $p['links'][$k] = $p[$k . '_url'];
    unset($p);
  }
}

/** Ссылки товара (с учётом старых полей, если товар пришёл без 'links') */
function product_links($p) {
  $l = $p['links'] ?? null;
  if ($l === null) { $l = []; foreach (['wb', 'ozon', 'avito'] as $k) if (!empty($p[$k . '_url'])) $l[$k] = $p[$k . '_url']; }
  return $l;
}

function product_market_order($value): array {
  $order=is_string($value) ? json_decode($value,true) : $value;
  if (!is_array($order)) return [];
  $result=[];
  foreach (array_intersect_key($order,marketplaces_all()) as $code=>$rank) {
    if ((is_int($rank) || is_string($rank)) && preg_match('~^[1-9][0-9]?$~D',(string)$rank)) $result[$code]=(int)$rank;
  }
  return $result;
}

/** Кнопки товара: включённые площадки, у которых есть ссылка, по порядку площадок */
function product_mp_list($p) {
  $links = product_links($p);
  $out = [];
  $stores=marketplaces_all(true);
  $order=product_market_order($p['market_order'] ?? null);
  if ($order) uksort($stores,fn($a,$b)=>($order[$a] ?? PHP_INT_MAX)<=>($order[$b] ?? PHP_INT_MAX));
  foreach ($stores as $code => $m) {
    if (empty($links[$code])) continue;
    $logo = mp_logo($m);
    $out[] = ['code' => $code, 'name' => $m['name'], 'color' => $m['color'], 'ink' => mp_ink($m['color']), 'logo' => $logo, 'url' => '/go/' . $code . '/' . (int)$p['id']];
  }
  return $out;
}
function has_mp($p) { return (bool)product_mp_list($p); }

/** Для JS (корзина, сравнение, квиз): [{n, u, c, i, l}] */
function mp_mark($code) {
  return match ($code) {
    'wb','ozon' => asset('img/marketplaces/'.$code.'-wordmark.svg'),
    'ymarket','avito' => asset('img/marketplaces/'.$code.'.svg'),
    default => '',
  };
}

function mp_json($p) { return array_map(fn($m) => ['n' => $m['name'], 's' => mp_short($m['code'], $m['name']), 'u' => BASE . $m['url'], 'c' => $m['color'], 'i' => $m['ink'], 'l' => $m['logo'] ? BASE . $m['logo'] : '', 'k' => $m['code'], 'w' => mp_mark($m['code'])], product_mp_list($p)); }

/** HTML одной кнопки */
/** Короткое название для узких кнопок: WB, Ozon, Авито, Маркет; у своих площадок — первое слово */
function mp_short($code, $name) {
  $k = ['wb' => 'WB', 'ozon' => 'Ozon', 'avito' => 'Авито', 'ymarket' => 'ЯМ'][$code] ?? null;
  if ($k) return $k;
  $w = preg_split('~\s+~u', trim($name))[0] ?? $name;
  return mb_strlen($w) > 9 ? mb_substr($w, 0, 8) . '.' : $w;
}
function mp_logo($marketplace) {
  if ($marketplace['code'] === 'ymarket') return asset('img/marketplaces/ymarket.svg') . '?v=3';
  $custom = !empty($marketplace['logo_id']) ? photo_row($marketplace['logo_id']) : null;
  if ($custom) return img_url($custom,400);
  $code = $marketplace['code'];
  return in_array($code,['wb','ozon','avito','ymarket'],true) ? asset('img/marketplaces/'.$code.'.svg') : '';
}

function marketplace_shop_url_ok($url,$code) {
  if (!mp_link_ok($url,$code) || !filter_var($url,FILTER_VALIDATE_URL)) return false;
  if (!in_array($code,['wb','ozon','avito','ymarket'],true)) return true;
  $path = trim(parse_url($url,PHP_URL_PATH) ?? '','/');
  if ($path==='') return false;
  return !preg_match('~(?:^|/)(?:catalog/\d+|product(?:/|--)|card/|t/|d/|cc/|search(?:/|$))|_\d{6,}/?$~i',$path);
}

function marketplace_shop_links() {
  $urls = setting_raw('shop_urls') ?: [];
  $shops = [];
  foreach (marketplaces_all(true) as $code=>$store) {
    $url = trim((string)($urls[$store['id']] ?? site($code.'_store_url')));
    if ($url==='' && $code==='wb') $url=(string)setting_raw('wb_discovered_shop');
    if (!marketplace_shop_url_ok($url,$code)) continue;
    $shops[] = ['code'=>$code,'name'=>$store['name'],'url'=>$url,'logo'=>mp_logo($store)];
  }
  return $shops;
}

function mp_button($m, $cls = '', $short = false) {
  $ic = $m['logo'] ? '<img class="mp-logo" src="' . h($m['logo']) . '" alt="" width="22" height="22" loading="lazy">' : icon('bag');
  $mark = $short ? mp_mark($m['code']) : '';
  $label = '<span class="mp-l">' . h($m['name']) . '</span><span class="mp-s" aria-hidden="true">' . h(mp_short($m['code'], $m['name'])) . '</span>';
  if ($mark !== '') {
    $text = match($m['code']) {
      'ymarket'=>'<span class="mp-brand-word"><b>ЯМ</b><span>arket</span></span>',
      'avito'=>'<span class="mp-brand-word"><b>A</b><span>vito</span></span>',
      default=>'',
    };
    $ic = '';
    static $wbWordmark;
    $logo = $m['code']==='wb' ? ($wbWordmark ??= file_get_contents(WEB_DIR.'/assets/img/marketplaces/wb-wordmark.svg')) : '';
    if ($logo==='') $logo = '<img src="'.h($mark).'" alt="'.($m['code']==='ozon'?'Ozon':'').'" width="72" height="24" decoding="async">';
    $label = '<span class="mp-wordmark">'.($text ?: $logo).'</span>';
  }
  return '<a class="btn btn-mp ' . ($mark !== '' ? 'btn-mp-wordmark ' : '') . h($cls) . '" style="--mp:' . h($m['color']) . ';--mp-ink:' . h($m['ink']) . '" href="' . h($m['url']) . '" target="_blank" rel="nofollow noopener" data-goal="mp_' . h($m['code']) . '" data-mp="' . h($m['code']) . '" title="Купить на ' . h($m['name']) . '" aria-label="Купить на ' . h($m['name']) . '">' . $ic . $label . '</a>';
}

/** Проверка ссылки: для площадок с доменами — только их адреса; для своих площадок — любой https */
function mp_link_ok($url, $code) {
  if ($url === '') return true;
  $p = parse_url($url);
  if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return false;
  $m = marketplaces_all()[$code] ?? null;
  $doms = $m ? list_split($m['domains'] ?? '') : [];
  if (!$m) return false;
  if (!$doms) return true;
  $host = strtolower($p['host']);
  foreach ($doms as $d) { $d = strtolower(trim($d)); if ($host === $d || str_ends_with($host, '.' . $d)) return true; }
  return false;
}

/** A Market SKU identifies the buyer-facing card, not a legacy product/model route. */
function mp_ymarket_card_url(string $id, string $title): string {
  return 'https://market.yandex.ru/card/'.(substr(slugify($title),0,110) ?: 'tovar').'/'.$id;
}

function mp_market_destination(string $code, string $url, array $product): string {
  if ($code==='ymarket' && !empty($product['market_ids']['ymarket'])
      && preg_match('~^https://market\.yandex\.ru/product/([1-9][0-9]{0,19})/?$~D',$url,$match)) {
    return mp_ymarket_card_url($match[1],$product['name']);
  }
  return $url;
}

/** Change one marketplace slot and its legacy mirror together. */
function mp_link_set(int $id, string $code, string $url): void {
  $market = marketplaces_all()[$code];
  if ($url === '') {
    q('DELETE FROM product_links WHERE product_id=? AND mp_id=?',[$id,$market['id']]);
  } else {
    q('INSERT INTO product_links(product_id,mp_id,url) VALUES(?,?,?)
      ON CONFLICT(product_id,mp_id) DO UPDATE SET url=excluded.url',[$id,$market['id'],$url]);
  }
  if (in_array($code,['wb','ozon','avito'],true)) q("UPDATE products SET {$code}_url=? WHERE id=?",[$url,$id]);
}

function product_links_save($id, array $links) {
  $id = (int)$id;
  $ownsTransaction = !db()->inTransaction();
  if ($ownsTransaction) db()->beginTransaction();
  try {
    foreach (marketplaces_all() as $code => $market) {
      $url = trim((string)($links[$code] ?? ''));
      $old = mp_product_link($id,$code);
      if ($url === $old) continue;
      if ($reason = mp_link_conflict($id,$code,$url)) throw new DomainException($market['name'].' · '.$reason);
      if ($old !== '' && mp_link_key($code,$old) !== mp_link_key($code,$url)) {
        q('UPDATE mp_product_ids SET product_id=NULL,retired=1 WHERE market=? AND product_id=?',[$code,$id]);
      }
      mp_link_set($id,$code,$url);
    }
    if ($ownsTransaction) db()->commit();
  } catch (Throwable $e) {
    if ($ownsTransaction && db()->inTransaction()) db()->rollBack();
    throw $e;
  }
}
