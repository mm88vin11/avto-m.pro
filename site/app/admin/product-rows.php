<?php if (!defined('AVTOM')) exit; ?>
    <ul class="a-plist" data-product-rows<?= !$listQuery && $page === 1 ? ' data-product-order="/admin/products/order"' : '' ?>>
      <?php foreach ($rows as $rowIndex=>$p): [$pf, $pe] = $p['ph'] ? explode('|', $p['ph']) : [null, null]; ?>
      <?php $import = json_decode($p['import_stamp'] ?? 'null', true) ?: [];
        $importDate = $p['imported_new'] ? ($import['created'] ?? $p['created_at']) : ($import['updated'] ?? $p['imported_at']); ?>
      <li class="a-prow catalog-row" id="product-row-<?= (int)$p['id'] ?>" data-id="<?= (int)$p['id'] ?>">
        <input form="bulk-remove" name="ids[]" value="<?= (int)$p['id'] ?>" type="checkbox" aria-label="Выбрать <?= h($p['sku']) ?>">
        <?php if (!$listQuery): ?><div class="row-order">
          <button type="button" class="a-drag a-icon-btn" draggable="true" title="Перетащить. Клавиши вверх и вниз перемещают товар" aria-label="Переместить товар"><?= a_icon('dots') ?></button>
          <button type="button" class="a-icon-btn" data-product-move="-1" aria-label="Переместить выше">↑</button>
          <button type="button" class="a-icon-btn" data-product-move="1" aria-label="Переместить ниже">↓</button>
          <input type="number" min="1" max="<?= $total ?>" value="<?= $offset+$rowIndex+1 ?>" aria-label="Позиция товара" title="Введите позицию и нажмите Enter" data-product-position>
        </div><?php endif; ?>
        <a class="a-prow-img" aria-label="Открыть карточку <?= h($p['sku']) ?>" href="<?= h('/admin/products/'.(int)$p['id'].'?'.http_build_query(['list'=>$listBack])) ?>"><?php if ($pf): ?><img src="<?= h(img_url(['file' => $pf, 'ext' => $pe], 400)) ?>" alt="" loading="lazy"><?php else: ?><?= a_icon('photo') ?><?php endif; ?></a>
        <a class="a-prow-main" href="<?= h('/admin/products/'.(int)$p['id'].'?'.http_build_query(['list'=>$listBack])) ?>"><b data-row-name><?= h($p['name']) ?></b></a>
        <div class="row-sku">
          <?php if ($importDate): ?><span class="a-import-badge"><?= $p['imported_new'] ? 'Добавлен' : 'Обновлён' ?> <?= h(date('d.m.Y', strtotime($importDate))) ?></span><?php endif; ?>
          <?php if ($p['draft_at']): ?><a class="a-import-badge a-draft-badge" href="<?= h('/admin/products/'.(int)$p['id'].'?'.http_build_query(['list'=>$listBack])) ?>">Правки ждут публикации</a><?php endif; ?>
          <small><span data-row-sku><?= h($p['sku']) ?></span><span data-row-category><?= h($cats[$p['category_id']]['name'] ?? 'без категории') ?></span></small>
          <button type="button" class="a-icon-btn" data-copy="<?= h($p['sku']) ?>" aria-label="Скопировать артикул" title="Скопировать артикул"><?= a_icon('copy') ?></button>
          <?php $wbNm=mp_wb_product_nm($plinks[$p['id']]); ?>
          <small class="row-orders-count"<?= $wbNm===''?' hidden':'' ?>><?php if ($wbNm!==''): ?>Артикул WB: <?= h($wbNm) ?><?php if ($sales): ?> · Заказы WB за 30 дней: <?= (int)($sales[$wbNm] ?? 0) ?><?php endif; endif; ?></small>
          <?php $avitoLabel=$plinks[$p['id']]['avito_label']??''; ?>
          <small data-product-avito-status<?= $avitoLabel===''?' hidden':'' ?>><?= $avitoLabel!=='' ? 'Авито · '.h($avitoLabel) : '' ?></small>
        </div>
        <div class="row-quick-actions">
        <div class="row-destinations">
          <a class="a-btn a-btn-ghost" href="<?= h('/admin/products/'.(int)$p['id'].'?'.http_build_query(['list'=>$listBack])) ?>">Карточка товара</a><a class="a-btn a-btn-ghost" data-public-link href="<?= h(product_url($p)) ?>" target="_blank" rel="noopener" <?= !$p['published']?'hidden':'' ?>>На витрину <?= a_icon('external') ?></a>
        <span data-row-market-links><?php foreach($plinks[$p['id']]['links'] ?? [] as $code=>$link): if (!$link || !mp_link_ok($link,$code)) continue; ?><a class="a-btn a-btn-ghost" data-market-link="<?= h($code) ?>" href="<?= h($link) ?>" target="_blank" rel="noopener"><?= h(mp_short($code,marketplaces_all()[$code]['name'] ?? $code)) ?> <?= a_icon('external') ?></a><?php endforeach; ?></span></div>
        <form action="<?= h($editHref) ?>" method="post" class="row-visibility" data-product-editor>
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <input type="hidden" name="visibility" value="1">
          <input type="hidden" name="stamp" value="<?= h($p['updated_at']) ?>">
          <label><input type="checkbox" name="published" value="1" <?= $p['published']?'checked':'' ?> data-publication-toggle> На витрине</label>
          <small data-visibility-status role="status"></small>
        </form>
        </div>
        <?php if ($fs==='attention' && !empty($attention[$p['id']])): ?>
        <ul class="row-attention" aria-label="Что проверить в карточке">
          <?php foreach ($attention[$p['id']] as $reason=>$message): ?>
          <li>
            <span><?= h($message) ?></span>
            <form method="post" action="<?= h('/admin/products/attention?'.http_build_query($listQuery+['page'=>$page])) ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
              <button class="a-btn a-btn-soft" type="submit" name="reason" value="<?= h($reason) ?>" aria-label="<?= h('Правки не требуются. '.$message) ?>">Правки не требуются</button>
            </form>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($indexOnly): ?>
          <div data-editor-pending role="status">Загружаем поля товара…</div>
        <?php else: ?>
          <?php require __DIR__.'/product-row-editor.php'; ?>
        <?php endif; ?>
        <small class="row-edit-status" data-row-edit-status role="status"></small>
      </li>
      <?php endforeach; ?>
    </ul>
  <div class="list-pages product-load-panel" data-product-continuation data-total="<?= $total ?>" role="region" aria-label="Загрузка списка товаров">
    <span class="product-list-spinner" aria-hidden="true" hidden></span>
    <progress max="<?= $total ?>" value="<?= count($rows) ?>" aria-label="Загружено товаров"></progress>
    <span data-product-progress aria-live="polite"><?= count($rows) ?> из <?= $total ?> товаров · <?= (int)floor(count($rows)*100/max(1,$total)) ?>%</span>
    <?php if (!$indexOnly && $page<$pages): ?><a class="a-btn a-btn-soft" data-product-next href="<?= h($pageHref($page+1)) ?>">Загрузить остальные</a><?php endif; ?>
    <?php if (!$indexOnly && $page>1): ?><a class="a-btn a-btn-soft" data-product-first href="<?= h($pageHref(1)) ?>">К началу списка</a><?php endif; ?>
    <span class="a-muted" data-product-load-status role="status"></span>
  </div>
