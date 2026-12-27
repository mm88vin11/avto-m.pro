-- The login number is separate from the editable delivery contact.
CREATE TABLE cm_phone_link (
 customer INTEGER PRIMARY KEY REFERENCES cm_customer ON DELETE CASCADE,
 lookup TEXT UNIQUE NOT NULL, sealed TEXT NOT NULL, verified_at INTEGER NOT NULL,
 subscription TEXT NOT NULL DEFAULT '', changed INTEGER NOT NULL);
CREATE TABLE cm_phone_challenge (
 id TEXT PRIMARY KEY, purpose TEXT NOT NULL CHECK(purpose IN ('bind','login')),
 customer INTEGER NOT NULL REFERENCES cm_customer ON DELETE CASCADE, generation INTEGER NOT NULL,
 lookup TEXT NOT NULL, sealed TEXT NOT NULL, browser TEXT NOT NULL, expires INTEGER NOT NULL,
 state TEXT NOT NULL DEFAULT 'queued', digest TEXT NOT NULL DEFAULT '', tries INTEGER NOT NULL DEFAULT 0);
CREATE INDEX cm_phone_expiry ON cm_phone_challenge(expires);
CREATE INDEX cm_phone_owner ON cm_phone_challenge(customer);
-- Resetting a password or changing identity must also revoke access via the old SIM.
CREATE TRIGGER cm_phone_revoke AFTER UPDATE OF password, generation, email, verified ON cm_customer
WHEN NEW.password<>OLD.password OR NEW.generation<>OLD.generation OR NEW.email<>OLD.email OR NEW.verified<>OLD.verified
BEGIN
 DELETE FROM cm_phone_link WHERE customer=OLD.id;
 DELETE FROM cm_phone_challenge WHERE customer=OLD.id;
END;
CREATE TABLE cm_phone_notice (
 id TEXT PRIMARY KEY, sale INTEGER NOT NULL REFERENCES cm_order, event TEXT NOT NULL,
 subscription TEXT NOT NULL, created INTEGER NOT NULL, claimed INTEGER, UNIQUE(sale,event));
CREATE TABLE cm_phone_quota (day TEXT PRIMARY KEY, attempts INTEGER NOT NULL, notices INTEGER NOT NULL);
