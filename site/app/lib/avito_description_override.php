<?php
/** Редактор хранит только текст. Номера формируются заново при каждой сборке. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

function avito_description_override(array $p): string {
  // setting_raw учитывает выбранный кабинет и читает карту один раз за запрос.
  $entry = setting_raw('avito_description_overrides')[(int)($p['id'] ?? 0)] ?? null;
  return $entry && ($entry['created_at'] ?? '') === ($p['created_at'] ?? '') ? (string)$entry['text'] : '';
}

function avito_description_revision(array $p): string {
  return hash('sha256', serialize([shop_id('avito'), (int)$p['id'], $p['created_at'] ?? '',
    $p['sku'], $p['name'], avito_description_override($p)]));
}

const AVITO_DESCRIPTION_SKU_LINE = '~^\h*(?:[🔧🔩]\x{FE0F}?\h*)?Артикул(?:\h+комплекта)?\h*[:：]\h*([^\n]*)$~imu';

/** Only remove whole generated lines, including those pasted before the format change. */
function avito_description_without_numbers(string $text): string {
  return trim(preg_replace([
    AVITO_DESCRIPTION_SKU_LINE,
    '~^\h*(?:[🔧🔩]\x{FE0F}?\h*)?(?:Оригинальные\h+номера\h*\(OEM\)|Оригинальный\h+номер\h*\(OEM\)|OEM|Номер(?:а)?\h+OEM|(?:Номер\h+оригинальной\h+запчасти|Номера\h+оригинальных\h+запчастей)\h*\(OEM\))\h*[:：][^\n]*$~imu',
  ], '', $text), " \t\n\r");
}

function avito_description_manual_text(string $raw): string {
  if (strlen($raw) > AVITO_DESC_MAX * 4 || !mb_check_encoding($raw, 'UTF-8'))
    throw new DomainException('Проверьте длину и кодировку описания.');
  $raw = str_replace(["\r\n", "\r"], "\n", $raw);
  $raw = avito_description_without_numbers($raw);
  if (preg_match('~[<>]|&(?:#\d+|#x[\da-f]+|[a-z]+);|[^\P{C}\n\t]~iu', $raw))
    throw new DomainException('Вставьте обычный текст без разметки и скрытых символов.');
  $safe = avito_clean_card_description($raw);
  $text = $safe['text'];
  if ($safe['removed'] || preg_match('~(?:@|₽|\b[\p{L}\d-]+\.(?:ru|рф|su|com|net|org|pro|me|io|shop|online|by|kz|site|cc|link|click|app|store)\b|(?<!\d)(?:[78][\h().-]*)?9(?:[\h().-]*\d){9}(?!\d)|\b(?:цена|цены|руб(?:лей|ля)?|акци[яию]|скидк[аиу]|распродажа|купите|промокод|телефон|позвоните|звоните|бесплатно|вотсап)\b)~iu', $text))
    throw new DomainException('Уберите рекламу, контакты, ссылки, повторы и списки поисковых запросов или совместимости.');
  if ($text === '') throw new DomainException('Добавьте описание детали. Артикул и номера OEM сайт укажет сам.');
  return $text;
}

function avito_description_manual_build(string $text, array $p, array $oemInfo): string {
  $text = avito_description_without_numbers($text);
  $numbers = array_filter([avito_description_sku($p), avito_description_oem($oemInfo['originals'] ?? [])]);
  return $text . ($numbers ? "\n\n" . implode("\n", $numbers) : '');
}

function avito_description_save(int $id, string $revision, ?string $raw): void {
  if (!is_owner()) throw new DomainException('Изменять описание Авито может только владелец.');
  $text = $raw === null ? null : avito_description_manual_text($raw);
  $db = db();
  $db->beginTransaction();
  try {
    unset($GLOBALS['avtom_settings_cache'][shop_key('avito_description_overrides')]);
    $product = q_one('SELECT id, created_at, sku, name FROM products WHERE id=?', [$id]);
    if (!$product || !hash_equals(avito_description_revision($product), $revision))
      throw new DomainException('Карточка или описание изменились. Сверьте актуальный текст перед сохранением.');
    $map = setting_raw('avito_description_overrides') ?? [];
    if ($text === null) {
      unset($map[$id]);
    } else {
      $row = avito_catalog([$id])[$id] ?? null;
      if (!$row) throw new DomainException('Карточка недоступна в этом кабинете.');
      $limit = AVITO_DESC_MAX;
      $leaf = avito_cat_rules()[(int)$row['p']['category_id']]['leaf'] ?? '';
      $slug = avito_leaves()[$leaf]['slug'] ?? '';
      foreach ($slug ? avito_schema_fields($slug) : [] as $field) {
        if (($field['tag'] ?? '') !== 'Description') continue;
        $rule = avito_schema_rules_for_payload($field['content'] ?? [], ['input','select'], $row['ad']);
        $max = (int)($rule['values_range']['max'] ?? 0);
        if ($max > 0) $limit = min($limit, $max);
      }
      if (mb_strlen(avito_description_manual_build($text, $product, $row['oem_info'])) > $limit)
        throw new DomainException('Сократите текст. Вместе с артикулом и номерами OEM допустимо до '.$limit.' знаков.');
      $map[$id] = ['created_at' => $product['created_at'] ?? '', 'text' => $text];
    }
    setting_save('avito_description_overrides', $map);
    avito_touch();
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    avito_catalog_reset();
    throw $e;
  }
}
