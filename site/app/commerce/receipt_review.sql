-- Owner's append-only reconciliation notes. They never initiate a cash register operation.
CREATE TABLE cm_receipt_review (
 id INTEGER PRIMARY KEY,
 sale INTEGER NOT NULL REFERENCES cm_order, refund INTEGER REFERENCES cm_refund,
 stage TEXT NOT NULL CHECK(stage IN ('income','final','refund')),
 state TEXT NOT NULL CHECK(state IN ('checked','missing','mismatch')),
 expected INTEGER NOT NULL CHECK(expected>0),
 reported INTEGER CHECK(reported>=0),
 storage TEXT, document TEXT, actor TEXT NOT NULL, created INTEGER NOT NULL,
 revision TEXT NOT NULL UNIQUE,
 CHECK((stage='refund')=(refund IS NOT NULL)),
 CHECK((storage IS NULL)=(document IS NULL)),
 CHECK(state<>'checked' OR (storage IS NOT NULL AND reported IS NOT NULL AND expected=reported)));
CREATE INDEX cm_receipt_review_log ON cm_receipt_review(sale,stage,refund,id);
CREATE INDEX cm_receipt_review_document ON cm_receipt_review(storage,document) WHERE state='checked';
-- YooKassa may return this field during ordinary payment/refund verification.
-- Historical transactions have no observation.
ALTER TABLE cm_payment ADD COLUMN receipt_registration TEXT;
ALTER TABLE cm_payback ADD COLUMN receipt_registration TEXT;
