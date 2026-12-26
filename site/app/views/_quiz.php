<?php
/**
 * Квиз «Подбор за 30 секунд». Шаги строятся в браузере из данных ниже, без запросов к серверу.
 * Без скрипта показывается обычная ссылка на подбор.
 */
$q = content('home')['quiz'];
$cats = [];
foreach (categories_visible() as $c) {
  $kind = ['struts'=>'strut', 'tanks'=>'tank'][$c['id']] ?? 'box';
  $cats[] = ['s' => $c['slug'], 'n' => $c['name'], 'k' => $kind, 'c' => (int)$c['cnt']];
}
$items = [];
$marketButtons = [];
foreach (products_all() as $p) {
  $ph = product_photo($p);
  $cat = storefront_category($p);
  $codes = array_values(array_filter(array_merge([norm_code($p['sku'])], explode(' ', (string)$p['oem_norm']))));
  // Keep the server-provided URL and button order for every item. The artwork and labels are shared.
  $links = [];
  foreach (mp_json($p) as $button) {
    $links[] = [$button['k'], $button['u']];
    unset($button['u']);
    $marketButtons[$button['k']] ??= $button;
  }
  $items[] = [
    'id' => (int)$p['id'], 'n' => product_preview_name($p['name']), 'sku' => $p['sku'], 'u' => product_url($p), 'cat' => catalog_groups()[catalog_group_for($cat)]['slug'], 'section' => $cat['slug'] ?? null,
    'img' => $ph ? img_url($ph, 400) : '', 'links' => $links,
    // Для нескольких моделей точная машина уже указана над результатами подбора.
    'sp' => count($p['compat']) === 1 ? [compat_short($p, 1)] : [], 'codes' => array_values(array_unique($codes)),
    'cp' => array_map(fn($c) => ['mk' => $c['make'], 'mkn' => $c['make_name'], 'md' => $c['model'], 'mdn' => $c['model_name'], 'yf' => $c['year_from'], 'yt' => $c['year_to'], 'b' => $c['bodies'], 'e' => $c['engines']], $p['compat']),
  ];
}
foreach ($q['symptoms'] as &$symptom) {
  $original = category_by_slug($symptom['cat'] ?? '');
  if (!$original && ($symptom['cat'] ?? '') === 'gazovye-upory-bagazhnika') {
    // Older home page settings refer to the seed slug, which may have changed on import.
    $boot = storefront_strut_sections()['багажника'] ?? null;
    if ($boot) {
      $symptom['cat'] = $boot['slug'];
      $original = category_by_slug($boot['slug']);
    }
  }
  if (!$original) continue;
  // Признак может указывать на конкретный раздел, например только на упоры багажника.
  if ($original['slug'] !== $symptom['cat']) {
    if (!isset(catalog_sections($original['id'])[$symptom['cat']])) continue;
    $symptom['section'] = $symptom['cat'];
  }
  $symptom['cat'] = $original['slug'];
}
unset($symptom);
$symptoms = array_values(array_filter($q['symptoms'], fn($s) => in_array($s['cat'] ?? '', array_column($cats, 's'), true)));
$data = ['marketButtons' => $marketButtons, 'cats' => $cats, 'items' => $items, 'symptoms' => $symptoms, 'bodies' => site('bodies')];
$id = $id ?? 'quiz';
?>
<div class="quiz panel" id="<?= h($id) ?>" data-quiz data-reveal>
  <div class="quiz-side">
    <span class="quiz-badge"><?= h($q['badge']) ?></span>
    <h2 class="quiz-title"><?= h($q['title']) ?></h2>
    <p class="quiz-lead"><?= h($q['lead']) ?></p>
    <ol class="quiz-steps" aria-hidden="true" data-q-dots><li></li><li></li><li></li><li></li></ol>
    <div class="quiz-trail" data-q-trail></div>
  </div>
  <div class="quiz-main">
    <div class="quiz-stage" data-q-stage aria-live="polite">
      <noscript><p>Для быстрого подбора включите JavaScript или воспользуйтесь <a href="/podbor">формой подбора</a>.</p></noscript>
    </div>
  </div>
  <script type="application/json" data-q-data><?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
</div>
