<?php $value = product_rating_label($p['rating_override'] ?? null); ?>
<?php if (!empty($ratingLink)): ?>
  <a class="product-rating pc-rating" href="<?= h($ratingLink) ?>" title="Оценка магазина" aria-label="Оценка магазина <?= h($value) ?> из 5. Перейти к отзывам"><?= icon('rating-star', 'rating-star') ?><span><?= h($value) ?></span><span class="pc-review-label">Отзывы</span></a>
<?php else: ?>
  <span class="product-rating" title="Оценка магазина" aria-label="Оценка магазина <?= h($value) ?> из 5"><?= icon('rating-star', 'rating-star') ?><span><?= h($value) ?></span></span>
<?php endif; ?>
