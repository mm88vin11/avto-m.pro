<?php
if (!defined('AVTOM')) exit;

function catalog_group_code($category) {
  $name = search_norm($category);
  if (preg_match('~(?:газовые упоры|упоры (?:багажника|капота)|амортизаторы кузовные)~u',$name)) return 'struts';
  if (preg_match('~(?:бачки расширительные|расширительные бачки|крышки расширительного)~u',$name)) return 'tanks';
  if (preg_match('~(?:тормозн|колодки|тросовые приводы|цилиндры автомобильные)~u',$name)) return 'brakes';
  if (preg_match('~(?:стабилизатор|рычаг|амортизатор|шрус|подшипник|ступиц|втулк|рулев|шаров|сайлентблок|сцеплен|колесн|пыльник)~u',$name)) return 'suspension';
  if (preg_match('~(?:охлажден|помпы|водяные|термостат)~u',$name)) return 'cooling';
  if (preg_match('~(?:фильтр|свечи|зажиган|двигател|проклад|глушител|насос|сальник|клапан|сливн)~u',$name)) return 'service';
  return 'other';
}

function catalog_group_for(?array $category): string {
  if (!$category) return 'other';
  $explicit=setting_raw('category_parent.'.(int)$category['id']);
  return is_string($explicit) && isset(catalog_primary_definitions()[$explicit]) ? $explicit : catalog_group_code($category['name']);
}

function catalog_primary_definitions(): array {
  static $definitions;
  if (isset($definitions)) return $definitions;
  $labels = [
    'struts'=>['Газовые упоры','gazovye-upory','Газовые упоры капота и багажника'],
    'tanks'=>['Расширительные бачки','bachki','Бачки и крышки системы охлаждения'],
    'brakes'=>['Тормозная система','tormoznaya-sistema','Колодки, диски, барабаны и шланги'],
    'suspension'=>['Подвеска и рулевое','podveska-i-rulevoe','Амортизаторы, стабилизаторы и ступицы'],
    'service'=>['Двигатель и ТО','dvigatel-i-to','Фильтры, прокладки и зажигание'],
    'cooling'=>['Охлаждение','ohlazhdenie','Термостаты, помпы и радиаторы'],
    'other'=>['Другие запчасти','drugie-zapchasti','Кузовные детали, электрика и расходники'],
  ];
  foreach (q_all("SELECT key,value FROM settings WHERE key GLOB 'catalog_primary.*'") as $row) {
    $data=json_decode($row['value'],true);
    if (is_array($data) && isset($data['name'],$data['slug'])) $labels[substr($row['key'],16)]=[$data['name'],$data['slug'],$data['intro'] ?? '',(int)($data['photo_id'] ?? 0)];
  }
  return $definitions=$labels;
}

function catalog_groups(): array {
  static $groups;
  if (isset($groups)) return $groups;
  $groups = [];
  foreach (catalog_primary_definitions() as $key=>$definition) {
    [$name,$slug,$intro,$photoId] = array_pad($definition,4,null);
    $photo = $photoId ? photo_row($photoId) : null;
    $groups[$key] = ['id'=>$key,'name'=>$name,'slug'=>$slug,'intro'=>$intro,'description'=>'',
      'h1'=>$name,'photo_id'=>$photoId,'cover_id'=>null,'seo_title'=>null,'seo_desc'=>null,'cnt'=>0,'updated_at'=>null,
      'image'=>$photo ? img_url($photo,400) : (($key==='other' || str_starts_with($key,'custom-')) ? '/assets/img/ui/gear.webp' : asset('img/category/'.$key.'.webp'))];
  }
  foreach (categories_all() as $cat) {
    $key = catalog_group_for($cat);
    $groups[$key]['cnt'] += $cat['cnt'];
    $groups[$key]['updated_at'] = max($groups[$key]['updated_at'],$cat['updated_at']);
  }
  $groups['other']['cnt'] += (int)q_val('SELECT COUNT(*) FROM products WHERE published=1 AND category_id IS NULL');
  return $groups;
}

function catalog_sections($group) {
  $sections = [];
  foreach (categories_all() as $category) {
    if ($category['cnt'] && catalog_group_for($category) === $group) {
      $sections[$category['slug']] = $category;
    }
  }
  if ($group === 'struts' && count(storefront_strut_sections()) === 2) {
    $counts = [];
    foreach (products_all() as $p) {
      if (!catalog_category_matches('struts', $p)) continue;
      $slug = storefront_category($p)['slug'];
      $counts[$slug] = ($counts[$slug] ?? 0) + 1;
    }
    foreach (storefront_strut_sections() as $section) {
      $slug = $section['slug'];
      if (empty($counts[$slug])) unset($sections[$slug]);
      else $sections[$slug] = ['cnt'=>$counts[$slug]] + $section;
    }
  }
  return $sections;
}

function catalog_category_matches($id,$product) {
  if (!$id) return true;
  if (is_numeric($id)) return $product['category_id']==$id;
  return catalog_group_for(product_category($product))===$id;
}

function category_illustration($product) {
  $category = product_category($product);
  return catalog_groups()[catalog_group_for($category)]['image'];
}

function catalog_section_url(array $cat): string {
  $group=catalog_groups()[catalog_group_for($cat)];
  return '/catalog/'.$group['slug'].'?'.http_build_query(['section'=>$cat['slug']]);
}
