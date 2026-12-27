<?php
if(!defined('AVTOM'))exit;

// A read-only view over the original records. There is no second mutable task status.
const CM_SETTLEMENT_KINDS=['payment'=>'Платежи','refund'=>'Выплаты','claim'=>'Заявки на возврат',
    'receipt'=>'Чеки','shipping'=>'Доставка','reverse'=>'Обратная доставка Ozon'];
const CM_SETTLEMENT_STATES=['check'=>'Нужна проверка','wait'=>'Ожидаем','optional'=>'По договору'];
function cm_settlement_tasks(array $input,?int $now=null):array {
    cm_require(is_owner(),'Сверка заказов доступна владельцу.');
    $now??=time();
    $kind=cm_text($input['kind']??'',20,true);
    $state=cm_text($input['state']??'',20,true);
    cm_require(($kind===''||isset(CM_SETTLEMENT_KINDS[$kind]))&&($state===''||isset(CM_SETTLEMENT_STATES[$state])),
        'Выберите раздел и статус из списка.');
    $sale=cm_int(($input['sale']??'')===''?0:$input['sale'],0,2147483647);
    $ref=cm_text($input['ref']??'',180,true);
    $page=cm_int($input['page']??1,1,100000);
    $age=cm_int(($input['age']??'')===''?0:$input['age'],0,3650);
    $filter=compact('kind','state','sale','ref','age');
    $where="market='site'";$args=[];
    if($sale){$where.=' AND id=?';$args[]=$sale;}
    if($ref!==''){
        $where.=" AND id IN (
            SELECT sale FROM cm_payment WHERE external=?
            UNION SELECT sale FROM cm_payback WHERE external=?
            UNION SELECT sale FROM cm_refund WHERE ref=?
            UNION SELECT sale FROM cm_shipment WHERE remote=? OR tracking=?
            UNION SELECT sale FROM cm_ozon_return WHERE waybill=?
            UNION SELECT id FROM cm_order WHERE tracking=?
        )";
        array_push($args,...array_fill(0,7,$ref));
    }
    $scope='SELECT id,method,state,payment,delivery,tracking,total,updated,created FROM cm_order WHERE '.$where;
    $found=$sale||$ref?q_all("SELECT id,state,payment FROM ($scope) ORDER BY id DESC LIMIT 11",$args):[];
    // Derive dates of payment and handover from order history, never the most recent edit.
    // A final receipt is only a reminder if the owner has not reviewed it yet.
    $sql=<<<SQL
    WITH orders AS ($scope),
    paid AS (
        SELECT o.id,o.method,o.state,o.total,
            COALESCE((SELECT h.created FROM cm_history h WHERE h.sale=o.id AND h.payment='paid' ORDER BY h.id LIMIT 1),o.updated) paid_at,
            (SELECT p.receipt_registration FROM cm_payment p WHERE p.sale=o.id AND p.state='paid' ORDER BY p.id DESC LIMIT 1) bank
        FROM orders o WHERE payment IN ('paid','refund_due','refunded') AND total>0
    ),
    docs(sale,stage,refund,amount,stamp,bank) AS (
        SELECT id,'income',NULL,total,paid_at,bank FROM paid
        UNION ALL SELECT id,'final',NULL,total,
            COALESCE((SELECT h.created FROM cm_history h WHERE h.sale=p.id AND h.state='done' ORDER BY h.id LIMIT 1),p.paid_at),NULL
            FROM paid p WHERE state='done' AND method<>'offline'
        UNION ALL SELECT r.sale,'refund',r.id,r.amount,r.created,
            (SELECT b.receipt_registration FROM cm_payback b WHERE b.sale=r.sale AND b.claim IS r.claim AND b.state='succeeded' ORDER BY b.id DESC LIMIT 1)
            FROM cm_refund r JOIN paid p ON p.id=r.sale WHERE r.amount>0
    ),
    active AS (SELECT id,sale,claim,created,amount,state FROM cm_payback WHERE state IN ('opening','pending')),
    tasks(sale,kind,reason,entity,stamp,amount,detail,jobkey) AS (
        SELECT p.sale,'payment',CASE WHEN p.state='opening' THEN 'opening' ELSE 'invoice' END,
            p.id,p.created,p.amount,p.gateway,'payment:'||p.id
            FROM cm_payment p JOIN orders o ON o.id=p.sale WHERE p.state IN ('opening','pending')
        UNION ALL SELECT a.sale,'refund','bank',a.claim,a.created,a.amount,a.state,'refund_status:'||a.id
            FROM active a JOIN orders o ON o.id=a.sale
        UNION ALL SELECT o.id,'refund','cancel',NULL,o.updated,o.total,NULL,NULL
            FROM orders o LEFT JOIN active a ON a.sale=o.id WHERE o.payment='refund_due' AND a.id IS NULL
        UNION ALL SELECT r.sale,
            CASE WHEN r.state='received' AND r.restock IS NOT NULL THEN 'refund' ELSE 'claim' END,
            CASE WHEN r.state='new' THEN 'new' WHEN r.state='approved' THEN 'goods'
                WHEN r.restock IS NULL THEN 'inspect' WHEN a.id IS NOT NULL THEN 'busy'
                WHEN r.amount=0 THEN 'act' ELSE 'payout' END,
            r.id,r.updated,r.amount,NULL,NULL
            FROM cm_return r JOIN orders o ON o.id=r.sale LEFT JOIN active a ON a.sale=o.id
            WHERE r.state IN ('new','approved','received') AND a.claim IS NOT r.id
        UNION ALL SELECT d.sale,'receipt',
            CASE WHEN v.id IS NOT NULL AND v.expected<>d.amount THEN 'mismatch'
                 WHEN v.id IS NOT NULL THEN v.state WHEN d.stage='final' THEN 'contract'
                 WHEN d.bank='canceled' THEN 'unregistered' ELSE 'document' END,
            d.refund,d.stamp,d.amount,d.stage,NULL
            FROM docs d LEFT JOIN cm_receipt_review v ON v.id=(
                SELECT id FROM cm_receipt_review WHERE sale=d.sale AND stage=d.stage AND refund IS d.refund ORDER BY id DESC LIMIT 1)
            WHERE v.id IS NULL OR v.state<>'checked' OR v.expected<>d.amount
        UNION ALL SELECT o.id,'shipping',
            CASE WHEN o.tracking IS NOT NULL AND o.tracking<>'' THEN 'legacy'
                 WHEN j.state IN ('pending','running','retry') THEN 'booking'
                 WHEN p.sale IS NULL THEN 'pack'
                 WHEN q.created<$now-900 THEN 'expired' ELSE 'prepare' END,
            NULL,o.updated,NULL,NULL,'delivery:'||o.id
            FROM orders o LEFT JOIN cm_shipment s ON s.sale=o.id LEFT JOIN cm_parcel p ON p.sale=o.id
            LEFT JOIN cm_shipping_quote q ON q.sale=o.id LEFT JOIN cm_job j ON j.uniq='delivery:'||o.id
            WHERE o.delivery<>'pickup' AND s.sale IS NULL AND o.payment='paid' AND o.state IN ('packed','shipped')
        UNION ALL SELECT s.sale,'shipping',
            CASE WHEN s.remote IS NULL THEN 'unknown'
                 WHEN s.status IN ('INVALID','REMOVED','CANCELED','canceled','cancelled','cancelled_by_taxi','cancelled_with_payment',
                    'cancelled_with_items_on_hands','failed','forming_failed','not_accepted_to_delivery','estimating_failed','performer_not_found') THEN 'stopped'
                 WHEN s.status IN ('returning','return_arrived','ready_for_return_confirmation','returned','returned_finish') THEN 'returning'
                 WHEN s.status IN ('DELIVERED','delivered','delivered_finish') AND o.state NOT IN ('done','cancelled') THEN 'handover'
                 WHEN s.history_errors>0 THEN 'partial'
                 WHEN s.next_check<$now-600 OR j.state='review' THEN 'status'
                 WHEN s.driver='yandex-express' AND s.status='ready_for_approval' THEN 'courier'
                 WHEN s.driver='ozon-delivery' AND s.status IN ('created','forming') THEN 'manifest'
                 WHEN s.driver='cdek-v2' AND s.print_requested>0 AND s.print_uuid IS NULL THEN 'label'
                 WHEN s.tracking IS NULL THEN 'register' ELSE 'transit' END,
            NULL,COALESCE(s.checked,s.created),NULL,s.title,
            CASE WHEN s.remote IS NULL THEN 'delivery:' ELSE 'shipping_status:' END||o.id
            FROM cm_shipment s JOIN orders o ON o.id=s.sale LEFT JOIN cm_job j ON j.uniq='shipping_status:'||o.id
            WHERE s.remote IS NULL OR s.history_errors>0 OR j.state='review' OR o.state NOT IN ('done','cancelled')
        UNION ALL SELECT b.sale,'reverse',
            CASE WHEN b.status='received' THEN 'returned' WHEN b.status='moving' THEN 'moving' ELSE 'inbound' END,
            b.id,b.checked,NULL,b.status,NULL
            FROM cm_ozon_return b JOIN orders o ON o.id=b.sale
            WHERE b.status NOT IN ('written_off','utilized') AND (b.status<>'received' OR
                (o.state<>'cancelled' AND NOT EXISTS (SELECT 1 FROM cm_return r WHERE r.sale=o.id AND r.inspected>=b.created/1000000)))
    ),
    inbox AS (
        SELECT t.*,j.id job,j.state jobstate,j.next,
            CASE WHEN j.state IN ('review','retry') AND j.next>$now AND j.error IN (?,?) THEN 'wait'
                 WHEN j.state='review' OR (j.state='running' AND j.updated<$now-900)
                    OR (j.state IN ('pending','retry') AND j.next<$now-600) THEN 'check'
                 WHEN reason='contract' THEN 'optional'
                 WHEN reason IN ('moving','goods') AND stamp>$now-604800 THEN 'wait'
                 WHEN reason IN ('invoice','bank','register') AND stamp>$now-3600 THEN 'wait'
                 WHEN reason IN ('opening','unknown') AND stamp>$now-90 AND j.state IN ('pending','running') THEN 'wait'
                 WHEN reason IN ('transit','booking','busy') THEN 'wait'
                 ELSE 'check' END AS bucket
            FROM tasks t LEFT JOIN cm_job j ON j.uniq=t.jobkey
    )
    SQL;
    $args[]=(new CmServiceWait(60,429))->getMessage();$args[]=(new CmServiceWait(60,503))->getMessage();
    $clauses=['stamp<=CAST(? AS INTEGER)'];$args[]=$now-$age*86400;
    if($kind!==''){$clauses[]='kind=?';$args[]=$kind;}
    $from=' FROM inbox WHERE '.implode(' AND ',$clauses);
    $counts=array_column(q_all($sql.' SELECT bucket,count(*) n'.$from.' GROUP BY bucket',$args),'n','bucket');
    if($state!==''){$from.=' AND bucket=?';$args[]=$state;}
    $total=$state===''?array_sum($counts):($counts[$state]??0);
    $pages=max(1,(int)ceil($total/25));$page=min($pages,$page);
    $rows=$total?q_all($sql.' SELECT *'.$from." ORDER BY CASE bucket WHEN 'check' THEN 0 WHEN 'wait' THEN 1 ELSE 2 END,
        stamp,sale,kind,reason,entity LIMIT 25 OFFSET ".(($page-1)*25),$args):[];
    foreach($rows as &$row)$row+=cm_settlement_advice($row,$now);
    unset($row);
    return compact('filter','rows','page','pages','counts','total','found');
}
function cm_settlement_advice(array $task,int $now):array {
    ['sale'=>$sale,'reason'=>$reason,'kind'=>$kind,'entity'=>$entity,'detail'=>$detail]=$task;
    $link=cm_page('orders').'?id='.$sale;
    $button='Открыть заказ';
    if($kind==='receipt'){
        $target=$detail==='refund'?'refund-'.$entity:$detail;
        $link.='&receipt='.$target.'#receipts';
        $button='Сверить чек';
    }elseif($kind==='claim'||($entity&&$kind==='refund')){
        $link=cm_page('returns').'?sale='.$sale.'#claim-'.$entity;
        $button='К заявке №'.$entity;
    }elseif($kind==='shipping'){
        $link.='#shipping';$button='К посылке';
    }elseif($kind==='reverse'){
        $link.='#ozon-return';$button='К накладной Ozon';
    }elseif($kind==='payment'){
        $link.='#invoice';$button='К счёту №'.$entity;
    }elseif($kind==='refund')$link.='#payback';
    [$title,$hint]=match($reason){
        'opening'=>['Нет ответа об открытии счёта','Проверьте платёж у оператора по времени и сумме. Не выставляйте новый счёт.'],
        'invoice'=>['Ждём подтверждения платежа','Проверьте статус существующего счёта. До ответа банка сохраняйте резерв.'],
        'bank'=>['Банк проверяет возврат','Запрашивайте только статус. Повторная выплата заблокирована до ответа банка.'],
        'cancel'=>['Возврат при отмене','Сверьте сумму и выплаты в банке. Если уже вернули деньги, укажите документ.'],
        'new'=>['Новая заявка','Проверьте позицию, количество и причину. Сообщите покупателю решение.'],
        'goods'=>['Ожидаем товар','Уточните срок и способ передачи. Отметьте приём после получения товара.'],
        'inspect'=>['Товар принят без осмотра','Проверьте комплектность и состояние товара. Запишите результат осмотра.'],
        'busy'=>['Есть другая выплата по заказу','Дождитесь результата предыдущего возврата. Не выдавайте деньги вручную.'],
        'act'=>['Расчёт без выплаты','Сверьте восстановленные бонусы. Для закрытия укажите номер акта.'],
        'payout'=>['Осмотр завершён','Сверьте сумму и ранее выданные деньги. Внесите документ или подтвердите возврат.'],
        'mismatch'=>['Чек расходится с заказом','Проверьте сумму, состав и НДС у оператора. Сохраните результат новой сверки.'],
        'missing'=>['Чек не найден','Уточните состояние регистрации у оператора. Не оформляйте второй чек без сверки.'],
        'contract'=>['Окончательный расчёт','Если договор предусматривает зачёт предоплаты, сверьте итоговый чек после выдачи.'],
        'unregistered'=>['Регистрация чека отменена','Уточните результат в ЮKassa и у оператора кассы. При необходимости исправьте чек у оператора.'],
        'document'=>[$detail==='refund'?'Чек возврата':'Чек оплаты','Сверьте документ кассы и сохраните отметку в заказе.'],
        'pack'=>['Заказ собран','Измерьте упакованную посылку и сохраните получателя.'],
        'prepare'=>['Посылка готова к проверке','Сверьте получателя, размеры и стоимость доставки до отправки заявки.'],
        'expired'=>['Расчёт доставки устарел','Повторите расчёт и проверьте стоимость перед подтверждением.'],
        'legacy'=>['Есть номер без истории','Сверьте существующую накладную у перевозчика. Повторно отправлять заявку не нужно.'],
        'booking'=>['Заявка на доставку в очереди','Проверьте результат фоновой обработки перед передачей посылки.'],
        'unknown'=>['Нет подтверждения заявки','Найдите заявку у перевозчика и сверьте её с заказом. Повторная отправка заблокирована.'],
        'stopped'=>['Проблема с доставкой','Уточните причину у перевозчика и местонахождение товара до передачи или отмены заказа.'],
        'returning'=>['Курьер возвращает товар','Сверьте возврат с курьером и проверьте состояние товара.'],
        'handover'=>['Перевозчик сообщил о вручении','Проверьте фактическое получение. При подтверждении завершите заказ.'],
        'partial'=>['История Ozon неполная','Обновите статус существующей посылки. Последний подтверждённый статус сохранён.'],
        'status'=>['Проверка доставки задерживается','Сверьте подключение и статус по существующей накладной.'],
        'courier'=>['Нужен ответ в Яндекс Доставке','Проверьте цену и подтвердите вызов курьера в кабинете перевозчика.'],
        'manifest'=>['Проверьте отгрузку в Ozon','Подтвердите отгрузку в Ozon и обновите статус для печати этикетки.'],
        'label'=>['Нет ответа о печати СДЭК','Проверьте готовность этикетки в кабинете СДЭК. Не создавайте вторую заявку.'],
        'register'=>['Ожидаем номер накладной','Дождитесь регистрации и обновите статус существующей заявки.'],
        'transit'=>['Отправление зарегистрировано','Сверьте этап перевозки в посылке. Новый запрос на отправку не требуется.'],
        'returned'=>['Ozon сообщил о возврате без осмотра','Сверьте накладную и товар с заявками. Накладная сама по себе не подтверждает приёмку или выплату.'],
        'moving'=>['Возврат в пути','Обновите сведения по существующей накладной Ozon.'],
        'inbound'=>['Обратная доставка Ozon','Уточните место и срок получения возвращённого товара в Ozon.'],
    };
    $status=match($kind){
        'payment'=>cm_method_name($detail),
        'reverse'=>CM_OZON_INBOUND[$detail]??'',
        'shipping'=>$detail??'',
        'receipt'=>['income'=>'Оплата','refund'=>'Возврат','final'=>'Зачёт предоплаты'][$detail],
        default=>''
    };
    $elapsed=max(0,$now-$task['stamp']);
    $age=$elapsed>=86400?intdiv($elapsed,86400).' д.':($elapsed>=3600?intdiv($elapsed,3600).' ч.':intdiv($elapsed,60).' мин.');
    return compact('title','hint','link','button','age','status');
}
