<?php
if (!defined('AVTOM')) exit;

const PRODUCT_CORE_SPECS = [
  '_sku'=>'Артикул','_brand'=>'Бренд','_category'=>'Категория','_fit'=>'Применимость','_kit'=>'В комплекте',
];

const PRODUCT_VEHICLE_MODEL = 'vehicle-model';
const PRODUCT_VEHICLE_MAKE = 'vehicle-make';
const PRODUCT_DIMENSIONS = [
  'package-length'=>['Длина упаковки','см'],
  'package-height'=>['Высота упаковки','см'],
  'package-width'=>['Ширина упаковки','см'],
  'package-weight'=>['Вес с упаковкой','кг'],
  'product-weight'=>['Вес без упаковки','кг'],
];

function product_dimension_attribute(string $label): ?array {
  $key=product_spec_label_key($label);
  if (preg_match('~^(длина|высота|ширина)(?:упаковки|вупаковке)(см|мм|м)?$~uD',$key,$m)) {
    $code=['длина'=>'package-length','высота'=>'package-height','ширина'=>'package-width'][$m[1]];
    return [$code,$m[2] ?? 'см'];
  }
  if (preg_match('~^(?:вес|масса)(?:товара|изделия)?(супаковкой|вупаковке|брутто|безупаковки|нетто)(кг|г)?$~uD',$key,$m)) {
    return [in_array($m[1],['безупаковки','нетто'],true) ? 'product-weight' : 'package-weight',$m[2] ?? 'кг'];
  }
  if (preg_match('~^(?:вес|масса)(?:товара|изделия)(кг|г)$~uD',$key,$m)) return ['product-weight',$m[1]];
  return null;
}

function product_dimension_amount($raw,string $unit): ?float {
  if (!is_string($raw) && !is_int($raw) && !is_float($raw)) return null;
  if (!preg_match('~^\s*(\d+(?:[.,]\d+)?)\s*(см|мм|кг|г|м)?\s*$~uiD',(string)$raw,$m)) return null;
  $factor=match (mb_strtolower($m[2] ?? $unit)) {'мм'=>0.1,'м'=>100,'г'=>0.001,default=>1};
  $amount=(float)str_replace(',','.',$m[1])*$factor;
  return is_finite($amount) && $amount>0 ? round($amount,6) : null;
}

function product_dimension_values(array $values): array {
  $dimensions=[];
  $fields=product_spec_fields();
  foreach ($values as $code=>$value) {
    if (isset(PRODUCT_DIMENSIONS[$code])) continue;
    $field=$fields[$code] ?? null;
    if (!$field || !($dimension=product_dimension_attribute($field['name']))) continue;
    [$key,$unit]=$dimension;
    $dimensions[$key] ??= product_dimension_amount($value,$field['unit'] ?: $unit);
  }
  foreach (PRODUCT_DIMENSIONS as $code=>[$label,$unit]) {
    if ($amount=product_dimension_amount($values[$code] ?? null,$unit)) $dimensions[$code]=$amount;
  }
  return array_filter($dimensions);
}

function product_dimension_specs(array $product): array {
  $values=product_dimension_values($product['attrs'] ?? []);
  $specs=[];
  $fields=product_category_rules((int)($product['category_id'] ?? 0))['fields'] ?? [];
  foreach (PRODUCT_DIMENSIONS as $code=>[$label,$unit]) {
    $rule=$fields[product_spec_identity($code)] ?? [];
    if (!empty($rule['hidden'])) continue;
    if (($rule['value'] ?? '')!=='') {
      $specs[$code]=[$rule['name'] ?: $label,$rule['value']];
    } elseif (isset($values[$code])) {
      $number=rtrim(rtrim(number_format($values[$code],6,',',' '),'0'),',');
      $specs[$code]=[($rule['name'] ?? '') ?: $label,$number.' '.$unit];
    }
  }
  uksort($specs,fn($a,$b)=>($fields[product_spec_identity($a)]['position'] ?? PHP_INT_MAX) <=> ($fields[product_spec_identity($b)]['position'] ?? PHP_INT_MAX));
  return $specs;
}

