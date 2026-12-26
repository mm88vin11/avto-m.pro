-- Snapshots belong to the order. Never overwrite an old recipient from a profile.
ALTER TABLE cm_order ADD COLUMN recipient TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_order ADD COLUMN phone TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_order ADD COLUMN delivery_label TEXT NOT NULL DEFAULT '';
CREATE INDEX cm_order_phone ON cm_order(phone);
ALTER TABLE cm_customer ADD COLUMN phone TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_customer ADD COLUMN address TEXT NOT NULL DEFAULT '';

-- NULL means there is no recorded inspection, including on historical closed cases.
ALTER TABLE cm_return ADD COLUMN restock INTEGER CHECK(restock BETWEEN 0 AND qty);
ALTER TABLE cm_return ADD COLUMN amount INTEGER CHECK(amount>=0);
ALTER TABLE cm_return ADD COLUMN bonus INTEGER CHECK(bonus>=0);
ALTER TABLE cm_return ADD COLUMN inspected INTEGER;
ALTER TABLE cm_return ADD COLUMN inspector TEXT;
ALTER TABLE cm_return ADD COLUMN decision TEXT;
CREATE INDEX cm_return_line ON cm_return(line,state);
CREATE TABLE cm_refund (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_order,
 claim INTEGER UNIQUE REFERENCES cm_return, amount INTEGER NOT NULL CHECK(amount>=0),
 bonus INTEGER NOT NULL CHECK(bonus>=0), ref TEXT NOT NULL, ref_key TEXT UNIQUE NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL);
CREATE INDEX cm_refund_order ON cm_refund(sale);
CREATE UNIQUE INDEX cm_refund_void ON cm_refund(sale) WHERE claim IS NULL;

-- Also capture background payment and marketplace transitions in the same transaction.
CREATE TABLE cm_history (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_order,
 state TEXT NOT NULL, payment TEXT NOT NULL, tracking TEXT, total INTEGER NOT NULL, created INTEGER NOT NULL);
CREATE INDEX cm_history_order ON cm_history(sale,id);
INSERT INTO cm_history(sale,state,payment,tracking,total,created)
 SELECT id,state,payment,tracking,total,updated FROM cm_order;
CREATE TRIGGER cm_order_started AFTER INSERT ON cm_order BEGIN
 INSERT INTO cm_history(sale,state,payment,tracking,total,created)
 VALUES(NEW.id,NEW.state,NEW.payment,NEW.tracking,NEW.total,NEW.created);
END;
CREATE TRIGGER cm_order_changed AFTER UPDATE OF state,payment,tracking,total ON cm_order
 WHEN OLD.state<>NEW.state OR OLD.payment<>NEW.payment OR OLD.tracking IS NOT NEW.tracking OR OLD.total<>NEW.total
 BEGIN
 INSERT INTO cm_history(sale,state,payment,tracking,total,created)
 VALUES(NEW.id,NEW.state,NEW.payment,NEW.tracking,NEW.total,NEW.updated);
END;
CREATE TABLE cm_comment (
 id INTEGER PRIMARY KEY, customer INTEGER REFERENCES cm_customer, sale INTEGER REFERENCES cm_order,
 body TEXT NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL,
 CHECK(customer IS NOT NULL OR sale IS NOT NULL));
CREATE INDEX cm_comment_sale ON cm_comment(sale,id);
CREATE INDEX cm_comment_customer ON cm_comment(customer,id);
CREATE INDEX cm_lookup_created ON cm_job(kind,created) WHERE kind='lookup';
