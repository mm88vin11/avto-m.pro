<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

/**
 * Optional link between one Yandex business and one nominated WB profile.
 * Index the complete offer set first. Neither SKU nor a check digit alone is
 * evidence that a product should be attached to a different shop's catalog.
 */
final class MpCrossShop {
  private array $sku=[];
  private array $gtin=[];
  private array $sources=[];
  private array $incoming=[];
  private array $codes=[];
  private int $wb;
  private int $shop;
  private int $version;

  public function __construct(string $selected,array $cards) {
    $this->shop=shop_id('mp');
    if (!preg_match('/^(?:0|[1-9][0-9]*)$/D',$selected) || !isset(shop_list('mp')[$selected]) || (int)$selected===$this->shop)
      throw new DomainException('Для сверки Яндекса выберите другой магазин Wildberries.');
    $this->wb=(int)$selected;
    $this->refresh();
    foreach ($cards as $card) {
      foreach (mp_verified_gtins(mp_fact_values($card[2]['trade-ean']??[])) as $number)
        $this->incoming[$number][$card[8]]=true;
    }
  }
  public function refresh(): void {
    $revision=(int)q_val('PRAGMA data_version');
    if (isset($this->version) && $revision===$this->version) return;
    $this->version=$revision;
    $this->sku=$this->gtin=$this->sources=$this->codes=[];
    foreach (q('SELECT id,sku FROM products') as $p) $this->sku[self::key($p['sku'])][(int)$p['id']]=true;
    foreach (q("SELECT i.product_id AS id,i.shop_id,i.market,i.offer_code,i.external_id,
        json_extract(c.payload,'$.attributes.trade-ean') AS codes,json_extract(c.payload,'$.codes') AS classification
        FROM mp_product_ids i LEFT JOIN mp_product_content c
          ON i.market=c.market AND i.product_id=c.product_id AND i.external_id=c.external_id
        WHERE i.retired=0 AND i.product_id IS NOT NULL") as $item) {
      $id=(int)$item['id'];
      $key=self::key($item['offer_code']);
      if ($key!=='') $this->sku[$key][$id]=true;
      $verified=mp_verified_gtins((array)json_decode($item['codes']??'[]',true));
      foreach ($verified as $code) $this->gtin[$code][$id]=true;
      if ($item['market']==='wb' && (int)$item['shop_id']===$this->wb) {
        $this->sources[$id]=[$key,$verified,$item['external_id']];
        $this->codes[$id]=(array)json_decode($item['classification']??'[]',true);
      }
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    }
  }

  public function review(int $id,string $sku,array $facts,string $title=''): array {
    if (!isset($this->sources[$id])) return [];
    $check=mp_cross_code_review($this->codes[$id]??[],$facts['codes']??[]);
    if (!$check) return [];
    [$selected,,$reason]=avito_market_numbers($facts['attributes']??[],$sku,$title);
    $notes=[];
    if ($selected[1]) $notes[]='OEM · '.array_key_first($selected[1]);
    if ($selected[2]) $notes[]='Партномер · '.array_key_first($selected[2]);
    return ['id'=>$id,'sku'=>$sku,'oem'=>$notes ? implode(' / ',$notes) : $reason]+$check;
  }

  private static function key(string $sku): string {return mb_strtolower(trim($sku));}

  public function resolve(string $external,string $sku,array $codes,string $key): int {
    if (shop_id('mp')!==$this->shop) throw new DomainException('Магазин для сверки изменился.');
    $lookup=self::key($sku);
    $target=$this->sku[$lookup]??[];
    $shared=false;
    foreach ($codes as $n) {
      if (count($this->incoming[$n]??[])!==1 || !isset($this->incoming[$n][$external])) $shared=true;
      $target+=($this->gtin[$n]??[]);
    }
    if (!$target) return 0;
    $foreign=array_intersect_key($target,$this->sources);
    if (!$foreign) return 0;
    if ($shared || count($target)!==1)
      throw new DomainException('Артикул или GTIN встречается у нескольких товаров. Связь Яндекса с WB не создана.');
    $id=(int)array_key_first($foreign);
    [$offer,$known,$nm]=$this->sources[$id];
    if ($lookup==='' || $lookup!==$offer || !$known || !$codes || !array_intersect($known,$codes))
      throw new DomainException('Для товара №'.$id.' нужны одновременно совпадающий артикул WB и проверенный GTIN.');
    if ($key!=='' && array_diff(mp_link_owners('ymarket',$key),[$id]))
      throw new DomainException('Ссылка Яндекса ведёт на другой товар. Проверьте привязку.');
    // Recheck the nominated WB record inside the write transaction. If another
    // connection commits, verify all matching candidates again on the next run.
    if ($this->version!==(int)q_val('PRAGMA data_version')) throw new DomainException('Данные изменились во время сверки Яндекса. Повторите импорт.');
    $source=q_one("SELECT i.offer_code,json_extract(c.payload,'$.attributes.trade-ean') AS codes
        FROM mp_product_ids i JOIN mp_product_content c
        ON i.market=c.market AND i.product_id=c.product_id AND i.external_id=c.external_id
        WHERE i.market='wb' AND i.shop_id=? AND i.retired=0 AND i.product_id=? AND i.external_id=?",
        [$this->wb,$id,$nm]);
    if (!$source || self::key($source['offer_code'])!==$offer ||
        mp_verified_gtins((array)json_decode($source['codes']??'[]',true))!==$known)
      throw new DomainException('Артикул или GTIN WB изменился. Повторите сверку Яндекса.');
    return $id;
  }
}

/** Compare canonical values. The descriptive suffix in a Market label is not a different code. */
function mp_cross_code_review(array $wb,array $market): array {
  $result=['wb'=>[],'ymarket'=>[]];
  $review=false;
  foreach (['TNVED','OKPD2'] as $tag) {
    $union=[];
    foreach (['wb'=>$wb,'ymarket'=>$market] as $name=>$src) {
      $codes=[];
      foreach ($src[$tag]??[] as $raw) {
        $v=avito_code_value($tag,(string)$raw);
        if ($v!=='') $codes[$v]=$v;
      }
      $result[$name][$tag]=implode(', ',$codes);
      $union+=$codes;
    }
    if (count($union)>1) $review=true;
  }
  return $review ? $result : [];
}
