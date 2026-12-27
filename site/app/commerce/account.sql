-- Preserve existing free-form garages. A catalog association is an explicit choice by the customer.
ALTER TABLE cm_car ADD COLUMN model_id INTEGER REFERENCES models(id) ON DELETE SET NULL;
ALTER TABLE cm_car ADD COLUMN body TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_car ADD COLUMN chosen INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_car ADD COLUMN revision INTEGER NOT NULL DEFAULT 1;
CREATE UNIQUE INDEX cm_one_main_car ON cm_car(customer) WHERE chosen=1;
CREATE INDEX cm_car_ref ON cm_car(model_id) WHERE model_id IS NOT NULL;
CREATE INDEX cm_ledger_document ON cm_ledger(customer,sale,id);
CREATE INDEX cm_ledger_period ON cm_ledger(customer,created,id);