function product_spec_fields(bool $refresh = false): array {
  static $fields;
  if ($refresh) $fields = null;
  return $fields ??= array_column(attributes_all(),null,'code');
}

function product_vehicle_model_label(string $label): bool {
  return in_array(product_spec_label_key($label),['модель','модельавтомобиля'],true);
}

function product_spec_selection($value): ?array {
  if (is_string($value)) $value=json_decode($value,true);
  if (!is_array($value)) return null;
  $fields=product_spec_fields();
  $selected=[];
  foreach ($value as $code) {
    if (!is_string($code)) continue;
    if (isset(PRODUCT_CORE_SPECS[$code])) $selected[$code]=$code;
    elseif (isset($fields[$code])) {
      $key=match (true) {
        product_vehicle_model_label($fields[$code]['name']) => PRODUCT_VEHICLE_MODEL,
        product_spec_key($fields[$code])===PRODUCT_VEHICLE_MAKE => PRODUCT_VEHICLE_MAKE,
        default=>$code,
      };
      $selected[$key]=$key;
    }
  }
  return array_values($selected);
}

function product_vehicle_models(array $values): string {
  $manual=trim((string)($values[PRODUCT_VEHICLE_MODEL] ?? ''));
  if ($manual!=='') return $manual;
  $named=$generic=[];
  foreach (product_spec_fields() as $code=>$field) {
    if (!isset($values[$code]) || !product_vehicle_model_label($field['name'])) continue;
    foreach (list_split((string)$values[$code]) as $model) {
      $key=norm_code($model);
      if ($key==='') continue;
      if (product_spec_label_key($field['name'])==='модель') $generic[$key] ??= $model;
      else $named[$key] ??= $model;
    }
  }
  return implode(', ',array_values($named+$generic));
}

function product_spec_label_key(string $name): string {
  return norm_code(str_replace(['ё','Ё'],['е','Е'],$name));
}

function product_spec_key(array $attribute): string {
  $code = $attribute['code'];
  $label = product_spec_label_key($attribute['name']);
  if ($code === 'force' || preg_match('~^(?:сила|усилие|выталкивающаясила|подталкивающаясила|подъемнаясила)(?:выталкивания|подъема|упора)?(?:н|n)?$~uD',$label)) return 'force';
  return match (true) {
    (bool)preg_match('~^страна(?:изготовления|изготовитель|производства|производитель|происхождения)?$~uD',$label) => 'country',
    in_array($label,['бренд','производитель','торговаямарка'],true) => 'builtin-brand',
    in_array($label,['комплектация','вкомплекте','составкомплекта'],true) => 'builtin-kit',
    product_vehicle_model_label($attribute['name']) => PRODUCT_VEHICLE_MODEL,
    in_array($label,['маркаавтомобиля','маркаавто','маркамашины','брендавтомобиля'],true) => PRODUCT_VEHICLE_MAKE,
    in_array($label,['применимость','совместимость'],true) => 'fit',
    in_array($label,['материал','материализделия','материалтовара'],true) => 'material',
    in_array($label,['цвет','цветтовара','цветизделия'],true) => 'color',
    in_array($label,['количество','количествоединицвтоваре','единицводномтоваре','количествовнаборе','количествовкомплекте','количествоштук','количествовупаковкешт','количествопредметоввупаковкешт'],true) => 'quantity',
    in_array($label,['видкрепежа','видкрепления','типкрепления'],true) => 'mount',
    in_array($label,['внешнийдиаметрмм','диаметрвнешниймм','наружныйдиаметрмм'],true) => 'outer-diameter',
    (bool)preg_match('~^(длина|ширина|высота|глубина)(?:предмета|изделия)?(?:мм)?$~uD',$label) => preg_replace('~(?:предмета|изделия)?мм$|(?:предмета|изделия)$~u','',$label),
    default=>$label,
  };
}

