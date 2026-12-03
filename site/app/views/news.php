<?php
/** Новости: список (без $n) или одна новость ($n) */
$item = $n ?? null;
if ($item) {
  meta('title', ($item['seo_title'] ?: $item['title']) . ' | Новости AVTO-M');
  meta('desc', $item['seo_desc'] ?: md_plain($item['lead'] ?: $item['body'], 165));
  meta('canonical', '/novosti/' . $item['slug']);
  meta('og_type', 'article');
  $ph = $item['photo_id'] ? photo_row($item['photo_id']) : null;
  if ($ph) meta('og_image', site_url(img_og($ph)));
  elseif ($item['slug']==='svetlaya-i-temnaya-tema') meta('og_image',site_url('/assets/img/news/themes.webp'));
  jsonld(['@context' => 'https://schema.org', '@type' => 'NewsArticle', 'headline' => $item['title'], 'datePublished' => date('c', strtotime($item['published_at'])),
    'dateModified' => date('c', strtotime($item['updated_at'] ?: $item['published_at'])), 'publisher' => ['@type' => 'Organization', 'name' => 'AVTO-M'], 'url' => site_url('/novosti/' . $item['slug'])]);
  $more = q_all('SELECT * FROM news WHERE published = 1 AND id != ? AND published_at <= ? ORDER BY published_at DESC LIMIT 3', [$item['id'], now()]);
  ?>
  <div class="wrap news-page">
    <?= breadcrumbs([['Новости', '/novosti'], [$item['title'], null]]) ?>
    <article class="news-art">
      <header class="news-art-head">
        <time datetime="<?= h(date('Y-m-d', strtotime($item['published_at']))) ?>"><?= h(ru_date($item['published_at'], false)) ?></time>
        <h1><?= h($item['title']) ?></h1>
        <?php if ($item['lead']): ?><p class="lead"><?= h($item['lead']) ?></p><?php endif; ?>
      </header>
      <?php if ($ph): ?><figure class="news-art-pic"><?= picture($ph, $item['title'], '(max-width: 900px) 100vw, 860px', true) ?></figure><?php elseif ($item['slug']==='svetlaya-i-temnaya-tema'): ?><figure class="news-art-pic"><img src="/assets/img/news/themes.webp" alt="" width="1000" height="562" fetchpriority="high"></figure><?php endif; ?>
      <div class="panel news-art-body"><div class="prose"><?= md($item['body']) ?></div></div>
    </article>
    <?php if ($more): ?>
    <section class="section" aria-labelledby="news-more">
      <div class="section-head"><h2 id="news-more">Другие новости</h2><a class="btn btn-soft" href="/novosti">Все новости<?= icon('arrow') ?></a></div>
      <div class="news-grid"><?php foreach ($more as $x) partial('news_card', ['x' => $x]); ?></div>
    </section>
    <?php endif; ?>
  </div>
  <?php
  return;
}

meta('title', 'Новости AVTO-M — новые детали, акции и изменения');
meta('desc', 'Новости магазина автозапчастей AVTO-M: новые поступления и категории, изменения в работе, полезные советы по подбору деталей.');
meta('canonical', '/novosti');
$list = q_all('SELECT * FROM news WHERE published = 1 AND published_at <= ? ORDER BY published_at DESC, id DESC', [now()]);
?>
<div class="wrap news-page">
  <?= breadcrumbs([['Новости', null]]) ?>
  <div class="page-head"><h1>Новости</h1><p class="lead">Новые детали и категории, изменения в работе магазина и полезные советы.</p></div>
  <?php if ($list): ?>
    <div class="news-grid news-grid-main"><?php foreach ($list as $i => $x) partial('news_card', ['x' => $x, 'big' => $i === 0]); ?></div>
  <?php else: ?>
    <div class="empty panel"><div class="empty-ic" aria-hidden="true"><?= icon('clipboard') ?></div><h2>Новостей пока нет</h2><p>Загляните позже — расскажем о новых деталях и изменениях.</p><div class="empty-btns"><a class="btn btn-primary" href="/catalog">Открыть каталог</a></div></div>
  <?php endif; ?>
</div>
