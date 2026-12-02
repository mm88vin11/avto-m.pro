<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function list_edit_price($raw) {
  $v = num_clean($raw);
  if ($v === '') return null;
  if (!preg_match('~^\d{1,9}(?:\.\d{1,2})?$~D',$v)) throw new DomainException('Укажите цену в рублях, например 2 628.');
  return (float)$v;
}

function list_block_sku($sku) {
  q('CREATE TABLE IF NOT EXISTS mp_excluded_skus (sku TEXT PRIMARY KEY COLLATE NOCASE)');
  q('INSERT OR IGNORE INTO mp_excluded_skus VALUES (?)',[$sku]);
}

function list_edit_product($id,$sku,$price) {
  $row=q_one('SELECT sku,price_from FROM products WHERE id=?',[$id]);
  if (!$row || $sku==='' || mb_strlen($sku)>120) throw new DomainException('Проверьте товар и артикул.');
  if (q_val('SELECT id FROM products WHERE sku=? AND id!=?',[$sku,$id])) throw new DomainException('Такой артикул уже занят.');
  if ($row['sku']!==$sku) list_block_sku($row['sku']);
  q('UPDATE products SET sku=?,sku_norm=?,price_from=?,updated_at=? WHERE id=?',[$sku,norm_code($sku),$price,now(),$id]);
  setting_save('mp_discount.'.$id,false);
  setting_save('manual_price.'.$id,$price!==null);
  if ($draft=draft_get('product',$id)) { $draft['sku']=$sku;$draft['price_from']=$price;draft_save('product',$id,$draft); }
  version_add('product',$id,product_snapshot($id),'publish','Редактирование артикула и цены');
}

function list_delete_product($id) {
  $snap=product_snapshot($id);
  if (!$snap) return;
  list_block_sku($snap['sku']);
  version_add('product',$id,$snap,'delete','Удалён');
  draft_drop('product',$id);
  q('DELETE FROM settings WHERE key IN (?,?,?,?)',['manual_price.'.$id,'wb_discount.'.$id,'mp_discount.'.$id,'mp_prices.'.$id]);
  q('DELETE FROM clicks WHERE product_id=?',[$id]);
  q('DELETE FROM products WHERE id=?',[$id]);
}
