-- Immutable external identifiers for order reports. Missing identifiers are never matched by amount or SKU.
CREATE TABLE cm_report_link (
 sale INTEGER PRIMARY KEY REFERENCES cm_order(id) ON DELETE CASCADE,
 channel TEXT NOT NULL, external TEXT NOT NULL, UNIQUE(channel,external)
);
CREATE TABLE cm_charge_run (
 id INTEGER PRIMARY KEY, channel TEXT NOT NULL, start INTEGER NOT NULL, finish INTEGER NOT NULL,
 state TEXT NOT NULL, cursor TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL DEFAULT '',
 actor TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL, pages INTEGER NOT NULL DEFAULT 0,
 revision INTEGER NOT NULL DEFAULT 0, wanted TEXT NOT NULL DEFAULT '[]'
);
CREATE UNIQUE INDEX cm_charge_open ON cm_charge_run(channel) WHERE state IN ('queued','running');
CREATE TABLE cm_charge_row (
 id INTEGER PRIMARY KEY, run INTEGER NOT NULL REFERENCES cm_charge_run ON DELETE CASCADE,
 external TEXT NOT NULL, source_id TEXT NOT NULL, part INTEGER NOT NULL, sku TEXT NOT NULL DEFAULT '',
 booked TEXT NOT NULL, code TEXT NOT NULL, label TEXT NOT NULL, amount INTEGER NOT NULL, bucket TEXT NOT NULL,
 UNIQUE(run,source_id,part)
);
CREATE INDEX cm_charge_external ON cm_charge_row(run,external);
CREATE TABLE cm_charge_code (
 channel TEXT NOT NULL, code TEXT NOT NULL, label TEXT NOT NULL, bucket TEXT NOT NULL,
 actor TEXT NOT NULL, updated INTEGER NOT NULL, PRIMARY KEY(channel,code)
);
CREATE TABLE cm_charge_cache (
 channel TEXT PRIMARY KEY, names TEXT NOT NULL, checked INTEGER NOT NULL
);
CREATE TABLE cm_charge_match (
 sale INTEGER PRIMARY KEY REFERENCES cm_order(id) ON DELETE CASCADE,
 run INTEGER NOT NULL REFERENCES cm_charge_run, digest TEXT NOT NULL, checked INTEGER NOT NULL
);
