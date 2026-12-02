<?php
/** Новости: список, добавление, правка, удаление. Текст — как в описании товара (абзацы, списки, **жирный**, ссылки). */
if (!defined('AVTOM')) { http_response_code(404); exit; }
$sub = $a[1] ?? '';

if ($sub === '') {
  $rows = q_all('SELECT * FROM news ORDER BY published_at DESC, id DESC');
  a_head('Новости', '/news');
  ?>
  <div class="a-page-head"><div><h1>Новости</h1><p class="a-muted">Новые детали и категории, акции, изменения в работе. На сайте — страница «Новости» (ссылка в подвале и в меню).</p></div>
    <div class="a-head-btns"><a class="a-btn a-btn-ghost" href="/novosti" target="_blank"><?= a_icon('external') ?><span>На сайте</span></a><a class="a-btn a-btn-primary" href="/admin/news/new"><?= a_icon('plus') ?>Добавить новость</a></div></div>
  <?php if (!$rows): ?><div class="a-card a-empty"><p>Новостей пока нет. Нажмите «Добавить новость».</p></div><?php else: ?>
  <div class="a-card a-card-flush"><ul class="a-plist">
    <?php foreach ($rows as $n): $ph = $n['photo_id'] ? photo_row($n['photo_id']) : null; $live = $n['published'] && $n['published_at'] <= now(); ?>
    <li class="a-prow">
      <a class="a-prow-img" href="/admin/news/<?= (int)$n['id'] ?>"><?php if ($ph): ?><img src="<?= h(img_url($ph, 400)) ?>" alt="" loading="lazy"><?php else: ?><?= a_icon('clipboard') ?><?php endif; ?></a>
      <a class="a-prow-main" href="/admin/news/<?= (int)$n['id'] ?>"><b><?= h($n['title']) ?></b><small><?= h(ru_date($n['published_at'], false)) ?><?= $n['lead'] ? ' · ' . h(mb_strimwidth($n['lead'], 0, 90, '…')) : '' ?></small></a>
      <span class="a-pill <?= $live ? 'a-pill-ok' : '' ?>"><?= $live ? 'На сайте' : ($n['published'] ? 'Запланирована' : 'Скрыта') ?></span>
    </li>
    <?php endforeach; ?>
  </ul></div>
  <?php endif;
  a_foot(); return;
}

$id = ctype_digit($sub) ? (int)$sub : 0;
$row = $id ? q_one('SELECT * FROM news WHERE id = ?', [$id]) : null;
if ($id && !$row) redirect('/admin/news');
$errors = [];
$data = $row ?: ['title' => '', 'slug' => '', 'lead' => '', 'body' => '', 'photo_id' => 0, 'published' => 1, 'published_at' => now(), 'seo_title' => '', 'seo_desc' => ''];

if (a_require_post()) {
  if (($_POST['action'] ?? '') === 'delete' && $row) {
    version_add('news', $id, $row, 'delete', 'Удалено');
    q('DELETE FROM news WHERE id = ?', [$id]);
    flash('Новость удалена. Копия — в «Истории правок».');
    redirect('/admin/news');
  }
  $P = $_POST;
  $data = [
    'title' => trim(mb_substr((string)($P['title'] ?? ''), 0, 160)), 'slug' => trim((string)($P['slug'] ?? '')), 'lead' => trim(mb_substr((string)($P['lead'] ?? ''), 0, 400)),
    'body' => trim((string)($P['body'] ?? '')), 'photo_id' => (int)($P['photo_id'] ?? 0) ?: null, 'published' => !empty($P['published']) ? 1 : 0,
    'published_at' => ($t = strtotime((string)($P['published_at'] ?? ''))) ? date('Y-m-d H:i:s', $t) : now(),
    'seo_title' => trim((string)($P['seo_title'] ?? '')), 'seo_desc' => trim((string)($P['seo_desc'] ?? '')),
  ];
  if ($data['title'] === '') $errors['title'] = 'Напишите заголовок.';
  if ($data['body'] === '' && $data['lead'] === '') $errors['body'] = 'Напишите текст новости.';
  if ($data['slug'] === '') $data['slug'] = slugify($data['title']);
  if (!preg_match('~^[a-z0-9-]+$~', $data['slug'])) $errors['slug'] = 'Адрес — только латиница, цифры и дефис.';
  elseif (q_val('SELECT id FROM news WHERE slug = ? AND id != ?', [$data['slug'], $id])) $errors['slug'] = 'Такой адрес уже занят — поменяйте его.';
  if (!$errors) {
    $save = $data + ['updated_at' => now()];
    if ($id) q_upd('news', $save, $id);
    else $id = q_ins('news', $save + ['created_at' => now()]);
    version_add('news', $id, q_one('SELECT * FROM news WHERE id = ?', [$id]), 'publish', $row ? 'Изменено' : 'Добавлено');
    flash('Сохранено. <a href="/novosti/' . h($data['slug']) . '" target="_blank">Посмотреть на сайте</a>');
    redirect('/admin/news/' . $id);
  }
  flash('Проверьте выделенные поля.', 'err');
}

