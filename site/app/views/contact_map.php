<?php
if (!defined('AVTOM')) exit;
$config=site();
$key=$config['map_api_key'];
$coordinates=contact_map_coordinates($config);
if (!$key || !$coordinates) { not_found(); return; }
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://api-maps.yandex.ru https://*.maps.yandex.net https://yastatic.net; img-src 'self' data: https://*.yandex.ru https://*.yandex.net https://yastatic.net; style-src 'self' 'unsafe-inline'; connect-src https://*.yandex.ru https://*.yandex.net; frame-ancestors 'self'; object-src 'none'; base-uri 'none'");
header('X-Robots-Tag: noindex');
?><!doctype html><html lang="ru"><meta charset="utf-8"><title>Адрес AVTO-M</title><style>html,body,#map{height:100%;margin:0}body{font:16px system-ui}</style><div id="map" data-address="<?= h($config['address']) ?>" data-center="<?= h(json_encode($coordinates)) ?>"><?= h(site('address')) ?></div><script src="https://api-maps.yandex.ru/2.1/?lang=ru_RU&amp;apikey=<?= rawurlencode($key) ?>"></script><script src="/assets/js/contact-map.js"></script></html>
