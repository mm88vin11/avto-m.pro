<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
require APP_DIR . '/lib/mp_catalog_rules.php';
require APP_DIR . '/lib/product_list_edit.php';

$db = db();
$lock = fopen(cfg('data_dir') . '/mp-content.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(2);
$db->beginTransaction();
try {
  $removed = 0;
  $detached = 0;
  // Limit deletion to cards identified as automatic creations in the published history.
  $imported = q_all("SELECT p.id,p.name,c.name AS category FROM products p LEFT JOIN categories c ON c.id=p.category_id
       WHERE NOT EXISTS (SELECT 1 FROM drafts d WHERE d.entity='product' AND d.entity_id=CAST(p.id AS TEXT))
       AND EXISTS (SELECT 1 FROM versions v WHERE v.entity='product' AND v.entity_id=CAST(p.id AS TEXT)
         AND v.note='Фото и данные с маркетплейса')
       AND EXISTS (SELECT 1 FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id
         WHERE pp.product_id=p.id AND ph.ext='cdn')
       AND NOT EXISTS (SELECT 1 FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id
         WHERE pp.product_id=p.id AND ph.ext<>'cdn')");
  foreach ($imported as $product) {
    if (!mp_is_auto_part($product['name'], $product['category'] ?? '')) {
      list_delete_product((int)$product['id']);
      $removed++;
    }
  }
  foreach (q_all('SELECT DISTINCT product_id FROM product_photos') as $row) {
    $id = (int)$row['product_id'];
    $gallery = q_all('SELECT ph.* FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id WHERE pp.product_id=? ORDER BY pp.sort,ph.id', [$id]);
    $drop = mp_gallery_duplicates($gallery);
    if (!$drop) continue;
    foreach ($drop as $photoId) q('DELETE FROM product_photos WHERE product_id=? AND photo_id=?', [$id,$photoId]);
    if ($draft = draft_get('product',$id)) {
      $draft['photos'] = array_values(array_filter($draft['photos'] ?? [], fn($p) => !in_array((int)$p['id'],$drop,true)));
      draft_save('product',$id,$draft);
    }
    version_add('product',$id,product_snapshot($id),'publish','Убраны повторные фото площадок');
    $detached += count($drop);
  }
  q("DELETE FROM categories WHERE name IN ('Крабы','Отвертки','Копилки','Сундучки свадебные') AND NOT EXISTS (SELECT 1 FROM products WHERE category_id=categories.id)");
  if (in_array('--apply', $argv, true)) $db->commit(); else $db->rollBack();
  echo json_encode(['removed'=>$removed,'detached'=>$detached]), PHP_EOL;
} catch (Throwable $e) {
  if ($db->inTransaction()) $db->rollBack();
  throw $e;
}
