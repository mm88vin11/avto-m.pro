-- One row per transactional alert. Never store addresses, phone numbers, OTPs or message bodies.
CREATE TABLE cm_notice (
 id INTEGER PRIMARY KEY, uniq TEXT UNIQUE NOT NULL, customer INTEGER NOT NULL REFERENCES cm_customer ON DELETE CASCADE,
 channel TEXT NOT NULL CHECK(channel IN ('email','sms')), topic TEXT NOT NULL, target INTEGER,
 state TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '', attempts INTEGER NOT NULL DEFAULT 0,
 created INTEGER NOT NULL, updated INTEGER NOT NULL, expires INTEGER NOT NULL);
CREATE INDEX cm_notice_owner ON cm_notice(customer,topic,created);
CREATE INDEX cm_notice_expiry ON cm_notice(state,expires);
CREATE INDEX cm_access_expiry ON cm_token(customer,purpose,expires);
CREATE TRIGGER cm_notice_address AFTER UPDATE OF email ON cm_customer WHEN NEW.email<>OLD.email COLLATE NOCASE
BEGIN
 DELETE FROM cm_token WHERE customer=NEW.id;
 UPDATE cm_notice SET state='skipped',reason='changed',updated=CAST(strftime('%s','now') AS INTEGER)
 WHERE customer=NEW.id AND state IN ('queued','blocked');
END;
CREATE TRIGGER cm_notice_password AFTER UPDATE OF password ON cm_customer WHEN NEW.password<>OLD.password
BEGIN
 DELETE FROM cm_token WHERE customer=NEW.id;
 UPDATE cm_notice SET state='skipped',reason='changed',updated=CAST(strftime('%s','now') AS INTEGER)
 WHERE customer=NEW.id AND topic IN ('verify','reset') AND state IN ('queued','blocked');
END;
