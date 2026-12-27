-- Separate from cm_order and cm_line: marketplace fulfilment never reserves store stock.
CREATE TABLE cm_fbo (
 id INTEGER PRIMARY KEY, market TEXT NOT NULL, shop INTEGER NOT NULL, remote TEXT NOT NULL,
 parent_no TEXT NOT NULL, warehouse TEXT NOT NULL, created INTEGER NOT NULL, state TEXT NOT NULL,
 status TEXT NOT NULL, qty INTEGER NOT NULL, total INTEGER CHECK(total>=0), issue TEXT NOT NULL,
 source TEXT, deal TEXT, revision INTEGER NOT NULL, checked INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL,
 UNIQUE(market,shop,remote)
);
CREATE INDEX cm_fbo_period ON cm_fbo(created,id);
CREATE INDEX cm_fbo_channel ON cm_fbo(market,shop,created);
CREATE TABLE cm_fbo_line (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_fbo ON DELETE CASCADE,
 remote TEXT NOT NULL, catalog_id TEXT NOT NULL, article TEXT NOT NULL, title TEXT NOT NULL,
 qty INTEGER NOT NULL CHECK(qty>0), amount INTEGER CHECK(amount>=0)
);
CREATE INDEX cm_fbo_positions ON cm_fbo_line(sale);
-- Re-evaluate links when the catalogue changes. WB nmId is NOT a seller warehouse chrtId.
CREATE VIEW cm_fbo_items AS
 SELECT l.*,p.id product,p.sku
 FROM cm_fbo_line l JOIN cm_fbo o ON o.id=l.sale
 LEFT JOIN cm_link b ON o.market<>'wb' AND b.shop=o.shop AND b.market=o.market AND b.remote=l.remote
 LEFT JOIN mp_product_ids i ON i.shop_id=o.shop AND i.retired=0
     AND i.market=CASE o.market WHEN 'ym' THEN 'ymarket' ELSE o.market END
     AND i.external_id=CASE o.market WHEN 'ozon' THEN (
         SELECT min(x.external_id) FROM mp_product_ids x
         WHERE x.shop_id=o.shop AND x.market='ozon' AND x.retired=0 AND x.product_id IS NOT NULL
             AND x.offer_code=l.remote COLLATE NOCASE AND x.offer_code=l.remote
         HAVING count(*)=1
     ) ELSE l.catalog_id END
 LEFT JOIN products p ON p.id=coalesce(b.product,i.product_id)
     AND (b.product IS NULL OR i.product_id IS NULL OR b.product=i.product_id);
CREATE TABLE cm_fbo_history (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_fbo ON DELETE CASCADE,
 revision INTEGER NOT NULL, status TEXT NOT NULL, total INTEGER, actor TEXT NOT NULL, note TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE INDEX cm_fbo_history_sale ON cm_fbo_history(sale,id);
-- Separate backfill and rolling windows. A lease serializes both streams for one shop.
CREATE TABLE cm_fbo_sync (
 channel TEXT NOT NULL, lane TEXT NOT NULL, run TEXT NOT NULL DEFAULT '', due INTEGER NOT NULL DEFAULT 0,
 started INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, token TEXT NOT NULL DEFAULT '',
 error TEXT NOT NULL DEFAULT '', PRIMARY KEY(channel,lane)
);
