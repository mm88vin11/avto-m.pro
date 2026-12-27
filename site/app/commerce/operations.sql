-- For overview counts and links to the filtered queues.
CREATE INDEX cm_orders_by_state ON cm_order(state,created,id);
CREATE INDEX cm_orders_by_payment ON cm_order(payment,id);
CREATE INDEX cm_return_state ON cm_return(state,id);

-- An ambiguous report ID may never be auto-matched to a later, third order.
CREATE TABLE cm_report_conflict (
 channel TEXT NOT NULL, external TEXT NOT NULL, detected INTEGER NOT NULL, PRIMARY KEY(channel,external)
);
CREATE TABLE cm_charge_window (
 channel TEXT PRIMARY KEY, allowed INTEGER NOT NULL
);
