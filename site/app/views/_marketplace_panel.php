<?php
$shops = marketplace_shop_links();
if (!$shops) return;
?>
<section class="seller-hub" aria-labelledby="marketplace-heading">
  <div class="sec-h"><h2 id="marketplace-heading">Мы на маркетплейсах</h2></div>
  <div class="seller-grid">
  <?php foreach ($shops as $shop): ?>
    <a class="seller-tile" data-marketplace="<?= h($shop['code']) ?>" href="<?= h($shop['url']) ?>" target="_blank" rel="noopener">
      <?php if ($shop['logo']): ?><img src="<?= h($shop['logo']) ?>" alt="" width="44" height="44" loading="lazy"><?php endif; ?>
      <span><?= h($shop['name']) ?></span><?= icon('arrow') ?>
    </a>
  <?php endforeach; ?>
  </div>
</section>
