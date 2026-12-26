<?php
/** Проверка каталога. Для экрана, страниц и CSV используется один и тот же отбор. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Не показываем ключи из URL и диагностических сообщений, даже если их вернула площадка. */
function av_audit_text(string $text): string {
  if (!strpbrk($text, "=:?@")) return $text;
  $text = preg_replace('~([?&](?:key|k|policy|key-pair-id|x-amz-[a-z-]+)=)[^&"\s<>]+~i', '$1[скрыто]', $text);
  $text = preg_replace('~(https?://)[^/\s@]+@~i', '$1', $text);
  return preg_replace('~\b((?:(?:x[-_])?api[-_]?key|(?:access[-_]?|refresh[-_]?)?token|client[-_]?secret|secret|password|authorization|signature|x-amz-signature|sig|auth)\s*[:=]\s*)(?:Bearer\s+)?[^\s&"<>;,]+~i', '$1[скрыто]', $text);
}

@set_time_limit(120);
$filterOnly = ($_SERVER['HTTP_X_AVITO_FILTER'] ?? '') === '1';
if ($filterOnly) {
  private_headers();
  header('Content-Type: text/html; charset=utf-8');
}
if ((isset($_GET['download']) || $filterOnly) && session_status() === PHP_SESSION_ACTIVE) session_write_close();

$filters = [
  'all'=>'Все товары', 'blocked'=>'Нужны данные', 'schema'=>'Ожидают схему', 'ready'=>'Готовы к XML',
  'excluded'=>'Вне отбора', 'active'=>'На Авито', 'moderation'=>'Отклонены или скрыты', 'warnings'=>'С предупреждениями',
  'missing_oem'=>'Без OEM', 'missing_codes'=>'Без пары кодов', 'previous_feed'=>'Были в XML, теперь с ошибками',
];
$param = static fn($key) => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
$filter = isset($filters[$param('filter')]) ? $param('filter') : 'all';
$query = trim(mb_substr($param('q'), 0, 100));
$catId = max(0, (int)$param('cat'));
$labels = avito_diagnostic_labels();
$selected = array_intersect_key($labels, array_flip(explode(',', $param('reason'))));
$catalog = admin_avito_list(true);
$cats = categories_all(false);
$rules = avito_cat_rules();
$numberTags = $classificationTags = $documentTags = $rows = $present = [];
$counts = array_fill_keys(array_keys($filters), 0);
$intersections = array_fill_keys(array_keys($labels), 0);
foreach ($catalog as $id => $row) {
  $p = $row['p'];
  $ad = $row['ad'];
  $item = $row['item'];
  if ($catId && $catId !== (int)$p['category_id']) continue;
  $slug = (string)($rules[(int)$p['category_id']]['leaf'] ?? '');
  $numbers=avito_xml_numbers($ad,$numberTags[$slug] ??= avito_schema_number_tags(avito_schema_fields($slug)));
  if ($query !== '') {
    $terms = array_merge([$id, $p['sku'], $p['name'], $ad['Title'] ?? '', $ad['OEM'] ?? '', $numbers['number'], $numbers['original'], $item['ad_id'] ?? '', $item['avito_id'] ?? ''],
      $row['oem_info']['candidates'] ?? [], $p['market_ids'] ?? [], $row['_source_skus'] ?? []);
    if (mb_stripos(implode(' ', $terms), $query) === false) continue;
  }
  $tags = $classificationTags[$slug] ??= avito_schema_classification_tags(avito_schema_fields($slug));
  $codes = array_intersect_key($ad, ['TNVED'=>true, 'OKPD2'=>true]);
  foreach ($tags as $tag => $kind) if (isset($ad[$tag])) $codes[$kind] = $ad[$tag];
  // Готовность новой версии и факт публикации старой версии независимы.
  $eligible = $p['published'] && in_array($row['reason'], ['', 'Не выбрано для выгрузки'], true);
  $state = !$eligible ? 'excluded' : (!empty($row['schema_missing']) ? 'schema' : ($row['problems'] ? 'blocked' : 'ready'));
  $status = [
    'all'=>true, $state=>true,
    'active'=>($item['avito_status'] ?? '') === 'active',
    'moderation'=>in_array($row['st']['k'], ['rejected','hidden'], true),
    'warnings'=>$p['published'] && $row['warnings'],
    'missing_oem'=>$p['published'] && empty($row['oem_info']['original']),
    'missing_codes'=>$p['published'] && (empty($codes['TNVED']) || empty($codes['OKPD2'])),
    'previous_feed'=>!empty($item['in_feed']) && (bool)$row['problems'],
  ];
  $keys = array_intersect_key($labels, array_flip(array_column($row['_diagnostic_issues'], 'key')));
  if (!empty($status[$filter])) $present += $keys;
  if (array_diff_key($selected, $keys)) continue;
  foreach ($status as $key => $matches) if ($matches) ++$counts[$key];
  if (empty($status[$filter])) continue;
  foreach ($keys as $key => $_) ++$intersections[$key];
  $rows[$id] = $row + ['xml_codes'=>$codes, 'xml_numbers'=>$numbers, 'audit_state'=>$state];
}
unset($catalog);
if (isset($_GET['download'])) {
  require __DIR__.'/avito-audit-csv.php';
  return;
}

