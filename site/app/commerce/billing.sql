-- Bind each new payment to the original provider account and mode.
ALTER TABLE cm_payment ADD COLUMN account_ref TEXT;
