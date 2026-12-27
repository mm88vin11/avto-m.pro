-- Keep the original price, quantity and creation date. Never infer a sale from "done".
ALTER TABLE cm_request ADD COLUMN revision INTEGER NOT NULL DEFAULT 1;
ALTER TABLE cm_request ADD COLUMN updated INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_request ADD COLUMN nonce TEXT;
ALTER TABLE cm_request ADD COLUMN sku TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_request ADD COLUMN brand TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_request ADD COLUMN title TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_request ADD COLUMN days INTEGER;
ALTER TABLE cm_request ADD COLUMN product INTEGER REFERENCES products ON DELETE SET NULL;
ALTER TABLE cm_request ADD COLUMN agreed INTEGER;
ALTER TABLE cm_request ADD COLUMN expected INTEGER;
ALTER TABLE cm_request ADD COLUMN expires INTEGER;
ALTER TABLE cm_request ADD COLUMN stock_revision INTEGER;
ALTER TABLE cm_request ADD COLUMN usual INTEGER;
ALTER TABLE cm_request ADD COLUMN item_stamp TEXT;
ALTER TABLE cm_request ADD COLUMN sale INTEGER REFERENCES cm_order;
CREATE UNIQUE INDEX cm_request_once ON cm_request(customer,nonce) WHERE nonce IS NOT NULL;
CREATE UNIQUE INDEX cm_request_sale ON cm_request(sale) WHERE sale IS NOT NULL;
CREATE INDEX cm_request_customer ON cm_request(customer,id);
CREATE INDEX cm_request_queue ON cm_request(state,updated);
CREATE INDEX cm_request_offer ON cm_request(offer,customer,state);
UPDATE cm_request SET updated=created,
 sku=COALESCE((SELECT sku FROM cm_offer WHERE id=cm_request.offer),''),
 brand=COALESCE((SELECT brand FROM cm_offer WHERE id=cm_request.offer),''),
 title=COALESCE((SELECT title FROM cm_offer WHERE id=cm_request.offer),'');
CREATE TABLE cm_request_history (
 request INTEGER NOT NULL REFERENCES cm_request, revision INTEGER NOT NULL,
 state TEXT NOT NULL, actor TEXT NOT NULL, message TEXT NOT NULL, created INTEGER NOT NULL,
 agreed INTEGER, expected INTEGER, expires INTEGER, internal INTEGER NOT NULL DEFAULT 0,
 PRIMARY KEY(request,revision)
);
INSERT INTO cm_request_history(request,revision,state,actor,message,created)
 SELECT id,1,state,'Система','',created FROM cm_request;