$size = 50;
$pages = max(1, (int)ceil(count($rows) / $size));
$page = max(1, min($pages, (int)$param('page')));
$pageRows = array_slice($rows, ($page - 1) * $size, $size, true);
$facts = mp_product_sources(array_keys($pageRows));
$params = ['q'=>$query, 'filter'=>$filter, 'cat'=>$catId, 'reason'=>implode(',', array_keys($selected))];
$href = static function (array $changes = []) use ($params): string {
  $args = array_diff_assoc(array_replace($params, $changes), ['q'=>'', 'filter'=>'all', 'cat'=>0, 'reason'=>'', 'page'=>1]);
  return h('/admin/avito/audit' . ($args ? '?' . http_build_query($args) : ''));
};
$problemKinds = array_intersect_key($labels, $present + $selected);
$filtered = $filter !== 'all' || $selected || $catId || $query !== '';
$total = count($rows);
$xmlLabel = ['blocked'=>'Нужны данные', 'excluded'=>'Вне отбора', 'schema'=>'Ожидает схему', 'ready'=>'Готово'];
$canEdit = admin_can('products');
$owner = is_owner();
$issueNames = ['error'=>'Ошибка', 'warning'=>'Проверить', 'excluded'=>'Отбор', 'moderation'=>'Ответ Авито'];
$showIssue = static function (array $issue) use ($issueNames): void {
  $severity = $issue['severity'] ?? '';
  ?>
  <div class="audit-issue" data-severity="<?= h($severity) ?>">
    <p><b><?= h($issueNames[$severity] ?? 'Проверить') ?></b> · <strong><?= h($issue['label']) ?></strong></p>
    <?php if ($issue['detail'] !== '' && $issue['detail'] !== $issue['label']): ?><p><?= h(strtr(av_audit_text($issue['detail']), ['(wb)'=>'(Wildberries)', '(ozon)'=>'(Ozon)', '(ymarket)'=>'(Яндекс Маркет)'])) ?></p><?php endif; ?>
    <?php if ($issue['action'] !== ''): ?><p class="audit-action"><?= h(av_audit_text($issue['action'])) ?></p><?php endif; ?>
  </div>
<?php };
if (!$filterOnly): a_head('Авито · Проверка каталога', '/avito'); ?>
<div class="a-page-head audit-title">
  <div><h1>Проверка каталога</h1><p class="a-muted">Готовность новой версии XML и последний статус на Авито</p></div>
  <div class="a-head-btns">
    <a class="a-btn a-btn-ghost" href="/admin/avito/audit?download=1">Весь каталог в CSV</a>
    <a class="a-btn a-btn-soft" href="/admin/avito/audit?download=1&amp;format=xlsx">Весь каталог в Excel</a>
  </div>