function product_spec_internal(array $attribute): bool {
  $label = product_spec_label_key($attribute['name']);
  return product_trade_code_group($attribute) !== null || (bool)preg_match('~(?:объедин|тнвэд|тнвед|tnved|(?:^|код)еаэс|(?:^|code)eaeu|^eas$|окпд|штрихкод|баркод|^ндс|ставкандс|кодтовара|кодпродавца|кодмаркировки|^артикул|партномерартикулпроизводителя|^sku|^ean|^id$|внутреннийкод|кодмодели|хештег|^аннотация$|^название(?:группы|товара)?$|дата.*(?:декларац|сертификат)|срок.*(?:декларац|сертификат)|^ссылка.*(?:декларац|сертификат)|^номер.*(?:декларац|сертификат)|^кратностьпокупки|^минимальноеколичествооптом|^количествозаводскихупаковок|^формаупаковки|^вессупаковкой|^хрупкость|^классопасноститовара|^[oо][eеэ][mм](?:номер)?$|^оригинальн.*номер|^альтернативныеартикулы)~u',$label);
}

function product_public_description(string $text): string {
  $seen=[];
  $result=[];
  foreach (preg_split('~\R~u',$text) ?: [] as $line) {
    $entry=trim($line);
    if ($entry==='') { $result[]=$line; continue; }
    if (preg_match('~^(?:[-*]\s+)?\*{0,2}([^:：]{1,75})[：:]~u',$entry,$match)
        && product_spec_internal(['name'=>$match[1]])) continue;
    $key=preg_replace('~\s+~u',' ',mb_strtolower($entry));
    if (isset($seen[$key])) continue;
    $seen[$key]=true;
    $result[]=$line;
  }
  return trim(implode("\n",$result));
}

function product_category_rules(int $id): array {
  return $id ? (array)setting_raw('category_characteristics.'.$id) : [];
}

function product_category_spec_selection(int $categoryId): ?array {
  return $categoryId ? product_spec_selection(setting_raw('category_specs.'.$categoryId)) : null;
}

function product_spec_identity(string $code): string {
  $field=product_spec_fields()[$code] ?? null;
  return !$field || isset(PRODUCT_TRADE_CODES[$code]) ? $code : product_spec_key($field);
}

function product_prioritize_specs(array $codes,array $order): array {
  $priority=[];
  foreach ($order as $position=>$code) $priority[product_spec_identity($code)] ??= $position;
  usort($codes,fn($a,$b)=>($priority[product_spec_identity($a)] ?? PHP_INT_MAX) <=> ($priority[product_spec_identity($b)] ?? PHP_INT_MAX));
  return $codes;
}

