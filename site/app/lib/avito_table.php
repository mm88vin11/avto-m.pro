<?php
/** Чтение снимка OnlineTables. Никаких внешних запросов, вычисления формул или распаковки на диск. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

/**
 * Словарь общий для чтения OnlineTables и проверки перед отправкой.
 * Оставляем ключи, с которыми уже работают импорт текста и сверка документов.
 * @return array{string,string}|null [ключ строки таблицы, тег XML]
 */
function avito_table_column(string $label): ?array {
  static $known=null;
  if ($known===null) {
    $primary=[
      'Id'=>'Уникальный идентификатор объявления', 'AvitoId'=>'Номер объявления на Авито',
      'ContactPhone'=>'Номер телефона', 'Address'=>'Адрес', 'SellerAddressID'=>'Идентификатор адреса',
      'Description'=>'Описание объявления', 'Title'=>'Название объявления', 'TNVED'=>'ТН ВЭД',
      'OKPD2'=>'ОКПД 2', 'Price'=>'Цена', 'OEM'=>'Номер детали OEM', 'OriginalOEM'=>'Номер оригинала',
    ];
    $secondary=[
      'ContactMethod'=>'Способ связи', 'Category'=>'Категория', 'Images'=>'Ссылки на фото',
      'WeightForDelivery'=>'Вес (Для Доставки)', 'LengthForDelivery'=>'Длина (Для Доставки)',
      'HeightForDelivery'=>'Высота (Для Доставки)', 'WidthForDelivery'=>'Ширина (Для Доставки)',
      'NoDocuments'=>'Документы не нужны', 'Certificate'=>'Сертификат', 'Declaration'=>'Декларация',
      'GoodsType'=>'Вид товара', 'AdType'=>'Вид объявления', 'ProductType'=>'Тип товара',
      'SparePartType'=>'Вид запчасти', 'EngineSparePartType'=>'Тип детали двигателя',
      'BodySparePartType'=>'Тип детали кузова', 'Condition'=>'Состояние', 'Originality'=>'Происхождение',
      'Availability'=>'Доступность', 'Brand'=>'Производитель', 'CountryExpedition'=>'Страна происхождения товара',
      'NDS'=>'Включая НДС', 'CompatibleCars'=>'Авто для которых подходит запчасть',
    ];
    $variants=['TNVED'=>['ТНВЭД','tn_ved'], 'OKPD2'=>['ОКПД2','okpd_2']];
    foreach ($primary+$secondary as $tag=>$caption) {
      $column=[isset($primary[$tag]) ? $tag : $caption, $tag];
      // Разделители допустимы на границе слов тега. Нельзя отбрасывать
      // произвольную пунктуацию: новый столбец мог иметь иной смысл.
      $snake=preg_replace('~(?<=[a-z])(?=[A-Z])~','_',$tag);
      foreach ([$caption,$tag,$snake,str_replace('_',' ',$snake),...($variants[$tag]??[])] as $alias) {
        foreach ([$alias,mb_strtolower($alias)] as $key) {
          if (isset($known[$key]) && $known[$key]!==$column) throw new LogicException('Неоднозначное поле Авито.');
          $known[$key]=$column;
        }
      }
    }
  }
  if (isset($known[$label])) return $known[$label];
  // Пробелы, переносы строк и BOM меняем только в заголовках, никогда в значениях.
  $key=trim(preg_replace('~[\s\p{Z}\x{FEFF}]+~u',' ',$label)??'', ' ');
  return $known[mb_strtolower($key)]??null;
}

function avito_table_rows(string $path): array {
  return avito_read_workbook($path, static fn(AvitoTableReader $reader) => $reader->rows());
}

