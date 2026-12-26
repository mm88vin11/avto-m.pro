<?php
// Сохраняем выбранные фильтры при поиске и когда в текущей выдаче нет подходящих значений.
foreach ($f['brand'] as $brand):
  if (!isset($visible['brands'][$brand])): ?>
    <input type="hidden" name="brand[]" value="<?= h($brand) ?>">
  <?php endif;
endforeach;
foreach ($f['a'] as $code => $range):
  if (isset($visible['attrs'][$code])) continue;
  foreach ($range as $bound => $value):
    if ($value !== null): ?>
      <input type="hidden" name="a[<?= h($code) ?>][<?= h($bound) ?>]" value="<?= h($value) ?>">
    <?php endif;
  endforeach;
endforeach;
