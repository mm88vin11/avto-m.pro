<?php
if (!defined('AVTOM')) exit;

function a_product_spec_meta(): array {
  static $meta;
  if (isset($meta)) return $meta;
  $attrs = [];
  foreach (attributes_all() as $at) {
    if (product_spec_internal($at) || product_dimension_attribute($at['name'])
        || (product_vehicle_model_label($at['name']) && $at['code']!==PRODUCT_VEHICLE_MODEL)
        || (product_spec_key($at)===PRODUCT_VEHICLE_MAKE && $at['code']!==PRODUCT_VEHICLE_MAKE)) continue;
    $attrs[$at['code']] = ['label'=>$at['name'].($at['unit'] ? ', '.$at['unit'] : ''),'number'=>$at['type']==='number'];
  }
  $custom = [];
  foreach (q_all("SELECT key,value FROM settings WHERE key GLOB 'category_specs.*'") as $row) {
    $configured = product_spec_selection($row['value']);
    if (is_array($configured)) $custom[(int)substr($row['key'],15)] = array_values(array_intersect($configured,array_keys($attrs)));
  }
  $usage = [];
  foreach (q_all('SELECT p.category_id,a.code,COUNT(*) AS n FROM product_attrs pa JOIN products p ON p.id=pa.product_id JOIN attributes a ON a.id=pa.attribute_id WHERE p.category_id IS NOT NULL GROUP BY p.category_id,a.code ORDER BY n DESC,a.sort,a.id') as $row) {
    $code=(product_spec_selection([$row['code']]) ?? [])[0] ?? $row['code'];
    $usage[$row['category_id']][$code]=max($usage[$row['category_id']][$code] ?? 0,(int)$row['n']);
  }
  $counts = array_column(q_all('SELECT category_id,COUNT(*) AS n FROM products WHERE category_id IS NOT NULL GROUP BY category_id'),'n','category_id');
  $suggested = [];
  foreach (categories_all(false) as $cat) {
    $id = (int)$cat['id'];
    $label = mb_strtolower($cat['name']);
    $base = match (true) {
      (bool)preg_match('~упор|амортизатор кузов~u',$label) => ['force','length','stroke','body_d','rod_d','place'],
      (bool)preg_match('~бач[еок]|бачк|резервуар~u',$label) => str_contains($label,'крышк') ? ['place'] : ['volume','place'],
      (bool)preg_match('~колодк|диск тормозн|тормозные диск|барабан~u',$label) => ['place'],
      default => [],
    };
    $threshold = max(2,(int)ceil(($counts[$id] ?? 0)*0.25));
    $common = array_keys(array_filter($usage[$id] ?? [],fn($n)=>$n >= $threshold));
    $suggested[$id] = array_slice(array_values(array_unique(array_intersect(array_merge($base,$common),array_keys($attrs)))),0,8);
  }
  return $meta=['fields'=>$attrs,'sets'=>(object)array_replace($suggested,$custom),'suggested'=>$suggested,'custom'=>$custom];
}

function a_product_spec_values(array $ids): array {
  if (!$ids) return [];
  $ids = implode(',',array_map('intval',$ids));
  $values = [];
  foreach (q_all("SELECT pa.product_id,a.code,pa.value_num,pa.value_text FROM product_attrs pa JOIN attributes a ON a.id=pa.attribute_id WHERE pa.product_id IN ($ids)") as $row) {
    $values[$row['product_id']][$row['code']] = $row['value_num'] ?? $row['value_text'];
  }
  return $values;
}

