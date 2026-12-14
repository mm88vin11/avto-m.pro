<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$request = json_decode(file_get_contents('php://input'), true) ?: [];
if (str_starts_with($path,'/second/')) {
  $key=$_SERVER['HTTP_AUTHORIZATION']??'';
  if ($key!=='second') {http_response_code(401);exit;}
  $data=match(substr($path,7)) {
    '/content/v2/object/parent/all'=>['data'=>[]],
    '/content/v2/get/cards/list'=>['cards'=>[[
      'nmID'=>2537000002,'vendorCode'=>'SECOND-ITEM','title'=>'Газовый упор багажника','subjectName'=>'Газовые упоры багажника',
      'brand'=>'Stellox','photos'=>[['big'=>'https://basket-01.wbbasket.ru/vol1/part1/2537000002/images/big/1.webp']],
      'compliance'=>['classification'=>['tnVedCode'=>['code'=>'8708990000'],'productCodes'=>[['type'=>'OKPD2','code'=>'293230000']]]],
      'documents'=>[['type'=>'certificate','number'=>'ЕАЭС RU С-TEST.AA01.29151','status'=>'approved']],
    ]]],
    '/api/v2/list/goods/filter'=>['data'=>['listGoods'=>[['nmID'=>2537000002,'sizes'=>[['price'=>5678]]]]]],
    default=>[],
  };
  echo json_encode($data);exit;
}
if (str_starts_with($path, '/partial/')) {
  $path = substr($path, strlen('/partial'));
  if($path==='/v3/product/info/list'){http_response_code(503);echo '{"message":"fixture outage"}';return;}
  if($path==='/v1/product/certificate/list'){
   echo json_encode(['result'=>['certificates'=>array_map(fn($id)=>['certificate_id'=>$id,'certificate_number'=>'ЕАЭС RU Д-TEST.AA01.2915'.$id,'type_code'=>'declaration','status_code'=>'approved','products_count'=>1000],[1,2]),'page_count'=>1]]);return;
  }
  if($path==='/v1/product/certificate/products/list'){
   $req=json_decode(file_get_contents('php://input'),true);
   $start=($req['last_id']??200000)+1;
   $end=$req['certificate_id']===1?200001:201000;
   $rows=$start>$end?[]:array_map(fn($i)=>['product_id'=>$i,'product_status_code'=>'approved'],range($start,min($start+249,$end)));
   echo json_encode(['result'=>['items'=>$rows,'count'=>1000]]);return;
  }
}
$tn = '8708990000'; $ok = '29.32.30.000';
$certificate = 'ЕАЭС RU С-TEST.AA01.29151';
$declaration = 'ЕАЭС RU Д-TEST.AA01.29152';
$ids = range(1, 1000);
$which = static fn($sku) => (int)substr((string)$sku, 3);
$result = match ($path) {
  '/api/v2/list/goods/filter' => ['data'=>['listGoods'=>array_map(static fn($nm)=>[
    'nmID'=>$nm,'currencyIsoCode4217'=>'RUB','sizes'=>[['price'=>1234,'discountedPrice'=>1234]],
  ],$request['nmList'] ?? range(100001,100999))]],
  '/display' => ['products'=>[]],
  '/content/v2/object/parent/all' => ['data'=>[]],
  '/content/v2/get/cards/list' => (function () use ($request, $certificate, $tn, $ok) {
    $offset = max(0, (int)($request['settings']['cursor']['nmID'] ?? 100000) - 100000);
    $cards = [];
    for ($i=$offset+1;$i<=min($offset+100,1000);$i++) {
      $cards[] = ['nmID'=>100000+$i,'vendorCode'=>'WB-'.$i,'title'=>'Газовый упор',
        'documents'=>[['type'=>'certificate','number'=>$certificate,'status'=>'approved']],
        'characteristics'=>[['name'=>'ТН ВЭД ЕАЭС','value'=>[$tn]],['name'=>'Код ОКПД 2','value'=>[$ok]]],
        'extraField'=>['fixture'=>$i]];
    }
    return ['cards'=>$cards,'cursor'=>['nmID'=>100000+$offset+count($cards),'updatedAt'=>'2026-01-01T09:00:00Z','total'=>count($cards)]];
  })(),
  '/v3/product/list' => (function () use ($request) {
    $start = !empty($request['last_id']) ? 501 : 1;
    return ['result'=>['items'=>array_map(fn($i)=>['offer_id'=>'OZ-'.$i,'product_id'=>200000+$i],range($start,$start+499)),
      'last_id'=>$start===1?'next':'','total_items'=>1000]];
  })(),
  '/v3/product/info/list' => ['items'=>array_map(fn($sku)=>['offer_id'=>$sku,'id'=>200000+$which($sku),'sku'=>210000+$which($sku)],
    $request['offer_id']??[])],
  '/v4/product/info/attributes' => ['result'=>array_map(fn($sku)=>[
    'id'=>200000+$which($sku),'offer_id'=>$sku,'description_category_id'=>77,'type_id'=>12,
    'attributes'=>[['id'=>41,'values'=>[['value'=>$tn]]],['id'=>42,'values'=>[['value'=>$ok]]]],
  ],$request['filter']['offer_id']??[])],
  '/v1/description-category/attribute' => ['result'=>[['id'=>41,'name'=>'ТН ВЭД ЕАЭС'],['id'=>42,'name'=>'Код ОКПД 2']]],
  '/v1/product/certificate/list' => ['result'=>['page_count'=>1,'certificates'=>[[
    'certificate_id'=>303,'certificate_number'=>$declaration,'type_code'=>'declaration','status_code'=>'approved','expire_date'=>'2099-12-31',
  ]]]],
  '/v1/product/certificate/products/list' => ['result'=>['items'=>empty($request['last_id']) ? array_map(fn($i)=>['product_id'=>200000+$i,'product_status_code'=>'approved'],$ids) : []]],
  '/v2/businesses/33/offer-cards', '/v2/businesses/33/offer-mappings' => (function() use($path,$tn,$ok,$certificate) {
    $offset=(int)($_GET['pageToken']??0);
    $cards=str_ends_with($path,'offer-cards');
    $size=(int)($_GET['limit']??0);
    if ($size<1 || $size>($cards?200:100)) throw new RuntimeException('Invalid Market page size');
    $limit=$cards?1000:999;
    $out=[];
    for($i=$offset+1;$i<=min($offset+$size,$limit);$i++){
      $category=['marketCategoryId'=>40,'marketSku'=>300000+$i,'marketSkuName'=>'Газовый упор'];
      $out[]=$cards?['offerId'=>'YM-'.$i,'mapping'=>$category,'parameterValues'=>[['parameterId'=>55,'value'=>$ok]],
        'classification'=>['tnved'=>$tn],'documents'=>[['type'=>'certificate','number'=>$certificate,'status'=>'approved']]]
        : ['offer'=>['offerId'=>'YM-'.$i,'name'=>'Газовый упор','certificates'=>[$certificate],
            'commodityCodes'=>[['type'=>'CUSTOMS_COMMODITY_CODE','code'=>$tn]]], 'mapping'=>$category];
    }
    return ['result'=>[($cards?'offerCards':'offerMappings')=>$out,'paging'=>$offset+$size<$limit?['nextPageToken'=>(string)($offset+$size)]:[]]];
  })(),
  '/v2/category/40/parameters' => ['result'=>['parameters'=>[['id'=>55,'name'=>'Код ОКПД 2']]]],
  default => [],
};
header('Content-Type: application/json');
echo json_encode($result, JSON_UNESCAPED_UNICODE);
