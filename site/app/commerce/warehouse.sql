-- Purchase lines retain the original ID and codes, which receipt rechecks.
CREATE TABLE cm_purchase (
 id INTEGER PRIMARY KEY, supplier INTEGER NOT NULL REFERENCES cm_supplier, name TEXT NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('draft','ordered','received','cancelled')),
 revision INTEGER NOT NULL DEFAULT 1, actor TEXT NOT NULL, created INTEGER NOT NULL,
 updated INTEGER NOT NULL, ordered INTEGER, reference TEXT NOT NULL DEFAULT '');
CREATE INDEX cm_purchase_filter ON cm_purchase(state,supplier,id);
CREATE TABLE cm_purchase_line (
 id INTEGER PRIMARY KEY, purchase INTEGER NOT NULL REFERENCES cm_purchase, product INTEGER NOT NULL,
 offer INTEGER NOT NULL REFERENCES cm_offer, sku TEXT NOT NULL, brand TEXT NOT NULL, title TEXT NOT NULL,
 cost INTEGER NOT NULL CHECK(cost>0), qty INTEGER NOT NULL CHECK(qty>0),
 received INTEGER NOT NULL DEFAULT 0 CHECK(received BETWEEN 0 AND qty), days INTEGER NOT NULL,
 UNIQUE(purchase,product));
CREATE INDEX cm_incoming ON cm_purchase_line(product,purchase);
CREATE INDEX cm_purchase_lines ON cm_purchase_line(purchase,id);
CREATE INDEX cm_stock_history ON cm_movement(product,id);

-- Existing links can predate stock tracking. Version the binding independently.
ALTER TABLE cm_link ADD COLUMN binding_rev INTEGER NOT NULL DEFAULT 1;
CREATE TRIGGER cm_protect_product_history BEFORE DELETE ON products
WHEN EXISTS(SELECT 1 FROM cm_line WHERE product=OLD.id)
  OR EXISTS(SELECT 1 FROM cm_purchase_line WHERE product=OLD.id)
BEGIN
 SELECT RAISE(ABORT,'Product has sales or purchase history');
END;