function a_product_spec_suggestions(array $p): array {
  $text = mb_strtolower(md_plain(implode(' ',[$p['name'] ?? '',$p['short'] ?? '',$p['description'] ?? '']),10000));
  $patterns = [
    'force'=>['(?:сила|усилие)\s*(?:выталкивания)?','(?:н|n)'],
    'length'=>['(?:общая\s+)?длина','мм'],
    'stroke'=>['ход\s+штока','мм'],
    'body_d'=>['диаметр\s+корпуса','мм'],
    'rod_d'=>['диаметр\s+штока','мм'],
    'volume'=>['объ[её]м','(?:л|литр(?:а|ов)?)'],
  ];
  $out = [];
  foreach ($patterns as $code=>[$label,$unit]) {
    preg_match_all('~(?<![\p{L}\p{N}])'.$label.'\s*[:–—=\-]?\s*(\d{1,6}(?:[,.]\d{1,3})?)\s*'.$unit.'(?!\p{L})~iu',$text,$matches);
    $numbers = array_unique(array_map('num_clean',$matches[1]));
    if (count($numbers)===1 && (float)reset($numbers)>0) $out[$code]=reset($numbers);
  }
  return $out;
}

function a_product_spec_json(): void {
  echo '<script type="application/json" data-spec-catalog>'.json_encode(a_product_spec_meta(),JSON_HEX_TAG).'</script>';
}

function a_product_spec_group(array $product, array $values, array $errors = []): void {
  $meta = a_product_spec_meta();
  $category = (int)($product['category_id'] ?? 0);
  $active = ((array)$meta['sets'])[$category] ?? [];
  if (trim((string)($values[PRODUCT_VEHICLE_MAKE] ?? ''))==='') {
    foreach ($values as $code=>$value) {
      if (trim((string)$value)!=='' && product_spec_identity($code)===PRODUCT_VEHICLE_MAKE) {
        $values[PRODUCT_VEHICLE_MAKE]=$value;
        break;
      }
    }
  }
  $saved = array_keys(array_filter($values,fn($v)=>$v!=='' && $v!==null));
  $invalid=array_map(fn($key)=>substr($key,5),array_filter(array_keys($errors),fn($key)=>str_starts_with($key,'attr_')));
  $candidates=array_unique(array_merge($active,$saved,[PRODUCT_VEHICLE_MAKE]));
  $keys=array_values(array_diff(array_intersect(array_unique(array_merge($candidates,$invalid)),array_keys($meta['fields'])),[PRODUCT_VEHICLE_MODEL]));
  $suggest = a_product_spec_suggestions($product);
  ?>
  <div class="product-spec-group" data-product-spec-group data-fixed-spec="<?= h(PRODUCT_VEHICLE_MODEL) ?>" data-spec-suggest="<?= h(json_encode((object)$suggest)) ?>">
    <div class="product-spec-heading">
      <strong>Параметры детали</strong>
      <button class="a-btn a-btn-tone a-tone-sky" type="button" data-fill-specs <?= array_diff(array_intersect($active,array_keys($suggest)),$saved) ? '' : 'hidden' ?>>Заполнить из описания</button>
    </div>
    <div class="product-spec-grid" data-spec-fields>
      <?php foreach ($keys as $key): if (!isset($meta['fields'][$key])) continue;
        $field=$meta['fields'][$key]; $error=$errors['attr_'.$key] ?? ''; ?>
        <label data-spec-key="<?= h($key) ?>">
          <span><?= h($field['label']) ?></span>
          <input name="attrs[<?= h($key) ?>]" value="<?= h($values[$key] ?? '') ?>"<?= $field['number'] ? ' inputmode="decimal"' : ' maxlength="300"' ?>>
          <?php if ($error): ?><small class="a-err"><?= h($error) ?></small><?php endif; ?>
        </label>
      <?php endforeach; ?>
    </div>
    <p class="a-muted product-spec-empty"<?= $keys ? ' hidden' : '' ?> data-spec-empty><?= $category ? 'Для этой категории набор параметров пока не задан.' : 'Выберите категорию, чтобы увидеть её параметры.' ?></p>
    <small class="a-muted" role="status" data-spec-feedback></small>
  </div>
  <?php
}

