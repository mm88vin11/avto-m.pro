-- Marketing consent is separate from login, checkout, service messages and phone notices.
ALTER TABLE cm_mkt_leave ADD COLUMN campaign INTEGER REFERENCES cm_mkt_campaign;
CREATE TABLE cm_crm_consent (
 id INTEGER PRIMARY KEY, customer INTEGER NOT NULL REFERENCES cm_customer ON DELETE CASCADE,
 active INTEGER NOT NULL, source TEXT NOT NULL, occurred INTEGER, campaign INTEGER REFERENCES cm_mkt_campaign);
CREATE INDEX cm_crm_consent_person ON cm_crm_consent(customer,id);
CREATE INDEX cm_crm_consent_campaign ON cm_crm_consent(campaign) WHERE campaign IS NOT NULL;
INSERT INTO cm_crm_consent(customer,active,source,occurred)
 SELECT id,consent,'existing',consent_at FROM cm_customer WHERE consent=1 OR consent_at IS NOT NULL;
CREATE TRIGGER cm_crm_initial AFTER INSERT ON cm_customer WHEN NEW.consent=1
BEGIN
 INSERT INTO cm_crm_consent(customer,active,source,occurred) VALUES(NEW.id,1,'record',NEW.consent_at);
END;
CREATE TRIGGER cm_crm_changed AFTER UPDATE OF consent ON cm_customer WHEN OLD.consent<>NEW.consent
BEGIN
 INSERT INTO cm_crm_consent(customer,active,source,occurred)
 VALUES(NEW.id,NEW.consent,'record',CAST(strftime('%s','now') AS INTEGER));
END;
-- Do not transfer a verified subscription or login session to a new email address.
CREATE TRIGGER cm_crm_address AFTER UPDATE OF email ON cm_customer WHEN NEW.email<>OLD.email COLLATE NOCASE
BEGIN
 UPDATE cm_customer SET verified=0,consent=0,generation=generation+1,consent_at=CAST(strftime('%s','now') AS INTEGER)
 WHERE id=NEW.id;
 UPDATE cm_crm_consent SET source='address' WHERE customer=NEW.id AND active=0 AND (NEW.consent=1 OR OLD.consent=1)
 AND id=(SELECT MAX(id) FROM cm_crm_consent WHERE customer=NEW.id);
END;
CREATE INDEX cm_crm_reach ON cm_mkt_member(customer,state,updated);
CREATE INDEX cm_crm_site ON cm_order(customer,created) WHERE market='site' AND state='done' AND customer IS NOT NULL;
-- Compute one net amount per sale before joining to customers, cars or marketing recipients.
CREATE VIEW cm_crm_order AS
 SELECT o.id,o.customer,o.created,o.coupon,
 COALESCE((SELECT MIN(h.created) FROM cm_history h WHERE h.sale=o.id AND h.state='done'),o.updated) received,
 MAX(0,o.total-COALESCE((SELECT SUM(f.amount) FROM cm_refund f WHERE f.sale=o.id),0)) net
 FROM cm_order o WHERE o.market='site' AND o.state='done' AND o.customer IS NOT NULL;
CREATE VIEW cm_crm_sales AS
 SELECT customer,COUNT(*) purchases,MIN(received) first_received,MAX(received) received,SUM(net) turnover
 FROM cm_crm_order WHERE net>0 GROUP BY customer;