a_head($row ? $row['title'] : 'Новая новость', '/news');
?>
<form class="a-edit" method="post" action="/admin/news/<?= $id ?: 'new' ?>" data-dirty-guard novalidate>
  <?= csrf_field() ?>
  <div class="a-page-head"><div><a class="a-back" href="/admin/news"><?= a_icon('arrow-left') ?>Новости</a><h1><?= h($row ? $row['title'] : 'Новая новость') ?></h1></div>
    <?php if ($row): ?><div class="a-head-btns"><a class="a-btn a-btn-ghost" href="/novosti/<?= h($row['slug']) ?>" target="_blank"><?= a_icon('external') ?><span>На сайте</span></a></div><?php endif; ?></div>
  <div class="a-edit-grid">
    <div class="a-edit-main">
      <section class="a-card">
        <?= a_field('title', 'Заголовок', $data['title'], ['required' => true, 'error' => $errors['title'] ?? '', 'attrs' => ' maxlength="160" data-slug-src', 'placeholder' => 'Например: в каталоге появились упоры капота']) ?>
        <?= a_field('lead', 'Коротко — видно в списке новостей', $data['lead'], ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'attrs' => ' maxlength="400"']) ?>
        <?= a_field('body', 'Текст', $data['body'], ['type' => 'textarea', 'rows' => 12, 'error' => $errors['body'] ?? '', 'hint' => 'Пустая строка — новый абзац. «## » — подзаголовок. «- » — пункт списка. **жирный**. Ссылка: [текст](/catalog).']) ?>
        <?= a_photo_pick('photo_id', (int)$data['photo_id'], 'Картинка — без текста внутри, лучше горизонтальная','1200 × 675') ?>
      </section>
      <section class="a-card a-step-opt">
        <h2>Для Яндекса и Google <span class="a-opt">можно не заполнять</span></h2>
        <?= a_field('seo_title', 'Заголовок страницы', $data['seo_title'], ['optional' => true, 'attrs' => ' maxlength="90"']) ?>
        <?= a_field('seo_desc', 'Описание для поиска', $data['seo_desc'], ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'attrs' => ' maxlength="250"']) ?>
        <?= a_field('slug', 'Адрес страницы', $data['slug'], ['optional' => true, 'error' => $errors['slug'] ?? '', 'hint' => 'Латиница и дефис. Пусто — соберётся из заголовка.', 'attrs' => ' data-slug']) ?>
      </section>
    </div>
    <aside class="a-edit-side"><div class="a-card a-sticky-actions">
      <h2>Публикация</h2>
      <?= a_check('published', 'Показывать на сайте', (bool)$data['published'], 'Снимите, чтобы скрыть новость.') ?>
      <?= a_field('published_at', 'Дата новости', date('Y-m-d\TH:i', strtotime($data['published_at'])), ['type' => 'datetime-local', 'hint' => 'Дата в будущем — новость появится в этот день сама.']) ?>
      <button class="a-btn a-btn-primary a-btn-block" type="submit" name="action" value="save"><?= a_icon('check') ?>Сохранить</button>
      <?php if ($row): ?><button class="a-link-btn a-danger" type="submit" name="action" value="delete" formnovalidate data-confirm="Удалить новость «<?= h($row['title']) ?>»?">Удалить</button><?php endif; ?>
    </div></aside>
  </div>
</form>
<?php
a_foot();
