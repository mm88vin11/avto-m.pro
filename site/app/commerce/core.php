<?php
if (!defined('AVTOM')) exit;

require_once APP_DIR.'/lib/marketplace.php';
require_once __DIR__.'/catalog.php';
require_once __DIR__.'/orders.php';
require_once __DIR__.'/packages.php';
require_once __DIR__.'/procurement.php';
require_once __DIR__.'/gateway.php';
require_once __DIR__.'/queue.php';
require_once __DIR__.'/billing.php';
require_once __DIR__.'/marketing.php';
require_once __DIR__.'/planner.php';
require_once __DIR__.'/channels.php';
require_once __DIR__.'/worker.php';
require_once __DIR__.'/customer.php';
require_once __DIR__.'/client_history.php';
require_once __DIR__.'/garage.php';
require_once __DIR__.'/connections.php';
require_once __DIR__.'/warehouse.php';
require_once __DIR__.'/fulfill.php';
require_once __DIR__.'/finance.php';
require_once __DIR__.'/cashflow.php';
require_once __DIR__.'/media.php';
require_once __DIR__.'/media_sets.php';
require_once __DIR__.'/insights.php';
require_once __DIR__.'/charge_watch.php';
require_once __DIR__.'/shipping.php';
require_once __DIR__.'/ozon_delivery.php';
require_once __DIR__.'/fbo.php';
require_once __DIR__.'/inbox.php';
require_once __DIR__.'/inventory.php';
require_once __DIR__.'/stock_guard.php';
require_once __DIR__.'/operations.php';
require_once __DIR__.'/listing.php';
require_once __DIR__.'/placements.php';
require_once __DIR__.'/supplier_rest.php';
require_once __DIR__.'/supplier_review.php';
require_once __DIR__.'/delivery_points.php';
require_once __DIR__.'/performance.php';
require_once __DIR__.'/phone.php';
require_once __DIR__.'/refund_api.php';
require_once __DIR__.'/receipt_review.php';
require_once __DIR__.'/yoo_receipts.php';
require_once __DIR__.'/supplier_requests.php';

