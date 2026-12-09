<?php if (!defined('AVTOM')) exit; ?>
        <div class="grid<?= $f['view'] === 'list' ? ' grid-list' : '' ?>">
          <?php foreach (array_slice($items,$offset,$pageSize) as $i => $p) partial('card', ['p' => $p, 'view' => $f['view'], 'eager' => !$cardsOnly && $i < 2, 'listReturn'=>$catalogPage($page)]); ?>
        </div>
        <?php if ($n > $pageSize): ?>
        <?php $pages=(int)ceil($n/$pageSize); $links=array_unique([1,...range(max(1,$page-2),min($pages,$page+2)),$pages]); ?>
        <nav class="more-row catalog-pages" aria-label="<?= h($navLabel ?? 'Страницы каталога') ?>">
          <?php if ($page>1): ?><a class="btn btn-soft" href="<?= h($catalogPage($page-1)) ?>">← Назад</a><?php endif; ?>
          <?php $prev=0; foreach ($links as $linkPage): ?>
            <?php if ($prev && $linkPage>$prev+1): ?><span aria-hidden="true">…</span><?php endif; ?>
            <?php if ($linkPage===$page): ?><span class="btn btn-line" aria-current="page"><?= $linkPage ?></span><?php else: ?><a class="btn btn-soft" href="<?= h($catalogPage($linkPage)) ?>" aria-label="Страница <?= $linkPage ?>"><?= $linkPage ?></a><?php endif; ?>
          <?php $prev=$linkPage; endforeach; ?>
          <?php if ($offset+$pageSize<$n): ?><a class="btn btn-primary" data-catalog-next href="<?= h($catalogPage($page+1)) ?>">Показать ещё <?= min($pageSize,$n-$offset-$pageSize) ?></a><?php endif; ?>
        </nav>
        <?php endif; ?>
