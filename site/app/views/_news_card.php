<?php
/** Карточка новости. $x — новость, $big — первая крупная */
$ph = $x['photo_id'] ? photo_row($x['photo_id']) : null;
?>
<article class="news-card<?= !empty($big) ? ' news-card-big' : '' ?>" data-reveal>
  <a class="news-card-img" href="/novosti/<?= h($x['slug']) ?>" tabindex="-1" aria-hidden="true">
    <?php if ($ph): ?><?= picture($ph, $x['title'], !empty($big) ? '(max-width: 900px) 100vw, 700px' : '(max-width: 600px) 100vw, 380px') ?><?php else: ?><span class="news-card-ph"><?= icon('clipboard') ?></span><?php endif; ?>
  </a>
  <div class="news-card-b">
    <time datetime="<?= h(date('Y-m-d', strtotime($x['published_at']))) ?>"><?= h(ru_date($x['published_at'], false)) ?></time>
    <h3><a href="/novosti/<?= h($x['slug']) ?>"><?= h($x['title']) ?></a></h3>
    <?php if ($x['lead']): ?><p><?= h($x['lead']) ?></p><?php endif; ?>
    <span class="link-arrow" aria-hidden="true">Читать<?= icon('arrow') ?></span>
  </div>
</article>