</div>
<?= av_tabs('/audit') ?>
<?php endif; ?>
<div class="audit" data-avito-audit>
  <details open class="audit-filters a-card" data-audit-disclosure>
    <summary>Поиск и фильтры</summary>
    <form class="a-filters audit-search" action="/admin/avito/audit" method="get" data-avito-audit-filters>
      <label class="a-search"><?= a_icon('search') ?><input type="search" name="q" maxlength="100" placeholder="Название, артикул, OEM или ID" aria-label="Название, артикул, OEM или ID товара и объявления" value="<?= h($query) ?>"></label>
      <select name="cat" aria-label="Категория товара">
        <option value="0">Все категории</option>
        <?php foreach (av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $catId === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?>
      </select>
      <select name="filter" aria-label="Статус и дополнительные условия">
        <?php foreach ($filters as $key => $label): ?><option value="<?= h($key) ?>"<?= $filter === $key ? ' selected' : '' ?>><?= h($label) ?> · <?= $counts[$key] ?></option><?php endforeach; ?>
      </select>
      <input type="hidden" name="reason" value="<?= h($params['reason']) ?>">
      <button class="a-btn a-btn-primary">Показать</button>
    </form>
    <div data-audit-choices>
      <nav class="audit-states" aria-label="Состояние товара" data-avito-audit-statuses>
        <?php foreach (['all','blocked','schema','ready','excluded','active'] as $key): ?>
          <a data-avito-audit-link data-audit-filter="<?= $key ?>" href="<?= $href(['filter'=>$key]) ?>"<?= $key === $filter ? ' aria-current="true"' : '' ?>><?= h($filters[$key]) ?> <b><?= $counts[$key] ?></b></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($problemKinds): ?>
      <div class="audit-heading">
        <h2>Причины</h2>
        <?php if ($selected): ?><a data-avito-audit-link data-clear-reasons href="<?= $href(['reason'=>'']) ?>">Снять причины</a><?php endif; ?>
      </div>
      <p class="audit-note">У товара может быть несколько причин. Отметьте две или больше, чтобы найти товары со всеми выбранными причинами.</p>
      <nav class="audit-reasons" aria-label="Фильтр по причинам">
        <?php foreach ($problemKinds as $key => $label):
          $on = isset($selected[$key]);
          $next = $on ? array_diff_key($selected, [$key=>true]) : ($selected + [$key=>true]); ?>
          <a data-avito-audit-link data-reason="<?= h($key) ?>" href="<?= $href(['reason'=>implode(',',array_keys($next))]) ?>"<?= $on ? ' data-selected' : '' ?>>
            <span class="a-sr-m"><?= $on ? 'Убрать причину' : 'Добавить причину' ?></span>
            <span class="audit-check"  aria-hidden="true"></span>
            <span><?= h($label) ?></span> <b><?= $intersections[$key] ?></b>
          </a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>
      <?php if ($counts['schema'] && $filter === 'schema'): ?>
        <p class="audit-note"><?= $owner ? 'Загрузите поля раздела в' : 'Попросите владельца загрузить поля раздела в' ?> <a href="/admin/avito/categories">категориях Авито</a>.</p>
      <?php endif; ?>
      <?php if ($counts['previous_feed'] && $filter === 'previous_feed'): ?>
        <p class="audit-note">Товар есть в последнем файле, а новая версия пока не проходит проверку. Сверьте данные и статус на Авито.</p>
      <?php endif; ?>
    </div>
    <button type="button" class="a-btn a-btn-soft audit-collapse" data-audit-collapse hidden>Показать результаты</button>
  </details>
  <p class="a-sr-m" role="status" data-avito-audit-feedback></p>
  <div data-avito-audit-results>
    <div class="audit-heading audit-summary" id="audit-summary">
      <h2 tabindex="-1" data-audit-total><?= $total ? av_n($total, 'товар', 'товара', 'товаров') : 'Товары не найдены' ?></h2>
      <?php if ($filtered): ?><a data-avito-audit-link data-audit-clear href="/admin/avito/audit">Сбросить фильтры</a><?php endif; ?>
      <?php if ($total && $filtered): ?><a class="a-btn a-btn-soft" data-avito-audit-csv href="<?= $href(['download'=>1]) ?>">CSV по фильтру</a>
        <a class="a-btn a-btn-soft" data-avito-audit-xlsx href="<?= $href(['download'=>1,'format'=>'xlsx']) ?>">Excel по фильтру</a><?php endif; ?>
    </div>
    <?php if ($selected): ?><p class="audit-selected">Причины · <?= h(implode(' и ', $selected)) ?></p><?php endif; ?>
    <?php if (!$total): ?>
      <p class="audit-note"><?= $filtered ? 'Снимите одну из причин или измените запрос.' : 'В этом каталоге пока нет товаров.' ?></p>
    <?php else: ?>
    <ul class="a-card audit-list" aria-label="Проверенные позиции">
    <?php foreach ($pageRows as $id => $row):
      $id = (int)$id;
      $p = $row['p'];
      $p['_mp_sources'] = $facts[$id] ?? [];
      $row['p'] = $p;
      $sources = avito_diagnostic_sources($row);
      $issues = $row['_diagnostic_issues'];
      $priority = match ($filter) {
        'moderation'=>'avito', 'missing_codes'=>'missing_tnved', 'missing_oem'=>'oem',
        default=>match ($row['audit_state']) {
          'excluded'=>'excluded', 'schema'=>'category', default=>'',
        },
      };
      // Отдельные сообщения с одинаковой рекомендацией объединяем в одну причину.
      $grouped = [];
      foreach ($issues as $issue) {
        $group = $issue['key'].'|'.$issue['severity'];
        if (isset($grouped[$group])) $grouped[$group]['detail'] .= ' · '.$issue['detail'];
        else $grouped[$group] = $issue;
      }
      $highlights = [];
      foreach ($grouped as $key => $issue) {
        $chosen = $selected ? isset($selected[$issue['key']]) : $issue['key'] === $priority;
        if (!$chosen) continue;
        $highlights[] = $issue;
        unset($grouped[$key]);
        if (!$selected) break;
      }
      if (!$highlights && $grouped) $highlights[] = array_shift($grouped);
      $headline = $highlights[0] ?? null;
      $issues = array_values($grouped);
      $it = $row['item'];
      $active = ($it['avito_status'] ?? '') === 'active';
      $st = $row['st'];
      $avitoStatus = $active ? 'Опубликовано' : (in_array($st['k'], ['rejected','hidden','review','off'], true) ? $st['label'] : 'Нет статуса');
      $preview = '/admin/avito/preview/'.$id;
      $codeIssue = $owner && in_array($headline['key'] ?? '', ['conflict_tnved','missing_tnved','conflict_okpd2','missing_okpd2','documents'], true);
      $local = $row['audit_state']; ?>
      <li class="audit-item" id="audit-<?= $id ?>" data-audit-product="<?= $id ?>">
        <div class="audit-product">
          <h3><a href="<?= $preview ?>"><?= h($p['name']) ?></a></h3>
          <p>Арт. <?= h($p['sku']) ?> · ID <?= $id ?></p>
          <p><?= h($cats[$p['category_id']]['name'] ?? 'Без категории') ?></p>
        </div>
        <div class="audit-status">
          <p>XML · <a href="<?= $preview ?>#av-issues" data-xml-state="<?= h($local) ?>" title="Открыть проверку объявления <?= h($p['sku']) ?>"><?= h($xmlLabel[$local]) ?></a></p>
          <p>Авито · <b data-audit-active="<?= (int)$active ?>"><?= h($avitoStatus) ?></b></p>
          <?php if ($active && $st['k'] === 'rejected'): ?><p>Правки отклонены</p><?php endif; ?>
          <?php if ($local === 'ready' && !$row['in_feed']): ?><p><?= h($row['reason']) ?></p><?php endif; ?>
        </div>
        <div class="audit-primary">
          <?php if ($headline): foreach ($highlights as $issue) $showIssue($issue); else: ?><p>Замечаний к карточке нет.</p><?php endif; ?>
        </div>
        <details class="audit-more">
          <summary>Сверить источники<?= $issues ? ' · Ещё '.av_n(count($issues), 'причина', 'причины', 'причин') : '' ?></summary>
          <div class="audit-identifiers">
            <span>ID сайта <b><?= $id ?></b></span>
            <span>ID XML <b><?= h($it['ad_id'] ?? '') ?></b></span>
            <span>ID Авито <b><?= h(!empty($it['avito_id']) ? $it['avito_id'] : '—') ?></b></span>
            <?php if (!empty($it['status_at'])): ?><span>Статус изменился <?= h(av_when($it['status_at'])) ?></span><?php endif; ?>
          </div>
          <p><b>В расчёте XML</b> · ТН ВЭД <?= h($row['xml_codes']['TNVED'] ?? '—') ?> · ОКПД 2 <?= h($row['xml_codes']['OKPD2'] ?? '—') ?> · Номер <?= h($row['xml_numbers']['number'] ?: '—') ?> · Номер оригинала <?= h($row['xml_numbers']['original'] ?: '—') ?></p>
          <?php if ($row['oem_info']['source'] ?? ''): ?><p>OEM в карточке · <?= h($row['oem_info']['original'] ?: '—') ?> · <?= h($row['oem_info']['source']) ?></p><?php endif; ?>
          <?php if (!$sources): ?><p class="audit-note">По этой карточке нет сохранённых ответов маркетплейсов.</p><?php endif; ?>
          <?php foreach ($sources as $source): ?>
          <div class="audit-source">
            <div>
              <b><?= h($source['market']) ?></b>
              <?php if ($source['at'] !== ''): ?><p><?= h($source['at']) ?></p><?php endif; ?>
              <?php if ($owner && isset($source['shop_id'])): ?>
                <a href="/admin/shop/<?= (int)$source['shop_id'] ?>/products/mp#card-content">Отчёт импорта</a>
              <?php endif; ?>
            </div>
            <dl>
              <?php foreach (['id'=>'ID площадки','sku'=>'Артикул','tnved'=>'ТН ВЭД','okpd2'=>'ОКПД 2','oem'=>'OEM','documents'=>'Документы','status'=>'Проверка'] as $field=>$name): ?>
                <div><dt><?= h($name) ?></dt><dd><?= h(av_audit_text($source[$field] !== '' ? $source[$field] : '—')) ?></dd></div>
              <?php endforeach; ?>
            </dl>
          </div>
          <?php endforeach; ?>
          <?php foreach ($issues as $issue) $showIssue($issue); ?>
        </details>
        <div class="audit-actions">
          <?php if ($codeIssue): ?><a href="<?= $preview ?>#av-product-codes">Сверить коды</a>
          <?php elseif (($headline['key'] ?? '') === 'category'): ?><a href="/admin/avito/categories">Категории Авито</a>
          <?php elseif (($headline['key'] ?? '') === 'price'): ?><a href="/admin/avito?q=<?= rawurlencode($p['sku']) ?>#av-<?= $id ?>">Проверить цену</a>
          <?php else: ?><a href="<?= $preview ?>#av-issues">Предпросмотр</a><?php endif; ?>
          <?php if ($canEdit): ?><a href="/admin/products/<?= $id ?>">Карточка товара</a><?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
    </ul>
    <?php if ($pages > 1): ?>
    <nav class="audit-heading" aria-label="Страницы результатов">
      <?php if ($page > 1): ?><a class="a-btn a-btn-soft" data-avito-audit-link data-audit-page href="<?= $href(['page'=>$page-1]) ?>">Назад</a><?php endif; ?>
      <span>Страница <?= $page ?> из <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="a-btn a-btn-soft" data-avito-audit-link data-audit-page href="<?= $href(['page'=>$page+1]) ?>">Далее</a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php if (!$filterOnly) a_foot();
