<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__.'/avito_table.php';

/**
 * Сравниваем полный снимок OnlineTables с полями XML из avito_previous_ads().
 * Пустой результат означает совпадение содержимого, но не подтверждает
 * актуальность снимка или состояние объявлений в кабинете Авито.
 * @return array<string|int, list<string>> Id => поля, требующие сверки.
 */
function avito_equivalent_rows(array $rows, array $ads): array {
  if (!$rows && !$ads) throw new DomainException('Нет объявлений для сверки с таблицей Авито.');
  $changes = [];
  foreach ($rows as $id=>$row) {
    $ad = $ads[$id] ?? null;
    $key = (string)$id;
    if (!is_array($row) || !is_array($ad) || $key==='' || trim($key)!==$key ||
        ($ad['Id']??null)!==$key) {
      $changes[$id] = ['Id'];
      continue;
    }
    $seen = $issues = [];
    foreach ($row as $column=>$value) {
      $tag=avito_table_column((string)$column)[1]??null;
      if ($tag===null) {
        if ($value!=='') $issues[$column]=true;
        continue;
      }
      // Даже пустой столбец не должен скрывать повторный псевдоним.
      if (isset($seen[$tag])) $issues[$tag]=true;
      $seen[$tag]=$value!=='';
      if ($value!=='' && (!is_string($value) || !avito_equivalent_field($tag,$value,$ad[$tag]??null)))
        $issues[$tag]=true;
    }
    // Проверяем и второе направление, в том числе исчезнувшее поле или фото.
    foreach ($ad as $tag=>$value) {
      if ($value!=='' && empty($seen[$tag])) $issues[$tag] = true;
    }
    if ($issues) $changes[$id] = array_map('strval', array_keys($issues));
  }
  foreach ($ads as $id=>$_) if (!array_key_exists($id, $rows)) $changes[$id] = ['Id'];
  return $changes;
}

/** Сохраняем порядок фото и машин, ведущие нули, регистр и пробелы в текстах. */
function avito_equivalent_field(string $tag, string $cell, mixed $xml): bool {
  $cell = str_replace("\r\n", "\n", $cell);
  if ($tag==='Images') {
    if (!is_array($xml) || count($xml)!==substr_count($cell,'|')+1) return false;
    $images = array_map('trim', explode('|', $cell));
    return !in_array('', $images, true) && $images===$xml;
  }
  if ($tag==='CompatibleCars') {
    if (!is_array($xml) || !array_is_list($xml) || count($xml)!==substr_count($cell,"\n")+1) return false;
    foreach (explode("\n", $cell) as $i=>$line) {
      $parts = explode('|', $line, 7);
      $car = $xml[$i];
      // В экспорте три дополнительных параметра. Пока XML их не описывает,
      // принимаем только явно пустые значения, ничего не отбрасываем.
      if (count($parts)!==6 || array_slice($parts,3)!==['','',''] ||
          !is_array($car) || count($car)!==3) return false;
      foreach (['Make','Model','Generation'] as $j=>$part) {
        if ($parts[$j]==='' || $parts[$j]!==($car[$part]??null)) return false;
      }
    }
    return true;
  }
  if (!is_string($xml)) return false;
  if ($tag==='TNVED' || $tag==='OKPD2') {
    $code = avito_code_value($tag, $cell);
    return $code!=='' && $code===avito_code_value($tag, $xml);
  }
  return $cell===str_replace("\r\n","\n",$xml);
}
