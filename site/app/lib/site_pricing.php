<?php
if (!defined('AVTOM')) exit;

function mp_reference_price(array $snapshots, string $sku, string $source): ?float {
  $snapshot = $snapshots[$source] ?? [];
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

function mp_discount_rules(): array {
  $rules = [];
  foreach (q_all("SELECT key,value FROM settings WHERE key GLOB 'wb_discount.*' OR key GLOB 'mp_discount.*' ORDER BY key DESC") as $row) {
    [$prefix,$id] = explode('.',$row['key'],2);
    $value = json_decode($row['value'], true);
    $rules[(int)$id] = $prefix==='wb_discount' && is_numeric($value) ? ['source'=>'wb','percent'=>$value] : $value;
  }
  return $rules;
}

function mp_discount_default() {
  $rule = setting_raw('mp_discount_default');
  if ($rule !== null) return $rule;
  $legacy = setting_raw('wb_discount_default');
  return is_numeric($legacy) ? ['source'=>'wb','percent'=>$legacy] : null;
}

function mp_manual_price_rows(array $ids): array {
  if (!$ids) return [];
  $keys = array_map(fn($id) => 'mp_prices.'.(int)$id,$ids);
  $rows = [];
  foreach (array_chunk($keys,400) as $chunk) {
    $params = implode(',',array_fill(0,count($chunk),'?'));
    foreach (q_all("SELECT substr(key,11) AS id,value FROM settings WHERE key IN ($params)",$chunk) as $row) {
      $rows[(int)$row['id']] = json_decode($row['value'],true) ?: [];
    }
  }
  return $rows;
}

function mp_effective_price($snapshots,$sku,$source,array $manual): ?float {
  $price = $manual[$source]['current'] ?? null;
  return $price !== null ? (float)$price : mp_reference_price($snapshots,$sku,$source);
}

function mp_site_offer($snapshots,$sku,$rule,$manual): ?array {
  if ($rule === false) return null;
  $prices = [];
  foreach (array_unique(array_merge(array_keys($snapshots),array_keys($manual))) as $source) {
    $value = mp_effective_price($snapshots,$sku,$source,$manual);
    if ($value > 0) $prices[] = $value;
  }
  if (!$prices) return null;
  sort($prices,SORT_NUMERIC);
  $n=count($prices);
  $base=($prices[intdiv($n-1,2)] + $prices[intdiv($n,2)])/2;
  $percent=(float)($rule['percent'] ?? 0);
  return ['raw'=>$base,'base'=>(int)ceil($base),'current'=>(int)ceil(round($base*(1-$percent/100),8)), 'discount'=>$percent,'source'=>'median'];
}
