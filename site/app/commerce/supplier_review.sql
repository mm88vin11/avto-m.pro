-- Existing supplier delays stay calendar days until the owner opts into a timetable.
CREATE TABLE cm_supplier_calendar(
 supplier INTEGER PRIMARY KEY REFERENCES cm_supplier, enabled INTEGER NOT NULL CHECK(enabled IN (0,1)),
 week INTEGER NOT NULL CHECK(week BETWEEN 1 AND 127), cutoff TEXT NOT NULL, departure TEXT NOT NULL,
 holidays TEXT NOT NULL, working TEXT NOT NULL, workdays INTEGER NOT NULL CHECK(workdays IN (0,1)),
 revision INTEGER NOT NULL, actor TEXT NOT NULL, updated INTEGER NOT NULL
);
ALTER TABLE cm_purchase_line ADD COLUMN supplier_slot TEXT NOT NULL DEFAULT '';
-- Only normalized descriptors. No API keys, image URLs or photo bytes in ordinary offers.
CREATE TABLE cm_supplier_card(
 offer INTEGER PRIMARY KEY REFERENCES cm_offer ON DELETE CASCADE,
 scope TEXT NOT NULL, fields TEXT NOT NULL, updated INTEGER NOT NULL
);
CREATE TABLE cm_supplier_check(
 id INTEGER PRIMARY KEY, offer INTEGER NOT NULL REFERENCES cm_offer ON DELETE CASCADE, stamp TEXT NOT NULL,
 product INTEGER REFERENCES products ON DELETE SET NULL, outcome TEXT NOT NULL, note TEXT NOT NULL,
 actor TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE INDEX cm_supplier_check_offer ON cm_supplier_check(offer,id);
-- Manual changes and CSV uploads invalidate the vendor snapshot, even in the same second.
CREATE TRIGGER cm_supplier_offer_refresh AFTER UPDATE ON cm_offer
BEGIN
 DELETE FROM cm_supplier_card WHERE offer=NEW.id;
END;
CREATE TRIGGER cm_supplier_rebind AFTER UPDATE OF connector ON cm_supplier WHEN OLD.connector<>NEW.connector
BEGIN
 DELETE FROM cm_supplier_card WHERE offer IN (SELECT id FROM cm_offer WHERE supplier=NEW.id);
END;
