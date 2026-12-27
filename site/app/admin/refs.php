<?php
/** Справочники: категории, марки деталей, автомобили, характеристики (фильтры). Правки публикуются сразу и пишутся в историю. */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__.'/product-spec-fields.php';
$kind = $a[0];
$sub = $a[1] ?? '';

/* порядок перетаскиванием */
if ($sub === 'order') {
  if (!a_require_post()) json_out(['ok' => false], 405);
  $table = ['categories' => 'categories', 'brands' => 'brands', 'attributes' => 'attributes', 'makes' => 'makes', 'models' => 'models'][(string)($_POST['table'] ?? $kind)] ?? null;
  if (!$table) json_out(['ok' => false], 400);
  foreach (array_values((array)($_POST['ids'] ?? [])) as $i => $id) q("UPDATE $table SET sort = ? WHERE id = ?", [($i + 1) * 10, (int)$id]);
  json_out(['ok' => true]);
}

/* ================= категории ================= */
if ($kind === 'categories') {
  if ($sub==='move') {
    if (!a_require_post()) redirect('/admin/categories');
    $target=is_string($_POST['target_group'] ?? null) ? $_POST['target_group'] : '';
    $groups=catalog_primary_definitions();
    $selected=array_intersect_key(categories_all(false),array_flip(array_map('intval',(array)($_POST['category_ids'] ?? []))));
    if (!isset($groups[$target]) || !$selected) {
      flash('Отметьте подкатегории и выберите группу назначения.','err');
      redirect('/admin/categories');
    }
    $db=db();
    $db->beginTransaction();
    try {
      $moved=0;
      foreach ($selected as $category) {
        $from=catalog_group_for($category);
        if ($from===$target) continue;
        $id=(int)$category['id'];
        setting_save('category_parent.'.$id,$target);
        q('UPDATE categories SET updated_at=? WHERE id=?',[now(),$id]);
        version_add('category',$id,$category+['from_group'=>$from,'parent_group'=>$target],'publish','Перенесена в другую группу');
        $moved++;
      }
      $db->commit();
    } catch (Throwable $e) {
      $db->rollBack();
      log_err('category move: '.$e->getMessage());
      flash('Не удалось перенести подкатегории.','err');
      redirect('/admin/categories');
    }
    flash($moved ? 'Подкатегорий перенесено: '.$moved.'.' : 'Выбранные подкатегории уже в этой группе.');
    redirect('/admin/categories?group='.rawurlencode($target));
  }
  if ($sub === 'primary') {
    $group=$a[2] ?? '';
    $groups=catalog_primary_definitions();
    if ($group!=='' && !isset($groups[$group])) redirect('/admin/categories');
    [$name,$slug,$intro,$photo_id]=array_pad($groups[$group] ?? [],4,null);
    $name??=''; $slug??=''; $intro??='';
    $error='';
    if (a_require_post()) {
      if ($group!=='' && isset($_POST['save_primary_order'])) {
        $order=isset($_POST['specs_reset']) ? [] : a_category_posted_codes('category_spec_position');
        setting_save('category_primary_order.'.$group,$order);
        version_add('category_primary',$group,['spec_order'=>$order],'publish','Сохранён порядок характеристик');
        flash('Порядок характеристик основной категории сохранён.');
        redirect('/admin/categories/primary/'.rawurlencode($group).'#primary-specs');
      }
      $name=trim((string)($_POST['name'] ?? ''));
      $slug=trim((string)($_POST['slug'] ?? '')) ?: slugify($name);
      $intro=trim((string)($_POST['intro'] ?? ''));
      $photo_id=(int)($_POST['photo_id'] ?? 0) ?: null;
      if ($name==='' || mb_strlen($name)>120 || !preg_match('~^[a-z0-9-]{1,100}$~D',$slug)) $error='Укажите название и адрес латиницей.';
      foreach ($groups as $key=>$groupDef) if ($key!==$group && $groupDef[1]===$slug) $error='Такой адрес уже занят основной категорией.';
      if (($group==='' || $groups[$group][1]!==$slug) && q_val('SELECT id FROM categories WHERE slug=?',[$slug])) $error='Такой адрес уже занят подкатегорией.';
      if ($error==='') {
        $group=$group ?: 'custom-'.$slug;
        setting_save('catalog_primary.'.$group,compact('name','slug','intro','photo_id'));
        flash('Основная категория сохранена.');
        redirect('/admin/categories?group='.rawurlencode($group));
      }
    }
    a_head($group ? 'Основная категория' : 'Новая основная категория','/categories');
    ?><div class="a-page-head"><div><a class="a-back" href="/admin/categories">Категории</a><h1><?= $group ? 'Основная категория' : 'Новая основная категория' ?></h1></div></div>
    <form class="a-card" method="post"><?= csrf_field() ?>
      <?= a_field('name','Название',$name,['required'=>true]) ?>
      <?= a_field('slug','Адрес в каталоге',$slug,['optional'=>true,'error'=>$error]) ?>
      <?= a_field('intro','Подзаголовок',$intro,['optional'=>true]) ?>
      <?= a_photo_pick('photo_id', $photo_id, 'Фото основной категории','800 × 800') ?>
      <button class="a-btn a-btn-primary" type="submit">Сохранить категорию</button>
    </form>
    <?php if ($group!==''): ?>
    <form class="a-card" method="post" id="primary-specs">
      <?= csrf_field() ?>
      <h2>Порядок характеристик во всей категории</h2>
      <p class="a-muted">Отмеченные поля идут первыми в подкатегориях, у которых нет собственного порядка.</p>
      <?php $specMeta=a_product_spec_meta(); $options=PRODUCT_CORE_SPECS + array_map(fn($f)=>$f['label'],$specMeta['fields']);
      a_spec_order_fields(array_keys($options),product_spec_selection(setting_raw('category_primary_order.'.$group)) ?? [],$options,'specs','category_spec_position'); ?>
      <label class="a-spec-choice"><input type="checkbox" name="specs_reset" value="1"> Вернуть порядок подкатегорий</label>
      <button class="a-btn a-btn-primary" type="submit" name="save_primary_order" value="1">Сохранить порядок основной категории</button>
    </form>
    <?php endif; ?>
    <?php
    a_foot(); return;
  }
  $id = $sub === 'new' ? 0 : (int)$sub;
  if ($sub !== '') {
    $c = $id ? q_one('SELECT * FROM categories WHERE id = ?', [$id]) : ['name' => '', 'slug' => '', 'h1' => '', 'intro' => '', 'description' => '', 'photo_id' => null, 'cover_id' => null, 'published' => 1, 'seo_title' => '', 'seo_desc' => '', 'sort' => 100];
    if (!$c) redirect('/admin/categories');
    $returnProduct=(int)($_GET['product'] ?? 0);
    $returnList=is_string($_GET['list'] ?? null) && strlen($_GET['list'])<=1000 ? $_GET['list'] : '';
    $returnTo=$returnProduct && admin_can('products') && q_val('SELECT id FROM products WHERE id=?',[$returnProduct])
      ? '/admin/products/'.$returnProduct.($returnList==='' ? '' : '?'.http_build_query(['list'=>$returnList])).'#specs' : '';
    $err = [];
    $groups=catalog_primary_definitions();
    $group=(string)($_POST['parent_group'] ?? $_GET['group'] ?? ($id ? catalog_group_for($c) : ''));
    if (a_require_post()) {
      if (($_POST['action'] ?? '') === 'save_specs' && $id) {
        $db=db();
        $db->beginTransaction();
        try {
          a_category_save_characteristics($id);
          $specs=product_category_rules($id);
          version_add('category',$id,$c+['specs'=>$specs],'publish','Сохранён порядок характеристик');
          $db->commit();
          flash('Порядок характеристик сохранён для всех товаров категории.');
          redirect('/admin/categories/'.$id.($returnTo ? '?'.http_build_query(['product'=>$returnProduct,'list'=>$returnList]) : '').'#category-specs');
        } catch (Throwable $e) {
          if ($db->inTransaction()) $db->rollBack();
          log_err('category specs: '.$e->getMessage());
          flash('Не удалось сохранить порядок характеристик.', 'err');
          redirect('/admin/categories/'.$id.'#category-specs');
        }
      }
      if (($_POST['action'] ?? '') === 'delete' && $id) {
        $n = (int)q_val('SELECT COUNT(*) FROM products WHERE category_id = ?', [$id]);
        if ($n) { flash("В категории $n " . plural($n, 'товар', 'товара', 'товаров') . ' — сначала перенесите их в другую.', 'err'); redirect('/admin/categories/' . $id); }
        version_add('category', $id, $c, 'delete', 'Удалена'); q('DELETE FROM categories WHERE id = ?', [$id]);
        flash('Категория удалена.'); redirect('/admin/categories');
      }
      $d = ['name' => trim($_POST['name'] ?? ''), 'slug' => trim($_POST['slug'] ?? ''), 'h1' => trim($_POST['h1'] ?? ''), 'intro' => trim($_POST['intro'] ?? ''), 'description' => trim($_POST['description'] ?? ''),
        'photo_id' => (int)($_POST['photo_id'] ?? 0) ?: null, 'cover_id' => (int)($_POST['cover_id'] ?? 0) ?: null, 'published' => !empty($_POST['published']) ? 1 : 0, 'seo_title' => trim($_POST['seo_title'] ?? ''), 'seo_desc' => trim($_POST['seo_desc'] ?? ''), 'updated_at' => now()];
      if ($d['slug'] === '') $d['slug'] = slugify($d['name']);
      if (!isset($groups[$group])) $err['parent_group']='Выберите основную категорию.';
      if ($d['name'] === '') $err['name'] = 'Укажите название.';
      if (!preg_match('~^[a-z0-9-]+$~', $d['slug'])) $err['slug'] = 'Только латиница, цифры и дефис.';
      elseif (q_val('SELECT id FROM categories WHERE slug = ? AND id != ?', [$d['slug'], $id])) $err['slug'] = 'Такой адрес уже есть.';
      $newSpec=trim((string)($_POST['new_spec'] ?? ''));
      if (mb_strlen($newSpec)>100) $err['new_spec']='Название должно быть до 100 символов.';
      if (!$err) {
        $newCode='';
        if ($newSpec!=='') {
          $newCode=(string)q_val('SELECT code FROM attributes WHERE name=? COLLATE NOCASE',[$newSpec]);
          if ($newCode==='') {
            $newCode='custom-'.substr(hash('sha256',mb_strtolower($newSpec)),0,18);
            $type=($_POST['new_spec_type'] ?? '')==='number' ? 'number' : 'text';
            q('INSERT OR IGNORE INTO attributes(code,name,unit,type,sort) VALUES(?,?,?,?,1000)',
              [$newCode,$newSpec,mb_substr(trim((string)($_POST['new_spec_unit'] ?? '')),0,20),$type]);
          }
        }
        if ($id) q_upd('categories', $d, $id); else { $d['sort'] = (int)q_val('SELECT COALESCE(MAX(sort), 0) + 10 FROM categories'); $id = q_ins('categories', $d); }
        setting_save('category_parent.'.$id,$group);
        $configured = isset($_POST['category_characteristics_editor']) ? product_category_rules($id) : a_category_save_specs($id,$newCode);
        if (isset($_POST['category_characteristics_editor'])) a_category_save_characteristics($id);
        version_add('category', $id, $d + ['specs' => $configured], 'publish', 'Сохранено');
        flash('Подкатегория сохранена.'); redirect($returnTo ?: '/admin/categories?group='.rawurlencode($group).'#subcat-'.$id);
      }
      $c = array_merge($c, $d);
    }
    $specs = $id ? setting_raw('category_specs.' . $id) : null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $err) $specs = isset($_POST['specs_reset']) ? null : (array)($_POST['specs'] ?? []);
    a_head($id ? $c['name'] : 'Новая категория', '/categories');
    ?>
    <form method="post" data-dirty-guard>
      <?= csrf_field() ?>
      <div class="a-page-head"><div><a class="a-back" href="<?= h($returnTo ?: '/admin/categories') ?>"><?= a_icon('arrow-left') ?><?= $returnTo ? 'К товару' : 'Категории' ?></a><h1><?= $id ? h($c['name']) : 'Новая категория' ?></h1></div>
        <?php if ($id): ?><div class="a-head-btns"><?php if (admin_can('products')): ?><a class="a-btn a-btn-soft" href="/admin/products?cat=<?= $id ?>">Товары категории</a><a class="a-btn a-btn-primary" href="/admin/products?assign=<?= $id ?>">Добавить товары в категорию</a><?php endif; ?><?php if ($c['published']): ?><a class="a-btn a-btn-ghost" href="<?= h(catalog_section_url($c)) ?>" target="_blank">На сайте</a><?php endif; ?></div><?php endif; ?></div>
      <div class="a-edit-grid">
        <div class="a-edit-main">
          <section class="a-card">
            <div class="a-row2"><?= a_field('name', 'Название', $c['name'], ['required' => true, 'error' => $err['name'] ?? '', 'attrs' => ' data-slug-src']) ?><?= a_field('h1', 'Заголовок на странице', $c['h1'], ['optional' => true, 'hint' => 'Пусто — как название.']) ?></div>
            <?= a_field('parent_group','Основная категория',$group,['type'=>'select','options'=>[''=>'Выберите категорию']+array_map(fn($def)=>$def[0],$groups),'error'=>$err['parent_group'] ?? '','required'=>true]) ?>
            <?= a_field('intro', 'Подзаголовок', $c['intro'], ['optional' => true]) ?>
            <?= a_field('description', 'Текст внизу страницы', $c['description'], ['type' => 'textarea', 'rows' => 6, 'optional' => true, 'hint' => 'Полезен для поисковиков: чем отличаются детали, как выбрать.']) ?>
          </section>
          <section class="a-card" id="category-specs">
            <h2>Характеристики товаров</h2>
            <?php if ($id): ?>
            <input type="hidden" name="category_characteristics_editor" value="1">
            <?php $rules=product_category_rules($id); ?>
            <label class="a-spec-choice"><input type="checkbox" name="cert_exempt" value="1" <?= !empty($rules['cert_exempt']) ? 'checked' : '' ?>> Не подлежит обязательной сертификации</label>
            <p class="a-muted">Перемещайте строки стрелками. Порядок внутри каждого блока применяется ко всем товарам категории.</p>
            <?php
            $rowsBySection=['specs'=>[],'dimensions'=>[]];
            foreach (a_category_characteristics($id) as $key=>[$code,$label]) {
              $section=isset(PRODUCT_DIMENSIONS[$code]) ? 'dimensions' : 'specs';
              $row=$rules['fields'][$key] ?? [];
              $rowsBySection[$section][]=['key'=>$key,'code'=>$code,'label'=>$label,'data'=>$row,'custom'=>false];
            }
            foreach ($rules['custom'] ?? [] as $key=>$row) {
              $rowsBySection['specs'][]=['key'=>$key,'code'=>$key,'label'=>$row['name'],'data'=>$row,'custom'=>true];
            }
            foreach ($rowsBySection as $section=>$items):
              if (!$items) continue;
              usort($items,fn($a,$b)=>($a['data']['position'] ?? PHP_INT_MAX) <=> ($b['data']['position'] ?? PHP_INT_MAX));
              ?>
              <h3><?= $section==='specs' ? 'Основные характеристики' : 'Габариты' ?></h3>
              <ol class="spec-order-list category-spec-order" data-spec-order>
              <?php foreach ($items as $index=>$item):
                ['key'=>$key,'code'=>$code,'label'=>$label,'data'=>$row,'custom'=>$custom]=$item;
                $prefix=($custom?'category_custom':'category_field').'['.$key.']'; ?>
                <li class="a-row3">
                  <div class="spec-order-controls">
                    <span class="category-spec-rank" data-spec-number><?= $index+1 ?></span>
                    <input type="hidden" name="<?= h($prefix.'[position]') ?>" data-spec-rank value="<?= $index+1 ?>">
                    <button class="a-btn a-btn-soft" type="button" data-spec-move="-1" aria-label="<?= h($label.' выше') ?>">↑</button>
                    <button class="a-btn a-btn-soft" type="button" data-spec-move="1" aria-label="<?= h($label.' ниже') ?>">↓</button>
                  </div>
                  <div><strong><?= h($label) ?></strong>
                    <label class="a-spec-choice"><input type="checkbox" name="<?= h($prefix.'[hidden]') ?>" value="1" <?= !empty($row['hidden']) ? 'checked' : '' ?>> Скрыть</label>
                    <?php if ($custom): ?><label class="a-spec-choice"><input type="checkbox" name="<?= h($prefix.'[delete]') ?>" value="1"> Удалить</label><?php endif; ?>
                  </div>
                  <?php if (isset(PRODUCT_CLASSIFICATION_FIELDS[$code])): ?>
                  <p class="a-hint">Код определяется отдельно для каждого товара.</p>
                  <?php elseif (!isset(PRODUCT_CORE_SPECS[$code])): ?>
                  <div><?= a_field($prefix.'[name]',$custom ? 'Название' : 'Название на витрине',$row['name'] ?? '',['placeholder'=>$label]) ?>
                  <?= a_field($prefix.'[value]','Общее значение',$row['value'] ?? '') ?></div>
                  <?php endif; ?>
                </li>
              <?php endforeach; ?>
              </ol>
            <?php endforeach; ?>
            <div class="a-row2">
              <?= a_field('category_custom[new][name]','Новая характеристика','') ?>
              <?= a_field('category_custom[new][value]','Значение для всей категории','') ?>
            </div>
            <input type="hidden" name="category_custom[new][position]" value="<?= count($rowsBySection['specs'])+1 ?>">
            <p><button class="a-btn a-btn-primary" type="submit" name="action" value="save_specs" formnovalidate>Сохранить характеристики категории</button></p>
            <?php endif; ?>
          </section>
          <section class="a-card"><h2>Поисковики</h2>
            <?= a_field('seo_title', 'Заголовок страницы', $c['seo_title'], ['optional' => true, 'attrs' => ' data-count="70"']) ?>
            <?= a_field('seo_desc', 'Описание', $c['seo_desc'], ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'attrs' => ' data-count="160"']) ?>
            <?= a_field('slug', 'Адрес: /catalog/…', $c['slug'], ['error' => $err['slug'] ?? '', 'attrs' => ' data-slug']) ?>
          </section>
        </div>
        <aside class="a-edit-side">
          <section class="a-card"><?= a_photo_pick('photo_id', $c['photo_id'], 'Фото категории','800 × 800') ?><p class="a-hint">Пусто — возьмём фото первого товара.</p></section>
          <section class="a-card"><?= a_photo_pick('cover_id', $c['cover_id'] ?? null, 'Обложка страницы категории','1600 × 600') ?><p class="a-hint">Широкое фото 16:6 без надписей: деталь на машине. Заголовок ложится поверх слева. Пусто — обычный заголовок.</p></section>
          <section class="a-card a-sticky-actions">
            <?= a_check('published', 'Показывать на сайте', $c['published'], 'Категория без товаров скрыта автоматически') ?>
            <button class="a-btn a-btn-primary a-btn-block" type="submit" name="action" value="save">Сохранить</button>
            <?php if ($id): ?><button class="a-link-btn a-danger" type="submit" name="action" value="delete" data-confirm="Удалить категорию?">Удалить категорию</button><?php endif; ?>
          </section>
        </aside>
      </div>
    </form>
    <?php
    a_foot(); return;
  }
  $children = [];
  foreach (categories_all(false) as $category) $children[catalog_group_for($category)][]=$category;
  a_head('Категории', '/categories');
  ?>
  <div class="a-page-head"><div><h1>Категории</h1><p class="a-muted">Раскройте раздел, чтобы изменить его подкатегории.</p></div><div class="a-head-btns"><a class="a-btn a-btn-primary" href="/admin/categories/primary">Добавить основную категорию</a><a class="a-btn a-btn-soft" href="/admin/categories/new"><?= a_icon('plus') ?>Добавить подкатегорию</a></div></div>
  <form method="post" action="/admin/categories/move" class="category-move-form">
    <?= csrf_field() ?>
    <div class="a-card category-move-tools">
      <label for="category-move-target">Перенести отмеченные подкатегории</label>
      <select id="category-move-target" name="target_group" required>
        <option value="">Выберите группу</option>
        <?php foreach (catalog_primary_definitions() as $key=>$definition): ?><option value="<?= h($key) ?>"><?= h($definition[0]) ?></option><?php endforeach; ?>
      </select>
      <button class="a-btn a-btn-primary" type="submit">Перенести</button>
    </div>
  <?php foreach (catalog_groups() as $code=>$group): $rows=$children[$code] ?? [];  ?>
  <details class="a-card a-card-flush category-admin-group"<?= ($_GET['group'] ?? '')===$code ? ' open' : '' ?>>
    <summary><img src="<?= h($group['image']) ?>" alt="" width="42" height="42" loading="lazy"><b><?= h($group['name']) ?></b><span><?= (int)$group['cnt'] ?> товаров · <?= count($rows) ?> подкатегорий</span></summary>
    <div class="category-admin-actions"><a class="a-btn a-btn-soft" href="/admin/categories/new?group=<?= h($code) ?>">Добавить подкатегорию</a><a class="a-btn a-btn-ghost" href="/admin/categories/primary/<?= h($code) ?>">Редактировать основную</a></div>
    <ul class="a-plist">
    <?php foreach ($rows as $c): $ph = photo_row($c['photo_id']); ?>
      <li class="a-prow" id="subcat-<?= (int)$c['id'] ?>" data-id="<?= (int)$c['id'] ?>"><input type="checkbox" name="category_ids[]" value="<?= (int)$c['id'] ?>" aria-label="<?= h('Выбрать: '.$c['name']) ?>">
        <a class="a-prow-img" href="/admin/categories/<?= (int)$c['id'] ?>"><?= $ph ? '<img src="' . h(img_url($ph, 400)) . '" alt="">' : a_icon('catalog') ?></a>
        <a class="a-prow-main" href="/admin/categories/<?= (int)$c['id'] ?>"><b><?= h($c['name']) ?></b><small>/catalog/<?= h($c['slug']) ?> · <?= (int)$c['cnt'] ?> <?= plural($c['cnt'], 'товар', 'товара', 'товаров') ?> на сайте</small></a>
        <?= !$c['published'] ? '<span class="a-pill a-pill-gray">Скрыта</span>' : ($c['cnt'] ? '<span class="a-pill a-pill-ok">На сайте</span>' : '<span class="a-pill a-pill-gray">Нет товаров</span>') ?>
        <?php if (admin_can('products')): ?><a class="a-btn a-btn-ghost a-btn-sm" href="/admin/products?cat=<?= (int)$c['id'] ?>">Товары</a><a class="a-btn a-btn-soft a-btn-sm" href="/admin/products?assign=<?= (int)$c['id'] ?>">Добавить товары</a><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul></details>
  <?php endforeach; ?>
  </form>
  <?php
  a_foot(); return;
}

