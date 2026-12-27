-- Opt in per supplier + article + brand (stable cm_offer.id). No terms are inferred.
CREATE TABLE cm_procurement_term(
 offer INTEGER PRIMARY KEY REFERENCES cm_offer, minimum INTEGER NOT NULL CHECK(minimum BETWEEN 1 AND 1000000),
 step INTEGER NOT NULL CHECK(step BETWEEN 1 AND 1000000), revision INTEGER NOT NULL DEFAULT 1,
 actor TEXT NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE cm_procurement_run(
 id INTEGER PRIMARY KEY, token TEXT NOT NULL UNIQUE, actor TEXT NOT NULL, created INTEGER NOT NULL,
 deadline TEXT NOT NULL, arrival TEXT NOT NULL, strategy TEXT NOT NULL CHECK(strategy IN ('cost','speed')),
 total INTEGER NOT NULL CHECK(total>0), detail TEXT NOT NULL);
CREATE TABLE cm_procurement_order(
 purchase INTEGER PRIMARY KEY REFERENCES cm_purchase, run INTEGER NOT NULL REFERENCES cm_procurement_run);
CREATE INDEX cm_procurement_members ON cm_procurement_order(run);
