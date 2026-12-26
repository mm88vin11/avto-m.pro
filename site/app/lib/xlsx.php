<?php
/**
 * Импорт и потоковая выгрузка CSV и Excel (.xlsx) без внешних библиотек.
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
  $x = static function ($name) use ($z) {
    $meta = $z->statName($name);
    if (!$meta) return null;
    if ($meta['size']>64*1024*1024) throw new DomainException('Лист слишком большой. Разделите таблицу на несколько файлов.');
    $s = $z->getFromName($name);
    if ($s === false || stripos($s,'<!DOCTYPE') !== false) throw new DomainException('Не удалось прочитать таблицу Excel.');
    return $s;
  };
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
  $complete = false;
  $cells = 0;
  while ($r->read()) {
    if ($r->nodeType === XMLReader::END_ELEMENT && $r->name === 'worksheet') $complete = true;
    if ($r->nodeType === XMLReader::ELEMENT && $r->name === 'row') { $row = []; }
    elseif ($r->nodeType === XMLReader::ELEMENT && $r->name === 'c') {
      $address = $r->getAttribute('r');
      if (!preg_match('~^[A-Z]{1,3}[0-9]+$~D',(string)$address)) throw new DomainException('Проверьте адрес ячейки в Excel.');
      $col = xlsx_col($address);
      if ($col>=16384) throw new DomainException('Превышен предел столбцов Excel.');
      $type = (string)$r->getAttribute('t');
      $val = '';
      if ($r->isEmptyElement) $row[$col] = '';
    }
    elseif ($r->nodeType === XMLReader::ELEMENT && ($r->name === 'v' || $r->name === 't') && $row !== null) {
      $txt = $r->readString();
      if ($r->name === 'v') $val = $type === 's' ? ($shared[(int)$txt] ?? '') : ($type === 'b' ? ($txt ? 'да' : 'нет') : $txt);
      else $val .= $txt;
      $row[$col] = $val;
    }
    elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->name === 'row' && $row !== null) {
      if ($row) {
        $width = max(array_keys($row))+1;
        $cells += $width;
        if ($cells>2000000) throw new DomainException('Слишком много ячеек. Уберите лишние столбцы или разделите таблицу.');
        $full = array_fill(0, $width, '');
        foreach ($row as $k=>$v) $full[$k] = trim((string)$v);
        $rows[] = $full;
      } else $rows[] = [];
      $row = null;
      if (count($rows)>$maxRows) throw new DomainException('Слишком много строк в таблице. Разделите её на несколько файлов.');
    }
  }
  $r->close();
  if (!$complete) throw new DomainException('Не удалось прочитать лист целиком. Откройте и пересохраните файл Excel.');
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
  $catalog = array_slice($head,0,4) === ['артикул','название','категория','производитель'] && in_array('совместимость',$head,true);
  $data = [];
  foreach (array_slice($rows, $hi + 1) as $r) {
    if ($catalog) { $data[] = $r; continue; }
    if (!array_filter($r, fn($c) => $c !== '' && $c !== null)) continue;
    $joined = mb_strtolower(implode(' ', array_slice($r, 0, 6)));
    if (str_contains($joined, 'обязательное поле') || str_contains($joined, 'заполняйте только')) continue;
    $first = (string)($r[array_search('артикул', $head, true) !== false ? array_search('артикул', $head, true) : 1] ?? '');
    if (mb_strlen($first) > 80) continue; // строка-подсказка шаблона
    $data[] = $r;
  }
  return [$head, $data];
}

/** Excel может распознать формулу в текстовой ячейке CSV после пробелов или невидимых знаков. */
function table_csv_text($value): string {
  $s = (string)$value;
  return preg_match('~^[\p{C}\s]*[=+@\-]|^[\t\r\n]~u', $s) ? "'".$s : $s;
}