function a_spec_distinct_codes(array $codes,bool $tradeCodes=false): array {
  $fields=product_spec_fields();
  $labels=[];
  foreach (product_spec_selection($codes) ?? [] as $code) {
    if (isset(PRODUCT_CORE_SPECS[$code]) || ($tradeCodes && isset(PRODUCT_TRADE_CODES[$code]))) {
      $labels[$code] ??= $code;
      continue;
    }
    $field = $fields[$code] ?? null;
    if ($field && !product_spec_internal($field) && !product_dimension_attribute($field['name'])) $labels[product_spec_key($field)] ??= $code;
  }
  return array_values($labels);
}

function a_spec_order_fields(array $available, array $active, array $labels, string $checkbox, string $position, bool $tradeCodes=false, array $missing=[]): void {
  $choices = a_spec_distinct_codes(array_merge($active,$available),$tradeCodes);
  $active = array_flip($active);
  ?>
  <ol class="spec-order-list" data-spec-order>
  <?php foreach ($choices as $i => $code):
    $name = $labels[$code] ?? PRODUCT_CORE_SPECS[$code] ?? $code;
    $required=$checkbox==='specs' && $tradeCodes && in_array($code,PRODUCT_REQUIRED_CODES,true); ?>
    <li class="spec-order-row">
      <?php if ($required): ?><input type="hidden" name="<?= h($checkbox) ?>[]" value="<?= h($code) ?>"><?php endif; ?>
      <label class="a-spec-choice"><input <?= $required ? 'disabled' : '' ?> type="checkbox" name="<?= h($checkbox) ?>[]" value="<?= h($code) ?>" <?= isset($active[$code]) ? 'checked' : '' ?>> <?= h($name) ?><?php if (isset($missing[$code])): ?><small class="a-muted"><?= h($missing[$code]) ?></small><?php endif; ?></label>
      <div class="spec-order-controls">
        <input type="number" min="1" max="9999" name="<?= h($position) ?>[<?= h($code) ?>]" data-spec-rank aria-label="<?= h('Позиция: '.$name) ?>" value="<?= $i+1 ?>">
        <button class="a-btn a-btn-soft" type="button" data-spec-move="-1" aria-label="<?= h('Выше: '.$name) ?>">↑</button>
        <button class="a-btn a-btn-soft" type="button" data-spec-move="1" aria-label="<?= h('Ниже: '.$name) ?>">↓</button>
      </div>
    </li>
  <?php endforeach; ?>
  </ol>
  <?php
}