/** Общий контроль размера, структуры и закрытия XLSX для двух разных форматов Авито. */
function avito_read_workbook(string $path, callable $read): array {
  if (!class_exists('ZipArchive') || !class_exists('XMLReader')) {
    throw new DomainException('Для сверки таблиц Авито нужны расширения ZipArchive и XMLReader.');
  }
  if ($path === '' || str_contains($path, "\0") || str_contains($path, '://') || !is_file($path)
      || !($bytes = filesize($path)) || $bytes > 16 * 1024 * 1024) {
    throw new DomainException('Не удалось прочитать таблицу Авито. Максимальный размер XLSX — 16 МБ.');
  }
  $zip = new ZipArchive();
  if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
    throw new DomainException('Снимок Авито не является исправным файлом XLSX.');
  }
  $old = libxml_use_internal_errors(true);
  libxml_clear_errors();
  try {
    return $read(new AvitoTableReader($zip));
  } finally {
    $zip->close();
    libxml_clear_errors();
    libxml_use_internal_errors($old);
  }
}

final class AvitoTableReader {
  private array $shared = [];
  private int $cells = 0;
  private int $textBytes = 0;

  public function __construct(private ZipArchive $zip) {
    $total = 0;
    $names = [];
    if ($zip->numFiles > 1024) throw new DomainException('В таблице Авито слишком много вложений.');
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $entry = $zip->statIndex($i);
      if (!$entry || ($entry['encryption_method'] ?? 0) !== 0 || $entry['size'] < 0
          || $entry['size'] > 24 * 1024 * 1024 || ($total += $entry['size']) > 64 * 1024 * 1024) {
        throw new DomainException('Таблица Авито защищена или превышает допустимый размер после распаковки.');
      }
      $name = strtolower($entry['name']);
      if (isset($names[$name]) || preg_match('~^/|\\\\|(?:^|/)\.\.?(?:/|$)~', $name)) {
        throw new DomainException('В архиве Авито обнаружены неоднозначные имена файлов.');
      }
      $names[$name] = true;
    }
  }

  /** Передаём узлы по очереди, не собирая DOM целого листа в памяти. */
  private function nodes(string $name, string $root): Generator {
    $stat = $this->zip->statName($name);
    $data = $stat ? @$this->zip->getFromName($name, $stat['size'] + 1) : false;
    $xml = new XMLReader();
    if (!$data || strlen($data) !== $stat['size'] || crc32($data) !== $stat['crc']
        || str_contains($data, "\0") || stripos($data, '<!DOCTYPE') !== false
        || !$xml->XML($data, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
      throw new DomainException('Не удалось проверить содержимое таблицы Авито.');
    }
    unset($data);
    $valid = false;
    try {
      while ($xml->read()) {
        if ($xml->nodeType === XMLReader::DOC_TYPE || $xml->depth > 32) {
          throw new DomainException('Недопустимая структура XML в таблице Авито.');
        }
        if ($xml->nodeType !== XMLReader::ELEMENT && $xml->nodeType !== XMLReader::END_ELEMENT) continue;
        if ($xml->depth === 0 && $xml->nodeType === XMLReader::ELEMENT) $valid = $xml->localName === $root;
        yield $xml;
      }
      if (!$valid || libxml_get_last_error()) throw new DomainException('Повреждён XML в таблице Авито.');
    } finally {
      $xml->close();
    }
  }

  /** Не предполагаем, что номера sheetN совпадают с порядком вкладок в книге. */
  private function sheets(): array {
    $targets = $sheets = [];
    foreach ($this->nodes('xl/_rels/workbook.xml.rels', 'Relationships') as $xml) {
      if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'Relationship') continue;
      if (!str_ends_with((string)$xml->getAttribute('Type'), '/worksheet')) continue;
      $id = (string)$xml->getAttribute('Id');
      $target = (string)$xml->getAttribute('Target');
      if (!$id || isset($targets[$id]) || $xml->getAttribute('TargetMode') === 'External'
          || !preg_match('~^(?:/xl/)?(worksheets/[A-Za-z0-9_-]+\.xml)$~D', $target, $match)) {
        throw new DomainException('Не удалось подтвердить адрес листа таблицы Авито.');
      }
      $targets[$id] = 'xl/'.$match[1];
    }
    foreach ($this->nodes('xl/workbook.xml', 'workbook') as $xml) {
      if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'sheet') continue;
      $id = $xml->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
      if (!isset($targets[$id]) || isset($sheets[$targets[$id]])) {
        throw new DomainException('Не удалось подтвердить список листов таблицы Авито.');
      }
      $sheets[$targets[$id]] = true;
    }
    return array_keys($sheets);
  }

  private function loadStrings(): void {
    if ($this->zip->locateName('xl/sharedStrings.xml') === false) return;
    $index = null;
    foreach ($this->nodes('xl/sharedStrings.xml', 'sst') as $xml) {
      if ($xml->localName === 'si') {
        if ($xml->nodeType === XMLReader::END_ELEMENT) {
          $index = null;
        } else {
          $index = count($this->shared);
          if ($index >= 150000) throw new DomainException('Слишком много общих строк в таблице Авито.');
          $this->shared[$index] = '';
          if ($xml->isEmptyElement) $index = null;
        }
      } elseif ($index !== null && $xml->localName === 't' && $xml->nodeType === XMLReader::ELEMENT) {
        $this->shared[$index] .= $xml->readString();
        if (strlen($this->shared[$index]) > 131072) throw new DomainException('В таблице Авито слишком длинная общая строка.');
      }
    }
  }

  /** В выгрузке владельца читаем до конца даже справочные листы для проверки формул. */
  public function ownerSheets(): Generator {
    for ($i=0; $i<$this->zip->numFiles; $i++) {
      if (preg_match('~^xl/(?:vbaProject\.bin|macrosheets/|externalLinks/|embeddings/)~i', $this->zip->getNameIndex($i))) {
        throw new DomainException('Используйте обычный XLSX Авито без макросов, вложений и внешних связей.');
      }
    }
    $this->loadStrings();
    foreach ($this->sheets() as $path) yield $this->sheetRows($path, true);
  }

  private function sheetRows(string $path, bool $valuesOnly=false): Generator {
    $row = $col = null;
    $type = '';
    $number = 0;
    foreach ($this->nodes($path, 'worksheet') as $xml) {
      $start = $xml->nodeType === XMLReader::ELEMENT;
      $tag = $xml->localName;
      if ($valuesOnly && $start && $tag==='f') {
        throw new DomainException('В XLSX есть формула. Загрузите исходную выгрузку Авито без формул.');
      }
      if ($tag === 'row' && $xml->depth === 2) {
        if ($start) {
          $next = (int)($xml->getAttribute('r') ?? ($number + 1));
          if ($next <= $number || $next > 1048576) throw new DomainException('Нарушен порядок строк в таблице Авито.');
          $number = $next;
          $row = $xml->isEmptyElement ? null : [];
        } else {
          if ($row) yield $number => $row;
          $row = null;
        }
      } elseif ($tag === 'c' && $xml->depth === 3 && $row !== null) {
        if (!$start) {
          $col = null;
          continue;
        }
        if (++$this->cells > 600000) throw new DomainException('Слишком много ячеек в таблице Авито.');
        if (!preg_match('~^([A-Z]{1,3})([1-9][0-9]{0,6})$~D', (string)$xml->getAttribute('r'), $match)
            || (int)$match[2] !== $number || array_key_exists($match[1], $row)) {
          throw new DomainException('Не удалось определить положение ячейки в таблице Авито.');
        }
        $col = $match[1];
        $type = $xml->getAttribute('t') ?? 'n';
        $hasValue = false;
        if ($valuesOnly && !in_array($type, ['n','s','inlineStr','str','b','d'], true)) {
          throw new DomainException('В XLSX ошибка или неизвестный тип ячейки '.$col.$number.'.');
        }
        $row[$col] = $type === 'e' ? null : '';
        if ($xml->isEmptyElement) $col = null;
      } elseif ($start && $col !== null) {
        // Не используем даже кэш формулы. После определения заголовка отличим
        // критичное поле объявления от подсказок и статусов служебного листа.
        if ($tag === 'f') $row[$col] = null;
        if ($row[$col] === null || ($tag !== 'v' && $tag !== 't')) continue;
        if ($valuesOnly && (($tag==='t')!==($type==='inlineStr') || ($hasValue && $tag==='v'))) {
          throw new DomainException('Неоднозначное значение в ячейке '.$col.$number.'.');
        }
        $hasValue = true;
        $value = $xml->readString();
        if ($type === 's') {
          if (!preg_match('~^(?:0|[1-9][0-9]{0,5})$~D', $value) || !isset($this->shared[$value])) {
            throw new DomainException('Повреждена ссылка на строку в таблице Авито.');
          }
          $value = $this->shared[$value];
        }
        if (($this->textBytes += strlen($value)) > 32 * 1024 * 1024 || strlen($row[$col]) + strlen($value) > 131072) {
          throw new DomainException('Превышен объём данных в таблице Авито.');
        }
        $row[$col] .= $value;
      }
    }
  }

  /** Листы разных категорий имеют разный состав и порядок полей. */
  public function rows(): array {
    $this->loadStrings();
    $result = [];
    $fields = 0;
    foreach ($this->sheets() as $path) {
      $columns = [];
      foreach ($this->sheetRows($path) as $number => $row) {
        if (!$columns) {
          // В книге чередуются листы объявлений и справочники.
          if ($number > 4) break;
          $header = [];
          foreach ($row as $col => $label) {
            if ($label === null) continue;
            $label = trim($label);
            if ($label === '') continue;
            $header[$col] = avito_table_column($label)[0] ?? $label;
          }
          if (count($header) > 1024) throw new DomainException('Слишком много столбцов в таблице Авито.');
          $keys = array_flip($header);
          if (!isset($keys['Id']) && !isset($keys['AvitoId'], $keys['Title'])) continue;
          if (!isset($keys['Id'], $keys['Title'], $keys['Description']) || count($header) !== count($keys)) {
            throw new DomainException('Не удалось однозначно определить поля объявлений в таблице Авито.');
          }
          $columns = $header;
          continue;
        }
        foreach ($row as $col=>$value) {
          if (!isset($columns[$col]) && $value!=='')
            throw new DomainException('У ячейки '.$col.$number.' нет заголовка. Проверьте исходную таблицу Авито.');
        }
        $ad = [];
        foreach ($columns as $col => $tag) {
          if (array_key_exists($col, $row) && $row[$col] === null) {
            if (in_array($tag, ['Ошибка','Ошибки'], true)) continue;
            throw new DomainException('В поле объявления есть формула или ошибка в ячейке '.$col.$number.'. Нужна копия со значениями.');
          }
          $ad[$tag] = $row[$col] ?? '';
        }
        $id = $ad['Id'];
        // Official OnlineTables headers are followed by requiredness and help rows.
        if (($number===3 && str_starts_with($id,'Обязат')) || ($number===4 && str_starts_with($id,'Подроб'))) continue;
        if ($id === '' && !array_filter($ad, 'strlen')) continue;
        if ($id === '' || trim($id) !== $id || strlen($id) > 256 || isset($result[$id])) {
          throw new DomainException('В таблице Авито пустой, некорректный или повторный идентификатор объявления в строке '.$number.'.');
        }
        if (count($result) >= 10000 || ($fields += count($ad)) > 400000) throw new DomainException('В таблице Авито слишком много полей.');
        $result[$id] = $ad;
      }
    }
    if (!$result) throw new DomainException('В таблице Авито не найдены строки объявлений.');
    return $result;
  }
}