/** Считываем целую запись, включая переводы строк внутри полей. Разделитель определяет заголовок. */
function table_csv_rows(string $raw): array {
  if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
  $raw = preg_replace('~^\xEF\xBB\xBF~', '', $raw);
  $first = strtok($raw, "\r\n");
  if ($first === false) throw new DomainException('CSV пуст. Добавьте заголовки и строки товаров.');
  $separator = count(str_getcsv($first, ';', '"', '')) >= count(str_getcsv($first, ',', '"', '')) ? ';' : ',';
  $file = fopen('php://temp', 'w+');
  try {
    fwrite($file, $raw);
    rewind($file);
    $rows = [];
    while (($row = fgetcsv($file, 0, $separator, '"', '')) !== false) {
      if ($row === [null]) continue;
      $rows[] = $row;
    }
    // Снимаем защитный апостроф только в нашем шаблоне, чтобы не изменить артикулы сторонних таблиц.
    if (array_slice($rows[0] ?? [], 0, 4) === ['Артикул','Название','Категория','Производитель'] &&
        in_array('Совместимость', $rows[0], true)) {
      foreach ($rows as &$row) foreach ($row as &$v) {
        if (str_starts_with((string)$v, "'") && table_csv_text(substr($v,1)) === $v) $v = substr($v,1);
      }
      unset($row, $v);
    }
    return table_with_header($rows);
  } finally { fclose($file); }
}

/**
 * Потоковая выгрузка одного листа. В памяти только текущая строка, сборка файла до выдачи заголовков.
 * XLSX содержит текстовые ячейки для кодов, телефонов и артикулов. Цены отмечаем явно.
 */
final class AdminTableExport {
  private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
  private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
  private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';
  private const TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
  private bool $excel;
  private $file;
  private int $line = 0;
  private array $letters = [];

