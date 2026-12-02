<?php
if (!defined('AVTOM')) exit;

function wb_reference_price(array $snapshots, string $sku): ?float {
  $snapshot = $snapshots['wb'] ?? [];
  if (($snapshot['at'] ?? 0) <= time() - 172800) return null;
  $price = (float)($snapshot['items'][$sku]['current'] ?? 0);
  return $price > 0 ? $price : null;
}

function wb_discount_value(string $value): float {
  $value = num_clean($value);
  if (!preg_match('~^\d{1,2}(?:\.\d{1,2})?$~D', $value) || (float)$value > 99) {
    throw new DomainException('Укажите скидку от 0 до 99%.');
  }
  return (float)$value;
}

function wb_discount_rules(): array {
  $rules = [];
  foreach (q_all("SELECT substr(key,13) AS id,value FROM settings WHERE key GLOB 'wb_discount.*'") as $row) {
    $rules[(int)$row['id']] = json_decode($row['value'], true);
  }
  return $rules;
}

function wb_site_price(?float $base, $discount): ?array {
  if ($base === null || !is_numeric($discount)) return null;
  return ['base'=>$base,'current'=>max(0.01,round($base * (1-(float)$discount/100),2)), 'discount'=>(float)$discount];
}
