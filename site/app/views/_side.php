<?php
/** Левая колонка как на главной: каталог, преимущества, «Есть вопросы?». Нужны $cats, $c (content('home')), $s (site()), $blkOn; $current — slug открытого раздела. */
if (!isset($blkOn)) { $blkOn = []; foreach ($c['blocks'] ?? [] as $bb) $blkOn[$bb['id']] = !empty($bb['on']); }
?>
  <aside class="hm-side" aria-label="Каталог и помощь">
    <nav class="sb-cat" aria-label="Каталог продукции">
      <ul>
        <?php foreach ($cats as $cat): ?><li><a href="/catalog/<?= h($cat['slug']) ?>"<?= ($current ?? '') === $cat['slug'] ? ' aria-current="page"' : '' ?>><span><?= h($cat['name']) ?></span><small><?= (int)$cat['cnt'] ?></small><?= icon('chevron-r') ?></a></li><?php endforeach; ?>
        <li><a href="/podbor"><span>Подбор по автомобилю</span><?= icon('chevron-r') ?></a></li>
        <li><a href="/catalog"><span>Весь каталог</span><?= icon('chevron-r') ?></a></li>
      </ul>
    </nav>
    <?php if (!empty($blkOn['advantages']) && empty($compact)): // в разделе каталога — без преимуществ: колонка по высоте баннера ?>
    <section class="sb-adv" aria-labelledby="sb-adv-t">
      <h2 class="sb-h" id="sb-adv-t">Преимущества</h2>
      <ul><?php foreach ($c['advantages']['items'] as $a): ?><li><span class="sb-adv-ic"><?= icon3d($a['icon'] ?? 'check', 44) ?></span><span><b><?= h($a['title']) ?></b><small><?= h($a['text']) ?></small></span></li><?php endforeach; ?></ul>
    </section>
    <?php endif; ?>
    <section class="sb-help" aria-labelledby="sb-help-t">
      <img class="sb-help-art" src="<?= h(site_img('ui-support')) ?>" alt="" width="84" height="84" loading="lazy">
      <h2 id="sb-help-t">Есть вопросы?</h2>
      <p><?= h($c['help']['text']) ?></p>
      <a class="sb-help-phone" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click"><?= h($s['phone']) ?></a>
      <button class="btn btn-white" type="button" data-lead="question" data-title="Задать вопрос">Связаться с нами<?= icon('chevron-r') ?></button>
    </section>
  </aside>