/* ================= марки деталей ================= */
if ($kind === 'brands') {
  $id = $sub === 'new' ? 0 : (int)$sub;
  if ($sub !== '') {
    $b = $id ? q_one('SELECT * FROM brands WHERE id = ?', [$id]) : ['name' => '', 'slug' => '', 'tagline' => '', 'description' => '', 'facts' => '[]', 'country' => '', 'logo_photo_id' => null, 'published' => 1, 'seo_title' => '', 'seo_desc' => ''];
    if (!$b) redirect('/admin/brands');
    $err = [];
    if (a_require_post()) {
      if (($_POST['action'] ?? '') === 'delete' && $id) {
        if(product_package_installed()&&q_val('SELECT 1 FROM products WHERE brand_id=? AND id IN (
              SELECT product FROM cm_package_parts UNION SELECT component FROM cm_package_parts) LIMIT 1',[$id])){
          flash('Бренд участвует в складской сборке. Сначала измените состав в «Остатки → Комплекты».');
          redirect('/admin/brands/'.$id);
        }
        q('UPDATE products SET brand_id = NULL WHERE brand_id = ?', [$id]); version_add('brand', $id, $b, 'delete', 'Удалена'); q('DELETE FROM brands WHERE id = ?', [$id]); flash('Бренд удалён.'); redirect('/admin/brands'); }
      $facts = [];
      foreach ((array)($_POST['facts'] ?? []) as $f) if (trim($f['k'] ?? '') !== '' && trim($f['v'] ?? '') !== '') $facts[] = [trim($f['k']), trim($f['v'])];
      $d = ['name' => trim($_POST['name'] ?? ''), 'slug' => trim($_POST['slug'] ?? '') ?: slugify($_POST['name'] ?? ''), 'tagline' => trim($_POST['tagline'] ?? ''), 'description' => trim($_POST['description'] ?? ''),
        'facts' => json_encode($facts, JSON_UNESCAPED_UNICODE), 'country' => trim($_POST['country'] ?? ''), 'logo_photo_id' => (int)($_POST['logo_photo_id'] ?? 0) ?: null, 'published' => !empty($_POST['published']) ? 1 : 0,
        'seo_title' => trim($_POST['seo_title'] ?? ''), 'seo_desc' => trim($_POST['seo_desc'] ?? ''), 'updated_at' => now()];
      if ($d['name'] === '') $err['name'] = 'Укажите название.';
      if (q_val('SELECT id FROM brands WHERE slug = ? AND id != ?', [$d['slug'], $id])) $err['slug'] = 'Такой адрес уже есть.';
      if (!$err) { if ($id) q_upd('brands', $d, $id); else $id = q_ins('brands', $d + ['sort' => (int)q_val('SELECT COALESCE(MAX(sort),0)+10 FROM brands')]); version_add('brand', $id, $d, 'publish', 'Сохранено'); flash('Бренд сохранён.'); redirect('/admin/brands'); }
      $b = array_merge($b, $d);
    }
    $facts = json_decode($b['facts'] ?: '[]', true) ?: [];
    a_head($id ? $b['name'] : 'Новый бренд', '/brands');
    ?>
    <form method="post" data-dirty-guard><?= csrf_field() ?>
      <div class="a-page-head"><div><a class="a-back" href="/admin/brands"><?= a_icon('arrow-left') ?>Бренды</a><h1><?= $id ? h($b['name']) : 'Новый бренд' ?></h1></div></div>
      <div class="a-edit-grid"><div class="a-edit-main">
        <section class="a-card">
          <div class="a-row2"><?= a_field('name', 'Название', $b['name'], ['required' => true, 'error' => $err['name'] ?? '', 'attrs' => ' data-slug-src']) ?><?= a_field('country', 'Страна производства', $b['country'], ['optional' => true]) ?></div>
          <?= a_field('tagline', 'Коротко', $b['tagline'], ['placeholder' => 'Газовые упоры для прямой замены']) ?>
          <?= a_field('description', 'Описание', $b['description'], ['type' => 'textarea', 'rows' => 8]) ?>
        </section>
        <section class="a-card"><h2>Факты в карточке марки</h2>
          <div class="a-repeat" data-repeat>
            <?php foreach (array_merge($facts, [['', '']]) as $i => [$k, $v]): ?><div class="a-rep-row" data-rep-row><input name="facts[<?= $i ?>][k]" value="<?= h($k) ?>" placeholder="Гарантия" aria-label="Подпись"><input name="facts[<?= $i ?>][v]" value="<?= h($v) ?>" placeholder="1 год" aria-label="Значение"><button type="button" class="a-icon-btn" data-rep-del aria-label="Убрать"><?= a_icon('trash') ?></button></div><?php endforeach; ?>
          </div>
          <button type="button" class="a-btn a-btn-soft a-btn-sm" data-rep-add><?= a_icon('plus') ?>Ещё факт</button>
        </section>
        <section class="a-card"><h2>Поисковики</h2><?= a_field('seo_title', 'Заголовок', $b['seo_title'], ['optional' => true]) ?><?= a_field('seo_desc', 'Описание', $b['seo_desc'], ['type' => 'textarea', 'rows' => 2, 'optional' => true]) ?><?= a_field('slug', 'Адрес: /brand/…', $b['slug'], ['error' => $err['slug'] ?? '', 'attrs' => ' data-slug']) ?></section>
      </div><aside class="a-edit-side">
        <section class="a-card"><?= a_photo_pick('logo_photo_id', $b['logo_photo_id'], 'Логотип','512 × 512') ?><p class="a-hint">Без логотипа название показывается шрифтом сайта.</p></section>
        <section class="a-card a-sticky-actions"><?= a_check('published', 'Показывать на сайте', $b['published']) ?><button class="a-btn a-btn-primary a-btn-block" type="submit" name="action" value="save">Сохранить</button>
          <?php if ($id): ?><button class="a-link-btn a-danger" type="submit" name="action" value="delete" data-confirm="Удалить бренд? У товаров поле «Бренд» станет пустым.">Удалить бренд</button><?php endif; ?></section>
      </aside></div>
    </form>
    <?php
    a_foot(); return;
  }
  a_head('Бренды', '/brands');
  ?>
  <div class="a-page-head"><div><h1>Бренды</h1><p class="a-muted">Производители: LIFTAUTOPRO, AUTOPLASTIC и другие. По ним работает фильтр «Бренд».</p></div><div class="a-head-btns"><a class="a-btn a-btn-primary" href="/admin/brands/new"><?= a_icon('plus') ?>Добавить</a></div></div>
  <div class="a-card a-card-flush"><ul class="a-plist" data-sortable="brands">
    <?php foreach (brands_all(false) as $b): $lg = photo_row($b['logo_photo_id']); ?><li class="a-prow" data-id="<?= (int)$b['id'] ?>"><span class="a-drag" aria-hidden="true"><?= a_icon('dots') ?></span><a class="a-prow-img" href="/admin/brands/<?= (int)$b['id'] ?>"><?= $lg ? '<img src="' . h(img_url($lg, 400)) . '" alt="">' : a_icon('shield') ?></a><a class="a-prow-main" href="/admin/brands/<?= (int)$b['id'] ?>"><b><?= h($b['name']) ?></b><small><?= h($b['tagline']) ?> · <?= (int)$b['cnt'] ?> <?= plural($b['cnt'], 'товар', 'товара', 'товаров') ?></small></a><?= $b['published'] ? '<span class="a-pill a-pill-ok">На сайте</span>' : '<span class="a-pill a-pill-gray">Скрыта</span>' ?><a class="a-btn a-btn-soft a-btn-sm" href="/admin/brands/<?= (int)$b['id'] ?>#f_name">Переименовать</a></li><?php endforeach; ?>
  </ul></div>
  <?php
  a_foot(); return;
}