const CM_MARKETS=['site'=>'Сайт','wb'=>'Wildberries','ozon'=>'Ozon','ym'=>'Яндекс Маркет','avito'=>'Авито'];
const CM_STATE=['new'=>'Новый','packing'=>'Сборка','packed'=>'Собран','ready'=>'Готов к выдаче','shipped'=>'Передан в доставку','done'=>'Получен','cancelled'=>'Отменён'];
const CM_PAY=['pending'=>'Ожидает оплаты','paid'=>'Оплачен','external'=>'Расчёты площадки','refund_due'=>'Нужен возврат','refunded'=>'Возвращено','void'=>'Отменено'];
const CM_RET=['new'=>'На рассмотрении','approved'=>'Ожидаем товар','rejected'=>'Отклонена','received'=>'Товар принят','closed'=>'Возврат завершён'];
const CM_JOB=['pending'=>'В очереди','running'=>'В работе','done'=>'Выполнено','review'=>'Нужна проверка','retry'=>'Повторим','skipped'=>'Пропущено'];
const CM_KIND=['delivery_points'=>'Обновление ПВЗ','phone_code'=>'Код для телефона','phone_notice'=>'SMS о заказе','refund_status'=>'Сверка возврата','accruals'=>'Сверка начислений','ozon_import'=>'Проверка импорта Ozon','shipping_status'=>'Статус доставки','wb_media'=>'Фотографии WB','stock'=>'Остаток','reply'=>'Ответ','email'=>'Письмо','publish'=>'Карточка','delivery'=>'Доставка','order'=>'Заказ','supplier'=>'Поставщик','lookup'=>'Поиск у поставщика','payment'=>'Платёж'];
function cm_cfg(string $key,$default=null) {return cm_effective_config()[$key]??$default;}
function cm_require($ok,string $message):void {if(!$ok) throw new DomainException($message);}
function cm_json($a):string {return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
function cm_id():string {return bin2hex(random_bytes(16));}
function cm_text($s,int $max=180,bool $allowEmpty=false):string {
    cm_require(is_scalar($s),'Проверьте значение поля.');
    $v=trim((string)$s);
    cm_require(($v!==''||$allowEmpty)&&mb_strlen($v)<=$max&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$v),"Проверьте поле. Допустимо до $max знаков.");
    return $v;
}
function cm_int($n,int $min=0,int $max=1000000):int {
    cm_require(is_scalar($n)&&preg_match('/^-?\d{1,12}$/D',(string)$n)&&(int)$n>=$min&&(int)$n<=$max,"Укажите целое число от $min до $max.");
    return (int)$n;
}
function cm_cents($s,int $max=1000000000):int {
    cm_require(is_int($s)||is_string($s)||is_float($s),'Введите число без дополнительных символов.');
    $s=str_replace(',','.',trim((string)$s));
    cm_require(preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D',$s),'Введите неотрицательное число, до двух знаков после запятой.');
    [$rub,$kopeck]=array_pad(explode('.',$s),2,'');
    return cm_int((int)$rub*100+(int)str_pad($kopeck,2,'0'),0,$max);
}
function cm_decimal(int $x):string {return number_format($x/100,2,'.','');}
function cm_rub(?int $x):string {return $x===null?'—':number_format($x/100,$x%100?2:0,',',' ')." ₽";}
function cm_tx(callable $fn) {
    $db=db();
    if($db->inTransaction()) return $fn();
    $db->beginTransaction();
    try {
        // Acquire the SQLite writer lock before checking inventory, coupons or idempotency.
        $db->exec('UPDATE cm_event SET id=id WHERE 0');
        $value=$fn();
        $db->commit();
        return $value;
    } catch(Throwable $e) { if($db->inTransaction()) $db->rollBack(); throw $e; }
}
function cm_log(string $event,string $target,string $actor='Система'):void {
    q_ins('cm_event',compact('actor','event','target')+['created'=>time()]);
}
function cm_queue(string $kind,string $uniq,array $payload,int $delay=0):void {
    if($kind==='stock'&&isset($payload['link']))$delay=max($delay,cm_stock_job_wait($payload['link']));
    q("INSERT INTO cm_job(kind,uniq,payload,state,next,created,updated) VALUES(?,?,?,'pending',?,?,?) ON CONFLICT(uniq) DO NOTHING",
        [$kind,$uniq,cm_json($payload),time()+$delay,time(),time()]);
}
function cm_safe(Throwable $e):string {
    if($e instanceof DomainException) return $e->getMessage();
    $id=substr(cm_id(),0,10);
    error_log("commerce $id ".get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
    return "Не удалось завершить действие. Передайте специалисту код $id.";
}
function cm_page(string $name):string {return '/admin/commerce/'.$name;}
function cm_item($id):array {
    $p=q_one('SELECT p.*,b.name brand FROM products p LEFT JOIN brands b ON b.id=p.brand_id WHERE p.id=?',[$id]);
    cm_require($p,'Товар не найден. Проверьте артикул.');
    return $p;
}
function cm_product(string $sku):int {
    $id=q_val('SELECT id FROM products WHERE sku=?',[trim($sku)]);
    cm_require($id,'Такого артикула нет в каталоге. Скопируйте его из карточки.');
    return (int)$id;
}
function cm_scope(string $market,int $shop):void {
    cm_require(isset(CM_MARKETS[$market])&&$market!=='site'&&isset(shop_list($market==='avito'?'avito':'mp')[$shop]),'Проверьте магазин и площадку.');
}
function cm_feed(string $market,int $shop):array {
    cm_scope($market,$shop);
    $f=cm_cfg('channels',[])["$market.$shop"]??null;
    cm_require(is_array($f),'Канал не подключён. Проверьте настройки магазина.');
    return $f;
}
