-- Captured at acceptance. A missing historic cost stays unknown until reconciliation.
CREATE TABLE cm_snapshot(
 line INTEGER PRIMARY KEY REFERENCES cm_line(id), captured INTEGER NOT NULL,
 purchase INTEGER, oldest INTEGER, fees TEXT, planned INTEGER
);
CREATE TRIGGER cm_line_snapshot AFTER INSERT ON cm_line BEGIN
 INSERT INTO cm_snapshot(line,captured,purchase,oldest,fees,planned)
 SELECT NEW.id, CAST(strftime('%s','now') AS INTEGER),
 (SELECT sum(c.units * o.cost) FROM cm_part c JOIN cm_offer o ON o.id=c.offer WHERE c.product=NEW.product),
 (SELECT min(o.updated) FROM cm_part c JOIN cm_offer o ON o.id=c.offer WHERE c.product=NEW.product),
 p.fees,p.updated FROM cm_order a LEFT JOIN cm_price p ON p.product=NEW.product AND p.channel=a.market||'.'||a.shop
 WHERE a.id=NEW.sale;
END;
CREATE TABLE cm_settlement(
 sale INTEGER PRIMARY KEY REFERENCES cm_order, revision INTEGER NOT NULL, amounts TEXT NOT NULL,
 reference TEXT NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE TABLE cm_fin_history(
 id INTEGER PRIMARY KEY, sale INTEGER REFERENCES cm_order, actor TEXT NOT NULL, details TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE TABLE cm_expense(
 id INTEGER PRIMARY KEY, category TEXT NOT NULL, amount INTEGER NOT NULL CHECK(amount>0), channel TEXT NOT NULL,
 note TEXT NOT NULL, booked INTEGER NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL, nonce TEXT UNIQUE NOT NULL, voided INTEGER
);
CREATE INDEX cm_expense_time ON cm_expense(booked);
CREATE INDEX cm_order_period ON cm_order(created,state);
CREATE INDEX cm_line_by_product ON cm_line(product,sale);
CREATE INDEX cm_return_by_sale ON cm_return(sale,line);
CREATE TABLE cm_price_log(
 id INTEGER PRIMARY KEY, product INTEGER NOT NULL, channel TEXT NOT NULL, actor TEXT NOT NULL,
 kind TEXT NOT NULL, before_price INTEGER, after_price INTEGER, details TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE INDEX cm_price_audit ON cm_price_log(product,id);
CREATE TABLE cm_rate_plan(
 channel TEXT PRIMARY KEY, params TEXT NOT NULL, actor TEXT NOT NULL, updated INTEGER NOT NULL
);
CREATE TABLE cm_price_watch(
 product INTEGER PRIMARY KEY REFERENCES products ON DELETE CASCADE, running INTEGER NOT NULL, max_move INTEGER NOT NULL,
 checked INTEGER NOT NULL DEFAULT 0, changed INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT ''
);
CREATE INDEX cm_watch_due ON cm_price_watch(running,checked);
CREATE TABLE cm_rateload(
 product INTEGER,channel TEXT,updated INTEGER NOT NULL DEFAULT 0,note TEXT NOT NULL DEFAULT '',
 PRIMARY KEY(product,channel), FOREIGN KEY(product,channel) REFERENCES cm_price(product,channel) ON DELETE CASCADE
);