function a_product_spec_visibility(array $product): void {
  if (!empty($product['compat'])) {
    $models=array_column(q_all('SELECT m.id,m.name model_name,k.name make_name FROM models m JOIN makes k ON k.id=m.make_id'),null,'id');
    foreach ($product['compat'] as &$row) {
      $model=$models[(int)$row['model_id']] ?? [];
      $row+=array_intersect_key($model,array_flip(['model_name','make_name']));
    }
    unset($row);
  }
  $visible = product_public_specs($product);
  $meta = a_product_spec_meta();
  $available = array_merge(array_keys($visible),array_keys($product['attrs'] ?? []), array_keys(PRODUCT_CORE_SPECS),
    ((array)$meta['sets'])[(int)($product['category_id'] ?? 0)] ?? []);
  $saved=product_spec_selection($product['spec_public'] ?? null);
  $category=product_category_spec_selection((int)($product['category_id'] ?? 0)) ?? [];
  $category=array_values(array_unique(array_merge($category,PRODUCT_REQUIRED_CODES)));
  $shared=array_map('product_spec_identity',$category);
  $individual=fn($code)=>!in_array(product_spec_identity($code),$shared,true);
  $selected=array_values(array_filter($saved ?? array_keys($visible),$individual));
  $available=array_merge($available,array_keys(PRODUCT_TRADE_CODES),[PRODUCT_VEHICLE_MODEL,PRODUCT_VEHICLE_MAKE]);
  $available=array_values(array_filter($available,$individual));
  $labels=PRODUCT_CORE_SPECS + PRODUCT_TRADE_CODES + array_map(fn($field)=>$field['label'],$meta['fields']);
  foreach ($visible as $code=>[$name]) $labels[$code]=$name;
  $populated=product_public_specs(array_replace($product,['spec_public'=>array_merge($available,$category)]));
  $missing=array_fill_keys(array_diff(array_merge($category,$selected),array_keys($populated)),'Нет значения у товара');
  ?>
  <input type="hidden" name="spec_visibility_fields" value="1">
  <fieldset class="a-card">
    <legend>Что показывать покупателю</legend>
    <?php if ($category): ?>
      <p class="a-muted"><strong>Порядок для всей категории</strong></p>
      <ol class="spec-category-preview">
        <?php foreach ($category as $code): ?><li><?= h($labels[$code] ?? $code) ?><?php if (isset($missing[$code])): ?> <small class="a-muted">· <?= h($missing[$code]) ?></small><?php endif; ?></li><?php endforeach; ?>
      </ol>
    <?php endif; ?>
    <p class="a-muted"><?= $category ? 'Дополнительные поля этого товара идут после полей категории.' : 'Отметьте нужные поля и задайте порядок стрелками или номерами.' ?> Чтобы применить изменения на сайте, нажмите «Опубликовать».</p>
    <?php a_spec_order_fields($available,$selected,$labels,'spec_visible','spec_position',true,$missing); ?>
    <label class="a-spec-choice"><input type="checkbox" name="spec_reset" value="1"> Восстановить набор по категории при сохранении</label>
  </fieldset>
  <?php
}

function a_product_dimensions(array $values,array $errors): void {
  $dimensions=product_dimension_values($values);
  ?>
  <fieldset class="a-card">
    <legend>Габариты</legend>
    <p class="a-muted">Заполняются из Wildberries. Если значения там нет, его можно добавить вручную.</p>
    <div class="product-spec-grid">
      <?php foreach (PRODUCT_DIMENSIONS as $code=>[$label,$unit]): ?>
        <?php $error=$errors['attr_'.$code] ?? ''; ?>
        <label><?= h($label.', '.$unit) ?><input name="attrs[<?= h($code) ?>]" inputmode="decimal" value="<?= h($error ? ($values[$code] ?? '') : ($dimensions[$code] ?? '')) ?>">
          <?php if ($error): ?><small class="a-err"><?= h($error) ?></small><?php endif; ?>
        </label>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <?php
}


