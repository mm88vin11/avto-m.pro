-- Schedules are opt-in and never apply a settlement, change stock or edit seller prices.
CREATE TABLE cm_charge_schedule(
 channel TEXT PRIMARY KEY, enabled INTEGER NOT NULL CHECK(enabled IN (0,1)), revision INTEGER NOT NULL,
 days INTEGER NOT NULL CHECK(days BETWEEN 1 AND 31), lag INTEGER NOT NULL CHECK(lag BETWEEN 0 AND 30),
 every_days INTEGER NOT NULL CHECK(every_days IN (1,7,14,28)),
 hour INTEGER NOT NULL CHECK(hour BETWEEN 0 AND 23),
 actor TEXT NOT NULL, stamp TEXT NOT NULL, updated INTEGER NOT NULL,
 next INTEGER NOT NULL, checked INTEGER, detail TEXT NOT NULL DEFAULT ''
);
CREATE INDEX cm_charge_due ON cm_charge_schedule(next) WHERE enabled=1;
CREATE TABLE cm_charge_timed(
 run INTEGER PRIMARY KEY REFERENCES cm_charge_run(id) ON DELETE CASCADE, channel TEXT NOT NULL,
 slot TEXT NOT NULL, stamp TEXT NOT NULL, revision INTEGER NOT NULL,
 UNIQUE(channel,slot)
);
CREATE INDEX cm_charge_sales ON cm_charge_run(channel,state,created);
CREATE INDEX cm_charge_focus ON cm_charge_row(run,external,bucket);
