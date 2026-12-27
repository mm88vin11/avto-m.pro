-- An old approval cannot be reused after an address change or a re-subscription.
ALTER TABLE cm_customer ADD COLUMN consent_version INTEGER NOT NULL DEFAULT 0;
CREATE TABLE cm_mkt_leave (
 digest TEXT PRIMARY KEY, customer INTEGER NOT NULL REFERENCES cm_customer ON DELETE CASCADE,
 version INTEGER NOT NULL, expires INTEGER NOT NULL);
CREATE INDEX cm_mkt_expiry ON cm_mkt_leave(expires);
CREATE INDEX cm_mkt_person ON cm_mkt_leave(customer);
CREATE TRIGGER cm_mkt_consent AFTER UPDATE OF consent,email,verified ON cm_customer
 WHEN OLD.consent<>NEW.consent OR OLD.verified<>NEW.verified OR OLD.email IS NOT NEW.email
 BEGIN
 UPDATE cm_customer SET consent_version=OLD.consent_version+1 WHERE id=NEW.id;
 DELETE FROM cm_mkt_leave WHERE customer=NEW.id;
END;

CREATE TABLE cm_mkt_template (
 id INTEGER PRIMARY KEY, title TEXT UNIQUE NOT NULL, subject TEXT NOT NULL, body TEXT NOT NULL);
CREATE TABLE cm_mkt_campaign (
 id INTEGER PRIMARY KEY, batch TEXT NOT NULL UNIQUE, actor TEXT NOT NULL, created INTEGER NOT NULL, starts INTEGER NOT NULL,
 subject TEXT NOT NULL, body TEXT NOT NULL, segment TEXT NOT NULL, coupon TEXT NOT NULL, bp INTEGER, expires INTEGER,
 bonus INTEGER NOT NULL CHECK(bonus>=0), audience INTEGER NOT NULL, cancelled INTEGER, cancelled_by TEXT);
CREATE TABLE cm_mkt_member (
 campaign INTEGER NOT NULL REFERENCES cm_mkt_campaign, customer INTEGER NOT NULL REFERENCES cm_customer,
 version INTEGER NOT NULL, state TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL,
 PRIMARY KEY(campaign,customer));
CREATE INDEX cm_mkt_states ON cm_mkt_member(campaign,state);
CREATE INDEX cm_mkt_customer ON cm_mkt_member(customer,campaign);
CREATE INDEX cm_mkt_garage ON cm_car(customer);
-- Completed mail jobs are pruned. Preserve per-recipient history and flag interrupted attempts.
CREATE VIEW cm_mkt_status AS
 SELECT m.campaign,m.customer,m.updated,m.note,
 CASE WHEN m.state='sending' AND COALESCE(j.state,'')<>'running' THEN 'review'
      WHEN m.state='queued' AND (j.state='review' OR j.id IS NULL) THEN 'review'
      ELSE m.state END state
 FROM cm_mkt_member m JOIN cm_mkt_campaign c ON c.id=m.campaign
 LEFT JOIN cm_job j ON j.uniq='campaign:'||c.batch||':'||m.customer;
