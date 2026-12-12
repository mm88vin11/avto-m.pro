<?php
if (!defined('AVTOM')) exit;

function product_attention_reasons(array $product): array {
  $issues = [];
  if (trim($product['sku'] ?? '') === '') $issues['sku'] = 'Укажите артикул товара.';
  if (empty($product['category_id'])) $issues['category'] = 'Выберите категорию товара.';
  if (empty($product['photos'])) $issues['photo'] = 'Добавьте фото или обновите карточку через импорт.';
  if (trim($product['description'] ?? '') === '') $issues['description'] = 'Заполните описание или обновите карточку через импорт.';
  if (empty($product['site_offer']['current'])) $issues['price'] = 'Укажите цену или проверьте выбранный источник цены.';
  if (!empty($product['market_ids']['wb']) || !empty($product['links']['wb'])) {
    if (empty(product_trade_code_values($product['attrs'])['trade-ean'])) {
      $issues['ean'] = 'Добавьте EAN / штрихкод или проверьте его в карточке Wildberries.';
    }
  }
  $rules = product_category_rules((int)($product['category_id'] ?? 0));
  if (empty($rules['cert_exempt']) && empty($product['cert_no']) && product_certificate_url($product) !== '') {
    $issues['certificate'] = 'Укажите номер сертификата или декларации для добавленной ссылки.';
  }
  return $issues;
}

function product_attention_list(): array {
  require_once __DIR__.'/list-cache.php';
  return admin_list_cache('attention', '', 'product_attention_build');
}

function product_attention_build(): array {
  $dismissed = [];
  foreach (q_all("SELECT key, value FROM settings WHERE key GLOB 'product_attention.*'") as $row) {
    $dismissed[(int)substr($row['key'],18)] = (array)json_decode($row['value'],true);
  }
  $attention = [];
  foreach (products_all(true, compatibility: false) as $id => $product) {
    $issues = array_diff_key(product_attention_reasons($product),$dismissed[$id] ?? []);
    if ($issues) $attention[$id] = $issues;
  }
  return $attention;
}
