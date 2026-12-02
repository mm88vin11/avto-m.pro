<?php
$stores = marketplaces_all(true);
if (!$stores) return;
$shopUrls = setting_raw('shop_urls') ?: [];
$s = site();
?>
<section class="seller-hub" aria-label="Магазины AVTO-M">
  <h2>Мы на маркетплейсах</h2>
  <div class="seller-grid">
  <?php foreach ($stores as $m):
    $dest = $shopUrls[$m['id']] ?? ($s[$m['code'].'_store_url'] ?? '');
    if (!filter_var($dest,FILTER_VALIDATE_URL) || parse_url($dest,PHP_URL_SCHEME)!=='https') $dest='';
    $logo = mp_logo($m);
  ?>
    <a class="seller-tile" data-marketplace="<?= h($m['code']) ?>" style="--mp:<?= h($m['color']) ?>" href="<?= h($dest ?: '/catalog?store='.rawurlencode($m['code'])) ?>"<?= $dest?' target="_blank" rel="noopener"':'' ?>>
      <?php if ($m['code']==='ozon' && empty($m['logo_id'])): ?><span class="seller-mark" aria-hidden="true">OZON</span><?php elseif ($logo): ?><span class="seller-mark"><img src="<?= h($logo) ?>" alt="" width="44" height="44" loading="lazy"></span><?php endif; ?>
      <span><?= h($m['name']) ?></span><?= icon('arrow') ?>
    </a>
  <?php endforeach; ?>
  </div>
</section>