/* ================= характеристики и фильтры ================= */
if ($kind === 'attributes') {
  if (a_require_post()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'delete') { $aid = (int)$_POST['id'];
      $code=(string)q_val('SELECT code FROM attributes WHERE id=?',[$aid]);
      if (str_starts_with($code,'mp_') || isset(PRODUCT_TRADE_CODES[$code]) || isset(PRODUCT_DIMENSIONS[$code]) || setting_raw('wb_attribute.'.$aid)) {
        flash('Поле импорта можно скрыть в настройках категории.','err'); redirect('/admin/attributes');
      } $used = (int)q_val('SELECT COUNT(*) FROM product_attrs WHERE attribute_id = ?', [$aid]); q('DELETE FROM attributes WHERE id = ?', [$aid]); flash('Характеристика удалена' . ($used ? " (была заполнена у $used " . plural($used, 'товара', 'товаров', 'товаров') . ')' : '') . '.'); redirect('/admin/attributes'); }
    foreach ((array)($_POST['attr'] ?? []) as $aid => $r) {
      $row = ['name' => rtrim(trim($r['name'] ?? ''), ': '), 'unit' => trim($r['unit'] ?? ''), 'filter' => !empty($r['filter']) ? 1 : 0, 'in_card' => !empty($r['in_card']) ? 1 : 0, 'in_buy' => !empty($r['in_buy']) ? 1 : 0];
      if ($row['name'] === '') continue;
      if ($aid === 'new') {
        $code = slugify($row['name']); $base = $code; $k = 2; while (q_val('SELECT id FROM attributes WHERE code = ?', [$code])) $code = $base . '-' . $k++;
        q_ins('attributes', $row + ['code' => $code, 'type' => ($r['type'] ?? 'number') === 'text' ? 'text' : 'number', 'sort' => (int)q_val('SELECT COALESCE(MAX(sort),0)+10 FROM attributes')]);
      } else {
        // смена типа: число ↔ текст (коды вроде ТН ВЭД и штрихкода — текст, чтобы не было пробелов между цифрами)
        $old = q_one('SELECT * FROM attributes WHERE id = ?', [(int)$aid]);
        $type = ($r['type'] ?? '') === 'text' ? 'text' : (($r['type'] ?? '') === 'number' ? 'number' : ($old['type'] ?? 'number'));
        if ($old && $type !== $old['type']) {
          if ($type === 'text') q("UPDATE product_attrs SET value_text = CASE WHEN value_num = CAST(value_num AS INTEGER) THEN printf('%d', value_num) ELSE CAST(value_num AS TEXT) END, value_num = NULL WHERE attribute_id = ? AND value_num IS NOT NULL", [(int)$aid]);
          else q("UPDATE product_attrs SET value_num = CAST(REPLACE(REPLACE(value_text, ' ', ''), ',', '.') AS REAL), value_text = NULL WHERE attribute_id = ? AND value_text IS NOT NULL", [(int)$aid]);
          $row['type'] = $type;
          if ($type === 'text') $row['filter'] = 0;
        }
        q_upd('attributes', $row, (int)$aid);
      }
    }
    version_add('attributes', 'all', q_all('SELECT * FROM attributes'), 'publish', 'Сохранено');
    flash('Характеристики сохранены.'); redirect('/admin/attributes');
  }
  a_head('Фильтры и характеристики', '/attributes');
  ?>
  <div class="a-page-head"><div><h1>Фильтры и характеристики</h1><p class="a-muted">Характеристики заполняются в карточке товара. Числовые можно включить фильтром «от — до» в каталоге: он появится в категориях, где у товаров есть это значение.</p></div></div>
  <form method="post" data-dirty-guard><?= csrf_field() ?>
    <div class="a-card a-card-flush">
      <div class="a-attr a-attr-h"><span></span><span>Название</span><span>Ед. изм.</span><span>Тип</span><span>Фильтр в каталоге</span><span>В карточке</span><span>Справа у цены</span><span></span></div>
      <ul class="a-plist" data-sortable="attributes">
        <?php foreach (attributes_all() as $at): if (product_spec_internal($at) || ($at['code']!==PRODUCT_VEHICLE_MODEL && product_vehicle_model_label($at['name']))) continue; $n = (int)q_val('SELECT COUNT(*) FROM product_attrs WHERE attribute_id = ?', [$at['id']]); ?>
        <li class="a-attr" data-id="<?= (int)$at['id'] ?>">
          <span class="a-drag" aria-hidden="true"><?= a_icon('dots') ?></span>
          <input name="attr[<?= (int)$at['id'] ?>][name]" value="<?= h($at['name']) ?>" aria-label="Название">
          <input name="attr[<?= (int)$at['id'] ?>][unit]" value="<?= h($at['unit']) ?>" aria-label="Единица" placeholder="мм">
          <span class="a-attr-type"><select name="attr[<?= (int)$at['id'] ?>][type]" aria-label="Тип"><option value="number"<?= $at['type'] === 'number' ? ' selected' : '' ?>>число</option><option value="text"<?= $at['type'] === 'text' ? ' selected' : '' ?>>текст</option></select><small class="a-muted"><?= $n ?> тов.</small></span>
          <label class="a-switch a-switch-sm"><input type="checkbox" name="attr[<?= (int)$at['id'] ?>][filter]" value="1"<?= $at['filter'] ? ' checked' : '' ?><?= $at['type'] !== 'number' ? ' disabled' : '' ?>><span class="a-sw"></span><span class="a-sr-m">Фильтр</span></label>
          <label class="a-switch a-switch-sm"><input type="checkbox" name="attr[<?= (int)$at['id'] ?>][in_card]" value="1"<?= $at['in_card'] ? ' checked' : '' ?>><span class="a-sw"></span><span class="a-sr-m">В карточке</span></label>
          <label class="a-switch a-switch-sm" title="Показывать в правом блоке карточки товара, рядом с ценой и кнопками покупки"><input type="checkbox" name="attr[<?= (int)$at['id'] ?>][in_buy]" value="1"<?= !empty($at['in_buy']) ? ' checked' : '' ?>><span class="a-sw"></span><span class="a-sr-m">Справа у цены</span></label>
          <button class="a-icon-btn" type="submit" name="action" value="delete" formnovalidate onclick="this.form.querySelector('[name=id]').value='<?= (int)$at['id'] ?>'" data-confirm="Удалить характеристику «<?= h($at['name']) ?>»? Значения у товаров пропадут." aria-label="Удалить"><?= a_icon('trash') ?></button>
        </li>
        <?php endforeach; ?>
      </ul>
      <input type="hidden" name="id" value="">
      <div class="a-attr a-attr-new"><span><?= a_icon('plus') ?></span><input name="attr[new][name]" placeholder="Новая: например, Ход штока" aria-label="Название новой характеристики"><input name="attr[new][unit]" placeholder="мм" aria-label="Единица"><select name="attr[new][type]" aria-label="Тип"><option value="number">число</option><option value="text">текст</option></select><label class="a-switch a-switch-sm"><input type="checkbox" name="attr[new][filter]" value="1"><span class="a-sw"></span><span class="a-sr-m">Фильтр</span></label><label class="a-switch a-switch-sm"><input type="checkbox" name="attr[new][in_card]" value="1" checked><span class="a-sw"></span><span class="a-sr-m">В карточке</span></label><label class="a-switch a-switch-sm"><input type="checkbox" name="attr[new][in_buy]" value="1"><span class="a-sw"></span><span class="a-sr-m">Справа у цены</span></label><span></span></div>
    </div>
    <div class="a-bar"><button class="a-btn a-btn-primary" type="submit" name="action" value="save">Сохранить</button></div>
  </form>
  <div class="a-card"><h2>Какие фильтры есть в каталоге</h2><ul class="a-mini"><li><b>Автомобиль</b> — марка, модель, год, кузов, двигатель. Берётся из совместимости товаров и справочника «Автомобили».</li><li><b>Бренд</b> — из раздела «Бренды».</li><li><b>Числовые характеристики</b> с включённым фильтром — диапазон «от — до».</li><li><b>Название детали</b> — поле поиска по названию в фильтре каталога.</li></ul><h2>Где видны характеристики</h2><ul class="a-mini"><li><b>В карточке</b> — две первые числовые видны в плитке каталога. Набор и порядок на странице товара задаются в его редакторе.</li><li>Служебные данные для импорта хранятся отдельно от настроек витрины. Сертификат добавляется в карточке товара со ссылкой на реестр.</li></ul></div>
  <?php
  a_foot(); return;
}

