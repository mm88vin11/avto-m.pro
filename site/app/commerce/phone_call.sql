-- Legacy challenges and limits remain SMS-only until a configured voice provider is explicitly selected.
ALTER TABLE cm_phone_challenge ADD COLUMN method TEXT NOT NULL DEFAULT 'sms' CHECK(method IN ('sms','call'));
ALTER TABLE cm_phone_challenge ADD COLUMN call_scope TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_phone_quota ADD COLUMN calls INTEGER NOT NULL DEFAULT 0;

-- SQLite cannot widen the channel CHECK in place. The migration runs in the main transaction.
CREATE TABLE cm_notice_next (
 id INTEGER PRIMARY KEY, uniq TEXT UNIQUE NOT NULL, customer INTEGER NOT NULL REFERENCES cm_customer ON DELETE CASCADE,
 channel TEXT NOT NULL CHECK(channel IN ('email','sms','call')), topic TEXT NOT NULL, target INTEGER,
 state TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '', attempts INTEGER NOT NULL DEFAULT 0,
 created INTEGER NOT NULL, updated INTEGER NOT NULL, expires INTEGER NOT NULL,
 terms TEXT NOT NULL DEFAULT '');
INSERT INTO cm_notice_next(id,uniq,customer,channel,topic,target,state,reason,attempts,created,updated,expires)
 SELECT id,uniq,customer,channel,topic,target,state,reason,attempts,created,updated,expires FROM cm_notice;
DROP TRIGGER cm_notice_address;
DROP TRIGGER cm_notice_password;
DROP TABLE cm_notice;
ALTER TABLE cm_notice_next RENAME TO cm_notice;
CREATE INDEX cm_notice_owner ON cm_notice(customer,topic,created);
CREATE INDEX cm_notice_expiry ON cm_notice(state,expires);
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
