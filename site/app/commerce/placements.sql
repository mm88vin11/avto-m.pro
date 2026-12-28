-- One approval covers exactly one product submission for the resolved seller.
CREATE TABLE cm_placement (
 id INTEGER PRIMARY KEY, product INTEGER NOT NULL REFERENCES products ON DELETE CASCADE,
 market TEXT NOT NULL, shop INTEGER NOT NULL, sku TEXT NOT NULL, digest TEXT NOT NULL, scope TEXT NOT NULL,
 ticket TEXT NOT NULL UNIQUE, job INTEGER NOT NULL UNIQUE REFERENCES cm_job,
 stage TEXT NOT NULL CHECK(stage IN ('queued','sending','sent','cancelled','verified')),
 photo_state TEXT NOT NULL DEFAULT '' CHECK(photo_state IN ('','sending','done','verified')),
 revision INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL, updated INTEGER NOT NULL, actor TEXT NOT NULL
);
CREATE UNIQUE INDEX cm_placement_active ON cm_placement(product,market,shop) WHERE stage IN ('queued','sending') AND scope<>'';
CREATE INDEX cm_placement_history ON cm_placement(market,shop,product,id);
CREATE INDEX cm_placement_stage ON cm_placement(stage,updated);
CREATE TABLE cm_placement_event(
 placement INTEGER NOT NULL REFERENCES cm_placement ON DELETE CASCADE, revision INTEGER NOT NULL,
 event TEXT NOT NULL, actor TEXT NOT NULL, note TEXT NOT NULL, created INTEGER NOT NULL,
 PRIMARY KEY(placement,revision)
);
-- Legacy jobs were never bound to a credential. Keep their history and require seller verification.
INSERT INTO cm_placement(product,market,shop,sku,digest,scope,ticket,job,stage,created,updated,actor)
SELECT p.product,p.market,p.shop,i.sku,p.digest,'','legacy-'||j.id,j.id,'sending',p.created,p.updated,p.actor
FROM cm_publication p JOIN products i ON i.id=p.product
JOIN cm_job j ON j.uniq='publish:'||p.market||':'||p.shop||':'||p.digest
WHERE j.state IN ('pending','running','retry','review')
;
UPDATE cm_job SET state='review',error='Изменилась проверка магазина. Сверьте старую отправку в истории карточек.'
WHERE kind IN ('publish','wb_media','ozon_import') AND state IN ('pending','running','retry','review');
UPDATE cm_publication SET state='review',detail='Сверьте карточку в кабинете перед новым размещением.'
WHERE state IN ('queued','processing') OR EXISTS(
 SELECT 1 FROM cm_job j WHERE j.state='review' AND j.uniq IN ('media:'||cm_publication.shop||':'||cm_publication.digest,
 'ozon_import:'||cm_publication.shop||':'||cm_publication.digest));