/* ================= автомобили ================= */
if ($kind === 'cars') {
  if (a_require_post()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'make_save') {
      $mid = (int)($_POST['make_id'] ?? 0); $name = trim($_POST['name'] ?? '');
      if ($name !== '') {
        $row = ['name' => $name, 'aliases' => trim($_POST['aliases'] ?? '')];
        $slug = slugify($name);
        if ($mid) q_upd('makes', $row, $mid);
        elseif (q_val('SELECT id FROM makes WHERE slug = ?', [$slug])) flash('Такая марка уже есть.', 'err');
        else $mid = q_ins('makes', $row + ['slug' => $slug, 'sort' => (int)q_val('SELECT COALESCE(MAX(sort),0)+10 FROM makes')]);
      }
      flash('Сохранено.'); redirect('/admin/cars' . ($mid ? '?make=' . $mid : ''));
    }
    if ($act === 'make_delete') {
      $mid = (int)$_POST['make_id'];
      $used = (int)q_val('SELECT COUNT(*) FROM compat c JOIN models m ON m.id = c.model_id WHERE m.make_id = ?', [$mid]);
      if ($used) flash("Марка используется в совместимости ($used " . plural($used, 'строка', 'строки', 'строк') . '). Сначала уберите её из товаров.', 'err');
      else { q('DELETE FROM makes WHERE id = ?', [$mid]); flash('Бренд удалён.'); }
      redirect('/admin/cars');
    }
    if ($act === 'models_save') {
      $mid = (int)$_POST['make_id'];
      foreach ((array)($_POST['m'] ?? []) as $k => $r) {
        $name = trim($r['name'] ?? ''); if ($name === '') continue;
        $row = ['name' => $name, 'aliases' => trim($r['aliases'] ?? ''), 'year_from' => (int)($r['yf'] ?? 0) ?: null, 'year_to' => (int)($r['yt'] ?? 0) ?: null, 'bodies' => implode(', ', (array)($r['bodies'] ?? []))];
        if ($k === 'new') {
          $slug = slugify($name); $b = $slug; $i = 2; while (q_val('SELECT id FROM models WHERE make_id = ? AND slug = ?', [$mid, $slug])) $slug = $b . '-' . $i++;
          q_ins('models', $row + ['make_id' => $mid, 'slug' => $slug, 'sort' => (int)q_val('SELECT COALESCE(MAX(sort),0)+10 FROM models WHERE make_id = ?', [$mid])]);
        } else q_upd('models', $row, (int)$k);
      }
      version_add('cars', (string)$mid, q_all('SELECT * FROM models WHERE make_id = ?', [$mid]), 'publish', 'Модели сохранены');
      flash('Модели сохранены.'); redirect('/admin/cars?make=' . $mid);
    }
    if ($act === 'model_delete') {
      $id = (int)$_POST['model_id']; $mid = (int)q_val('SELECT make_id FROM models WHERE id = ?', [$id]);
      $used = (int)q_val('SELECT COUNT(*) FROM compat WHERE model_id = ?', [$id]);
      if ($used) flash("Модель есть в совместимости у $used " . plural($used, 'товара', 'товаров', 'товаров') . '. Сначала уберите её из карточек.', 'err');
      else { q('DELETE FROM models WHERE id = ?', [$id]); flash('Модель удалена.'); }
      redirect('/admin/cars?make=' . $mid);
    }
  }
  $makes = q_all('SELECT mk.*, (SELECT COUNT(*) FROM models m WHERE m.make_id = mk.id) AS nm FROM makes mk ORDER BY sort, name');
  $cur = (int)($_GET['make'] ?? ($makes[0]['id'] ?? 0));
  $make = null; foreach ($makes as $m) if ($m['id'] == $cur) $make = $m;
  $models = $make ? q_all('SELECT m.*, (SELECT COUNT(*) FROM compat c WHERE c.model_id = m.id) AS used FROM models m WHERE make_id = ? ORDER BY sort, name', [$cur]) : [];
  $bodies = site('bodies');
  a_head('Автомобили', '/cars');
  ?>
  <div class="a-page-head"><div><h1>Справочник автомобилей</h1><p class="a-muted">Марки и модели для подбора. В подборе на сайте видны только модели, у которых есть товары.</p></div></div>
  <div class="a-cars">
    <div class="a-card a-card-flush a-makes">
      <ul class="a-plist" data-sortable="makes">
        <?php foreach ($makes as $m): ?><li class="a-prow<?= $m['id'] == $cur ? ' is-on' : '' ?>" data-id="<?= (int)$m['id'] ?>"><span class="a-drag" aria-hidden="true"><?= a_icon('dots') ?></span><a class="a-prow-main" href="/admin/cars?make=<?= (int)$m['id'] ?>"><b><?= h($m['name']) ?></b><small><?= (int)$m['nm'] ?> <?= plural($m['nm'], 'модель', 'модели', 'моделей') ?></small></a></li><?php endforeach; ?>
      </ul>
      <form class="a-pad a-inline-add" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="make_save"><input name="name" placeholder="Новый бренд, например Kia" aria-label="Новый бренд" required><button class="a-btn a-btn-soft a-btn-sm" type="submit"><?= a_icon('plus') ?>Добавить</button></form>
    </div>
    <?php if ($make): ?>
    <div class="a-cars-main">
      <form class="a-card" method="post"><?= csrf_field() ?><input type="hidden" name="make_id" value="<?= (int)$make['id'] ?>">
        <div class="a-row2"><?= a_field('name', 'Марка', $make['name'], ['required' => true]) ?><?= a_field('aliases', 'Как ещё ищут', $make['aliases'], ['optional' => true, 'placeholder' => 'форд', 'hint' => 'Русское написание и сленг через пробел — для поиска.']) ?></div>
        <div class="a-btns"><button class="a-btn a-btn-soft a-btn-sm" type="submit" name="action" value="make_save">Сохранить марку</button><button class="a-link-btn a-danger" type="submit" name="action" value="make_delete" data-confirm="Удалить бренд <?= h($make['name']) ?> со всеми моделями?">Удалить бренд</button></div>
      </form>
      <form class="a-card a-card-flush" method="post" data-dirty-guard><?= csrf_field() ?><input type="hidden" name="make_id" value="<?= (int)$make['id'] ?>"><input type="hidden" name="model_id" value="">
        <div class="a-card-head a-pad"><h2>Модели <?= h($make['name']) ?></h2></div>
        <ul class="a-plist" data-sortable="models">
          <?php foreach (array_merge($models, [['id' => 'new', 'name' => '', 'aliases' => '', 'year_from' => '', 'year_to' => '', 'bodies' => '', 'used' => 0]]) as $m): $isNew = $m['id'] === 'new'; $sel = list_split($m['bodies']); ?>
          <li class="a-model<?= $isNew ? ' a-model-new' : '' ?>"<?= $isNew ? '' : ' data-id="' . (int)$m['id'] . '"' ?>>
            <span class="a-drag" aria-hidden="true"><?= $isNew ? a_icon('plus') : a_icon('dots') ?></span>
            <div class="a-model-f">
              <div class="a-row4">
                <div class="a-field"><label>Модель</label><input name="m[<?= $m['id'] ?>][name]" value="<?= h($m['name']) ?>" placeholder="<?= $isNew ? 'Новая модель, например Focus IV' : '' ?>"></div>
                <div class="a-field"><label>Как ещё ищут</label><input name="m[<?= $m['id'] ?>][aliases]" value="<?= h($m['aliases']) ?>" placeholder="фокус 4"></div>
                <div class="a-field"><label>Годы выпуска</label><div class="a-range"><input name="m[<?= $m['id'] ?>][yf]" value="<?= h($m['year_from']) ?>" inputmode="numeric" placeholder="с" aria-label="с"><span>—</span><input name="m[<?= $m['id'] ?>][yt]" value="<?= h($m['year_to']) ?>" inputmode="numeric" placeholder="по" aria-label="по"></div></div>
                <div class="a-field a-model-used"><span class="a-lbl">В товарах</span><span><?= (int)$m['used'] ?></span></div>
              </div>
              <div class="a-chips"><?php foreach ($bodies as $b): ?><label class="a-chip"><input type="checkbox" name="m[<?= $m['id'] ?>][bodies][]" value="<?= h($b) ?>"<?= in_array($b, $sel, true) ? ' checked' : '' ?>><span><?= h($b) ?></span></label><?php endforeach; ?></div>
            </div>
            <?php if (!$isNew): ?><button class="a-icon-btn" type="submit" name="action" value="model_delete" onclick="this.form.model_id.value='<?= (int)$m['id'] ?>'" data-confirm="Удалить модель <?= h($m['name']) ?>?" aria-label="Удалить модель"><?= a_icon('trash') ?></button><?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
        <div class="a-bar a-pad"><button class="a-btn a-btn-primary" type="submit" name="action" value="models_save">Сохранить модели</button></div>
      </form>
      <p class="a-hint">Кузова модели подсказывают, какие варианты отметить в совместимости товара. Список кузовов меняется в «Настройках».</p>
    </div>
    <?php endif; ?>
  </div>
  <?php
  a_foot(); return;
}
