-- Local work groups for stock held by the shop. CM_FBO has its own read-only storage.
CREATE TABLE cm_pick_batch (
 id INTEGER PRIMARY KEY, operator INTEGER NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL,
 updated INTEGER NOT NULL, state TEXT NOT NULL CHECK(state IN ('open','done','released')),
 revision INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX cm_pick_queue ON cm_pick_batch(state,id);
CREATE TABLE cm_pick_member (
 batch INTEGER NOT NULL REFERENCES cm_pick_batch, sale INTEGER NOT NULL REFERENCES cm_order,
 active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)), PRIMARY KEY(batch,sale)
);
CREATE UNIQUE INDEX cm_pick_one ON cm_pick_member(sale) WHERE active=1;
CREATE INDEX cm_pick_order ON cm_pick_member(sale,batch);
CREATE TABLE cm_pick_action (
 id INTEGER PRIMARY KEY, batch INTEGER NOT NULL REFERENCES cm_pick_batch, revision INTEGER NOT NULL,
 kind TEXT NOT NULL, sale INTEGER REFERENCES cm_order, product INTEGER, qty INTEGER,
 code TEXT NOT NULL DEFAULT '', actor TEXT NOT NULL, created INTEGER NOT NULL, UNIQUE(batch,revision)
);
