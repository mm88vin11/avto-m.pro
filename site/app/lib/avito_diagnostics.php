<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Diagnostics consume the same validation result as the XML generator, without publishing. */
function avito_diagnostic_labels(): array {
  return [
    'conflict_tnved'=>'Разные ТН ВЭД', 'conflict_okpd2'=>'Разные ОКПД 2',
    'missing_tnved'=>'Нет ТН ВЭД', 'missing_okpd2'=>'Нет ОКПД 2',
    'sku'=>'Артикул Авито', 'origin'=>'Происхождение', 'oem'=>'Нет OEM', 'price'=>'Нет цены', 'duplicate'=>'Повтор товара',
    'brand'=>'Нет производителя', 'country'=>'Нет страны', 'category'=>'Категория',
    'documents'=>'Документы', 'avito'=>'Решение Авито', 'stale'=>'Проверить привязку',
    'excluded'=>'Вне отбора XML', 'other'=>'Прочие ошибки', 'warnings'=>'Другие предупреждения',
  ];
}

function avito_diagnostic_key(string $message,string $fallback): string {
  $conflict = preg_match('~разные значения|расхожд|конфликт~iu',$message);
  if (preg_match('~ТН[\s.-]*ВЭД|TNVED~iu',$message)) return $conflict?'conflict_tnved':'missing_tnved';
  if (preg_match('~ОКПД|OKPD2~iu',$message)) return $conflict?'conflict_okpd2':'missing_okpd2';
  if (preg_match('~^Повтор карточки~u',$message)) return 'duplicate';
  if (str_starts_with($message,'Внутренний артикул') || str_starts_with($message,'Артикул для поля')) return 'sku';
  if (str_starts_with($message,'Происхождение детали')) return 'origin';
  if (preg_match('~\bOEM\b|номер детали~iu',$message)) return 'oem';
  if (preg_match('~«Цена»|нет положительной цены|^цена ниже~iu',$message)) return 'price';
  if (preg_match('~«Производитель»|«Бренд»~iu',$message)) return 'brand';
  if (preg_match('~«Страна|страна происхождения~iu',$message)) return 'country';
  if (preg_match('~документ|сертификат|декларац~iu',$message)) return 'documents';
  if (preg_match('~отсутствует в последних|привязк~iu',$message)) return 'stale';
  if (preg_match('~категори|раздел|схем[аы] полей~iu',$message)) return 'category';
  return $fallback;
}

function avito_diagnostic_issues(array $row): array {
  if (isset($row['_diagnostic_issues'])) return $row['_diagnostic_issues'];
  $labels=avito_diagnostic_labels();
  $actions=[
    'conflict_tnved'=>'Сверьте ТН ВЭД с документами на эту деталь и подтвердите пару кодов в карточке.',
    'conflict_okpd2'=>'Сверьте ОКПД 2 с документами на эту деталь и подтвердите пару кодов в карточке.',
    'missing_tnved'=>'Обновите характеристики магазинов. Если код не получен, укажите 10 цифр ТН ВЭД по документам товара.',
    'missing_okpd2'=>'Обновите характеристики магазинов и проверьте ОКПД 2 по документам товара.',
    'sku'=>'Сверьте внутренний артикул с Wildberries. Авито принимает латиницу, цифры и дефис, до 50 символов.',
    'origin'=>'Укажите происхождение запчасти в карточке или в настройках Авито.',
    'oem'=>'Сверьте номер оригинала с Wildberries и маркировкой. Артикул продавца и номер производителя не заменяют OEM оригинала.',
    'price'=>'Обновите цены магазина и проверьте источник, минимальную цену и правило для товаров без цены WB.',
    'duplicate'=>'Сопоставьте оба артикула, сторону, комплектность и номера. Для одной детали сохраните один ID объявления.',
    'brand'=>'Уточните производителя по маркировке и проверьте соответствие справочнику Авито.',
    'country'=>'Проверьте страну производства на упаковке или в документах и заполните характеристику.',
    'category'=>'Проверьте раздел Авито и его обязательные поля в настройках категорий.',
    'documents'=>'Сверьте номер, срок и статус документа с реестром, затем проверьте его применимость к этой детали.',
    'avito'=>'Проверьте решение в кабинете Авито, устраните причину и обновите статусы. Сохраните исходный ID.',
    'stale'=>'Проверьте магазин, внешний ID и артикул в последнем полном ответе API.',
    'excluded'=>'Если товар нужно включить, проверьте видимость, наличие и настройки отбора Авито.',
    'other'=>'Проверьте указанные поля карточки и повторите проверку.',
    'warnings'=>'Проверьте подсказку при подготовке объявления.',
  ];
  $issues=[];
  $add=static function(string $key,string $detail,string $severity) use (&$issues,$actions,$labels):void {
    $id=$severity.'|'.$key.'|'.$detail;
    if ($severity==='error' && str_starts_with($key,'missing_')) {
      $id=$severity.'|'.$key;
      if (isset($issues[$id]) && !str_starts_with($detail,'По отчёту Авито')) return;
    }
    if ($key==='price' && $severity==='error') {
      // Three checks can fail for the same missing Price element.
      $id='error|price';
      if (isset($issues[$id]) && !str_starts_with($detail,'Нет положительной')) return;
    }
    $issues[$id]=['key'=>$key,'label'=>$labels[$key],'detail'=>$detail,'action'=>$actions[$key],'severity'=>$severity];
  };
  $problems=$row['problems']??[];
  $keys=array_map(static fn($message)=>avito_diagnostic_key($message,'other'),$problems);
  foreach ($problems as $i=>$text) {
    $key=$keys[$i];
    if (str_starts_with($key,'missing_') && in_array('conflict_'.substr($key,8),$keys,true)) continue;
    $add($key,$text,'error');
  }
  $item=$row['item']??[];
  $hold=avito_moderation_hold($item);
  $reason=trim((string)($row['reason']??''));
  if ($hold!=='') $add('avito',$hold,'moderation');
  if ($reason!=='' && $reason!==$hold) $add(avito_diagnostic_key($reason,'excluded'),$reason,'excluded');
  $state=$row['st']??avito_status($row+['item'=>[],'problems'=>[],'reason'=>'','in_feed'=>false]);
  if ($hold==='' && in_array($state['k'],['rejected','hidden'],true)) $add('avito',$state['why'],'moderation');
  foreach ($row['warnings']??[] as $text) {
    $key=preg_match('~документ|сертификат|декларац|маркировк~iu',$text)?'documents':'warnings';
    if (str_starts_with($text,'Расхождение по коду')) $key=avito_diagnostic_key($text, 'warnings');
    if (str_starts_with($text,'Изменилась привязка')) $key='stale';
    if (str_starts_with($text,'Происхождение детали')) $key='origin';
    if (str_starts_with($text,'Артикул для поля')) $key='sku';
    if (str_starts_with($text,'Не найден OEM для поля')) $key='oem';
    $add($key,$text,'warning');
  }
  return array_values($issues);
}

