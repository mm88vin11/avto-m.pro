-- One physical parcel per site order. The UUID for asynchronous registration is
-- separate from the customer-facing waybill / posting number.
ALTER TABLE cm_order ADD COLUMN shipping_postcode TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_parcel ADD COLUMN item_weights TEXT NOT NULL DEFAULT '{}';
ALTER TABLE cm_parcel ADD COLUMN email TEXT NOT NULL DEFAULT '';
CREATE TABLE cm_shipping_quote (
 sale INTEGER PRIMARY KEY REFERENCES cm_order, digest TEXT NOT NULL, price INTEGER NOT NULL CHECK(price>=0),
 term TEXT NOT NULL, destination TEXT NOT NULL, created INTEGER NOT NULL);
CREATE TABLE cm_shipment (
 sale INTEGER PRIMARY KEY REFERENCES cm_order, driver TEXT NOT NULL,
 remote TEXT, tracking TEXT, price INTEGER CHECK(price>=0), term TEXT NOT NULL DEFAULT '',
 status TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '', status_at INTEGER NOT NULL DEFAULT 0,
 checked INTEGER, next_check INTEGER, created INTEGER NOT NULL, print_uuid TEXT,
 UNIQUE(driver,remote), UNIQUE(driver,tracking));
CREATE INDEX cm_shipment_due ON cm_shipment(next_check) WHERE next_check IS NOT NULL;
CREATE TABLE cm_shipping_event (
 id INTEGER PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_shipment, status TEXT NOT NULL,
 title TEXT NOT NULL, created INTEGER NOT NULL);
CREATE INDEX cm_shipping_events ON cm_shipping_event(sale,id);