/** Ordered visible values; an empty individual selection is a saved choice. */
function product_public_specs(array $product, ?array $resolution=null): array {
  $fields=product_spec_fields();
  $values=$product['attrs'] ?? [];
  $rules=product_category_rules((int)($product['category_id'] ?? 0));
  $categoryFields=product_category_spec_selection((int)($product['category_id'] ?? 0));
  $core=array_filter([
    '_sku'=>$product['sku'] ?? '', '_brand'=>$product['brand_id'] ?? 0,
    '_category'=>$product['category_id'] ?? 0,
    '_fit'=>$product['public_fit'] ?? (!empty($product['compat']) || (bool)catalog_product_inferred_models($product)),
    '_kit'=>$product['kit'] ?? '',
  ]);
  $coreDefaults=array_values(array_intersect(array_keys(PRODUCT_CORE_SPECS),array_keys($core)));
  $keys=array_values(array_unique(array_merge($coreDefaults,product_spec_selection(array_keys($values)) ?? [],PRODUCT_REQUIRED_CODES)));
  $overrides=array_column(array_filter($rules['fields'] ?? [],fn($row)=>$row['value']!==''),'code');
  $keys=array_values(array_unique(array_merge($keys,$overrides)));
  $order=array_keys($rules['fields'] ?? []);
  if (!$order) $order=$categoryFields ?? [];
  $keys=product_prioritize_specs($keys,$order);
  $resolution ??= product_trade_resolution($product);
  $tradeValues=$resolution['fields'];
  $seen=[];
  if (in_array('_brand',$keys,true) && isset($core['_brand'])) $seen['builtin-brand']=true;
  if (in_array('_kit',$keys,true) && isset($core['_kit'])) $seen['builtin-kit']=true;
  if (in_array('_fit',$keys,true) && isset($core['_fit'])) $seen['fit']=true;
  $populated=[];
  foreach ($values as $code=>$value) {
    $field=$fields[$code] ?? null;
    if ($field && $value!==null && trim((string)$value)!=='') $populated[product_spec_key($field)] ??= $code;
  }
  $public = [];
  foreach ($keys as $code) {
    if (!empty($rules['fields'][product_spec_identity($code)]['hidden'])) continue;
    if ($code==='trade-seller-code') continue;
    $override=$rules['fields'][product_spec_identity($code)]['value'] ?? '';
    if (isset(PRODUCT_TRADE_CODES[$code])) {
      if (isset(PRODUCT_CLASSIFICATION_FIELDS[$code])) {
        if (($tradeValues[$code] ?? '')==='Не требуется') continue;
      } elseif ($override!=='') $tradeValues[$code]=$override;
      if (isset($tradeValues[$code])) $public[$code] = [PRODUCT_TRADE_CODES[$code], $tradeValues[$code]];
      continue;
    }
    if (isset(PRODUCT_CORE_SPECS[$code])) {
      if (isset($core[$code])) $public[$code] = [PRODUCT_CORE_SPECS[$code], ''];
      continue;
    }
    if (in_array($code,[PRODUCT_VEHICLE_MODEL,PRODUCT_VEHICLE_MAKE],true)) {
      $isModel=$code===PRODUCT_VEHICLE_MODEL;
      $make=trim((string)($values[$code] ?? ''));
      $value=$isModel ? product_vehicle_models($values) : ($make!=='' ? $make : trim((string)($values[$populated[$code] ?? ''] ?? '')));
      if ($value==='' && !empty($product['compat'])) {
        $value=implode('; ',array_unique(array_filter(array_column($product['compat'],$isModel ? 'model_name' : 'make_name'))));
      }
      if ($override!=='') $value=$override;
      if ($value!=='') $public[$code]=[$isModel ? 'Модель автомобиля' : 'Марка автомобиля',$value];
      continue;
    }
    $field=$fields[$code] ?? null;
    if (!$field || isset(PRODUCT_DIMENSIONS[$code]) || product_dimension_attribute($field['name']) || product_spec_internal($field)) continue;
    $value=$override!=='' ? $override : ($values[$code] ?? null);
    if ($value===null || trim((string)$value)==='') {
      $alias=$populated[product_spec_key($field)] ?? null;
      if (!$alias) continue;
      $field=$fields[$alias];
      $value=$values[$alias];
    }
    $key = product_spec_key($field);
    if (isset($seen[$key])) continue;
    $seen[$key]=true;
    $name = match ($key) {
      'country'=>'Страна производства', 'material'=>'Материал', 'color'=>'Цвет',
      'quantity'=>'Количество в комплекте', 'mount'=>'Тип крепления',
      'force'=>$value !== null && $field['type'] === 'number' ? 'Выталкивающая сила'.($field['unit'] ? ', '.$field['unit'] : '') : 'Выталкивающая сила',
      default=>attr_name($field),
    };
    $public[$code] = [$name,$override!=='' ? $override : attr_value($field,$value)];
  }
  foreach ($rules['custom'] ?? [] as $key=>$row) {
    if (isset(PRODUCT_CLASSIFICATION_FIELDS[product_trade_code_group(['name'=>$row['name']])])) continue;
    if (empty($row['hidden']) && $row['value']!=='' && !isset($seen[product_spec_label_key($row['name'])]))
      $public[$key]=[$row['name'],$row['value']];
  }
  foreach ($public as $code=>&$entry) {
    $row=$rules['fields'][product_spec_identity($code)] ?? [];
    if (isset(PRODUCT_CLASSIFICATION_FIELDS[$code])) continue;
    if (!empty($row['name']) && !isset(PRODUCT_CORE_SPECS[$code])
        && !isset(PRODUCT_CLASSIFICATION_FIELDS[product_trade_code_group(['name'=>$row['name']])])) $entry[0]=$row['name'];
    if (($row['value'] ?? '')!=='' && !isset(PRODUCT_CORE_SPECS[$code])) $entry[1]=$row['value'];
  }
  unset($entry);
  $rank=($rules['fields'] ?? [])+($rules['custom'] ?? []);
  uksort($public,fn($a,$b)=>(int)($rank[product_spec_identity($a)]['position'] ?? PHP_INT_MAX)
    <=>(int)($rank[product_spec_identity($b)]['position'] ?? PHP_INT_MAX));
  return $public;
}

