CREATE TABLE cm_price_day (
 product INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, day INTEGER NOT NULL,
 channel TEXT NOT NULL, current INTEGER, cost INTEGER, median INTEGER, safe_price INTEGER,
 sources TEXT NOT NULL, sampled INTEGER NOT NULL, PRIMARY KEY(product,channel,day)
);
CREATE INDEX cm_price_day_retention ON cm_price_day(day);
CREATE TABLE cm_scenario (
 id INTEGER PRIMARY KEY, product INTEGER NOT NULL REFERENCES products ON DELETE CASCADE, channel TEXT NOT NULL,
 title TEXT NOT NULL, actor TEXT NOT NULL, created INTEGER NOT NULL, nonce TEXT UNIQUE NOT NULL,
 params TEXT NOT NULL, result TEXT NOT NULL, archived INTEGER
);
CREATE INDEX cm_scenario_product ON cm_scenario(product,channel,archived,created);
CREATE INDEX cm_price_channel ON cm_price(channel,product);
