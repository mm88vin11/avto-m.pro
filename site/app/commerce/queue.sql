-- One row per completed or interrupted worker run, without a request body or customer information.
CREATE TABLE cm_worker_run(
 id INTEGER PRIMARY KEY, started INTEGER NOT NULL, finished INTEGER,
 stage TEXT NOT NULL CHECK(stage IN ('sync','queue','done','failed','stopped')),
 received INTEGER NOT NULL DEFAULT 0, handled INTEGER NOT NULL DEFAULT 0,
 folded INTEGER NOT NULL DEFAULT 0, incident TEXT NOT NULL DEFAULT ''
);
CREATE INDEX cm_worker_clock ON cm_worker_run(started);
-- A stock quota belongs to one seller and channel. Do not delay payments or messages.
CREATE TABLE cm_stock_gate (
 market TEXT NOT NULL, shop INTEGER NOT NULL, until INTEGER NOT NULL, PRIMARY KEY(market,shop)
);
CREATE INDEX cm_job_kind_state ON cm_job(kind,state,id);
CREATE INDEX cm_job_visible ON cm_job(id) WHERE state='review';
CREATE INDEX cm_job_changed ON cm_job(updated,id);
CREATE INDEX cm_job_backlog ON cm_job(next,id) WHERE state IN ('pending','retry');
