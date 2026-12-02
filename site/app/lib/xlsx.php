<?php
/**
 * Чтение таблиц Excel (.xlsx) без библиотек: xlsx — это zip с XML внутри.
 * Нужен ZipArchive (есть на хостингах рег.ру); если его нет — xlsx_rows бросает понятную ошибку.
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Номер столбца по адресу ячейки: A1 → 0, AB7 → 27 */
function xlsx_col($ref) {
  $n = 0;
  foreach (str_split(preg_replace('~\d+~', '', (string)$ref)) as $ch) $n = $n * 26 + (ord($ch) - 64);
  return max(0, $n - 1);
}

/**
 * Строки листа как массивы строк. $prefer — названия листов по порядку предпочтения (например «Шаблон»);
 * иначе первый лист. Пустые хвосты строк обрезаются.
 */
function xlsx_rows($path, array $prefer = [], $maxRows = 20000) {
  if (!class_exists('ZipArchive')) throw new RuntimeException('На хостинге не включено расширение ZipArchive — сохраните таблицу как CSV (UTF-8) и загрузите её.');
  $z = new ZipArchive();
  if ($z->open($path) !== true) throw new RuntimeException('Не получилось открыть файл Excel — проверьте, что это .xlsx.');
  $x = fn($name) => ($s = $z->getFromName($name)) === false ? null : $s;
  // общие строки
  $shared = [];
  if ($ss = $x('xl/sharedStrings.xml')) {
    $doc = @simplexml_load_string($ss);
    if ($doc) foreach ($doc->si as $si) {
      if (isset($si->t)) $shared[] = (string)$si->t;
      else { $t = ''; foreach ($si->r as $r) $t .= (string)$r->t; $shared[] = $t; }
    }
  }
  // лист: ищем по названию через workbook.xml и связи
  $sheetFile = 'xl/worksheets/sheet1.xml';
  $wb = @simplexml_load_string((string)$x('xl/workbook.xml'));
  $rels = @simplexml_load_string((string)$x('xl/_rels/workbook.xml.rels'));
  if ($wb && $rels) {
    $map = [];
    foreach ($rels->Relationship as $r) $map[(string)$r['Id']] = (string)$r['Target'];
    $sheets = [];
    foreach ($wb->sheets->sheet as $sh) {
      $rid = (string)$sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
      if (isset($map[$rid])) $sheets[mb_strtolower((string)$sh['name'])] = 'xl/' . ltrim(preg_replace('~^/?xl/~', '', $map[$rid]), '/');
    }
    $pick = null;
    foreach ($prefer as $p) if (isset($sheets[mb_strtolower($p)])) { $pick = $sheets[mb_strtolower($p)]; break; }
    $sheetFile = $pick ?: (reset($sheets) ?: $sheetFile);
  }
  $xml = $x($sheetFile);
  $z->close();
  if ($xml === null) throw new RuntimeException('В файле Excel не нашлось листа с данными.');
  $rows = [];
  $r = new XMLReader();
  $r->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT);
  $row = null; $col = 0; $type = ''; $val = null;
  while ($r->read()) {
    if ($r->nodeType === XMLReader::ELEMENT && $r->name === 'row') { $row = []; }
    elseif ($r->nodeType === XMLReader::ELEMENT && $r->name === 'c') { $col = xlsx_col($r->getAttribute('r')); $type = (string)$r->getAttribute('t'); $val = ''; if ($r->isEmptyElement) $row[$col] = ''; }
    elseif ($r->nodeType === XMLReader::ELEMENT && ($r->name === 'v' || $r->name === 't') && $row !== null) {
      $txt = $r->readString();
      if ($r->name === 'v') $val = $type === 's' ? ($shared[(int)$txt] ?? '') : ($type === 'b' ? ($txt ? 'да' : 'нет') : $txt);
      else $val .= $txt;
      $row[$col] = $val;
    }
    elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->name === 'row' && $row !== null) {
      if ($row) { $max = max(array_keys($row)); $full = array_fill(0, $max + 1, ''); foreach ($row as $k => $v) $full[$k] = trim((string)$v); $rows[] = $full; }
      else $rows[] = [];
      $row = null;
      if (count($rows) >= $maxRows) break;
    }
  }
  $r->close();
  return $rows;
}

/**
 * Таблица → [заголовки в нижнем регистре, строки данных]. Строка заголовков — первая, где есть «Артикул».
 * Служебные строки шаблонов маркетплейсов («Обязательное поле», длинные подсказки) пропускаются.
 */
function table_with_header(array $rows) {
  $hi = 0;
  foreach (array_slice($rows, 0, 10, true) as $i => $r) {
    foreach ($r as $c) if (preg_match('~^(артикул|арт\.|sku|offer_id|артикул продавца)~ui', trim((string)$c))) { $hi = $i; break 2; }
  }
  $head = array_map(fn($x) => trim(mb_strtolower(str_replace(['*', "\n", "\r"], ['', ' ', ''], (string)$x))), $rows[$hi] ?? []);
  $data = [];
  foreach (array_slice($rows, $hi + 1) as $r) {
    if (!array_filter($r, fn($c) => $c !== '' && $c !== null)) continue;
    $joined = mb_strtolower(implode(' ', array_slice($r, 0, 6)));
    if (str_contains($joined, 'обязательное поле') || str_contains($joined, 'заполняйте только')) continue;
    $first = (string)($r[array_search('артикул', $head, true) !== false ? array_search('артикул', $head, true) : 1] ?? '');
    if (mb_strlen($first) > 80) continue; // строка-подсказка шаблона
    $data[] = $r;
  }
  return [$head, $data];
}
