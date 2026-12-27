-- Never rebind a tariff request silently when someone replaces the shop in this slot.
ALTER TABLE cm_rateload ADD COLUMN next_try INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_rateload ADD COLUMN failures INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_rateload ADD COLUMN stamp TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_rateload ADD COLUMN paused INTEGER NOT NULL DEFAULT 0;
ALTER TABLE cm_rateload ADD COLUMN cycle TEXT NOT NULL DEFAULT '';
UPDATE cm_rateload SET paused=1,note='Сверьте магазин и заново сохраните автозапрос тарифа после обновления.';
ALTER TABLE cm_rateload ADD COLUMN batch_size INTEGER NOT NULL DEFAULT 100 CHECK(batch_size BETWEEN 1 AND 100);
CREATE INDEX cm_rate_next ON cm_rateload(next_try,channel,cycle,product) WHERE paused=0;
CREATE INDEX cm_rate_batch ON cm_rateload(channel,cycle,next_try,product) WHERE paused=0;
CREATE TABLE cm_rate_lock(
 channel TEXT PRIMARY KEY, available INTEGER NOT NULL, nonce TEXT NOT NULL, note TEXT NOT NULL DEFAULT ''
);
ALTER TABLE cm_rateload ADD COLUMN preset TEXT NOT NULL DEFAULT '{}';
ALTER TABLE cm_rateload ADD COLUMN scope TEXT NOT NULL DEFAULT '';
ALTER TABLE cm_rateload ADD COLUMN once_only INTEGER NOT NULL DEFAULT 0 CHECK(once_only IN (0,1));
