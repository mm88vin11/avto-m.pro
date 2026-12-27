-- Only invoices created after this upgrade have a known receipt policy.
ALTER TABLE cm_payment ADD COLUMN refund_profile TEXT;
ALTER TABLE cm_return ADD COLUMN unit_offset INTEGER CHECK(unit_offset>=0);
CREATE TABLE cm_payback (
 id INTEGER PRIMARY KEY,
 sale INTEGER NOT NULL REFERENCES cm_order, claim INTEGER REFERENCES cm_return,
 payment INTEGER NOT NULL REFERENCES cm_payment, amount INTEGER NOT NULL CHECK(amount>0),
 prior INTEGER NOT NULL CHECK(prior>=0), revision TEXT NOT NULL,
 nonce TEXT UNIQUE NOT NULL, external TEXT,
 state TEXT NOT NULL CHECK(state IN ('opening','pending','succeeded','cancelled')),
 actor TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL);
CREATE UNIQUE INDEX cm_payback_active ON cm_payback(sale) WHERE state IN ('opening','pending');
CREATE UNIQUE INDEX cm_payback_bank ON cm_payback(payment,external) WHERE external IS NOT NULL;
CREATE INDEX cm_payback_history ON cm_payback(sale,id);
CREATE INDEX cm_payback_checks ON cm_payback(state,updated);