function a_product_trade_fields(array $product): void {
  $resolved=product_trade_resolution($product);
  $local=product_trade_code_values($product['attrs'] ?? []);
  ?>
  <section aria-labelledby="product-codes">
    <div class="a-card-head">
      <h3 id="product-codes">Коды товара</h3>
      <?php if (!empty($product['id']) && admin_can('avito')): ?>
        <?php $link=is_owner() ? '/admin/avito/preview/'.(int)$product['id'].'#av-product-codes' : '/admin/avito/codes?q='.rawurlencode((string)$product['sku']); ?>
        <a class="a-link-sm" href="<?= h($link) ?>">Проверить для Авито</a>
      <?php endif; ?>
    </div>
    <p class="a-step-hint">При импорте сначала проверяем Wildberries, затем Ozon и Яндекс Маркет.</p>
    <?php if ($resolved['stale_manual']): ?><p class="a-step-hint">Данные товара изменились. Прежнее подтверждение кодов больше не действует.</p><?php endif; ?>
    <?php foreach ($resolved['warnings'] as $warning): ?><p class="a-step-hint"><?= h($warning) ?></p><?php endforeach; ?>
    <div class="a-grid2">
      <?php foreach (PRODUCT_TRADE_CODES as $code=>$label):
        $kind=PRODUCT_CLASSIFICATION_FIELDS[$code] ?? null;
        $origin=$resolved['origins'][$kind][0] ?? '';
        $conflict=!empty($resolved['conflicts'][$kind]);
        $locked=$conflict || ($origin!=='' && $origin!=='Каталог')
          || ($origin==='Каталог' && !isset($local[$code]));
        $value=$resolved['fields'][$code] ?? ($locked ? '' : ($local[$code] ?? ''));
        $hint=match (true) {
          $conflict => 'Требуется сверка по документам',
          $origin==='Владелец' => 'Подтверждено владельцем',
          $origin==='Каталог' && $locked => 'Из описания товара',
          $origin!=='' => ($locked ? 'Автоматически · ' : '').mp_source_label($origin),
          $kind && $value!=='' => 'Код не прошёл проверку формата',
          default => '',
        };
        ?>
        <label class="a-field"><span class="a-lbl"><?= h($label) ?></span>
          <input type="text" <?= $locked ? 'readonly' : 'name="trade_codes['.h($code).']"' ?> value="<?= h($value) ?>" maxlength="<?= $code==='trade-ean' ? PRODUCT_TRADE_CODE_LIMIT : 100 ?>">
          <?php if ($hint!==''): ?><small class="<?= $kind && $origin==='' ? 'a-err' : 'a-hint' ?>"><?= h($hint) ?></small><?php endif; ?>
        </label>
      <?php endforeach; ?>
    </div>
  </section>
  <?php
}

function a_product_apply_trade_codes(array &$attrs, array $posted): void {
  $current=product_trade_code_values($attrs);
  foreach (PRODUCT_TRADE_CODES as $code=>$label) {
    $value=$posted[$code] ?? null;
    if (!is_string($value)) continue;
    $value=trim(mb_substr($value,0,$code==='trade-ean' ? PRODUCT_TRADE_CODE_LIMIT : 100));
    if ($value===($current[$code] ?? '')) continue;
    if ($value!=='' && isset(PRODUCT_CLASSIFICATION_FIELDS[$code])
        && $value===avito_code_value(PRODUCT_CLASSIFICATION_FIELDS[$code],$current[$code] ?? '')) continue;
    // One editable value replaces the legacy copies only after an explicit edit.
    foreach (attributes_all() as $field) {
      if (product_trade_code_group($field)===$code) unset($attrs[$field['code']]);
    }
    if ($value!=='') $attrs[$code]=$value;
  }
}


function a_category_posted_codes(string $positionField,string $newCode=''): array {
  $available = array_merge(array_keys(PRODUCT_CORE_SPECS),array_column(attributes_all(),'code'));
  $selected = array_values(array_intersect(array_filter((array)($_POST['specs'] ?? []),'is_string'),$available));
  $positions = is_array($_POST[$positionField] ?? null) ? $_POST[$positionField] : [];
  usort($selected,fn($a,$b)=>(int)($positions[$a] ?? 9999) <=> (int)($positions[$b] ?? 9999));
  if ($newCode!=='') $selected[]=$newCode;
  return a_spec_distinct_codes($selected,true);
}

function a_category_save_specs(int $id,string $newCode='',bool $explicit=false): ?array {
  $selected=a_category_posted_codes('category_spec_position',$newCode);
  $previous=setting_raw('category_specs.'.$id);
  $baseline=a_spec_distinct_codes(array_merge(array_keys(PRODUCT_CORE_SPECS),a_product_spec_meta()['suggested'][$id] ?? [],PRODUCT_REQUIRED_CODES),true);
  $configured=isset($_POST['specs_reset']) ? null :
    ($explicit || is_array($previous) || $newCode!=='' || $selected!==$baseline ? $selected : null);
  setting_save('category_specs.'.$id,$configured);
  return $configured;
}


