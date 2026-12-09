<?php
$links = array_column(marketplace_shop_links(), 'url', 'code');
$shops = [];
foreach (marketplaces_all(true) as $code => $store) {
  $shops[] = ['code'=>$code, 'name'=>$store['name'], 'logo'=>mp_logo($store), 'url'=>$links[$code] ?? ''];
}
if (!$shops) return;
$hasPrimary = !array_diff(['wb', 'ozon', 'ymarket'], array_column($shops, 'code'));
?>
<section class="seller-hub" aria-labelledby="marketplace-heading">
  <div class="sec-h"><h2 id="marketplace-heading">Мы на маркетплейсах</h2></div>
  <div class="seller-grid<?= $hasPrimary ? ' has-primary' : '' ?>">
  <?php foreach ($shops as $shop): ?>
    <?php $tag = $shop['url'] ? 'a' : 'div'; ?>
    <<?= $tag ?> class="seller-tile" data-marketplace="<?= h($shop['code']) ?>" <?php if ($shop['url']): ?>href="<?= h($shop['url']) ?>" target="_blank" rel="noopener"<?php endif; ?>>
      <?php if ($shop['logo']): ?><img src="<?= h($shop['logo']) ?>" alt="" width="44" height="44" loading="lazy"><?php endif; ?>
      <span><?= h($shop['name']) ?></span><?= $shop['url'] ? icon('arrow') : '' ?>
    </<?= $tag ?>>
  <?php endforeach; ?>
  </div>
</section>