/** Use only previously loaded product facts. Never take raw responses, authentication or document URLs into the report. */
function avito_diagnostic_sources(array $row): array {
  if (isset($row['_diagnostic_sources'])) return $row['_diagnostic_sources'];
  $p=$row['p']??[];
  $out=[];
  static $shops;
  foreach (['wb','ozon','ymarket'] as $market) {
    $id=(string)($p['market_ids'][$market]??'');
    $source=$p['_mp_sources'][$market]??[];
    if (!$source && $id==='') continue;
    $shop=(int)($p['market_shops'][$market]??0);
    $shops ??= shop_list('mp');
    $missing=$id!=='' && isset(setting_global("mp_missing_ids.$shop.$market")[$id]);
    $sku=(string)($source['offer_code']??'');
    $docs=$oem=[];
    foreach ($source['documents']??[] as $doc) {
      $number=trim((string)($doc['number']??''));
      if ($number==='' || preg_match('~https?://~i',$number)) continue;
      $kind=['Certificate'=>'Сертификат','Declaration'=>'Декларация'][$doc['kind']??'']??'Документ';
      $detail=$kind.' '.$number;
      foreach (['starts'=>' с ','expires'=>' до ','status'=>' · '] as $k=>$prefix) {
        $v=trim((string)($doc[$k]??''));
        if ($v!=='' && !preg_match('~https?://~i',$v)) $detail.=$prefix.$v;
      }
      $docs[$detail]=true;
    }
    if ($market==='ymarket') {
      [$selected]=avito_market_numbers($source['attributes']??[],$sku ?: (string)($p['sku']??''),(string)($p['name']??''));
      $oem=$selected[1];
    } else foreach ($source['attributes']??[] as $name=>$values) {
      if (avito_oem_kind($name)) foreach (avito_oem_values($values) as $n) $oem[$n]=true;
    }
    $status=$missing?'Нет в последнем полном ответе':($source?'Характеристики получены':'Есть привязка без характеристик');
    if ($market==='wb' && !empty($source['wb_exclude_documents'])) $status.=' · WB отметил исключение по документам';
    if ($market==='ymarket' && preg_match('~^[0-9]+:[a-f0-9]{64}$~iD',$id)) $id=$sku;
    $out[]=[
      'code'=>$market,'shop_id'=>$shop,'market'=>mp_source_label($market).' · '.($shops[$shop]??'Магазин №'.$shop),
      'id'=>$id,'sku'=>$sku,
      'tnved'=>implode(', ',$source['codes']['TNVED']??[]),'okpd2'=>implode(', ',$source['codes']['OKPD2']??[]),
      'documents'=>implode(' / ',array_keys($docs)), 'oem'=>implode(', ',array_keys($oem)),
      'at'=>(string)($source['fetched_at']??''),'status'=>$status,
    ];
  }
  return $out;
}
