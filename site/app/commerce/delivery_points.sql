-- Address, provider-side code and quoted terms belong to the order.
ALTER TABLE cm_order ADD COLUMN point_details TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_shipment ADD COLUMN account_ref TEXT;
ALTER TABLE cm_shipment ADD COLUMN print_requested INTEGER;
ALTER TABLE cm_shipment ADD COLUMN hint_at INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_shipment ADD COLUMN hint_received INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_shipment ADD COLUMN callback_ref TEXT;
ALTER TABLE cm_shipment ADD COLUMN history_errors INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_shipping_event ADD COLUMN event_at INTEGER;
CREATE INDEX cm_shipping_event_lookup ON cm_shipping_event(sale,status,event_at);
CREATE TABLE cm_parcel_size (
 product INTEGER PRIMARY KEY REFERENCES products ON DELETE CASCADE,
 weight INTEGER NOT NULL CHECK(weight BETWEEN 1 AND 100000),
 length INTEGER NOT NULL CHECK(length BETWEEN 1 AND 500),
 width INTEGER NOT NULL CHECK(width BETWEEN 1 AND 500),
 height INTEGER NOT NULL CHECK(height BETWEEN 1 AND 500),
 updated INTEGER NOT NULL);
-- Each refresh stages a new generation. A failed or partially loaded list
-- must never replace the last complete directory.
CREATE TABLE cm_point_sync (
 route TEXT PRIMARY KEY, account TEXT NOT NULL,
 active TEXT, completed INTEGER, loading TEXT, page INTEGER NOT NULL DEFAULT 0,
 cursor TEXT, updated INTEGER NOT NULL);
CREATE TABLE cm_point (
 generation TEXT NOT NULL, code TEXT NOT NULL, address TEXT NOT NULL, search TEXT NOT NULL,
 PRIMARY KEY(generation,code)) WITHOUT ROWID;