function a_product_vehicle_model_field(array $values): void {
  echo a_field('vehicle_model','Модель автомобиля',product_vehicle_models($values),[
    'type'=>'textarea','rows'=>2,'optional'=>true,'attrs'=>' maxlength="1000"',
    'hint'=>'Впишите модели через запятую. Чтобы вывести их на витрине, отметьте «Модель автомобиля» в настройках отображения.',
  ]);
}

function a_product_apply_vehicle_model(array &$attrs,$posted): void {
  if (!is_string($posted)) return;
  $value=trim(mb_substr($posted,0,1000));
  if ($value===product_vehicle_models($attrs)) return;
  foreach (product_spec_fields() as $code=>$field) {
    if (product_vehicle_model_label($field['name'])) unset($attrs[$code]);
  }
  if ($value!=='') $attrs[PRODUCT_VEHICLE_MODEL]=$value;
}

/** Only fields with stored values in this category, plus the standard product fields. */
function a_category_characteristics(int $id): array {
  $used=array_column(q_all("SELECT DISTINCT a.code FROM product_attrs t JOIN attributes a ON a.id=t.attribute_id
    JOIN products p ON p.id=t.product_id WHERE p.category_id=? AND (t.value_num IS NOT NULL OR trim(coalesce(t.value_text,''))<>'')",[$id]),'code');
  $meta=a_product_spec_meta();
  $labels=PRODUCT_CORE_SPECS + array_intersect_key(PRODUCT_TRADE_CODES,array_flip(PRODUCT_REQUIRED_CODES));
  foreach (a_spec_distinct_codes($used) as $code) $labels[$code]=$meta['fields'][$code]['label'] ?? attr_name(product_spec_fields()[$code]);
  foreach ($used as $code) {
    $field=product_spec_fields()[$code] ?? null;
    $dimension=$field ? product_dimension_attribute($field['name']) : null;
    if ($dimension) $labels[$dimension[0]]=PRODUCT_DIMENSIONS[$dimension[0]][0];
    elseif (isset(PRODUCT_DIMENSIONS[$code])) $labels[$code]=PRODUCT_DIMENSIONS[$code][0];
  }
  $order=product_category_spec_selection($id) ?? [];
  $fields=[];
  foreach (product_prioritize_specs(array_keys($labels),$order) as $code) {
    $key=product_spec_identity($code);
    $fields[$key]=[$code,$labels[$code]];
  }
  return $fields;
}

function a_category_save_characteristics(int $id): void {
  $fields=[];
  foreach (a_category_characteristics($id) as $key=>[$code]) {
    $row=$_POST['category_field'][$key] ?? null;
    if (!is_array($row)) continue;
    if (isset(PRODUCT_CLASSIFICATION_FIELDS[$code])) unset($row['name'],$row['value']);
    $fields[$key]=['code'=>$code,'name'=>trim(mb_substr((string)($row['name'] ?? ''),0,160)),
      'value'=>trim(mb_substr((string)($row['value'] ?? ''),0,2000)),
      'hidden'=>!empty($row['hidden']),'position'=>max(1,(int)($row['position'] ?? 9999))];
  }
  $custom=[];
  $existing=product_category_rules($id)['custom'] ?? [];
  foreach ((array)($_POST['category_custom'] ?? []) as $key=>$row) {
    if (!is_array($row) || !empty($row['delete']) || ($key!=='new' && !isset($existing[$key]))) continue;
    $name=trim(mb_substr((string)($row['name'] ?? ''),0,160));
    if ($name==='') continue;
    if ($key==='new') $key='custom-'.bin2hex(random_bytes(8));
    $custom[$key]=['name'=>$name,'value'=>trim(mb_substr((string)($row['value'] ?? ''),0,2000)),
      'hidden'=>!empty($row['hidden']),'position'=>max(1,(int)($row['position'] ?? 9999))];
  }
  setting_save('category_characteristics.'.$id,['fields'=>$fields,'custom'=>$custom,'cert_exempt'=>!empty($_POST['cert_exempt'])]);
}
