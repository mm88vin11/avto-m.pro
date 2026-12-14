<?php
// Fixture with two sellers per platform, all using the same API base.
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$key=$_SERVER['HTTP_API_KEY']??$_SERVER['HTTP_AUTHORIZATION']??'';
if ($path==='/display') {echo '{"products":[]}';return;}
if (!preg_match('/^(wb|ozon|ymarket)-([12])$/',$key,$matches)) {http_response_code(401);exit;}
[, $market,$n]=$matches;
if ($market==='ozon' && ($_SERVER['HTTP_CLIENT_ID']??'')!=='90'.$n) {http_response_code(401);exit;}
$name='Газовый упор багажника';
$category='Газовые упоры багажника';
$sku=strtoupper($market).'-'.$n;
$tn='8708990000';
$ok='29.32.30.000';
$codes=['tnved'=>$tn,'okpd2'=>$ok,'oem'=>'OEM-'.$sku];
$basePrice=['wb'=>1000,'ozon'=>2000,'ymarket'=>3000][$market];
$price=$basePrice+(int)$n;
$nm=45100000+(int)$n;
$oid=65000000+(int)$n;
$mapping=['marketSku'=>7700000+(int)$n,'marketSkuName'=>$name,'marketCategoryName'=>$category];
$data=match($path){
  '/content/v2/object/parent/all'=>['data'=>[]],
  '/content/v2/get/cards/list'=>['cards'=>[$codes+['vendorCode'=>$sku,'nmID'=>$nm,'subjectName'=>$category,'title'=>$name,'brand'=>'Stellox',
      'photos'=>[['big'=>"https://basket-01.wbbasket.ru/vol1/part1/$nm/images/big/1.webp"]]]]],
  '/api/v2/list/goods/filter'=>['data'=>['listGoods'=>[['nmID'=>$nm,'sizes'=>[['price'=>$price]]]]]],
  '/v3/product/list'=>['result'=>['items'=>[['offer_id'=>$sku,'product_id'=>$oid]],'total'=>1,'last_id'=>'']],
  '/v3/product/info/list'=>['items'=>[$codes+['offer_id'=>$sku,'id'=>$oid,'sku'=>$oid+300,'name'=>$name,'brand'=>'Stellox','category_name'=>$category,'primary_image'=>["https://cdn1.ozone.ru/s3/test/$oid.jpg"]]]],
  '/v4/product/info/attributes'=>['result'=>[['offer_id'=>$sku,'id'=>$oid,'images'=>[],'attributes'=>[],'type_id'=>12,'description_category_id'=>77]]],
  '/v1/description-category/attribute'=>['result'=>[['id'=>41,'name'=>'ТН ВЭД']]],
  '/v1/product/certificate/list'=>['result'=>['page_count'=>1,'certificates'=>[]]],
  '/v5/product/info/prices'=>['items'=>[['offer_id'=>$sku,'product_id'=>$oid,'price'=>['price'=>$price]]]],
  "/v2/businesses/80$n/offer-cards"=>['result'=>['offerCards'=>[['offerId'=>$sku,'mapping'=>$mapping]]]],
  "/v2/businesses/80$n/offer-mappings"=>['result'=>['offerMappings'=>[['mapping'=>$mapping,'offer'=>$codes+['offerId'=>$sku,'name'=>$name,'vendor'=>'Stellox','pictures'=>["https://avatars.mds.yandex.net/get-mpic/1000/fixture$n/orig"]]]]]],
  "/v2/businesses/80$n/offer-prices"=>['result'=>['offers'=>[['offerId'=>$sku,'price'=>['currencyId'=>'RUB','value'=>$price]]]]],
  default=>[],
};
header('Content-Type: application/json');
echo json_encode($data);
