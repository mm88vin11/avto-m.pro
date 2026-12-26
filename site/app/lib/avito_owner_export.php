<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__.'/avito_table.php';

/**
 * Текущие объявления, скачанные владельцем в XLSX. Копия прежнего фида
 * не доказывает, что ручная правка попала в описание. Привязки к магазину
 * и подтверждение изменений проверяются отдельно, до записи в базу.
 * @return list<array{avito_id:string, ad_id:string, description:string}>
 */
function avito_owner_export(string $path): array {
  return avito_read_workbook($path, static function (AvitoTableReader $reader): array {
    $result = $seenAvito = $seenAds = [];
    foreach ($reader->ownerSheets() as $sheet) {
      $columns = null;
      $started = false;
      foreach ($sheet as $number=>$row) {
        if (!$started && $number<=4 &&
            ($columns===null || !preg_match('~^[0-9]+$~D', $row[$columns['AvitoId']]??''))) {
          $header = avito_owner_export_header($row);
          if ($header) {
            if (isset($header['AvitoId'], $header['Description'])) {
              if ($columns!==null && $header!=$columns) throw new DomainException('Не совпадают заголовки в XLSX Авито.');
              $columns = $header;
              continue;
            }
            if (isset($header['AvitoId']) || isset($header['Description'],$header['Id'])) {
              throw new DomainException('Нужны столбцы AvitoId и Description в выгрузке объявлений.');
            }
          }
        }
        if ($columns===null || !array_filter($row, 'strlen')) continue;
        $avito = $row[$columns['AvitoId']] ?? '';
        $ad = isset($columns['Id']) ? ($row[$columns['Id']] ?? '') : '';
        $text = $row[$columns['Description']] ?? '';
        // Стандартные строки подсказок OnlineTables, до первого объявления.
        if (!$started && ($number===3 || $number===4)) {
          $prefix = $number===3 ? 'Обязат' : 'Подроб';
          if (str_starts_with($ad, $prefix) && !preg_match('~^[0-9]+$~D', $avito)) continue;
        }
        $started = true;
        if (!preg_match('~^[1-9][0-9]{0,19}$~D', $avito) ||
            ($ad!=='' && (strlen($ad)>256 || preg_match('~[\s\p{C}]~u',$ad)))) {
          throw new DomainException('Проверьте AvitoId и Id в строке '.$number.'. Нужен номер объявления без сокращений и округления.');
        }
        if (isset($seenAvito[$avito]) || ($ad!=='' && isset($seenAds[$ad]))) {
          throw new DomainException('Повтор AvitoId или Id в строке '.$number.'. Оставьте по одной строке на объявление.');
        }
        $text = str_replace(["\r\n","\r"], "\n", $text);
        if (!preg_match('~\S~u',$text) || mb_strlen($text,'UTF-8')>7500 ||
            preg_match('~^\s*=|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]~u',$text)) {
          throw new DomainException('Проверьте описание в строке '.$number.'. Нужен текст до 7 500 знаков без формул.');
        }
        if (count($result)>=10000) throw new DomainException('В XLSX больше 10 000 объявлений. Разделите файл по категориям.');
        $seenAvito[$avito] = true;
        if ($ad!=='') $seenAds[$ad] = true;
        $result[] = ['avito_id'=>$avito, 'ad_id'=>$ad, 'description'=>$text];
      }
    }
    if (!$result) throw new DomainException('Нет объявлений. Нужен XLSX с номерами объявлений на Авито и описаниями.');
    return $result;
  });
}

/** Не используем порядок столбцов, артикулы и названия для поиска объявления. */
function avito_owner_export_header(array $row): array {
  static $labels = [
    'avitoid'=>'AvitoId', 'номер объявления на авито'=>'AvitoId',
    'id'=>'Id', 'уникальный идентификатор объявления'=>'Id',
    'description'=>'Description', 'описание объявления'=>'Description',
  ];
  $columns = [];
  foreach ($row as $col=>$label) {
    $key = mb_strtolower(trim(preg_replace('~\s+~u',' ',$label)),'UTF-8');
    $tag = $labels[$key] ?? null;
    if ($tag===null) continue;
    if (isset($columns[$tag])) throw new DomainException('В XLSX дублируется столбец '.$tag.'.');
    $columns[$tag] = $col;
  }
  return $columns;
}
