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

function catalog_groups() {
  static $groups;
  if (isset($groups)) return $groups;
  $labels = [
    'struts'=>['Газовые упоры','gazovye-upory','Газовые упоры капота и багажника'],
    'tanks'=>['Расширительные бачки','bachki','Бачки и крышки системы охлаждения'],
    'brakes'=>['Тормозная система','tormoznaya-sistema','Колодки, диски, барабаны и шланги'],
    'suspension'=>['Подвеска и рулевое','podveska-i-rulevoe','Амортизаторы, стабилизаторы и ступицы'],
    'service'=>['Двигатель и ТО','dvigatel-i-to','Фильтры, прокладки и зажигание'],
    'cooling'=>['Охлаждение','ohlazhdenie','Термостаты, помпы и радиаторы'],
    'other'=>['Другие запчасти','drugie-zapchasti','Кузовные детали, электрика и расходники'],
  ];
  $groups = [];
  foreach ($labels as $key=>[$name,$slug,$intro]) {
    $groups[$key] = ['id'=>$key,'name'=>$name,'slug'=>$slug,'intro'=>$intro,'description'=>'',
      'h1'=>$name,'photo_id'=>null,'cover_id'=>null,'seo_title'=>null,'seo_desc'=>null,'cnt'=>0,'updated_at'=>null,
      'image'=>$key==='other' ? '/assets/img/ui/gear.webp' : '/assets/img/category/'.$key.'.webp'];
  }
  foreach (categories_all() as $cat) {
    $key = catalog_group_code($cat['name']);
    $groups[$key]['cnt'] += $cat['cnt'];
    $groups[$key]['updated_at'] = max($groups[$key]['updated_at'],$cat['updated_at']);
  }
  $groups['other']['cnt'] += (int)q_val('SELECT COUNT(*) FROM products WHERE published=1 AND category_id IS NULL');
  return $groups;
}

function catalog_category_matches($id,$product) {
  if (!$id) return true;
  if (is_numeric($id)) return $product['category_id']==$id;
  return catalog_group_code(product_category($product)['name'] ?? '')===$id;
}

function category_illustration($product) {
  $category = product_category($product);
  return catalog_groups()[catalog_group_code($category['name'] ?? '')]['image'];
}