const PRODUCT_REQUIRED_CODES = ['trade-ean','trade-tnved','trade-okpd2'];
const PRODUCT_TRADE_CODES = [
  'trade-tnved'=>'ТН ВЭД ЕАЭС','trade-okpd2'=>'ОКПД 2','trade-seller-code'=>'Код продавца','trade-ean'=>'EAN / штрихкод',
];
const PRODUCT_TRADE_CODE_LIMIT = 500;
const PRODUCT_CLASSIFICATION_FIELDS = ['trade-tnved'=>'TNVED','trade-okpd2'=>'OKPD2'];

/** Use the same seller binding, owner decision and conflict checks as the XML.
 * A known half of a pair remains visible, even when the pair is not publishable. */
function product_trade_resolution(array $product): array {
  $result=avito_codes($product+['id'=>0,'sku'=>'']);
  $fields=product_trade_code_values($product['attrs'] ?? []);
  foreach (PRODUCT_CLASSIFICATION_FIELDS as $code=>$kind) {
    unset($fields[$code]);
    if (isset($result['values'][$kind])) $fields[$code]=$result['values'][$kind];
  }
  return $result+['fields'=>$fields];
}

function product_trade_code_group(array $attribute): ?string {
  if (isset(PRODUCT_TRADE_CODES[$attribute['code'] ?? ''])) return $attribute['code'];
  $key=product_spec_label_key($attribute['name']);
  return match (true) {
    (bool)preg_match('~тнв[еэ]д|tnved|^(?:код)?еаэс$|^eas$~u',$key) => 'trade-tnved',
    (bool)preg_match('~окпд2?|okpd2?~u',$key) => 'trade-okpd2',
    in_array($key,['кодпродавца','внутреннийкод','кодтовара'],true) => 'trade-seller-code',
    $key==='eanштрихкод' || (bool)preg_match('~^(?:код)?(?:ean(?:8|13)?|gtin(?:8|12|13|14)?|штрихкод(?:товара|ean(?:8|13)?)?|баркод(?:товара)?|barcode)$~uD',$key) => 'trade-ean',
    default=>null,
  };
}

function product_trade_code_values(array $values): array {
  static $groupsByCode;
  $groupsByCode ??= array_map('product_trade_code_group',product_spec_fields());
  $aliases=[];
  $canonical=[];
  foreach ($values as $code=>$raw) {
    $group=isset(PRODUCT_TRADE_CODES[$code]) ? $code : ($groupsByCode[$code] ?? null);
    $value=trim((string)$raw);
    if (!$group || $value==='') continue;
    if ($code===$group) $canonical[$group]=$value;
    else $aliases[$group] ??= $value;
  }
  return $canonical+$aliases;
}
