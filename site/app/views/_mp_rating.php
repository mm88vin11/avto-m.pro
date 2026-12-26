<?php
// Сначала подтверждённые отзывы. Ни ручное, ни начальное значение не участвуют
// в числе отзывов, расчёте оценки площадок или разметке AggregateRating.
$snapshot = product_market_rating($p);
$rating = $snapshot['rating'] ?? $p['rating_override'] ?? null;
$value = product_rating_label($rating ?? 5.0);
$source = '';
$label = "$value из 5. Значение по умолчанию, подтверждённых отзывов пока нет.";
if ($snapshot) {
  $source = count($snapshot['sources']) > 1
    ? 'Средняя оценка на Wildberries и Ozon'
    : 'Оценка на '.array_key_first($snapshot['sources']);
  $label = "$source $value из 5";
} elseif ($rating !== null) {
  $label = "$value из 5. Оценка указана вручную.";
}
?>
<?php if (!empty($ratingLink)): ?><div class="pc-rating"><?php endif; ?>
  <span class="product-rating" role="img" aria-label="<?= h($label) ?>" title="<?= h($label) ?>">
    <?= icon('rating-star', 'rating-star') ?><span class="pc-rating-value"><?= h($value) ?></span>
    <?php if (empty($ratingLink) && $source !== ''): ?><span class="pp-rating-source"><?= h($source) ?></span><?php endif; ?>
  </span>
<?php if (!empty($ratingLink)): ?>
  <a class="pc-review-label" href="<?= h($ratingLink) ?>">Отзывы<?= icon('chevron-r') ?></a>
</div>
<?php endif; ?>
