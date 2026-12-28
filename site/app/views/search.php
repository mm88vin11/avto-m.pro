<?php
$qs = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 160));
require_once APP_DIR.'/commerce/core.php';
$lookupError='';$lookupBrand='';$lookupStatus='';
$lookupPost=($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['task']??'')==='lookup';
$lookupPoll=($_SERVER['HTTP_X_SUPPLIER_STATUS']??'')==='1';
$lookupSources=preview_mode()?[]:cm_lookup_sources();
if(isset($_GET['brand'])&&is_string($_GET['brand'])){
    try{
        [$lookupSku,$lookupBrand]=cm_lookup_pair($qs,$_GET['brand']);
        $lookupStatus=cm_lookup_status($lookupSources,$lookupSku,$lookupBrand);
    }catch(DomainException $e){
        $lookupBrand='';
        if(trim($_GET['brand'])!=='')$lookupError=$e->getMessage();
    }
}
if($lookupPoll)json_out(['pending'=>$lookupStatus==='pending']);
if($lookupSources||$lookupPost){
    try{
        cm_require(!preview_mode()&&session_status()===PHP_SESSION_NONE,'Проверка у поставщиков недоступна в предпросмотре.');
        cm_session();
        header('Cache-Control: private, no-store');
        require_once APP_DIR.'/commerce/forms.php';
        if($lookupPost){
            cm_require(csrf_ok(),'Страница устарела. Обновите её и попробуйте ещё раз.');
            [$lookupSku,$lookupBrand]=cm_lookup_pair($_POST['sku']??'',$_POST['brand']??'');
            cm_lookup_request($lookupSku,$lookupBrand);
            redirect('/search?'.http_build_query(['q'=>$lookupSku,'brand'=>$lookupBrand]).'#supplier-search',303);
        }
    }catch(Throwable $e){
        if($lookupPost)$lookupError=cm_safe($e);
        if(session_name()!=='avtom_customer'||session_status()!==PHP_SESSION_ACTIVE)$lookupSources=[];
    }
}
$all = products_all();
[$ids, $used, $kind] = $qs !== '' ? search_resolve($qs) : [[], '', 'exact'];
$items = array_values(array_filter(array_map(fn($id)=>$all[$id] ?? null,$ids)));
$n = count($items);
$pageSize = 20;
$page = max(1, min((int)ceil($n / $pageSize), (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$catalogPage = fn(int $number) => '/search?' . http_build_query(['q' => $qs] + ($number > 1 ? ['page' => $number] : []));
if ($qs !== '' && $page === 1) search_log($qs, $n);
$offers=$page===1&&$lookupError==='' ? cm_public_offers($qs,$lookupBrand) : [];
if($offers||$lookupSources||$lookupError)meta('commerce',true);
meta('title', ($qs !== '' ? 'Поиск: ' . $qs : 'Поиск') . ' | AVTO-M');
meta('robots', 'noindex, follow');
meta('canonical', '/search');
?>
<div class="wrap">
  <?= breadcrumbs([['Поиск', null]]) ?>
  <div class="page-head">
    <h1><?= $qs !== '' ? 'Поиск: «' . h($qs) . '»' : 'Поиск' ?></h1>
    <?php if ($qs !== ''): ?><p class="lead"><?= $n ? 'Нашли ' . $n . ' ' . plural($n, 'товар', 'товара', 'товаров') : ($offers?'Есть предложения под заказ':($lookupStatus==='pending'?'Проверяем наличие у поставщиков':'Ничего не нашли')) ?><?php if ($n && $kind === 'fixed'): ?> по запросу «<?= h(mb_strtolower($used)) ?>»<?php elseif ($n && $kind === 'fuzzy'): ?> — похожие на ваш запрос<?php endif; ?></p><?php endif; ?>
  </div>
  <form class="search-big panel" action="/search" method="get" role="search">
    <label class="sr" for="q2">Что ищем</label>
    <input id="q2" name="q" type="search" value="<?= h($qs) ?>" placeholder="Деталь, артикул">
    <button class="btn btn-primary btn-lg" type="submit"><?= icon('search') ?>Найти</button>
  </form>
  <?php if($lookupError): ?><p class="cm cm-warning" role="alert"><?= h($lookupError) ?></p><?php endif ?>
  <?php if($lookupSources&&$page===1): ?>
    <section class="cm cm-sheet" id="supplier-search">
      <h2>Проверить наличие у поставщиков</h2>
      <?php if($lookupStatus==='pending'): ?>
        <div class="cm-row"><p role="status">Проверяем <?= h($lookupBrand.' · '.$qs) ?>. Ответ может занять несколько минут.</p>
          <a class="cm-button" data-lookup-refresh href="/search?<?= h(http_build_query(['q'=>$qs,'brand'=>$lookupBrand])) ?>#supplier-search">Обновить результат</a></div>
      <?php else: ?>
        <?php if($lookupStatus==='unavailable'): ?><p>Часть поставщиков не подтвердила наличие. Проверьте позже или спросите менеджера.</p>
        <?php elseif($lookupStatus==='finished'&&!$offers): ?><p>Пока нет подтверждённых предложений по этому артикулу и бренду.</p><?php endif ?>
        <?php $article=$lookupPost&&is_string($_POST['sku']??null)?$_POST['sku']:$qs;
        $manufacturer=$lookupPost&&is_string($_POST['brand']??null)?$_POST['brand']:$lookupBrand; ?>
        <?= cm_form('lookup',[],'cm-grid','/search?q='.rawurlencode($qs).'#supplier-search') ?>
        <?= cm_field('sku','Артикул детали',mb_substr($article,0,64),'text',true,'minlength="2" maxlength="64"') ?>
        <?= cm_field('brand','Бренд',mb_substr($manufacturer,0,64),'text',true,'maxlength="64"') ?>
        <?= cm_end('Проверить у поставщиков') ?>
      <?php endif ?>
    </section>
  <?php endif ?>
  <?php if($offers): ?><section class="cm cm-sheet"><h2>Под заказ у поставщиков</h2>
    <?php foreach($offers as $offer): ?><div class="cm-row"><div><strong><?= h($offer['brand'].' · '.$offer['sku']) ?></strong><div><?= h($offer['title']) ?></div></div>
    <span><?= (int)$offer['qty'] ?> шт. · <?= $offer['eta']? $offer['eta'].' '.plural($offer['eta'],'день','дня','дней'):'Сегодня' ?>
    <?php if($offer['dispatch']): ?><small><?= h($offer['window']) ?></small><?php endif ?></span>
    <b><?= cm_rub($offer['retail']) ?></b><?php if(shop_checkout_open()): ?><a href="/account/request?offer=<?= $offer['id'] ?>">Запросить поставку</a><?php endif ?></div>
    <?php endforeach ?></section><?php endif ?>
  <?php if ($items): ?>
    <?php partial('catalog_cards', compact('items', 'n', 'pageSize', 'page', 'offset', 'catalogPage') + [
      'f' => ['view' => 'grid'], 'cardsOnly' => false, 'navLabel' => 'Страницы результатов поиска',
    ]); ?>
  <?php elseif(!$offers&&$lookupStatus!=='pending'): ?>
    <div class="empty panel">
      <?= empty_art('search', 'search') ?>
      <h2><?= $qs !== '' ? 'По запросу ничего нет' : 'Введите название, артикул или номер' ?></h2>
      <p>Попробуйте модель машины, артикул или номер детали.</p>
      <div class="empty-btns">
        <a class="btn btn-soft" href="/podbor"><?= icon('car') ?>Подбор по автомобилю</a>
        <button class="btn btn-primary" type="button" data-lead="pick" data-title="Помощь с подбором"><?= icon('chat') ?>Спросить менеджера</button>
      </div>
    </div>
  <?php endif; ?>
</div>
