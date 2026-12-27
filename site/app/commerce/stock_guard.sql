-- All controls below concern seller inventory. Physical movements and FBO remain independent.
CREATE TABLE cm_stock_guard (
    product INTEGER PRIMARY KEY REFERENCES cm_stock(product) ON DELETE CASCADE,
    minutes INTEGER NOT NULL CHECK(minutes IN (0,15,60,240)), revision INTEGER NOT NULL,
    actor TEXT NOT NULL, updated INTEGER NOT NULL
);
CREATE TABLE cm_stock_account (
    link INTEGER PRIMARY KEY REFERENCES cm_link(id) ON DELETE CASCADE,
    scope TEXT NOT NULL, token TEXT NOT NULL, actor TEXT NOT NULL, updated INTEGER NOT NULL
);
CREATE TABLE cm_stock_receipt (
    link INTEGER PRIMARY KEY REFERENCES cm_link(id) ON DELETE CASCADE,
    scope TEXT NOT NULL, revision INTEGER NOT NULL, qty INTEGER NOT NULL, updated INTEGER NOT NULL
);
CREATE TABLE cm_stock_stream (
    name TEXT PRIMARY KEY REFERENCES cm_sync(name) ON DELETE CASCADE,
    scope TEXT NOT NULL, checked INTEGER NOT NULL
);
CREATE INDEX cm_stock_order_review ON cm_job(kind,state,id) WHERE kind='order';