  public function __construct(private string $name, private string $sheet, array $header, private array $numeric = []) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $this->excel = ($_GET['format'] ?? '') === 'xlsx' && class_exists('ZipArchive');
    $this->file = tmpfile();
    if (!$this->file) throw new RuntimeException('Не удалось подготовить файл выгрузки.');
    if ($this->excel) {
      $cols = '';
      foreach ($header as $i => $title) {
        $letter = '';
        $n = $i + 1;
        for ($j=$n; $j; $j=intdiv($j-1,26)) $letter = chr(65+($j-1)%26).$letter;
        $this->letters[] = $letter;
        $width = max(18,min(44,mb_strlen($title)+6));
        if (in_array($title,['Название','Комментарий','Заголовок','Совместимость','Подробности','Что сделать'],true)) $width = 48;
        $cols .= '<col min="'.$n.'" max="'.$n.'" width="'.$width.'" customWidth="1"/>';
      }
      $this->write('<worksheet xmlns="'.self::MAIN.'"><sheetViews><sheetView workbookViewId="0">'.
        '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'.
        '<cols>'.$cols.'</cols><sheetData>');
    } else {
      $this->write("\xEF\xBB\xBF");
    }
    $this->row($header);
  }

  private function write(string $bytes): void {
    if (fwrite($this->file,$bytes)!==strlen($bytes)) throw new RuntimeException('Не удалось записать таблицу.');
  }

  public function row(array $values): void {
    if (!$this->excel) {
      if (fputcsv($this->file, array_map('table_csv_text',$values), ';', '"', '', "\r\n")===false)
        throw new RuntimeException('Не удалось записать CSV.');
      return;
    }
    $line = ++$this->line;
    $xml = '<row r="'.$line.'">';
    foreach ($values as $i => $value) {
      $ref = $this->letters[$i].$line;
      $text = (string)$value;
      if ($line>1 && in_array($i,$this->numeric,true) && is_numeric($text)) {
        $xml .= '<c r="'.$ref.'" t="n"><v>'.$text.'</v></c>';
        continue;
      }
      if (strlen($text)>32767 && mb_strlen($text)>32767) {
        // CSV не имеет ограничения Excel в 32 767 символов на ячейку. Не обрезаем данные молча.
        while (ob_get_level()) ob_end_clean();
        private_headers();
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Ячейка '.$ref.' превышает предел Excel в 32 767 символов. Вернитесь к списку и скачайте CSV.');
      }
      $text = htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
      $xml .= '<c r="'.$ref.'" t="inlineStr" s="'.($line===1 ? 1 : 2).'"><is><t xml:space="preserve">'.$text.'</t></is></c>';
    }
    $this->write($xml.'</row>');
  }

  private function pack(string $path): void {
    $this->write('</sheetData><autoFilter ref="A1:'.end($this->letters).$this->line.'"/></worksheet>');
    fflush($this->file);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Не удалось создать Excel.');
    $parts = [
      '[Content_Types].xml'=>'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
        '<Default Extension="xml" ContentType="application/xml"/>'.
        '<Override PartName="/xl/workbook.xml" ContentType="'.self::TYPE.'sheet.main+xml"/>'.
        '<Override PartName="/xl/styles.xml" ContentType="'.self::TYPE.'styles+xml"/>'.
        '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="'.self::TYPE.'worksheet+xml"/></Types>',
      '_rels/.rels'=>'<Relationships xmlns="'.self::PACKAGE.'">'.
        '<Relationship Id="rId1" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      'xl/workbook.xml'=>'<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::REL.'"><sheets>'.
        '<sheet name="'.htmlspecialchars($this->sheet,ENT_XML1|ENT_QUOTES,'UTF-8').'" sheetId="1" r:id="rId1"/></sheets></workbook>',
      'xl/_rels/workbook.xml.rels'=>'<Relationships xmlns="'.self::PACKAGE.'">'.
        '<Relationship Id="rId1" Type="'.self::REL.'/worksheet" Target="worksheets/sheet1.xml"/>'.
        '<Relationship Id="rId2" Type="'.self::REL.'/styles" Target="styles.xml"/></Relationships>',
      'xl/styles.xml'=>'<styleSheet xmlns="'.self::MAIN.'">'.
        '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'.
        '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'.
        '<borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'.
        '<cellXfs count="3"><xf xfId="0" fontId="0" numFmtId="0" fillId="0" borderId="0"/>'.
        '<xf xfId="0" fontId="1" numFmtId="0" fillId="0" borderId="0" applyFont="1"/><xf xfId="0" fontId="0" numFmtId="49" fillId="0" borderId="0" applyNumberFormat="1"/></cellXfs>'.
        '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
    ];
    foreach ($parts as $name=>$xml) if (!$zip->addFromString($name,$xml)) throw new RuntimeException('Не удалось записать Excel.');
    $sheet = 'xl/worksheets/sheet1.xml';
    if (!$zip->addFile(stream_get_meta_data($this->file)['uri'],$sheet) ||
        !$zip->setCompressionName($sheet,ZipArchive::CM_DEFLATE,1) || !$zip->close())
      throw new RuntimeException('Не удалось завершить Excel.');
  }

  public function download(): never {
    $path = null;
    try {
      if ($this->excel) {
        $path = tempnam(cfg('data_dir'),'xlsx-');
        if (!$path) throw new RuntimeException('Не удалось подготовить Excel.');
        register_shutdown_function(static function () use ($path) { if (is_file($path)) unlink($path); });
        $this->pack($path);
      } else rewind($this->file);
      while (ob_get_level()) ob_end_clean();
      private_headers();
      header('Content-Type: '.($this->excel ? self::TYPE.'sheet' : 'text/csv; charset=utf-8'));
      header('Content-Disposition: attachment; filename="'.$this->name.($this->excel ? '.xlsx' : '.csv').'"');
      if ($this->excel) readfile($path);
      else fpassthru($this->file);
    } finally {
      if ($path && is_file($path)) unlink($path);
      fclose($this->file);
    }
    exit;
  }
}
