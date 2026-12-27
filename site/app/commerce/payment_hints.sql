-- Untrusted notifications can only move one read-only job forward per invoice.
ALTER TABLE cm_payment ADD COLUMN hint_received INTEGER NOT NULL DEFAULT 0;
